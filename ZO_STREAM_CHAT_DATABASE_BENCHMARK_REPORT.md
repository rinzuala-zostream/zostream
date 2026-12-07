# Zo Stream Chat — SQLite Performance and Storage Benchmark

Measured 2026-12-04; report finalized 2026-12-05. Synthetic data only. Production behavior and source are preserved. No Firebase, backend, feature gate, listener boundary, deletion policy, deployment, commit or push changes.

## Environment and reproducibility

macOS 27.2.1 (26B131), arm64, 8 CPU cores, 8 GiB host RAM; Swift 6.4.2 DEBUG macOS executable using system SQLite and the real application `ChatDiskStore` actor, real extracted `ChatViewModel`/`ChatUnreadStore`, and the local ZoAnalytics SDK. Android uses OpenJDK 17.0.19, Gradle 8.13, Robolectric API 28, and the actual production store through its dedicated database executor. Android SQLite plans identify the Robolectric host SQLite engine; these are not Android hardware results. Both stores used real disposable on-disk databases, WAL and SHM files on host temporary/internal storage; this does not benchmark the external repository volume as database storage. No physical-device measurements were performed. `simctl list devices booted` succeeded outside the sandbox and showed no booted iOS simulator (installed runtime headings 26.0/26.5); the selected iPhone 17 Pro / iOS 26.5 simulator was subsequently booted for the additional simulator measurements below. Physical-device benchmarks remain outstanding.

Artifacts and scripts live in [`benchmarks/chat_database`](benchmarks/chat_database/). Android test sources are `ZoStreamNew/app/src/test/java/com/buannel/studio/pvt/ltd/zostream/chat/ChatDatabaseBenchmarkTest.kt` and `ChatRequestBenchmarkTest.kt`. No production source changes remain from this task. The request-count runner temporarily adds AtomicLong observers around existing Android transaction boundaries, builds the measurement binary, and restores the exact original bytes in `finally`; it refuses to overwrite concurrent edits. Swift transaction observers are injected only into a disposable copied source file. Primary timing runs use the unmodified store. Simulator runs compile the actual SDK/store/model sources with swiftc for arm64 iOS 18 Simulator and execute through simctl on iOS 26.5. Report JSON is staged in /private/tmp to avoid simulator external-volume access prompts, then copied into the workspace; the first external-volume output attempt was stopped and discarded after sampling showed it blocked in Foundation file opening, outside SQL.

```sh
# From this repository; override ZO_ANDROID_APP / ZO_IOS_APP if necessary.
benchmarks/chat_database/run_android.sh
python3 benchmarks/chat_database/run_android_requests.py
export CLANG_MODULE_CACHE_PATH=/private/tmp/zostream-swift-modules
python3 benchmarks/chat_database/run_ios.py
ZO_BENCH_SOURCE=ExtraBench.swift python3 benchmarks/chat_database/run_ios.py
ZO_BENCH_SOURCE=RequestBench.swift python3 benchmarks/chat_database/run_ios.py
ZO_BENCH_SOURCE=DirectBench.swift python3 benchmarks/chat_database/run_ios.py
ZO_IOS_SIMULATOR_UDID=<booted-device-udid> python3 benchmarks/chat_database/run_ios.py
ZO_IOS_SIMULATOR_UDID=<same-device-udid> ZO_BENCH_SOURCE=ExtraBench.swift python3 benchmarks/chat_database/run_ios.py
python3 benchmarks/chat_database/render_report.py
```

`ExtraBench` reopens the temporary database directory recorded by the preceding iOS run; run it once per fresh primary run for comparable ledger cardinalities. iOS benchmark databases and original JSON fixtures use temporary directories which may be cleared between sessions; Android files use the disposable Robolectric application sandbox. Android uses a benchmark-only 3 GiB heap; the initial default-heap run exhausted JVM heap constructing a 50k-message legacy JSON fixture. That failed run is not included in the latency tables.

## Method

Each scale gets a separate account/database. Messages contain approximately 300 bytes of text, 17 senders, display names, ISO timestamps, explicit cursors and revisions, two reactions, own reactions and quoted reply metadata. Imports use 1,000-message cache transactions. Payload decoding/creation is outside ordinary operation timings; JSON migration timings include database opening, import and the first latest-30 read, but exclude synthetic source construction. No production user data is used.

Queries, replay, read/outbox/unread and cached reopen use 25 repetitions; single/30/100-message writes and new durable batches use 15; close/reopen and pre-import initialization use 7; migration uses 3 independent full-size sources. Percentiles use nearest rank; median uses the upper middle sample. p95 equals max for 15 or fewer samples. The `initialization` series consists of one cold empty-account initialization plus six empty-store reopenings. Separate `cold_empty_initialization` series use seven independent empty accounts on Android and in the iOS supplement. The close/reopen series operates on populated stores. File caches were not evicted, and JIT/GC/host contention were not isolated. Latencies are elapsed suspend-call times, including dispatcher/actor scheduling.

Cached range lookup is measured as restoration of the checkpoint containing verified ranges; `older30` measures the complete production cached range validation and bounded query. `single_upsert` is the production one-message cache-page transaction including metadata/checkpoint work. Durable 100-message batches use new receipt IDs and canonical records with empty event arrays; separate body-bearing receipt experiments below cover event payload duplication. Replays reuse an identical batch ID. Android reaction tests use 15 strictly newer event cursors. The primary iOS reaction series includes one newer event followed by same-cursor new-receipt replays; the supplemental iOS `older_reaction_distinct_events` series measures 15 strictly newer events on retained databases with populated ledgers. Both are reported to distinguish mutation work from the idempotent path.

## Android / Robolectric latency

Cells are **median / p95 / max milliseconds**. Repeated measurements are summarized in the saved JSON artifacts; each summary includes its repetition count.

