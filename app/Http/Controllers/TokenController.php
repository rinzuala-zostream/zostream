<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\SessionTokenModel;
use App\Models\New\ActiveStream;
use App\Models\New\Devices;
use App\Http\Middleware\IdleSessionMiddleware;
use App\Support\AdminAccess;
use DB;
use Illuminate\Support\Str;
use Carbon\Carbon;
use App\Services\Chat\ChatSessionRevocationService;

class TokenController extends Controller
{
    public function __construct(
        private readonly AdminAccess $adminAccess,
        private readonly IdleSessionMiddleware $idleSession,
        private readonly ChatSessionRevocationService $revocations
    ) {}

    /**
     * Generate random access & refresh tokens for a user
     */
    public function generateTokens($userId, $deviceName = null, $deviceId = null)
    {
        // Random tokens
        $accessToken = hash('sha256', Str::random(60));
        $refreshToken = hash('sha256', Str::random(60));

        // Short-lived access tokens are renewed from the durable refresh token.
        $accessExp = Carbon::now()->addMinutes($this->accessTokenLifetimeMinutes());
        $refreshExp = Carbon::now()->addDays($this->refreshTokenLifetimeDays());

        // Save to DB
        SessionTokenModel::create([
            'user_id' => $userId,
            'access_token' => SessionTokenModel::digest($accessToken),
            'refresh_token' => SessionTokenModel::digest($refreshToken),
            'access_expires_at' => $accessExp,
            'refresh_expires_at' => $refreshExp,
            'device_name' => $deviceName,
            'device_id' => $deviceId,
        ]);

        return [
            'access_token' => $accessToken,
            'access_expires_at' => $accessExp->toIso8601String(),
            'refresh_token' => $refreshToken,
            'refresh_expires_at' => $refreshExp->toIso8601String(),
            'token_type' => 'bearer',
            'device_name' => $deviceName,
            'device_id' => $deviceId,
        ];
    }

    /**
     * Refresh access token using refresh token
     */
    public function refresh(Request $request)
    {
        $request->validate([
            'refresh_token' => 'required|string'
        ]);

        $refreshToken = $request->refresh_token;

        $record = SessionTokenModel::findByRefreshToken($refreshToken);

        if (!$record) {
            return response()->json([
                'status' => 'error',
                'message' => 'Invalid refresh token'
            ], 403);
        }

        if (in_array($record->revocation_state, ['revoking', 'revoked'], true)) {
            return response()->json(['status' => 'error', 'message' => 'Session revoked'], 403);
        }

        // Refresh token expired
        if ($record->refresh_expires_at->isPast()) {
            if (! $this->revocations->revoke($record, 'refresh_expired')) {
                return response()->json(['status' => 'error', 'message' => 'Session revocation is temporarily unavailable'], 503);
            }
            $record->delete();

            return response()->json([
                'status' => 'error',
                'message' => 'Refresh token expired'
            ], 403);
        }

        if ($this->adminAccess->isAdmin((string) $record->user_id)) {
            if ($this->idleSession->isExpired($record)) {
                if (! $this->revocations->revoke($record, 'idle_expired')) {
                    return response()->json(['status' => 'error', 'message' => 'Session revocation is temporarily unavailable'], 503);
                }
                $record->delete();

                return response()->json([
                    'status' => 'error',
                    'message' => 'Administrator session expired due to inactivity. Please sign in again.',
                ], 401);
            }
        }

        // Generate new tokens
        $newAccessToken = hash('sha256', Str::random(60));
        $newRefreshToken = hash('sha256', Str::random(60));

        $newAccessExp = Carbon::now()->addMinutes($this->accessTokenLifetimeMinutes());
        $newRefreshExp = Carbon::now()->addDays($this->refreshTokenLifetimeDays());

        $record->update([
            'access_token' => SessionTokenModel::digest($newAccessToken),
            'refresh_token' => SessionTokenModel::digest($newRefreshToken),
            'access_expires_at' => $newAccessExp,
            'refresh_expires_at' => $newRefreshExp,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Access token refreshed successfully',
            'access_token' => $newAccessToken,
            'refresh_token' => $newRefreshToken,
            'access_expires_at' => $newAccessExp->toIso8601String(),
            'refresh_expires_at' => $newRefreshExp->toIso8601String(),
            'token_type' => 'bearer'
        ]);
    }

    /**
     * Validate Access Token for API requests
     */
    public static function validateToken($token)
    {
        $record = SessionTokenModel::findByAccessToken($token);

        if (!$record)
            return null;
        if ($record->access_expires_at->isPast())
            return null;

        return $record->user_id;
    }

    private function accessTokenLifetimeMinutes(): int
    {
        return max(1, (int) config('auth.token_lifetimes.access_minutes', 60));
    }

    private function refreshTokenLifetimeDays(): int
    {
        return max(1, (int) config('auth.token_lifetimes.refresh_days', 90));
    }

    /**
     * Logout / revoke tokens
     */
    public function revoke(Request $request)
    {
        $request->validate([
            'access_token' => 'nullable|string',
            'device_token' => 'nullable|string',
            'user_id' => 'nullable|string',
        ]);

        if (!$request->filled('access_token')) {
            return response()->json([
                'status' => 'error',
                'message' => 'access_token is required'
            ], 422);
        }

        $recordId = SessionTokenModel::findByAccessToken($request->access_token)?->getKey();
        $record = $recordId ? SessionTokenModel::find($recordId) : null;
        if ($record && ! $this->revocations->revoke($record, 'logout')) {
            return response()->json(['status' => 'error', 'message' => 'Session revocation is temporarily unavailable'], 503);
        }

        DB::transaction(function () use ($request) {
            $recordId = SessionTokenModel::findByAccessToken($request->access_token)?->getKey();
            $record = $recordId
                ? SessionTokenModel::whereKey($recordId)->lockForUpdate()->first()
                : null;

            $deviceToken = $request->input('device_token')
                ?: $request->header('Device-Token')
                ?: $record?->device_id;
            $userId = $record?->user_id;

            if ($userId && $deviceToken) {
                $this->stopDevicePlayback($userId, $deviceToken);
            }

            if ($record) {
                $record->delete();
            }
        });

        return response()->json(['status' => 'success', 'message' => 'Logged out successfully']);
    }

    private function stopDevicePlayback($userId, string $deviceToken): void
    {
        $device = Devices::where('user_id', $userId)
            ->where('device_token', $deviceToken)
            ->lockForUpdate()
            ->first();

        if (!$device) {
            return;
        }

        ActiveStream::where('device_id', $device->id)
            ->where('status', 'active')
            ->update([
                'status' => 'stopped',
                'last_ping' => now(),
            ]);

        // Logout revokes authentication and stops the current stream, but it
        // does not release the plan's persistent device entitlement. Entitled
        // devices are reset only by subscription renewal/device management.
        $device->update(['last_activity' => now()]);
    }
}
