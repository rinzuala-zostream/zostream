<?php

namespace App\Http\Controllers\Api\V4;

use App\Http\Controllers\Controller;
use App\Http\Controllers\New\PaymentController;
use App\Http\Controllers\New\SubscriptionController;
use App\Services\PpvPricingService;
use Illuminate\Http\Request;

class BillingController extends Controller
{
    public function __construct(
        private readonly SubscriptionController $subscriptions,
        private readonly PaymentController $payments,
    ) {}

    public function createSubscription(Request $request)
    {
        $userId = $this->userId($request);
        $request->merge(['user_id' => $userId]);

        if (strtolower(trim((string) $request->input('app_payment_type'))) === 'ppv') {
            $quote = app(PpvPricingService::class)->quoteForPurchase(
                $userId,
                trim((string) $request->input('movie_id', '')),
                $request->input('amount')
            );

            if ($quote === null) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'PPV price changed or the selected content is unavailable. Refresh the rental price and try again.',
                ], 422);
            }

            $request->merge(['amount' => $quote['amount']]);
            $request->attributes->set('ppv_pricing_snapshot', $quote['pricing_snapshot']);
        }

        return $this->subscriptions->store($request);
    }

    public function createSubscriptionWithPayment(Request $request)
    {
        $this->forceUser($request);

        return $this->subscriptions->createSubscriptionWithPayment($request);
    }

    public function processPayments(Request $request)
    {
        $request->query->set('user_id', $this->userId($request));
        $request->merge(['user_id' => $this->userId($request)]);

        return $this->payments->processUserPayments($request);
    }

    public function createRazorpayOrder(Request $request)
    {
        return $this->payments->createRazorpaySubscriptionOrder($request);
    }

    public function verifyRazorpayPayment(Request $request)
    {
        return $this->payments->verifyRazorpaySubscriptionPayment($request);
    }

    public function processAppleSubscription(Request $request)
    {
        $this->forceUser($request);

        return $this->payments->processAppleIapSubscription($request);
    }

    public function processAmazonPurchase(Request $request)
    {
        $this->forceUser($request);
        $request->merge(['device_id' => (string) $request->input('auth_device_id')]);

        return $this->payments->processAmazonIapPurchase($request);
    }

    private function forceUser(Request $request): void
    {
        $request->merge(['user_id' => $this->userId($request)]);
    }

    private function userId(Request $request): string
    {
        return (string) $request->input('auth_user_id');
    }
}
