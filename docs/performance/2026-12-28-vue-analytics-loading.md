# Vue analytics loading and database work — 28 December 2026

## Changes

The Vue page now renders online presence, historical overview and app quality
independently. Each section keeps its own loading/error state. An unavailable
quality or overview endpoint no longer hides the other sections. Existing data
stays visible during refresh, with a generated-at timestamp and an explicit
notice when a saved report is being served.

Apply/Refresh loads only the selected tab. Revisiting a tab reuses recent data
for up to 60 seconds within the mounted page (five seconds for a server-marked
stale result). The cache holds at most 24 results, is scoped to the admin user,
and is discarded on unmount. Local cache hits never extend a timestamped report
beyond the backend's five-minute snapshot window. An older already visible
result can remain during a failed refresh, alongside its timestamp and error. An explicit refresh bypasses the local
cache but respects the server cache.

Identical requests within a section share one in-flight request. Superseded
filters cancel the old fetch and reject late responses. Unmount cancels pending
requests; a 90-second timeout prevents indefinite report loading. Cancellation
in the browser does not guarantee that an already running MySQL query stops.
The existing 30-second timer still polls only presence, and skips hidden pages
and other tabs. Draft global filters no longer silently change that timer's
query before Apply. Detail filter submissions also apply the displayed global
filters.

The backend caches overview, quality, content aggregates, SDK insights and error
groups. Each snapshot is fresh for 60 seconds and retained for at most 300 seconds.
A stale snapshot returns immediately and Laravel schedules a refresh after
sending the response. A shared nonblocking lock prevents concurrent refreshes
of the same report. Empty caches retain the existing two-second lock wait and
503 REPORT_REFRESHING/Retry-After response. Cache keys include normalized report
filters, the sorted query (including search, dimension and pagination), and both
database connection configurations. Authentication/authorization and validation
still precede cache use. Responses remain private/no-store at the browser layer.
Failed builds do not replace successful snapshots or extend their deadline.
Failed background builds have a 15-second per-report retry cooldown.

The overview now computes ordinary playback totals and JSON engagement totals
in one aggregate query rather than scanning the same playback range twice.
Session/event/error-event detail lists remain paginated SQL requests; online
presence remains independent of historical report caching.

The V4 response middleware preserves deliberate HttpResponseException responses,
including REPORT_REFRESHING and Retry-After, rather than converting a directly
propagated response exception into an internal error.

Admin Vue token-refresh failures now clear credentials only for explicit
invalid/expired/revoked session/token responses. Network failures, 429, 5xx,
unrecognized 4xx and incomplete refresh successes retain the saved session.
Shared JSON/media refresh and stale-session protections remain in place.

## Deployment and limits

Deploy the changed PHP files and rebuild/publish the Vue assets together through
the existing release workflow. No migration, cache flush, new environment value
or queue worker is required for these changes. Use the shared production cache
with atomic lock support, and rebuild any normal release caches as usual.

Laravel's deferred callback still occupies an FPM worker after the client gets
its response. This improves response time for saved reports; it does not move
work to another machine. Locks are per report key, so different filters can
still build concurrently. A first-ever report or a snapshot older than five
minutes must still execute the report SQL. The grouped/distinct/JSON calculations
can remain expensive on a large range. No production index changes or daily
rollup tables were introduced without actual MySQL plans and cardinalities.

Stale report values can be up to five minutes old. Generated-at metadata records
report-build time, rather than a transactional snapshot across all source tables.
Live presence remains refreshed separately. There is no automatic report retry
loop and no claim of a measured production CPU/latency improvement. Production
SQL plans, concurrency and FPM behavior still need release verification.

No production deployment or database modification was performed in this task.

## Local verification

- 24 targeted frontend tests passed: real Vue page rendering, independent section
  failures/loading, active-tab refresh, presence timer guards, cache reuse,
  superseded requests, timeout, metadata and admin token refresh behavior.
- 69 targeted backend tests passed (906 assertions), covering analytics/API,
  stale response without report SQL, deferred refresh, lock contention,
  failed-refresh cooldown and fixed expiry, filter isolation, V4 status/header
  preservation, admin idle expiry and token recovery. PHP 8.5 emitted five
  existing deprecations.
- Production Vite build passed; the existing large-chunk warning remains.
- The broader frontend run was not fully passing. The unchanged
  subscription-edit test renderer lacks a style object; its two tests also fail
  in isolation with `Cannot set properties of undefined (setting 'display')`.
  That fixture mocks the API client and does not load the analytics page.
- No live database, MySQL query plan, PHP-FPM timing, production Redis
  concurrency or browser deployment was exercised. SQLite/array-cache tests
  verify behavior rather than a production latency or CPU reduction.
