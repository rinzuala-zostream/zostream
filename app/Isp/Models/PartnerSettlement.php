<?php

namespace App\Isp\Models;

use Illuminate\Database\Eloquent\Model;

class PartnerSettlement extends Model
{
    protected $table = 'isp_partner_settlements';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'reviewed_at' => 'datetime'];
    }
}
