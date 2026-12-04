# Zo Stream Chat — Publication Safety POC Report

**Date:** 2026-12-03  
**Result:** The local Emulator authentication blocker is fixed, the stale-worker race is reproduced through real HTTP workers, and an isolated Rules-enforced CAS proof succeeds. **Production publication safety is not verified or implemented.** Keep all feature gates false.

## 1. Emulator authentication: root cause and fix

The installed SDK was `kreait/firebase-php` 8.2.0. That release honored `FIREBASE_DATABASE_EMULATOR_HOST` for URL routing, but its `Factory::createDatabase()` still attached Google OAuth credentials to RTDB requests. A fake service account therefore failed with `invalid_grant`; the local OAuth shim was the wrong workaround.

SDK 8.6.0 added native RTDB Emulator access without service-account credentials or OAuth token exchange. Its emulator HTTP client sends the emulator owner token. I upgraded only the Firebase PHP SDK dependency family and its required JWT dependency:

- `kreait/firebase-php` 8.2.0 → 8.6.0
- `firebase/php-jwt` 6.11.1 → 7.2.2; root constraint now permits 6.11+ and 7.0.2+.
- The final lockfile changes eight package versions in the Firebase/JWT dependency path. The Google Cloud Storage constraint was kept on the existing 1.x line (`1.50.0`) to avoid the broader major-version update considered during resolution. No package was added for Laravel integration; `kreait/laravel-firebase` is not installed.
- The SDK release supports PHP 8.3–8.6; repository Composer platform is PHP 8.4.0. PHP-JWT 7’s key-size validation is a behavior change, so the existing Apple/playback JWT coverage was included in test runs.

The API factory now selects credential-free initialization only when all three values match the local test boundary exactly: `FIREBASE_DATABASE_EMULATOR_HOST=127.0.0.1:9000`, `GOOGLE_CLOUD_PROJECT=demo-zostream`, and database namespace host `demo-zostream-default-rtdb.firebaseio.com`. Any other combination throws before creating a Firebase client. Non-emulator initialization retains the existing service-account path. The emulator harness leaves `FIREBASE_CREDENTIALS` unset.

There was no Laravel config cache (`bootstrap/cache/config.php` absent). The repository `.env` contains a production RTDB URL, so the local process explicitly overrides `FIREBASE_DATABASE_URL` with the demo namespace. The guard rejects any URL whose host is not the demo namespace. The four HTTP workers inherited the same environment from their parent; successful authenticated calls exercised the actual `FirebaseChatStore` factory through those workers.

Successful checks against the RTDB Emulator:

1. `tests/Integration/firebase_store_emulator.php`: read an unused path, write a value, read it back, then remove it using the real `FirebaseChatStore` and no credentials.
2. Authenticated room join returned HTTP 200.
3. Authenticated message send returned HTTP 201 and a canonical message ID.
4. Eight concurrent authenticated same-room sends produced eight distinct IDs; two concurrent requests with the same request ID returned the same message ID.

The first emulator start used the shell’s Java 17 and was rejected by Firebase CLI 15.37.0. Selecting installed Temurin 25.0.3 fixed startup. The emulator used `demo-zostream` and repository RTDB rules. A temporary port-9001 emulator for delayed-write injection used the same repository rule file by absolute path. No production Firebase URL was contacted.

## 2. Actual stale-worker reproduction

`tests/Integration/rtdb_delay_proxy.py` held worker A’s outgoing RTDB PATCH after A had acquired the Redis room lock and built its write. Laravel workers used a two-second local lock TTL. After 2.5 seconds, worker B acquired the expired lock and committed; the proxy then released A’s older request. Both sends were authenticated HTTP calls through four real Laravel workers, Redis, and the real SDK.

Observed IDs from the final run:

