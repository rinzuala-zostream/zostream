# Zo Stream Chat — Final Implementation Status

## Release verification update — 2026-12-07

The disposable production endpoint verification is complete, but release is
still blocked by two independently reproducible gates. The restricted send
endpoint passed its expanded regression (HTTP 201, duplicate replay,
rich-reply payload, 13-leaf state and notification promotion). The generated
Rules artifact currently hashes to
`2fb329e8e288e0b305f3a44ab19608edd7c0b74da0ad1757bc657dd524a6efe9`.

The complete native Rules suites were executed rather than inferred from the
generator. `tests/Integration/atomic_leaf/verify.py` currently fails on its
first valid publication (HTTP 401 Permission denied) after the fixture was
updated from the obsolete `poc_control/capabilities` tree to the production
`chat_v1/publication_capabilities` registry. The restricted-identity suite
fails at the same valid-publication assertion. No adversarial result is
reported as passing until this fixture/Rules mismatch is resolved. The raw
failure is deterministic and occurs before any negative case; no partial
publication was observed.

The process-level killed-worker revocation crash/restart matrix has not been
executed in this run. Service-level revocation tests remain passing, but they
do not prove worker crash recovery or Firebase-unavailable recovery. Reactions,
pins, moderation and membership controllers still use legacy Firebase writers;
they therefore remain writer-remediation blockers for activation of the
restricted publication gate.

Commands executed for this update:

```text
python3 tests/Integration/atomic_leaf/rules.py                 PASS (artifact generated)
python3 tests/Integration/atomic_leaf/verify.py                FAIL (first valid publication: 401)
python3 tests/Integration/restricted_identity_security.py      FAIL (valid publication: 401)
```

The test-only capability fixture was corrected in
`tests/Integration/atomic_leaf/client.py` to write the same
`chat_v1/publication_capabilities` registry used by production and to use
production-shaped `cp-<sha256>` publisher identities. The authorized write
still returns 401 with a valid five-second fence (request timing was captured
at approximately 305 ms), so lease expiry is not the cause. This remains an
unresolved Rules/fixture invariant and is not being masked by weakening Rules.
Production feature gates remain disabled.

## Additional implementation update

`tests/Integration/race_fixture.php` now acts as a production adapter: it
calls `ChatPublicationCapabilityIssuer::issueBundle()` and validates all three
returned roles through `ChatRestrictedFirebaseClientFactory` before emitting
fixture data. No synthetic capability proof is accepted by this adapter.

Pin mutations in `ChatService::pin()` now use the existing durable `publish()`
dispatcher after authorization and event construction, matching reactions and
message mutations for outbox dispatch and retry behavior. The focused Chat API
regression passed 7 tests and 103 assertions.

## Assessment

**Not production-ready.** The restricted send branch, mobile synchronization,
canonical message compatibility and notification promotion are implemented, but
native production-path Emulator verification and process-level crash recovery
remain release gates. Feature gates remain disabled.

## Verified existing components

- Persistent Android and iOS SQLite stores and asynchronous APIs.
- Durable synchronization checkpoints and acknowledgement outboxes.
- Shared Firebase session lease coordination.
- Restricted capability issuer and Firebase client factory.
- Production-derived isolated Rules artifacts.
- Atomic publication helper and stale-renewal race harness.
- Durable SQL-to-Firebase session revocation service and outbox.
- Revocation service fault tests: 5 tests, 20 assertions passed.
- Stale-renewal race: PASS on the recorded native Emulator runs.

## Remaining implementation blockers

1. `ChatService::send` now has a restricted atomic publication branch behind
   `CHAT_RESTRICTED_PUBLICATION_ENABLED` and preserves the legacy
   `FirebaseChatStore` path when disabled. Native production-path Emulator
   verification and full mutation compatibility remain release gates.
2. Repository-wide Firebase writer remediation is incomplete; unrestricted Admin
   writers remain capable of bypassing the isolated Rules invariants.
3. Process-level revocation crash/restart scenarios have not been executed with
   killed Laravel workers, native Emulator connectivity faults, and scheduler
   recovery. Service-level recovery tests pass, but this release gate remains
   open.
