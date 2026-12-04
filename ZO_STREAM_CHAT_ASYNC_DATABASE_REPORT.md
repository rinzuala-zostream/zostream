# Zo Stream Chat — iOS Asynchronous SQLite

Updated: 2026-12-04

## Result and execution architecture

The iOS application now uses `ChatDiskStore` as a database actor independent of MainActor. SQLite initialization, JSON reads/migration, statement preparation, queries, writes, transactions, account connection switching and explicit close execute in actor isolation. External callers await actor methods. Transactions contain no suspension points, so another actor operation cannot interleave with a page insertion, range update, revision update or rollback.

The actor uses Swift's default actor executor, which serializes access without promising a fixed OS thread. SQLite connections retain `SQLITE_OPEN_FULLMUTEX`. Runtime preconditions reject main-thread execution in SQLite initialization, SQL read/write methods, migration, and explicit connection close. On account changes and explicit close, the connection closes within the actor. If the actor is destroyed without an explicit close, its connection destructor schedules the final close on a utility queue; it never waits synchronously on MainActor. No semaphore waits, `DispatchQueue.sync`, or blocking task bridges were added.

SwiftUI/Combine state remains MainActor isolated in `ChatViewModel` and `ChatUnreadStore`. Database payloads crossing isolation are Sendable value snapshots, including `History`, unread `Room`, `InviteRoom`, and `CardState`; generic metadata APIs require `Sendable`.

The existing database files, schema version, indexes, per-account filenames and migration sources are retained. No schema migration was required for this threading change.

## Modified production files and functions

### `Zo Stream/Pages/ChatDiskStore.swift`

- Changed the store from a MainActor class to an actor. `key` remains a nonisolated pure utility.
- `load`, `migrateIfNeeded`, legacy JSON decoding, `requireDB`, SQLite open/prepare/step/finalize, `upsert`, state/range persistence, and all transaction helpers execute in actor isolation.
- Actor APIs: `readMetadata`, `saveMetadata`, `revision`, `history`, `cachePage`, `cachedPage`, `allow`, `save`, `remove`, `pruneInvites`, `removeUser`, and `close`.
- `history` now reads the latest window in descending indexed order and returns chronological display order. Page/range semantics remain intact.
- `save` unions persisted deleted IDs with incoming deleted IDs. Upsert rejects older revisions and prevents a persisted tombstone from being resurrected by a nondeleted payload.
- `cachePage` checks removed-room tombstones, as `save` already did. Late history responses cannot recreate revoked room state.
- Write entry points reject a canceled task before starting SQL. Once a synchronous transaction has started, it finishes atomically; cancellation does not interrupt it halfway.
- Query stepping now propagates a SQLite error rather than returning a partial result as though it succeeded.
- Added explicit actor `close()` for connection lifecycle and persistence checks, plus DEBUG-only history suspension, thread-phase and rollback hooks for deterministic concurrency tests.

### `Zo Stream/Pages/ChatView.swift`

`ChatUnreadStore` changes:

- `run`: awaits persisted admin/badge metadata, then checks generation and actual authenticated account before restoring observable state.
- `refresh`: awaits room authorization/pruning operations, with generation checks across suspension.
- Room-change mutation callback: fetches the supported changed message, awaits cached state, rechecks its generation/account, then persists the replacement.
- `persistBadges` and `saveViewerAdmin`: capture account, key and value snapshots for asynchronous writes.
- `receiveBadge`/room-ended callbacks: schedule revocation using the captured account and room key.
- Existing pending-read acknowledgement storage in UserDefaults remains in its established path. No SQLite call is hidden inside a synchronous read acknowledgement or unread rendering method. Unread startup remains metadata-only.

`ChatViewModel` changes:

- `refreshViewerAdmin`/`updateViewerAdmin`, invite metadata observer, `persistCardState` and `persistHistory`: asynchronous writes/reads with captured values; UI reads validate current account/generation.
- `resetHistoryForAccountChange`: asynchronously restores account card/invite metadata and refuses obsolete account results.
- `prepareRoom`: starts asynchronous cache restoration, validates coverage before exposing rows, and rejects stale generation/account results. A completed authenticated initial page takes precedence over a late restore.
- `prepareUnreadHistory`, `historyPage`, `jumpToLatest`, `setVisible`, `connect`, `sync`, and pagination callers: await store work; validate captured conversation/account/generation before applying results.
- `loadInviteRooms`, `endPrivateRoom`, dedicated watch-room retirement, and access-denied callbacks: capture revocation identities and guard UI work after suspension. Access denial invalidates the room generation and cancels room tasks before clearing visible history.
- `persistHistory` captures the visible message/pin/delete snapshot; database upserts retain downloaded rows outside that snapshot. Ordinary navigation does not delete older records.

