# Live CPU optimization — 29 December 2026

## Result and limits

Three bounded application changes were tested and deployed at 07:32:38 UTC.
The production PHP-FPM request queue was zero during final verification.
Origin checks returned `/up` 200 in 35 ms, public home 200 in 100 ms, and
unauthenticated account 401 in 39 ms.

Two ordinary-traffic windows of approximately 30 seconds produced:

| Metric | Before | After |
| --- | ---: | ---: |
| Host application/kernel busy CPU | 53.13% | 46.16% |
| Idle CPU | 37.56% | 44.92% |
| I/O wait | 4.65% | 5.36% |
| CPU steal | 4.67% | 3.55% |
| FPM completions | 2,566 | 2,261 |
| FPM completions/second | 85.2 | 75.2 |
| Estimated FPM CPU milliseconds/request | 15.50 | 14.78 |
| Filter 200 calls | 137 | 106 |
| Filter estimated CPU milliseconds/request | 19.34 | 17.08 |
| Filter mean elapsed milliseconds | 34.90 | 29.22 |
| Event batch 200 calls | 150 | 149 |
| Event batch estimated CPU milliseconds/request | 29.33 | 27.79 |
| Event batch mean elapsed milliseconds | 97.19 | 75.68 |
| Presence 200 calls | 557 | 565 |
| Presence estimated CPU milliseconds/request | 9.84 | 9.54 |

CPU busy is user/nice/system/IRQ/softIRQ time, excluding idle, I/O wait and
steal. Traffic fell approximately 12%; OTP, payload sizes and route mix varied.
The seven-percentage-point host CPU change cannot all be attributed to this
patch. Mean estimated FPM CPU/request fell approximately 4.6%. These are short
observational windows, not a load test or a capacity guarantee for 1,000 users.
An earlier window measured 62.83% busy, 11.71% I/O wait and 7.15% steal,
demonstrating that resource contention varied during the investigation.

## Changes

- `New/MovieController::filter()` now uses the existing 30-second revision-keyed
  public catalog cache. Cached values contain serialized catalog arrays. Keys
  include validated filters, Mizo/kids/age visibility, resolved page and
  pagination origin/path. Catalog edits invalidate via the existing revision
  mechanism. Invalid requests still validate before cache access, and cache
  failure retains the existing database fallback.
- `AnalyticsCollectionSetting::enabled()` reads cached true or false without
  taking a refresh lock. Cache misses still acquire the shared lock, recheck,
  and preserve Firebase timeouts, failure caching and fail-closed behavior.
- Event batches prepare timestamps and JSON before their transaction, acquire
  event uniqueness locks in consistent event-ID order, and retry concurrency
  failures at most three times. Attempt-local results reset on retry. Accepted,
  ignored and engagement events retain upload order; side effects run only
  after commit, preserving per-event insert idempotency.

## Validation and deployment

138 tests and 1,241 assertions passed across catalog ordering/cache isolation,
analytics ingestion/settings, V4 API contracts, holiday projections and playback
security. Five existing PHP 8.5 deprecations were reported. The new deadlock test
injects a concurrency exception after a partial batch, verifies rollback and
retry, and checks one engagement call. It does not simulate real concurrent
MySQL clients.

All three original production hashes matched local HEAD before deployment.
Originals, staged files, hash manifests and an executable rollback script are
retained in this private server directory:

`/var/backups/zostream-redis-recovery-20261229-5gMLyq/cpu-opt`

Staged files passed the production PHP syntax checker. Deployment preserved
existing ownership/mode, used atomic file replacement, waited for OPcache's
timestamp recheck, and included automatic rollback on endpoint validation
failure. No rollback was required. The before/after public filter responses
differed only in the per-request `meta.request_id` value. No service restart,
authentication change, database schema change, client update or cache flush
was used for this patch.

The earlier outage recovery had already restored config/route caches; they
were present throughout these two measurements. Actual FPM OPcache had about
162 MB free of 256 MB, 99.992% hits and no fullness/restart pressure. Increasing
OPcache or PHP worker count was not justified by these observations.

## Remaining work

Presence 401s remained approximately 26–27% of presence completions. Deployed
client refresh/retry behavior should be investigated by version without
weakening token expiry/revocation checks. OTP hashing was left intact.

Post-deployment logs still contained SQL deadlocks and integrity errors;
bounded recent-log groups included analytics_events deadlocks, MySQL deadlocks
and user-table integrity errors. This patch does not establish that all SQL
failures are eliminated. Further database work needs current query/lock
evidence and careful isolation from unrelated ISP/account operations.

Read-only MySQL digest access used the existing root Unix-socket account;
no privileges or instrumentation settings were changed. Prepared application
SELECT/INSERT work was not exposed adequately by the available digest summary,
so its cumulative statement waits were not used to attribute database CPU or
justify speculative indexes. Process sampling confirmed MySQL also consumed
CPU; FPM CPU estimates do not include it.

Measurements used `/proc/stat` deltas and new completions from the existing
six-field FPM CPU log, classified against 705 registered route templates.
No query strings, tokens, customer IDs, raw request bodies or access-log lines
were printed. Process CPU deltas undercount exited/recycled workers, so route
comparisons use the completion-log estimates rather than process lifetime CPU.
