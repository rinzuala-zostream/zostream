# Zo Stream Chat — Durable SDK Synchronization Acknowledgement

Date: 2026-12-04

## Implemented behavior

Android and iOS now expose an optional `ZoChatClient.durableSyncApplier` contract. The active-room Firebase recovery stream waits for the host repository to acknowledge a batch before advancing recovery progress, processed shared-event sequence, or committed direct-message suppression state. Applications without the hook retain the previous SDK behavior.

A successful host acknowledgement means that SQLite committed local work. It does not establish complete server event coverage. Verified `message_sync_cursor` and `change_event_cursor` remain unknown. The latest-30 Firebase message query and its unbounded starting cursor are unchanged.

## Production code modified

SDK files under `Library/android/zoanalytics/src/main/java/in/zostream/analytics/`:

- New `ChatDurableSyncBatch.kt`: batch envelope and thread-safe `ChatSyncLease` lifetime token.
- `ChatFirebaseStream.kt`: `commit`, direct-message handling in `attach`, durable shared-create coalescing in `drain`, recovery-batch acknowledgement before dispatch/progress advancement, bounded persistence retries, `reset` token invalidation, separate observed/received progress, and suppression of duplicate mutation UI fetch callbacks when persistence is integrated.
- `ZoChatClient.kt`: optional `durableSyncApplier`, `localAppliedRecoveryCursor`, stream wiring in `startFirebase`, and conservative recovery replay selection during `join`.

SDK files under `Library/ios/Sources/ZoAnalytics/`:

- New `ChatDurableSyncBatch.swift`: Sendable batch/event values and thread-safe lifetime token.
- `ChatFirebaseStream.swift`: asynchronous `commit`, direct delivery/persistence handoff, shared-event handling, acknowledgement-gated recovery, failure limits, lifetime checks, separate progress fields, and committed mutation presentation handoff.
- `ZoChatClient.swift`: optional MainActor async/throwing persistence callback and local replay hint, wired into `startFirebase` and `join`.

Android host application:

- `ChatDiskStore.kt`: `applySyncBatch` and `syncPresentation`, optional local-applied fields in existing checkpoint payloads, per-mutation ordering, transaction receipts in existing metadata storage, and sticky tombstone handling.
- `ChatDialog.kt`: installs `durableSyncApplier`, resolves mutation records/pins through existing endpoints, validates account/room/generation around suspension, presents committed mutation state, handles `persistence_failed`, and restores the local replay hint before joining.

Swift host application:

- `ChatDiskStore.swift`: `applySyncBatch`, `syncPresentation`, new optional checkpoint fields, transaction receipts, mutation ordering, and failure-injection hook for tests.
- `ChatView.swift`: installs the async persistence callback in `ChatViewModel.connect`, fetches supported mutation snapshots, presents committed database records, handles exhausted persistence failures, and restores a local recovery replay hint.

No database schema/version change was needed: additional optional checkpoint fields and batch receipts use the existing version-2 checkpoint/metadata tables. Existing messages, ranges, JSON import sources and outbox state remain in place. Previous unrelated working-tree edits were preserved.

## Contract and transaction boundaries

The batch carries account, room, stream ID, stream generation, batch ID, source (`direct`, `sync`, or coalesced `shared`), request cursor, candidate response progress, canonical message records/revisions, event kinds/IDs/cursors/sequences, and its lifetime token.

Android uses a callback acknowledgement, marshalled back onto the SDK main handler. iOS awaits an async/throwing callback. The host resolves required canonical mutation data before entering SQLite. All writes then execute through the existing dedicated Android database executor or iOS database actor.

One repository transaction includes:

1. Validate lifetime, account/room storage scope and removed-room tombstones.
2. Check the batch receipt for idempotent replay.
3. Upsert message records while preserving newer revisions and tombstones.
4. Apply applicable mutation fields and pin membership, ordered by their event cursor.
5. Preserve existing history ranges; realtime records do not certify intervening history coverage.
6. Store local-applied progress, mutation ordering state, cache revision and the batch receipt.
7. Recheck lifetime before committing.

