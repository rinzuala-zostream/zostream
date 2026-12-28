# Measured PHP CPU consumed by retired chat requests

The operator supplied a PHP-FPM CPU summary for the latest 3,000 completed
requests after recovering from the Reverb dependency/bootstrap failure. This
sample has no measured wall-clock capture duration. Its CPU totals are FPM
estimates derived from request duration times request CPU percentage; they are
not MySQL/Redis/host CPU totals.

## Findings

| Path/status | Calls | Estimated total PHP CPU | Mean PHP CPU/request |
| --- | ---: | ---: | ---: |
| GET /api/v4/chat/unread, 404 | 598 | 27,909.9 ms | 46.7 ms |
| POST /api/v4/chat/rooms/join, 404 | 65 | 3,210.0 ms | 49.4 ms |
| POST /api/v4/auth/otp/request, 200 | 23 | 6,950.1 ms | 302.2 ms |
| POST /api/v4/auth/otp/verify, 200 or 400 | 31 | 8,049.6 ms | about 259.7 ms |
| POST /api/v4/analytic/presence, 200 | 479 | 5,050.0 ms | 10.5 ms |

The two retired chat paths represent 663/3,000 = 22.1% of sampled requests. Their
combined estimated PHP CPU is 31,119.9 ms, approximately 40.4% of the displayed
top-20 CPU total (76,999.9 ms). This percentage uses the displayed top-20 rows as
its denominator, not necessarily all 3,000 requests, all PHP projects or the
entire server CPU. It is evidence of a major avoidable workload; it is not a
promise of a 40% reduction in host CPU.

The retirement is corroborated by `docs/room-chat-removal.txt`, the removal
migration and the absence of these routes from the maintained API contract.
Current maintained client sources checked in this workspace do not contain
these two endpoint strings; their source does not identify the deployed client
version or component responsible for the continuing traffic.

## Immediate containment

`deploy/nginx/retired-room-chat.locations.conf` contains two exact location
blocks returning a small JSON 404 directly in Nginx. The response status remains
404. No authentication, OTP rules, payment, playback, WhatsApp support or active
API route is changed. Query strings do not bypass Nginx exact path matching.

The snippet must be included inside the active API server block, not inside a
location or the global http context. Inspect the actual VPS vhost before editing
and check for an existing exact location. Back up the resolved source file if
sites-enabled is a symlink, then run `nginx -t` before `systemctl reload nginx`.
No application or PHP reload is necessary for this Nginx-only containment.

Verification should check GET unread and POST join (both with and without query
strings), JSON 404 status, healthy unrelated API requests, and that these calls
remain visible in Nginx logs but disappear from new PHP-FPM request samples.
When comparing samples, use equivalent elapsed windows and traffic volume.

The operator applied the snippet to the HTTPS API server at 15:11:24 UTC on
25 December 2026, backing up the resolved vhost to
`/var/backups/zostream-nginx-20261225-151124-218253.conf`. Nginx configuration
validation succeeded and Nginx reloaded. Public checks returned unread 404,
join 404 and health 200. The protocol-options warnings did not prevent validation.
Absence of these calls in a new FPM sample and the CPU reduction remain to be
measured. Clients still issue their requests until the responsible deployed
versions stop retired polling. This containment eliminates PHP work for those
exact paths, not network traffic.

## Next priorities

The operator's new 60-second FPM capture confirmed zero retired-chat PHP calls,
but subsequent vmstat samples still showed CPU saturation. Containment is
verified; overall CPU saturation is not resolved. A full route-template summary
of that capture reported:

- Presence 200: 1,053 calls, 32,290.1 ms estimated PHP CPU (30.7 ms/call).
- Presence 401: 338 calls, 9,970.1 ms (29.5 ms/call).
- Event batches 200: 240 calls, 12,629.8 ms (52.6 ms/call).
- Event batches 401: 210 calls, 6,110.0 ms (29.1 ms/call).
- Filter: 250 calls, 10,439.9 ms (41.8 ms/call).
- Search: 249 calls, 9,489.9 ms (38.1 ms/call).
- Ads, polls, banners and several account paths were also around 30 ms PHP CPU
  per call. OTP remains hundreds of milliseconds per call.

Many different routes, including rejected requests, sharing a similar CPU cost
suggests investigating common bootstrap/runtime work, rather than attributing
everything to presence's Redis operations. This is a hypothesis, not a measured
function-level CPU profile. MySQL used about 50% of one CPU core in the concurrent
top sample, while aggregate PHP workers dominated. Host steal also reduced
available CPU. Throughput/traffic differs from the earlier 3,000-request sample,
so the aggregate snapshots do not prove any exact percentage CPU reduction.

`scripts/inspect-fpm-runtime.py` reads selected actual FPM runtime/cache statistics
over its local Unix socket, using a temporary PHP probe outside public/ that is
removed afterward. It exposes no public endpoint or credentials and changes no
configuration. It reports OPcache fullness, memory/key pressure, restart counters,
cache hit/miss counts and selected diagnostic settings. Directory-specific
public/.user.ini settings can differ from the probe directory. Protocol framing,
fragmented reads, PHP syntax/CLI output, and cleanup on success/failure were
verified locally; the production FPM socket was not accessed by this agent.

Run on the VPS from the project root after transferring the script:

```sh
python3 scripts/inspect-fpm-runtime.py
```

An enabled OPcache flag alone does not show whether its shared cache is full or
continually restarting across all sites in the same pool. Inspect the actual
statistics before changing its memory/key settings. Actual token indexes and
EXPLAIN remain unverified pending the production operator's output.

The subsequent production probe reported OPcache enabled, not full, approximately
141 MB free of its 256 MB allocation, 99.9919% hits, zero OOM/hash/manual restarts,
and 3,675 cached scripts against 32,531 maximum cached keys. Xdebug and PCOV were
not loaded. This rules out shared-cache fullness/restart pressure in that sample;
the private probe does not exclude public/.user.ini overrides, which exists.
The supplied session_tokens index list showed unique full-column indexes on
access_token and refresh_token, plus user_id and revocation_state indexes. A
missing access-token index is therefore not the issue; its exact execution plan
has not been measured.

The same supplied transcript ran `php artisan optimize:clear`, which removed
application cache, config cache, route cache and compiled views before the probe.
Restore config/route caches and avoid clearing them during the comparison. An
application-wide cache flush creates cold recommendation/report/catalog work and
changes the measured workload. No increase to OPcache size, no auth index addition
and no weakening of authentication is justified by these probe results.

OTP request/verification are the next conspicuous measured PHP CPU costs. Their
bcrypt work is intentionally expensive and must not be weakened to reduce CPU.
Investigate repeated OTP intents, existing throttles, duplicate submissions and
abuse using aggregate counts without exposing phone numbers or OTPs. Other
successful GET endpoints are grouped as OTHER and need classification if they
remain significant after containment. SQL token indexes and MySQL digest/plan
checks remain pending production evidence.