| Operation | 100 | 1,000 | 10,000 | 50,000 | 100,000 |
| --- | --- | --- | --- | --- | --- |
| initialization | 2.088 / 2252.694 / 2252.694 | 1.021 / 2.060 / 2.060 | 0.903 / 2.097 / 2.097 | 0.889 / 2.555 / 2.555 | 0.957 / 3.247 / 3.247 |
| cold_empty_initialization | 3.169 / 3.621 / 3.621 | 1.769 / 2.399 / 2.399 | 1.454 / 1.512 / 1.512 | 1.456 / 1.587 / 1.587 | 1.518 / 2.833 / 2.833 |
| latest30 | 6.589 / 10.613 / 11.633 | 1.961 / 2.801 / 3.006 | 7.393 / 12.303 / 132.654 | 21.336 / 29.855 / 30.054 | 40.380 / 40.665 / 40.692 |
| older30 | 7.082 / 11.594 / 13.226 | 1.650 / 3.249 / 103.297 | 1.125 / 5.486 / 6.422 | 1.040 / 1.288 / 1.355 | 1.089 / 1.383 / 15.851 |
| cached_range_checkpoint | 0.129 / 0.223 / 0.238 | 0.042 / 0.053 / 0.054 | 0.037 / 0.048 / 0.048 | 0.037 / 0.048 / 0.050 | 0.036 / 0.045 / 0.053 |
| single_upsert | 0.777 / 6.705 / 6.705 | 0.204 / 0.718 / 0.718 | 0.180 / 0.404 / 0.404 | 0.194 / 0.424 / 0.424 | 0.179 / 0.463 / 0.463 |
| transaction30 | 5.620 / 8.128 / 8.128 | 1.477 / 1.641 / 1.641 | 1.385 / 1.726 / 1.726 | 1.340 / 1.423 / 1.423 | 1.380 / 1.450 / 1.450 |
| transaction100 | 11.854 / 16.135 / 16.135 | 4.595 / 10.259 / 10.259 | 4.152 / 4.357 / 4.357 | 4.288 / 26.204 / 26.204 | 4.184 / 4.442 / 4.442 |
| durable_batch100 | 10.616 / 16.231 / 16.231 | 4.766 / 7.418 / 7.418 | 4.620 / 4.925 / 4.925 | 4.552 / 5.854 / 5.854 | 4.560 / 4.749 / 4.749 |
| duplicate_batch_replay | 0.192 / 0.231 / 0.256 | 0.062 / 0.084 / 0.108 | 0.065 / 0.084 / 0.096 | 0.071 / 0.119 / 0.132 | 0.064 / 0.072 / 0.098 |
| older_reaction_update | 0.582 / 1.938 / 1.938 | 0.246 / 1.772 / 1.772 | 0.297 / 0.545 / 0.545 | 0.276 / 1.774 / 1.774 | 0.225 / 0.467 / 0.467 |
| read_outbox_update | 0.152 / 0.190 / 1.688 | 0.056 / 0.196 / 0.215 | 0.062 / 0.092 / 0.218 | 0.067 / 0.101 / 0.269 | 0.060 / 0.071 / 0.207 |
| read_checkpoint | 0.248 / 0.350 / 0.460 | 0.100 / 0.119 / 0.146 | 0.107 / 0.150 / 0.177 | 0.104 / 0.152 / 0.164 | 0.104 / 0.148 / 0.162 |
| unread_restore | 0.117 / 0.193 / 0.286 | 0.042 / 0.047 / 0.051 | 0.047 / 0.064 / 0.070 | 0.047 / 0.058 / 0.067 | 0.046 / 0.068 / 0.112 |
| rapid_room_switch | 0.090 / 0.154 / 0.166 | 0.049 / 0.077 / 0.084 | 0.044 / 0.068 / 0.082 | 0.044 / 0.055 / 0.072 | 0.044 / 0.065 / 0.075 |
| room_reopen | 5.263 / 8.712 / 10.613 | 1.244 / 2.453 / 2.640 | 4.801 / 6.636 / 12.247 | 20.871 / 28.624 / 32.487 | 40.544 / 41.516 / 41.659 |
| account_switch | 1.735 / 12.460 / 12.460 | 1.556 / 4.164 / 4.164 | 4.656 / 9.236 / 9.236 | 20.872 / 29.719 / 29.719 | 40.380 / 47.587 / 47.587 |
| close_reopen | 4.120 / 8.294 / 8.294 | 3.399 / 8.033 / 8.033 | 5.574 / 12.495 / 12.495 | 22.054 / 42.962 / 42.962 | 42.229 / 77.161 / 77.161 |
| post_ledger_single_upsert | 9.010 / 15.292 / 15.292 | 5.134 / 6.693 / 6.693 | 3.595 / 4.316 / 4.316 | 3.601 / 4.264 / 4.264 | 3.571 / 5.652 / 5.652 |
| post_ledger_transaction100 | 389.213 / 704.995 / 704.995 | 186.153 / 347.063 / 347.063 | 136.586 / 374.669 / 374.669 | 138.759 / 531.071 / 531.071 | 235.687 / 282.874 / 282.874 |

### Storage and migration

| Messages | DB MiB | WAL MiB | SHM bytes | DB+WAL+SHM bytes/message | Checkpoint payload bytes | Retained JSON MiB/source | Import ms | Migration median / p95 / max ms |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| 100 | 0.08 | 0.17 | 32768 | 2959.8 | 310 | 0.07 | 47.6 | 10.099 / 11.933 / 11.933 |
| 1,000 | 1.38 | 1.35 | 32768 | 2887.8 | 315 | 0.75 | 54.4 | 56.762 / 58.870 / 58.870 |
| 10,000 | 13.34 | 1.48 | 32768 | 1556.6 | 323 | 7.52 | 438.5 | 591.741 / 651.715 / 651.715 |
| 50,000 | 66.70 | 1.51 | 32768 | 1431.2 | 324 | 37.80 | 2148.6 | 3419.522 / 3439.601 / 3439.601 |
| 100,000 | 133.88 | 1.52 | 32768 | 1420.1 | 329 | 75.65 | 4367.4 | 6600.353 / 6693.908 / 6693.908 |

