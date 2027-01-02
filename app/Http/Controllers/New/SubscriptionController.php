<?php

namespace App\Http\Controllers\New;

use App\Http\Controllers\Controller;
use App\Http\Controllers\CashFreeController;
use App\Http\Controllers\NewStreamController;
use App\Http\Controllers\RazorpayController;
use App\Models\UserModel;
use App\Models\New\Devices;
use App\Models\New\PaymentHistory;
use DB;
use Illuminate\Http\Request;
use App\Models\New\Subscription;
use App\Models\New\Plan;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Exception;

class SubscriptionController extends Controller
{
    protected $razorpayController;
    protected $streamEventController;

    public function __construct(
        RazorpayController $razorpayController,
        NewStreamController $streamEventController

    ) {
        $this->razorpayController = $razorpayController;
        $this->streamEventController = $streamEventController;
    }
    /**
     * 📋 List all subscriptions (with filters and pagination)
     */
    public function index(Request $request)
    {
        try {
            $perPage = (int) $request->get('per_page', 15);
            $perPage = $perPage > 0 ? min($perPage, 100) : 15;
            $search = trim((string) $request->get('search', ''));
            $deviceType = strtolower(trim((string) $request->get('device_type', '')));
            $sortBy = (string) $request->get('sort_by', 'created_at');
            $sortDirection = strtolower((string) $request->get('sort_direction', 'desc')) === 'asc'
                ? 'asc'
                : 'desc';

            $allowedSorts = ['id', 'user_id', 'plan_id', 'start_at', 'end_at', 'created_at'];
            if (!in_array($sortBy, $allowedSorts, true)) {
                $sortBy = 'created_at';
            }

            $query = Subscription::with(['plan', 'devices']);

            if ($request->filled('user_id')) {
                $request->validate(['user_id' => 'string|max:225']);
                $query->where('user_id', $request->query('user_id'));
            }

            if ($request->filled('is_active')) {
                $query->where('is_active', filter_var(
                    $request->get('is_active'),
                    FILTER_VALIDATE_BOOLEAN,
                    FILTER_NULL_ON_FAILURE
                ) ?? false);
            }

            if ($search !== '') {
                $query->where(function ($q) use ($search) {
                    $q->where('user_id', 'like', '%' . $search . '%')
                        ->orWhere('id', $search)
                        ->orWhere('plan_id', $search)
                        ->orWhereHas('user', function ($userQuery) use ($search) {
                            $userQuery->where('username', 'like', '%' . ltrim($search, '@') . '%');
                        })
                        ->orWhereHas('plan', function ($planQuery) use ($search) {
                            $planQuery->where('name', 'like', '%' . $search . '%');
                        });
                });
            }

            if ($deviceType !== '') {
                if (!in_array($deviceType, ['mobile', 'browser', 'tv', 'desktop'], true)) {
                    return $this->respond([
                        'status' => 'error',
                        'message' => 'Invalid device type. Allowed: mobile, browser, tv, desktop'
                    ], 422);
                }

                $query->whereHas('plan', function ($q) use ($deviceType) {
                    $q->where('device_type', $deviceType);
                });
            }

            // Apply priority before pagination so active access cannot be hidden on later pages.
            if ($request->boolean('active_first')) {
                $at = now();
                $query->orderByRaw(
                    "CASE WHEN is_active = 1 AND start_at <= ? AND ((expiry_mode = 'instant' AND end_at > ?)
                    OR (expiry_mode IS NULL AND end_at >= ?)) THEN 0 ELSE 1 END",
                    [$at, $at, $at->copy()->startOfDay()]
                );
            }
            $query->orderBy($sortBy, $sortDirection);
            if ($sortBy !== 'id') $query->orderByDesc('id');
            $subscriptions = $query->paginate($perPage);
            if ($request->boolean('include_timestamps')) {
                $subscriptions->getCollection()->transform(function (Subscription $subscription) {
                    $status = !$subscription->is_active ? 'Inactive'
                        : ($subscription->isActive() ? 'Active'
                            : ($subscription->start_at?->isFuture() ? 'Scheduled' : 'Expired'));
                    return array_replace($subscription->toArray(), [
                        'start_at' => $subscription->start_at?->format('Y-m-d H:i:s'),
                        'end_at' => $subscription->end_at?->format('Y-m-d H:i:s'),
                        'access_status' => $status,
                    ]);
                });
            }

            return $this->respond([
                'status' => 'success',
                'data' => $subscriptions
            ]);

        } catch (\Exception $e) {
            Log::error('Subscription index error', [
                'payload' => $request->all(),
                'error' => $e->getMessage()
            ]);

            return $this->respond([
                "status" => "error",
                "message" => "Failed to fetch subscriptions"
            ]);
        }
    }

    /**
     * Search subscriptions through both subscription data and the linked user.
     */
    public function searchSubscribers(Request $request)
    {
        try {
            $search = trim((string) $request->get('search', $request->get('q', '')));

            if ($search === '') {
                return $this->respond([
                    'status' => 'error',
                    'message' => 'Search query is required'
                ], 422);
            }

            if (mb_strlen($search) > 120) {
                return $this->respond([
                    'status' => 'error',
                    'message' => 'Search query may not be greater than 120 characters'
                ], 422);
            }

            $perPage = (int) $request->get('per_page', 15);
            $perPage = $perPage > 0 ? min($perPage, 100) : 15;
            $deviceType = strtolower(trim((string) $request->get('device_type', '')));
            $sortBy = (string) $request->get('sort_by', 'created_at');
            $sortDirection = strtolower((string) $request->get('sort_direction', 'desc')) === 'asc'
                ? 'asc'
                : 'desc';
            $allowedSorts = ['id', 'user_id', 'plan_id', 'start_at', 'end_at', 'created_at'];

            if (!in_array($sortBy, $allowedSorts, true)) {
                $sortBy = 'created_at';
            }

            if ($deviceType !== '' && !in_array($deviceType, ['mobile', 'browser', 'tv', 'desktop'], true)) {
                return $this->respond([
                    'status' => 'error',
                    'message' => 'Invalid device type. Allowed: mobile, browser, tv, desktop'
                ], 422);
            }

            $phone = preg_match('/^[\d\s()+-]+$/', $search)
                ? (preg_replace('/\D+/', '', $search) ?: '')
                : '';
            if (strlen($phone) >= 5) {
                $phone = substr($phone, -10);
            } else {
                $phone = '';
            }

            $query = Subscription::with([
                'plan',
                'devices',
                'user:num,uid,name,username,mail,call,auth_phone',
            ])->where(function ($subscriptionQuery) use ($search, $phone) {
                $subscriptionQuery
                    ->where('user_id', 'like', '%' . $search . '%')
                    ->orWhereHas('plan', function ($planQuery) use ($search) {
                        $planQuery->where('name', 'like', '%' . $search . '%');
                    })
                    ->orWhereHas('user', function ($userQuery) use ($search, $phone) {
                        $userQuery->where(function ($userSearch) use ($search, $phone) {
                            $userSearch->where('uid', 'like', '%' . $search . '%')
                                ->orWhere('name', 'like', '%' . $search . '%')
                                ->orWhere('username', 'like', '%' . ltrim($search, '@') . '%')
                                ->orWhere('mail', 'like', '%' . $search . '%')
                                ->orWhere('call', 'like', '%' . $search . '%')
                                ->orWhere('auth_phone', 'like', '%' . $search . '%');

                            if ($phone !== '') {
                                $normalizedCall = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(`call`, ''), ' ', ''), '-', ''), '(', ''), ')', ''), '+', '')";
                                $normalizedAuthPhone = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(`auth_phone`, ''), ' ', ''), '-', ''), '(', ''), ')', ''), '+', '')";

                                $userSearch->orWhereRaw("{$normalizedCall} LIKE ?", ['%' . $phone . '%'])
                                    ->orWhereRaw("{$normalizedAuthPhone} LIKE ?", ['%' . $phone . '%']);
                            }
                        });
                    });

                if (ctype_digit($search)) {
                    $subscriptionQuery->orWhere('id', $search)
                        ->orWhere('plan_id', $search);
                }
            });

            if ($request->filled('is_active')) {
                $query->where('is_active', filter_var(
                    $request->get('is_active'),
                    FILTER_VALIDATE_BOOLEAN,
                    FILTER_NULL_ON_FAILURE
                ) ?? false);
            }

            if ($deviceType !== '') {
                $query->whereHas('plan', function ($planQuery) use ($deviceType) {
                    $planQuery->where('device_type', $deviceType);
                });
            }

            return $this->respond([
                'status' => 'success',
                'data' => $query
                    ->orderBy($sortBy, $sortDirection)
                    ->paginate($perPage)
                    ->appends($request->query())
            ]);
        } catch (\Exception $e) {
            Log::error('Subscriber search error', [
                'payload' => $request->all(),
                'error' => $e->getMessage()
            ]);

            return $this->respond([
                'status' => 'error',
                'message' => 'Failed to search subscribers'
            ], 500);
        }
    }

    public function getByDeviceType($device_type)
    {
        try {

            $plans = Plan::with([
                'features' => function ($q) {
                    $q->where('is_active', true)
                        ->orderBy('sort_order');
                }
            ])
                ->where('is_active', true)
                ->where('device_type', $device_type) // ✅ filter here
                ->orderByRaw("FIELD(name, 'Kar 1', 'Thla 1', 'Thla 4', 'Thla 6', 'Kum 1')")
                ->get()
                ->groupBy('name');

            $response = [];

            foreach ($plans as $planName => $planGroup) {

                $perDevicePrice = [];
                $deviceFeatures = [];

                foreach ($planGroup as $plan) {

                    $perDevicePrice[ucfirst($plan->device_type)] = (float) $plan->price;

                    $deviceFeatures[ucfirst($plan->device_type)] =
                        $plan->features->pluck('feature')->toArray();
                }

                $first = $planGroup->first();

                $response[] = [
                    "plan_id" => (int) $first->id,
                    "plan" => $planName,
                    "original_price" => (float) $planGroup->sum('price'),
                    "duration_days" => (int) $first->duration_days,
                    "per_device_price" => $perDevicePrice,
                    "per_device_features" => $deviceFeatures,
                    "apple_product_id" => strtolower((string) $first->device_type) === 'mobile'
                        ? "zostream.mobile.plan.{$first->id}.v3"
                        : null,
                ];
            }

            return $this->respond([
                "status" => "success",
                "data" => $response
            ]);

        } catch (\Exception $e) {
            return $this->respond([
                "status" => "error",
                "message" => "Failed to fetch plans"
            ]);
        }
    }

    /**
     * 🔍 Show a single subscription with plan + devices
     */
    public function show($id)
    {
        try {
            $subscription = Subscription::with(['plan', 'devices', 'activeStreams'])
                ->find($id);

            if (!$subscription) {
                return $this->respond([
                    'status' => 'error',
                    'message' => 'Subscription not found'
                ], 404);
            }

            return $this->respond([
                'status' => 'success',
                'data' => $subscription
            ]);
        } catch (Exception $e) {
            Log::error('Subscription show error', ['id' => $id, 'error' => $e->getMessage()]);
            return $this->errorResponse('Failed to retrieve subscription', $e);
        }
    }

    /**
     * 👤 Get all subscriptions by user ID (with plan + devices)
     */
    /**
     * 👤 Get all subscriptions by user ID (with optional device_type filter)
     */
    public function getByUser(Request $request, $userId)
    {
        try {

            $perPage = $request->get('per_page', 15);
            $deviceType = strtolower(trim($request->get('device_type')));

            $query = Subscription::with([
                'plan.features' => fn ($query) => $query
                    ->where('is_active', true)
                    ->orderBy('sort_order'),
                'devices',
            ])
                ->where('user_id', $userId)
                ->currentlyActive()
                ->orderBy('created_at', 'desc');

            // ✅ If device_type provided → return single object
            if (!empty($deviceType)) {

                if (!in_array($deviceType, ['mobile', 'browser', 'tv', 'desktop'], true)) {
                    return $this->respond([
                        'status' => 'error',
                        'message' => 'Invalid device type. Allowed: mobile, browser, tv, desktop'
                    ], 422);
                }

                $subscription = $query->whereHas('plan', function ($q) use ($deviceType) {
                    $q->where('device_type', $deviceType);
                })->first(); // 👈 important

                if ($subscription?->isp_access !== null) {
                    app(\App\Isp\Services\SharedSubscriptionAccess::class)->reconcile($subscription);
                    $subscription->load(['plan.features' => fn ($q) => $q->where('is_active', true)->orderBy('sort_order')]);
                    if (! $subscription->isActive()) $subscription = null;
                }
                if (!$subscription) {
                    return $this->respond([
                        'status' => 'error',
                        'message' => 'No active subscription found for this device type'
                    ], 404);
                }

                return response()->json(
                    array_merge($subscription->toArray(), [
                        'current_date' => $this->formattedCurrentDate(),
                    ]) // 👈 object
                );
            }

            // ✅ If no device_type → return paginated list
            $subscriptions = $query->paginate($perPage);

            if ($subscriptions->isEmpty()) {
                return $this->respond([
                    'status' => 'error',
                    'message' => 'No subscriptions found for this user'
                ], 404);
            }

            return $this->respond([
                'status' => 'success',
                'data' => $subscriptions
            ]);

        } catch (Exception $e) {

            Log::error('Subscription getByUser error', [
                'user_id' => $userId,
                'device_type' => $request->get('device_type'),
                'error' => $e->getMessage()
            ]);

            return $this->errorResponse('Failed to retrieve user subscriptions', $e);
        }
    }

    /**
     * ➕ Create a new subscription
     */
    public function store(Request $request)
    {
        DB::beginTransaction();

        try {
            $razorpayKeyId = null;

            $request->validate([
                'user_id' => 'required|string|max:225',
                'plan_id' => 'nullable|integer|exists:n_plans,id',
                'amount' => 'nullable|numeric|min:0',
                'device_type' => 'nullable|string|max:50',
                'app_payment_type' => 'nullable|string|max:100',
                'payment_method' => 'nullable|string|max:100',
                'payment_gateway' => 'nullable|string|max:100',
                'transaction_id' => 'nullable|string|max:255',
                'currency' => 'nullable|string|max:10',
                'movie_id' => 'nullable|string|max:225', // 🔥 required for PPV
            ]);

            $paymentType = strtolower(trim($request->app_payment_type));
            $transactionId = $request->transaction_id;

            if (!$transactionId || trim($transactionId) === '') {

                // Create Razorpay order
                $fakeRequest = new Request([
                    'amount' => $request->amount ?? 0,
                    'currency' => $request->currency ?? 'INR',

                ]);

                $razorpayResponse = $this->razorpayController->createOrder($fakeRequest);

                $razorpayData = $razorpayResponse->getData(true);

                if (!$razorpayData['ok']) {

                    return response()->json([
                        'status' => 'error',
                        'message' => 'Failed to create Razorpay order',
                        'error' => $razorpayData
                    ], 400);
                }

                $transactionId = $razorpayData['order']['id'];
                $razorpayKeyId = $razorpayData['key_id'] ?? null;
            }

            /*
            |--------------------------------------------------------------------------
            | 🎬 PPV FLOW
            |--------------------------------------------------------------------------
            */
            if ($paymentType === 'ppv') {

                if (!$request->movie_id) {
                    return $this->respond([
                        'status' => 'error',
                        'message' => 'movie_id is required for PPV'
                    ], 422);
                }

                $startAt = now();
                $endAt = $startAt->copy()->addDays(7); // default 7-day PPV

                $payment = new PaymentHistory([
                    'subscription_id' => null,
                    'user_id' => $request->user_id,
                    'movie_id' => $request->movie_id, // 🔥 important
                    'device_type' => $request->device_type ?? 'mobile',
                    'app_payment_type' => 'ppv',
                    'amount' => $request->amount ?? 0,
                    'currency' => $request->currency ?? 'INR',
                    'payment_method' => $request->payment_method,
                    'payment_gateway' => $request->payment_gateway,
                    'transaction_id' => $transactionId,
                    'status' => 'pending',
                    'payment_type' => 'new',
                    'created_at' => now(),
                    'expiry_date' => $endAt,
                    'meta' => [
                        'device_token' => $request->device_id ?: $request->device_token,
                        'device_id' => null,
                        'device_type' => $request->device_type ?? 'mobile',
                    ],
                ]);

                if (\Illuminate\Support\Facades\Schema::hasColumn('n_payment_histories', 'ppv_pricing_snapshot')) {
                    $payment->ppv_pricing_snapshot = $request->attributes->get('ppv_pricing_snapshot');
                }
                $payment->save();

                DB::commit();

                return $this->respond([
                    'status' => 'success',
                    'message' => 'PPV payment created.',
                    'data' => array_merge($payment->toArray(), [
                        'key_id' => $razorpayKeyId,
                    ])
                ], 201);
            }

            /*
            |--------------------------------------------------------------------------
            | 📦 SUBSCRIPTION FLOW
            |--------------------------------------------------------------------------
            */

            $plan = Plan::find($request->plan_id);

            if (!$plan) {
                return $this->respond([
                    'status' => 'error',
                    'message' => 'Invalid plan ID'
                ], 404);
            }

            $deviceToken = $request->device_id ?: $request->device_token;
            $deviceType = strtolower(trim((string) ($request->device_type ?? $plan->device_type)));
            $startAt = now();
            $currentSubscription = Subscription::activeForUserAndDeviceType($request->user_id, $plan->device_type)
                ->orderByDesc('end_at')
                ->first();
            $endAt = Subscription::renewEndAt(
                $currentSubscription?->independentEndAt(),
                $startAt,
                $plan->duration_days
            );
            $device = $deviceToken
                ? Devices::where('user_id', $request->user_id)
                    ->where('device_token', $deviceToken)
                    ->where('device_type', $deviceType)
                    ->first()
                : null;

            PaymentHistory::create([

                'user_id' => $request->user_id,
                'plan_id' => $plan->id,
                'app_payment_type' => $request->app_payment_type,
                'device_type' => $plan->device_type,
                'amount' => $plan->price,
                'currency' => $request->currency ?? 'INR',
                'payment_method' => $request->payment_method,
                'payment_gateway' => $request->payment_gateway,
                'transaction_id' => $transactionId,
                'status' => 'pending',
                'payment_type' => 'new',
                'payment_date' => now(),
                'expiry_date' => $endAt,
                'meta' => array_merge(
                    is_array($request->meta) ? $request->meta : [],
                    [
                        'device_token' => $deviceToken,
                        'device_id' => $device?->id,
                        'device_type' => $deviceType,
                    ]
                ),
            ]);

            DB::commit();

            return $this->respond([
                'status' => 'success',
                'message' => 'Subscription created. Payment pending.',
                'data' => array_merge(
                    ['user_id' => $request->user_id],
                    ['plan_id' => $plan->id],
                    ['start_at' => $startAt],
                    ['end_at' => $endAt],
                    ['is_active' => false],
                    ['transaction_id' => $transactionId],
                    ['key_id' => $razorpayKeyId],
                )
            ], 201);

        } catch (Exception $e) {

            DB::rollBack();

            Log::error('Subscription store error', [
                'error' => $e->getMessage()
            ]);

            return $this->errorResponse('Failed to create subscription: ' . $e->getMessage(), $e);
        }
    }

    /**
     * Create an active subscription and payment history for a user's selected plan.
     *
     * The device is resolved from user_id + the selected plan's device_type, then
     * linked to the newly created subscription.
     */
    public function createSubscriptionWithPayment(Request $request)
    {
        if ($request->filled('auth_user_id') && ! $request->attributes->get('verified_subscription_payment')
            && ! app(\App\Support\AdminAccess::class)->isAdmin((string) $request->input('auth_user_id'))) {
            return $this->respond(['status' => 'error', 'message' => 'Use provider payment verification to activate a purchase'], 403);
        }
        try {
            return DB::transaction(fn () => $this->createSubscriptionWithPaymentAttempt($request), 3);
        } catch (Exception $e) {
            return $this->errorResponse('Failed to create subscription with payment history', $e);
        }
    }

    private function createSubscriptionWithPaymentAttempt(Request $request)
    {
        DB::beginTransaction();

        try {
            $request->merge([
                'plan_id' => $request->input('plan_id') ?? $request->input('selected_plan_id'),
            ]);

            $validated = $request->validate([
                'user_id' => 'required|string|max:225',
                'plan_id' => 'required|integer|exists:n_plans,id',
                'amount' => 'nullable|numeric|min:0',
                'currency' => 'nullable|string|max:10',
                'payment_method' => 'nullable|string|max:100',
                'payment_gateway' => 'nullable|string|max:100',
                'transaction_id' => 'nullable|string|max:255',
                'payment_type' => 'nullable|string|in:new,renew,upgrade,downgrade',
                'status' => 'nullable|string|in:pending,success,failed,refunded',
                'target_device_token' => 'nullable|string|max:255',
                'start_at' => 'nullable',
                'end_at' => 'nullable',
            ]);

            $resolvedUserId = $this->resolveUserIdFromUidOrPhone($validated['user_id']);

            if (!$resolvedUserId) {
                DB::rollBack();

                return $this->respond([
                    'status' => 'error',
                    'message' => 'User not found for the provided user id or phone number'
                ], 404);
            }

            $plan = Plan::where('id', $validated['plan_id'])
                ->where('is_active', true)
                ->first();

            if (!$plan) {
                DB::rollBack();

                return $this->respond([
                    'status' => 'error',
                    'message' => 'Invalid or inactive plan selected'
                ], 404);
            }

            $lifecycle = app(\App\Services\SubscriptionLifecycleService::class);
            $lifecycle->lockAccount($resolvedUserId);

            $deviceQuery = Devices::where('user_id', $resolvedUserId)
                ->where('device_type', $plan->device_type);

            if (!empty($validated['target_device_token'])) {
                $deviceQuery->where('device_token', $validated['target_device_token']);
            } else {
                $deviceQuery->where('is_owner_device', 1);
            }

            $device = $deviceQuery->first();

            if (!$device) {
                DB::rollBack();

                return $this->respond([
                    'status' => 'error',
                    'message' => 'No device found for this user and plan device type'
                ], 404);
            }

            $paymentStatus = $validated['status'] ?? 'success';
            $isActive = $paymentStatus === 'success';
            $at = now();
            $startAt = !empty($validated['start_at']) ? $lifecycle->manualDate($validated['start_at']) : $at;
            $manualEndAt = !empty($validated['end_at']) ? $lifecycle->manualDate($validated['end_at'], true) : null;
            $provider = $request->attributes->get('subscription_provider_expiry', false);
            if ($provider && !empty($validated['end_at'])) {
                $manualEndAt = Carbon::parse($validated['end_at'])->setTimezone(config('app.timezone'));
            }
            $gateway = strtolower($validated['payment_gateway'] ?? 'manual');
            $transactionId = trim($validated['transaction_id'] ?? '');
            // Missing/manual placeholder identities are distinct intentional administrator entries.
            $identity = $transactionId && $transactionId !== 'manual' ? $transactionId : (string) \Illuminate\Support\Str::uuid();
            $key = hash('sha256', $gateway.':'.$identity);
            $payment = $transactionId && $transactionId !== 'manual'
                ? PaymentHistory::where('payment_gateway', $gateway)->where('transaction_id', $transactionId)
                    ->lockForUpdate()->first()
                : null;
            if ($payment && ((string) $payment->user_id !== $resolvedUserId || (int) $payment->plan_id !== (int) $plan->id)) {
                throw new Exception('Transaction does not match this account and plan');
            }
            if ($payment?->status === 'refunded') throw new Exception('Refunded payments cannot be activated');
            if ($payment?->status === 'success') {
                $subscription = Subscription::findOrFail($payment->subscription_id);
            } elseif ($isActive) {
                $options = ['kind' => $provider ? 'provider' : ((!empty($validated['start_at']) || $manualEndAt) ? 'manual' : 'standard')];
                if (!empty($validated['start_at'])) $options['start'] = $startAt;
                if ($manualEndAt) $options['end'] = $manualEndAt;
                if ($payment) $options['payment_id'] = $payment->id;
                $subscription = $lifecycle->grant($resolvedUserId, $plan, $gateway, $key, $options);
            } else {
                $subscription = $payment?->subscription ?? Subscription::create([
                    'user_id' => $resolvedUserId, 'plan_id' => $plan->id, 'start_at' => $startAt,
                    'end_at' => $manualEndAt ?? Subscription::endAtForDuration($startAt, $plan->duration_days),
                    'is_active' => false, 'expiry_mode' => 'instant',
                ]);
            }
            if (! $payment) {
                $payment = PaymentHistory::create([
                    'subscription_id' => $subscription->id, 'user_id' => $resolvedUserId,
                    'plan_id' => $plan->id, 'device_type' => $plan->device_type, 'app_payment_type' => 'subscription',
                    'amount' => $validated['amount'] ?? $plan->price, 'currency' => $validated['currency'] ?? 'INR',
                    'payment_method' => $validated['payment_method'] ?? 'manual', 'payment_gateway' => $gateway,
                    'transaction_id' => $transactionId ?: $identity, 'status' => $paymentStatus,
                    'payment_type' => $validated['payment_type'] ?? 'new', 'payment_date' => $at,
                    'expiry_date' => $subscription->independentView()->end_at,
                    'meta' => ['identifier' => 'Manual subscription entry', 'device_token' => $device->device_token],
                ]);
            } elseif ($isActive && $payment->status !== 'success') {
                $payment->update(['subscription_id' => $subscription->id, 'status' => 'success',
                    'expiry_date' => $subscription->independentView()->end_at, 'payment_date' => $at]);
            }
            if ($isActive) {
                DB::table('n_subscription_grants')->where('activation_key', $key)->whereNull('payment_id')->update(['payment_id' => $payment->id]);
            }

            $device->update([
                'subscription_id' => $subscription->id,
                'last_activity' => now(),
                'status' => $isActive ? 'active' : ($device->status ?: 'inactive'),
            ]);

            $renewData = [];

            if ($isActive) {
                $renewPayload = [
                    'user_id' => $resolvedUserId,
                    'device_id' => $device->device_token,
                    'subscription_id' => $subscription->id,
                    'device_type' => $plan->device_type
                ];


                $fakeRequest = new Request($renewPayload);
                $renewResponse = $this->streamEventController->renew($fakeRequest);

                if ($renewResponse && method_exists($renewResponse, 'getContent')) {
                    $renewData = json_decode($renewResponse->getContent(), true) ?? [];
                }

                $renewStatusCode = $renewResponse && method_exists($renewResponse, 'getStatusCode')
                    ? $renewResponse->getStatusCode()
                    : 500;


                if (
                    $renewStatusCode >= 400
                    || strtolower((string) ($renewData['status'] ?? '')) === 'error'
                ) {
                    throw new Exception(
                        (string) ($renewData['message'] ?? 'Subscription device reset failed')
                    );
                }
            }

            DB::commit();
            return $this->respond([
                'status' => 'success',
                'message' => 'Subscription and payment history created successfully.',
                'data' => [
                    'requested_user_id' => $validated['user_id'],
                    'resolved_user_id' => $resolvedUserId,
                    'subscription' => $subscription->fresh('plan'),
                    'payment_history' => $payment,
                    'device' => $device->fresh(),
                    'renew_response' => $renewData,
                ],
            ], 201);
        } catch (Exception $e) {
            DB::rollBack();
            if ($e instanceof \Illuminate\Database\QueryException) throw $e;

            Log::error('Subscription createSubscriptionWithPayment error', [
                'payload' => $request->all(),
                'error' => $e->getMessage()
            ]);

            return $this->errorResponse('Failed to create subscription with payment history', $e);
        }
    }

    /**
     * Create mobile and TV Razorpay orders for an external subscription request.
     *
     * Plan 22 is stored as mobile and plan 24 as TV. Both payment-history
     * records share one Razorpay order created from the requested amount.
     */
    public function storeExternalHistory(Request $request)
    {
        $validated = $request->validate([
            'phone_number' => 'required|string|max:30',
            'amount' => 'required|numeric|min:1',
            'currency' => 'nullable|string|size:3',
            'name' => 'nullable|string|max:255',
            'actual_amount' => 'nullable|numeric|min:1',
            'env' => 'nullable|string|in:SANDBOX,PRODUCTION',
            'meta' => 'nullable|array',
            'gateway' => 'nullable|string|in:razorpay,cashfree',
        ]);

        try {
            $phoneNumber = preg_replace('/\D+/', '', $validated['phone_number']) ?: '';
            $phoneSuffix = substr($phoneNumber, -10);

            if (strlen($phoneSuffix) !== 10) {
                return $this->respond([
                    'status' => 'error',
                    'message' => 'A valid 10-digit phone number is required',
                ], 422);
            }

            $user = UserModel::where('auth_phone', $phoneSuffix)
                ->orderByDesc('num')
                ->first();

            $userCreated = false;

            if (!$user) {
                $user = UserModel::create([
                    'uid' => (string) Str::uuid(),
                    'auth_phone' => $phoneSuffix,
                    'name' => $validated['name'] ?? 'External User',
                    'created_date' => Carbon::now()->format('M d, Y h:i:s a'),
                    'device_name' => 'External Subscription API',
                    'isACActive' => true,
                    'isAccountComplete' => false,
                    'is_auth_phone_active' => true,
                ]);

                $userCreated = true;
            }

            $resolvedUserId = (string) $user->uid;
            $planDeviceTypes = [
                22 => 'mobile',
                24 => 'tv',
            ];
            $plans = Plan::whereIn('id', array_keys($planDeviceTypes))
                ->get()
                ->keyBy('id');

            $missingPlanIds = collect(array_keys($planDeviceTypes))
                ->reject(fn ($planId) => $plans->has($planId))
                ->values();

            if ($missingPlanIds->isNotEmpty()) {
                return $this->respond([
                    'status' => 'error',
                    'message' => 'Required subscription plans were not found',
                    'missing_plan_ids' => $missingPlanIds,
                ], 404);
            }

            $currency = strtoupper($validated['currency'] ?? 'INR');
            $gateway = strtolower((string) ($validated['gateway'] ?? 'razorpay'));
            $receipt = substr(sprintf(
                'ext_sub_%s_%s',
                $phoneSuffix,
                now()->format('YmdHisv')
            ), 0, 64);
            $orderPayload = [
                'amount' => (float) $validated['amount'],
                'currency' => $currency,
                'receipt' => $receipt,
                'notes' => [
                    'source' => 'external_subscription_api',
                    'user_id' => $resolvedUserId,
                    'phone_number' => $phoneSuffix,
                    'plan_ids' => '22,24',
                    'device_types' => 'mobile,tv',
                ],
            ];

            if (!empty($validated['env'])) {
                $orderPayload['env'] = $validated['env'];
            }

            if ($gateway === 'cashfree') {
                $cashfreeRequest = new Request([
                    'order_id' => substr('isp_'.$receipt, 0, 45),
                    'order_amount' => (float) $validated['amount'],
                    'order_currency' => $currency,
                    'customer_details' => [
                        'customer_id' => substr('zs_'.$resolvedUserId, 0, 50),
                        'customer_phone' => $phoneSuffix,
                        'customer_name' => $validated['name'] ?? 'ISP Customer',
                    ],
                    'order_meta' => [
                        'notify_url' => route('isp.cashfree.webhook'),
                    ],
                    'order_note' => 'ZoStream ISP subscription',
                ]);
                $cashfreeRequest->headers->set(
                    'X-CF-Env',
                    (string) $request->header('X-CF-Env', config('cashfree.env', 'SANDBOX'))
                );
                $gatewayResponse = app(CashFreeController::class)->createOrder($cashfreeRequest);
                $gatewayData = $gatewayResponse->getData(true);
                $order = data_get($gatewayData, 'data.raw', []);
                $orderId = data_get($gatewayData, 'data.order_id');
                $paymentSessionId = data_get($gatewayData, 'data.payment_session_id');
                $gatewaySucceeded = $gatewayResponse->isSuccessful()
                    && data_get($gatewayData, 'status') === 'success'
                    && filled($orderId)
                    && filled($paymentSessionId);
            } else {
                $orderRequest = new Request($orderPayload);

                if ($request->hasHeader('X-RZ-Env')) {
                    $orderRequest->headers->set('X-RZ-Env', $request->header('X-RZ-Env'));
                }

                $gatewayResponse = $this->razorpayController->createOrder($orderRequest);
                $gatewayData = $gatewayResponse->getData(true);
                $order = $gatewayData['order'] ?? [];
                $orderId = $order['id'] ?? null;
                $paymentSessionId = null;
                $gatewaySucceeded = $gatewayResponse->isSuccessful()
                    && !empty($gatewayData['ok'])
                    && filled($orderId);
            }

            if (!$gatewaySucceeded) {
                Log::error('External subscription gateway order creation failed', [
                    'gateway' => $gateway,
                    'user_id' => $resolvedUserId,
                    'phone_number' => $phoneSuffix,
                    'response' => $gatewayData,
                ]);

                return $this->respond([
                    'status' => 'error',
                    'message' => 'Failed to create payment order',
                    'gateway' => $gateway,
                ], 502);
            }

            $wifiExpiryDate = app(\App\Services\SubscriptionLifecycleService::class)->inclusiveBenefitEnd(now(), 30);
            $payments = DB::transaction(function () use (
                $validated,
                $resolvedUserId,
                $phoneSuffix,
                $currency,
                $planDeviceTypes,
                $order,
                $orderId,
                $gateway,
                $wifiExpiryDate
            ) {
                $created = [];

                foreach ($planDeviceTypes as $planId => $deviceType) {
                    $created[] = PaymentHistory::create([
                        'subscription_id' => null,
                        'user_id' => $resolvedUserId,
                        'plan_id' => $planId,
                        'device_type' => $deviceType,
                        'app_payment_type' => 'subscription',
                        'amount' => $validated['amount'],
                        'currency' => $currency,
                        'payment_method' => $gateway,
                        'payment_gateway' => $gateway,
                        'transaction_id' => $orderId,
                        'status' => 'pending',
                        'payment_type' => 'new',
                        'payment_date' => now(),
                        'expiry_date' => $wifiExpiryDate,
                        'meta' => array_merge($validated['meta'] ?? [], [
                            'source' => 'external_api',
                            'provider' => 'zostream_wifi',
                            'amount' => $validated['amount'],
                            'name' => $validated['name'] ?? null,
                            'actual_amount' => $validated['actual_amount'] ?? $validated['amount'],
                            'subscription_origin' => 'zostream_wifi_connection',
                            'access_type' => 'complimentary',
                            'is_free' => true,
                            'phone_number' => $phoneSuffix,
                            'gateway_order' => $order,
                            $gateway.'_order' => $order,
                        ]),
                    ]);
                }

                return $created;
            });

            return $this->respond([
                'status' => 'success',
                'message' => 'Mobile and TV subscription histories created successfully.',
                'user_id' => $resolvedUserId,
                'user_created' => $userCreated,
                'gateway' => $gateway,
                'razorpay_key_id' => $gateway === 'razorpay' ? ($gatewayData['key_id'] ?? null) : null,
                'razorpay_order' => $gateway === 'razorpay' ? $order : null,
                'payment_session_id' => $paymentSessionId,
                'cashfree_order' => $gateway === 'cashfree' ? $order : null,
                'data' => $payments,
            ], 201);
        } catch (Exception $e) {
            Log::error('External subscription history store error', [
                'payload' => $request->except(['api_key']),
                'error' => $e->getMessage(),
            ]);

            return $this->errorResponse('Failed to store subscription history', $e);
        }
    }

    private function resolveUserIdFromUidOrPhone(string $value): ?string
    {
        $value = trim($value);

        if ($value === '') {
            return null;
        }

        $user = UserModel::where('uid', $value)->first();

        if ($user) {
            return $user->uid;
        }

        $user = UserModel::where('auth_phone', $value)
            ->orWhere('auth_phone', $value)
            ->first();

        return $user?->uid;
    }

    /**
     * 🔄 Update a subscription
     */
    public function update(Request $request, $id)
    {
        $validated = $request->validate([
            'plan_id' => 'sometimes|required|prohibits:device_type|integer|exists:n_plans,id',
            'device_type' => 'sometimes|required|prohibits:plan_id|string|in:mobile,tv,browser,desktop',
            'start_at' => 'nullable|date',
            'end_at' => 'nullable|date',
            'is_active' => 'nullable|boolean',
            'renewed_by' => 'nullable|string|max:225',
        ]);
        // Omitted/blank dates preserve the existing paid validity period.
        $validated = array_filter($validated, fn ($value) => $value !== null);
        try {
            $subscription = app(\App\Services\AdminSubscriptionUpdater::class)->update((int) $id, $validated, $request->input('auth_user_id'));
            return $this->respond([
                'status' => 'success',
                'message' => 'Subscription updated successfully',
                'data' => $subscription,
            ]);
        } catch (\Illuminate\Validation\ValidationException | \Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('Subscription update error', ['id' => $id, 'error' => $e->getMessage()]);
            return $this->respond(['status' => 'error', 'message' => 'Failed to update subscription'], 500);
        }
    }

    /**
     * ❌ Delete a subscription
     */
    public function destroy($id)
    {
        try {
            $subscription = Subscription::find($id);

            if (!$subscription) {
                return $this->respond([
                    'status' => 'error',
                    'message' => 'Subscription not found'
                ], 404);
            }

            $subscription->deactivate();

            return $this->respond([
                'status' => 'success',
                'message' => 'Subscription deactivated successfully'
            ]);
        } catch (Exception $e) {
            Log::error('Subscription destroy error', ['id' => $id, 'error' => $e->getMessage()]);
            return $this->errorResponse('Failed to delete subscription', $e);
        }
    }

    /**
     * 🧩 Common JSON error handler
     */
    private function errorResponse(string $message, Exception $e, int $code = 500)
    {
        return $this->respond([
            'status' => 'error',
            'message' => $message,
            'error' => $e->getMessage(),
        ], $code);
    }

    private function respond(array $payload, int $status = 200)
    {
        return response()->json(array_merge([
            'current_date' => $this->formattedCurrentDate(),
        ], $payload), $status);
    }

    private function formattedCurrentDate(): string
    {
        return Carbon::now()->format('F j, Y');
    }
}
