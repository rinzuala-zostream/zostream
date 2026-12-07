# Zo Stream Chat — Atomic Leaf-Scoped Publication POC

Executed 2026-12-05. **The create-publication primitive passed the native Emulator security gate and the disposable Laravel HTTP worker proof.** All 80 security cases and eight HTTP proof scenarios passed. The final performance run completed 300 sends: 20 samples in each of 15 member/history combinations. Eight concurrent distinct requests also committed eight unique messages.

This is executable test-only implementation, suitable as a foundation for a restricted production adapter behind the disabled gates. It is not a completed production rollout or a security attestation of every existing production writer. Production ChatService, rules, configuration, Android, iOS and listener boundaries were not changed. No live Firebase access, deployment, commit, push or historical-message deletion was performed.

## Executed implementation and environment

- Native RTDB Emulator v4.11.2, Firebase CLI 15.37.0, Node.js 24.22.0, Temurin Java 25; final JVM maximum heap 4 GiB.
- macOS 27.2.1, Apple arm64 host, 8 CPU cores, 8 GiB RAM. These are local host measurements, not physical-device or production Firebase measurements.
- Actual Laravel 12.8.1 HTTP workers, Kreait Firebase PHP SDK 8.6.0, PHP 8.5.8, disposable MariaDB 13.0.2-MariaDB, isolated Redis with persistence disabled, and the delay/fault proxy.
- Fixed demo namespace `demo-zostream-default-rtdb`; native Emulator `127.0.0.1:9004`, proxy `:9005`, Laravel `:18184`, MariaDB `:13316`, Redis `:16389`. Credentials are cleared and the publisher refuses other projects/hosts.
- The adapter health endpoint reported all five gates false: `CHAT_REALTIME_UNREAD_ENABLED`, `CHAT_SHARED_ROOM_EVENTS_ENABLED`, `CHAT_SHARED_ROOM_EVENTS_ONLY`, `CHAT_SHARED_ROOM_EVENTS_COMPATIBILITY_VERIFIED`, `CHAT_SHARED_ROOM_EVENTS_PUBLICATION_SAFE`. No environment file was edited.

Implementation files are under [tests/Integration/atomic_leaf](tests/Integration/atomic_leaf):

| File | Executed responsibility |
| --- | --- |
| `rules.py` | Extend repository rules into an isolated fixture; independent scoped leaf grants and complete proposed-bundle validation |
| `artifacts/database.rules.json` | Exact 135,638-byte loaded Rules artifact |
| `client.py` | Fixed demo REST transport, synthetic fixtures, role capabilities, complete payload builder |
| `verify.py` | Real Rules adversarial, authorization, lease, atomicity and canonical-read tests |
| `Publisher.php` | Restricted SDK clients; immutable-request lookup, Firebase lease/CAS, ID allocation, atomic PATCH, bounded retry and ambiguous-commit recovery |
| `http_adapter.php` | Disposable Laravel application, synthetic SQL authentication, advisory Redis lock, HTTP fault injection and audit IDs |
| `run_http.py` | Start isolated services, require exact security gate, run real worker/fault/performance proofs, stop its child services |
| `emulator_snapshot.py` | Preserve synthetic fixture records across an Emulator heap increase; excluded from ordinary-send measurements |
| `render_report.py` | Render measured artifacts into this report |

The only modified pre-existing POC helper is [rtdb_delay_proxy.py](tests/Integration/rtdb_delay_proxy.py): loopback enforcement, post-commit response loss and JSONL request metrics were added while preserving the existing hold/release race injection. Production publication code is untouched.

Raw results: [security-results.json](tests/Integration/atomic_leaf/artifacts/security-results.json), [http-results.json](tests/Integration/atomic_leaf/artifacts/http-results.json), [environment-recovery.json](tests/Integration/atomic_leaf/artifacts/environment-recovery.json). Rules canonical JSON SHA-256: `e7feec003683ae4e13540aa6b225bb99381f7a9d99903adeb8e24b8b1bea1f40`. Both suites compare the loaded Emulator rules with the generated fixture; HTTP tests refuse a mismatched or failed security artifact.