The callback acknowledges only after the transaction has returned successfully. If the transaction commits but the acknowledgement is lost or obsolete, replay remains safe. An identical batch ID is a no-op. A new stream replaying the same events converges through composite message identity, revision/tombstone checks and per-mutation event ordering.

A token is invalidated on stream reset, listener replacement and close. The SDK additionally checks its generation and active account/session before accepting an acknowledgement. Hosts check their own account, conversation selection, generation and client identity. A transaction that completes just before revocation remains scoped to its original account/room; its late acknowledgement is ignored, and existing revocation cleanup/tombstones reject subsequent writes.

## Cursor ownership and semantics

| State | Owner | Meaning |
|---|---|---|
| Received event progress | SDK `receivedCursor` | Event/response observed in memory; no persistence claim |
| Observed canonical cursor | SDK `observedCanonicalCursor` | Canonical message received; separate from event/recovery progress |
| Volatile recovery cursor | SDK `cursor` / Android `lastCursor` | Advances only after acknowledgement when the hook is installed |
| Durable canonical cursor | SQLite existing durable-message checkpoint | Explicit cursor of an accepted persisted canonical record |
| Locally applied batch progress | SQLite local-applied cursor, stream/generation/batch ID and request cursor | Records/invalidation work committed locally; not a loss-free server boundary |
| Locally applied change sequence | SQLite local-applied change sequence and mutation ledger | Received shared events applied locally, without certifying omitted events |
| Verified server boundaries | Existing message-sync and change-event boundary fields | Remain null/unknown |

On room opening, hosts restore the locally applied cursor as a recovery **replay hint**. The SDK chooses the lower of that hint and the join response's candidate for the existing HTTP recovery path. It does not use the hint as a Firebase `afterCursor`, raise progress to a cached maximum, or skip the initial latest-30 Firebase snapshot. Cursor expiry still invokes the established bounded reconciliation path.

## Direct messages and request suppression

Direct canonical messages remain immediately available to UI/send receipt handling. They are separately submitted for SQLite persistence. Only a successful commit adds their ID/canonical creation cursor to the durable suppression set.

A matching shared-created event waits while direct persistence is in flight. Once the required canonical record is committed and its creation cursor matches the event, the SDK submits a local shared-event batch. It advances that sequence only after the second acknowledgement, without issuing another body-fetching sync request.

Ordinary committed direct messages do not themselves schedule one new Laravel sync request per message in the integrated path. Existing startup/reconnect recovery and existing non-message reconciliation remain. Callers without the hook retain their previous behavior.

## Mutations and metadata

- Created messages: persist canonical records; a created event without a durable canonical record fails application instead of advancing progress.
- Reactions: fetch the supported single-message read endpoint, then merge reaction fields into the newest cached body. This updates cached messages outside the visible latest window.
- Pins: fetch the supported pin snapshot and persist pin metadata with batch progress. Snapshot ordering is room-wide, including events targeting different messages, so a delayed older pin event cannot replace newer membership.
- Legacy HTTP snapshots omit canonical revisions. Their reaction/invitation fields are merged into the current record rather than overwriting a newer body or resurrecting a tombstone. Canonical legacy tombstones without revision fields update the tombstone state using their ordered event; later nondeleted snapshots cannot resurrect them. Partial direct records that omit normalized reaction fields retain previously committed reaction state.
- Invitation/watch-card changes use their supported canonical record fields. Other room metadata invalidations are recorded in the batch journal and mark metadata dirty; existing authorization/metadata refresh paths still reconcile them. A journalled invalidation is not represented as a fully hydrated server room snapshot.
- Supported tombstones require a canonical deleted record. No deletion endpoint was added or claimed.
- Access-denied application follows existing room cleanup policy, marks the room removed, and rejects late batches. Account-level unread metadata and shared lease ownership stay in their established paths.

After a reaction/pin transaction, the integrated host presents the committed database state. It avoids re-fetching the same mutation through the old UI notification callback. Older nonvisible records remain cached rather than being appended to the visible transcript merely because a reaction changed.

## Failure and retry behavior

The SDK retries the same batch at most three times, with one- and two-second delays between failed applications. Recovery progress stays unchanged until success. Retry exhaustion retains the failed batch in the stream, stops that stream's persistence-driven drain, and emits `persistence_failed`; the hosts display a storage error asking the user to reopen the room. It does not create a hot API loop.