| Observation | Result |
|---|---|
| Worker A (delayed older write) | `1796296199520000` |
| Worker B (newer write committed first) | `1796296202087000` |
| Canonical message rows | Both remained |
| Request-ID mappings | Both mapped to their own message |
| Final `last_message_id` | Regressed to A’s older ID |
| Final room `sync_cursor` | Regressed to A’s older cursor |
| New unread events for two sends | One row, belonging to A |
| Room unread event cursor advance | One, although two messages committed |
| Alice membership | Still active |

This is a reproduced lost unread notification plus stale room watermark. It confirms the earlier code analysis. Both messages and request mappings survived this particular pair, but that is not a guarantee for all overlapping mutations. The global cursor transaction gives the writes distinct message IDs; it does not fence the later multi-path update. The event cursor is read from old room state before the write, so A and B chose the same room-local sequence and A overwrote B’s event row.

This ordering risk applies to Phase 2 unread publication and Phase 3 dual publication as well as shared-only mode. The reproduction used `CHAT_REALTIME_UNREAD_ENABLED=true` only in the disposable test worker environment. Default configuration remains false. Shared change events were not enabled for this stale-worker run because that requires the publication-safety attestation; consequently a change-event cursor race is not claimed as an observed result. The same read/build/unconditional-write pattern is present in its publisher.

## 3. Restricted-writer conditional Rules POC

`tests/Integration/prepare_publication_poc_emulator.py` created a temporary emulator config and rules file under `/private/tmp`. It starts from `Library/firebase/database.rules.json` and adds a test-only `chat_publication_poc` branch. The repository production rules were not changed for this POC.

The POC uses SDK 8.6’s `withDatabaseAuthVariableOverride(['uid' => 'zostream-publication-publisher'])`. Its rule grants this identity read access only within the POC room and permits a room-root write only when:

- proposed version equals stored version plus one;
- commit record version equals the proposed version;
- commit has a message ID and string event key;
- the proposed room contains that canonical message and matching event row.

The resulting multi-location update keeps the message, commit, event, and version under one rule-guarded room subtree. The emulator enforced the rule:

- Current-version bundle: accepted.
- Replayed stale version: rejected.
- Message-only write omitting the version guard: rejected.
- Version/commit/message update omitting the required event: rejected.
- Ordinary client identity: rejected.
- Rejected requests left no message or event siblings behind.
- An unrestricted SDK owner write succeeded despite the rule, confirming the Admin SDK bypass.
- Two actual PHP SDK writer processes racing to publish version 1 produced one accepted update and one rejected update; final version, commit, message and event all named the winner.

The POC’s two measured room updates serialized to 336 bytes / 5.73 ms for the valid write and 338 bytes / 12.38 ms for the stale rejection in the final rerun. These are individual local emulator samples, not latency percentiles. The complete POC script made 11 RTDB operations: seven multipath PATCH attempts, two reads, and two reset/cleanup deletes as encoded in the script; no RTDB transactions were used. Separately, the concurrent proof made one seed PUT, two writer PATCH requests, one read, and one cleanup DELETE. These small proof counts are not comparable to production send operation counts.

Official Firebase documentation supports limited-privilege Admin SDK sessions through `databaseAuthVariableOverride`; mobile clients do not receive this server identity. The installed PHP Factory exposes `withDatabaseAuthVariableOverride()`, and the actual emulator proof exercised it. An unrestricted production Admin SDK writer bypasses Rules, so the POC does not protect the current service merely by existing.

## 4. Why the POC is not yet a production solution

The POC protects only paths below one room node. The current send multipath update also writes siblings outside that node: `room_requests`, `user_sync_events`, `user_account_events`, `room_message_index`, `unread_state`, and `push_outbox`. A room-root `.write` condition does not condition those paths. The POC therefore does not establish atomic protection of the existing chat write set.

All current relevant writers still obtain the unrestricted default `FirebaseChatStore` database: `ChatService`, `ChatMessageIndex`, `MaintainChat`, `DeliverChatPush`, and `ChatController` lease/report/heartbeat paths. `nextCursor()` also uses a direct RTDB transaction on `last_cursor`. Moving only `send()` to the restricted identity would leave legacy administrative writes that bypass Rules. A production change would need a complete writer audit and an enforced default-restricted transport, with a policy for every existing writer and the cursor transaction.