## Exact atomic schema and enforcement

Let `R=chat_v1/rooms/<room>`, `M=<numeric timestamp message ID>`, `Q=<request ID>`, `A=<actor>`, `U=<20-digit room unread sequence>`, `C=<20-digit canonical cursor>`. One root multipath PATCH changes these **13 individually authorized leaf records**:

| Path | Required value/invariant |
| --- | --- |
| `R/messages/M` | Create-only canonical message; numeric ID/cursor/revision, body and sender, request hash, room/session, publication version and fence |
| `chat_v1/room_requests/<room>/A/Q` | Create-only existing-format string `M` |
| `chat_v1/request_commits/<room>/A/Q` | Create-only message/request/digest/actor/session/room/version/fence identity |
| `R/publication` | Compact version, expected previous version, cursor, message/request, actor/session/digest/fence, unread/change sequence and event keys |
| `R/state/publication_version` | Previous publication version + 1 |
| `R/last_message_id` | String `M`, advancing canonical watermark |
| `R/state/sync_cursor` | Canonical cursor equal to the new message/header |
| `R/unread_events/U` | Create-only metadata event with identical publication identity |
| `R/state/unread_event_cursor` | Previous unread sequence + 1 |
| `R/change_events/C` | Create-only shared created event, revision/cursor and change sequence |
| `R/state/change_event_cursor` | Previous change sequence + 1 |
| `chat_v1/publication_outbox/<room>/M` | Create-only pending `room_notification` intent, no recipient list |
| `chat_v1/room_message_index/<room>/C` | Existing metadata-only index shape: sender and `deleted=false` |

There is no room/root `.write` grant and no full-room transaction. Root PATCH is a transport operation evaluated against each changed leaf. The room `.validate` uses `newData.parent()` to inspect the merged proposed siblings, including the global request/index/outbox branches. The small executable sibling probe accepted the complete two-leaf write (200) and rejected an omitted sibling (401).

Every publication leaf requires a live scoped capability and Firebase lease, intended identity, and a new header version exactly one above the committed version. The room validator requires the complete coherent bundle. Outside-room leaves also require the advanced proposed header, forcing the room validation to participate; an isolated outbox/index/request write cannot bypass it. Immutable leaves explicitly deny replacement and deletion in `.write`, since null deletion does not execute `.validate`. Required fields, unexpected children and priorities are checked. The room validator's lease-role branch permits compact lease changes only; it grants no publication write permission.

The fixture starts with repository rules. Existing unrelated public write grants (including QR paths) are additionally denied to registered POC capability identities so they cannot escape their mutation scope. Non-POC identities retain those existing unrelated grants. This tightening is fixture-only and is a required integration consideration, not a deployed rule change.

Rules bind the SHA-256 digest consistently across all records and enforce immutable request identity. Rules do **not** compute SHA-256 from the message body. The trusted HTTP entry point normalizes and hashes room/actor/session/request/body. This demonstrates immutable duplicate/conflict safety and cross-record agreement; it does not claim cryptographic payload attestation against a compromised authorized entry point.

## Firebase fencing and authorization

Server-controlled `poc_control/capabilities/<uid>` binds room, actor, session, mutation scope, publisher identity and expiry. Separate publisher, coordinator and allocator identities are used. Ordinary authenticated clients, other workers and unrelated rooms cannot substitute for these roles. Test-owner access is used only to seed/inspect demo fixtures and load the isolated rules. `Publisher.php` has no owner/Admin fallback.

`R/publication_lease` is a compact Firebase CAS record `(owner,fence,expires_at)`. Acquisition requires expiry and fence + 1; renewal retains live owner/fence and extends a bounded expiry (maximum five seconds); release retains owner/fence and sets expiry zero. The HTTP publisher uses a one-second lease. Rules recheck current owner, fence and expiry at publication commit, together with active send membership, banned/blocked state, room open/send state, private expiry/Watch Together exception and live unrevoked session. Redis's one-second advisory lock is never accepted as the correctness authority.