Files are sampled after import while the production connection is open. WAL pages may contain most of a small database; DB-only bytes/message would understate allocated storage. Free pages and index/header overhead are included in physical sizes. Three retained migration sources/databases exist per size; the table gives one source, not their combined disk usage. Logical checkpoint/receipt bytes below exclude B-tree/index/overflow-page and free-page overhead. There is no defensible additive physical per-table allocation from file sizes alone.

| Messages | Process RSS high water MiB | Import heap sample high water MiB (Android) | Pagination before MiB | Pagination after MiB |
| --- | --- | --- | --- | --- |
| 100 | 303.98 | 92.92 | 100.35 | 83.65 |
| 1000 | 332.36 | 87.53 | 93.47 | 100.53 |
| 10000 | 862.70 | 289.36 | 121.97 | 128.91 |
| 50000 | 1430.56 | 642.06 | 619.30 | 625.30 |
| 100000 | 2158.67 | 1429.82 | 624.56 | 147.52 |

iOS uses `getrusage.ru_maxrss`: a cumulative process high water, including JSON fixture construction/migration, prior datasets, allocator retention and SQLite. Its pagination columns are **RSS high water** before/after, not current live pagination allocation. Android RSS is sampled using host `ps` roughly every 100 ms; short spikes can be missed. Android import/pagination columns use JVM used-heap samples, include unreclaimed garbage, and are not native/process memory. Simulator RSS covers only the benchmark process, excluding SpringBoard and simulator services. These numbers cannot establish application/device working-set requirements.

## iOS application store / macOS host latency

Cells are **median / p95 / max milliseconds**. Repeated measurements are summarized in the saved JSON artifacts; each summary includes its repetition count.

| Operation | 100 | 1,000 | 10,000 | 50,000 | 100,000 |
| --- | --- | --- | --- | --- | --- |
| account_switch | 5.815 / 8.278 / 8.278 | 6.023 / 8.562 / 8.562 | 6.203 / 9.540 / 9.540 | 5.792 / 10.242 / 10.242 | 6.028 / 13.746 / 13.746 |
| cached_range_checkpoint | 0.030 / 0.050 / 0.076 | 0.040 / 0.043 / 0.044 | 0.076 / 0.081 / 0.085 | 0.029 / 0.031 / 0.032 | 0.056 / 0.079 / 0.123 |
| close_reopen | 2.782 / 2.970 / 2.970 | 2.923 / 3.958 / 3.958 | 2.759 / 11.313 / 11.313 | 2.741 / 2.859 / 2.859 | 2.841 / 3.046 / 3.046 |
| duplicate_batch_replay | 0.055 / 0.058 / 0.075 | 0.060 / 0.101 / 0.116 | 0.046 / 0.066 / 0.076 | 0.056 / 0.062 / 0.079 | 0.055 / 0.065 / 0.078 |
| durable_batch100 | 22.441 / 23.312 / 23.312 | 23.748 / 52.859 / 52.859 | 26.298 / 29.622 / 29.622 | 23.060 / 27.093 / 27.093 | 25.424 / 29.781 / 29.781 |
| initialization | 1.921 / 6.711 / 6.711 | 3.293 / 4.925 / 4.925 | 2.540 / 3.994 / 3.994 | 2.574 / 4.044 / 4.044 | 2.672 / 5.434 / 5.434 |
| latest30 | 0.418 / 0.461 / 0.511 | 0.404 / 0.439 / 0.476 | 0.474 / 0.600 / 0.606 | 0.436 / 0.520 / 0.552 | 1.086 / 3.617 / 17.900 |
| older_reaction_update | 0.211 / 0.786 / 0.786 | 0.209 / 0.648 / 0.648 | 0.371 / 2.210 / 2.210 | 0.203 / 0.725 / 0.725 | 0.201 / 1.434 / 1.434 |
| older30 | 0.469 / 0.516 / 0.547 | 0.448 / 0.471 / 0.474 | 0.536 / 0.772 / 0.976 | 0.499 / 0.529 / 0.612 | 0.516 / 1.121 / 4.135 |
| room_reopen | 0.414 / 0.572 / 0.621 | 0.409 / 0.440 / 0.451 | 0.443 / 1.727 / 1.958 | 0.415 / 0.429 / 0.429 | 0.429 / 0.549 / 0.556 |
| single_upsert | 0.525 / 0.802 / 0.802 | 0.414 / 0.560 / 0.560 | 0.673 / 1.678 / 1.678 | 0.431 / 0.735 / 0.735 | 0.414 / 0.925 / 0.925 |
| transaction30 | 7.299 / 21.928 / 21.928 | 6.823 / 7.284 / 7.284 | 9.223 / 13.597 / 13.597 | 7.414 / 22.744 / 22.744 | 8.070 / 20.364 / 20.364 |
| transaction100 | 22.361 / 28.373 / 28.373 | 22.252 / 27.292 / 27.292 | 26.546 / 56.042 / 56.042 | 22.464 / 23.667 / 23.667 | 25.379 / 29.979 / 29.979 |
| unread_restore | 0.037 / 0.040 / 0.054 | 0.039 / 0.050 / 0.051 | 0.064 / 0.104 / 0.130 | 0.038 / 0.041 / 0.042 | 0.077 / 0.098 / 0.103 |

