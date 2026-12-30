# Site-wide timeout — 30 December 2026

## Observed incident

The user reported Cloudflare 524 on `/admin/analytics` at 11:38:42 UTC,
then confirmed site-wide timeouts. Public probes also failed on `/up`.
The admin entry route serves the Vue shell; it does not build analytics
reports during the initial HTML request.

Read-only inspection through the user's SSH control connection found:

- Nginx, PHP 8.4/8.3 FPM, Redis and MySQL services were active.
- The PHP 8.4 socket had 4,097 queued connections with a backlog of 4,096.
  The active pool had 16 workers; its configuration was dated 25 December.
- The server had four vCPUs. Repeated short samples measured approximately
  70% CPU steal, 30% busy and almost no idle time. The hosting provider is
  Hostinger. These measurements do not establish whether provider CPU
  limiting or physical-host contention caused the steal.
- Approximately 9.9 GB RAM was available, swap use was about 1 MB, and the
  root filesystem had 64 GB free (68% used).
- Config and route caches were absent. The remaining package/service cache
  files were dated 04:39 UTC. The reason the caches disappeared was not
  established.
- Recent slow stacks included application startup/validation, OTP hashing
  and outbound WhatsApp HTTP calls. No hashing or authentication settings
  were weakened.
- All 300 errors in a bounded recent Nginx error sample reported a full FPM
  socket. Database process-list samples showed no long-running query backlog.

## Applied recovery

Built new Laravel config and route caches in a private staging directory:

`/var/backups/zostream-timeout-20261230-GzBgRH`

Effective configuration SHA-256 digests matched before/after caching.
All 705 route definitions matched after normalizing Laravel-generated names
for previously unnamed routes to null. Explicit names and other route fields
were preserved. The first comparison stopped safely because it normalized
generated names differently from null; no live files changed on that attempt.
PHP syntax checks passed and the `.env` hash remained unchanged.

Activated the validated files with atomic replacement at approximately
11:45:27 UTC, preserving `www-data` ownership with mode 0644. Staging retains
the cache files, configuration digests, route manifests and `.env` digest.
During this initial cache recovery, no source deployment, service restart,
worker-count change, migration or Redis flush was performed.

To revert only this recovery, remove the two generated live files
`bootstrap/cache/config.php` and `bootstrap/cache/routes-v7.php`; this returns
to the uncached startup path and can increase CPU demand. Do not use a broad
cache flush for this purpose.

## Verification and remaining limitation

A direct CLI HTTP-kernel check, independently of the FPM queue, returned
`/up` 200 in 0.505 seconds and unauthenticated `/api/v4/account` 401 in
0.014 seconds. Both caches were active and the application's Redis connection
responded successfully. CLI checks do not establish public HTTP recovery.

Two bounded local HTTPS origin probes later returned `/up` 200 in 102.002
seconds and `/admin/analytics` 200 in 102.014 seconds. These confirm that the
HTML application and health route can respond through FPM, but latency remains
unacceptable and close to upstream timeout limits. The origin probes bypass
Cloudflare and do not establish public-site recovery.

The socket queue fell to 3,644 in one sample, then fluctuated around
3,700. A post-activation 15-second interval completed 637 requests (42.5/s),
with 70.04% CPU steal, 29.66% busy and 0.30% idle. A ten-second origin health
probe still timed out behind the backlog. Full recovery was not established
by these observations, and the cache change alone cannot be credited with
resolving the incident.

The user was directed to check Hostinger hPanel's Server Usage for an active
CPU limitation and use Remove limitations if available. Hostinger documents
one manual removal per seven days; support should investigate sustained high
steal if no removable limitation exists. No Hostinger dashboard state or
provider-side change has been verified from SSH. The user subsequently reported
that hPanel shows no CPU limitation; this is user-reported dashboard state,
not an independently verified API response. Hostinger support investigation of
sustained CPU steal remains necessary.

References:

- https://www.hostinger.com/support/9615642-understanding-cpu-steal-and-its-impact-on-vps-at-hostinger/
- https://www.hostinger.com/support/6899741-what-is-the-cpu-use-limit-for-vps-at-hostinger/

