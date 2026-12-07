# Zo Stream Chat — Production Capability Security

The isolated capability issuer is implemented and tested. The production send path remains unchanged and the capability flag defaults to false.

Modified files:

- `app/Services/Chat/ChatPublicationCapabilityIssuer.php`: `issue()` and `revoke()` now load the session by primary key from `session_tokens`, bind it to the authenticated actor, require a non-expired row, resolve the actual `App\Models\New\Devices` row through `n_devices.device_token`, require `status=active`, call `ChatService::room($room, $actor, true)`, reject blocked/banned projections, validate path-safe IDs and operation `create`, and cap expiry at the session expiry. Revocation reloads the current session, requires the same actor and session binding, and marks the registry record revoked with expiry zero.
- `config/services.php`: added `publication_capabilities_enabled` and `publication_capability_ttl_seconds`; the capability flag defaults to false and TTL defaults to 60 seconds.
- `tests/Feature/ChatPublicationCapabilityIssuerTest.php`: isolated SQLite contract tests with a controlled in-memory Firebase store.

The existing authentication contract is `AuthTokenMiddleware`: it resolves the bearer token through `SessionTokenModel::findByAccessToken()`, verifies `access_expires_at`, and supplies trusted `auth_user_id`, `auth_device_id` and `auth_session_token_id`. Logout deletes the `session_tokens` row in `TokenController`; the issuer therefore re-queries by primary key on every issue/revoke operation, so a deleted session cannot be used through a stale model instance. Device removal uses the `n_devices` table and the `Devices` model. The issuer requires the session device token to resolve to an active `n_devices` row; missing, inactive or blocked devices are rejected.

Room authorization is delegated to the existing public `ChatService::room()` contract with `$send=true`, preserving active membership, `can_send`, room `active`, private-room expiry and the existing Watch Together expiry exception. Block and ban projections are checked on the same `rooms/<room>` paths used by the chat Rules and moderation service. The issuer does not accept actor, session or publisher identity from a client request; its API requires the trusted session object and actor supplied by the authenticated server boundary.

Capabilities are stored under `chat_v1/publication_capabilities/<publisher>` by the trusted server-side `FirebaseChatStore` service account. The record binds actor, room, session lease identity (`sha256(session primary key:device_id)`), operation, publisher identity, expiry and revocation state. Publisher IDs are random-derived, path-safe `cp-` plus 40 hexadecimal characters. Issuance is not exposed by a route and is not called by `ChatService::send`. The registry write is a trusted server write only; it does not itself establish restricted Firebase identity enforcement. Publication clients still require separate Firebase Rules grants and must never inherit the service-account client.

Tests executed:

- `php artisan test tests/Feature/ChatPublicationCapabilityIssuerTest.php --compact`: 6 tests, 27 assertions, passed. PHP 8.5 emitted existing PDO and Reflection deprecations.
- `php artisan test tests/Feature/ChatPublicationCapabilityIssuerTest.php tests/Feature/ChatApiTest.php tests/Feature/AdminSessionIdleTimeoutTest.php --compact`: 43 tests, 590 assertions, passed; the same host deprecations were reported.
- `php -l app/Services/Chat/ChatPublicationCapabilityIssuer.php` and `php -l tests/Feature/ChatPublicationCapabilityIssuerTest.php`: passed.
- `git diff --check`: passed.

The tests cover disabled-by-default behavior, valid binding, forged actor, deleted and expired sessions, invalid and blocked devices, unauthorized/removed rooms, missing send permission, block, ban, closed room, unsupported operation, invalid room identifier, Watch Together expiry, expiry bounding, unique identities, same-session revocation, cross-session revocation and cross-account revocation rejection. The controlled store asserts that rejected issuance cases do not write the registry.

Remaining requirements are deliberately unresolved: native Firebase Emulator Rules tests for the integrated production Rules tree, capability registry write isolation, restricted publisher/coordinator/allocator identities, and the repository-wide Firebase writer audit. The service-account registry write is a trusted-server authority and is not proof that a publisher is restricted. The production `ChatService` send path remains disabled from this capability system. No production readiness or end-to-end capability security claim is made. All five existing chat publication/realtime feature gates remain false, and no deployment or live Firebase access occurred.