ID allocation uses a separate restricted transaction on existing `chat_v1/last_cursor`, bounded to numeric timestamp-compatible values. A failed attempt may consume an ID; it does not advance room publication/unread/change/sync watermarks. There is no separate request reservation. Request mapping, digest, canonical message and all required metadata commit together. A stale attempt retries with a new fence and ID greater than the current room cursor.

The actual competing lease test returned `[200, 412]` with one winner. Expired/stale owners were rejected; takeover advanced the fence; same-fence renewal allowed publication after the original expiry. Removal, bans, blocks, room closure, revoked/expired session and expired private room were tested against commit authorization. Watch Together's expiry exception succeeded while session revocation still denied publication.

## Complete executed adversarial matrix

Each single-request rejection below required **401 permission denied**, not a malformed-request 400. `atomic_state_unchanged=true` compares the complete small synthetic room plus associated mapping, digest, outbox and metadata index before/after the rejected request. Special concurrent tests assert the allowed winner and the rejected loser's effects separately. Large-history performance traffic does not perform these inspection reads.

| Case | Observed result |
| --- | --- |
| proposed_sibling_snapshot_probe | complete_status=200; incomplete_status=401 |
| complete_atomic_publication | status=200; paths=13 |
| missing_unread_index | status=401; atomic_state_unchanged=true |
| missing_message | status=401; atomic_state_unchanged=true |
| missing_idempotency_mapping | status=401; atomic_state_unchanged=true |
| missing_request_digest_commit | status=401; atomic_state_unchanged=true |
| missing_unread_event | status=401; atomic_state_unchanged=true |
| missing_change_event | status=401; atomic_state_unchanged=true |
| missing_outbox | status=401; atomic_state_unchanged=true |
| missing_publication_control | status=401; atomic_state_unchanged=true |
| missing_publication_sequence | status=401; atomic_state_unchanged=true |
| missing_latest_watermark | status=401; atomic_state_unchanged=true |
| missing_sync_watermark | status=401; atomic_state_unchanged=true |
| missing_unread_sequence | status=401; atomic_state_unchanged=true |
| missing_change_sequence | status=401; atomic_state_unchanged=true |
| incorrect_sequence | status=401; atomic_state_unchanged=true |
| incorrect_unread_event_sequence | status=401; atomic_state_unchanged=true |
| incorrect_change_event_sequence | status=401; atomic_state_unchanged=true |
| sync_watermark_regression | status=401; atomic_state_unchanged=true |
| latest_watermark_regression | status=401; atomic_state_unchanged=true |
| stale_expected_version | status=401; atomic_state_unchanged=true |
| stale_fence | status=401; atomic_state_unchanged=true |
| incorrect_message_identity | status=401; atomic_state_unchanged=true |
| incorrect_event_identity | status=401; atomic_state_unchanged=true |
| incorrect_request_digest | status=401; atomic_state_unchanged=true |
| incorrect_event_key_padding | status=401; atomic_state_unchanged=true |
| historical_message_modification | status=401; atomic_state_unchanged=true |
| historical_message_deletion | status=401; atomic_state_unchanged=true |
| historical_event_modification | status=401; atomic_state_unchanged=true |
| historical_event_deletion | status=401; atomic_state_unchanged=true |
| replace_message_collection | status=401; atomic_state_unchanged=true |
| membership_restoration | status=401; atomic_state_unchanged=true |
| unauthorized_block_removal | status=401; atomic_state_unchanged=true |
| self_unblock_and_publish | status=401; atomic_state_unchanged=true |
| unexpected_room_path | status=401; atomic_state_unchanged=true |
| unexpected_message_field | status=401; atomic_state_unchanged=true |
| new_message_priority | status=401; atomic_state_unchanged=true |
| publisher_cannot_modify_allocator | status=401; atomic_state_unchanged=true |
| extra_unrelated_message | status=401; atomic_state_unchanged=true |
| extra_unrelated_outbox | status=401; atomic_state_unchanged=true |
| extra_unrelated_request_commit | status=401; atomic_state_unchanged=true |
| historical_index_deletion | status=401; atomic_state_unchanged=true |
| extra_unrelated_index | status=401; atomic_state_unchanged=true |
| historical_unread_event_deletion | status=401; atomic_state_unchanged=true |
| historical_change_event_modification | status=401; atomic_state_unchanged=true |
| existing_request_mapping_deletion | status=401; atomic_state_unchanged=true |
| existing_outbox_deletion | status=401; atomic_state_unchanged=true |
| existing_outbox_modification | status=401; atomic_state_unchanged=true |
| truly_unauthenticated_publication | status=401; atomic_state_unchanged=true |
| wrong_actor | status=401; atomic_state_unchanged=true |
| wrong_session | status=401; atomic_state_unchanged=true |
| wrong_operation_scope | status=401; atomic_state_unchanged=true |
| wrong_worker | status=401; atomic_state_unchanged=true |
| ordinary_authenticated_client | status=401; atomic_state_unchanged=true |
| coordinator_cannot_publish | status=401; atomic_state_unchanged=true |
| allocator_cannot_publish | status=401; atomic_state_unchanged=true |
| unauthenticated_capability_absent | status=401; atomic_state_unchanged=true |
| unrelated_public_qr_mutation | status=401; atomic_state_unchanged=true |
| removed_member | status=401; atomic_state_unchanged=true |
| deleted_membership | status=401; atomic_state_unchanged=true |
| cannot_send | status=401; atomic_state_unchanged=true |
| member_banned | status=401; atomic_state_unchanged=true |
| banned_user | status=401; atomic_state_unchanged=true |
| blocked_user | status=401; atomic_state_unchanged=true |
| closed_room | status=401; atomic_state_unchanged=true |
| room_send_disabled | status=401; atomic_state_unchanged=true |
| expired_private | status=401; atomic_state_unchanged=true |
| session_revoked | status=401; atomic_state_unchanged=true |
| session_expired | status=401; atomic_state_unchanged=true |
| capability_revoked | status=401; atomic_state_unchanged=true |
| watch_together_expiry_exception | status=200 |
| watch_exception_does_not_bypass_session | status=401; atomic_state_unchanged=true |
| cross_room_atomic_write | status=401; both_rooms_unchanged=true |
| concurrent_lease_acquisition | statuses=[200,412]; winner_count=1 |
| expired_same_fence_renewal | status=401; lease_unchanged=true |
| expiry_takeover_and_stale_owner | expired_rejected=true; stale_owner_rejected=true; new_fence=22 |
| lease_renewal | same_fence=true; publish_after_original_expiry=true |
| competing_publications_and_retry | initial_statuses=[200,401]; final_unread_sequence=2; final_change_sequence=2 |
| concurrent_duplicates_and_conflicting_request | statuses=[401,200]; conflict_status=401; one_message_and_event=true |
| canonical_latest30_listener_compatibility | read_status=200; limit=30; afterCursor=null; client_write_status=401 |