## OTP workload fix

The user requested further remediation. At 11:50:58 UTC, the FPM socket inode
had changed and its queue was 799, consistent with an intervening pool reset;
the actor and command were not independently established. The queue rose to
1,113 during another observation, so resetting it did not resolve ongoing load.

A 20-second pre-patch traffic sample measured 70.44% CPU steal. Successful OTP
requests averaged 4,271.9 ms execution time (15 completions), and successful
OTP verification averaged 3,468.9 ms (13 completions). FPM's per-request CPU
estimates attributed much of that interval's work to these two operations.
These figures exclude time queued before a worker accepts the request.

Applied a tested server-only patch at 11:57:54 UTC:

- New short-lived OTPs use PHP's HMAC-SHA-256 with the configured application
  secret, a fresh random 128-bit salt, a version marker, and user binding.
  The application secret is not stored with the OTP row. This avoids running
  a password KDF for random five-minute codes. Password hashing configuration
  and work factors remain unchanged.
- Verification uses `hash_equals`. Explicit previous application keys support
  key rotation. Existing password-hashed OTPs still verify within their original
  expiry window. Invalid/malformed digests fail closed.
- Login, phone login, public deletion-code issuance and legacy OTP issuance use
  the same storage helper. New codes use `random_int`.
- The legacy verifier delegates to the tested shared OTP controller. Its old
  duplicate implementation referenced missing device helpers and a missing
  subscription import. Delegation also applies the current review-account-only
  review-code rule, retains codes on token-issuance failure, and preserves the
  legacy success response fields while including the shared device fields.
- Existing endpoint rate limits, five-minute expiry and successful consumption
  remain enforced. The format change itself requires no client update, schema
  migration or Redis flush. A separate lookup-index migration was applied below.

All three original production source hashes matched local HEAD. Originals,
reader-only staging, final sources, hash metadata and a compatible rollback
script are retained at:

`/var/backups/zostream-otp-cpu-20261230-xkzse_iq`

The helper and compatible readers were deployed first, followed by a graceful
PHP-FPM reload. All prior workers exited before new writers were activated.
This prevents an old verifier from seeing an unsupported new-format code.
Ownership/modes were preserved and source replacement was atomic. Production
PHP syntax checks, FPM configuration checks and a private no-record-write helper
self-test passed. A subsequent aggregate boolean check confirmed real new OTP
issuance used the new format, without printing codes or customer information.

To stop new-format issuance safely, run the retained `rollback-writers.py`.
It restores legacy writers while keeping compatible readers, so still-valid
new-format codes remain usable. Do not immediately restore the original
old-only verifiers while new-format codes remain unexpired.

### Validation and initial measurements

125 targeted tests passed with 1,528 assertions and five existing PHP 8.5
deprecations. Coverage includes delivered-code/storage correspondence across
all four issuance paths, wrong code/user/key, malformed data, key rotation,
legacy hashes, expiry, replay rejection, token-issuance failure, desktop login
and ownership, API contracts, rate limits and token refresh. A normal account
cannot use the review code through either verifier.

The first post-patch 20-second sample completed 1,064 requests (53.2/s), with
70.01% CPU steal. Successful OTP requests averaged 1,377.1 ms execution time
(47 completions); six successful verifications averaged 1,622.8 ms while old
password-hashed codes could still be in use. The queue fell from 1,172 to
1,048 during that interval. Traffic mix and counts differ from the pre-patch
window; this is observational evidence, not a controlled capacity benchmark.

A later 20-second interval completed 938 requests (46.9/s), with 69.64% steal.
Successful OTP requests averaged 1,573.5 ms (24 completions). The queue grew
from 1,206 to 1,339 in that interval, so the patch did not establish sustained
recovery under current traffic and provider CPU availability.

Public Cloudflare probes returned `/up` 200 in 25.931 seconds and
`/admin/analytics` 200 in 25.902 seconds. These improved on the earlier failed
public probes and 102-second origin responses, but remain too slow to describe
the incident as resolved.

An actual FPM private runtime probe showed OPcache enabled, 99.953% hits,
approximately 184 MB free of 256 MB, no fullness/restart pressure, and no
Xdebug or PCOV. Increasing opcode cache capacity was not justified.

