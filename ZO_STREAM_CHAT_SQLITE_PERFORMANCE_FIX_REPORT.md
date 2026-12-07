# Zo Stream Chat — SQLite Performance Fix Report

Implemented and measured 2026-12-05. Actual Android and iOS production stores were changed. Existing message data, JSON sources and receipts are preserved. No deployment, commit, push, Firebase data/rules/publication changes, listener boundary changes, Laravel/Windows contracts, feature gates, automatic deletion, retention or expiry changes were made.

## Production changes

Android `ZoStreamNew/app/src/main/java/com/buannel/studio/pvt/ltd/zostream/chat/ChatDiskStore.kt`:

- `Helper.onCreate/onUpgrade`, `createPerformanceSchema`: schema version 3, materialized `sort_key`, ordinary composite sort index, indexed mutation ledger. `onUpgrade` backfills `COALESCE(message_num,server_cursor)` in SQLiteOpenHelper’s transaction; messages are not recreated or reimported.
- `rows` / `upsert`: latest-window ordering uses `sort_key` and explicit binary `message_id` tie ordering. Numeric IDs retain precedence over canonical cursor; nonnumeric/overflow IDs use the existing server cursor fallback. `server_cursor` itself is unchanged.
- `checkpoint`, `storeCheckpoint`, `writeCheckpoint`, `commit`, `onIo`: one transaction-scoped checkpoint value and one final encoding/write per changed room, discarded on failure and after the executor call. Validation runs after flushing immediately before marking the transaction successful.
- `migrateMutationLedgers`, `mutationCursor`, `storeMutation`, `applySyncBatch`: normalize logical mutation identity/cursor rows and access only the applicable key. Preserve room-wide `pins:room`, per-message ordering, stale revisions, tombstones and atomic receipts/progress.
- `canonical`, `batchDigest`, `applySyncBatch`: SHA-256 content fingerprints and compact v2 receipts.
- `Helper.migrateLegacy/onOpen`, `legacyMetadata`, `jsonValue`, `withoutMessages`: two-pass streaming JSON import with room metadata retained in pass one and one message decoded at a time in pass two. Room ID metadata may follow its messages. Source size/mtime is checked across passes; completion marker and data commit together. A malformed source remains retryable on reopening.

iOS `Zo Stream apple thar/Zo Stream/Zo Stream/Pages/ChatDiskStore.swift`:

- `SQLiteDB.init`: schema version 3 and transactional extraction of embedded `appliedMutations`.
- `SQLiteDB.transaction`, `checkpoint`, `storeCheckpoint`: transaction-local checkpoint aggregation and one final write per changed room; clear on rollback/commit and validate lifetime again after the flush. Actor/connection ownership and off-main assertions remain.
- `mutationCursor`, `applySyncBatch`: indexed mutation rows instead of reconstructing the historical dictionary. The ledger stores canonical decimal UInt64 cursors as TEXT to avoid signed SQLite INTEGER overflow; comparisons use Swift UInt64.
- `ReceiptContent`, `CompactReceipt`, `receiptDigest`, `canonicalEvents`, `applySyncBatch`: compact receipts and content conflict checks.
- `migrateIfNeeded`, `legacyMetadata`: eliminate the simultaneous fully decoded transcript collection; import each raw JSON row inside an autorelease pool. Retain the raw JSON tree, preserve malformed-row skipping, alias merge precedence, deleted-ID union, canonical metadata and original files. A full streaming Swift JSON parser was not introduced.

No UI caller/API or SDK acknowledgement contract was changed. The existing async APIs still return only after successful SQLite completion. Android’s dedicated executor and iOS’s actor continue serializing writes.

## Schema, migration and compatibility

Android index: `chat_messages_room_sort(account,room_key,sort_key DESC,message_id DESC)`. No expression/generated-column/window-function/modern UPSERT dependency is introduced. The old `ORDER BY COALESCE(...)` specified no ordering for equal keys. The primary sort semantics are unchanged; the new explicit BINARY message-ID tie breaker makes equal-key selection deterministic, including across replacement/reopening. An incidental old tie order was not a defined SQL guarantee and can change on upgrade. Tests cover numeric IDs with unrelated canonical cursors, nonnumeric IDs, leading-zero numeric IDs, negative IDs, Long.MAX_VALUE fallback and equal-key stability.