| Supplemental operation | 100 | 1000 | 10000 | 50000 | 100000 |
| --- | --- | --- | --- | --- | --- |
| cold_empty_initialization | 3.618 / 9.331 / 9.331 | 3.580 / 7.949 / 7.949 | 3.592 / 5.159 / 5.159 | 3.612 / 5.116 / 5.116 | 3.489 / 5.503 / 5.503 |
| older_reaction_distinct_events | 5.246 / 11.456 / 11.456 | 5.241 / 6.525 / 6.525 | 5.144 / 6.551 / 6.551 | 5.008 / 6.672 / 6.672 | 9.130 / 11.037 / 11.037 |

| Read checkpoint (persistUnread) | median / p95 / max ms |
| --- | --- |
| 100 | 1.612 / 2.058 / 14.465 |
| 1,000 | 1.419 / 1.502 / 11.355 |
| 10,000 | 1.432 / 1.505 / 15.040 |
| 50,000 | 1.367 / 1.419 / 19.301 |
| 100,000 | 2.586 / 2.755 / 9.686 |

The primary iOS `read_checkpoint` field in `ios-results.json` measures the read outbox. The supplemental table above measures the actual last-read/unread checkpoint transaction separately; it runs on retained databases after ledger growth, so it is not an identical metadata-cardinality comparison with the Android primary series.

### Storage and migration

| Messages | DB MiB | WAL MiB | SHM bytes | DB+WAL+SHM bytes/message | Checkpoint payload bytes | Retained JSON MiB/source | Import ms | Migration median / p95 / max ms |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| 100 | 0.08 | 0.15 | 32768 | 2712.8 | 225 | 0.07 | 40.3 | 32.761 / 57.174 / 57.174 |
| 1,000 | 0.08 | 1.22 | 32768 | 1391.9 | 230 | 0.75 | 242.1 | 307.186 / 310.569 / 310.569 |
| 10,000 | 11.97 | 4.53 | 32768 | 1732.9 | 238 | 7.52 | 3237.1 | 2430.546 / 2707.386 / 2707.386 |
| 50,000 | 58.55 | 1.57 | 32768 | 1261.5 | 239 | 37.80 | 12890.7 | 12747.171 / 15395.376 / 15395.376 |
| 100,000 | 119.22 | 1.63 | 32768 | 1267.5 | 244 | 75.65 | 27427.1 | 35169.980 / 70304.764 / 70304.764 |

Files are sampled after import while the production connection is open. WAL pages may contain most of a small database; DB-only bytes/message would understate allocated storage. Free pages and index/header overhead are included in physical sizes. Three retained migration sources/databases exist per size; the table gives one source, not their combined disk usage. Logical checkpoint/receipt bytes below exclude B-tree/index/overflow-page and free-page overhead. There is no defensible additive physical per-table allocation from file sizes alone.

| Messages | Process RSS high water MiB | Import heap sample high water MiB (Android) | Pagination before MiB | Pagination after MiB |
| --- | --- | --- | --- | --- |
| 100 | 17.38 | n/a | 13.92 | 13.97 |
| 1000 | 30.11 | n/a | 23.11 | 23.11 |
| 10000 | 162.66 | n/a | 30.16 | 30.16 |
| 50000 | 698.52 | n/a | 162.66 | 162.66 |
| 100000 | 1356.56 | n/a | 698.52 | 698.52 |

iOS uses `getrusage.ru_maxrss`: a cumulative process high water, including JSON fixture construction/migration, prior datasets, allocator retention and SQLite. Its pagination columns are **RSS high water** before/after, not current live pagination allocation. Android RSS is sampled using host `ps` roughly every 100 ms; short spikes can be missed. Android import/pagination columns use JVM used-heap samples, include unreclaimed garbage, and are not native/process memory. Simulator RSS covers only the benchmark process, excluding SpringBoard and simulator services. These numbers cannot establish application/device working-set requirements.

## iOS application store / iPhone 17 Pro iOS 26.5 Simulator latency

Cells are **median / p95 / max milliseconds**. Repeated measurements are summarized in the saved JSON artifacts; each summary includes its repetition count.

| Operation | 100 | 1,000 | 10,000 | 50,000 | 100,000 |
| --- | --- | --- | --- | --- | --- |
| account_switch | 6.560 / 8.653 / 8.653 | 6.476 / 9.543 / 9.543 | 6.839 / 8.902 / 8.902 | 4.606 / 8.210 / 8.210 | 6.678 / 9.873 / 9.873 |
| cached_range_checkpoint | 0.035 / 0.054 / 0.099 | 0.038 / 0.039 / 0.039 | 0.038 / 0.041 / 0.043 | 0.042 / 0.066 / 0.069 | 0.040 / 0.042 / 0.043 |
| close_reopen | 3.215 / 3.599 / 3.599 | 3.161 / 3.425 / 3.425 | 3.378 / 3.428 / 3.428 | 2.186 / 2.347 / 2.347 | 3.408 / 3.778 / 3.778 |
| duplicate_batch_replay | 0.049 / 0.059 / 0.065 | 0.049 / 0.060 / 0.066 | 0.049 / 0.062 / 0.067 | 0.048 / 0.049 / 0.062 | 0.049 / 0.062 / 0.065 |
| durable_batch100 | 15.971 / 16.269 / 16.269 | 16.873 / 20.576 / 20.576 | 16.762 / 21.185 / 21.185 | 17.294 / 19.227 / 19.227 | 16.745 / 22.070 / 22.070 |
| initialization | 3.259 / 5.518 / 5.518 | 2.871 / 3.297 / 3.297 | 2.822 / 3.360 / 3.360 | 1.999 / 9.669 / 9.669 | 2.236 / 6.997 / 6.997 |
| latest30 | 0.471 / 0.609 / 0.645 | 0.427 / 0.453 / 0.486 | 0.420 / 0.449 / 0.477 | 0.421 / 0.446 / 0.495 | 0.426 / 0.463 / 0.499 |
| older_reaction_update | 0.215 / 1.813 / 1.813 | 0.217 / 0.598 / 0.598 | 0.212 / 0.559 / 0.559 | 0.199 / 0.577 / 0.577 | 0.202 / 0.775 / 0.775 |
| older30 | 0.568 / 0.746 / 0.844 | 0.465 / 0.485 / 0.540 | 0.464 / 0.513 / 0.542 | 0.465 / 0.517 / 0.548 | 0.467 / 0.491 / 0.500 |
| room_reopen | 0.419 / 0.442 / 0.455 | 0.416 / 0.438 / 0.467 | 0.426 / 0.447 / 0.447 | 0.413 / 0.446 / 0.457 | 0.452 / 0.612 / 0.657 |
| single_upsert | 0.603 / 0.932 / 0.932 | 0.384 / 0.491 / 0.491 | 0.371 / 1.539 / 1.539 | 0.376 / 0.562 / 0.562 | 0.351 / 0.537 / 0.537 |
| transaction30 | 5.248 / 6.055 / 6.055 | 5.152 / 5.325 / 5.325 | 5.009 / 5.274 / 5.274 | 5.133 / 11.427 / 11.427 | 5.152 / 12.861 / 12.861 |
| transaction100 | 15.819 / 21.492 / 21.492 | 17.077 / 22.562 / 22.562 | 15.998 / 20.286 / 20.286 | 16.290 / 23.586 / 23.586 | 16.407 / 18.092 / 18.092 |
| unread_restore | 0.024 / 0.035 / 0.044 | 0.035 / 0.038 / 0.044 | 0.034 / 0.041 / 0.043 | 0.034 / 0.036 / 0.037 | 0.025 / 0.032 / 0.033 |

