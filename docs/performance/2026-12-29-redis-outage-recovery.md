# Redis outage recovery — 29 December 2026

## Confirmed cause

The production host rebooted at approximately 07:11 UTC. Redis 7.0.15 then
failed to start because its incremental AOF had an invalid trailing section.
Laravel logged Redis connection-refused exceptions, including in API rate
limiting. A successful `/up` or guest catalog check did not establish that
all application endpoints were healthy.

`redis-check-aof` reported an incremental file size of 53,796,864 bytes and
a valid prefix of 53,794,560 bytes. The base RDB passed checksum validation.
The separate `dump.rdb` also passed validation. The cause of the reboot and
the underlying corruption were not established.

## Approved repair

The user explicitly approved repair after disclosure that truncating the last
2,304 bytes could discard recent Redis writes. The original AOF directory and
RDB were copied to the private server directory:

`/var/backups/zostream-redis-recovery-20261229-5gMLyq`

Original/live AOF hashes matched. A separate copy was repaired with
`redis-check-aof --fix` and validated before replacing the incremental file.
Redis was confirmed inactive before replacement; original ownership and
permissions were preserved. Redis started successfully at 07:19:43 UTC.

Laravel's authenticated Redis connection subsequently responded successfully.
Persistence reported `loading=0`, `aof_enabled=1`, and successful AOF write and
rewrite status. No Redis flush, database migration, password change, or
application source deployment was performed.

## Request backlog and cache restoration

After Redis recovery, the PHP-FPM socket still had over 1,300 queued requests.
Public home requests returned successful JSON, but some endpoint checks timed
out. The production config and route caches were absent; their removal was
not explained by this investigation.

Config and route caches were generated in the private recovery directory.
The complete effective configuration digest matched before and after caching.
All 705 route definitions matched, including middleware and explicit names;
Laravel-generated names for previously unnamed routes were normalized for
comparison. Existing runtime `env()` occurrences were reviewed: active uses
were HLS fallbacks behind configured values; CashFree matches were comments.
The Apple IAP allowlist already used configuration.

Validated caches were promoted with atomic file replacement and the existing
`www-data` ownership. This changed no route contract or effective config value.

Initial post-repair checks returned home HTTP 200 with `success=true` and
protected account HTTP 401 without credentials. These requests were still
slow while the queue drained. A 30-second access-log sample recorded 4,152
completions, including three HTTP 500 responses; application logs showed
analytics insert deadlocks. These are separate from the repaired Redis startup
failure and mean the sample did not demonstrate zero application errors.

Redis remained active during verification. Full signed-in user playback and
device behavior were not exercised. The retained backup preserves the original
corrupt files; restoring them directly would reintroduce the startup failure.

At 07:24:31 UTC the FPM socket queue had fallen to 48. The final public home
check returned HTTP 200 in 1.26 seconds; preceding origin checks returned home
200 in 2.98 seconds and unauthenticated account 401 in 2.75 seconds. Redis also
completed a background AOF rewrite successfully. Host CPU was still busy;
these checks establish recovery of the tested endpoints, not resolution of
the separate analytics deadlocks or every performance issue.
