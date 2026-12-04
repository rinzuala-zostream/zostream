<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TempPaymentModel extends Model
{
    protected $hidden = ['ppv_pricing_snapshot'];

    protected $table = 'temp_payments'; // Change if your table name is different

    protected $primaryKey = 'id';

    public $timestamps = false; // We’ll use `created_at` manually, not Laravel's timestamps

    protected $fillable = [
        'user_id',
        'user_mail',
        'amount',
        'transaction_id',
        'subscription_period',
        'pg',
        'created_at',
        'device_type',
        'payment_type',
        'content_id',
        'total_pay',
        'paln',
    ];

    protected $casts = [
        'ppv_pricing_snapshot' => 'array',
        'created_at' => 'datetime',
        'amount' => 'decimal:2',
        'subscription_period' => 'integer',
        'total_pay' => 'decimal:2',
    ];
}