### Storage and migration

| Messages | DB MiB | WAL MiB | SHM bytes | DB+WAL+SHM bytes/message | Checkpoint payload bytes | Retained JSON MiB/source | Import ms | Migration median / p95 / max ms |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| 100 | 0.08 | 0.15 | 32768 | 2712.8 | 225 | 0.07 | 73.2 | 23.060 / 23.132 / 23.132 |
| 1,000 | 0.08 | 1.22 | 32768 | 1391.9 | 230 | 0.75 | 171.3 | 182.377 / 182.977 / 182.977 |
| 10,000 | 11.97 | 4.53 | 32768 | 1732.9 | 238 | 7.52 | 1889.6 | 1787.072 / 1892.314 / 1892.314 |
| 50,000 | 58.55 | 1.57 | 32768 | 1261.5 | 239 | 37.80 | 9318.3 | 9087.423 / 9132.442 / 9132.442 |
| 100,000 | 119.22 | 1.63 | 32768 | 1267.5 | 244 | 75.65 | 19153.8 | 19378.999 / 19504.861 / 19504.861 |

Files are sampled after import while the production connection is open. WAL pages may contain most of a small database; DB-only bytes/message would understate allocated storage. Free pages and index/header overhead are included in physical sizes. Three retained migration sources/databases exist per size; the table gives one source, not their combined disk usage. Logical checkpoint/receipt bytes below exclude B-tree/index/overflow-page and free-page overhead. There is no defensible additive physical per-table allocation from file sizes alone.

| Messages | Process RSS high water MiB | Import heap sample high water MiB (Android) | Pagination before MiB | Pagination after MiB |
| --- | --- | --- | --- | --- |
| 100 | 88.72 | n/a | 85.22 | 85.22 |
| 1000 | 102.61 | n/a | 95.00 | 95.00 |
| 10000 | 221.44 | n/a | 102.95 | 102.95 |
| 50000 | 640.33 | n/a | 221.44 | 221.44 |
| 100000 | 1013.77 | n/a | 640.33 | 640.33 |

iOS uses `getrusage.ru_maxrss`: a cumulative process high water, including JSON fixture construction/migration, prior datasets, allocator retention and SQLite. Its pagination columns are **RSS high water** before/after, not current live pagination allocation. Android RSS is sampled using host `ps` roughly every 100 ms; short spikes can be missed. Android import/pagination columns use JVM used-heap samples, include unreclaimed garbage, and are not native/process memory. Simulator RSS covers only the benchmark process, excluding SpringBoard and simulator services. These numbers cannot establish application/device working-set requirements.

## Indexed plans and operations proportional to history

Android measured query plans at 100k:
```text
latest: SEARCH TABLE chat_messages USING INDEX chat_messages_room_server_cursor (account=? AND room_key=?); USE TEMP B-TREE FOR ORDER BY
older: SEARCH TABLE chat_messages USING INDEX chat_messages_room_cursor (account=? AND room_key=? AND message_num<?)
```

iOS measured query plans at 100k:
```text
latest: SEARCH chat_messages USING INDEX chat_messages_page (account=? AND room_key=?)
older: SEARCH chat_messages USING INDEX chat_messages_page (account=? AND room_key=? AND message_num<?)
```

iOS Simulator measured query plans at 100k:
```text
latest: SEARCH chat_messages USING INDEX chat_messages_page (account=? AND room_key=?)
older: SEARCH chat_messages USING INDEX chat_messages_page (account=? AND room_key=? AND message_num<?)
```

Android `history` orders by `COALESCE(message_num,server_cursor)`. The planner narrows to the account/room index but uses a temporary B-tree for ordering: it must inspect/sort room history to return 30. `cachedPage` older pagination orders on indexed `message_num` and stays bounded. iOS latest and older reads use `chat_messages_page`, without a temporary order sort. Both cached-page implementations also query min/max boundaries; measured plans do not imply every ancillary statement is O(30). With many deleted leading/trailing rows, range-boundary scans can inspect more index entries. JSON migration and initial import necessarily scale with imported records. No query/index implementation was changed.

