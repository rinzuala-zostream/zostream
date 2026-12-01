<?php

namespace App\Models;

use App\Models\New\Season;
use App\Support\Catalog\MovieCatalogRevision;
use Illuminate\Database\Eloquent\Model;

class MovieModel extends Model
{
    protected $table = 'movie';    // adjust if your table name is different

    protected $primaryKey = 'num'; // Since the primary key is 'num', not 'id'
    public $incrementing = true;   // true if it's AUTO_INCREMENT

    public $timestamps = false;

    protected $casts = [
        'isProtected' => 'boolean',
        'isBollywood' => 'boolean',
        'isCompleted' => 'boolean',
        'isDocumentary' => 'boolean',
        'isAgeRestricted' => 'boolean',
        'isDubbed' => 'boolean',
        'isEnable' => 'boolean',
        'isHollywood' => 'boolean',
        'isKorean' => 'boolean',
        'isMizo' => 'boolean',
        'isPayPerView' => 'boolean',
        'isPremium' => 'boolean',
        'isSeason' => 'boolean',
        'isSubtitle' => 'boolean',
        'isChildMode' => 'boolean',
        'ppv_gst_enabled' => 'boolean',
        'ppv_gst_amount' => 'decimal:2',
        'ppv_platform_fee_enabled' => 'boolean',
        'ppv_platform_fee_amount' => 'decimal:2',
        'ppv_share_enabled' => 'boolean',
        'ppv_zostream_share_percent' => 'decimal:2',
        'ppv_owner_share_percent' => 'decimal:2',
        'create_date' => 'date',
        'release_on' => 'date',
        'updated_at' => 'datetime',

    ];

    protected $fillable = [
        'cover_img',
        'opt_cover_url',
        'title_img',
        'hero_img',
        'create_date',
        'description',
        'director',
        'duration',
        'genre',
        'age_rating',
        'id',
        'isProtected',
        'isBollywood',
        'isCompleted',
        'isDocumentary',
        'isAgeRestricted',
        'isDubbed',
        'isEnable',
        'isHollywood',
        'isKorean',
        'isMizo',
        'isPayPerView',
        'isChildMode',
        'isPremium',
        'isSeason',
        'isSubtitle',
        'subtitle',
        'poster',
        'opt_poster_url',
        'release_on',
        'title',
        'url',
        'dash_url',
        'hls_url',
        'views',
        'token',
        'status',
        'ppv_amount',
        'ppv_gst_enabled',
        'ppv_gst_amount',
        'ppv_platform_fee_enabled',
        'ppv_platform_fee_amount',
        'ppv_share_enabled',
        'ppv_zostream_share_percent',
        'ppv_owner_share_percent',
        'updated_at',
    ];

    protected static function booted(): void
    {
        // Recommendation indexes and public catalog lists share this
        // generation. Bump on both sides of writes so concurrent readers
        // cannot publish stale data under the post-write generation.
        static::creating(function (): void {
            MovieCatalogRevision::bumpIfAvailable();
        });
        static::created(function (): void {
            MovieCatalogRevision::bumpIfAvailable();
        });
        static::updating(function (MovieModel $movie): void {
            if ($movie->isDirty()) {
                MovieCatalogRevision::bumpIfAvailable();
            }
        });
        static::updated(function (MovieModel $movie): void {
            if ($movie->wasChanged()) {
                MovieCatalogRevision::bumpIfAvailable();
            }
        });
        static::deleting(function (): void {
            MovieCatalogRevision::bumpIfAvailable();
        });
        static::deleting(function (MovieModel $movie): void {
            $movie->trailerRecords()->delete();
        });
        static::deleted(function (): void {
            MovieCatalogRevision::bumpIfAvailable();
        });
    }

    /**
     * The legacy movie table does not allow a NULL subtitle value. Laravel's
     * ConvertEmptyStringsToNull middleware turns an empty admin form field into
     * NULL, so normalize it at the model boundary for both create and update.
     */
    public function setSubtitleAttribute(?string $value): void
    {
        $this->attributes['subtitle'] = $value ?? '';
    }

    public function seasons()
    {
        return $this->hasMany(Season::class, 'movie_id', 'num');
    }

    public function trailerRecord()
    {
        return $this->hasOne(Trailer::class, 'movie_id', 'num');
    }

    public function trailerRecords()
    {
        return $this->hasMany(Trailer::class, 'movie_id', 'num')->orderBy('id');
    }

}
