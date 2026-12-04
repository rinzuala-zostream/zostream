# Zo Stream Chat — Phase 2 Realtime Unread Implementation Report

**Prepared:** 2026-12-03  
**Status:** Phase 2 implementation and local RTDB security acceptance are verified. The feature remains disabled by default; no production deployment or live Firebase test was performed.  
**Scope:** Phase 2 realtime unread synchronization only. No deployment, commit, push, production Firebase write, history deletion, SQLite migration, or Windows transport change was performed.

## Implementation summary

Laravel now returns a protocol 1 unread baseline and authorized metadata paths only when both `X-Chat-Protocol: rtdb-2` and `CHAT_REALTIME_UNREAD_ENABLED=true` are present. The environment variable defaults to `false`; legacy requests retain the existing contract and Pusher compatibility. Android and iOS subscribe to room-local, body-free unread metadata and read-state records through the existing Firebase session source. Active realtime clients do not run their 60-second/5-minute unread summary poll. API reads remain for initial baselines, reconnect recovery, cursor gaps, membership changes, and explicit mark-as-read.

The implementation does not request message history to calculate unread counts. The room-level stream is one shared event per room mutation, not one event per member. Current message publication is under the existing same-room mutation lock, and the new event and sequence watermark are included in the same RTDB multi-location write as the canonical message/index updates.

## RTDB schema

For room `R`:

```text
chat_v1/rooms/R/state/unread_event_cursor = integer
chat_v1/rooms/R/unread_events/{20-digit-sequence} = {
  cursor: integer,
  message_id: string,
  sender_id: string,
  kind: "created" | "deleted",
  deleted: boolean
}
```

Events contain no message body, attachment, reply preview, or display name. The cursor is room-local; clients never subtract the global account cursor to infer a room count. On message send the room lock serializes cursor assignment and publication. Both the sequence value and the event row are part of the same atomic RTDB update as the message, so a failed update does not consume/publish a partial sequence.

Per-user authoritative snapshots use:

```text
chat_v1/unread_state/{uid}/{room} = {
  room_id, event_cursor, read_cursor, read_at, unread_count,
  first_unread_id, last_message_id, revision
}
```

`revision` increases monotonically on each snapshot. `user_rooms/{uid}` is observed to detect membership changes. No message content is added to that projection.

## Baseline and listener protocol

1. Clients restore cached unread badges immediately, then request `/unread` when the session starts or recovery is needed.
2. In realtime mode Laravel locks each eligible room, rechecks current authorization/membership, and reads the room-local event watermark, read cursor/timestamp, and authoritative unread count from the existing message index.
3. Laravel stores the per-user snapshot and returns `event_cursor`, `read_cursor`, `read_at`, `read_revision`, and metadata/read-state paths.
4. The client attaches an RTDB listener with `cursor > event_cursor`. A message published before listener attachment is therefore included by the initial listener value; a message published afterward produces a subsequent value. Same-room locking orders baseline acquisition against send and read mutations.
5. Clients sort and deduplicate by room-local cursor. Any cursor gap requests one coalesced authoritative baseline; the listener limit is 500 events. The baseline replaces local count and advances the watermark, bounding missed-range recovery without a request per message.
6. A reconnect triggers summary recovery. Permission-denied listeners, changed `user_rooms`, and room-level Firebase errors also trigger recovery; closed or revoked rooms are removed by the authoritative response.
7. Read endpoints retain the maximum prior read cursor and write state under the same room lock. Clients reject stale read revisions and apply a newer cross-device snapshot.

The unread index remains authoritative for baseline counts, preserving own-message exclusion and deleted-message behavior. Foreground events increment only for a different sender and messages beyond the baseline tail. Duplicate and delayed events are ignored by cursor. The current backend has no user-facing message deletion endpoint, but the event schema/client reducer handles `deleted` events if such a mutation is introduced under the same lock and atomic publication contract.

## Firebase rules

`Library/firebase/database.rules.json` adds read-only rules for:

