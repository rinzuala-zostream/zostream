# Durable Revocation Crash-Recovery Verification

## Result

**INCOMPLETE — process-level crash scenarios were not executed.**

The existing durable revocation service was extended with fault-injection tests,
but this run did not claim the requested Laravel worker-kill/RTDB Emulator
verification. No immediate Firebase revocation is claimed while connectivity is
unavailable.

## Executed command

```text
php artisan test tests/Feature/ChatSessionRevocationServiceTest.php --no-coverage
git diff --check
```

Result: **5 tests passed, 20 assertions** (PHP 8.5 deprecation notices only).

## Covered fault boundaries

- Firebase unavailable after SQL `revoking` and pending outbox commit.
- Recovery by a newly resolved `ChatSessionRevocationService` instance.
- Firebase write succeeds but its response is lost.
- Duplicate pending recovery is idempotent.
- SQL session is removed only after successful finalization.
- Firebase tombstone and access invalidation are preserved across recovery.

The tests explicitly set pending rows available before recovery, matching the
production five-second retry delay.

## Production changes

No production revocation code was changed. Test-only changes:

`tests/Feature/ChatSessionRevocationServiceTest.php`

- Added post-write Firebase response-loss injection.
- Added service-restart recovery test.
- Added lost-response recovery/idempotency test.
- Disabled synchronous queue dispatch in those fault tests so the crash window
  remains observable.

## Not executed / remaining blocker

The requested native Emulator/controller process-level scenarios remain
unexecuted: killing Laravel workers at each precise crash boundary, recording
worker PIDs, proxy hold/drop evidence, and running the actual scheduled worker
after restart. Therefore SQL/outbox recovery is verified at the service boundary,
but end-to-end crash/restart recovery is not marked PASS.

All six production feature gates remain false. No deployment, commit, push, live
Firebase access, or historical-message deletion occurred.
