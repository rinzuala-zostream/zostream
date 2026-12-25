# What 800 online users mean for API CPU

## Scope

Read-only review of the current Vue admin, API request paths, analytics SDKs,
database configuration/migrations and the VPS outputs supplied in this session.
The production database was not connected directly from this workspace. Its
previously supplied EXPLAIN, index list, process list and host metrics are the
production evidence available. No runtime code, authentication, schema, or
production setting is changed by this review.

## Conclusion

800 online users can coincide with a fully busy four-vCPU server when their
combined API requests, PHP processing and database work consume its CPU budget.
The online count itself does not establish that the server is undersized, nor
does it explain which endpoint uses the CPU. A properly indexed/cached presence
counter is a different workload from catalog searches, AI results, event writes,
or historical analytics aggregation. The supplied process samples identify PHP
workers as the largest aggregate CPU consumers; slow traces identify elapsed
wait locations, not per-endpoint CPU shares.

## What the Vue number measures

- `resources/js/admin/pages/AnalyticsPage.vue`, `loadOverview()` initially loads
  overview, quality, and presence together. The default historical filter spans
  seven calendar days.
- The repeating 30-second timer calls only `loadPresence()`, not the complete
  historical overview/quality reports. It skips hidden pages, non-overview tabs,
  and an already-running presence timer request. The initial/manual overview
  presence fetch is separate from that guard.
- `AnalyticsPresenceStore` uses a 150-second activity window and distinct-user
  and device sorted sets. Explicit offline updates can remove a device sooner.
  Online users are not simultaneous PHP requests, concurrent viewers, or open
  video connections. One user may have multiple devices.
- Unfiltered snapshot reads up to 100 device metadata records via Redis MGET,
  and uses sorted-set cardinalities for total users/devices. Filtering by user or
  app version reads the active metadata set and filters it in PHP. The count is
  not computed by scanning the historical MySQL analytics_events table.
- Heartbeat updates pipeline 11 Redis commands. The shipped library source has
  a nominal 60-second heartbeat and jitter. Library source is not proof that all
  deployed client versions use those settings or have no duplicate timers.

For illustration only: 800 active devices each sending once per 60 seconds
produce about 13.3 steady-state heartbeat requests/second, plus lifecycle changes
and other requests. 800 distinct users can represent more than 800 devices.

## Request and database work

1. Authenticated requests, including presence, enter `AuthTokenMiddleware` and
   call `SessionTokenModel::findByAccessToken()`. This is a SQL lookup containing
   both hashed-token and transitional legacy-token equality conditions. Expiry
   and revocation checks still run per request. Missing or unsuitable indexes on
   `session_tokens.access_token` could magnify a high-frequency request path;
   the migration history does not establish the deployed base-table indexes.
   Verify the actual index list and an EXPLAIN with synthetic token values.
2. Presence itself uses Redis and does not insert historical analytics rows.
   The route still incurs Laravel/PHP bootstrap, authentication SQL, validation,
   Redis rate limiting and the heartbeat pipeline. It is not a zero-cost request.
3. `batchEvents()` validates up to 50 events, inserts/ignores each event inside
   one transaction, and invokes the engagement tracker for accepted events.
   Playback uploads have a separate SQL persistence path. A large online count
   can therefore create continuing database writes beyond presence traffic.
   Engagement additional SQL depends on its production tracking setting.
4. The earlier supplied event-summary plan estimated about 14.3 million index
   entries, with temporary aggregation/sort. Two identical queries ran for
   86–87 seconds. This is stronger evidence of a historical-report issue than
   the mere existence of 800 online users. An index estimate/cardinality is not
   an exact table row count.
5. The overview JSON aggregation extracts many fields across playback rows and
   computes totals/trends/groups. The newly deployed 60-second complete report
   cache and refresh lock prevent repeated identical computations. They do not
   make cold scans cheap, precompute daily rollups, or cover every insights,
   content, session and error report endpoint.
6. Analytics defaults to the main DB host/database unless its environment
   overrides are set. A named `analytics` Laravel connection does not imply a
   separate MySQL server. The supplied process list placed the event summary in
   `zo_stream_db`, supporting shared resources for that production sample.
7. Every accepted analytics collection check acquires a shared setting lock,
   even on a cached setting hit. A slow Firebase refresh can hold that lock for
   seconds and make other analytics uploads wait/fail closed. This is a
   contention/latency candidate; current evidence does not identify it as a
   dominant CPU consumer. Presence does not call this setting reader itself.
8. Home recommendations read per-user watch/wishlist signals on response-cache
   misses and may call the single-worker Python service. Ad readiness checks,
   recommendation cooldown and duplicate AI work have already been improved.
   The prior HTTP wait traces alone do not establish their CPU share.

## Evidence of avoidable traffic and capacity pressure

- The earlier complete-minute access-log samples contained 3,182–3,390 completed
  requests/minute (about 53–57/second). These are log completions over those
  windows, not a controlled benchmark, arrival rate, or a measure of all sites.
- In an earlier 5,000-request sample, unread chat and room join produced 984
  HTTP 404 responses (19.68%). The backend has retired room chat. These requests
  remain avoidable PHP/bootstrap work until older clients stop them or the web
  server rejects exactly those retired paths before PHP. Current volume after
  deployment must be re-measured; the earlier share need not persist.
- At 50 requests/second, four fully available CPU cores provide an idealized
  80 ms of total server CPU time per request before reserving headroom. This is
  a capacity budget, not measured request CPU time. MySQL, Redis, other sites,
  background work and host steal all consume/reduce that budget.
- The four-vCPU host also serves several unrelated PHP sites. PHP 8.4's 16-worker
  pool is shared. Increasing children cannot create CPU capacity, and can worsen
  contention when CPU is already busy.
- Later vmstat samples showed some idle CPU again, but were short and not
  traffic-normalized. They do not establish a maximum supported online count or
  isolate a causal speedup from any one change.

## Next production checks

Inspect actual token/playback indexes, approximate table sizes, query plans and
the most expensive normalized statement digests. Digest wait time is cumulative
elapsed statement time, not CPU. Compare counter deltas over equivalent windows
to identify current work; an old query can remain top-ranked after optimization.
Do not paste tokens or raw customer rows. Do not add speculative indexes to the
large analytics table during saturation.

Use the findings to prioritize: repair any confirmed auth lookup index problem;
remove retired chat polling; precompute/cache expensive report aggregates;
measure request CPU/duration and database work per endpoint. Preserve token
expiry/revocation checks, OTP hashing, and account/entitlement isolation.
