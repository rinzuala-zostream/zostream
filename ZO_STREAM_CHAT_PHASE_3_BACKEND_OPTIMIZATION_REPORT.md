# Zo Stream Chat — Phase 3 Backend Optimization Report

**Prepared:** 2026-12-03  
**Status:** Phase 3 implementation and local verification are partial; shared-only fanout remains hard-gated pending send-path worker verification and staged compatibility evidence.  
**Scope:** Backend send path, RTDB event fanout, shared room synchronization, and Android/iOS protocol support.  
**Production changes:** None. No deploy, commit, push, production Firebase request, live-data mutation, MySQL message storage, history deletion, or automatic expiration was performed.

## Summary

The API can now publish body-free room-level change events alongside the canonical RTDB mutation. Android and iOS clients can subscribe to the shared event path and use the existing authorized sync API for full changes. A temporary dual mode retains both legacy per-user event projections and shared events. A separate, default-off server gate permits shared-only publication for global rooms; the gate is deployment-wide and is not inferred from the sender's protocol header.

Synthetic membership measurements show the shared-only global path avoids per-member projection writes and the full member collection read. Dual mode preserves the current legacy cost. The new mode is not enabled by default, and no production write reduction is claimed.

Local checks passed for the API suite, Firebase RTDB rules, Android tests, iOS SDK tests, and the iOS cache harness. Actual `ChatService::locked()` calls were exercised from forked Laravel processes against isolated Redis. The Redis check covers the lock primitive, not simultaneous HTTP send requests through multiple API workers and Firebase. As a result, this report does not mark full Phase 3 acceptance complete.

## Existing event consumers and dependencies

Source inspection in this repository found these dependencies:

| Projection | Writers | Readers / purpose | Phase 3 handling |
|---|---|---|---|
| `user_sync_events/{uid}/{room}/{cursor}` | `ChatService::event()` for created messages, reactions, pins; sync-compatible legacy projection | `ChatService::sync()` for legacy clients and upgraded clients when shared mode is disabled; API returns canonical message bodies for created/deleted events | Kept in legacy and dual modes; omitted only by the explicit shared-only global deployment gate |
| `user_account_events/{uid}/{cursor}` | `ChatService::event()`, read-state updates, `MaintainChat` room-state invalidation | `ChatService::unread()` takes an account snapshot; membership/room changes invalidate launcher state | Kept by `event()` legacy fanout. User-specific membership, authorization, and read-state events remain per-user |
| `room_message_index` | `ChatService::event()` for `created` and `deleted`; historical backfill in `ChatMessageIndex` | `ChatMessageIndex` calculates first unread and exact unread counts without downloading message bodies | Still written for message create/delete; no longer rewritten for reactions or pins |
| `rooms/{room}/unread_events` and `state/unread_event_cursor` | Phase 2 unread event publisher when `CHAT_REALTIME_UNREAD_ENABLED` is on | Android/iOS unread listeners; body-free unread count invalidation | Preserved and separately sequenced; Phase 3 change events do not replace this unread stream |
| `unread_state/{uid}/{room}` | Unread baseline and read-state code in `ChatService` | Android/iOS per-account read cursor and revision listener | Per-user and authorization-specific; not moved to a room-wide stream |
| `push_outbox` | `ChatService::push()` | `DeliverChatPush` and `chat:maintain` | Preserved. Global plain sends have no per-member notification recipients; private-room recipients and direct reply recipients are retained |
| `rooms/{room}/change_events` | Phase 3 shared event publisher | `ChatService::sync()` when the client sends `X-Chat-Protocol: rtdb-2` and the shared gate is enabled; Android/iOS listeners use it to trigger sync | Added; body-free, room-visible changes only |

Reactions and pins are supported mutations and use the new event publisher. This repository contains no user-facing deletion endpoint; a deleted-event reducer in clients does not imply deletion integration. Room membership, block/ban, moderation, closure, and read state remain user-specific or account-specific projections. Watch Together behavior was not migrated and remains outside the shared-only global path. Windows source trees searched here contained no direct references to these RTDB paths; compatibility is retained because deployed Windows versions cannot be inferred from the current source checkout.

## Send flow and implementation

### Before

