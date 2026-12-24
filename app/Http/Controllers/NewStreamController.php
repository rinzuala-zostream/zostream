<?php

namespace App\Http\Controllers;

use App\Http\Controllers\New\MovieController;
use App\Http\Controllers\Api\V4\AdServingController;
use App\Models\MovieModel;
use App\Models\New\Episode;
use App\Models\New\PaymentHistory;
use DB;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Carbon\Carbon;
use App\Models\New\Plan;
use App\Models\New\Subscription;
use App\Models\New\Devices;
use App\Models\New\ActiveStream;
use App\Models\New\StreamEvent;
use App\Models\SessionTokenModel;
use App\Services\SessionRevocationService;
use App\Services\HolidayFreeAccess;
use Log;

class NewStreamController extends Controller
{
    protected $streamTimeout;
    protected $lockTTL = 30000; // milliseconds

    public $movieController;
    public $hlsFolderController;
    public $watchPositionController;
    public $adServingController;
    private ?SessionRevocationService $sessionRevocations = null;

    public function __construct(HlsFolderController $hlsFolderController, MovieController $movieController, WatchPositionController $watchPositionController, AdServingController $adServingController, ?SessionRevocationService $sessionRevocations = null)
    {
        $this->streamTimeout = max(60, (int) config('playback.stream_timeout_seconds', 500));
        $this->hlsFolderController = $hlsFolderController;
        $this->movieController = $movieController;
        $this->watchPositionController = $watchPositionController;
        $this->adServingController = $adServingController;
        $this->sessionRevocations = $sessionRevocations;
    }

    // 🧩 Start streaming