Stream reset clears volatile delivery/suppression sets in integrated mode, allowing safe redelivery. Committed receipts/checkpoints survive restart; uncommitted work does not. Reopening/reconnecting replays from supported local progress and retains bounded reconciliation. When server retention/publication coverage is unknown, this cannot promise recovery of every missing historical server mutation. A persistence error is reported explicitly rather than silently acknowledged.

Batch receipts currently accumulate in cache metadata. No automatic transcript or receipt deletion policy was introduced; journal compaction remains future storage work.

## Tests and measured requests

New SDK tests:

- Android `ChatDurableAcknowledgementTest`: initial batch held before acknowledgement, direct message persistence held while its shared event arrives, separate shared-batch acknowledgement, bounded failed applications, received-vs-recovery progress, and obsolete acknowledgement after close.
- iOS additions in `ChatClientTests`: equivalent shared/direct gating and failure limits, plus late acknowledgement after account/room lifetime invalidation.

New real temporary SQLite checks:

- Android `ChatSyncBatchTest` and iOS `ChatDurableBatchChecks`: failed transaction without local progress, commit followed by lost acknowledgement, close/reopen replay, duplicate convergence, sparse/global cursor gaps, delayed older mutations, older-message reaction/pin changes, concurrent pagination/realtime writes, tombstone preservation, account partitioning, revocation, and verified coverage staying unknown.
- Existing asynchronous checks exercise suspended work during logout/account changes and room switching. Existing SDK feature-gate/legacy fallback and offline metadata-only unread tests remain in the executed suites.

Measured with existing scripted SDK transports:

| Scenario | Android | iOS |
|---|---:|---:|
| Initial recovery sync requests | 1 | 1 |
| Additional sync requests while direct persistence is held and its shared event arrives | 0 | 0 |
| Additional sync requests after direct and shared batch commit acknowledgements | 0 | 0 |
| Failed initial batch: persistence attempts | 3 | 3 |
| Failed initial batch: sync requests | 1 | 1 |

The message-listener fixture asserts limit 30 and no `afterCursor`. No Firebase query-boundary optimization was performed. Actual network bytes, production bandwidth, physical-device traffic and a real Firebase Emulator run were not measured. The request counts above are test-transport observations.

## Executed validation

Actual validation:

- `./gradlew :app:testDebugUnitTest :zoanalytics:testDebugUnitTest --offline --rerun-tasks` — fresh run passed with all 60 tasks executed. Subsequent runs after the final host fixes also passed; final command `./gradlew :app:testDebugUnitTest :zoanalytics:testDebugUnitTest --offline` executed the changed app tests. Final XML totals: **131 app tests, 0 failures; 38 SDK tests, 0 failures**. The SDK task also executed freshly after its final source changes.
- From `Library/ios`: `CLANG_MODULE_CACHE_PATH=/private/tmp/zostream-swift-modules swift test --disable-sandbox --scratch-path /private/tmp/zostream-local-db-ios-build --cache-path /private/tmp/zostream-local-db-ios-cache` — **30 tests, 0 failures** (21 chat, 9 playback).
- `CLANG_MODULE_CACHE_PATH=/private/tmp/zostream-swift-modules python3 Tests/run_chat_offline_cache_checks.py` — **passed** after final host changes. Output confirms durable sync batch SQLite checks, durable checkpoint checks, async SQLite checks and existing offline cache checks.
- `git diff --check` — **passed** in API/SDK/report, Android and iOS repositories.

Test environments: macOS Swift harness with the real application store/model and temporary SQLite files; Android Robolectric SQLite tests; existing SDK test transports. No deployment, commit, push, feature-gate change, live Firebase change, Windows work or publication-safety redesign was performed.

## Can incremental Firebase queries safely be introduced?

**No.** The acknowledgement contract establishes durable local application, not complete server publication/event coverage. Verified server synchronization boundaries remain unknown, and the initial latest-30 listener plus bounded recovery are retained. Further evidence of complete server coverage is required before any local checkpoint may suppress required listener bodies.