## Actual Laravel HTTP worker evidence

The disposable adapter boots an actual Laravel application with isolated providers/routes. It uses synthetic SQL sessions and the installed SDK 8.6.0, not a scripted SDK replacement. SQL contains only `poc_sessions` and `poc_audit`; audit stores IDs/version/outcome, never canonical bodies. No production route was mounted or changed.

All eight scenarios passed:

1. Authorized real-worker send published the complete Rules-checked bundle.
2. Injected failure after ID allocation and before PATCH returned 503, leaving room state and request commit absent/unchanged; retry committed.
3. Two concurrent HTTP workers with identical request and content returned the same canonical ID and advanced sequences once.
4. Reusing that request with changed content returned HTTP 409, with no publication advance. The direct restricted Rules attempt independently returned 401.
5. A committed API response was deliberately truncated; the real HTTP client observed `IncompleteRead`, and retry returned the already committed ID.
6. The proxy dropped the RTDB response after upstream commit 200; SDK-side recovery read the immutable request and returned that same message without duplicate events.
7. In the stale-worker race, A's PATCH was held beyond both lease intervals; B acquired the advisory lock and Firebase lease and committed. Released A was rejected **401** by Firebase. A reacquired a fence and retried. B committed `1796456697359774` and A subsequently committed `1796456697700109`. Both distinct requests survived; publication, unread and change sequence deltas were all **2**, and latest watermark was A's newer ID. The stale provisional ID captured by the proxy had no canonical record. Actual PHP worker PIDs were A=13434, B=13435.
8. PHP worker processes were stopped and restarted; retry after the lease interval returned the same committed ID with no watermark advance and a new worker PID.