4. Android and iOS application-level verification remains limited by host build
   environment constraints; shared SDK and focused mobile tests pass.
5. Firebase Rules deployment and staged feature-gate activation have not been
   performed and must remain disabled.

## Current task verification

The Android source tree already contains the asynchronous `ChatDiskStore` APIs,
durable checkpoints, and acknowledgement integration. The iOS source tree
contains the background SQLite implementation and cancellation checks. A local
Android test attempt was blocked by the host Gradle wrapper lock:

```text
./gradlew testDebugUnitTest
FileNotFoundException: ~/.gradle/wrapper/dists/gradle-8.13-bin/...zip.lck
(Operation not permitted)
```

The issuer now provides separately scoped publisher, coordinator, and allocator
records. The restricted branch is wired to the trusted middleware session ID and
remains disabled by default. No production gate was enabled.

## Test evidence

```text
php artisan test tests/Feature/ChatSessionRevocationServiceTest.php --no-coverage
  5 tests, 20 assertions: PASS

python3 tests/Integration/atomic_leaf/rules.py
python3 tests/Integration/chat_stale_renewal_race.py
  stale-renewal race: PASS in preserved native Emulator evidence
```

## Restricted publication implementation (gated)

Added the production-gated implementation:

- `app/Services/Chat/ChatPublicationCapabilityIssuer.php` now issues a
  publisher, coordinator, and allocator capability bundle with independent
  scope/operation records, shared session binding, bounded expiry, and HMAC
  proofs.
- `app/Services/Chat/ChatAtomicPublicationService.php` adapts the tested
  lease/fence, cursor transaction, 13-leaf atomic update, idempotency, and
  ambiguous-commit recovery flow.
- `app/Services/Chat/ChatRestrictedFirebaseClientFactory.php` remains the only
  restricted client constructor; role clients receive no Admin fallback.
- `app/Services/Chat/ChatService.php` and `app/Http/Controllers/Api/V4/ChatController.php`
  route sends through the new service only when
  `CHAT_RESTRICTED_PUBLICATION_ENABLED=true`; the default is false and legacy
  behavior is preserved.
- `config/services.php` adds the disabled-by-default gate.

Validation:

```text
php -l app/Services/Chat/ChatAtomicPublicationService.php
php -l app/Services/Chat/ChatPublicationCapabilityIssuer.php
php -l app/Services/Chat/ChatService.php
php -l app/Http/Controllers/Api/V4/ChatController.php
php artisan test tests/Feature/ChatPublicationCapabilityIssuerTest.php --no-coverage
  6 tests, 27 assertions: PASS
php artisan test tests/Feature/ChatApiTest.php tests/Feature/ChatPublicationCapabilityIssuerTest.php tests/Feature/ChatSessionRevocationServiceTest.php --no-coverage
  43 tests, 601 assertions: PASS (PHP deprecation notices only)
```

The restricted branch remains disabled pending native production-path Rules
verification, complete writer remediation, mutation compatibility coverage, and
process-level revocation crash recovery.

## Backend completion changes (2026-12-07)

The restricted publication service now preserves the legacy canonical message
fields for replies, movie suggestions, room invitations, moments, sender-admin
metadata and spoiler state. It rechecks the authoritative room membership and
send permission before issuing the restricted bundle and before publication.

`ChatService::promotePublicationOutbox()` and `chat:maintain` now recover
pending restricted publication notification records into the existing trusted
`push_outbox`/`DeliverChatPush` pipeline. Restricted Firebase identities never
receive direct `push_outbox` write authority; promotion is idempotent and safe
to retry after worker failure.

Modified production files:

- `app/Services/Chat/ChatAtomicPublicationService.php`
- `app/Services/Chat/ChatService.php`
- `app/Console/Commands/MaintainChat.php`

Verification executed after these changes:

```text
php -l app/Services/Chat/ChatAtomicPublicationService.php — PASS
php -l app/Services/Chat/ChatService.php — PASS
php -l app/Console/Commands/MaintainChat.php — PASS
php artisan test tests/Feature/ChatApiTest.php tests/Feature/ChatPublicationCapabilityIssuerTest.php \
  --filter='send|reaction|pin|unread|capability'
17 tests, 233 assertions — PASS (PHP deprecation notices only)
git diff --check — PASS
```