Both ledgers use primary key `(account,room_key,mutation_key)`. Android stores Long cursors as INTEGER; iOS uses decimal UInt64 TEXT. Migration copies all entries, keeps the greater cursor when a normalized row already exists, then removes the embedded dictionary in the same schema transaction. No ordering entry expires or is deleted. Existing cached ranges, read outboxes, message revisions, tombstones, metadata, receipts and synchronization coverage fields survive. Bad ordering evidence aborts the upgrade; the iOS regression verifies version/data rollback and successful repair/reopen.

New receipt values contain version, SHA-256 digest, committed result and request/candidate progress. Digest input includes account/room/storage key, stream/generation, source, request/candidate, event records, original messages, effective mutation records and pins. Full bodies are hashed but not retained in receipt values; committed message results and mutation cursors remain in their own tables. A reused new batch ID with different content throws before changes/acknowledgement; identical replay does not bump cache revision. New UUIDs on later streams continue converging through existing revision/ordering rules.

Legacy receipts stay byte-for-byte intact. Their recorded events (plus Android’s recorded source/request/candidate) are checked on replay. A separate `sync_digest` metadata row binds the first compatible replay’s full content and rejects subsequent conflicts. **Historical receipts did not retain every digest input:** their first compatible replay cannot retroactively authenticate omitted bodies/progress. This compatibility limit is explicit; strong full-content conflict detection applies immediately to every newly written compact receipt. No historical receipt body is automatically removed.

## Test and benchmark environment

macOS 27.2.1 arm64, Swift 6.4.2 DEBUG, OpenJDK 17.0.19, Gradle 8.13, Robolectric API 28. Same host/software family and synthetic text/sender/timestamp/revision/reaction/reply payloads as the December 4 baseline. Databases use disposable host temporary files. Ordinary queries use 25 repetitions, writes 15, and migrations three independent sources. Compact body-bearing receipts use seven new batches per event count. p95 uses nearest rank; for 15 samples p95=max. Host/JIT/GC/cache contention is not controlled, and before/after runs are not simultaneous. No physical-device or new Simulator performance claim is made.

Baseline JSON remains in `benchmarks/chat_database/*-results.json`; new evidence is under `benchmarks/chat_database/after-fixes/`. Existing primary runners now inspect normalized ledger storage, test 1/100/1000/10000 invalidation identities and time 1/30/100-row transactions at each level. A pre-existing reaction key makes total row counts 2/101/1001/10001. Both platforms use the same cardinalities in the new run. All five transcript scales are present in the raw artifacts. The primary iOS reaction benchmark now uses distinct newer cursors; the old primary series mostly measured same-cursor replay, so those reaction timings are not treated as comparable update measurements.

## Before/after indexed plans

android latest-30 at 100,000 messages:
```text
Before: SEARCH TABLE chat_messages USING INDEX chat_messages_room_server_cursor (account=? AND room_key=?); USE TEMP B-TREE FOR ORDER BY
After:  SEARCH TABLE chat_messages USING INDEX chat_messages_room_sort (account=? AND room_key=?)
```

ios latest-30 at 100,000 messages:
```text
Before: SEARCH chat_messages USING INDEX chat_messages_page (account=? AND room_key=?)
After:  SEARCH chat_messages USING INDEX chat_messages_page (account=? AND room_key=?)
```

The new Android plan uses the sort index and has no temporary ordering B-tree. Older pagination continues using the existing numeric room/cursor index; Firebase’s latest-30 listener and absence of afterCursor are unchanged.

## Latest-30 and older-30 latency

All latency cells are **median / p95 / maximum milliseconds**.

android:

| Messages | Latest before | Latest after | Older before | Older after |
| --- | --- | --- | --- | --- |
| 100 | 6.589 / 10.613 / 11.633 | 3.349 / 4.448 / 5.445 | 7.082 / 11.594 / 13.226 | 2.901 / 6.278 / 9.240 |
| 1000 | 1.961 / 2.801 / 3.006 | 1.922 / 4.032 / 9.127 | 1.650 / 3.249 / 103.297 | 1.745 / 2.393 / 20.771 |
| 10000 | 7.393 / 12.303 / 132.654 | 1.031 / 1.139 / 1.171 | 1.125 / 5.486 / 6.422 | 1.006 / 1.253 / 1.337 |
| 50000 | 21.336 / 29.855 / 30.054 | 1.347 / 8.524 / 9.313 | 1.040 / 1.288 / 1.355 | 2.304 / 4.890 / 5.370 |
| 100000 | 40.380 / 40.665 / 40.692 | 2.041 / 3.241 / 3.709 | 1.089 / 1.383 / 15.851 | 1.689 / 2.457 / 2.543 |