The pending intent is durable and atomic with the message. No FCM provider was called; exactly-once provider delivery is not claimed.

### Actual SDK request and retry overhead

GETs below count real SDK HTTP requests, including transaction snapshots. Conditional writes are actual `If-Match` writes; transaction calls can include contended no-op attempts with no write. PATCH attempts are the atomic bundle. Bytes are serialized JSON request bodies across SDK operations, excluding URLs, HTTP headers, TLS and response bytes; these are not Firebase billing or bandwidth figures.

| Scenario/worker | Attempts | GET | Conditional writes | Transaction calls | PATCH | Request body bytes |
| --- | --- | --- | --- | --- | --- | --- |
| real_laravel_sdk_send/metrics | 1 | 6 | 3 | 3 | 1 | 3080 |
| failure_before_commit_retry/failed_metrics | 1 | 6 | 3 | 3 | 0 | 170 |
| concurrent_identical_request_ids/metrics/1 | 1 | 6 | 3 | 3 | 1 | 3116 |
| concurrent_identical_request_ids/metrics/2 | 1 | 4 | 1 | 1 | 0 | 83 |
| request_id_conflict/metrics | 1 | 1 | 0 | 0 | 0 | 0 |
| lost_api_http_response_retry/metrics | 1 | 2 | 0 | 0 | 0 | 0 |
| successful_commit_lost_http_response/metrics | 1 | 8 | 3 | 3 | 1 | 3134 |
| stale_worker_race/a_metrics | 2 | 13 | 5 | 6 | 2 | 6167 |
| stale_worker_race/b_metrics | 1 | 6 | 3 | 3 | 1 | 3122 |
| process_restart_and_expired_lease_retry/metrics | 1 | 2 | 0 | 0 | 0 | 0 |

An ordinary uncontended send used **6 GETs, 3 conditional writes, 3 transaction calls and 1 multipath PATCH**. Reads are compact request/lease/header/global allocator records. An idempotent retry reads the request identity and one canonical message; it does not scan history. Successful ordinary publication has 13 constant leaf destinations, no per-member fanout, no full-member read and no full-history read.

## Measured history/member scaling

Twenty actual HTTP sends per cell. Median uses the upper middle observed sample; p95 uses nearest rank. Server time spans the publisher and synthetic SQL audit after authentication/advisory-lock handling. HTTP time includes the entire local request. No warmup samples were removed. Values below are milliseconds; payload is median aggregate SDK JSON request body bytes.

| Members | Initial history | Existing messages before cell | Server median | Server p95 | Server max | HTTP median | HTTP p95 | Payload bytes |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| 2 | 1 | 1 | 278.88 | 447.30 | 544.63 | 284.03 | 453.42 | 3509 |
| 2 | 10000 | 10000 | 277.78 | 352.12 | 447.32 | 283.44 | 358.14 | 3589 |
| 2 | 100000 | 100000 | 289.28 | 324.35 | 345.24 | 294.89 | 332.06 | 3609 |
| 20 | 1 | 21 | 325.16 | 440.81 | 765.75 | 331.47 | 447.00 | 3517 |
| 20 | 10000 | 10020 | 285.49 | 327.96 | 374.30 | 291.87 | 333.92 | 3597 |
| 20 | 100000 | 100020 | 344.58 | 659.09 | 681.93 | 351.51 | 679.44 | 3617 |
| 100 | 1 | 41 | 305.90 | 548.99 | 734.38 | 311.41 | 557.56 | 3525 |
| 100 | 10000 | 10040 | 354.90 | 418.94 | 502.72 | 364.15 | 427.35 | 3605 |
| 100 | 100000 | 100040 | 316.51 | 508.65 | 509.36 | 323.37 | 516.68 | 3625 |
| 1000 | 1 | 61 | 366.57 | 484.25 | 597.44 | 372.35 | 491.61 | 3533 |
| 1000 | 10000 | 10060 | 414.27 | 495.94 | 565.62 | 422.70 | 508.12 | 3613 |
| 1000 | 100000 | 100060 | 376.51 | 499.83 | 866.82 | 387.30 | 507.81 | 3633 |
| 6000 | 1 | 81 | 385.70 | 483.08 | 564.86 | 392.75 | 492.10 | 3533 |
| 6000 | 10000 | 10080 | 500.98 | 599.37 | 756.08 | 509.41 | 617.11 | 3613 |
| 6000 | 100000 | 100080 | 473.70 | 662.24 | 855.01 | 484.03 | 669.51 | 3633 |

