# Catalog/search and historical-report cache reuse — 30 December 2026

## Behavior

Repeated public search requests now reuse the existing revision-keyed catalog
cache. Keys include the normalized query, resolved page, enabled-only flag,
age visibility, kids mode and Mizo visibility class. Search caches raw public
results, before V4 entitlement-link removal, holiday projection and request
envelope generation. Those steps still run for each request. Admin search
continues through its own uncached route. No user watch history, token/session,
payment or subscription response was added to a shared cache.

Empty searches still validate before cache access. Successful lists and ordinary
not-found search results can be reused. Model-driven catalog edits invalidate
positive and negative search results via the existing catalog revision. Direct
SQL imports that bypass model invalidation remain bounded by TTL. Public cache
hits use one Redis get instead of a separate has/get pair. Existing cache-failure
database fallback is retained.

Default policy is configured in `config/performance_cache.php`:

| Setting | Default |
| --- | --- |
| Public catalog/search retention | 120 seconds |
| Historical report freshness | 300 seconds |
| Successful historical snapshot retention | 1,800 seconds |
| Historical report/aggregate refresh lock | 1,800 seconds |
| Failed deferred-refresh cooldown | 60 seconds |

The environment overrides are `PUBLIC_CATALOG_CACHE_SECONDS`,
`ANALYTICS_REPORT_FRESH_SECONDS`, `ANALYTICS_REPORT_RETAIN_SECONDS`,
`ANALYTICS_REPORT_LOCK_SECONDS` and
`ANALYTICS_REPORT_FAILURE_COOLDOWN_SECONDS`. Retention is normalized to exceed
freshness; refresh locks are at least as long as retention. Configuration-cache
rebuilding is needed when deploying the new config file or changing overrides.

The previous report lock lasted five minutes, while a recorded historical event
aggregate took 820 seconds under throttling and examined about 37.9 million rows.
The longer lock prevents another identical build starting merely because that
old lock lifetime elapsed. It is not a database query execution timeout.

Historical snapshots stay fresh for five minutes. After that they return
immediately with `report_stale=true` and an existing generated-at timestamp;
Laravel schedules the guarded refresh after sending the response. Added metadata
includes `report_fresh_seconds` and `report_cache_expires_at`. Only a completed,
successful build replaces a snapshot and starts a new retention deadline.
Failed builds and stale reads do not extend the last success. Empty-cache
contention retains the retryable 503/Retry-After behavior. Aggregate event counts
also reuse results for the configured freshness period.

Existing report keys are retained so deployment can reuse saved results. Old
entries retain their shorter existing Redis TTL until rebuilt. No cache flush
is required. Online presence remains independent and live. The Vue browser cache
keeps its conservative existing freshness/maximum-age checks; this backend-only
change does not require a frontend build. Its saved-report notice and timestamp
continue to describe older server snapshots.

## Limits

The first report for an uncached filter/range must still execute its SQL, and
different filters can build concurrently. A new SQL rollup design remains needed
to eliminate large historical scans. A build longer than the configured lock
lifetime could still overlap another build. Deferred refreshes continue to occupy
an FPM worker. Public cache outage/lock failures retain their prior database
fallback, so this change is not a global admission-control mechanism.

Historical results may now be up to 30 minutes old while a refresh is unavailable.
Catalog results have a two-minute TTL, with the existing edit invalidation path.
No claim that Hostinger CPU limitations can never return is made.

## Local verification

197 targeted tests passed with 1,562 assertions and five existing PHP 8.5
deprecations. Coverage includes warm-search avoidance of movie queries, query
normalization, cross-user visibility classes, kids/adult separation, pagination,
admin separation, negative-cache invalidation, catalog edit invalidation, TTL
expiry, cache outage fallback, report filter isolation, stale/failure behavior,
bounded extended retention and a real cache lock that remains held after a
simulated five-minute build. API authentication, playback security, holiday
projection, presence and configuration-cache compatibility checks also passed.

An initial lock timing test stalled because its simulated clock prevented a
blocking timeout from advancing. That local PHPUnit process was stopped and the
fixture changed to check nonblocking acquisition against the held real cache
lock. The corrected targeted suite passed; no production process was stopped.

## Production deployment and verification

Activated at 13:33:43 UTC on 30 December 2026. Original source hashes matched
local HEAD before staging. Originals, staged source/config, effective-config
digests, probe results and guarded rollback are retained privately at:

`/var/backups/zostream-cache-reuse-20261230-9y0fmctc`

The config digest matched before/after after excluding only the newly introduced
`performance_cache` namespace. The `.env` hash was unchanged. New settings were
confirmed as 120/300/1800/1800/60 seconds. Production syntax checks passed. Source
and config-cache files were replaced atomically, preserving ownership/modes.
Existing cache keys were retained; no Redis flush, migration, frontend build,
service restart or authentication change was performed.

Production CLI probes verified:

- A repeated not-found public search previously executed two movie queries on
  each call. After deployment its cold call executed two, and its warm call zero.
  Status and result identity remained unchanged. The warm controller call took
  about 1.1 ms; this excludes application bootstrap and HTTP/network time.
- A positive search selected from published eligible catalog content executed
  one movie query cold and zero warm, with the same item identity and status 200.
  No titles, playback links or customer values were printed by the probes.
- A temporary synthetic report built once, reused with zero SQL, reported
  five-minute freshness and 30-minute retention, and held an actual Redis
  refresh lock with TTL 1,800 seconds. Its temporary snapshot was deleted. This
  deliberately avoided executing a real multi-million-row historical query.
- Config and route caches remained active. Public health/admin/catalog returned
  200 in 0.912/0.918/1.024 seconds; an unauthenticated account returned 401 in
  0.919 seconds.

The guarded `rollback.py` restores original source/config only if current hashes
still match this deployment. Existing cache entries keep their already assigned
TTLs, including extended historical snapshots, until they expire or refresh.
No overall production CPU reduction or guarantee against future throttling is
inferred from these short functional probes.

## Git integrity recovery during synchronization

Production Git initially could not read HEAD because 22 loose objects, including
the existing `f74327cf` commit, were zero bytes. Exact replacements were obtained
from the already-authorized local repository. Each canonical Git object hash was
verified before transfer and again before atomic replacement. Original empty
objects and Git refs/index/log metadata were backed up in the same private
recovery directory. No refs were changed by this repair. `git fsck --full
--no-reflogs` then exited zero; two older dangling commits were retained.

Four tracked documentation/test files were also zero bytes, and their committed
blobs were among the damaged objects. Their empty working copies were backed up
and restored from the repaired HEAD versions. Nonempty server edits and unrelated
untracked SQL/HLS/backup files were preserved. No live application file was
replaced as part of Git recovery. The cause of the zero-byte files was not
established; together with the earlier AOF damage this warrants provider/storage
follow-up rather than assuming the caching change resolves persistence integrity.
