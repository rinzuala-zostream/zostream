<?php

namespace App\Models\New;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class PaymentHistory extends Model
{
    use HasFactory;

    protected $hidden = ['ppv_pricing_snapshot'];

    protected $table = 'n_payment_histories';

    protected $fillable = [
        'subscription_id',
        'user_id',
        'model_id',
        'movie_id',
        'device_type',
        'app_payment_type',
        'amount',
        'currency',
        'payment_method',
        'payment_gateway',
        'transaction_id',
        'status',
        'payment_type',
        'payment_date',
        'expiry_date',
        'meta',
        'plan_id',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $payment) {
            if ($payment->app_payment_type !== 'ppv' || $payment->ppv_pricing_snapshot !== null || ! \Illuminate\Support\Facades\Schema::hasColumn($payment->getTable(), 'ppv_pricing_snapshot')) {
                return;
            }
            $payment->ppv_pricing_snapshot = app(\App\Services\PpvPurchasePricing::class)->capture(
                (string) $payment->movie_id, $payment->amount ?? 0, strtoupper($payment->currency ?: 'INR'),
                $payment->meta['content_type'] ?? null, $payment->payment_date ?: $payment->created_at);
            if (($payment->ppv_pricing_snapshot['discount_cents'] ?? 0) > 0) {
                $payment->ppv_pricing_snapshot = null;
            }
        });
    }

    protected $casts = [
        'ppv_pricing_snapshot' => 'array',
        'meta' => 'array',
        'payment_date' => 'datetime',
        'expiry_date' => 'datetime',
    ];

    public function subscription()
    {
        return $this->belongsTo(Subscription::class, 'subscription_id');
    }

    public function plan()
    {
        return $this->belongsTo(Plan::class, 'plan_id');
    }
}