All 300 samples retained GET=6, conditional writes=3, transaction calls=3 and PATCH=1. Full-member and full-history reads were zero. Three append-only synthetic history fixtures (1, 10,000 and 100,000 records) were reused while membership grew through 2/20/100/1,000/6,000 rows. Existing messages include the previously accepted sends; request IDs are distinct across cells. Historical records were never cleared or replaced between cells. Membership counts include the synthetic blocked/inactive member used by the fixture; fanout behavior is not exercised.

Request counts and payloads show bounded ordinary-send client work across the tested sizes. **Latency is not demonstrated constant:** later/larger cells were slower, with shared Emulator heap/cache state, ordered execution, local proxy and host scheduling as confounders. The proxy's HTTP transport overhead is included. No production latency, Firebase billing reduction or production bandwidth saving is inferred.

### Concurrent room contention

Eight distinct concurrent requests produced 8 unique canonical messages, all required events/intents and exactly eight publication/unread/change increments. Local server publication-plus-audit median was 1771.38 ms; p95/max 4252.49 ms. Outer attempt counts were `[4, 1, 6, 11, 13, 1, 1, 1]` (maximum 13, configured bound 80). Raw per-request wire traces include conditional 412 conflicts and no-op lease reads. Contention materially increases tail latency and request count; the POC is not a throughput guarantee.

## Environment failure, preservation and successful rerun

The initial grid accumulated separate 100k-history rooms and exhausted the native Emulator's default 2 GiB heap. That incomplete run is excluded from all final percentiles. The CLI bulk export printed completion but its actual data file contained an error JSON; that export was rejected and never restored.

The bounded snapshot helper preserved 454,691 synthetic rows (128,920,559 bytes), SHA-256 `c8229f59fe98ec648f706755bb4cb8a97982f2620187ef38b0024ac0277c7905`, at `/private/tmp/zo-atomic-preserved.ndjson`. After restarting with 4 GiB, all 454,691 rows were restored with their IDs unchanged. The final three-history-fixture strategy completed the entire 15-cell run. Maintenance export/restore uses owner inspection and bounded message pagination; these operations are explicitly excluded from ordinary publication statistics. No history DELETE was issued.

## Verification executed

- Native Emulator security suite: **80/80 passed**, exact Rules hash above, including all 13 individual omissions, parent/sibling enforcement, immutable history, unauthorized paths, live authorization, fencing, duplicates and latest-30 compatibility.
- Real Laravel/SDK/MariaDB/Redis/native Emulator suite: **8/8 HTTP proof scenarios passed**, **300/300 performance sends** and **8/8 contention sends** accepted with asserted identities/sequences.
- `php -d memory_limit=512M vendor/bin/phpunit --filter='ChatApiTest|AppleSubscriptionVerifierTest'`: **35 tests, 563 assertions passed**, with five host PHP 8.5 deprecations reported. This is the targeted existing backend suite, not the full application suite.
- Both new PHP files passed syntax validation; Python POC and modified proxy passed compilation. `git diff --check` and new-file whitespace checks passed.
- Production ChatService, Firebase rules and feature configuration have no diff. No Android/iOS code or listener query boundary was modified.

## Reproduce

Prerequisites: installed project `vendor`, Python 3, PHP with PDO MySQL/Redis, Homebrew MariaDB/Redis at paths in `run_http.py`, Java 25, Firebase CLI 15.37.0. Local test ports must be free. The scripts refuse non-demo publisher hosts/project and existing disposable service ports. Network access to loopback may require host execution permission in a sandbox.

