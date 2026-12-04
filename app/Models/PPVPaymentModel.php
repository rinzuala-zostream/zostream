<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PPVPaymentModel extends Model
{
    protected $hidden = ['ppv_pricing_snapshot'];

    protected $table = 'ppv_payment'; // Change if your table has a different name

    protected $primaryKey = 'id';

    public $timestamps = true; // created_at and updated_at will be auto-managed

    protected $fillable = [
        'user_id',
        'payment_id',
        'platform',
        'movie_id',
        'rental_period',
        'purchase_date',
        'amount_paid',
        'payment_status',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $payment) {
            if (! \Illuminate\Support\Facades\Schema::hasColumn($payment->getTable(), 'ppv_pricing_snapshot')) {
                return;
            }
            $payment->ppv_pricing_snapshot = app(\App\Services\PpvPurchasePricing::class)->capture(
                (string) $payment->movie_id, $payment->amount_paid ?? 0, strtoupper($payment->currency ?: 'INR'), null, $payment->purchase_date ?: $payment->created_at);
            if (($payment->ppv_pricing_snapshot['discount_cents'] ?? 0) > 0) {
                $payment->ppv_pricing_snapshot = null;
            }
        });
    }

    protected $casts = [
        'ppv_pricing_snapshot' => 'array',
        'rental_period' => 'integer',
        'purchase_date' => 'datetime',
        'amount_paid' => 'decimal:2',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];
}