## Receipt, checkpoint and mutation-ledger growth

Android at 100k messages:

| Distinct invalidation events submitted | Ledger entries | Ledger JSON bytes | Checkpoint payload bytes | Receipt rows | Receipt stored value bytes |
| --- | --- | --- | --- | --- | --- |
| 1 | 2 | 58 | 1827 | 132 | 8533 |
| 100 | 101 | 3615 | 5384 | 133 | 15482 |
| 1000 | 1001 | 36916 | 38685 | 134 | 85432 |

| Created events with canonical bodies | New receipt stored bytes | Batch elapsed ms |
| --- | --- | --- |
| 1 | 888 | 5.67 |
| 100 | 83879 | 163.47 |
| 1000 | 845124 | 1882.11 |

Receipt growth experiments are single observations per payload size, **not latency distributions**. Elapsed time also includes post-transaction storage inspection. iOS receipts encode event arrays as base64; Android stores receipt JSON directly. Both duplicate canonical bodies when events include them. Checkpoint payload totals aggregate all room checkpoint rows; Android includes three empty room keys created by its rapid-switch setup, so use the isolated ledger JSON column for equal-cardinality comparisons. Core timing batches with empty event arrays materially understate that case.

iOS at 100k messages:

| Distinct invalidation events submitted | Ledger entries | Ledger JSON bytes | Checkpoint payload bytes | Receipt rows | Receipt stored value bytes |
| --- | --- | --- | --- | --- | --- |
| 1 | 2 | 58 | 1188 | 132 | 1696 |
| 100 | 101 | 3615 | 4745 | 133 | 10888 |
| 1000 | 1001 | 36916 | 38046 | 134 | 104080 |

| Created events with canonical bodies | New receipt stored bytes | Batch elapsed ms |
| --- | --- | --- |
| 1 | 1112 | 24.88 |
| 100 | 111764 | 291.27 |
| 1000 | 1126760 | 2714.74 |

Receipt growth experiments are single observations per payload size, **not latency distributions**. Elapsed time also includes post-transaction storage inspection. iOS receipts encode event arrays as base64; Android stores receipt JSON directly. Both duplicate canonical bodies when events include them. Checkpoint payload totals aggregate all room checkpoint rows; Android includes three empty room keys created by its rapid-switch setup, so use the isolated ledger JSON column for equal-cardinality comparisons. Core timing batches with empty event arrays materially understate that case.

iOS Simulator at 100k messages:

| Distinct invalidation events submitted | Ledger entries | Ledger JSON bytes | Checkpoint payload bytes | Receipt rows | Receipt stored value bytes |
| --- | --- | --- | --- | --- | --- |
| 1 | 2 | 58 | 1188 | 132 | 1696 |
| 100 | 101 | 3615 | 4745 | 133 | 10888 |
| 1000 | 1001 | 36916 | 38046 | 134 | 104080 |

Receipt growth experiments are single observations per payload size, **not latency distributions**. Elapsed time also includes post-transaction storage inspection. iOS receipts encode event arrays as base64; Android stores receipt JSON directly. Both duplicate canonical bodies when events include them. Checkpoint payload totals aggregate all room checkpoint rows; Android includes three empty room keys created by its rapid-switch setup, so use the isolated ledger JSON column for equal-cardinality comparisons. Core timing batches with empty event arrays materially understate that case.

Receipt lookups select one metadata key, never load the whole receipt collection. Receipt rows/keys/indexes and body-bearing values grow with retained batches; there is no automatic compaction. The mutation ledger is embedded in the room checkpoint JSON. Each upsert reads/decodes and writes/encodes that checkpoint; later transaction completion also rewrites it. Consequently writes cost roughly records × ledger size and can grow with historical mutations even when message queries are bounded. Room-state JSON excludes transcript bodies; ranges and pins can grow with coverage fragmentation and pinned-item count. Range union/validation and metadata JSON rewrites scale with those collections. Unread projection restore scales with rooms, not transcript rows. These collection dimensions were inspected but not exhaustively benchmarked with highly fragmented ranges or huge pin/account-room lists.

| Platform / condition | 100-message page transaction median / p95 / max ms |
| --- | --- |
| Android before ledger growth | 4.184 / 4.442 / 4.442 |
| Android after 1,001 ledger entries | 235.687 / 282.874 / 282.874 |
| iOS before ledger growth | 25.379 / 29.979 / 29.979 |
| iOS supplemental populated ledger (2001 entries) | 272.377 / 288.716 / 288.716 |

Supplemental iOS runs reuse retained files. Its recorded ledger cardinality is authoritative; multiple runs can retain additional entries and receipts. Synthetic ledger keys are supported room invalidations with distinct message IDs, a stress dimension rather than a forecast of event frequency.

## Concurrent workloads and UI executor checks

At every scale: 100 concurrently submitted single-message durable transactions, 25 older-page reads, 25 monotonic read-outbox transactions and 25 queue probes. Then 25 cached room reopenings, 15 account round trips and 7 close/reopen cycles. Android retains per-account helpers; iOS changes its single current connection when switching accounts, so their account-switch timings include different existing connection-management work. Assertions verify original messages plus 100 unique records, revision 6 retained, maximum pending read checkpoint, and other-account isolation. Queue probes are tiny operations submitted to the same actor/executor: their latency includes queue wait and dispatch; they are not instrumented per-write enqueue-to-start measurements. Transaction call latency includes both waiting and execution.

Android concurrent results (median / p95 / max ms):