    public function start(Request $request)
    {
        $rawSubscriptionId = $request->input('subscription_id');
        $subscriptionId = filled($rawSubscriptionId) && (int) $rawSubscriptionId > 0
            ? (int) $rawSubscriptionId
            : null;
        $deviceToken = $request->header('Device-Token');
        $movieId = $request->input('movie_id');
        $seasonId = $request->input('season_id'); //This is optional and only used for rent whole episodes of season
        $contentType = strtolower(trim((string) $request->input('type')));
        $movieType = $contentType;
        $contentKey = trim((string) $movieId);
        $contentId = filled($movieId) && is_numeric($movieId) ? (int) $movieId : null;
        $userId = $request->input('user_id');
        $platform = strtolower(trim((string) $request->input('platform')));
        // Native Mac AVPlayer opts into the same media preparation as iOS.
        // Keep macOS Electron on DASH and retain desktop identity/access checks.
        $prefersHls = $platform === 'ios' || (
            $platform === 'macos'
            && $request->input('device_type') === 'desktop'
            && $request->input('playback_format') === 'hls'
        );

        $isPPV = false;
        $requiresSubscription = false;
        $movie = null;

        if ($contentKey === '' || !in_array($contentType, ['movie', 'episode'], true)) {
            return response()->json([
                'status' => 'error',
                'title' => 'Invalid Content',
                'message' => 'A valid movie or episode is required to start playback.',
            ], 422);
        }

        $movie = $this->findContent($contentType, $contentKey);
        if (!$movie) {
            return response()->json([
                'status' => 'error',
                'title' => 'Content Not Found',
                'message' => 'The requested movie or episode is unavailable.',
            ], 404);
        }
        $resolvedContentId = (string) $movie->id;

        $isPPV = (bool) ($movie->isPayPerView ?? false);
        $requiresSubscription = (bool) ($movie->isPremium ?? false) && !$isPPV
            && !app(HolidayFreeAccess::class)->allows($movie);

        if (!$deviceToken || !$userId) {
            return response()->json([
                'status' => 'error',
                'title' => 'Missing Information',
                'message' => 'Some required details are missing. Please try again or restart the app.'
            ], 400);
        }

        // A full-season QR also covers premium episodes that are not sold individually.
        $preApprovedQrGrant = null;
        if ($requiresSubscription && $contentType === 'episode') {
            $grantDevice = Devices::where('user_id', $userId)->where('device_token', $deviceToken)->first();
            if ($grantDevice) {
                $preApprovedQrGrant = $this->qrRentalForContent($grantDevice, $contentType, $resolvedContentId, $movie->season_id);
            }
            if ($preApprovedQrGrant) {
                $isPPV = true;
                $requiresSubscription = false;
            }
        }

        // 🔥 Default values for PPV
        $subscription = null;
        $plan = null;
        $limit = 1;
        $type = strtolower(trim((string) $request->input('device_type', '')));

        // =========================
        // ✅ SUBSCRIPTION FLOW ONLY
        // =========================
        if ($requiresSubscription) {

            // 2️⃣ Subscription check
            $subscription = Subscription::find($subscriptionId);

            if (!$subscription) {
                return response()->json([
                    'status' => 'error',
                    'title' => 'Subscription Not Found',
                    'message' => 'We could not find an active subscription for your account. Please subscribe to continue watching.'
                ], 404);
            }

            if (!hash_equals((string) $subscription->user_id, (string) $userId)) {
                return response()->json([
                    'status' => 'error',
                    'title' => 'Subscription Access Denied',
                    'message' => 'This subscription does not belong to your account.',
                ], 403);
            }

            if (! $subscription->isActive() || !$subscription->is_active) {
                return response()->json([
                    'status' => 'error',
                    'title' => 'Subscription Expired',
                    'message' => 'Your subscription has expired. Please renew your plan to continue watching.'
                ], 403);
            }

            // 3️⃣ Plan check
            $plan = Plan::find($subscription->plan_id);

            if (!$plan) {
                return response()->json([
                    'status' => 'error',
                    'title' => 'Plan Information Unavailable',
                    'message' => 'We’re unable to retrieve your subscription plan right now. Please try again later.'
                ], 500);
            }

            $planType = strtolower(trim((string) $plan->device_type));
            $requestedType = $type;

            if ($requestedType && $planType !== $requestedType) {
                return response()->json([
                    'status' => 'error',
                    'title' => 'Invalid Plan for This Device',
                    'message' => 'Your current subscription does not support this device type.'
                ], 403);
            }

            $limit = max(1, (int) ($plan->device_limit ?? 1));
            $type = $planType;

            Devices::where('subscription_id', $subscriptionId)
                ->where('user_id', $subscription->user_id)
                ->where('device_type', $type)
                ->where('is_owner_device', true)
                ->where('status', '!=', 'blocked')
                ->update([
                    'status' => 'active',
                    'last_activity' => now(),
                ]);
        }

        // 1️⃣ Device check
        $deviceQuery = Devices::where('device_token', $deviceToken)
            ->where('user_id', $userId);

        if ($requiresSubscription) {
            $deviceQuery
                ->where('subscription_id', $subscriptionId)
                ->where('device_type', $type);
        }

        $device = $deviceQuery->first();

        if (!$device && $requiresSubscription) {
            $existingDevice = Devices::where('device_token', $deviceToken)
                ->where('user_id', $userId)
                ->where('device_type', $type)
                ->first();

            if ($existingDevice) {
                $existingDevice->update([
                    'subscription_id' => $subscriptionId,
                    'last_activity' => now(),
                    'status' => $existingDevice->status ?: 'inactive',
                ]);

                $device = $existingDevice->fresh();
            }
        }

        if (!$device) {
            Log::warning('Start stream device not recognized', [
                'device_token_hash' => hash('sha256', (string) $deviceToken),
                'subscription_id' => $subscriptionId,
                'requires_subscription' => $requiresSubscription,
                'movie_id' => $movieId,
                'season_id' => $seasonId,
                'type' => $movieType,
                'user_id' => $userId,
                'platform' => $platform,
                'ip' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            return response()->json([
                'status' => 'error',
                'code' => 'DEVICE_REVOKED',
                'title' => 'Device Access Changed',
                'message' => 'This device is no longer linked to your current plan. Please sign in again on this device to continue watching.'
            ], 404);
        }

        if (!$type) {
            $type = strtolower(trim((string) $device->device_type));
        }

        if ($isPPV) {
            $baseQuery = PaymentHistory::where('user_id', $userId)
                ->where('status', 'success')
                ->where('expiry_date', '>', now())
                ->where('device_type', $device->device_type)
                ->where('app_payment_type', 'ppv'); // if you store this

            $rental = null;

            if ($seasonId && $movieType === 'episode') {
                // First check if whole season is rented
                $rental = (clone $baseQuery)
                    ->where('movie_id', $seasonId)
                    ->latest('payment_date')
                    ->latest('created_at')
                    ->first();

                // If not, check individual episode/movie
                if (!$rental) {
                    $rental = (clone $baseQuery)
                        ->where('movie_id', $movieId)
                        ->latest('payment_date')
                        ->latest('created_at')
                        ->first();
                }
            } else {
                // Check direct movie/episode rental
                $rental = (clone $baseQuery)
                    ->where('movie_id', $movieId)
                    ->latest('payment_date')
                    ->latest('created_at')
                    ->first();
            }

            $qrGrant = $preApprovedQrGrant ?? $this->qrRentalForContent(
                $device, $contentType, $resolvedContentId, $contentType === 'episode' ? $movie->season_id : null
            );
            $hasQrGrant = $qrGrant !== null;
            if ($hasQrGrant) {
                $rental = $qrGrant;
            }
            if ($rental && $rental->payment_gateway === 'admin_grant' && !$hasQrGrant) {
                return response()->json([
                    'status' => 'error',
                    'title' => 'PPV Device Locked',
                    'message' => 'This QR rental is only available on its selected, unblocked device.',
                ], 403);
            }

            if (!$rental) {
                return response()->json([
                    'status' => 'error',
                    'title' => 'Access Denied',
                    'message' => 'You do not have access to this content. Please rent it to start streaming.'
                ], 403);
            }

            if (!$device || (!$device->is_owner_device && !$hasQrGrant)) {
                return response()->json([
                    'status' => 'error',
                    'title' => 'Permission Denied',
                    'message' => 'Only the owner device can start a PPV stream.'
                ], 403);
            }

            if (!$this->isPpvRentalAllowedOnDevice($rental, $device, $deviceToken)) {
                return response()->json([
                    'status' => 'error',
                    'title' => 'PPV Device Locked',
                    'message' => 'This rental is only available on the device that purchased it. Please rent this content on this device to start streaming.'
                ], 403);
            }
        }

        $streamToken = null;
        $currentActiveSeats = 0;
        $remainingSlots = 0;
        $deviceActivatedByStart = false;

        DB::beginTransaction();

        try {
            $device = Devices::whereKey($device->id)
                ->where('user_id', $userId)
                ->lockForUpdate()
                ->first();

            if (!$device) {
                DB::rollBack();

                return response()->json([
                    'status' => 'error',
                    'code' => 'DEVICE_REVOKED',
                    'title' => 'Device Access Changed',
                    'message' => 'This device is no longer linked to your account.',
                ], 403);
            }

            if ($device->status === 'blocked') {
                DB::rollBack();

                return response()->json([
                    'status' => 'error',
                    'code' => 'DEVICE_REVOKED',
                    'title' => 'Device Access Changed',
                    'message' => 'This device is blocked.',
                ], 403);
            }

            // =========================
            // ✅ SUBSCRIPTION STREAM LOGIC ONLY
            // =========================
            if ($requiresSubscription) {
                $subscription = Subscription::whereKey($subscriptionId)
                    ->lockForUpdate()
                    ->first();

                if (
                    !$subscription
                    || !hash_equals((string) $subscription->user_id, (string) $userId)
                    || !$subscription->is_active
                    || !$subscription->end_at
                    || ! $subscription->isActive()
                ) {
                    DB::rollBack();

                    return response()->json([
                        'status' => 'error',
                        'title' => 'Subscription Access Denied',
                        'message' => 'Your subscription is unavailable or no longer active.',
                    ], 403);
                }

                $revokedDeviceIds = ActiveStream::query()
                    ->join('n_devices', 'n_active_streams.device_id', '=', 'n_devices.id')
                    ->leftJoin('session_tokens', function ($join) use ($subscription) {
                        $join->on('session_tokens.device_id', '=', 'n_devices.device_token')
                            ->where('session_tokens.user_id', '=', $subscription->user_id)
                            ->where('session_tokens.refresh_expires_at', '>', now());
                    })
                    ->where('n_active_streams.subscription_id', $subscriptionId)
                    ->where('n_active_streams.device_type', $type)
                    ->where('n_active_streams.status', 'active')
                    ->where('n_devices.user_id', $subscription->user_id)
                    ->whereNull('session_tokens.id')
                    ->pluck('n_active_streams.device_id')
                    ->filter()
                    ->unique()
                    ->values();

                if ($revokedDeviceIds->isNotEmpty()) {
                    ActiveStream::where('subscription_id', $subscriptionId)
                        ->whereIn('device_id', $revokedDeviceIds)
                        ->where('status', 'active')
                        ->update([
                            'status' => 'stopped',
                            'last_ping' => now(),
                        ]);

                }

                // The account owner permanently occupies one device slot for
                // this plan/device type. Playback stop or timeout must never
                // deactivate an entitled device.
                $device->refresh();

                $activeDeviceCount = Devices::where('subscription_id', $subscriptionId)
                    ->where('user_id', $subscription->user_id)
                    ->where('device_type', $type)
                    ->where('status', 'active')
                    ->lockForUpdate()
                    ->count();
                $currentDeviceIsActive = strtolower(trim((string) $device->status)) === 'active';

                // Keep an active entitlement's activity timestamp current,
                // without releasing it when playback later stops.
                if ($currentDeviceIsActive) {
                    $device->update([
                        'last_activity' => now(),
                    ]);
                }

                // 6️⃣ Device status
                $dbStatus = strtolower(trim((string) $device->status));

                if ($dbStatus === '') {
                    $dbStatus = 'inactive';
                }

                if (!in_array($dbStatus, ['active', 'inactive', 'blocked'], true)) {
                    DB::rollBack();

                    return response()->json([
                        'status' => 'error',
                        'title' => 'Device Status Error',
                        'message' => 'This device is in an invalid state. Please sign in again.'
                    ], 409);
                }

                if ($dbStatus === 'blocked') {
                    DB::rollBack();

                    return response()->json([
                        'status' => 'error',
                        'code' => 'DEVICE_REVOKED',
                        'title' => 'Device Access Changed',
                        'message' => 'This device was removed from your current plan after renewal. Please sign in again on this device to continue watching.'
                    ], 403);
                }

                // 7️⃣ Enforce device limit
                if (!$currentDeviceIsActive && $activeDeviceCount >= $limit) {
                    DB::rollBack();

                    return response()->json([
                        'status' => 'error',
                        'title' => 'Device Limit Reached',
                        'message' => 'You have reached the maximum number of devices allowed for your plan.'
                    ], 409);
                }

                // 8️⃣ Claim seat
                if ($dbStatus === 'inactive') {
                    $device->update(['status' => 'active']);
                    $activeDeviceCount++;
                    $deviceActivatedByStart = !$device->is_owner_device;
                }

                $currentActiveSeats = $activeDeviceCount;
                $remainingSlots = max(0, $limit - $activeDeviceCount);
            }

            // 9️⃣ Start stream (COMMON for both)
            $streamKey = [
                'subscription_id' => $requiresSubscription ? $subscriptionId : null,
                'device_id' => $device->id
            ];

            $existingStream = ActiveStream::where($streamKey)
                ->lockForUpdate()
                ->first();

            // Every playback attempt gets a fresh token. A delayed stop request from
            // an older player can then no longer stop the current attempt.
            $streamToken = Str::uuid()->toString();

            $streamValues = [
                'device_type' => $type,
                'content_type' => $contentType,
                'content_id' => $contentId,
                'content_key' => $contentKey,
                'stream_token' => $streamToken,
                'started_at' => now(),
                'last_ping' => now(),
                'status' => 'active'
            ];

            if ($existingStream) {
                $existingStream->update($streamValues);
            } else {
                ActiveStream::create(array_merge($streamKey, $streamValues));
            }

            DB::commit();

            // Every successful start request represents a new playback attempt.
            // Count it immediately, including repeat watches by the same user.
            // Use the original movie ID here because content IDs may be UUIDs or
            // other strings that cannot be stored in n_active_streams.content_id.
            $this->incrementContentViews($contentType, $movieId);

        } catch (\Exception $e) {

            DB::rollBack();
            Log::error('Unable to start playback session', [
                'user_id' => $userId,
                'device_id' => $device?->id,
                'subscription_id' => $subscriptionId,
                'content_type' => $contentType,
                'content_key' => $contentKey,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'status' => 'error',
                'title' => 'Stream Error',
                'message' => 'Unable to start stream. Please try again.',
            ], 500);
        }

        // 🔟 Movie links (UNCHANGED)
        $movieLinks = null;
        $watchPosition = 0;
        $streamDebug = [];

        if ($movieId) {
            $req = new Request();
            $req->merge(['type' => $movieType]);

            $movieResponse = $this->movieController->getLink($req, $resolvedContentId);
            $movieData = $movieResponse->getData(true);
            $streamDebug = [
                'requested_movie_id' => $movieId,
                'resolved_content_id' => $resolvedContentId,
                'content_type' => $movieType,
                'platform' => $platform,
                'get_link_status' => $movieData['status'] ?? null,
                'get_link_message' => $movieData['message'] ?? null,
            ];

            if (($movieData['status'] ?? null) === 'success') {
                $links = $movieData['links'] ?? [];
                $title = $movieData['title'] ?? null;
                $streamDebug['link_keys'] = is_array($links) ? array_keys($links) : gettype($links);

                $url = null;

                // movie format: links => ['url' => '...']
                if (isset($links['url']) || isset($links['hls_url']) || isset($links['dash_url'])) {
                    if ($prefersHls) {
                        $url = $links['hls_url'] ?? $links['url'] ?? $links['dash_url'] ?? null;
                    } else {
                        $url = $links['dash_url'] ?? $links['url'] ?? $links['hls_url'] ?? null;
                    }
                }

                // episode format: links => [ ['url' => '...'], ... ]
                if (!$url && is_array($links) && !empty($links)) {
                    foreach ($links as $item) {
                        if (!empty($item['url'])) {
                            $url = $item['url'];
                            break;
                        }
                    }
                }

                if ($url) {
                    $streamDebug['selected_url_preview'] = mb_substr((string) $url, 0, 180);
                    if ($prefersHls) {
                        $normalizedUrl = strtolower($url);
                        $streamUrl = str_contains($normalizedUrl, 'm3u8') ? $url : null;
                        $streamDebug['selected_url_kind'] = str_contains($normalizedUrl, 'm3u8')
                            ? 'hls'
                            : (str_contains($normalizedUrl, '.mpd') ? 'mpd' : 'direct');

                        if (!$streamUrl) {
                            $fakeReq = Request::create('', 'GET', ['url' => $url]);

                            $hlsResponse = $this->hlsFolderController->check($fakeReq);
                            $hlsData = $hlsResponse->getData(true);
                            $streamDebug['hls_status_code'] = $hlsResponse->getStatusCode();
                            $streamDebug['hls_status'] = $hlsData['status'] ?? null;
                            $streamDebug['hls_message'] = $hlsData['message'] ?? null;
                            $streamDebug['hls_source'] = $hlsData['data']['source'] ?? null;
                            $streamDebug['hls_full_path'] = $hlsData['data']['full_path'] ?? null;
                            $streamDebug['hls_master_exists'] = (bool) ($hlsData['data']['master_m3u8'] ?? null);
                            $streamDebug['hls_stdout_preview'] = mb_substr((string) ($hlsData['data']['log']['stdout'] ?? ''), 0, 300);
                            $streamDebug['hls_stderr_preview'] = mb_substr((string) ($hlsData['data']['log']['stderr'] ?? ''), 0, 300);

                            $streamUrl = $hlsData['data']['stream_url'] ?? null;
                        }

                        // AVPlayer can handle HLS and normal progressive media URLs.
                        // Do not fail every iOS playback just because a direct file has
                        // not been mirrored into the HLS folder yet. DASH/MPD is still
                        // excluded because native AVPlayer cannot play it directly.
                        if (!$streamUrl && !str_contains($normalizedUrl, '.mpd')) {
                            $streamUrl = $url;
                        }

                        if ($streamUrl) {
                            $movieLinks = [
                                'title' => $title,
                                'links' => $streamUrl
                            ];
                        }
                    } else {
                        $mpdUrl = $this->resolveMpdUrl($url)['url'] ?? null;

                        if ($mpdUrl) {
                            $movieLinks = [
                                'title' => $title,
                                'links' => $mpdUrl
                            ];
                        }
                    }
                }

                $watchRequest = Request::create('', 'GET', [
                    'userId' => $userId,
                    'movieId' => $movieId,
                    'isAgeRestricted' => 'false',
                ]);

                $watchResponse = $this->watchPositionController->getWatchPosition($watchRequest);

                if ($watchResponse && method_exists($watchResponse, 'getContent')) {
                    $watchData = json_decode($watchResponse->getContent(), true);

                    if (is_array($watchData) && ($watchData['status'] ?? null) === 'success') {
                        $watchPosition = $watchData['watchPosition'] ?? 0;
                    }
                }
            }
        }

        if (!$movieLinks) {
            $failedStream = ActiveStream::where('stream_token', $streamToken)
                ->where('device_id', $device->id)
                ->first();

            if ($failedStream) {
                $failedStream->update([
                    'status' => 'stopped',
                    'last_ping' => now(),
                ]);
            }
            if ($deviceActivatedByStart && !$device->is_owner_device) {
                $device->update([
                    'status' => 'inactive',
                    'last_activity' => now(),
                ]);
            }

            $payload = [
                'status' => 'error',
                'title' => 'Playback Unavailable',
                'message' => 'A playable stream is not available for this content right now.',
            ];

            if (config('app.debug')) {
                $payload['debug'] = $streamDebug;
            }

            return response()->json($payload, 503);
        }

        // Optional delivery plan. Existing start-stream keys remain unchanged, and
        // clients that do not understand `ads` simply ignore it.
        $ads = $this->streamAds(
            $platform,
            (string) $request->input('device_type', 'mobile'),
            (string) $userId,
            $prefersHls,
        );

        return response()->json([
            'status' => 'success',
            'stream_token' => $streamToken,
            'analytics' => [
                'session_id' => $streamToken,
                'schema_version' => 1,
            ],
            'max_quality' => $plan->quality ?? 'FULL_HD',
            'current_active' => $currentActiveSeats,
            'device_limit' => $limit,
            'watch_position' => $watchPosition,
            'remaining_slots' => $remainingSlots,
            'movie_links' => $movieLinks,
            'ads' => $ads,
        ]);
    }

    private function streamAds(string $platform, string $deviceType, string $userId, bool $prefersHls = false): array
    {
        $platform = $platform ?: 'android';
        $deviceType = $deviceType ?: 'mobile';
        $ads = [];
        $maxAdsPerStream = 2;

        foreach (['pre_roll', 'mid_roll', 'post_roll'] as $placement) {
            if (count($ads) >= $maxAdsPerStream) {
                break;
            }

            try {
                $request = Request::create('/api/v4/ads/serve', 'GET', [
                    'placement' => $placement,
                    'platform' => $platform,
                    'playback_format' => $prefersHls ? 'hls' : null,
                ], [], [], [
                    'HTTP_X_CLIENT_PLATFORM' => $platform,
                    'HTTP_X_DEVICE_TYPE' => $deviceType,
                ]);
                $request->attributes->set('auth_user_id', $userId);
                $payload = $this->adServingController->serve($request)->getData(true);
                if (($payload['success'] ?? false) && !empty($payload['data'])) {
                    $ads[$placement] = $payload['data'];
                }
            } catch (\Throwable $exception) {
                Log::warning('Start stream ad planning failed.', ['placement' => $placement, 'error' => $exception->getMessage()]);
            }
        }

        return $ads;
    }

    // 🔁 Ping stream
    public function ping(Request $request)
    {
        // Keep the legacy heartbeat response, but never acknowledge a known
        // session whose entitlement was revoked by an admin edit or plan switch.
        $knownStream = ActiveStream::with(['device', 'subscription.plan'])
            ->where('stream_token', trim((string) $request->input('stream_token')))->first();
        if ($knownStream) {
            $device = $knownStream->device;
            $subscription = $knownStream->subscription;
            $revoked = $knownStream->status !== 'active' || ! $device || $device->status === 'blocked';
            if ($request->filled('auth_user_id') && $device
                && (string) $device->user_id !== (string) $request->input('auth_user_id')) $revoked = true;
            $requestDevice = $request->header('Device-Token') ?: $request->input('auth_device_id');
            if ($requestDevice && $device && ! hash_equals((string) $device->device_token, (string) $requestDevice)) $revoked = true;
            // Free promotional sessions have no subscription attached. Re-read
            // original content flags so cached client flags cannot extend the offer.
            if (! $knownStream->subscription_id && $knownStream->content_type && ($knownStream->content_key || $knownStream->content_id)) {
                $content = $this->findContent(
                    $knownStream->content_type,
                    (string) ($knownStream->content_key ?: $knownStream->content_id)
                );
                if (! $content || ($content->isPremium && ! $content->isPayPerView
                    && ! app(HolidayFreeAccess::class)->allows($content))) {
                    $revoked = true;
                }
            }
            if ($knownStream->subscription_id) {
                $revoked = $revoked || ! $subscription || ! $subscription->isActive()
                    || ! $subscription->plan
                    || (int) $device?->subscription_id !== (int) $knownStream->subscription_id
                    || strtolower((string) $device?->device_type) !== strtolower((string) $subscription->plan?->device_type);
            }
            if ($revoked) {
                return response()->json([
                    'status' => 'error', 'code' => 'SUBSCRIPTION_CHANGED',
                    'title' => 'Playback Access Changed',
                    'message' => 'This playback session is no longer active. Restart playback with your current plan.',
                ], 403);
            }
        }
        return response()->json([
            'status' => 'success',
            'message' => 'Streaming session is active.',
            'stream_token' => trim((string) $request->input('stream_token')),
        ]);

        /*
        $deviceToken = $request->header('Device-Token');
        $streamToken = trim((string) $request->input('stream_token'));
        $rawSubscriptionId = $request->input('subscription_id');
        $subscriptionId = filled($rawSubscriptionId) && (int) $rawSubscriptionId > 0
            ? (int) $rawSubscriptionId
            : null;
        $movieId = $request->input('movie_id');
        $contentType = strtolower(trim((string) $request->input('type')));
        $movieType = $contentType;
        $contentKey = trim((string) $movieId);
        $contentId = filled($movieId) && is_numeric($movieId) ? (int) $movieId : null;

        if (
            !$deviceToken
            || $streamToken === ''
            || $contentKey === ''
            || !in_array($contentType, ['movie', 'episode'], true)
        ) {
            return response()->json([
                'status' => 'error',
                'title' => 'Invalid Heartbeat',
                'message' => 'The playback session details are incomplete.',
            ], 422);
        }

        // 1️⃣ Device check
        $deviceQuery = Devices::where('device_token', $deviceToken)
            ->where('user_id', $request->input('auth_user_id'));

        $device = $deviceQuery->first();

        if (!$device) {
            return response()->json([
                'status' => 'error',
                'code' => 'DEVICE_REVOKED',
                'title' => 'Device Access Changed',
                'message' => 'This device is no longer linked to your current plan. Please sign in again on this device to continue watching.'
            ], 404);
        }

        if ($device->status === 'blocked') {
            return response()->json([
                'status' => 'error',
                'code' => 'DEVICE_REVOKED',
                'title' => 'Device Access Changed',
                'message' => 'This device was removed from your current plan after renewal. Please sign in again on this device to continue watching.'
            ], 403);
        }

        // 🔹 Stream check
        $streamQuery = ActiveStream::where('stream_token', $streamToken)
            ->where('device_id', $device->id)
            ->where('status', 'active');

        $stream = $streamQuery->first();
        $timeout = now()->subSeconds($this->streamTimeout);

        if (!$stream) {
            // A superseded start response or delayed stop can leave the player with
            // an old token. Recover only a fresh, still-active session belonging to
            // the authenticated device and the exact same content.
            $recoveryQuery = ActiveStream::where('device_id', $device->id)
                ->where('content_type', $contentType)
                ->where('content_key', $contentKey)
                ->where('status', 'active')
                ->where('last_ping', '>=', $timeout);

            if ($subscriptionId) {
                $recoveryQuery->where(function ($query) use ($subscriptionId) {
                    $query->where('subscription_id', $subscriptionId)
                        ->orWhereNull('subscription_id');
                });
            }

            $stream = $recoveryQuery->latest('last_ping')->first();

            if ($stream) {
                $stream->update([
                    'last_ping' => now(),
                ]);

                Log::info('Stream ping session recovered', [
                    'requested_stream_token_hash' => hash('sha256', $streamToken),
                    'recovered_stream_token_hash' => hash('sha256', (string) $stream->stream_token),
                    'device_id' => $device->id,
                    'subscription_id' => $subscriptionId,
                    'content_type' => $contentType,
                    'content_id' => $contentId,
                ]);
            }
        }

        if (!$stream) {
            $activeDeviceStream = ActiveStream::where('device_id', $device->id)
                ->where('status', 'active')
                ->latest('last_ping')
                ->first();

            Log::warning('Stream ping session expired', [
                'stream_token_hash' => hash('sha256', $streamToken),
                'device_token_hash' => hash('sha256', (string) $deviceToken),
                'device_id' => $device->id,
                'subscription_id' => $subscriptionId,
                'movie_id' => $movieId,
                'type' => $movieType,
                'content_type' => $contentType,
                'content_id' => $contentId,
                'active_device_stream_token_hash' => $activeDeviceStream
                    ? hash('sha256', (string) $activeDeviceStream->stream_token)
                    : null,
                'active_device_stream_content_type' => $activeDeviceStream?->content_type,
                'active_device_stream_content_id' => $activeDeviceStream?->content_id,
                'active_device_stream_last_ping' => $activeDeviceStream?->last_ping,
            ]);

            return response()->json([
                'status' => 'error',
                'title' => 'Session Expired',
                'message' => 'Your streaming session has expired or is invalid. Please restart playback to continue watching.'
            ], 403);
        }

        if ($stream->last_ping && $stream->last_ping->lt($timeout)) {
            $stream->update([
                'status' => 'expired',
                'last_ping' => now(),
            ]);

            return response()->json([
                'status' => 'error',
                'title' => 'Session Expired',
                'message' => 'Your streaming session expired. Please restart playback.',
            ], 403);
        }

        if ($subscriptionId && $stream->subscription_id && (int) $stream->subscription_id !== $subscriptionId) {
            return response()->json([
                'status' => 'error',
                'title' => 'Session Mismatch',
                'message' => 'This heartbeat does not match the active subscription session.',
            ], 403);
        }

        if ($stream->subscription_id) {
            $subscription = Subscription::whereKey($stream->subscription_id)
                ->where('user_id', $request->input('auth_user_id'))
                ->where('is_active', true)
                ->first();

            if (!$subscription || ! $subscription->isActive()) {
                $stream->update([
                    'status' => 'stopped',
                    'last_ping' => now(),
                ]);
                return response()->json([
                    'status' => 'error',
                    'title' => 'Subscription Unavailable',
                    'message' => 'Your subscription is no longer active.',
                ], 403);
            }
        }

        if (!$this->streamMatchesContent($stream, $contentType, $contentKey)) {
            return response()->json([
                'status' => 'error',
                'title' => 'Session Mismatch',
                'message' => 'This heartbeat does not match the active content.',
            ], 403);
        }

        $now = now();

        // Clients heartbeat every 20 seconds. Keep acknowledging every valid
        // heartbeat, but coalesce persistence so simultaneous/retried requests
        // cannot all write the same rows from stale model state.
        $heartbeatCutoff = $now->copy()->subSeconds(
            max(1, (int) config('playback.write_intervals.heartbeat_seconds', 45))
        );
        if (!$stream->last_ping || $stream->last_ping->lte($heartbeatCutoff)) {
            ActiveStream::whereKey($stream->id)
                ->where(function ($query) use ($heartbeatCutoff) {
                    $query->whereNull('last_ping')
                        ->orWhere('last_ping', '<=', $heartbeatCutoff);
                })
                ->update(['last_ping' => $now]);
        }

        $activityCutoff = $now->copy()->subSeconds(
            max(1, (int) config('playback.write_intervals.device_activity_seconds', 300))
        );
        if (!$device->last_activity || $device->last_activity->lte($activityCutoff)) {
            Devices::whereKey($device->id)
                ->where(function ($query) use ($activityCutoff) {
                    $query->whereNull('last_activity')
                        ->orWhere('last_activity', '<=', $activityCutoff);
                })
                ->update(['last_activity' => $now]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Streaming session is active.',
            'stream_token' => $stream->stream_token,
        ]);
        */

    }

    // 🧹 Stop stream
    public function stop(Request $request)
    {
        try {
            $validated = $request->validate([
                'stream_token' => 'required|string|max:255',
                'watch_position' => 'nullable|integer|min:0',
                'content_type' => 'required|string|in:movie,episode',
                'movie_id' => 'required|string|max:225',
                'duration' => 'nullable|integer|min:0',
            ]);

            $streamToken = $validated['stream_token'];
            $watchPosition = $validated['watch_position'] ?? 0;
            $contentType = $validated['content_type'];
            $movieId = trim((string) $validated['movie_id']);
            $userId = (string) $request->input('auth_user_id');
            $duration = $validated['duration'] ?? 0;
            $deviceToken = trim((string) $request->header('Device-Token', ''));

            $device = Devices::where('device_token', $deviceToken)
                ->where('user_id', $userId)
                ->first();

            if (!$device) {
                return response()->json([
                    'status' => 'error',
                    'code' => 'DEVICE_REVOKED',
                    'title' => 'Device Access Changed',
                    'message' => 'This device is not linked to the authenticated account.',
                ], 403);
            }

            DB::beginTransaction();

            $stream = ActiveStream::where('stream_token', $streamToken)
                ->where('device_id', $device->id)
                ->lockForUpdate()
                ->first();

            if (!$stream) {
                DB::rollBack();

                return response()->json([
                    'status' => 'error',
                    'code' => 'STREAM_SESSION_NOT_FOUND',
                    'title' => 'Session Not Found',
                    'message' => 'This streaming session does not belong to this device or has been replaced.',
                ], 404);
            }

            if (!$this->streamMatchesContent($stream, $contentType, $movieId)) {
                DB::rollBack();

                return response()->json([
                    'status' => 'error',
                    'title' => 'Session Mismatch',
                    'message' => 'This stop request does not match the active content.',
                ], 403);
            }

            $alreadyStopped = $stream->status !== 'active';

            if (!$alreadyStopped) {
                $stream->update([
                    'status' => 'stopped',
                    'last_ping' => now(),
                ]);
            }

            $device->update(['last_activity' => now()]);

            DB::commit();

            $watchData = [];

            try {
                $fakeRequest = Request::create('', 'POST', [
                    'movie_id' => $movieId,
                    'position' => $watchPosition,
                    'user_id' => $userId,
                    'auth_user_id' => $userId,
                    'duration' => $duration,
                    'movie_type' => $contentType,
                ]);

                $fakeRequest->attributes->set('engagement_trusted_progress', true);
                $watchResponse = $this->watchPositionController->save($fakeRequest);

                if ($watchResponse && method_exists($watchResponse, 'getContent')) {
                    $watchData = json_decode($watchResponse->getContent(), true) ?? [];
                }

            } catch (\Throwable $e) {
                // Watch position failure must not keep a playback seat active.
                Log::warning('Watch position save failed', [
                    'stream_token_hash' => hash('sha256', $streamToken),
                    'error' => $e->getMessage(),
                ]);
            }

            $watchMessage = $watchData['message'] ?? '';

            return response()->json([
                'status' => 'success',
                'message' => ($alreadyStopped ? 'Streaming was already stopped.' : 'Streaming stopped.')
                    . ($watchMessage ? ' ' . $watchMessage : ''),
                'watch_position_response' => $watchData,
            ]);

        } catch (\Illuminate\Validation\ValidationException $e) {

            return response()->json([
                'status' => 'error',
                'message' => 'Invalid request data.',
                'errors' => $e->errors(),
            ], 422);

        } catch (\Throwable $e) {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            Log::error('Stop stream failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'status' => 'error',
                'message' => 'Something went wrong while stopping the stream.',
            ], 500);
        }
    }

    // 🔁 Renew subscription
    public function renew(Request $request)
    {
        $subId = $request->input('subscription_id');
        $userId = $request->input('user_id');
        $userDeviceToken = $request->input('device_id');
        $deviceType = strtolower(trim($request->input('device_type')));

        if (!$subId || !$userId || !$deviceType || !$userDeviceToken) {
            return response()->json([
                'status' => 'error',
                'title' => 'Missing Information',
                'message' => 'Some required details are missing. Please try again.'
            ], 400);
        }

        if (!in_array($deviceType, ['mobile', 'browser', 'tv', 'desktop'], true)) {
            return response()->json([
                'status' => 'error',
                'title' => 'Invalid Device Type',
                'message' => 'Please provide a valid device type (mobile, browser, tv, or desktop).'
            ], 422);
        }

        $subscription = Subscription::find($subId);
        if (!$subscription) {
            return response()->json([
                'status' => 'error',
                'title' => 'Subscription Not Found',
                'message' => 'We could not find the subscription you’re trying to renew. Please check your details and try again.'
            ], 404);
        }

        if (!hash_equals((string) $subscription->user_id, (string) $userId)) {
            return response()->json([
                'status' => 'error',
                'title' => 'Subscription Access Denied',
                'message' => 'This subscription does not belong to the selected user.',
            ], 403);
        }

        $plan = Plan::find($subscription->plan_id);
        if (!$plan) {
            return response()->json([
                'status' => 'error',
                'title' => 'Plan Information Unavailable',
                'message' => 'We’re unable to retrieve your subscription plan right now. Please try again later.'
            ], 500);
        }

        if (strtolower(trim((string) $plan->device_type)) !== $deviceType) {
            return response()->json([
                'status' => 'error',
                'title' => 'Invalid Device Type',
                'message' => 'The selected subscription does not support this device type.',
            ], 422);
        }

        // Verify owner device
        $currentDevice = Devices::where('device_token', $userDeviceToken)
            ->where('user_id', $userId)
            ->first();

        if (!$currentDevice) {
            return response()->json([
                'status' => 'error',
                'title' => 'Unauthorized Device',
                'message' => 'This device is not authorized to renew the subscription.'
            ], 403);
        }

        if (!$currentDevice->is_owner_device) {
            return response()->json([
                'status' => 'error',
                'title' => 'Permission Denied',
                'message' => 'Only the owner device can renew the subscription.'
            ], 403);
        }

        DB::beginTransaction();

        try {

            $kept = [];
            $deleted = [];
            $currentDeviceId = (int) $currentDevice->id;

            $currentDevice->update([
                'subscription_id' => $subId,
                'status' => 'active',
                'last_activity' => now(),
            ]);

            $kept[] = $currentDeviceId;

            // A successful subscription renewal starts a fresh sharing cycle for
            // this device type. Keep the owner, revoke all shared devices, and let
            // the owner authorize them again by signing in on those devices.
            $sharedDevices = Devices::where('device_type', $deviceType)
                ->where('user_id', $userId)
                ->where('id', '!=', $currentDeviceId)
                ->lockForUpdate()
                ->get();

            $deleted = $sharedDevices->pluck('id')->map(fn($id) => (int) $id)->all();

            if (!empty($deleted)) {
                foreach ($sharedDevices as $sharedDevice) {
                    ($this->sessionRevocations ??= app(SessionRevocationService::class))->revokeDevice($sharedDevice, 'subscription_replaced');
                    if (Schema::hasTable('session_tokens') && SessionTokenModel::where('device_id', $sharedDevice->device_token)->where('user_id', $sharedDevice->user_id)->exists()) {
                        throw new \RuntimeException('Device session revocation is pending; subscription replacement aborted.');
                    }
                }
                ActiveStream::whereIn('device_id', $deleted)
                    ->where('status', 'active')
                    ->update([
                        'status' => 'stopped',
                        'last_ping' => now(),
                    ]);

                Devices::whereIn('id', $deleted)->delete();
            }

            DB::commit();

        } catch (\Throwable $e) {

            DB::rollBack();
            throw $e;
        }

        StreamEvent::create([
            'subscription_id' => $subId,
            'event_type' => 'renew',
            'event_data' => [
                'device_type' => $deviceType,
                'owner' => $kept,
                'deleted' => $deleted,
            ],
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Your subscription has been renewed successfully.',
            'device_type' => $deviceType,
            'owner_device' => $kept,
            'deleted_devices' => $deleted,
        ]);
    }

    private function findContent(string $contentType, string $contentKey): MovieModel|Episode|null
    {
        $model = $contentType === 'movie' ? MovieModel::query() : Episode::query();

        return $model
            ->where('id', $contentKey)
            ->when(
                ctype_digit($contentKey),
                fn($query) => $query->orWhere('num', (int) $contentKey)
            )
            ->first();
    }

    private function streamMatchesContent(
        ActiveStream $stream,
        string $contentType,
        string $contentKey
    ): bool {
        if (
            $stream->content_type !== null
            && !hash_equals((string) $stream->content_type, $contentType)
        ) {
            return false;
        }

        if ($stream->content_key !== null && $stream->content_key !== '') {
            return hash_equals((string) $stream->content_key, $contentKey);
        }

        // Compatibility for sessions created before content_key was introduced.
        return $stream->content_id === null
            || (string) $stream->content_id === $contentKey;
    }

    private function qrRentalForContent(Devices $device, string $contentType, string $contentId, ?string $seasonId): ?PaymentHistory
    {
        if ($device->status === 'blocked') {
            return null;
        }
        // Scope follows the resolved episode's actual parent, never the request's season_id.
        $scopes = [['content_type' => $contentType, 'movie_id' => $contentId]];
        if ($contentType === 'episode' && $seasonId) {
            $scopes[] = ['content_type' => 'season', 'movie_id' => $seasonId];
        }
        $candidates = PaymentHistory::where('user_id', $device->user_id)
            ->where('status', 'success')->where('expiry_date', '>', now())
            ->where('device_type', $device->device_type)->where('app_payment_type', 'ppv')
            ->whereIn('movie_id', array_column($scopes, 'movie_id'))->where('payment_gateway', 'admin_grant')
            ->where(function ($query) use ($device) {
                $query->where('meta->device_token', $device->device_token)
                    ->orWhere(fn ($category) => $category->where('meta->category_grant', true)
                        ->where('meta->device_type', $device->device_type));
            })->latest('id')->get();
        foreach ($candidates as $rental) {
            if (\App\Models\RedemptionCode::where('payment_history_id', $rental->id)
                ->where('status', 'redeemed')->where('type', 'ppv')
                ->where('redeemed_by', $device->user_id)
                ->where(function ($query) use ($device) {
                    $query->where('device_id', $device->id)
                        ->orWhere(fn ($category) => $category->whereNull('device_id')
                            ->where('redeemed_device_type', $device->device_type));
                })
                ->where(function ($query) use ($scopes) {
                    foreach ($scopes as $scope) {
                        $query->orWhere(fn ($q) => $q->where($scope));
                    }
                })->exists()) {
                return $rental;
            }
        }

        return null;
    }

    private function isPpvRentalAllowedOnDevice(PaymentHistory $rental, Devices $device, string $deviceToken): bool
    {
        return DB::transaction(function () use ($rental, $device, $deviceToken) {
            $lockedRental = PaymentHistory::whereKey($rental->getKey())
                ->lockForUpdate()
                ->first();

            if (!$lockedRental) {
                return false;
            }

            $meta = is_array($lockedRental->meta) ? $lockedRental->meta : [];
            if ((bool) ($meta['category_grant'] ?? false)) {
                return ($meta['device_type'] ?? null) === $device->device_type
                    && \App\Models\RedemptionCode::where('payment_history_id', $lockedRental->id)
                        ->where('status', 'redeemed')->where('type', 'ppv')
                        ->where('redeemed_by', $device->user_id)->whereNull('device_id')
                        ->where('redeemed_device_type', $device->device_type)->exists();
            }
            $rentalDeviceToken = trim((string) ($meta['device_token'] ?? ''));
            $rentalDeviceId = isset($meta['device_id']) ? (int) $meta['device_id'] : null;

            if ($rentalDeviceToken !== '') {
                return hash_equals($rentalDeviceToken, $deviceToken);
            }

            if ($rentalDeviceId && (int) $device->id === $rentalDeviceId) {
                return true;
            }

            // Older PPV rows were not device-bound. Let the owner device claim
            // the rental once, atomically, then lock it to this exact device.
            if ($device->is_owner_device) {
                $lockedRental->update([
                    'meta' => array_merge($meta, [
                        'device_token' => $deviceToken,
                        'device_id' => $device->id,
                        'device_type' => $device->device_type,
                        'bound_at' => now()->toDateTimeString(),
                    ]),
                ]);

                return true;
            }

            return false;
        });
    }

    private function incrementContentViews(?string $contentType, $contentId): void
    {
        if (!$contentType || !$contentId) {
            return;
        }

        try {
            $modelClass = match (strtolower(trim((string) $contentType))) {
                'movie' => MovieModel::class,
                'episode' => Episode::class,
                default => null,
            };

            if (!$modelClass) {
                return;
            }

            $model = new $modelClass;

            if (!Schema::hasColumn($model->getTable(), 'views')) {
                return;
            }

            $primaryKey = $model->getKeyName();

            $updated = $modelClass::query()
                ->where('id', $contentId)
                ->update(['views' => DB::raw('COALESCE(views, 0) + 1')]);

            if (!$updated && $primaryKey && $primaryKey !== 'id') {
                $modelClass::query()
                    ->where($primaryKey, $contentId)
                    ->update(['views' => DB::raw('COALESCE(views, 0) + 1')]);
            }
        } catch (\Throwable $e) {
            Log::warning('Stream view increment failed', [
                'content_type' => $contentType,
                'content_id' => $contentId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function resolveMpdUrl(string $raw): array
    {
        $trimmedRaw = trim($raw);

        if ($this->isDirectPlayableStreamUrl($trimmedRaw)) {
            return [
                'url' => $trimmedRaw,
                'source' => 'direct'
            ];
        }

        // Case 1: Plain MPD URL
        if (Str::contains($trimmedRaw, 'http') && Str::contains($trimmedRaw, 'mpd')) {
            return [
                'url' => $trimmedRaw,
                'source' => 'plaintext'
            ];
        }

        // Try decrypt
        $rawParam = str_replace('%2B', '+', $trimmedRaw); // 🔥 fix
        $rawParam = str_replace(' ', '+', $rawParam);

        $shaKey = 'd4c6198dabafb243b0d043a3c33a9fe171f81605158c267c7dfe5f66df29559a';

        // AES-256 key
        $decryptionKey = hash('sha256', $shaKey, true);

        // ---- Flexible Base64 decode ----
        $b64 = strtr($rawParam, '-_', '+/');
        $pad = strlen($b64) % 4;

        if ($pad) {
            $b64 .= str_repeat('=', 4 - $pad);
        }

        $data = @base64_decode($b64, true);

        if ($data === false || strlen($data) < 17) {
            throw new \Exception('Invalid encrypted payload.');
        }

        // Extract IV + ciphertext
        $iv = substr($data, 0, 16);
        $cipherText = substr($data, 16);

        if (strlen($iv) !== 16 || $cipherText === '') {
            throw new \Exception('Corrupt encrypted payload.');
        }

        $decryptedMessage = openssl_decrypt(
            $cipherText,
            'aes-256-cbc',
            $decryptionKey,
            OPENSSL_RAW_DATA,
            $iv
        );

        if ($decryptedMessage === false) {
            throw new \Exception('Decryption failed.');
        }

        // Normalize
        $result = trim(str_replace(["\r", "\n"], '', $decryptedMessage));

        $maybeUrl = filter_var($result, FILTER_VALIDATE_URL)
            ? $result
            : urldecode($result);

        if (stripos($maybeUrl, '.mpd') === false) {
            throw new \Exception('Decrypted URL is not an MPD manifest.');
        }

        return [
            'url' => $maybeUrl,
            'source' => 'decrypted'
        ];
    }

    private function isDirectPlayableStreamUrl(string $url): bool
    {
        $lower = strtolower($url);

        return filter_var($url, FILTER_VALIDATE_URL)
            && (
                str_contains($lower, 'm3u8')
                || str_contains($lower, '.mpd')
                || str_contains($lower, '.mp4')
                || str_contains($lower, '.m4v')
                || str_contains($lower, '.mp3')
                || str_contains($lower, '.aac')
                || str_contains($lower, 'webrtc')
                || str_contains($lower, 'whep')
                || str_contains($lower, 'live')
            );
    }
}