PHP references:

- https://www.php.net/manual/en/function.hash-hmac.php
- https://www.php.net/hash_equals

## Additional database and recovery work

Authentication lookup inspection found existing indexes on `user.auth_phone`,
user UID and session access/refresh tokens. The OTP table had only its primary
key: approximately 24,285 estimated rows, 4,718,592 data bytes and zero secondary
index bytes. Both OTP lookup plans performed full scans of an estimated 26,297
rows; the latest-code lookup also used a filesort.

Added and applied only migration
`2026_12_30_000001_add_otp_user_lookup_index` using MySQL
`ALGORITHM=INPLACE, LOCK=NONE` and a connection-local three-second metadata-lock
timeout. The table was confirmed to use InnoDB. The production `user_id` column
is TEXT, so the index uses `user_id(191), created_at`. Full equality filtering
is retained. The targeted migration completed in three seconds; other pending
migrations were not run. Before-schema and after-plan manifests are retained
in the private OTP recovery directory.

Both production plans now select `otp_requests_user_created_index` with `ref`
access and an estimated one row. The latest-code plan uses a backward index
scan without a filesort. Local in-memory apply, repeated apply and rollback
checks passed; production query plans provide the MySQL-specific verification.
The migration is included locally for future deployments and is recorded as
applied in production. No OTP rows were deleted or modified by the index build.

A ten-second process sample found the interactive `htop` monitor consuming
approximately 24% of one CPU according to process counters. Its scheduling
priority was lowered from nice 0 to nice 19, allowing normal-priority website
and database work to run first. No monitoring process was killed. Its prior
priority is recorded in `monitor-priority-before.json` for rollback. These
per-process counters and FPM CPU estimates should not be treated as identical
to host busy/steal percentages under virtualization.

A correctly timezone-scoped bounded application-log sample after the OTP patch
contained seven SQLSTATE 23000 integrity errors and two SQLSTATE 40001
concurrency errors. These were not eliminated by the patch; no claim of zero
application errors is made. Earlier broad error counts used UTC against
Asia/Kolkata application-log timestamps and therefore included older errors;
they were not used to attribute failures to this deployment.

At 12:08:35 UTC, after the tested fixes and index were active, the user explicitly
approved one restart of shared PHP 8.4-FPM after disclosure that requests on
other sites sharing the pool could be interrupted. Automatic approval review
had rejected the initial restart attempt for lack of that explicit approval;
the rejected attempt did not execute. The approved retry completed and FPM
was active. The socket queue was initially 88; origin `/up` returned 200 in
2.291 seconds and `/admin/analytics` returned 200 in 6.391 seconds while the
pool warmed. This reset by itself is not evidence of sustainable recovery.

At 12:09:13 UTC, the queue had already grown to 715. Over the following
20 seconds, 889 requests completed (44.4/s), CPU steal was 70.28%, and the queue
grew to 913. Public `/up` and `/admin/analytics` returned 200 in approximately
17.781 seconds. The application changes and queue reset have therefore not
resolved the capacity mismatch. Avoid repeated shared-service restarts as a
substitute for restoring available CPU capacity.

The plugin directory was checked for Hostinger management access. Only a mail
integration was available; it does not provide VPS management capabilities and
was not suggested or installed. No Hostinger support message was sent.

Final verification at 12:10:51 UTC found the FPM queue at 1,539, CPU steal at
approximately 72%, and Nginx/FPM/Redis/MySQL active. The final public admin
probe returned 200 in 32.393 seconds. The growing backlog means normal site
performance has not been restored. Hostinger must investigate unavailable CPU
capacity despite the user's report that hPanel shows no active CPU limitation.

Suggested support escalation: sustained 70–72% CPU steal on a four-vCPU VPS,
no CPU limitation shown in hPanel, 1,539 queued PHP connections shortly after
an approved reset, and 32-second public admin responses despite application
caching, OTP workload reduction and verified indexed OTP lookups. Request
investigation of physical-host contention or provider-side throttling and
restoration of normal CPU availability. This is a draft for the user to send.