| Messages | 100 incoming transactions | Pagination | Checkpoint transactions | Queue probe | Whole workload ms |
| --- | --- | --- | --- | --- | --- |
| 100 | 20.750 / 39.705 / 42.230 | 113.800 / 151.352 / 152.783 | 113.843 / 144.088 / 144.181 | 113.743 / 144.087 / 144.094 | 162.78 |
| 1000 | 12.474 / 25.216 / 37.596 | 43.518 / 57.424 / 58.494 | 43.689 / 57.409 / 58.529 | 43.651 / 57.475 / 58.483 | 59.83 |
| 10000 | 18.365 / 33.918 / 72.679 | 54.498 / 70.365 / 71.452 | 55.641 / 70.496 / 71.511 | 58.147 / 71.445 / 72.080 | 73.32 |
| 50000 | 12.823 / 23.342 / 51.608 | 39.114 / 50.764 / 52.346 | 38.191 / 49.783 / 50.828 | 39.175 / 50.768 / 50.830 | 53.35 |
| 100000 | 14.041 / 24.890 / 32.126 | 40.739 / 53.312 / 54.935 | 38.711 / 53.360 / 54.873 | 39.704 / 50.506 / 54.854 | 56.62 |

iOS concurrent results (median / p95 / max ms):

| Messages | 100 incoming transactions | Pagination | Checkpoint transactions | Queue probe | Whole workload ms |
| --- | --- | --- | --- | --- | --- |
| 100 | 27.917 / 51.878 / 54.978 | 61.647 / 67.070 / 67.548 | 61.686 / 66.629 / 67.111 | 61.687 / 66.629 / 67.112 | 71.66 |
| 1000 | 32.513 / 54.859 / 58.719 | 64.777 / 70.272 / 70.737 | 64.823 / 70.774 / 70.805 | 64.781 / 70.273 / 70.774 | 74.53 |
| 10000 | 34.443 / 61.143 / 63.423 | 76.534 / 82.472 / 82.972 | 76.574 / 82.517 / 83.013 | 76.577 / 82.518 / 83.013 | 86.88 |
| 50000 | 29.183 / 54.716 / 56.883 | 63.300 / 68.667 / 69.151 | 63.342 / 68.705 / 69.191 | 63.799 / 68.668 / 69.192 | 72.30 |
| 100000 | 32.797 / 65.490 / 68.751 | 78.054 / 83.867 / 84.353 | 78.107 / 83.901 / 84.389 | 78.107 / 83.902 / 84.390 | 87.67 |

iOS Simulator concurrent results (median / p95 / max ms):

| Messages | 100 incoming transactions | Pagination | Checkpoint transactions | Queue probe | Whole workload ms |
| --- | --- | --- | --- | --- | --- |
| 100 | 25.660 / 46.102 / 49.141 | 55.958 / 61.607 / 62.120 | 56.012 / 61.661 / 62.171 | 55.962 / 61.608 / 62.173 | 66.17 |
| 1000 | 28.032 / 51.429 / 53.638 | 60.380 / 65.968 / 66.537 | 60.433 / 66.013 / 66.577 | 60.389 / 66.014 / 66.538 | 70.32 |
| 10000 | 26.162 / 42.842 / 44.637 | 55.491 / 62.005 / 62.534 | 56.348 / 62.060 / 62.576 | 55.492 / 62.011 / 62.580 | 66.30 |
| 50000 | 24.239 / 45.770 / 47.723 | 54.483 / 60.068 / 60.518 | 55.001 / 59.577 / 59.616 | 54.499 / 59.577 / 60.068 | 64.08 |
| 100000 | 29.929 / 53.375 / 55.361 | 62.054 / 67.607 / 68.118 | 62.097 / 67.153 / 67.649 | 62.055 / 67.112 / 67.650 | 71.34 |

The iOS supplemental observer measures BEGIN through completed COMMIT, including SQLite lock/commit time but excluding actor queue wait. Mixed one/100-record transactions: 268.106 / 277.058 / 286.263 ms. Rapid switching among three cached synthetic room keys (50 repetitions): 0.038 / 0.046 / 0.070 ms. This supplements account switching and actual UI room-switch/logout/revocation checks in the offline-cache harness. Android rapid switching among three cached room keys (50 repetitions), cached reopening and account switching are measured. Actual UI room-switch frame latency and separately instrumented Android SQLite service time remain unmeasured.

Android asserts the actual `ZoChat-SQLite` executor and production `onIo` rejects the main looper. iOS asserts off-main execution and records initialization, migration and SQL phases; the offline harness also exercises cancellation, logout/account/room switching and pending writes. A host MainActor task requests 100 sleeps of 5 ms while supplemental DB receipt work proceeds; additional scheduling delay: 1.307 / 1.318 / 19.090 ms. This is host scheduling responsiveness, not display frame timing or proof of mobile UI smoothness. Robolectric virtual looper time cannot measure real Android frame stalls.

## Scripted request and transaction counts

Android actual dialog / legacy HTTP fixture:

| Scenario | History API | Sync API | Records delivered | Explicit transaction begins | Commits / Android success marks | Rollbacks | Implicit SQL writes |
| --- | --- | --- | --- | --- | --- | --- | --- |
| first_room_open | 1 | 0 | 30 | 5 | 5 | unmeasured | unmeasured |
| cached_room_reopen | 0 | 0 | 0 | 4 | 4 | unmeasured | unmeasured |
| missing_older_pagination | 1 | 0 | 30 | 2 | 2 | unmeasured | unmeasured |
| cached_older_pagination | 0 | 0 | 0 | 4 | 4 | unmeasured | unmeasured |
| app_restart_store_and_dialog | 0 | 0 | 0 | 0 | 0 | unmeasured | unmeasured |

iOS actual view model / legacy HTTP fixture:

| Scenario | History API | Sync API | Records delivered | Explicit transaction begins | Commits / Android success marks | Rollbacks | Implicit SQL writes |
| --- | --- | --- | --- | --- | --- | --- | --- |
| first_room_open | 1 | 0 | 30 | 5 | 5 | 0 | 3 |
| cached_room_reopen | 0 | 0 | 0 | 2 | 2 | 0 | 3 |
| missing_older_pagination | 1 | 0 | 30 | 3 | 3 | 0 | 0 |
| cached_older_pagination | 0 | 0 | 0 | 2 | 2 | 0 | 0 |
| app_restart_store_and_model | 0 | 0 | 0 | 3 | 3 | 0 | 3 |

iOS SDK + actual SQLite / realtime fixture:

| Scenario | History API | Sync API | Records delivered | Explicit transaction begins | Commits / Android success marks | Rollbacks | Implicit SQL writes |
| --- | --- | --- | --- | --- | --- | --- | --- |
| realtime_initial_recovery | 0 | 1 | 0 | 1 | 1 | 0 | 0 |
| direct_realtime_delivery | 0 | 0 | 1 | 1 | 1 | 0 | 0 |
| matching_shared_created | 0 | 0 | 0 | 1 | 1 | 0 | 0 |
| failed_persistence_then_recovery | 0 | 1 | 0 | 2 | 1 | 1 | 0 |

Each row is a stage delta, not a network-byte estimate. First/cached opens use the existing legacy transport fixture (Firebase realtime disabled); realtime behavior is measured separately. Restart means new application model/dialog and reopened store, not an OS process relaunch. Opening includes join/metadata work omitted from the history/sync columns. iOS schema setup/migration transactions are included when a connection is first opened. Android success marks are calls to `setTransactionSuccessful`; no boundary errors occurred, but this observer does not separately trace the native commit completion. Android implicit SQL writes are not counted.

Existing SDK durable-acknowledgement transport tests on **both** platforms assert startup recovery sync=1; direct delivery plus matching shared-created event adds zero sync requests; exhausted persistence retries=3 with one sync request. These SDK fixtures count callbacks, not SQLite commits. The additional iOS client/store fixture above injects one actual SQLite rollback then permits recovery, measuring requests and real transaction boundaries together. Android does not yet have the equivalent combined realtime-to-store counter harness: its SDK transport and real SQLite transaction/replay/failure tests execute separately. The latest-30 Firebase fixture still asserts no `afterCursor`. No actual Firebase bandwidth saving, actual network payload bytes or production request rate is claimed.

## Executed validation and limitations

- android_app: 133 tests, 0 failures, 0 errors, 2 skipped
- android_sdk: 38 tests, 0 failures, 0 errors, 0 skipped
- ios_sdk: 30 tests, 0 failures
- ios_offline_harness: 4 groups, True passed
- ios_simulator_primary: 5 dataset_sizes, True passed
- ios_simulator_supplemental: False passed, Retained simulator session and temporary database absent on continuation; not measured reason

Executed commands: Android opt-in benchmark (`:app:testDebugUnitTest --tests '*ChatDatabaseBenchmarkTest' --offline` with benchmark environment and heap init script), instrumented request runner, full `./gradlew :app:testDebugUnitTest :zoanalytics:testDebugUnitTest --offline` (133 discovered app tests: 131 passed, 2 opt-in benchmarks skipped; 38 SDK tests passed). iOS `swift test --disable-sandbox --scratch-path /private/tmp/zostream-local-db-ios-build --cache-path /private/tmp/zostream-local-db-ios-cache` from `Library/ios`: 30 passed. `python3 Tests/run_chat_offline_cache_checks.py` from the iOS app: all four groups passed. Primary, supplemental, legacy request and realtime/store request benchmark runners executed successfully. `git diff --check` passed in API, Android and iOS repositories. Benchmark fixtures additionally executed with opt-in enabled; the two skips apply only to the ordinary full regression suite.

Primary Android benchmark: all five scales passed, including three full migrations at every scale, uniqueness/revision/checkpoint assertions, off-main executor assertion, WAL inspection and measured query plans. Primary iOS host and simulator benchmarks: all five scales passed with the same scale/concurrency/migration checks. Supplemental receipt/ledger/service/heartbeat checks and app request fixtures passed. See final validation additions below for exact commands and suite totals.

Remaining verification: physical Android/iOS release builds on low-memory devices; real app frame timing, CPU/energy and cold filesystem caches; physical-device UI application runs and display frame timing (simulator runs here execute a command-line store/model harness, not the SwiftUI application); individual Android transaction service timings; actual process restart rather than model/store reconstruction; complete Android realtime + SQL counter integration; process live-allocation profiling separated from synthetic fixture generation; highly fragmented ranges, very large pin lists and account room lists; real Firebase Emulator/network/production bandwidth measurements. Three migration samples and five post-ledger Android transaction samples provide limited tail confidence. Concurrent runs and an 8 GiB host can amplify GC, memory pressure and scheduling tails.

The archived primary simulator run completed all five sizes. The supplemental simulator checkpoint/reaction/service/heartbeat run was not completed: by the December 5 continuation the selected simulator session and retained temporary database were absent; simctl returned unknown session. These supplemental measurements remain available for the macOS host only. Re-run the primary simulator benchmark followed immediately by ExtraBench to measure them; ExtraBench rejects a missing primary database rather than silently benchmarking a newly empty store.

## Recommendations

1. Investigate an index-compatible Android latest-window ordering that preserves existing cursor semantics; validate mixed/non-numeric IDs and revision behavior before any change. This task leaves it unchanged.
2. Avoid repeatedly decoding/rewriting an ever-growing mutation ledger for every message upsert; profile transaction-local checkpoint aggregation or indexed mutation state as a follow-up design change. No redesign was applied.
3. Define receipt/ledger retention and compaction only with explicit replay/lifetime safety rules and product authorization. This benchmark introduces no deletion.
4. Profile large legacy migration memory on devices and distinguish JSON fixture construction from importer memory. Preserve source snapshots and malformed-snapshot retry.