A send validates room/member state, resolves any requested reply/title metadata, allocates the global cursor, reads active members, builds the canonical RTDB message plus room and per-user projections, then publishes through one RTDB multi-location update. `ChatService::locked()` orders same-room mutation and authorization checks. Private message notifications are written to the durable push outbox.

### After

The same authoritative service-side room/member validation and ordering remain. The duplicate controller authorization read remains removed. For global rooms:

1. **Legacy** (defaults): canonical message and existing per-user projections are published.
2. **Dual** (`CHAT_SHARED_ROOM_EVENTS_ENABLED=true`, `CHAT_SHARED_ROOM_EVENTS_ONLY=false`): per-user projections remain and one compact room event plus its room cursor are added atomically.
3. **Shared-only** (both flags true): for global rooms only, per-user projections are omitted and the full member collection is not read. Private-room member reads, notifications, and member restrictions remain unchanged.

Shared-only eligibility is selected by server configuration and room type, never by the sending client's protocol header. Do not enable it until all supported client populations in that deployment can consume shared sync or are otherwise proven independent of legacy projections.

### Shared event schema

Path: `chat_v1/rooms/{room}/change_events/{20-digit-sync-cursor}`

```json
{
  "cursor": 123456789,
  "sequence": 42,
  "message_id": "123456789",
  "revision": 123456789,
  "kind": "created"
}
```

`kind` is the existing change kind (`created`, `reactions`, `pins`, and other `event()` kinds). The payload has no body, sender name, or other message content. `sequence` is the room-local change counter; `cursor` is the existing room sync cursor/key and preserves ordering with message history and sync responses. The canonical mutation, `change_event_cursor`, `sync_cursor`, shared event row, and existing projections are part of the same RTDB multipath update. Phase 2 unread events keep their distinct `unread_event_cursor` and remain body-free.

### Rules and clients

`Library/firebase/database.rules.json` adds `change_events` read authorization equivalent to the corresponding `messages` rule and denies client writes. Android/iOS room descriptors now carry `shared_room_events`. Their Firebase adapters use child listeners ordered by the indexed cursor and bounded to 500 items; an event wakes the existing API sync drain. Legacy clients continue using the per-user sync API path.

The lease response carries the current shared-event gate. Android and iOS detach an active shared listener on the next lease refresh after rollback (up to 30 seconds), then use direct messages plus coalesced legacy sync. Upgraded sync merges retained shared events and resumed per-user projections whenever shared history exists. A persistent `shared_only_through_cursor` barrier makes an old client with a cursor behind an interval of retired legacy fanout receive HTTP 409 with an upgrade-required message instead of silently receiving an incomplete event list. A deployment must not enter shared-only mode while unsupported clients remain; the compatibility attestation is a deployment operator responsibility, not automatic device discovery.

## Performance measurements

Measurements came from `ChatApiTest` with deterministic in-memory Firebase store instrumentation and synthetic active-member sets. These are operation counts, not Firebase network latency or billable-transfer measurements. Every row is one plain-text global send with Phase 2 realtime unread enabled, so the measurement combines Phase 2 unread-event leaves with Phase 3 change-event leaves.

| Members | Mode | Legacy event leaves | Shared event rows | Total RTDB update leaves | Full member collection reads | RTDB `get` calls | Cursor transactions | Multipath update calls | SQL queries |
|---:|---|---:|---:|---:|---:|---:|---:|---:|---:|
| 2 | Legacy | 4 | 0 | 11 | 1 | 4 | 1 | 1 | 4 |
| 20 | Legacy | 40 | 0 | 47 | 1 | 4 | 1 | 1 | 4 |
| 100 | Legacy | 200 | 0 | 207 | 1 | 4 | 1 | 1 | 4 |
| 1,000 | Legacy | 2,000 | 0 | 2,007 | 1 | 4 | 1 | 1 | 4 |
| 6,000 | Legacy | 12,000 | 0 | 12,007 | 1 | 4 | 1 | 1 | 4 |
| 2 | Dual | 4 | 1 | 13 | 1 | 4 | 1 | 1 | 4 |
| 20 | Dual | 40 | 1 | 49 | 1 | 4 | 1 | 1 | 4 |
| 100 | Dual | 200 | 1 | 209 | 1 | 4 | 1 | 1 | 4 |
| 1,000 | Dual | 2,000 | 1 | 2,009 | 1 | 4 | 1 | 1 | 4 |
| 6,000 | Dual | 12,000 | 1 | 12,009 | 1 | 4 | 1 | 1 | 4 |
| 2 | Shared-only global | 0 | 1 | 10 | 0 | 3 | 1 | 1 | 4 |
| 20 | Shared-only global | 0 | 1 | 10 | 0 | 3 | 1 | 1 | 4 |
| 100 | Shared-only global | 0 | 1 | 10 | 0 | 3 | 1 | 1 | 4 |
| 1,000 | Shared-only global | 0 | 1 | 10 | 0 | 3 | 1 | 1 | 4 |
| 6,000 | Shared-only global | 0 | 1 | 10 | 0 | 3 | 1 | 1 | 4 |

