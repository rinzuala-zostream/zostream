<?php

namespace App\Models\New;
use App\Models\MovieModel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Season extends Model
{
    use HasFactory;

    protected $table = 'seasons';
    protected $primaryKey = 'num';

    protected $fillable = [
        'id',
        'movie_id',
        'isPayPerView',
        'amount',
        'ppv_gst_enabled', 'ppv_gst_amount',
        'ppv_platform_fee_enabled', 'ppv_platform_fee_amount',
        'ppv_share_enabled', 'ppv_zostream_share_percent', 'ppv_owner_share_percent',
        'season_number',
        'title',
        'description',
        'poster',
        'release_date',
        'status',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'ppv_gst_enabled' => 'boolean',
        'ppv_gst_amount' => 'decimal:2',
        'ppv_platform_fee_enabled' => 'boolean',
        'ppv_platform_fee_amount' => 'decimal:2',
        'ppv_share_enabled' => 'boolean',
        'ppv_zostream_share_percent' => 'decimal:2',
        'ppv_owner_share_percent' => 'decimal:2',
        'season_number' => 'integer',
        'release_date' => 'date:Y-m-d',
        'isPayPerView' => 'boolean'
    ];

    public function movie()
    {
        return $this->belongsTo(MovieModel::class, 'movie_id', 'num');
    }

    public function episodes()
    {
        return $this->hasMany(Episode::class, 'season_id', 'id');
    }
}