- `chat_v1/user_rooms/{uid}`: authenticated matching UID with a live chat session lease.
- `chat_v1/unread_state/{uid}/{room}`: matching UID, live lease, active room, active membership, no user block, and valid room expiry/watch exception.
- `chat_v1/rooms/{room}/unread_events`: same active room, live lease, membership, block, and expiry conditions as the existing `messages` reader.

All new paths explicitly deny client writes. `unread_events` has `.indexOn: ["cursor"]`, and the user room/account projections retain cursor indexes. No read permission was granted at `chat_v1` or the database root. Existing custom-token and revocation checks remain in effect.

This was the initial report status. The repository rules subsequently passed the local Firebase RTDB Emulator authorization suite on `demo-zostream`; the rules remain undeployed.

## Client lifecycle and request behavior

Android uses `ChatFirebaseUnreadStream` from the shared `ZoChatClient` and the existing `ChatFirebaseSource`. iOS uses `ChatFirebaseUnreadStream` through the same SDK Firebase source as transcript streaming. Each unread stream authenticates once, has one renewal loop for its shared account listeners, and closes listeners/timers on logout, account change, or client close. It does not create one lease timer per room. An open transcript may have its own existing stream/lease loop concurrently.

Lease renewal uses the server's `refresh_after_seconds` value (default 30 seconds, clamped to 1–180 seconds). Expected rate is about 2 refresh requests/minute per active stream at the current 30-second grant. With an unread stream plus an open transcript stream, expected rate is about 4/minute for those two streams. The tests use mocked leases and establish lifecycle/dedup behavior; no live or Emulator request-rate measurement was performed.

| Client state | Unread API requests |
| --- | --- |
| Legacy/feature disabled | Existing 60-second disconnected / 5-minute connected summary polling remains |
| Realtime startup | One authoritative baseline request |
| Realtime steady foreground | No routine summary polling; room events update local badge state |
| Realtime reconnect, gap, or changed membership | Coalesced authoritative baseline recovery |
| Explicit mark-as-read | Existing read API operation; no per-message unread API call |

## Payload size

A representative event with a six-digit message ID and three-digit sender ID is 110–115 bytes as minified UTF-8 JSON including its 20-digit Firebase child key. This is a local serialization measurement, not a Firebase wire/billing measurement; actual transport framing, compression, and per-snapshot overhead are not included. No production workload measurement was performed.

## Modified files

- `app/Services/Chat/ChatService.php`: room-local event publication, baseline/read-state construction, gated unread contract, monotonic read state.
- `app/Http/Controllers/Api/V4/ChatController.php`: protocol header gate for upgraded unread clients.
- `config/services.php`: `CHAT_REALTIME_UNREAD_ENABLED`, false by default.
- `Library/firebase/database.rules.json`: narrow read-only metadata/session authorization and cursor indexes.
- `tests/Feature/ChatApiTest.php`: protocol gate, body-free sequence/baseline, monotonic read-state coverage.
- `Library/android/zoanalytics/.../ChatFirebaseUnreadStream.kt`: authenticated account listener, room event/read-state listeners, gap detection and backoff.
- `Library/android/zoanalytics/.../ZoChatClient.kt`: gated listener setup, state/event mapping, lifecycle cleanup.
- `Library/android/zoanalytics/.../ChatUnreadTracker.kt`: cached event/read timestamp state and polling suppression while realtime is active; empty-buffer regression fix.
- `Library/android/zoanalytics/src/test/.../ChatRoomSwitchTest.kt`: duplicate/gap/stale-revision/body-free listener test.
- `Library/ios/Sources/ZoAnalytics/ChatFirebaseStream.swift`: shared public room-path descriptor and unread listener lifecycle/backoff.
- `Library/ios/Sources/ZoAnalytics/ZoChatClient.swift`: gated listener setup, reconnect recovery, read-state conversion and cleanup.
- iOS app `Zo Stream/Pages/ChatView.swift`: summary descriptors, cached cursor/read timestamp, polling suppression, and stale read protection.
- `Library/ios/Tests/ZoAnalyticsTests/ChatClientTests.swift`: duplicate/gap/stale-revision/body-free stream test.

Existing unrelated working-tree files were left untouched.

