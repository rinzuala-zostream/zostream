<?php

namespace App\Models\New;

use App\Models\UserModel;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Subscription extends Model
{
    use HasFactory;

    protected $table = 'n_subscriptions';

    protected $fillable = [
        'user_id',
        'plan_id',
        'start_at',
        'end_at',
        'is_active',
        'renewed_by',
        'expiry_mode',
        'whatsapp_reminder_sent_for',
        'whatsapp_reminder_days_left',
    ];

    protected $hidden = ['expiry_mode', 'isp_access'];

    protected $casts = [
        'isp_access' => 'array',
        'start_at' => 'datetime:F j, Y',
        'end_at' => 'datetime:F j, Y',
        'is_active' => 'boolean',
        'whatsapp_reminder_sent_for' => 'date',
        'whatsapp_reminder_days_left' => 'integer',
    ];

    /*
    |--------------------------------------------------------------------------
    | Relationships
    |--------------------------------------------------------------------------
    */

    public function plan()
    {
        return $this->belongsTo(Plan::class, 'plan_id');
    }

    public function user()
    {
        return $this->belongsTo(UserModel::class, 'user_id', 'uid');
    }

    public function devices()
    {
        return $this->hasMany(Devices::class, 'subscription_id');
    }

    public function activeStreams()
    {
        return $this->hasMany(ActiveStream::class, 'subscription_id');
    }

    public function streamEvents()
    {
        return $this->hasMany(StreamEvent::class, 'subscription_id');
    }

    public function scopeActiveForUserAndDeviceType(Builder $query, $userId, string $deviceType): Builder
    {
        return $query->where('user_id', $userId)
            ->currentlyActive()
            ->whereHas('plan', function (Builder $planQuery) use ($deviceType) {
                $planQuery->where('device_type', strtolower(trim($deviceType)));
            });
    }

    public function accessSnapshot(): array
    {
        return [
            'plan_id' => $this->plan_id, 'start_at' => $this->start_at?->toDateTimeString(),
            'end_at' => $this->end_at?->toDateTimeString(), 'expiry_mode' => $this->expiry_mode,
            'is_active' => (bool) $this->is_active,
        ];
    }

    public function independentView(): self
    {
        $copy = clone $this;
        if ($this->isp_access !== null) {
            $copy->forceFill(($this->isp_access['independent'] ?? []) + [
                'is_active' => false, 'start_at' => now(), 'end_at' => now(),
            ]);
            $copy->unsetRelation('plan');
        }
        return $copy;
    }

    public function independentEndAt(): ?Carbon
    {
        $access = $this->independentView();
        return $access->is_active ? $access->effectiveEndAt() : null;
    }

    public function scopeCurrentlyActive(Builder $query): Builder
    {
        $at = Carbon::now();
        return $query->where('is_active', true)->where('start_at', '<=', $at)
            ->where(fn ($q) => $q->where(fn ($q) => $q->where('expiry_mode', 'instant')->where('end_at', '>', $at))
                ->orWhere(fn ($q) => $q->whereNull('expiry_mode')->where('end_at', '>=', $at->copy()->startOfDay())));
    }

    public function scopeExpired(Builder $query): Builder
    {
        $at = Carbon::now();
        return $query->where(fn ($q) => $q->whereNull('end_at')
            ->orWhere(fn ($q) => $q->where('expiry_mode', 'instant')->where('end_at', '<=', $at))
            ->orWhere(fn ($q) => $q->whereNull('expiry_mode')->where('end_at', '<', $at->copy()->startOfDay())));
    }

    public function effectiveEndAt(): ?Carbon
    {
        if (! $this->end_at) return null;
        // Historical records were accessible until the next local midnight. Preserve that promise.
        return $this->expiry_mode === 'instant' ? $this->end_at->copy()
            : $this->end_at->copy()->startOfDay()->addDay();
    }

    public function isActive(): bool
    {
        $at = Carbon::now();
        return $this->is_active && $this->start_at && $this->start_at->lte($at)
            && $this->effectiveEndAt()?->gt($at);
    }

    public static function endAtIsExpired($endAt): bool
    {
        return ! $endAt || Carbon::parse($endAt)->lte(Carbon::now());
    }

    public static function endAtForDuration(Carbon $startAt, int $durationDays): Carbon
    {
        if ($durationDays <= 0) throw new \InvalidArgumentException('Subscription duration must be positive.');
        return $startAt->copy()->addDays($durationDays);
    }

    public static function renewEndAt(?Carbon $currentEndAt, Carbon $startAt, int $durationDays): Carbon
    {
        return self::endAtForDuration($currentEndAt && $currentEndAt->gt($startAt) ? $currentEndAt : $startAt, $durationDays);
    }

    public function extend(): void
    {
        if (! $this->plan) return;
        $updated = app(\App\Services\SubscriptionLifecycleService::class)->grant(
            (string) $this->user_id, $this->plan, 'model_extend', hash('sha256', (string) \Illuminate\Support\Str::uuid())
        );
        $this->setRawAttributes($updated->getAttributes(), true);
    }

    public function deactivate(): void
    {
        \Illuminate\Support\Facades\DB::transaction(function () {
            app(\App\Services\SubscriptionLifecycleService::class)->lockAccount((string) $this->user_id);
            $current = self::whereKey($this->id)->lockForUpdate()->firstOrFail();
            if ($current->isp_access !== null) {
                $state = $current->isp_access;
                $state['independent']['is_active'] = false;
                foreach ($state['benefits'] as &$benefit) $benefit['is_active'] = false;
                unset($benefit);
                $current->forceFill(['isp_access' => $state]);
            }
            $current->is_active = false;
            $current->save();
        }, 3);
    }
}