Helper `databaseContextIsCurrent` validates generation, account, room selection key, cancellation and actual authentication. `accountIsCurrent` prevents old-account UI application even when a higher-level logout callback has not run yet. Already accepted persistence operations retain their captured account/room identity; they cannot write into a newly selected conversation.

## Modified test files

- `Tests/ChatOfflineCacheChecks.swift`: awaits actual actor APIs and waits for cache restoration to finish before asserting UI results. Existing pagination, request-count, offline, unread, account isolation and revocation assertions remain.
- `Tests/ChatAsyncDatabaseChecks.swift`: new tests with real temporary SQLite files, asynchronous gates, and injected transaction failure.
- `Tests/run_chat_offline_cache_checks.py`: compiles and runs the new async database checks together with the real application cache, unread store and view model.

## Executed database and concurrency checks

The application harness passed all of the following checks against temporary on-disk databases:

| Check | Result |
|---|---|
| SQLite initialization, migration and SQL off main | Passed; runtime thread preconditions and phase assertions |
| Concurrent page insertion and realtime-message save | Passed; 121 unique rows retained |
| Duplicate delivery and stale message revision | Passed; revision 5 survives a revision 1 replacement |
| Latest 30 and older 30 | Passed; expected ordered windows |
| Transaction rollback | Passed; injected message and room cursor changes roll back, cache revision does not advance |
| Explicit database close/reopen | Passed; committed rows persist |
| Account isolation | Passed; a second account has no access to the first account's rows |
| Canceled suspended history read | Passed; returns no cached transcript |
| Canceled queued metadata write | Passed; no value persists |
| Stop/logout during suspended history restore | Passed; visible transcript remains cleared |
| Account change during suspended history restore | Passed; old-account result cannot populate the replacement account |
| Rapid room switch during suspended history restore | Passed; old global transcript cannot populate the movie conversation |
| Revocation during suspended UI restore | Passed; installed access-denied callback invalidates the pending result |
| Revocation before a delayed save/page insertion | Passed; neither write recreates removed room history |
| Legacy JSON migration, malformed row, malformed-source repair/retry | Passed in the existing harness with async APIs |
| Cache-first reopening/pagination, unread metadata without body prefetch, offline display | Passed in the existing harness |

The gates suspend Swift tasks using continuations. They do not block the main thread or hold an SQLite transaction open. This exercises obsolete results at suspension boundaries; it does not simulate operating-system process termination during an SQLite commit.

## Actual commands and results

- `CLANG_MODULE_CACHE_PATH=/private/tmp/zostream-swift-modules python3 Tests/run_chat_offline_cache_checks.py` — passed after the final production changes; prints both `Async SQLite checks passed` and `Chat cache checks passed`.
- From `Library/ios`: `CLANG_MODULE_CACHE_PATH=/private/tmp/zostream-swift-modules swift test --disable-sandbox --scratch-path /private/tmp/zostream-local-db-ios-build --cache-path /private/tmp/zostream-local-db-ios-cache` — passed, 27 tests, 0 failures (18 chat and 9 playback tests).
- `git diff --check` — passed in the iOS application and API/report repositories.

## Remaining synchronous paths and limits

No production caller executes synchronous SQLite on MainActor. The SQLite C calls and JSON migration remain synchronous *inside the database actor*, with no awaits inside transactions. `key` and actor construction are synchronous but do not open or query SQLite. Existing UserDefaults read-outbox access is not SQLite and was preserved.

The validation environment is the macOS Swift host harness using the actual application store and view model with scripted HTTP. The SDK tests use their existing transports. A full iOS application Xcode build, simulator/device execution, real Firebase bandwidth measurements, physical-device latency, and operating-system crash injection were not executed. No new loss-free server checkpoint protocol is claimed here. The default actor executor may consume a cooperative worker during a long migration; it does not block MainActor.

No automatic old-message deletion was introduced. Existing access-revocation cleanup remains the only room-history removal policy. Shared lease, RTDB listener query boundaries, backend contracts and production feature gates were not modified. Android was used only as a behavioral reference.

## Deployment and rollback

No deployment, commit or push was performed. The schema and on-disk file format remain compatible with the preceding SQLite client. Returning to a JSON-only client still loses offline access to post-migration downloads until they can be fetched from RTDB again; retained JSON is not a current backup of SQLite. Original migration sources remain on disk.
