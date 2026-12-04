# Zo Stream Chat — Durable Local Checkpoints

Date: 2026-12-04

## Implementation and scope

Android and iOS now persist account/room checkpoints in SQLite, with message/page progress updated in the same transaction as the associated records. Unread snapshots and baseline information have a transactional repository write, and pending reads use a SQLite outbox with an acknowledged high-water mark. Existing asynchronous execution, cached messages, schema data, revision protection, JSON sources and bounded recovery behavior are preserved.

This does **not** establish a loss-free server synchronization boundary. The successful message-sync and processed change-event boundary fields are explicitly unknown. The SDK currently advances its volatile recovery cursor independently of host persistence, including coalescing delivered creates; it does not provide a durable, fully applied batch acknowledgement to the host. Neither that cursor nor publication watermarks are copied into a verified SQLite boundary. This client integration limitation and unresolved publication safety must be addressed before using these fields to suppress listener snapshots. No SDK, listener query, server, Firebase rules or production gate changes were made in this task.

## Production files and functions

Android application:

- `ChatDiskStore.kt`: schema version 2; `createCheckpoints`, `checkpoint`, `storeCheckpoint`, `checkpoints`; checkpoint integration in `upsert`, `putRoomState`, `save`, `cachePage`, `cachedPage`; `persistUnread`, `persistReadOutbox`, `importPendingReads`, `pendingReads`, `acknowledgedReads`, `acknowledgeRead`, and room-ID revocation checks. `removeRoom` also clears the room's pending outbox entry under the existing revocation policy.
- `ChatUnreadTracker.kt`: `persistBadges` writes baseline/rendered state through the checkpoint repository. `restorePending`, `persistPending`, `flush`/`flushPersisted` restore and persist the SQLite outbox before sending. Captured account checks reject obsolete callbacks. `refresh` preserves newer read/event state against stale summaries; `receiveBadge` rejects events for an obsolete authenticated account.

Production Swift application:

- `ChatDiskStore.swift`: version-2 schema setup, `Checkpoint` and `PageCommit`; checkpoint updates inside `upsert`, `writeState`, `cachePage`; `checkpoints`, `persistUnread`, `persistReadOutbox`, `importPendingReads`, `pendingReads`, `acknowledgedReads`; revocation/outbox coordination in `remove`. Cached page lookup restores explicit checkpoint ranges without promoting unknown coverage. Deprecated `room_state.sync_cursor` is no longer assigned from a message ID.
- `ChatView.swift` (`ChatUnreadStore`): `run` restores the SQLite pending/accepted read state; `persistPending` serializes captured outbox snapshots; `flushReadForOpening` and `scheduleMarks` await successful persistence before sending; `persistBadges` captures rendered rooms and authoritative bases for one repository transaction; `refresh` rejects stale read-state replacements; stop/account transitions preserve the captured account and reject obsolete results.

`ChatDialog` and `ChatViewModel` already persist received messages and pages through `save`/`cachePage`; checkpoint integration is inside those transactions, so those callers require no parallel checkpoint write or new authentication/lease loop.

## Schema and upgrades

Both platforms add:

| Table | Key | Contents |
|---|---|---|
| `room_checkpoints` | account + room key | room ID and encoded independent checkpoint fields |
| `read_outbox` | account + room ID | newest pending read-through and accepted acknowledgement high-water |
| `checkpoint_imports` | account | one-time legacy read-outbox import marker |

Android upgrades SQLiteOpenHelper version 1 to 2 using its existing transactional schema lifecycle. iOS creates the new tables and sets `PRAGMA user_version=2` in one explicit transaction. Repeating initialization is idempotent. No existing table is dropped or transcript rewritten during upgrade. Tests construct a version-1 fixture by retaining old tables and messages while removing the new tables and resetting the database version, then reopen it through production upgrade code.

