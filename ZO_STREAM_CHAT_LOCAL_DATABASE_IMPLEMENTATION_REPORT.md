# Zo Stream Chat — Local Database Implementation Report

Updated: 2026-12-04

## Summary

The Android and iOS host caches now use per-account SQLite databases for durable chat history, metadata, pagination coverage, and cache revisions. Message pages and their coverage state are committed in a transaction. The existing JSON snapshots remain in place and are migrated idempotently; migration markers are written in the same transaction as imported data. RTDB remains the live message source and Laravel remains the history/authorization API. No backend message store, Firebase rules, feature gates, or production data were changed for this work.

This is a database/cache implementation, but full acceptance is still limited by the items in **Remaining limitations**. In particular, the host cache APIs are synchronous (and the iOS store is `@MainActor`), network request-count coverage is a scripted harness rather than physical Firebase traffic, and performance/memory measurements at 100,000 messages have not been collected. This report does not claim those criteria passed.

The finalization pass additionally bounded ordinary history reads to 30 messages, added SQLite query-plan assertions, and fixed iOS migration retry behavior for malformed legacy snapshots. It did not complete asynchronous store refactoring or durable incremental checkpoint integration.

## Implemented architecture

### Android

`ChatDiskStore` uses platform SQLite through `SQLiteOpenHelper`; no new database dependency was added. Each authenticated account gets a SHA-256-named database under `noBackupFilesDir/chat_history`. The account identity is also part of each row's key. Existing store entry points are retained so chat UI and unread code continue to use one cache owner.

Tables include:

- `chat_messages`: `(account, room_key, message_id)` primary key, numeric canonical ID, server cursor/time, sender, type, revision, deleted flag, and JSON payload.
- `room_state`: room metadata, latest cursor, schema version, cached ranges, and pagination flags in its state payload.
- `chat_metadata`: account-scoped cache values and local cache revisions.
- `removed_rooms`: access-policy tombstones preventing a late save from restoring a revoked room.
- `migration_state`: per-account migration marker and schema version.

Indexes cover `(account, room_key, message_num DESC)` and `(account, room_key, server_cursor DESC)`. Reads of `history()` default to the most recent 30 rows; callers can request a bounded larger window. Older downloaded rows remain on disk. Page insertion, state/range updates, and revision bump are transactional. Upserts reject an older message revision. The existing API keeps page size at 30.

### iOS

`ChatDiskStore` uses the system SQLite library (`SQLite3`), with a per-account database under Application Support/ChatHistory. The owner is base64-encoded for the filename and is also a required row key. The directory is excluded from device backup and the database file is protected with `completeUntilFirstUserAuthentication`.

Tables include:

- `chat_messages`: composite account/room/message primary key, numeric ID, server cursor/time, sender, message type, revision, tombstone bit, and encoded message payload.
- `room_state`: room identity, serialized non-message state, latest cursor, and schema version.
- `cache_metadata`: account-scoped metadata and local revisions.
- `removed_rooms` and `migration_state` for access revocation and migration tracking.

Indexes cover room-scoped message ID and server cursor ordering, plus sender ordering. Ordinary `history()` reads default to 30 rows; explicit callers may request a bounded larger window. History pages and their ranges are committed transactionally. `ChatMessage` now decodes optional `cursor` and `revision` fields while remaining compatible with older payloads.

## JSON migration

Android reads the existing per-account `{sha256}.json` snapshot during database creation. It imports valid metadata, removed-room markers, room state, coverage and individually decodable messages. Invalid JSON rows are skipped. The migration marker is recorded only after the transaction succeeds. The original JSON file is retained.

iOS reads legacy snapshots field-by-field: invalid message rows and invalid room entries are skipped while valid room state, coverage, metadata, and removed-room markers are imported in one SQLite transaction. Global-history keys are merged with the previous global key variant while preserving deleted-ID state. If the snapshot file itself is malformed, SQLite remains usable but the migration marker is not written; a later store/process open retries from the retained source. Migration runs once per account after a successful transaction.

Android has a real JSON migration test, including persistence after closing/reopening the store. The iOS offline checks now create a real legacy JSON snapshot and temporary SQLite file, verify valid row/range migration while skipping a malformed row, retain the JSON source, reopen the database, and verify a malformed snapshot can be repaired and migrated later. Neither migration deletes its source file. Mid-transaction failure injection and schema-upgrade testing remain outstanding.

## Cache-first behavior

The existing UI integration now reads cached pages from indexed SQLite queries before using the established history path. Ordinary history reads and 30-message room/pagination queries are bounded; opening context remains capped separately. Known ranges are retained explicitly, and disjoint cache islands do not certify missing intervals. When a required row/range is not covered, the cache returns a miss so the existing API path can fetch it. A locally cached body does not by itself certify a gap-free range.

Firebase and history/API deliveries share the same composite message identity and are upserted, preventing duplicate rows. Revision checks prevent a lower-revision payload from replacing a higher-revision row. The existing room removal policy removes that room's local rows and records a removed marker so late writes cannot restore it. Normal room navigation does not clear the database.

Unread metadata stays in the existing unread store/tracker and shared session lease path. The local transcript database is not used to fetch bodies for app-start unread calculation. No second auth or lease-renewal loop was introduced.

## Synchronization and listener behavior