```sh
python3 tests/Integration/atomic_leaf/rules.py
# In a separate terminal, with Java 25 on PATH:
JAVA_TOOL_OPTIONS=-Xmx4g firebase emulators:start --only database --project demo-zostream --config tests/Integration/atomic_leaf/artifacts/firebase.json
# Wait for native Emulator readiness, then:
python3 tests/Integration/atomic_leaf/verify.py
python3 tests/Integration/atomic_leaf/run_http.py --repetitions 20
python3 tests/Integration/atomic_leaf/render_report.py
php -d memory_limit=512M vendor/bin/phpunit --filter='ChatApiTest|AppleSubscriptionVerifierTest'
git diff --check
```

The executed CLI came from the existing cached Firebase tools installation. Regenerate the fixture config on a different checkout because its rules filename is absolute. `verify.py` changes only the fixed local demo rules/data. `run_http.py` creates a fresh temporary MariaDB datadir/schema, verifies its datadir before SQL setup, and stops its own MariaDB/Redis/proxy/PHP process groups in `finally`. Native Emulator lifecycle is separate. Temporary synthetic databases and fault logs remain available locally; no production data is used.

## Remaining integration limits and suitability

The tested create-only primitive is suitable for implementing a restricted production adapter while keeping all gates false. The complete atomic bundle was feasible, so the conditional append-only/projection alternative was not adopted. Projection-lag baseline and >500-record projection catch-up tests for that alternative were not run or claimed; all newly required projection metadata here commits in the same atomic write. Existing client recovery is unchanged.

Before production use:

- Build and audit real capability issuance/expiry/revocation and deployment credentials. Emulator auth-variable overrides demonstrate evaluated Rules restrictions; the seeded registry is not a deployed credential broker.
- Integrate the restricted adapter and audit every other production writer, edit/reaction/delete/admin path, outbox dispatcher and recovery mechanism. Existing production writers were not replaced. Created-message scope is implemented; mutation-scope expansion is unimplemented. HTTP revocation currently exhausts a bounded retry into 503 rather than a finished production error contract.
- Carry forward the existing canonical schema's full supported optional fields and Watch Together operations. This fixture proves Watch Together authorization exception, not complete Watch Together payload/send/UI integration. No user-facing deletion implementation is claimed.
- Preserve historical metadata availability during migration. Synthetic large histories have a historical metadata-index sentinel rather than a full backfill; new-message index atomicity is proven, full historical unread baseline/backfill is not.
- Review production Rules cost, maximum expression/size constraints, capability authorization of unrelated existing grants, crash/retry bounds and real concurrent-room throughput on a staging Firebase project before rollout. Local loaded Rules accepted the actual fixture; production deployment was not attempted.
- Run real client SDK/listener and network tests. The native REST latest-30 canonical query passed on unchanged paths/numeric IDs with no `afterCursor`; no Android/iOS device or UI integration test was run for this server POC. No durable SQLite checkpoint was promoted by uncommitted state.
- Implement/test notification-intent consumption separately. Durable intent creation is proven; provider exactly-once delivery is not promised.

Firebase documentation consulted for proposed snapshot semantics: [Rules reference](https://firebase.google.com/docs/reference/security/database) and [Rules conditions](https://firebase.google.com/docs/database/security/rules-conditions). The executable sibling probe and adversarial matrix, rather than documentation alone, establish behavior for this fixture.

Final local cleanup: the demo Emulator was stopped after preserving 697,535 synthetic rows (200,945,458 bytes) at `/private/tmp/zo-atomic-final.ndjson`, SHA-256 `5074f89ba61059b43986f941d1d2e5b5e2a0270c8e881f2956ff6a5e11bedf6e`. Disposable HTTP/SQL/Redis/proxy services were stopped. See [cleanup-results.json](tests/Integration/atomic_leaf/artifacts/cleanup-results.json) and [validation-results.json](tests/Integration/atomic_leaf/artifacts/validation-results.json).
