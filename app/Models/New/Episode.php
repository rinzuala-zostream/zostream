<?php

namespace App\Models\New;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Episode extends Model
{
    use HasFactory;

    protected $table = 'episodes';
    protected $primaryKey = 'num';

    protected $fillable = [
        'id',
        'season_id',
        'isPremium',
        'isPayPerView',
        'amount',
        'ppv_gst_enabled', 'ppv_gst_amount',
        'ppv_platform_fee_enabled', 'ppv_platform_fee_amount',
        'ppv_share_enabled', 'ppv_zostream_share_percent', 'ppv_owner_share_percent',
        'episode_number',
        'title',
        'description',
        'thumbnail',
        'duration',
        'release_date',
        'is_active',
        'status',
        'views'
    ];

    protected $casts = [
        'episode_number' => 'integer',
        'views' => 'integer',
        'isPremium' => 'boolean',
        'duration' => 'integer',
        'amount' => 'decimal:2',
        'ppv_gst_enabled' => 'boolean',
        'ppv_gst_amount' => 'decimal:2',
        'ppv_platform_fee_enabled' => 'boolean',
        'ppv_platform_fee_amount' => 'decimal:2',
        'ppv_share_enabled' => 'boolean',
        'ppv_zostream_share_percent' => 'decimal:2',
        'ppv_owner_share_percent' => 'decimal:2',
        'release_date' => 'date:Y-m-d',
        'is_active' => 'boolean',
        'isPayPerView' => 'boolean',
        'status' => 'string'
    ];

    public function season()
    {
        return $this->belongsTo(Season::class, 'season_id', 'id');
    }
}
