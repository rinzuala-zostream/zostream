# API response latency: 25 December 2026

Evidence came from the supplied production logs and process samples. No live
server commands were executed from this workspace.

## Findings

- The initial 500 errors were Redis connection failures. The supplied Redis log
  identified a corrupt AOF tail. The operator backed up Redis, repaired 1,379
  bytes and restarted it successfully. This is separate from the remaining CPU
  saturation and latency.
- Four vCPUs were busy, with PHP-FPM workers and MySQL consuming most CPU. Reducing
  the shared PHP 8.4 pool from 60 to 16 workers reduced allowed concurrency; it
  did not eliminate demand. The shared pool also serves other sites.
- The supplied MySQL EXPLAIN estimated 14.3 million index entries for the event
  summary. Two identical summaries were observed running for 86–87 seconds.
- Recent FPM traces show recommendation HTTP calls, synchronous WhatsApp sends,
  and repeated ads schema queries. Traces show elapsed-time samples, not CPU
  attribution. Earlier bcrypt traces are not justification to reduce hash cost.
- Of the latest 5,000 logged requests, 818 unread-chat requests and 166 chat-join
  requests returned 404. Client retries/polling against these retired paths still
  require client changes. These backend fixes do not stop that traffic.

## Changes

- Ad serving checks columns in a batch per table instead of re-fetching each
  table's column list for every column. Readiness is cached for 60 seconds when
  complete and 5 seconds when incomplete, keyed by connection configuration and
  required columns. Cache outages fall back to checking the actual schema.
  Schema rollback can leave a positive readiness result for up to 60 seconds.
- Recommendation AI cache misses use a per-result nonblocking lock. A duplicate
  caller gets the existing live-section fallback while another worker computes
  the AI result. User, content mode, age restrictions, model version and live
  data version remain in the result key.
- Failed/invalid recommendation service calls open a shared 10-second retry
  cooldown for that service URL. During cooldown, callers use the existing live
  fallback. Already running HTTP calls are not canceled; this is not a global
  service concurrency limit. Healthy calls retain their existing timeout.
- Identical event summaries are cached for 60 seconds, keyed by analytics
  connection, UTC date range, platform, app version and user. A 300-second lock
  prevents duplicate cold scans during normal query execution. A caller that
  cannot acquire it within 2 seconds receives the V4 `REPORT_REFRESHING` error
  (503, `Retry-After: 5`), rather than starting another identical scan. Different
  filters still run independently. A cold scan remains expensive; this change
  does not replace an aggregate-table/index redesign. Other overview fields can
  be fresher than the cached event summary.
- Synchronous WhatsApp sends have explicit 3-second connect and 10-second total
  timeouts. Both are configurable, clamped to at least one second. There is no
  automatic retry, since a timed-out send may have been accepted by the provider.
  Existing callers retain their error handling. No OTP hashing or authentication
  rules were changed.

## Deploy and verify

Use the existing release workflow to deploy the changed PHP files and new
`app/Support/Database/SchemaReadiness.php` together. No migration, dependency
installation, asset build, Redis flush or cache driver change is required. Keep
the production shared Redis cache; locks must be shared by all web workers.

The runtime-only patch generated for this change can alternatively be uploaded
to `/tmp/zostream-api-performance-fix.patch`. From `/var/www/zostream.in`, first
run `git apply --check /tmp/zostream-api-performance-fix.patch`. A failure means
the deployed source differs; do not force the patch. Back up these paths before
applying a compatible patch:

```
app/Http/Controllers/Api/V4/AdServingController.php
app/Http/Controllers/Api/V4/AnalyticsReportController.php
app/Http/Controllers/WhatsAppController.php
app/Services/HomeRecommendationService.php
config/recommender.php
config/services.php
```

Apply the patch using `git apply /tmp/zostream-api-performance-fix.patch`, then
rebuild the config cache using `php artisan config:cache` and gracefully reload
the actual web service using `systemctl reload php8.4-fpm`. No new environment
values are required; defaults apply. Configurable additions are:

```
RECOMMENDER_SERVICE_RETRY_SECONDS=10
WHATSAPP_CONNECT_TIMEOUT=3
WHATSAPP_TIMEOUT=10
```

Verify Redis access through the application, successful catalog/ads/playback and
OTP requests, recommendation service health, and PHP-FPM/Laravel logs. Repeating
the same event-summary filters within 60 seconds should reuse the summary.
Observe `REPORT_REFRESHING` responses and retry after the given delay; avoid
repeated refresh clicks. Compare CPU, per-endpoint response times, 499/5xx counts
and FPM queue depth over comparable traffic windows. No production speedup has
yet been measured. Preserve the earlier FPM backup for rollback if the 16-worker
limit worsens queuing.

Validation: 67 targeted PHPUnit tests passed (456 assertions). The PHP 8.5 local
runner reported five deprecations. Coverage includes ads workflows, schema
expiry and cache outage, recommendation cooldown/recovery and simulated lock
contention, analytics filter isolation/expiry and simulated lock contention,
WhatsApp timeout options/no automatic retry, ingestion, and recommendation
controller behavior. Production Redis multi-process locking and MySQL query
performance were not exercised by these SQLite/array-cache tests.

## Follow-up: complete dashboard aggregates

The subsequent production trace at 14:22:51 still sampled the overview query
that extracts many playback JSON fields and calculates sums and averages. The
initial event-summary cache did not cover this query. The next change caches the
complete overview and quality response bodies for 60 seconds, using the same
refresh-lock behavior. The outer lock is acquired before any report SQL starts;
concurrent identical requests therefore cannot repeat the overview's other
aggregates before reaching the event-summary lock.

Keys include all validated filters (including content type, timezone and UTC
bounds) and both analytics and catalog connection configurations. Request
validation and route authentication/authorization still run before a cached
response is served. Only successful complete bodies are cached. HTTP response
objects and request IDs are not cached, and responses explicitly use private,
no-store browser caching. Counts and titles may be up to 60 seconds old. Presence
remains independent and is not cached by this change. The first report build and
reports with different filters can still be expensive.

The incremental runtime patch is `/tmp/zostream-analytics-overview-fix.patch`.
It changes only `AnalyticsReportController.php`, based on the preceding fixes.
Check compatibility using `git apply --check` before backing up that controller
and applying the patch. Gracefully reload PHP 8.4 afterward; no migration or
route/config change is needed for this follow-up.

Follow-up validation: all 29 analytics dashboard/ingestion tests passed (171
assertions, five PHP deprecations). New tests verify that repeated overview and
quality calls execute zero queries on both connections, overview filter isolation
and 60-second expiry, and simulated refresh contention returning 503 with zero
report SQL. No live CPU reduction has been measured for this follow-up.