## Restricted Firebase client and Rules enforcement

Additional isolated components were implemented:

- `app/Services/Chat/ChatRestrictedFirebaseClientFactory.php` constructs only a Firebase SDK database client with a capability-derived auth-variable override. It accepts publisher, coordinator or allocator scope, validates capability shape, room/actor/session identity, operation, expiry and revocation, and has no unrestricted database accessor or fallback path.
- `config/firebase.php` exposes only the existing Firebase project ID configuration needed by the restricted factory.
- `tests/Integration/restricted_identity_rules.py` creates `tests/Integration/restricted_identity_artifacts/database.rules.json`, an isolated copy of the tested leaf Rules fixture with capabilities under `chat_v1/publication_capabilities/$publisher`. The production Rules file was not changed.
- `tests/Integration/restricted_identity_security.py` runs native Emulator checks using the actual REST Rules evaluator. It covers one valid complete publication and 13 denial/escape cases for registry writes, self-renewal, QR, analytics, device/session paths, cross-scope coordinator/allocator use, global cursor misuse and cross-room publication.

Native Emulator result: **14 cases passed**, including one complete restricted publication. The restricted identities could not write their registry, use unrelated QR/analytics/device paths, publish across rooms, or substitute coordinator/allocator identities. Denials were actual HTTP 401 responses. The isolated Emulator ran on `127.0.0.1:9014` and was stopped after the test.

This proves the isolated Rules/client construction only. It does not prove that the full production Rules deployment is safe for these identities until every production grant and writer is migrated or fenced. The trusted registry writer remains service-account authority, while restricted clients receive only the Firebase auth-variable identity override and no Admin fallback.

## Final restricted-client verification

The actual PHP SDK test is `tests/Integration/restricted_identity_php.php`. It bootstraps the Laravel application, uses `ChatRestrictedFirebaseClientFactory`, Kreait Firebase PHP SDK 8.6.0 and the native RTDB Emulator. It passed **8 cases**: valid publisher/coordinator/allocator client construction, permitted publication-control reads and lease write, registry write denial, malformed/forged/expired/revoked capability rejection, and identity substitution rejection. Permission denial raised the SDK `PermissionDenied` exception; no fallback database accessor exists in the factory. The factory now requires an HMAC proof produced by the issuer, so an arbitrary caller-supplied actor, room or publisher cannot select a privileged identity.

The current production Rules tree was inventoried by `tests/Integration/firebase_rules_grant_inventory.py`: **42 rule entries**, including **28 effective `.read`/`.write` grants**. The generated inventory is `tests/Integration/restricted_identity_artifacts/firebase-rules-grant-inventory.json`. It records the root deny, public configuration/update reads, QR payment leaf writes, chat access/session grants, chat room/message grants and unrelated application paths. The restricted overlay was generated from the current `Library/firebase/database.rules.json`, and restricted identities were tested against registry, QR, analytics, device/session, cursor, room and cross-scope operations. Loaded overlay hash: `d96aabf1110af6d84cdc08dbd4fed4bde8d1728df4eca5327e4f1e478b4e429a`.

The complete atomic matrix was rerun against the isolated production-derived Emulator artifact: **80/80 cases passed**, with actual permission-denied responses and unchanged rejected publication state. The restricted identity suite separately passed **14/14 cases**, including one valid complete publication. These are isolated Emulator results; the production Rules file was not deployed or modified.

Immediate revocation is enforced at commit time by the Rules through the hashed Firebase access lease, membership, send permission, block/ban and room state. The PHP issuer unit tests cover deleted/expired sessions and device blocking, while the PHP SDK test verifies factory fail-closed behavior. A full controller-level logout/device-removal process against disposable SQL plus Firebase was not executed in this pass; therefore immediate SQL-to-Firebase revocation projection remains a deployment verification requirement. Capability TTL is not treated as the revocation mechanism.
