# Zo Stream Chat — Durable Session Revocation

Implemented a restart-safe SQL revocation state and outbox without changing chat message storage or enabling publication.

Modified production files:

- `app/Services/Chat/ChatSessionRevocationService.php`: canonical session binding, SQL-first revocation state, Firebase lease invalidation, durable outbox completion/retry, device-wide and account-wide helpers.
- `app/Jobs/ProcessChatSessionRevocations.php`: bounded queue retry worker for pending outbox records.
- `app/Http/Controllers/TokenController.php`: logout and expired-session paths use the shared service; SQL deletion occurs only after Firebase invalidation succeeds.
- `app/Http/Middleware/AuthTokenMiddleware.php`: rejects sessions in `revoking` or `revoked` state.
- `app/Http/Controllers/Api/V4/ChatController.php`: Firebase lease creation rejects sessions in revocation state.
- `app/Http/Controllers/New/DeviceController.php`: device clear/delete projects revocation before deleting device rows and aborts on pending sessions.
- `app/Http/Controllers/OTPController.php`: account deletion revokes all sessions before deleting account data.
- `app/Http/Controllers/NewStreamController.php`: subscription replacement revokes deleted shared-device sessions before removing device rows.
- `routes/console.php`: once-per-minute recovery scan for pending outbox rows.
- `app/Models/SessionTokenModel.php`: revocation fields and casts.
- `database/migrations/2026_12_05_000001_add_chat_session_revocation_state.php`: adds `revocation_state`, `revoked_at`, and `chat_session_revocation_outbox`.

The service uses the same binding as the issuer and every current Firebase lease path: `sha256(session primary key:device_id)`. A revocation transaction marks the session `revoking` and persists `(session ID, user, device, binding, reason)` in the outbox. It then removes `chat_v1/access/<user>/<binding>`. Only after Firebase invalidation succeeds does it mark the outbox completed and delete the SQL session. If Firebase is unavailable, the session remains unusable for authentication and lease renewal, the outbox stays pending, and the caller receives a failure rather than a false success. `ProcessChatSessionRevocations` retries pending work with a bounded queue retry count.

The same Firebase multipath update writes `chat_v1/session_revocations/<user>/<binding>` as a durable tombstone. The restricted publication Rules artifact rejects a lease or publication whenever this marker exists, so a stale worker cannot recreate access after SQL revocation. The marker is intentionally absent only in legacy test schemas that have not run the migration; production activation requires the migration.

`revokeDevice()` and `revokeAccount()` enumerate affected SQL sessions and use the same service, preserving device entitlement rows and playback semantics. They are wired into device clear/delete, OTP account deletion, and subscription replacement. Administrative session/account-disable and device-blocking paths remain to be inventoried.

Verification executed:

- `php artisan test tests/Feature/ChatPublicationCapabilityIssuerTest.php tests/Feature/ChatApiTest.php tests/Feature/V4PlaybackSecurityTest.php --compact`: **90 tests, 913 assertions passed**.
- `php artisan test tests/Feature/ChatSessionRevocationServiceTest.php tests/Feature/DesktopAdminSupportTest.php --compact`: **9 tests, 33 assertions passed**.
- `php artisan test tests/Feature/V4PlaybackSecurityTest.php --compact`: **52 tests, 332 assertions passed**.
- PHP syntax checks for the changed controller, service, job, model and migration passed.
- `git diff --check` passed.

Rules artifact: `tests/Integration/restricted_identity_artifacts/database.rules.json`; SHA-256: `21dac3b6c8f4dd5922f0f45d10d53628211212bf88aabd9fd2c6ba28ff8bb50a`.

## Verification matrix

| Test | Executed | Expected | Actual | Result |
|---|---:|---|---|---|
| PHP restricted Firebase SDK 8.6 | Yes | 8 cases pass | 8/8 passed | PASS |
| Restricted identity and tombstone Emulator matrix | Yes | stale publication/lease and tombstone deletion denied | 20/20 passed | PASS |
| Atomic publication matrix | Yes | no partial bundle on rejection | 80/80 passed | PASS |
| SQL revocation service tests | Yes | durable success, failure and idempotence | 3 tests, 14 assertions | PASS |
| Capability/API regression | Yes | no regressions | 38 tests, 581 assertions | PASS |
| Playback/device regression | Yes | entitlement behavior preserved | 52 tests, 332 assertions | PASS |
| Missing migration issuer guard | Yes | fail closed | 503 when schema/outbox absent | PASS |
| Actual TokenController logout plus delayed stale-renewal race | No | stale write cannot publish | Laravel SQL/Emulator fault-injection harness not executed | NOT EXECUTED |
| Crash/restart and lost-response recovery | No | scheduler discovers pending outbox | unit recovery exists; process-crash harness not executed | NOT EXECUTED |

No production Firebase was accessed and no feature gate was enabled.

The PHP restricted-client suite was subsequently run against the isolated Emulator and passed 8/8. The clean-state tombstone suite passed 20/20; the earlier stopped-Emulator attempt is superseded.

Remaining limitation: the mandatory controller-level SQL plus native Emulator delayed stale-renewal race was not completed, so the revocation security requirement is not marked complete. Administrative session revocation, account disabling and device-blocking paths still require an inventory-driven call to `revokeDevice()`/`revokeAccount()`. SQL and Firebase are not atomic; during a Firebase outage revocation remains pending. Publication send integration remains disabled.