The sample shared event JSON payload is 117 bytes. In the 6,000-member synthetic case shared-only reduces update leaves from 12,007 to 10 (99.917% fewer leaves in this fixture), removes 12,000 per-user projection leaves and saves one full-member read. Dual mode is intentionally higher-write than legacy by two leaves: the event row and room-local event watermark. Shared-only global writes still include all canonical message, idempotency, room cursor, Phase 2 unread event/watermark, shared change event/watermark, and the persistent `shared_only_through_cursor` rollback barrier.

The four Laravel SQL queries are unchanged across the measured modes. The Phase 3 delta does not reduce SQL work. The former controller-level duplicate authorization read had already been removed before this work; a historical before/after SQL baseline was not captured, so no SQL reduction is claimed. Counts do not include database-driver protocol overhead or a real SQL server trace.

RTDB transaction operations are reported separately: each send still allocates the existing global cursor with one Firebase transaction and uses one atomic multipath update. RTDB get counts exclude that transaction's internal reads. No latency claims are made from the deterministic store. Laravel slow-send logs already separate lock wait and stage timings for sends over one second, but no Firebase publication or push-processing latency percentile was collected here.

## Redis lock verification

A temporary isolated Redis server ran on localhost port 16379; it was stopped after the checks. Forked Laravel processes called the actual `ChatService::locked()` method:

- Two 250 ms same-room critical sections took 0.779 s wall time, consistent with serialization.
- Two 250 ms different-room sections took 0.280 s, consistent with overlap.
- The actual configured 10-second `block()` timeout returned `Illuminate\\Contracts\\Cache\\LockTimeoutException` after 9.82 s.
- A one-second Redis lock was reacquired after 1.2 seconds.
- With Redis stopped, lock access failed with `RedisException`; the failure is not silently treated as permission to proceed.

This verifies lock primitive behavior, not concurrent Laravel HTTP workers sending to Firebase. Lock expiration while an RTDB publication is still in flight, Firebase timeout after successful commit, and concurrent membership/block/closure revocation against a real send were not exercised end to end. The lock remains a 120-second lease with a 10-second wait. Existing code rechecks room/member authorization inside the shared room lock, and block/removal/closure code uses the same room lock, but the real multi-worker ordering claim still needs an integration test using Redis and the RTDB Emulator. Same-room ordering is therefore not fully accepted under slow/ambiguous publication.

## Idempotency, atomicity, notification, and history

`room_requests/{room}/{uid}/{request}` remains in the same RTDB update as the canonical message, preserving duplicate retry identity. Existing API tests cover a committed send followed by queue failure and idempotent retry. The RTDB Emulator suite separately verifies multi-location atomicity and >500-event listener gap recovery. Neither test currently drives Laravel's `FirebaseChatStore` through a network timeout after a successful Emulator commit.

Message content remains only in RTDB. No old message paths are removed, no chat history is rewritten, and no automatic old-message deletion or expiry was added. New shared metadata is not a message store. Push outbox delivery remains as implemented; exact end-to-end FCM cost was not measured. Private-room member discovery and notification behavior remain on the legacy path.

The API's current mutation set includes send, reactions, and pins. Reaction/pin events share the new stream where enabled, and pins do not rewrite the unread message index. No user-facing deletion endpoint was found, so deletion is not claimed as integrated. Watch Together routes/state/transport were not moved to shared-only room events.