## Test results

- `php artisan test --filter=ChatApiTest`: **32 tests, 554 assertions, no failures** (latest combined Phase 2/3 API suite). PHP 8.5 reports deprecation notices.
- `tests/firebase/chat_rules_test.py`: repository rules loaded and enforced in the local Emulator. Authorized/unauthorized, private/watch/closed/expired rooms, lease expiry/deletion, blocked/removed membership, writes, parent/root denial, account projection shape, listener cancellation, and atomic multi-location commit/rejection passed.
- Android full `:app:testDebugUnitTest --offline`: **122 tests, no failures**. The two `ChatDiskStoreTest` failures had one root cause: a guard treated a valid cached first-unread page as stale whenever metadata knew of newer messages, despite the cached page being marked as having a newer tail. The guard now rejects only a cache marked complete through the latest message; the latest-30, coverage and isolation assertions remain intact. The new rollback test also passes.
- `swift test` for `Library/ios`: **25 tests, no failures** (16 chat client, 9 playback SDK tests), including feature-flag rollback behavior.
- `python3 Tests/run_chat_offline_cache_checks.py` in the iOS app: **passed** after the latest SDK changes for unread metadata without history prefetch, bounded room opening, one page per scroll, cached reopen, read acknowledgement, offline display, gap protection, account isolation and revocation.
- Logout now deletes that session's Firebase access lease using the same session/device hash as the lease grant. A Laravel test verifies the exact metadata write with a mocked store, so the test makes no Firebase connection. If Firebase is temporarily unavailable, the lease still expires within 90 seconds.
- Android and iOS honor `realtime_unread_enabled=false` on the next lease refresh, close unread listeners/timers, request a summary refresh, and return to legacy polling. Rollback is bounded by the refresh interval (currently 30 seconds), not immediate when the environment variable changes.
- `Library/firebase/database.rules.json`: parsed successfully and passed the listed Emulator authorization cases.

The emulator test verifies RTDB multi-location atomicity, but does not simulate concurrent requests from separate Laravel workers sharing Firebase and Redis. Real-device Firebase SDK timing, multi-device read timing, and movie-playback foreground lifecycle remain staged integration checks. The backend has no user-facing message deletion endpoint; the `deleted` reducer is compatibility support only, and deletion publication is not claimed as implemented.

## Emulator verification (completed locally)

The local toolchain was verified: Node v24.22.0, Firebase CLI 15.37.0, and Temurin Java 25.0.3. The system default Java 17 was rejected by the CLI, so the emulator was started with Java 25 and `--project demo-zostream --config firebase.json`. CLI output confirmed the loaded rules path was `/Volumes/buannel/zostream-api/zostream/Library/firebase/database.rules.json`. The emulator used localhost and demo mode and was stopped after testing; no production project or database was contacted.

The Python test loads the actual repository rules, seeds disposable Emulator data, and verifies the full security cases above. A public `warning` read succeeds while `chat_v1` root reads fail, demonstrating that the emulator enforced the loaded rules rather than a default open policy. An active SSE listener also received cancellation after membership revocation.

## Gate, rollout, and rollback

The backend defaults realtime unread off. Both the environment feature flag and `X-Chat-Protocol: rtdb-2` are required; older clients keep their current response and polling behavior. The local Emulator authorization and reconnect/membership checks passed. Keep the feature flag disabled until staged real-worker, device, playback lifecycle, and multi-device verification passes; do not retire legacy event projections as part of this phase.

Rollback is to set `CHAT_REALTIME_UNREAD_ENABLED=false`; connected unread streams close and clients recover into legacy polling on the next lease refresh (currently 30 seconds). No live data migration or deletion rollback is needed. The new `unread_state` records are server-owned derived snapshots and existing messages/history remain untouched.

## Acceptance status

Phase 2 implementation and local Emulator security acceptance are complete. Realtime unread remains intentionally gated off until staged testing verifies behavior with real Laravel workers, Redis locking, Firebase SDKs, app foreground/playback lifecycle and multiple devices. Those production-like checks are outside the local Emulator suite.