ios:

| Messages | Latest before | Latest after | Older before | Older after |
| --- | --- | --- | --- | --- |
| 100 | 0.418 / 0.461 / 0.511 | 0.413 / 0.475 / 0.516 | 0.469 / 0.516 / 0.547 | 0.458 / 0.483 / 0.521 |
| 1000 | 0.404 / 0.439 / 0.476 | 0.416 / 0.477 / 0.481 | 0.448 / 0.471 / 0.474 | 0.462 / 0.526 / 0.544 |
| 10000 | 0.474 / 0.600 / 0.606 | 0.466 / 0.857 / 0.932 | 0.536 / 0.772 / 0.976 | 0.660 / 1.112 / 1.401 |
| 50000 | 0.436 / 0.520 / 0.552 | 0.474 / 0.639 / 0.811 | 0.499 / 0.529 / 0.612 | 0.787 / 1.305 / 1.860 |
| 100000 | 1.086 / 3.617 / 17.900 | 0.405 / 0.462 / 0.592 | 0.516 / 1.121 / 4.135 | 0.447 / 0.482 / 1.062 |

## Transaction and mutation-ledger scaling

android ordinary transactions at all transcript scales:

| Messages | 1 row before → after median ms | 30 rows before → after median ms | 100 rows before | 100 rows after |
| --- | --- | --- | --- | --- |
| 100 | 0.777 → 0.878 | 5.620 → 4.834 | 11.854 / 16.135 / 16.135 | 9.205 / 16.007 / 16.007 |
| 1000 | 0.204 → 0.202 | 1.477 → 1.395 | 4.595 / 10.259 / 10.259 | 4.429 / 10.861 / 10.861 |
| 10000 | 0.180 → 0.183 | 1.385 → 1.082 | 4.152 / 4.357 / 4.357 | 3.173 / 3.283 / 3.283 |
| 50000 | 0.194 → 0.170 | 1.340 → 1.163 | 4.288 / 26.204 / 26.204 | 3.349 / 4.035 / 4.035 |
| 100000 | 0.179 → 0.162 | 1.380 → 1.018 | 4.184 / 4.442 / 4.442 | 3.205 / 3.315 / 3.315 |

android at 100,000 transcript messages; changing records after ledger growth:

| Ledger entries | 1-message transaction | 30-message transaction | 100-message transaction | Checkpoint payload bytes |
| --- | --- | --- | --- | --- |
| 2 | 0.192 / 0.508 / 0.508 | 1.002 / 1.252 / 1.252 | 3.127 / 3.879 / 3.879 | 1748 |
| 101 | 0.153 / 0.316 / 0.316 | 1.007 / 1.096 / 1.096 | 3.095 / 3.429 / 3.429 | 1747 |
| 1001 | 0.175 / 0.392 / 0.392 | 1.013 / 1.093 / 1.093 | 3.120 / 3.697 / 3.697 | 1747 |
| 10001 | 0.171 / 0.435 / 0.435 | 1.136 / 2.039 / 2.039 | 3.431 / 4.065 / 4.065 | 1747 |

ios ordinary transactions at all transcript scales:

| Messages | 1 row before → after median ms | 30 rows before → after median ms | 100 rows before | 100 rows after |
| --- | --- | --- | --- | --- |
| 100 | 0.525 → 0.413 | 7.299 → 6.452 | 22.361 / 28.373 / 28.373 | 20.223 / 24.454 / 24.454 |
| 1000 | 0.414 → 0.417 | 6.823 → 6.555 | 22.252 / 27.292 / 27.292 | 20.580 / 25.113 / 25.113 |
| 10000 | 0.673 → 0.471 | 9.223 → 7.554 | 26.546 / 56.042 / 56.042 | 22.318 / 29.872 / 29.872 |
| 50000 | 0.431 → 0.668 | 7.414 → 7.437 | 22.464 / 23.667 / 23.667 | 26.243 / 30.882 / 30.882 |
| 100000 | 0.414 → 0.398 | 8.070 → 6.247 | 25.379 / 29.979 / 29.979 | 20.223 / 22.058 / 22.058 |

