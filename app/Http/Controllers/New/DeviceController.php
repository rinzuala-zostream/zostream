<?php

namespace App\Http\Controllers\New;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\New\Devices;
use App\Models\New\ActiveStream;
use App\Models\UserModel;
use App\Models\SessionTokenModel;
use App\Services\Chat\ChatSessionRevocationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\Schema;

class DeviceController extends Controller
{
    public function __construct(private ?ChatSessionRevocationService $chatRevocations = null) {}

    private function chatRevocationService(): ChatSessionRevocationService
    {
        return $this->chatRevocations ??= app(ChatSessionRevocationService::class);
    }

    private const DEVICE_TYPES = ['mobile', 'browser', 'tv', 'desktop'];
    private const DESKTOP_PLATFORMS = ['macos', 'windows'];
    // List all devices with pagination
    public function index(Request $request)
    {
        $perPage = $request->get('per_page', 15);

        $devices = $this->filterDevices(Devices::query(), $request)->orderBy('created_at', 'desc')
            ->paginate(min(100, max(1, (int) $perPage)))->appends($request->query());

        return response()->json([
            'status' => 'success',
            'data' => $devices
        ]);
    }

    // Search users and return only devices linked to the matching users
    public function search(Request $request)
    {
        $request->validate([
            'q' => 'required|string|min:2|max:180',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        $term = trim((string) $request->query('q'));
        $perPage = max(1, min((int) $request->query('per_page', 15), 100));
        $digits = preg_replace('/\D+/', '', $term);
        $phoneNeedle = strlen($digits) > 10 ? substr($digits, -10) : $digits;

        $matchedUserIds = UserModel::query()
            ->where(function ($query) use ($term, $phoneNeedle) {
                $query->where('uid', 'like', '%' . $term . '%')
                    ->orWhere('mail', 'like', '%' . $term . '%')
                    ->orWhere('name', 'like', '%' . $term . '%')
                                ->orWhere('username', 'like', '%' . ltrim($term, '@') . '%')
                    ->orWhere('call', 'like', '%' . $term . '%')
                    ->orWhere('auth_phone', 'like', '%' . $term . '%');

                if ($phoneNeedle !== '') {
                    $normalizedCall = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(`call`, ''), ' ', ''), '-', ''), '(', ''), ')', ''), '+', '')";
                    $normalizedAuthPhone = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(`auth_phone`, ''), ' ', ''), '-', ''), '(', ''), ')', ''), '+', '')";

                    $query->orWhereRaw("{$normalizedCall} LIKE ?", ['%' . $phoneNeedle . '%'])
                        ->orWhereRaw("{$normalizedAuthPhone} LIKE ?", ['%' . $phoneNeedle . '%']);
                }
            })
            ->select('uid');

        $devices = $this->filterDevices(Devices::query(), $request)
            ->whereIn('user_id', $matchedUserIds)
            ->orderBy('created_at', 'desc')
            ->paginate($perPage)
            ->appends($request->query());

        return response()->json([
            'status' => 'success',
            'data' => $devices,
        ]);
    }

    // Show single device by ID
    public function show($id)
    {
        $device = Devices::find($id);
        if (!$device) {
            return response()->json(['status' => 'error', 'message' => 'Device not found'], 404);
        }

        return response()->json(['status' => 'success', 'data' => $device]);
    }

    // Get all logged-in devices for a user
    public function getByUser(Request $request, $userId)
    {
        $perPage = $request->get('per_page', 15);

        $devices = $this->filterDevices(Devices::where('user_id', $userId), $request)
            ->orderBy('created_at', 'desc')
            ->paginate(min(100, max(1, (int) $perPage)));

        if ($devices->isEmpty()) {
            return response()->json(['status' => 'error', 'message' => 'No devices found for this user'], 404);
        }

        return response()->json(['status' => 'success', 'data' => $devices]);
    }

    // Clear devices for a user
    public function clear(Request $request)
    {
        $request->validate([
            'user_id' => 'required|string|max:225',
            'device_type' => ['nullable', Rule::in(self::DEVICE_TYPES)],
            'platform' => ['nullable', Rule::in(self::DESKTOP_PLATFORMS)],
            'device_token' => 'nullable|string',
        ]);

        $query = $this->filterDevices(Devices::where('user_id', $request->user_id), $request);

        if ($request->filled('device_token')) {
            $query->where('device_token', $request->device_token);
        }

        $devices = (clone $query)->get();
        $deviceIds = $devices->pluck('id');
        $deletedCount = $deviceIds->count();

        if ($deletedCount === 0) {
            return response()->json([
                'status' => 'error',
                'message' => 'No devices found for the given filters'
            ], 404);
        }

        foreach ($devices as $device) {
            $this->chatRevocationService()->revokeDevice($device);
        }
        if (Schema::hasTable('session_tokens') && SessionTokenModel::whereIn('device_id', $devices->pluck('device_token')->filter())
            ->whereIn('user_id', $devices->pluck('user_id')->unique())
            ->exists()) {
            abort(503, 'Device revocation is pending; devices were not deleted.');
        }

        DB::transaction(function () use ($query, $deviceIds) {
            ActiveStream::whereIn('device_id', $deviceIds)
                ->where('status', 'active')
                ->update([
                    'status' => 'stopped',
                    'last_ping' => now(),
                ]);

            $query->delete();
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Device data cleared successfully',
            'deleted_count' => $deletedCount
        ]);
    }

    // Create a device
    public function store(Request $request)
    {
        $request->validate([
            'user_id' => 'required|string|max:225',
            'subscription_id' => 'required|integer',
            'device_token' => 'required|string',
            'device_name' => 'required|string',
            'device_type' => ['required', Rule::in(self::DEVICE_TYPES)],
            'platform' => ['nullable', Rule::in(self::DESKTOP_PLATFORMS)],
            'status' => 'nullable|string|in:active,inactive,blocked',
            'is_owner_device' => 'nullable|boolean',
        ]);
        $this->validateDesktopPlatform($request, (string) $request->input('device_type'));

        $device = Devices::create($request->all());

        return response()->json([
            'status' => 'success',
            'message' => 'Device created successfully',
            'data' => $device
        ], 201);
    }

    // Update a device
    public function update(Request $request, $id)
    {
        $device = Devices::find($id);
        if (!$device) {
            return response()->json(['status' => 'error', 'message' => 'Device not found'], 404);
        }

        $request->validate([
            'device_type' => ['sometimes', 'required', Rule::in(self::DEVICE_TYPES)],
            'platform' => ['nullable', Rule::in(self::DESKTOP_PLATFORMS)],
        ]);
        $type = (string) $request->input('device_type', $device->device_type);
        $this->validateDesktopPlatform($request, $type);
        $attributes = $request->all();
        if ($type !== 'desktop' && in_array($device->platform, self::DESKTOP_PLATFORMS, true)) {
            $attributes['platform'] = null;
        }
        $device->update($attributes);

        return response()->json([
            'status' => 'success',
            'message' => 'Device updated successfully',
            'data' => $device
        ]);
    }

    // Delete a device
    public function destroy($id)
    {
        $device = Devices::find($id);
        if (!$device) {
            return response()->json(['status' => 'error', 'message' => 'Device not found'], 404);
        }

        $this->chatRevocationService()->revokeDevice($device);
        if (Schema::hasTable('session_tokens') && SessionTokenModel::where('device_id', $device->device_token)
            ->where('user_id', $device->user_id)->exists()) {
            abort(503, 'Device revocation is pending; device was not deleted.');
        }
        $device->delete();

        return response()->json(['status' => 'success', 'message' => 'Device deleted successfully']);
    }

    private function filterDevices(Builder $query, Request $request): Builder
    {
        $request->validate([
            'device_type' => ['nullable', Rule::in(self::DEVICE_TYPES)],
            'platform' => ['nullable', Rule::in(self::DESKTOP_PLATFORMS)],
        ]);
        if ($request->filled('device_type')) {
            $query->where('device_type', $request->input('device_type'));
        }
        if ($request->filled('platform')) {
            $query->where('device_type', 'desktop')->where('platform', $request->input('platform'));
        }
        return $query;
    }

    private function validateDesktopPlatform(Request $request, string $deviceType): void
    {
        if ($request->filled('platform') && $deviceType !== 'desktop') {
            throw ValidationException::withMessages(['platform' => 'Mac and Windows platforms require the desktop device type.']);
        }
    }
}