A compact transaction on a new per-room control node is not sufficient by itself: a transaction followed by an unconditional write to sibling message/projection paths reintroduces the gap. A transaction on the full room would involve history and is out of scope. A viable follow-up can use a Rules-guarded version/CAS only after every mutation path in the atomic write set is either covered by the guard or moved under a guarded commit boundary, and each current writer is unable to bypass it. That requires a protocol/schema rollout, retry semantics for rejected CAS operations, recovery for ambiguous commit responses, and compatibility handling for direct Firebase message listeners. It is a production architecture migration and has not been performed here.

The existing message listener expects canonical records at the existing message path, and idempotency/request mappings plus read/unread state use separate paths. A staged transaction/journal scheme would need explicit semantics for when a message is visible, how an interrupted pending operation is recovered, and how an idempotent retry distinguishes “committed but response lost.” This POC does not answer those questions or implement history deletion, queues, or message storage changes.

## 5. Verification and dependency outcomes

- `php artisan test --filter='ChatApiTest|AppleSubscriptionVerifierTest'`: **35 tests, 563 assertions passed**.
- Full `php -d memory_limit=512M vendor/bin/phpunit`: **648 tests, 4,924 assertions; one failure and one risky test**. The failure is `NewEpisodeNotificationTest`: its in-memory `episodes` fixture lacks `ppv_gst_enabled` (and related PPV columns) now inserted by `EpisodeController::store()`. The response reports SQLite “no column named ppv_gst_enabled.” This fixture failure is unrelated to Firebase/JWT and was not weakened or changed.
- `composer validate --no-check-publish`: passed.
- Repository Composer platform is PHP 8.4.0. `composer check-platform-reqs` on the host PHP 8.5.8 flags the already-locked `nette/schema` requirement `8.1 - 8.4`; the target platform remains 8.4. The PHP 8.6 SDK itself supports the target.
- Composer reported 51 security advisories in 13 packages after the update; the prior dry-run reported 55 advisories in 17 packages. This dependency update did not clear all existing advisories.
- All five feature flags report false by default: realtime unread, shared events, shared-only, compatibility attestation, and publication-safety attestation.

The POC added three isolated helper scripts: `tests/Integration/firebase_store_emulator.php`, `tests/Integration/firebase_conditional_publication_poc.php`, and `tests/Integration/firebase_conditional_concurrent.py`. The stale race uses `tests/Integration/reproduce_stale_publication.py` and `tests/Integration/rtdb_delay_proxy.py`.

## 6. Status and exact remaining blockers

**Publication safety remains unverified for production. Do not enable any gate.** The emulator authentication blocker is resolved and stale publication is now reproduced empirically. The remaining blocker is enforcing one authoritative conditional boundary across the actual multi-path chat mutation and every server writer, while preserving direct message visibility, authorization, idempotency, unread/change streams, and recovery after a lost response.

Not covered by this POC: a lost HTTP response after emulator commit and retry through the API, redis interruption in the full HTTP flow, send-vs-mark-read/reaction/pin/block/closure races, different-room performance, notification outbox behavior under retry, and change-event sequence output while shared events are disabled. The current API integration setup also does not measure production request counts or latency percentiles. These are explicit follow-up acceptance items, not implied successes.

No rules were deployed, no production Firebase request or mutation was made, no messages were deleted, and no commit or push was created. The disposable emulators were stopped after the final verification.

## References

- [PHP Firebase SDK testing and Emulator documentation](https://firebase-php.readthedocs.io/8.6.0/testing.html)
- [PHP Firebase SDK 8.6.0 changelog](https://github.com/beste/firebase-php/blob/8.6.0/CHANGELOG.md)
- [Firebase Admin limited-privilege authentication](https://firebase.google.com/docs/database/admin/start#authenticate-with-limited-privileges)
- [Realtime Database Security Rules conditions](https://firebase.google.com/docs/database/security/rules-conditions)