ios at 100,000 transcript messages; changing records after ledger growth:

| Ledger entries | 1-message transaction | 30-message transaction | 100-message transaction | Checkpoint payload bytes |
| --- | --- | --- | --- | --- |
| 2 | 0.397 / 0.657 / 0.657 | 6.510 / 6.798 / 6.798 | 20.117 / 24.797 / 24.797 | 1110 |
| 101 | 0.371 / 0.590 / 0.590 | 6.224 / 10.136 / 10.136 | 19.943 / 23.535 / 23.535 | 1110 |
| 1001 | 0.370 / 0.478 / 0.478 | 6.212 / 10.262 / 10.262 | 20.333 / 24.634 / 24.634 | 1110 |
| 10001 | 0.376 / 0.737 / 0.737 | 6.240 / 11.245 / 11.245 | 20.226 / 25.349 / 25.349 | 1110 |

android independent 1,000-message room at exact ledger cardinalities (15 samples per write size):

| Ledger entries | 1-message transaction | 30-message transaction | 100-message transaction |
| --- | --- | --- | --- |
| 0 | 0.956 / 5.361 / 5.361 | 5.299 / 27.328 / 27.328 | 10.144 / 15.910 / 15.910 |
| 1 | 0.537 / 0.948 / 0.948 | 3.232 / 3.806 / 3.806 | 8.414 / 14.617 / 14.617 |
| 100 | 0.437 / 0.707 / 0.707 | 2.613 / 2.768 / 2.768 | 7.575 / 13.426 / 13.426 |
| 1000 | 0.363 / 0.634 / 0.634 | 2.168 / 2.236 / 2.236 | 6.388 / 11.747 / 11.747 |
| 10000 | 0.380 / 1.123 / 1.123 | 1.837 / 2.022 / 2.022 | 5.496 / 8.465 / 8.465 |

ios independent 1,000-message room at exact ledger cardinalities (15 samples per write size):

| Ledger entries | 1-message transaction | 30-message transaction | 100-message transaction |
| --- | --- | --- | --- |
| 0 | 0.427 / 0.589 / 0.589 | 6.174 / 12.013 / 12.013 | 19.705 / 20.311 / 20.311 |
| 1 | 0.382 / 4.148 / 4.148 | 6.124 / 6.247 / 6.247 | 19.608 / 23.166 / 23.166 |
| 100 | 0.370 / 0.443 / 0.443 | 6.033 / 12.289 / 12.289 | 19.510 / 22.475 / 22.475 |
| 1000 | 0.355 / 0.437 / 0.437 | 6.259 / 6.721 / 6.721 | 20.555 / 23.525 / 23.525 |
| 10000 | 0.381 / 1.224 / 1.224 | 6.091 / 6.400 / 6.400 | 20.322 / 23.068 / 23.068 |

Old Android 100-message post-ledger latency (1,001 entries): 235.687 / 282.874 / 282.874 ms (five repetitions). Old iOS supplemental latency (2,001 entries): 272.377 / 288.716 / 288.716 ms. New scaling uses 15 repetitions at every level, and the iOS old/new ledger cardinalities differ; these are not controlled same-cardinality A/B speedup estimates. Nevertheless, the new cost remains near the same 1/30/100-record baseline across 2–10,001 historical mutation rows. SQL work is bounded checkpoint aggregation plus indexed lookups/writes for touched mutations, rather than records × full ledger JSON.

## Compact receipt storage

android; stored receipt **value** bytes (excluding key/B-tree overhead):

| Body-bearing events | Old bytes / receipt | New bytes / receipt | New batch latency (7 samples) | Value-byte reduction |
| --- | --- | --- | --- | --- |
| 1 | 888 | 129.0 | 0.263 / 0.663 / 0.663 | 85.47% |
| 100 | 83879 | 129.0 | 9.539 / 11.267 / 11.267 | 99.85% |
| 1000 | 845124 | 129.0 | 93.547 / 103.033 / 103.033 | 99.98% |

ios; stored receipt **value** bytes (excluding key/B-tree overhead):