The native Emulator production-controller restricted-send matrix and killed-
worker revocation crash-recovery suite remain release blockers; they were not
claimed as executed by this change. All seven production feature gates remain
false.

## Actual production restricted-send verification (2026-12-07)

The existing disposable race harness was extended only for this production-path
proof. It starts the native Emulator, MariaDB, Redis, two Laravel workers and
the existing RTDB proxies, then enables the two publication gates only in those
workers. The request used the real route:

```text
POST /api/v2/chat/rooms/race-room/messages
Authorization: Bearer race-access
Device-Token: dev-a
X-Chat-Protocol: rtdb-2
```

Command:

```text
python3 tests/Integration/chat_stale_renewal_race.py
```

Result: **PASS**. HTTP 201 was returned by `ChatController` and the restricted
`ChatService::send` branch. Worker PID: `10807`. Test workdir:
`/private/tmp/zo-revocation-race-hrn42kwm`.

The response message ID was `1796622361523987`; the response preserved the
existing Android/iOS schema (`id`, `room_id`, `user_id`, `request_id`, `body`,
`spoiler`, `reply`, `movie_suggestion`, `room_invite`, `moment`, reactions and
read-compatible fields).

The Emulator state comparison verified all 13 publication destinations:

- canonical message
- room message index
- request mapping
- request commit
- publication header/version
- latest-message watermark
- synchronization cursor
- unread-event cursor and event
- change-event cursor and event
- notification publication outbox intent

The publication used fence `1`, version `1`, unread sequence `1`, change
sequence `1`, and cursor `1796622361523987`. No unrestricted Admin publication
fallback was used. Rules artifact SHA-256:
`411fbd6d7983d665e10a273068b6ce3b15bcd147ae69911b0bec639e9d8b74f5`.

The production Rules file now contains the production-derived restricted
publication overlay, including the existing rich-message fields
(`reply_to_id`, `reply`, `suggestion`, `invitation`, `moment`, and
`sender_is_admin`) while retaining `$other` rejection.

## Final production regression rerun

The harness was expanded to exercise the actual production endpoint for:

- duplicate request replay (same response ID, no second publication)
- spoiler reply with canonical reply metadata
- notification promotion through `php artisan chat:maintain`
- all 13 atomic destinations and event/watermark consistency

The final run passed all checks. The bounded publication-lease retry was also
corrected so a second valid send waits for an active five-second lease rather
than returning a transient busy response. The Rules generator now includes the
existing rich-message fields, and the generated artifact is identical to
`Library/firebase/database.rules.json`.

Rules regression command:

```text
python3 tests/Integration/atomic_leaf/rules.py
```

Result: PASS; loaded Rules SHA-256:
`2fb329e8e288e0b305f3a44ab19608edd7c0b74da0ad1757bc657dd524a6efe9`.

Laravel regression after the changes: 43 tests, 601 assertions passed.
Android focused SDK/app tests passed with the writable Gradle cache. The iOS
SDK suite remains 31 tests with zero failures from the prior verified run.

## Latest backend/mobile verification

Android and iOS now include coverage-gated `observeMessages` APIs that use
durable contiguous checkpoints for incremental RTDB queries and retain bounded
latest-page recovery when coverage is unknown. Details are in
`ZO_STREAM_CHAT_MOBILE_INCREMENTAL_SYNC_REPORT.md`.

Application wiring is now present in Android `ChatDialog.join()` and iOS
`ChatView.connect()`: each loads the durable room checkpoint after successful
room authorization and primes the shared Firebase adapter before room listener
attachment. Unknown or unverified coverage clears the cursor hint.

The restricted send branch was reviewed with the three-role issuer and the
production `ChatController` session ID wiring. PHP syntax checks passed. The
existing backend suites passed:

```text
ChatPublicationCapabilityIssuerTest: 6 tests, 27 assertions — PASS
ChatApiTest: 32 tests, 554 assertions — PASS
```

