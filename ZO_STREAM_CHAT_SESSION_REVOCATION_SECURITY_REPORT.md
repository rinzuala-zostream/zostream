# Zo Stream Chat — Session Revocation Security

The session and device lifecycle audit found and corrected one unsafe ordering in `TokenController`: logout and expired-session paths deleted SQL state before Firebase lease invalidation and swallowed Firebase failures. A successful response could therefore leave the Firebase access lease usable until its natural expiry.

## Lifecycle paths audited

- `app/Http/Middleware/AuthTokenMiddleware.php::handle`: resolves bearer access tokens through `SessionTokenModel::findByAccessToken`, checks `access_expires_at`, and attaches trusted user, device and session-record IDs.
- `app/Http/Controllers/TokenController.php::generateTokens`: creates `session_tokens` rows with `device_id`; no Firebase lease is created here.
- `TokenController::refresh`: rotates access/refresh token hashes. Expired refresh and idle-admin sessions now require Firebase lease revocation before SQL deletion.
- `TokenController::revoke`: logout path. It now invalidates the Firebase lease first, returns HTTP 503 if that operation fails, and deletes the SQL session only after successful lease invalidation.
- `TokenController::revokeFirebaseLease`: uses the canonical `sha256(session primary key:device_id)` binding and returns a success flag instead of swallowing failure.
- `app/Http/Controllers/Api/V4/ChatController.php::firebase`: validates the current SQL session and writes/renews `chat_v1/access/<uid>/<sha256(session_id:device_id)>` with a maximum 90-second lease.
- `app/Http/Controllers/New/DeviceController.php::destroy` and `::clear`: remove device rows; device deletion itself does not currently enumerate and revoke every matching session or Firebase lease.
- `app/Http/Controllers/OTPController.php`: account-wide session deletion and device cleanup paths were identified; their Firebase projection behavior remains a follow-up integration requirement.
- `app/Http/Controllers/NewStreamController.php`: device blocking and administrative device switching stop active streams and delete/reset device records, but do not centrally revoke all Firebase access projections.
- `app/Services/Chat/ChatPublicationCapabilityIssuer.php`: re-queries live SQL sessions and active `n_devices` rows before issuing or revoking a capability, and binds the same session hash.

The binding is identical across the issuer, `ChatController::firebase`, and `TokenController::revokeFirebaseLease`: `hash('sha256', (string) $session->getKey().':'.$session->device_id)`.

## Correction and effective boundary

`TokenController` now follows this ordering:

1. Resolve the current SQL session.
2. Remove its Firebase access lease.
3. If Firebase is unavailable or denies the write, return HTTP 503 and retain the SQL session for retry.
4. Delete the SQL session after successful lease invalidation.

This avoids reporting successful logout while the authoritative Firebase lease remains active. It does not create an atomic SQL/Firebase transaction. A worker crash after Firebase invalidation and before SQL deletion leaves a still-valid SQL session whose next lease request can recreate access; that recovery boundary remains unresolved and requires an idempotent durable revocation marker or transactional outbox. Device deletion and account-wide revocation have the same projection gap until they call a centralized lease revoker.

Rules continue to enforce session expiry, revoked access projection, membership, send permission, block/ban and room state at publication commit. Capability TTL is not treated as immediate revocation.

## Tests executed

- `php artisan test tests/Feature/ChatPublicationCapabilityIssuerTest.php tests/Feature/ChatApiTest.php tests/Feature/V4PlaybackSecurityTest.php --compact`: **90 tests, 913 assertions passed**. PHP 8.5 emitted existing PDO/Reflection deprecation notices.
- The issuer suite remains **6 tests, 27 assertions passed**.
- Existing playback/logout coverage passed, including logout stopping playback while preserving device entitlement.
- PHP syntax checks for changed production and integration files passed.
- `git diff --check` passed.
- Native Emulator restricted-client and atomic tests from the preceding verification remain recorded: PHP SDK **8 cases**, restricted identity **14/14**, atomic matrix **80/80**.

The controller-level lifecycle race harness was not completed against a full SQL plus Emulator process restart in this task. The code correction is covered by the existing isolated store tests only; the durable crash-recovery gap described above remains a blocker. No production Firebase was accessed, no deployment occurred, and all capability/publication feature gates remain false.

## Readiness

Successful logout now has a fail-closed Firebase-first ordering. The session revocation security requirement is therefore improved for normal controller completion, but it is not fully satisfied for worker crashes, device deletion, account-wide revocation and SQL/Firebase projection recovery. Production publication integration must remain disabled until those lifecycle paths use a durable centralized revocation mechanism and the race harness passes.