| Body-bearing events | Old bytes / receipt | New bytes / receipt | New batch latency (7 samples) | Value-byte reduction |
| --- | --- | --- | --- | --- |
| 1 | 1112 | 132.0 | 0.525 / 0.816 / 0.816 | 88.13% |
| 100 | 111764 | 132.0 | 25.560 / 31.804 / 31.804 | 99.88% |
| 1000 | 1126760 | 132.0 | 296.332 / 438.371 / 438.371 | 99.99% |

The event count still affects message/mutation application and digest CPU/memory; compact receipts remove persistent body duplication, not the work of validating/committing those events. Existing large receipts remain untouched.

## Storage and migration

android:

| Messages | Old DB+WAL+SHM MiB | New DB+WAL+SHM MiB | New ledger key+cursor bytes at maximum level | JSON migration before | JSON migration after |
| --- | --- | --- | --- | --- | --- |
| 100 | 0.28 | 0.31 | 338912 | 10.099 / 11.933 / 11.933 | 17.331 / 43.479 / 43.479 |
| 1000 | 2.75 | 3.02 | 338912 | 56.762 / 58.870 / 58.870 | 56.526 / 74.568 / 74.568 |
| 10000 | 14.84 | 16.45 | 338912 | 591.741 / 651.715 / 651.715 | 432.611 / 488.535 / 488.535 |
| 50000 | 68.25 | 75.90 | 338912 | 3419.522 / 3439.601 / 3439.601 | 2251.848 / 2338.807 / 2338.807 |
| 100000 | 135.43 | 151.07 | 338912 | 6600.353 / 6693.908 / 6693.908 | 4459.847 / 5334.325 / 5334.325 |

ios:

| Messages | Old DB+WAL+SHM MiB | New DB+WAL+SHM MiB | New ledger key+cursor bytes at maximum level | JSON migration before | JSON migration after |
| --- | --- | --- | --- | --- | --- |
| 100 | 0.26 | 0.27 | 338912 | 32.761 / 57.174 / 57.174 | 30.354 / 31.089 / 31.089 |
| 1000 | 1.33 | 1.34 | 338912 | 307.186 / 310.569 / 310.569 | 234.869 / 279.005 / 279.005 |
| 10000 | 16.53 | 16.53 | 338912 | 2430.546 / 2707.386 / 2707.386 | 3455.317 / 3693.635 / 3693.635 |
| 50000 | 60.15 | 60.16 | 338912 | 12747.171 / 15395.376 / 15395.376 | 24188.593 / 36596.294 / 36596.294 |
| 100000 | 120.88 | 120.88 | 338912 | 35169.980 / 70304.764 / 70304.764 | 23515.723 / 25341.030 / 25341.030 |

DB/WAL/SHM measurements are taken with connections open; WAL auto-checkpoint timing and free pages affect physical sizes. Android’s extra sort index/column costs storage. Ledger key+cursor bytes exclude PK/account/room/index/page overhead, so they are not a per-table physical allocation claim. Raw files expose DB/WAL/SHM separately and every latency’s repetition count.

## Importer-only memory safeguards and measurements

android:
```json
{
  "environment": "Robolectric actual importer; Python generated fixture in separate process; RSS sampled ~20ms plus ps cost; heap samples include garbage",
  "source_bytes": 79326968,
  "baseline_used_heap_bytes": 78144520,
  "sampled_peak_heap_bytes": 331604616,
  "baseline_process_rss_bytes": 289964032,
  "sampled_peak_process_rss_bytes": 496844800,
  "import_and_latest30_ms": 5339.473375,
  "source_retained": true
}
```

ios:
```json
{
  "baseline_process_peak_rss_bytes": 10403840,
  "environment": "macOS DEBUG actual actor importer; fixture generated in separate Python process; no message list constructed here",
  "import_and_latest30_ms": 23487.96583333342,
  "increase_in_process_high_water_bytes": 158597120,
  "post_import_process_peak_rss_bytes": 169000960,
  "source_bytes": 79326967,
  "source_retained": true
}
```