Explicit preexisting pagination ranges remain available; unknown message/sync/event checkpoints are not seeded from cached IDs, old `sync_cursor` values, or room watermarks. The retained JSON migration sources are untouched.

## Checkpoint ownership

The SQLite repository is the durable owner. Trackers retain UI/reduction working state; their metadata JSON is a projection committed with its checkpoint, not a competing independently advanced checkpoint.

| Value | Storage and advancement |
|---|---|
| Durably persisted message cursor | `durable_message_cursor` / `durableMessageCursor`, max explicit canonical message `cursor` from an accepted record, inside its transaction |
| Observed canonical message ID | Separate `observed_message_id` / `observedMessageID`; never a proof of synchronization |
| Successful loss-free message-sync boundary | `message_sync_cursor` / `messageSyncCursor`: explicitly null/unknown |
| Processed change-event boundary | `change_event_cursor` / `changeEventCursor`: explicitly null/unknown; volatile SDK progress is not treated as durably applied |
| Last committed bounded history page | `last_committed_page` / `lastCommittedPage`: request boundaries, returned first/last ID and `has_more`, committed with page records and ranges |
| Read cursor, revision, timestamp | Independent fields in room checkpoint; older read/revision/event snapshots cannot replace newer persisted snapshots |
| Accepted read-through floor | `read_outbox.acknowledged_cursor`, restored separately so a delayed acknowledgement cannot clear newer pending work |
| Last applied unread event cursor | Independent unread checkpoint cursor, committed with the associated rendered unread snapshot |
| Authoritative unread baseline | Encoded server baseline and its own baseline watermark; kept separate from rendered count/event progress |
| Pending read acknowledgement | `read_outbox.through_cursor`, monotonic above accepted floor; zero denotes no outstanding operation |
| Verified history coverage | Explicit stored API-covered ranges; unknown coverage remains unknown |
| Missing ranges | Exclusive interval descriptors between disjoint covered ranges; no subtraction is used to count messages |
| Unverified tail | Separate flag; observation of a newer ID/cursor alone does not certify a covered interval |
| Authoritative latest-message metadata | Separate monotonic value; not used as a successful sync cursor |

Neither platform changes the latest-30 Firebase listener, passes a cached ID as `afterCursor`, or adds routine polling. Existing safe bounded reconciliation remains necessary. Room openings restore persisted explicit ranges through cache lookup, and unread startup restores metadata without a message-body request.

## Transaction and failure behavior

- Message upserts, accepted revisions, checkpoint progress, room state and API-covered ranges share their existing SQLite transaction.
- A failed page commit rolls back its inserted messages, ranges, local cache revision and checkpoint. The next request still sees the prior committed state.
- `persistUnread` commits the rendered metadata projection, authoritative baseline, read fields and unread-event progress together. Stale read/revision/event snapshots retain the newer persisted row.
- Outbox writes merge pending values by maximum and accepted values by maximum. Acknowledgement `N` clears only pending values at or below `N`; a pending `N+1` survives. An old pending snapshot cannot requeue a value below the accepted floor.
- On iOS, numeric SQL expressions explicitly cast bound values to INTEGER. A regression test caught SQLite's text-vs-integer ordering in `MAX()` and now verifies that an older pending value cannot replace a newer one.
- Preferences/UserDefaults are imported once per authenticated cache account. The marker and imported rows commit together. Original preference sources are retained but no longer serve as the live outbox owner; repeated imports do not resurrect accepted operations.
- Before a read API call, both hosts wait asynchronously for the associated SQLite outbox persistence to succeed. A network failure retains that operation. A successful response records the accepted floor; if the process stops before that commit, retrying the read is idempotent.
- Account checks prevent old-account pending work from being sent through the replacement session. Revocation checks reject late page/unread/outbox writes and clear pending work for the revoked room. Existing room message cleanup is preserved; no retention-based deletion was added.

## Tests

New real SQLite tests:

