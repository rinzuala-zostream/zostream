<?php

namespace App\Support\Analytics;

use Illuminate\Support\Facades\Cache;
use Kreait\Firebase\Factory;
use Kreait\Firebase\Http\HttpClientOptions;
use Throwable;

class AnalyticsCollectionSetting
{
    // Firebase remains authoritative. Direct Firebase edits propagate within 15s.
    private const TTL_SECONDS = 15;
    private const FAILURE_TTL_SECONDS = 3;

    private function key(): string
    {
        return 'analytics:collection-enabled:v1:'.hash('sha256', (string) config('firebase.database_url'));
    }

    public function enabled(): bool
    {
        try {
            $cache = Cache::store();
            $key = $this->key();

            // Cached false is authoritative too. Only a miss needs to compete
            // for the shared refresh lock and recheck the value under it.
            $cached = $cache->get($key);
            if ($cached !== null) {
                return $cached === true;
            }

            // A shared lock makes the short TTL safe when many workers hit an
            // expired setting together. Recheck after acquiring it because a
            // previous waiter may already have refreshed the value.
            return $cache->lock($this->lockKey($key), 10)->block(4, function () use ($cache, $key): bool {
                $cached = $cache->get($key);
                if ($cached !== null) {
                    return $cached === true;
                }

                try {
                    $enabled = $this->readRemote();
                } catch (Throwable $error) {
                    // Fail closed and briefly cache outages so sequential
                    // requests do not each block on the same failed Firebase
                    // read. Admin publish still replaces this value at once.
                    report($error);
                    $cache->put($key, false, self::FAILURE_TTL_SECONDS);

                    return false;
                }

                $cache->put($key, $enabled, self::TTL_SECONDS);

                return $enabled;
            }) === true;
        } catch (Throwable $error) {
            report($error);

            return false;
        }
    }

    public function publish(bool $enabled): void
    {
        try {
            $cache = Cache::store();
            $key = $this->key();
            $cache->lock($this->lockKey($key), 10)->block(4, function () use ($cache, $key, $enabled): void {
                $cache->put($key, $enabled, self::TTL_SECONDS);
            });
        } catch (Throwable $error) {
            // Firebase was already saved; do not report the admin update as failed.
            report($error);
        }
    }

    protected function readRemote(): bool
    {
        $url = (string) config('firebase.database_url', '');
        if ($url === '') {
            return false;
        }

        return (new Factory)
            ->withHttpClientOptions(
                HttpClientOptions::default()
                    ->withConnectTimeout(2.0)
                    ->withTimeout(4.0)
            )
            ->withServiceAccount((string) config('firebase.credentials'))
            ->withDatabaseUri($url)
            ->createDatabase()
            ->getReference('config/analytics/enabled')->getValue() === true;
    }

    private function lockKey(string $key): string
    {
        return $key.':refresh-lock';
    }
}
