# Live VPS CPU diagnosis — 28 December 2026

## Scope

Read-only inspection through the user's existing SSH control connection. Four
vCPUs and approximately 16 GB RAM were confirmed. Measurements sampled ordinary
traffic; no load test, deployment, configuration change, privilege grant, service
restart or application-data write was performed. Diagnostic scripts were supplied
on stdin, without installing a tool. Existing phpspy and FPM CPU logging were used.

## Host and process measurements

A 60.04-second interval reported:

| Metric | Result |
| --- | --- |
| Aggregate application/kernel busy CPU | 76.01% of four vCPUs |
| Idle CPU | 20.42% |
| I/O wait | 1.68% |
| CPU steal | 1.90% |
| One-second busy samples | 45.0–99.5% |
| PHP-FPM process CPU | 125.18 seconds, approximately 2.085 cores / 52.1% of VPS capacity |
| MySQL process CPU | 22.65 seconds, approximately 0.377 core / 9.4% of VPS capacity |
| Python processes | 19.73 seconds, approximately 0.329 core / 8.2% of VPS capacity |

Process CPU was calculated from interval changes in /proc process counters, not
lifetime ps percentages. Short-lived/new/exited processes can be undercounted.
The Python group includes diagnostic Python overhead and cannot all be assigned
to the recommendation service. A long-running Python process had server.py in
its command line. Grouped process values and rounded host counters need not sum
exactly.

A separate 30.04-second interval was quieter: 58.61% busy, 33.30% idle, 3.34% I/O
wait and 4.75% steal. PHP used approximately 1.777 cores and MySQL 0.337 core.
These observations establish bursts approaching saturation, not continuous
100% CPU throughout the inspection.

Initial memory output showed about 10.7 GB available. About 1.6 GB was allocated
to swap, with negligible swap traffic during the short vmstat window; allocation
alone does not establish current memory pressure. Root filesystem was about
54.8% used with 87 GiB free. Neither RAM exhaustion nor full disk was demonstrated.
Hostinger limitation state in hPanel was not inspected; steal alone does not
identify its cause.

## PHP request work

The first interval contained 3,967 FPM completions, approximately 66.07/second.
ZoStream accounted for 126.20 seconds of FPM-estimated CPU, versus 0.33 seconds
for the other PHP sites in that interval. Independent process accounting broadly
agrees with the FPM estimate. Other services still contribute separately.

ZoStream responses included 3,306 HTTP 200s and 584 HTTP 401s. Approximately
15% of its completions were rejected as unauthorized. There were also 25 HTTP
429s, 32 HTTP 404s and smaller other status groups. No 5xx completions appeared
in this particular window; that does not rule out errors at other times or an
upstream timeout before a late PHP completion.

| Route/status | Calls in first interval | Mean estimated PHP CPU |
| --- | ---: | ---: |
| POST analytic/presence, 200 | 1,136 | 27.49 ms |
| POST analytic/presence, 401 | 363 | 25.29 ms |
| POST analytic/events/batch, 200 | 203 | 43.79 ms |
| GET catalog/items/filter, 200 | 214 | 36.78 ms |
| GET ads/serve, 200 | 161 | 29.44 ms |
| GET polls, 200 | 145 | 30.00 ms |
| GET catalog/items/search, 200 | 110 | 32.82 ms |
| GET recommendations/home, 200 | 74 | 46.76 ms |
| POST auth/otp/request, 200 | 9 | 301.12 ms |
| POST auth/otp/verify, 200 | 7 | 297.14 ms |

The first capture used static route allowlists because the route cache was absent.
A second capture classified requests against 699 registered route definitions;
459 API templates were available to the matcher. No customer IDs, tokens, query
strings or raw access-log lines were printed.

In the first interval, presence generated 1,499 calls/minute, including 24.2%
401s. Its combined estimated CPU was 40.41 seconds, approximately 0.673 core or
16.8% of four-vCPU capacity. It accounted for about 32% of measured ZoStream PHP
CPU, rather than all host CPU. Multiple devices and lifecycle activity can
increase presence volume; these counters alone do not prove duplicate timers.
The second interval also showed about 24% of presence calls rejected.

## Confirmed cache/runtime findings

- bootstrap/cache/config.php and routes-v7.php were absent; the cache directory
  contained only packages.php and services.php. No alternate cache paths were
  declared in the selected .env settings.
- APP_ENV was production, APP_DEBUG false, CACHE_STORE redis, and QUEUE_CONNECTION
  database. No credentials were printed.
- PHP 8.4 FPM uses a shared dynamic pool with max_children 16 and max_requests 500.
- The deployed report controller already contains the new saved-report refresh
  implementation. The deployed ingestion controller contains batch transactions.
- A passive 20-second phpspy run returned 293 valid project samples. Inclusive
  stacks included dotenv parsing in 35, configuration loading in 33 and route
  registration in 48 samples. PDO and application ingestion/engagement paths
  also appeared. The profiler reported asynchronous read/bad-address failures,
  so the sample is incomplete and biased toward stable stacks.

Missing Laravel config/route caches cause repeated startup work, and that work
was visible in the sampled stacks. Together with approximately 25–30 ms CPU
cost even on rejected/light requests, this is a concrete optimization priority.
It is not a measured statement that a particular percentage of CPU will disappear
after cache generation. Sampling counts include waits and are not exclusive CPU
attribution.

Do not enable config caching blindly: local source still reads env directly
outside config, including the Apple IAP allowlist in PaymentController. Check
those paths for cached-config compatibility before a production config-cache
change. Route/config generation and a comparable before/after CPU capture are
proposed follow-up work; neither cache was generated during this diagnosis.

## Database evidence and limits

MySQL performance_schema is enabled. The default command-line account could
read global status but lacked performance-schema SELECT access. The existing
root Unix-socket account allowed read-only performance queries without any grant
or configuration change.

A 30-second digest delta showed 1,809 USE/database initialization statements,
1,811 SET NAMES/session setup statements, and 368 COMMITs. COMMIT accumulated
3.598 seconds elapsed wait, not CPU. Radius/accounting SQL was also active.
Prepared-statement instruments were enabled, but collected digest deltas did
not expose the expected application SELECT workload. A further ten-second
capture showed the same limitation. No conclusion that application SELECTs are
cheap, absent, or fully indexed is justified from this partial digest view.
No EXPLAIN ANALYZE, full processlist text, customer records or credential values
were collected. MySQL process CPU establishes its smaller share in these
intervals without attributing all query costs.

## Assessment and order of work

The current pressure is primarily PHP request work at roughly 55–66 completed
requests/second, with extra MySQL, Python and system work. At the observed average
PHP cost, a burst around 100 requests/second could consume roughly 3.2 CPU cores
in PHP alone, before the other services. This is an illustration based on the
observed mix, not a measured capacity limit.

Prioritize cached-config compatibility and restoring production route/config
caches; then remeasure the same traffic window. Investigate persistent 401 SDK
traffic by client version and credential-refresh behavior, keeping authentication
checks intact. Review ingestion/engagement SQL and recommendation work next
using interval profiles. OTP hashing is deliberately expensive and must not be
weakened. Raising FPM worker count does not add CPU capacity.

The online-user count is not simultaneous PHP work. A four-vCPU server can
potentially serve 1,000 online users with a lighter request mix; the count alone
does not establish either sufficiency or a need to upgrade this VPS.