The host application continues to use the existing SDK/API synchronization and active-room Firebase listener. Both adapters currently attach a latest-30 message query without an `afterCursor` boundary (`orderByKey().limitToLast(30)` on Android and the equivalent key-ordered limit on iOS). This downloads the latest 30 bodies again when the active-room listener first attaches, even when SQLite already has those rows; database deduplication does not reduce that network transfer. Although the SDK adapters support cursor-bounded queries, the host cache does not yet supply a durably verified message cursor, and the existing cursor is coupled to change-event recovery. No boundary was added because doing so without a proven listener handoff could skip records. The bounded latest-page recovery remains in place. This work did not alter the shared Firebase lease coordinator, unread event stream, publication design, or production gates. iOS SDK tests continue to cover direct RTDB delivery, listener detachment, unread metadata streams, and feature-flag rollback.

The new SQLite room-state schema contains cursor/checkpoint storage, but the existing host synchronization protocol does not yet populate and transactionally advance all separate checkpoints requested here (read cursor/time/revision, unread event cursor, change-event cursor, successful message sync cursor, authoritative baseline, and pending read acknowledgement) alongside message writes on both platforms. No claim of complete durable incremental-change synchronization is made. Likewise, Firebase's initial child snapshot can still transfer bodies for the active room; the offline tests do not measure Firebase payload bytes or prove those initial bodies are suppressed by cache coverage.

## Request-count and persistence checks

The iOS offline harness uses the real application `ChatDiskStore`, a temporary on-disk SQLite file, and a scripted HTTP transport. It verifies metadata-only unread startup, bounded room opening, cached reopen/context behavior, older-page flow, offline display, account isolation, revocation, and request-count assertions for its scripted cases. These counts are mock transport observations, not production bandwidth measurements. The Android Robolectric suite uses real temporary SQLite files and verifies 30-row pagination, cache islands, account scope, room revocation, restart persistence, JSON migration, and cache coverage.

No physical Firebase emulator/device test was run as part of this local database task. The following counts/measurements therefore remain unknown:

| Measurement | Result |
|---|---|
| History API requests before/after on a real backend | Not measured |
| Sync API requests before/after on a real backend | Not measured |
| Firebase initial message-body payloads/bytes | Not measured |
| Database size at 100 / 1,000 / 10,000 / 100,000 messages | Not measured |
| Latest-30 / older-30 latency | Not measured |
| Single upsert / batch insertion latency | Not measured |
| Migration duration and peak memory | Not measured |
| Database initialization cost / process memory | Not measured |

SQLite `EXPLAIN QUERY PLAN` checks on temporary databases now assert the room/cursor index is selected for ordinary before-cursor pages on Android and iOS. This verifies query planning on the host test SQLite engine, not device latency. The code limits page/history results, but 100,000-row resource use still needs measurement. Storage growth is unbounded by design because automatic old-message deletion is prohibited; expected growth depends on downloaded message content and attachment metadata. Attachments remain represented by their existing message metadata and are not copied into separate managed files by this change.

## Modified files

- Android: `app/src/main/java/com/buannel/studio/pvt/ltd/zostream/chat/ChatDiskStore.kt`
- Android tests: `app/src/test/java/com/buannel/studio/pvt/ltd/zostream/chat/ChatDiskStoreTest.kt`
- iOS: `Zo Stream/Pages/ChatDiskStore.swift`
- iOS offline checks: `Tests/ChatOfflineCacheChecks.swift`, `Tests/run_chat_offline_cache_checks.py`
- Shared iOS chat model: `Library/ios/Sources/ZoAnalytics/ZoChatClient.swift`

The repositories already contained unrelated changes. Those files were left untouched by this task.

## Executed validation

- Android app and SDK unit suites: `./gradlew :app:testDebugUnitTest :zoanalytics:testDebugUnitTest --offline` — **passed**, `BUILD SUCCESSFUL` (60 tasks; 6 tasks executed after the bounded-read/query-plan change). It is not a physical-device test.
- iOS app offline cache checks: `CLANG_MODULE_CACHE_PATH=/private/tmp/zostream-swift-modules python3 Tests/run_chat_offline_cache_checks.py` — **passed**, including legacy migration/retry, reopen persistence, malformed-row skip, and indexed query-plan assertion.
- Shared iOS SDK suite: `CLANG_MODULE_CACHE_PATH=/private/tmp/zostream-swift-modules swift test --scratch-path /private/tmp/zostream-local-db-ios-build --cache-path /private/tmp/zostream-local-db-ios-cache` — **passed**, 27 tests, 0 failures. A sandboxed rerun was denied while compiling the SwiftPM manifest; the same test command passed with the isolated compiler cache after the permission retry.
- `git diff --check` — **passed** in API, Android, and iOS repositories.

## Remaining limitations and next work

1. Move database reads/writes off UI/main threads and make the store/repository asynchronous without changing visible cache-first behavior. Current Android APIs synchronously access SQLite; iOS methods are `@MainActor` and synchronously access SQLite.
2. Persist every independent sync/read checkpoint in columns/records and update it atomically with the corresponding messages. Current unread checkpoints continue to be owned by the existing unread stores; durable coordination with transcript insertion is incomplete.
3. Add interrupted-transaction and schema-upgrade tests; expand integration coverage for duplicate delivery, stale revisions, sync gaps, account switching during in-flight work, and all fifteen requested request-count scenarios.
4. Measure query plans, 100,000-message storage and latency, initialization/migration time, and peak memory on representative Android/iOS devices.
5. Measure active-room Firebase initial snapshot/query payloads and real API request counts separately from scripted tests. Do not skip required messages to manufacture zero-download behavior.

No deployment is needed for the local database code. A downgrade can read the retained pre-migration JSON snapshot, but that snapshot is not updated with messages downloaded after migration; rollback is therefore not lossless for offline-only post-migration content. Server-authoritative history can be downloaded again when online. Database rollback/migration compatibility for a future schema change must be implemented before changing the SQLite schema version. All five production feature gates remain false; no production flag change or data deletion was performed.