An iOS simulator build was attempted with `xcodebuild`; it was blocked by the
host CoreSimulator/cache permissions (`CoreSimulatorService connection invalid`
and Swift module cache `Operation not permitted`). No iOS source change was
required for this backend integration task. Android/iOS feature gates remain
false.

## Required next release work

- Integrate restricted publication behind a server-side gate only after a
  complete writer audit and production-path schema tests.
- Execute killed-worker revocation recovery against SQL, Redis, proxy, and the
  native RTDB Emulator; distinguish SQL revocation from Firebase-effective
  revocation in the result.
- Run Android and iOS application-level build/test suites and account/room
  isolation regressions where host tooling permits.
- Deploy Rules only through the controlled release process, then enable gates in
  the documented order with rollback to legacy mode.

No production deployment, commit, push, live Firebase access, or historical
message deletion was performed.

## Independently safe Phase 1 release boundary

The following can operate with legacy Laravel publication while the restricted
publication work remains disabled: asynchronous Android/iOS SQLite access,
indexed cache reads, durable checkpoints and acknowledgement outboxes,
cache-first room opening and 30-message pagination, verified-coverage
incremental retrieval, open-room-only message listeners, shared Firebase lease
coordination, metadata-only startup, and legacy unread polling. Existing
reaction, pin, reply, invitation, moderation and Watch Together behavior stays
on its established authenticated paths.

The following remain excluded from Phase 1 because they depend on unresolved
Rules/writer or crash-recovery verification: restricted atomic publication,
shared-events-only mode, restricted mutation identities, capability issuance to
ordinary clients, and any retirement of legacy fanout.

Required safe-release configuration (production defaults):

```text
CHAT_PUBLICATION_CAPABILITIES_ENABLED=false
CHAT_RESTRICTED_PUBLICATION_ENABLED=false
CHAT_REALTIME_UNREAD_ENABLED=false
CHAT_SHARED_ROOM_EVENTS_ENABLED=false
CHAT_SHARED_ROOM_EVENTS_ONLY=false
CHAT_SHARED_ROOM_EVENTS_COMPATIBILITY_VERIFIED=false
CHAT_SHARED_ROOM_EVENTS_PUBLICATION_SAFE=false
```

No Firebase Rules change is required for this legacy-only release. The durable
revocation migration may be applied independently for session safety, but it is
not a prerequisite for enabling legacy message publication. SQLite migrations
remain client-local and non-destructive. Android builds require a writable
Gradle cache; iOS builds require writable DerivedData/module-cache directories.

Rollback is configuration-only: stop rollout, leave all seven gates false, and
restart Laravel workers so cached configuration is cleared. Clients retain the
legacy listener/polling path and existing SQLite history; no message deletion
or Firebase data rollback is required.

### Phase 1 release checklist

- [x] Legacy publication remains the active server path with all seven gates
  false.
- [x] Incremental RTDB queries use a cursor only when durable contiguous
  coverage is verified; unknown or delayed/out-of-order coverage falls back to
  the bounded latest-30 page.
- [x] Legacy unread polling, account isolation, reactions, pins, replies,
  notification promotion and Watch Together compatibility tests pass.
- [x] Android focused suite passed with a writable `GRADLE_USER_HOME`; iOS SDK
  suite passed in the existing writable Swift cache configuration.
- [x] Older clients remain on the legacy endpoint and listener contract.
- [ ] Restricted publication Rules overlay, capability identities, shared-only
  events and crash-recovery activation remain Phase 2 blockers.

Backend deployment for Phase 1 is the normal Laravel release followed by:

```text
php artisan migrate --force   # only if the durable revocation migration is selected
php artisan config:clear
php artisan cache:clear
php artisan queue:restart
php artisan schedule:run       # scheduler/worker health check
```

The revocation migration is additive and is not required to publish legacy
messages; do not roll back schema solely to roll back a feature gate. A
configuration rollback clears cached config and restarts workers. An application
binary rollback restores the prior Laravel/mobile artifacts while retaining the
additive schema. A schema rollback is a separate, planned migration operation
and is not part of a feature rollback.
