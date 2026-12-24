<?php

namespace App\Services;

use App\Models\MovieModel;
use App\Models\New\Episode;
use App\Models\New\Season;
use Carbon\Carbon;

final class HolidayFreeAccess
{
    public function active(): bool
    {
        $now = Carbon::now('Asia/Kolkata');

        return config('playback.holiday_free_enabled', true)
            && $now->gte(Carbon::parse('2026-12-25 00:00:00', 'Asia/Kolkata'))
            && $now->lt(Carbon::parse('2027-01-01 00:00:00', 'Asia/Kolkata'));
    }

    public function allows(MovieModel|Episode $content): bool
    {
        if (! $this->active() || $content->isPayPerView
            || $content->status !== 'Published'
            || ! ($content instanceof Episode ? $content->is_active : $content->isEnable)) {
            return false;
        }

        // A season sold as PPV must not be unlocked through a premium episode.
        return ! $content instanceof Episode
            || ($content->season !== null && ! $content->season->isPayPerView);
    }

    /** Project original, cached catalog data only at the response boundary. */
    public function project(array $payload): array
    {
        if (! $this->active()) {
            return $payload;
        }

        $seasonIds = [];
        $collect = function (array $node) use (&$collect, &$seasonIds): void {
            if (isset($node['season_id'])) {
                $seasonIds[] = (string) $node['season_id'];
            }
            foreach ($node as $value) {
                if (is_array($value)) {
                    $collect($value);
                }
            }
        };
        $collect($payload);
        $seasons = $seasonIds === [] ? [] : Season::query()
            ->whereIn('id', array_unique($seasonIds))
            ->pluck('isPayPerView', 'id')->all();

        $project = function (array &$node, bool $parentPpv = false) use (&$project, $seasons): void {
            $ppv = $parentPpv;
            foreach (['isPayPerView', 'isPPV', 'ppv'] as $key) {
                $ppv = $ppv || filter_var($node[$key] ?? false, FILTER_VALIDATE_BOOLEAN);
            }
            if (isset($node['season_id'])) {
                // Missing/orphaned seasons fail closed, just like playback.
                $ppv = $ppv || ! array_key_exists((string) $node['season_id'], $seasons)
                    || (bool) ($seasons[(string) $node['season_id']] ?? true);
            }
            $visible = (! isset($node['status']) || $node['status'] === 'Published');
            foreach (['isEnable', 'is_active'] as $key) {
                if (array_key_exists($key, $node)) {
                    $visible = $visible && filter_var($node[$key], FILTER_VALIDATE_BOOLEAN);
                }
            }
            if (! $ppv && $visible) {
                foreach (['isPremium', 'premium'] as $key) {
                    if (array_key_exists($key, $node)) {
                        $node[$key] = false;
                    }
                }
            }
            foreach ($node as &$value) {
                if (is_array($value)) {
                    $project($value, $ppv);
                }
            }
            unset($value);
        };
        $project($payload);

        return $payload;
    }
}