## Session lease audit

Both active client stream owners call `firebase/lease` independently: the room transcript stream includes `active_room_id`, and the account unread stream renews an account lease without a room. The server returns `refresh_after_seconds: 30`; each active owner therefore issues two refresh requests per minute. When both streams are active, the observed code path implies four lease requests per minute per client session (two access projection writes per refresh call), plus the initial token request on stream startup. Android and iOS now expose a per-stream `leaseRefreshRequestCount`; tests assert the first actual lease closure invocation is counted once.

This is an implementation-derived steady-state rate, not a production traffic measurement. Broader shared lease ownership remains deferred. Lease duration/security were not changed.

## Test results

- `php artisan test --filter=ChatApiTest`: **32 tests, 554 assertions, passed** (PHP 8.5 dependency deprecation notices). Includes dual/shared fanout measurements, mixed old/new sync selection, event ordering for message/reaction/pin, idempotent retry, unread regressions, push behavior, private invitations, and Watch Together-related existing API cases.
- `python3 tests/firebase/chat_rules_test.py`: **passed** against Firebase CLI 15.37.0, Node 24.22.0, Temurin Java 25.0.3, `demo-zostream`, localhost RTDB Emulator. CLI output confirmed it loaded `/Volumes/buannel/zostream-api/zostream/Library/firebase/database.rules.json`. Repository rules enforced authorization, denial cases, cancellation, atomic publication, and the >500-event window; no production project was contacted.
- Android `./gradlew :app:testDebugUnitTest :zoanalytics:testDebugUnitTest --offline`: **passed** after shared child listeners, exact sync-call assertions, and lease-driven listener detach.
- iOS `swift test --scratch-path /private/tmp/zostream-phase3-ios-build --cache-path /private/tmp/zostream-phase3-ios-cache`: **26 tests passed** (17 chat client, 9 playback SDK), including lease-driven listener detach and direct-message sync suppression.
- iOS app `python3 Tests/run_chat_offline_cache_checks.py`: **passed** for unread metadata without history prefetch, bounded room opening, paging, cached reopen, read acknowledgement, offline display, gap protection, account isolation, and revocation.
- `git diff --check`: passed before the final lease-counter and report edits; rerun as final hygiene.

The SDK request-count test observed one initial baseline sync, zero additional sync calls for one directly delivered new message and its matching shared `created` event, then one authorized sync for a reaction. It confirms the single-message path. Ten-message and 100-message bursts were not measured end to end; batching follows the event queue/coalescing code and remains to be tested under actual Firebase delivery timing. These checks do not establish foreground lifecycle during movie playback on physical devices, cross-device Firebase timing, or multi-worker send publication under real Firebase timeouts.

## Feature gates, deployment, rollback

Backend defaults in `config/services.php`:

- `CHAT_REALTIME_UNREAD_ENABLED=false` (existing Phase 2 default, unchanged).
- `CHAT_SHARED_ROOM_EVENTS_ENABLED=false`.
- `CHAT_SHARED_ROOM_EVENTS_ONLY=false`.
- `CHAT_SHARED_ROOM_EVENTS_COMPATIBILITY_VERIFIED=false`.
- `CHAT_SHARED_ROOM_EVENTS_PUBLICATION_SAFE=false`.

Rollout sequence: deploy the rules and backend first; keep gates off; release and verify upgraded Android/iOS clients; run dual mode and gather compatibility evidence; only then consider enabling shared-only for a deployment whose legacy clients are known not to require per-user projections. Do not set the compatibility attestation until every supported device population in the deployment can consume shared sync. Do not set the publication-safety attestation until multi-worker stale-publication races are verified. Do not enable shared-only based only on the sender protocol header or a room active-device sample.

Rollback: set `CHAT_SHARED_ROOM_EVENTS_ONLY=false` first to restore per-user projections while keeping shared events available, then set `CHAT_SHARED_ROOM_EVENTS_ENABLED=false`. Active SDK streams detach the shared listener on the next lease response. Upgraded clients merge persistent shared history with legacy projections; legacy clients whose cursor predates an interval of shared-only fanout get an explicit 409 and must upgrade/reopen from a current baseline. Phase 2 rollback remains `CHAT_REALTIME_UNREAD_ENABLED=false`; unread listeners observe this on their next lease refresh and fall back, bounded by the current 30-second renewal interval. No RTDB data rollback or deletion is needed.