- Android `ChatCheckpointTest`: version-1 upgrade with retained messages/ranges, unknown cursor initialization, atomic message/checkpoint failure injection, retry-safe rollback, duplicate/stale revisions, global cursor gaps, disjoint ranges, reopen persistence, unread baseline/read revision/event persistence, concurrent read-state snapshots, one-time preferences import, pending read restart, older/duplicate acknowledgement handling, account isolation and revoked pending writes.
- iOS `ChatCheckpointChecks`: equivalent temporary-file upgrade, checkpoint/message rollback, independent/unknown cursors, sparse/disjoint coverage, latest record revision protection, close/reopen, authoritative baseline metadata, concurrent/stale snapshots, pending/accepted outbox restart, one-time import, account isolation and late writes after revocation.
- Existing async checks cover room/account switching during suspended persistence, cancellation, revoked room callbacks, and concurrent realtime/page writes. Existing offline checks continue to assert metadata-only unread startup, safe missing-page recovery, cache-first pagination, offline behavior and request counts.
- Existing SDK tests cover unread duplication/own-message exclusion, missing-event recovery, listener/session-lease teardown and legacy feature-gate fallback. No actual Firebase emulator or device run is claimed.

The iOS test fixtures now isolate the badge-scope scenario from preceding read-ack scenarios: resetting a scripted server read cursor must not intentionally regress another scenario's durable state. The revocation fixture supplies a fresh transport after a closed client is recreated. Database transition tests wait for the offline join attempt to finish while keeping the database read suspended, so they specifically exercise obsolete database completions rather than stopping Foundation URLSession during task creation. Assertions were retained.

## Executed validation

Actual commands and results:

- Android: `./gradlew :app:testDebugUnitTest :zoanalytics:testDebugUnitTest --offline --rerun-tasks` executed all 60 tasks successfully. After final app fixes, `./gradlew :app:testDebugUnitTest :zoanalytics:testDebugUnitTest --offline` also passed with the app test task reexecuted. Final XML results: **129 app tests, 0 failures; 36 SDK tests, 0 failures**.
- iOS application: `CLANG_MODULE_CACHE_PATH=/private/tmp/zostream-swift-modules python3 Tests/run_chat_offline_cache_checks.py` — **passed** after final fixes; outputs `Durable checkpoint checks passed`, `Async SQLite checks passed`, and `Chat cache checks passed`.
- iOS SDK: `CLANG_MODULE_CACHE_PATH=/private/tmp/zostream-swift-modules swift test --disable-sandbox --scratch-path /private/tmp/zostream-local-db-ios-build --cache-path /private/tmp/zostream-local-db-ios-cache` — **27 tests, 0 failures**.
- `git diff --check` — **passed** in the Android, iOS and API/report repositories.

The environment is the macOS host with Robolectric temporary Android SQLite files and a Swift application harness using the real store/model with scripted HTTP. SDK tests use their existing test transports. No physical-device crash, power-loss, bandwidth, or Firebase integration verification was performed.

## Recovery, rollback and remaining limitations

SQLite transactions provide atomic process-restart recovery. The tests inject failed transactions and close/reopen files; they do not kill a device during fsync. Existing SQLite durability settings are retained.

A downgrade to the preceding SQLite app can continue reading the old tables, but its preferences-only read outbox will not see new SQLite-only pending acknowledgements. Such a downgrade cannot be described as lossless for the pending-read queue. A downgrade to a JSON-only cache also needs online redownload for post-migration transcript additions. No source JSON/preferences files were removed.

**These checkpoints are not yet a safe boundary for an incremental Firebase message listener.** Verified message-sync and processed change-event cursors remain unknown. A future implementation needs an SDK-to-repository batch application/acknowledgement contract and evidence of complete server event coverage, including supported mutations. Unsupported or unverified progress must continue through bounded reconciliation. Persisted observed message maxima and unread cursors are not substitutes.

No production deployment, commits, pushes, feature-gate changes, live Firebase writes, Windows work or publication-safety redesign were performed.
