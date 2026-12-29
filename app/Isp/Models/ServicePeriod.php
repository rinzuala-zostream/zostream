<?php

namespace App\Isp\Models;

use Illuminate\Database\Eloquent\Model;

class ServicePeriod extends Model
{
    protected $table = 'isp_service_periods';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['starts_on' => 'date', 'ends_on' => 'date', 'service_value' => 'decimal:2',
            'parent_percentage' => 'decimal:2', 'parent_share' => 'decimal:2', 'branch_share' => 'decimal:2'];
    }
}