A separate Python process writes the 100,000-message, ~79 MB source incrementally. The application test process copies bytes into its disposable account snapshot without constructing a message list; only then does it warm the store, take a baseline and import. Android samples used heap and host process RSS (~20 ms plus ps overhead); heap includes unreclaimed garbage. Swift uses process RSS high-water counters (not live allocations). These isolated importer runs are single memory observations; repeated migration latency distributions are in the primary tables. There is no directly comparable importer-only measurement for the original pre-fix code, so the original combined fixture-generation peaks are **not** used to claim a memory reduction percentage. The Swift importer still retains the raw JSON tree; message-size/metadata limits and device memory pressure require further profiling. Android’s two passes trade additional sequential JSON I/O for bounded transcript decoding.

## Regression evidence

- android_app: 140 tests, 0 failures, 0 errors, 4 skipped
- android_sdk: 38 tests, 0 failures, 0 errors, 0 skipped
- ios_sdk: 30 tests, 0 failures
- ios_offline_harness: 5 groups, True passed
- android_fresh_build: 60 tasks_executed, True passed

Executed fresh Android command: `./gradlew :app:testDebugUnitTest :zoanalytics:testDebugUnitTest --offline --rerun-tasks`; all 60 tasks executed. App test counts include the opt-in benchmark fixtures skipped in ordinary regression mode; each relevant fixture also ran explicitly with its environment enabled. iOS SDK: `swift test --disable-sandbox --scratch-path /private/tmp/zostream-local-db-ios-build --cache-path /private/tmp/zostream-local-db-ios-cache`; 30 tests passed. iOS app: `python3 Tests/run_chat_offline_cache_checks.py`; all five groups passed.

New Android `ChatSQLitePerformanceFixTest` and iOS `ChatSQLitePerformanceFixChecks` use actual temporary SQLite files. They cover v2→v3 upgrade, ledger cursor/identity migration, preserved messages and byte-identical legacy receipts, malformed-source repair, late room metadata, mixed Android IDs and indexed plans, delayed reactions/pins, conflicting new and legacy batch reuse, failed transaction rollback, lost acknowledgement replay, close/reopen and off-main execution. Swift additionally tests failed ledger migration rollback/repair and malformed canonical alias rows retaining valid legacy rows. Existing real-store checks cover latest/older windows, duplicate/stale revisions, sticky tombstones, account/room switching, revocation, concurrent realtime/page writes, cancellation and metadata-only unread startup. SDK transport tests continue covering acknowledgement gating and bounded recovery.

## Reproduction

```sh
# Same production-store benchmarks; preserve old baseline outputs.
export CLANG_MODULE_CACHE_PATH=/private/tmp/zostream-swift-modules
export ZO_BENCH_OUTPUT_DIR="$PWD/benchmarks/chat_database/after-fixes"
python3 benchmarks/chat_database/run_ios.py
# In ZoStreamNew, with absolute repository paths:
ZO_CHAT_BENCHMARK=1 ZO_CHAT_BENCHMARK_OUTPUT=/absolute/api/benchmarks/chat_database/after-fixes/android-results.json ./gradlew -I /absolute/api/benchmarks/chat_database/android.init.gradle :app:testDebugUnitTest --tests ChatDatabaseBenchmarkTest --offline --rerun
# Construct memory fixtures outside the application test process.
python3 benchmarks/chat_database/generate_migration_fixture.py /private/tmp/zo-isolated-migration 100000
ZO_MIGRATION_SOURCE=/private/tmp/zo-isolated-migration/ios-migration.json ZO_BENCH_SOURCE=MigrationBench.swift python3 benchmarks/chat_database/run_ios.py
# In ZoStreamNew, opt into ChatSQLiteMigrationMemoryTest with ZO_MIGRATION_SOURCE
# and ZO_MIGRATION_OUTPUT, and the same benchmark heap init script.
python3 benchmarks/chat_database/render_performance_fix_report.py
```

## Limits and remaining work

No new physical-device, Simulator, release-build frame timing, network-byte or production Firebase measurement is claimed. The old report’s Simulator numbers remain baseline-only. Concurrent host workloads, JIT and GC affect tails; 15 samples give limited p95 confidence. Large existing-schema upgrade latency is functionally verified but not independently profiled at every history size. Existing logical ID collisions have an explicitly defined tie order now; no guarantee is made about the prior unspecified incidental order. Legacy first replay has the historical fingerprint limitation described above. Compact digests intentionally reject reused identities with changed fetched mutation records; existing bounded persistence-failure/reopen handling remains in place. No retention or deletion policy was added.
