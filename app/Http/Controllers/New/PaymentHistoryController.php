<?php

namespace App\Http\Controllers\New;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\New\PaymentHistory;
use App\Models\New\Subscription;
use Illuminate\Support\Facades\DB;
use Exception;

class PaymentHistoryController extends Controller
{
    /**
     * Store payment & update subscription safely
     */
    public function store(Request $request)
    {
        if ($request->filled('auth_user_id')
            && ! app(\App\Support\AdminAccess::class)->isAdmin((string) $request->input('auth_user_id'))) {
            return response()->json(['status' => 'error', 'message' => 'Administrator access is required to record a manual payment'], 403);
        }
        $request->validate([
            'subscription_id' => 'required|exists:n_subscriptions,id',
            'user_id' => 'required|string',
            'amount' => 'required|numeric|min:0',
            'payment_method' => 'nullable|string',
            'transaction_id' => 'nullable|string',
            'status' => 'required|in:pending,success,failed,refunded',
            'payment_type' => 'nullable|in:new,renew,upgrade,downgrade'
        ]);

        try {
            $payment = DB::transaction(function () use ($request) {
                $lifecycle = app(\App\Services\SubscriptionLifecycleService::class);
                $lifecycle->lockAccount((string) $request->user_id);
                $subscription = Subscription::whereKey($request->subscription_id)->where('user_id', $request->user_id)
                    ->lockForUpdate()->firstOrFail();
                $transactionId = $request->transaction_id ?: (string) \Illuminate\Support\Str::uuid();
                $payment = PaymentHistory::where('payment_gateway', 'manual')->where('transaction_id', $transactionId)
                    ->lockForUpdate()->first();
                if ($payment) {
                    abort_unless((string) $payment->user_id === (string) $request->user_id
                        && (int) $payment->plan_id === (int) $subscription->plan_id, 409, 'Payment ownership mismatch.');
                } else {
                    $payment = PaymentHistory::create([
                        'subscription_id' => $subscription->id, 'user_id' => $request->user_id,
                        'plan_id' => $subscription->plan_id, 'device_type' => $subscription->plan->device_type,
                        'app_payment_type' => 'subscription', 'amount' => $request->amount,
                        'currency' => 'INR', 'payment_method' => $request->payment_method,
                        'payment_gateway' => 'manual', 'transaction_id' => $transactionId,
                        'status' => $request->status === 'success' ? 'pending' : $request->status,
                        'payment_type' => $request->payment_type ?? 'renew', 'payment_date' => now(),
                        'meta' => $request->meta ?? null,
                    ]);
                }
                if ($request->status === 'success') $lifecycle->settle($payment);
                return $payment->fresh();
            }, 3);

            return response()->json([
                'status' => 'success',
                'message' => 'Payment recorded successfully.',
                'data' => $payment
            ]);

        } catch (Exception $e) {


            return response()->json([
                'status' => 'error',
                'message' => 'Payment processing failed.',
                'error' => $e->getMessage()
            ], 500);
        }
    }


    /**
     * Get payment history by user
     */
    public function getByUser($userId)
    {
        $payments = PaymentHistory::where('user_id', $userId)
            ->orderByDesc('created_at')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $payments
        ]);
    }
}