## Final concurrency, compatibility, and acceptance status

Phase 3 acceptance is **not complete**. This turn did not create the requested disposable SQL database with authenticated Laravel HTTP workers or drive `FirebaseChatStore` writes concurrently against the RTDB Emulator. The earlier isolated Redis harness tested `ChatService::locked()` across forked Laravel processes only; it did not prove that a worker continuing after lock expiry cannot publish stale RTDB state. No fencing or RTDB conditional mutation protocol was added. The new `CHAT_SHARED_ROOM_EVENTS_PUBLICATION_SAFE` gate defaults false and prevents shared-only fanout retirement until this is resolved.

Still unverified end to end: same/different-room concurrent authenticated HTTP sends, duplicate request IDs in separate workers, concurrent mark-read/reaction/pin, send versus remove/block/closure/session revoke, 120-second lock expiry during delayed Firebase publication, Redis interruption during publication, pre-commit failure versus commit with lost HTTP response, and concurrent retry effects on push/unread/change-event rows. Existing in-memory ChatApiTest idempotency coverage, Emulator atomic-rule tests, and Redis primitive tests do not substitute for those checks.

Compatibility is improved but still conditional: shared-only requires explicit compatibility attestation, and stale legacy cursors now receive a 409 rather than silent event loss. The attestation cannot discover old devices automatically. Single-message sync suppression is tested on both SDKs; 10/100-message bursts and actual SDK transfer/request volume remain unmeasured. No production deployment is authorized by this report.

## Exact local verification environment and commands

All emulator work used loopback and `demo-zostream`; `firebase.json` loaded `Library/firebase/database.rules.json`. No production URL was used. Toolchain observed: Firebase CLI 15.37.0, Node 24.22.0, Temurin Java 25.0.3. The emulator was started with:

```sh
JAVA_HOME=/Library/Java/JavaVirtualMachines/temurin-25.jdk/Contents/Home \
PATH=/Library/Java/JavaVirtualMachines/temurin-25.jdk/Contents/Home/bin:$PATH \
/Users/remruata/.npm/_npx/211f5d87148fc84d/node_modules/.bin/firebase \
emulators:start --only database --project demo-zostream --config firebase.json
python3 tests/firebase/chat_rules_test.py
```

The first test invocation raced emulator startup and got connection refused; rerunning after CLI reported “All emulators ready” passed. Emulator and debug logs were stopped/removed after verification.

Other final suite commands:

```sh
php artisan test --filter=ChatApiTest
./gradlew :app:testDebugUnitTest :zoanalytics:testDebugUnitTest --offline
swift test --scratch-path /private/tmp/zostream-phase3-ios-build --cache-path /private/tmp/zostream-phase3-ios-cache
python3 Tests/run_chat_offline_cache_checks.py
```

Redis primitive checks used a disposable local Redis on `127.0.0.1:16379` with persistence disabled. Temporary scripts invoked the actual Laravel `ChatService::locked()` method from forked PHP processes and were removed after execution. Those commands measured only the lock behavior; they were not authenticated HTTP send workers and did not instantiate `FirebaseChatStore`.

## Phase 3 follow-up files

- Backend contract and safety gates: `app/Services/Chat/ChatService.php`, `app/Http/Controllers/Api/V4/ChatController.php`, and `config/services.php`.
- Client shared cursor, known-message sync, and lease rollback: `Library/android/zoanalytics/src/main/java/in/zostream/analytics/ChatFirebaseStream.kt`, `Library/android/zoanalytics/src/main/java/in/zostream/analytics/ZoChatClient.kt`, `Library/ios/Sources/ZoAnalytics/ChatFirebaseStream.swift`, and `Library/ios/Sources/ZoAnalytics/ZoChatClient.swift`.
- Regression and operation measurements: `tests/Feature/ChatApiTest.php`, Android `ChatRoomSwitchTest.kt`, and iOS `ChatClientTests.swift`.
- The existing native adapters and repository RTDB rules are in the working tree from the earlier Phase 3 implementation; their child-listener methods and read rules remain unchanged by this final follow-up.
