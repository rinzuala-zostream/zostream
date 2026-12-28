<?php

namespace App\Http\Controllers;

use App\Http\Middleware\IdleSessionMiddleware;
use App\Models\New\ActiveStream;
use App\Models\New\Devices;
use App\Models\SessionTokenModel;
use App\Services\SessionRevocationService;
use App\Support\AdminAccess;
use Carbon\Carbon;
use DB;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class TokenController extends Controller
{
    public function __construct(
        private readonly AdminAccess $adminAccess,
        private readonly IdleSessionMiddleware $idleSession,
        private readonly SessionRevocationService $revocations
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
            'refresh_token' => 'required|string|max:255',
        ]);

        $refreshToken = $request->string('refresh_token')->toString();

        // Both rotation and lost-response recovery must serialize on the same row.
        return DB::transaction(function () use ($request, $refreshToken) {
            $digest = SessionTokenModel::digest($refreshToken);
            // Locate without range locks, then lock/revalidate by primary key.
            // A missing legacy index must not turn rotation into a table-wide lock.
            $recordId = SessionTokenModel::refreshTokenQuery($refreshToken)
                ->orWhere('previous_refresh_token', $digest)->value('id');
            $record = $recordId ? SessionTokenModel::whereKey($recordId)->lockForUpdate()->first() : null;

            if (! $record || ! (
                hash_equals((string) $record->refresh_token, $digest)
                || (! str_starts_with((string) $record->refresh_token, 'sha256:')
                    && hash_equals((string) $record->refresh_token, $refreshToken))
                || hash_equals((string) $record->previous_refresh_token, $digest)
            )) {
                return $this->refreshError('INVALID_REFRESH_TOKEN', 'Invalid refresh token');
            }
            if (in_array($record->revocation_state, ['revoking', 'revoked'], true)) {
                return $this->refreshError('SESSION_REVOKED', 'Session revoked');
            }
            if ($record->refresh_expires_at->isPast()) {
                if (! $this->revocations->revoke($record, 'refresh_expired')) {
                    return $this->refreshError('SESSION_UNAVAILABLE', 'Session revocation is temporarily unavailable', 503);
                }

                return $this->refreshError('REFRESH_TOKEN_EXPIRED', 'Refresh token expired');
            }
            if ($this->adminAccess->isAdmin((string) $record->user_id) && $this->idleSession->isExpired($record)) {
                if (! $this->revocations->revoke($record, 'idle_expired')) {
                    return $this->refreshError('SESSION_UNAVAILABLE', 'Session revocation is temporarily unavailable', 503);
                }

                return $this->refreshError('SESSION_EXPIRED', 'Administrator session expired due to inactivity. Please sign in again.', 401);
            }

            // Do not bind to IP: a mobile connection may change networks mid-call.
            // Legacy clients without Device-Token still use the same token API.
            $context = hash('sha256', json_encode([
                $request->header('X-Client-Platform', ''),
                $request->header('Device-Token', ''),
            ]));
            if (hash_equals((string) $record->previous_refresh_token, $digest)) {
                if (! $record->refresh_recovery_expires_at || $record->refresh_recovery_expires_at->lte(now())) {
                    return $this->refreshError('INVALID_REFRESH_TOKEN', 'Invalid refresh token');
                }
                $recovery = $record->refresh_recovery;
                if (! is_array($recovery) || ! hash_equals($recovery['context'] ?? '', $context)) {
                    return $this->refreshError('INVALID_REFRESH_TOKEN', 'Invalid refresh token');
                }

                // Replay exactly the committed pair, without extending either deadline.
                return response()->json($recovery['response'])->header('Cache-Control', 'no-store');
            }

            $newAccessToken = hash('sha256', Str::random(60));
            $newRefreshToken = hash('sha256', Str::random(60));
            $newAccessExp = Carbon::now()->addMinutes($this->accessTokenLifetimeMinutes());
            $newRefreshExp = Carbon::now()->addDays($this->refreshTokenLifetimeDays());
            $payload = [
                'status' => 'success',
                'message' => 'Access token refreshed successfully',
                'access_token' => $newAccessToken,
                'refresh_token' => $newRefreshToken,
                'access_expires_at' => $newAccessExp->toIso8601String(),
                'refresh_expires_at' => $newRefreshExp->toIso8601String(),
                'token_type' => 'bearer',
            ];
            $record->update([
                'access_token' => SessionTokenModel::digest($newAccessToken),
                'refresh_token' => SessionTokenModel::digest($newRefreshToken),
                'access_expires_at' => $newAccessExp,
                'refresh_expires_at' => $newRefreshExp,
                'previous_refresh_token' => $digest,
                // Encrypted at rest with APP_KEY; deleted with the session.
                'refresh_recovery' => ['context' => $context, 'response' => $payload],
                'refresh_recovery_expires_at' => now()->addSeconds(120),
            ]);

            return response()->json($payload)->header('Cache-Control', 'no-store');
        });
    }

    private function refreshError(string $code, string $message, int $status = 403)
    {
        return response()->json(['status' => 'error', 'code' => $code, 'message' => $message], $status)
            ->header('Cache-Control', 'no-store');
    }

    /**
     * Validate Access Token for API requests
     */
    public static function validateToken($token)
    {
        $record = SessionTokenModel::findByAccessToken($token);

        if (! $record) {
            return null;
        }
        if ($record->access_expires_at->isPast()) {
            return null;
        }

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

        if (! $request->filled('access_token')) {
            return response()->json([
                'status' => 'error',
                'message' => 'access_token is required',
            ], 422);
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

        if (! $device) {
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
