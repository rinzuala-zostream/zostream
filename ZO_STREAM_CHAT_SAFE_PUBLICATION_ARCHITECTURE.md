# Zo Stream Chat — Safe Publication Architecture

**Date:** 2026-12-03  
**Status:** Design and feasibility assessment; no production migration is implemented.  
**Decision:** Keep every production feature gate false. The room-root conditional Rules proof is a useful primitive, but the production design needs a narrower, audited room mutation contract and a measured Rules evaluation cost before implementation.

## 1. Recommendation

Use an **append-only room publication commit inside the existing `chat_v1/rooms/{room}` subtree**, guarded by a room-local expected-version rule. Preserve `rooms/{room}/messages/{messageId}` as the canonical history path. Put only room correctness data needed to accept one mutation under that subtree. Make per-account notifications, account invalidations, and convenience indexes recoverable projections keyed by the room commit ID.

The authoritative mutation is a single RTDB multipath update rooted at the room. Its `.write` decision is evaluated by Firebase Rules against both current `data` and proposed `newData`. It must advance exactly one room version and include a complete commit envelope and the canonical record (or the complete reaction/pin/moderation change). A stale update fails at Firebase even if its Laravel worker resumes after a Redis lease expires. Redis remains a contention optimization only; it is no longer a correctness fence.

This design is feasible in principle and fits the existing canonical message location, but **the current POC does not yet prove the full production rule contract**. In particular, exact changed-field allowlists, history immutability, actor authorization after a concurrent revoke, the production-sized room-rule evaluation cost, ambiguous API response recovery, and safe maintenance identities still need targeted emulator tests. Do not enable the gates until that acceptance suite passes.

Do not make the entire `chat_v1` tree the guarded parent: it would put unrelated users/rooms under one rule condition and creates excessive authorization coupling. Do not transact on the room root using the Admin transaction API: that would read/rewrite a subtree containing message history. The proposal uses a Rules-checked multipath update, not a full-history client read or transaction.

## 2. Existing facts and constraints

- `ChatService::send()` currently reads room/member authorization and request mapping, allocates a global ID with `nextCursor()`, reads members for legacy fanout/private notifications, and performs an unconditional multi-location update. The room Redis lock expires; it cannot stop an already-issued Firebase request. See [ChatService.php](app/Services/Chat/ChatService.php:294) and [FirebaseChatStore.php](app/Services/Chat/FirebaseChatStore.php:1).
- Current relevant paths include canonical messages, room state, members, blocks, pins, room-local unread/change events, `room_requests`, `reads`, `unread_state`, `user_rooms`, `user_sync_events`, `user_account_events`, `room_message_index`, `push_outbox`, and `private_expiries`. Current rules authorize client message and metadata reads based on session lease, room active state, membership, block, and expiry. See [database.rules.json](Library/firebase/database.rules.json:60).
- Reactions and pins are implemented. There is no user-facing message deletion endpoint in the inspected API; deletion support in clients is not evidence of a server deletion path. Watch Together rooms have a deliberate expiration exception and must retain it.
- The preceding local POC upgraded to `kreait/firebase-php` 8.6.0 and `firebase/php-jwt` 7.2.2. It used native emulator auth without a service account, proved a valid CAS update, stale/incomplete rejection, ordinary identity rejection, unrestricted Admin bypass, and one-winner behavior for two writers. The prior HTTP fault injection reproduced a lease-expiry stale publication. Detailed observations and limits are in [the POC report](ZO_STREAM_CHAT_PUBLICATION_SAFETY_POC_REPORT.md).
- The final lockfile changes eight package versions within this dependency path; the root JWT constraint permits 6.11+ and 7.0.2+. SDK 8.6 supports the repository PHP 8.4 target. The host PHP 8.5 platform check reports the pre-existing `nette/schema` PHP upper bound, and Composer audit still reports existing advisories. The full suite has one unrelated `NewEpisodeNotificationTest` failure from the SQLite fixture missing `episodes.ppv_gst_enabled`, plus one risky-test report. No unrelated dependency cleanup is included here.

## 3. Target RTDB layout and ownership

Existing canonical message IDs and the message path stay unchanged. The schema below is an additive target; it is not deployed.

```text
chat_v1/
  rooms/{room}/
    state/
      active, can_send, room_type, expires_at, watch_active, ...
      mutation_version: integer                 # CAS head for room mutations
      last_message_id: string                   # existing global ID
      sync_cursor: integer                      # existing global mutation cursor
      unread_event_cursor: integer              # existing body-free unread stream
      change_event_cursor: integer              # existing body-free shared stream
    members/{uid}/...                            # room authorization source
    blocked/{uid}/...                            # existing blocked projection
    messages/{globalMessageId}/...               # canonical bodies; never relocated
    message_index/{20-digitGlobalCursor}/...      # small derived count/search metadata
    requests/{uid}/{clientOperationId}/           # message ID + request digest + commit version
    unread_events/{20-digitRoomSequence}/...      # body-free authoritative unread event
    change_events/{20-digitGlobalCursor}/...       # body-free shared sync event
    read_state/{uid}/                             # cursor + monotonic revision, room-scoped
    pins/{messageId}: true                        # current pin projection
    blocks/{uid}/...                              # alias/compatibility during migration
    commits/{20-digitRoomVersion}/                 # compact durable mutation envelope
    publication_outbox/{commitId}/...              # one durable dispatcher record per commit
    projection_checkpoints/{projection}/...        # worker checkpoints, server-only
  user_rooms/{uid}/{room}: true                    # derived room-list projection
  user_account_events/{uid}/{globalCursor}/...     # derived launcher invalidation
  user_sync_events/{uid}/{room}/{globalCursor}/... # legacy compatibility projection
  push_outbox/{id}/...                             # legacy dispatcher during migration
  access/{uid}/{sessionId}/...                     # independent session lease authority
  last_cursor: integer                             # existing global message ID allocator
```

### Path authority and consistency table

| Data | Authority / writer | Required consistency | Target handling and rules |
|---|---|---|---|
| `rooms/R/messages` | Room commit protocol; publisher identity only | Message and room commit must be atomic; body immutable after create except explicitly supported mutation fields | Keep path and IDs. Room-root conditional `.write`; message `.validate` rejects deletion and immutable-field changes. Existing member/session read rule remains. Index on `cursor` remains. |
| `rooms/R/state` | Room mutation protocol; moderation identity for state-only changes | Mutation version and relevant state changes cannot be stale; `sync_cursor`/event cursors never decrease | Guard expected version; typed field validation. Expiry and Watch Together exception tested. |
| `rooms/R/members`, `blocked` | Membership/moderation protocol | Revocation, block, active flag, and send permission commit together; future message commit checks current member authorization | Dedicated membership/moderation identity; same version/CAS boundary. Client read access only to authorized membership view; no client writes. |
| `rooms/R/requests` | Send publisher | Request ID maps once to a message and digest; duplicate retry returns original | Move legacy `room_requests/R/U/key` additively. Include mapping in the message commit. Validate absence at expected state and mapping equality in `newData`. Legacy readers dual-read during migration. |
| `rooms/R/unread_events`, unread watermark | Send/deletion publisher (deletion only if endpoint is later added) | Every committed supported message create has exactly one event; no sequence collision/gap caused by rejected writes | Co-commit with message and version. Keep existing authorized body-free listener contract; update rules for old/new paths during migration. |
| `rooms/R/change_events`, change watermark | Message/reaction/pin/moderation publishers | Every supported sync mutation is recoverable in order | Co-commit when client sync depends on it. Existing per-user fanout is compatibility projection only after cutover proof. |
| `rooms/R/read_state/U` | Sync/read-state publisher, actor bound to API auth | Cursor and revision monotonic; cannot read past current room high-water; actor must remain active | Rules-checked per-user leaf write/CAS. It need not increment the room message version if it has an independently tested compare-and-advance rule. Read state is room-local to retain the existing access boundary. |
| `rooms/R/message_index` | Projection worker from commit stream | May lag only within stated badge/API staleness; idempotent by global cursor | Derived. Keep current index as fallback until reconciled; `ChatMessageIndex` must not become authoritative. No message bodies in this index. |
| `rooms/R/commits` | Room publisher | Durable, ordered record sufficient to reconstruct every derived path | Commit envelope is written atomically with primary mutation. No body duplication; record includes mutation ID, actor, kind, global cursor, room version, request key/hash when relevant, changed message ID and projection intent. Define metadata retention/backup before enabling; never delete history. |
| `rooms/R/publication_outbox` | Publisher + dispatcher | At-least-once dispatch; no lost notification intent after accepted message | Durable one-per-commit intent in same atomic update. Dispatcher idempotency key is commit ID. FCM delivery itself remains at-least-once/best-effort, not exactly once. |
| `user_rooms/U`, `user_account_events/U`, `user_sync_events/U/R` | Projection workers and membership service | Rebuildable; auth decisions never depend on projection freshness | Derived and replayable from authoritative room state/commit stream. Account invalidation can be coalesced; legacy per-user stream remains during compatibility window. Rules retain per-account reads. |
| `private_expiries` | Expiry index / maintenance | It may schedule closure, but is not the access authority | Derived index. Every access and commit checks room `active`/`expires_at`/Watch Together exception from room state. Maintenance closure uses same versioned room mutation. |
| `access/U/session` | Session grant/revocation service | Revocation immediately denies new authorized reads/writes under rules | Separate authority because it spans rooms and is session-specific. Rules check current lease and revocation marker. Never let a projection recreate a revoked lease. |

The main room tree still grows with preserved message history. A room-root rule must not require shipping that tree to Laravel. However, use of `data`/`newData` at the room ancestor may increase Firebase Rules evaluation work as history grows. That cost is not established by the small POC; emulator load tests at production-like room sizes and Firebase staging measurements are a release gate. If Rules evaluation at the room ancestor scales poorly, this exact design fails its performance budget; moving the guard above all rooms is not an acceptable workaround.

## 4. Architecture alternatives

Relative operation counts below are design estimates; the only measured figures are explicitly marked in §10.

| Design | Stale-worker protection / atomicity | Bandwidth, CPU, SQL and Firebase operations | Client/history compatibility | Decision |
|---|---|---|---|---|
| **A. Room-centric Rules CAS** | Strong for paths in the guarded room subtree. Firebase rejects stale `mutation_version`. Authorization can be checked against current room/member state at commit. External account projections are not atomic and must be derived. | One conditional multipath write after current required reads. Room rule evaluation may grow with room subtree; no history download to Laravel. No additional SQL; retries cost another small read/write attempt. | Preserves canonical message path, IDs, direct RTDB listener, latest-30 query and history. New room-local request/read/event paths need compatibility bridges. | **Recommended target, gated by production-like rules benchmark and complete changed-path validation.** |
| **B. Existing paths under common ancestor Rules CAS** | Could atomically cover existing roots only if they share the guarded ancestor. A guard at `chat_v1` would encompass all users, rooms, histories, leases and projections; a room-local ancestor cannot see sibling roots as one `newData` mutation. | Potentially huge rule context and contention/coupling; ordinary operation still one update, but authorization and evaluation fan out across unrelated data. No reasonable per-room isolation. | Avoids path move, but global root rule changes interact with unrelated systems and migrations. | **Reject.** Does not provide a safe room-scoped boundary without broad root ownership. |
| **C. Compact authoritative commit journal plus derived projections** | A journal record alone can be CAS-guarded, but canonical message visibility and journal would not be atomic if they are separate paths. For immediate existing message listeners they must be in the same guarded room update. Therefore combine it with A: the journal is a durable commit envelope, not an independent commit server. | Adds one compact commit and outbox leaf, then async projection writes. Removes member-count-dependent writes from the request path; total work remains for projection workers. Room-level journal is naturally ordered/replayable. | Preserves existing canonical path if message and journal co-commit. No full history rewrite. | **Use as part of A**, not as a standalone two-step protocol. |
| **D. Compact RTDB transaction then unconditional sibling update** | Not safe: a transaction can advance a control node, then a delayed worker can still write stale siblings unless the sibling write is also conditioned by Firebase. | Adds at least one transaction plus update; retry/ambiguous-commit recovery complicated. | Can retain paths but leaves the race. | **Reject.** A Redis ownership check or transaction-before-write is not a boundary. |
| **E. MySQL transaction/message journal** | Can provide SQL transaction ordering if MySQL owns the message commit. | Adds database writes and new authority, but violates the RTDB-only canonical message requirement and adds a cross-store delivery projection. | Requires a message migration and history/read compatibility. | **Reject by stated constraint.** |

## 5. Restricted writer and Rules model

The installed PHP SDK exposes `withDatabaseAuthVariableOverride()` and native RTDB Emulator support. The override is a server-created identity; the SDK API must never issue its privileged token to clients. The existing POC proves a restricted identity can be rejected by Rules on a stale room version. It also confirmed an unrestricted owner/Admin writer bypasses Rules, so merely adding a rule is not enforcement.

### Identities

- **`chat-room-publisher`**: send, reaction, pin, and only other user-visible room mutations that have been audited and modeled. No access/lease writes, unrelated Firebase roots, config, or destructive history operations.
- **`chat-membership-moderator`**: invite acceptance, membership changes, block/ban, room closure/expiry, and moderation. It may change only authorization/state and corresponding commit/invalidation metadata. Where a room action also creates a message, use the same CAS contract and actor authorization.
- **`chat-read-state-writer`**: monotonic per-room cursor/revision advances only; no message content or membership writes.
- **`chat-projection-worker`**: idempotent derived writes to account indexes, legacy sync fanout, push dispatch status, and message-index metadata. It cannot write canonical messages, room version, member authorization, or request mappings.
- **`chat-session-service`**: per-session access grant/revocation only. Cannot publish room content.
- **`chat-maintenance`**: bounded private-room expiry and repair operations through the same versioned mutation envelope, not an unrestricted bypass.

Exact Firebase identities/claims should be generated per short-lived server operation and not stored in environment strings that can be copied to mobile builds. Grant no ordinary-client writes under `rooms/R`; keep client `.write` false. Each identity rule should both pin a known publisher UID and limit its path and mutation class. Because auth variable override provides a service identity rather than the end-user identity, the commit envelope includes server-derived `actor_uid` and `session_id`; Rules checks that the old room state has that active member, send permission, no applicable block, active room, and correct room expiry/Watch Together exception. It also checks `root.child('chat_v1/access').child(actor_uid).child(session_id)` is unexpired and not revoked. This is a read predicate against the separate session authority, not an atomic write to that path. If the current grant/revocation representation cannot support this check, the architecture cannot claim session-revocation fencing. Laravel must recheck SQL user state and token state immediately before building the commit. The Rules check is the last room-state fence; it does not replace Laravel validation.

Do not infer that a role string inside a writable payload makes an actor privileged. Moderation checks require a server-signed/publisher-only mutation class and current authorized moderator/creator state. Rules must be tested against omitted `mutation_version`, omitted commit, omitted unread/change event, mismatched message/request IDs, attempts to restore membership, attempts to change immutable message fields, deletion of old messages, and writes to unrelated room paths.

### Prevent Admin bypass by construction

1. Split the current generic `FirebaseChatStore` into explicit restricted adapters by capability; production chat services receive only their capability adapter.
2. Do not expose `createDatabase()` or an unrestricted Factory from the chat container. Keep an administrative SDK factory in a separate binding with explicit allowlist and review logging.
3. Add a static/runtime guard: chat publication config rejects emulator/prod initialization without a restricted identity, and production bootstrap fails closed if `chat_*_writer` configuration is absent. Never fallback to owner credentials after Rules rejection.
4. Audit `ChatService`, `ChatMessageIndex`, `MaintainChat`, `DeliverChatPush`, `ChatController` lease/report/heartbeat paths, `TokenController` session grant/revoke, moderation, reactions/pins, cursor allocation, backfill and maintenance. Assign every write an identity/path policy. The existing `nextCursor()` transaction on `chat_v1/last_cursor` must be limited to the cursor allocator identity and must not be used as a substitute for room CAS.
5. CI tests inspect service container bindings and fail if any listed chat writer receives an unrestricted store. Runtime logs record identity class and mutation ID, never credentials or message bodies.

Global cursor allocation is a separate unique-ID transaction. To keep message IDs increasing within a room despite CAS retries, allocate immediately before each attempt and allocate a fresh cursor after a stale rejection; a rejected attempt may leave a cursor gap. Only the winner's record becomes visible. Do not reuse a stale worker's previously reserved ID after another version has committed. Measure cross-room contention on `last_cursor`; replacing it is a separate global-ID compatibility decision.

## 6. Conditional room publication protocol

### Normal send

1. Authenticate the API token/session; resolve `actor_uid` from middleware, not request JSON. Check SQL account status, rate limit, content policy, request shape and any catalog/reply references.
2. Read current room state/member and relevant block/ban state. Check room active, `can_send`, private expiry, Watch Together exception, and current session lease. This is early validation only; Firebase will repeat the room-state predicates atomically.
3. Read `rooms/R/requests/U/op_id`. If committed, compare stored request digest with normalized request. Same digest returns the original canonical message; different digest returns conflict. No new cursor is allocated on this path.
4. Allocate a global message cursor and build the existing canonical message ID and server-owned record. Read the expected `mutation_version` and the minimal current state needed to build a valid mutation. Do not read message history or the full member collection for a global-room send.
5. Build one room-relative patch: `state/mutation_version = expected + 1`; `commits/{version}`; `messages/{globalId}`; `requests/{uid}/{opId}` with message ID + digest; `state/last_message_id` and monotonic `state/sync_cursor`; required room-local unread event/watermark; required change event/watermark; durable room publication outbox intent. Any projection needed for immediate message visibility stays in this patch. External per-user projections do not.
6. Send one multipath update through `chat-room-publisher`. Firebase Rules compare `data.state.mutation_version` to the supplied expected version and require `newData` exactly one version higher; check commit metadata, actor membership/permission, state active/expiry, message/request ID consistency, and required event/outbox siblings. A `.write` at the common room ancestor is the condition boundary. `.validate` rules must preserve immutable body/history and reject deletion or unknown correctness-critical changes.
7. On accept, return the canonical message response. Direct RTDB room listeners immediately see the existing message path. Projection workers consume the durable commit/outbox after the API response; an online legacy projection may continue temporarily during compatibility mode, but it must be idempotent and cannot change authority.
8. On permission denied, read the request mapping first. If it exists with the matching digest, another concurrent request committed: return that message. Otherwise reload room/member/permission state. If revoked/blocked/closed/expired, return the existing authorization error. If still allowed, allocate a fresh global cursor, rebuild all state-derived fields, and retry at most twice (three total attempts). Persistent conflict returns retryable 409/503; it must not fall back to unconditional update.
9. If network timeout makes commit outcome ambiguous, query the request mapping. Matching digest means the atomic commit succeeded; return that canonical message. If absent, read current version and retry using a fresh cursor after authorization recheck. If Firebase is unavailable, return retryable failure and let the same request ID converge later. Never claim “not committed” solely from a transport exception.
10. The API acknowledgment is separate from push delivery. The durable `publication_outbox/{commitId}` guarantees retryable intent. A worker claims/leases the item, loads current recipient eligibility/read cursor as needed, performs FCM, and writes an idempotent completion marker. FCM may duplicate after an ambiguous provider response; exactly-once delivery is not claimed. A failed queue dispatch cannot erase the RTDB intent.

### Why a stale worker is stopped

Worker A builds against version `n`; its Redis lock expires while its RTDB request is delayed. Worker B writes the complete mutation and advances the room to `n+1`. A's request reaches Firebase later with expected version `n`; the Rules expression compares against the then-current `data` and rejects the whole atomic update. It cannot regress a cursor or leave a message/event sibling behind. A must re-read and reauthorize, then either return B's matching idempotent result or construct a new publication at `n+1` with a fresh ID. The Redis lease is no longer part of this proof.

### Required rule shape (illustrative, not deployable code)

```text
auth.uid == 'chat-room-publisher'
&& newData.child('state/mutation_version').val()
   == data.child('state/mutation_version').val() + 1
&& commit.expected_version == data.state.mutation_version
&& commit.version == newData.state.mutation_version
&& commit.actor_uid resolves to an active, allowed member in current data
&& root.access[commit.actor_uid][commit.session_id].expires_at > now
&& data.state.active == true
&& (not expired OR room is an active Watch Together room)
&& required message/request/event/outbox nodes exist and agree with commit
&& request mapping did not exist in old data
```

The deployed expression must use RTDB Rules syntax and exact paths. This sketch intentionally omits syntax that must be emulator-validated. A Rule at the room root cannot protect `user_account_events/U`, `push_outbox` at the root, or other sibling branches; those stay outside and are projections. No new publisher is approved until Rules also enforce old/new allowed-path invariants and root `.write` does not permit message-history replacement.

## 7. Read-state, membership and moderation protocols

### Mark as read

Keep read cursor in `rooms/R/read_state/U`, not in every message. A dedicated restricted writer can use a leaf-scoped conditional update requiring: current active room/member/session; `new.cursor >= data.cursor`; `new.revision == data.revision + 1`; requested cursor no greater than the room's current committed message cursor; unchanged account/room key. For concurrent calls, lower stale writes are rejected and the caller rereads; a higher cursor always wins. Only a changed cursor advances `read_at`; repeated equal cursor is idempotent. This read leaf does not need the send room version and therefore avoids making every reader contend with message sends.

Unread event sequence and room mutation version remain separate: `mutation_version` orders every accepted room mutation; `unread_event_cursor` increments only for unread-relevant events; `change_event_cursor` increments only for shared sync events; global message IDs remain canonical message keys/cursors. Rules require event watermarks to be monotonic and every required event row to match the accepted commit. Gaps in global IDs are allowed; room event sequences have no gaps on rejected updates.

### Membership, block, ban, close and expiry

Use the same room version boundary for room-local authorization changes. A moderator request rechecks the SQL role and current room/member state, then atomically updates membership/block/ban/room active fields, a commit envelope, monotonic `sync_cursor`, and relevant change/account invalidation intent. A competing send either commits first (then moderation is next version) or moderation commits first (then the send's old version and current member check fail). Block behavior must match existing semantics and preserve the rule that blocked users cannot keep a message stream. Unblock must not reactivate a removed/banned member implicitly; model block and active membership independently.

Private-room expiry is validated against room `state.expires_at` at commit, with the existing Watch Together exception (`watch_active`). `private_expiries` is only a scheduler index. `MaintainChat` publishes closure with the next version and a maintenance identity. If it races a send, only one version wins; the loser reloads and re-evaluates. Session revoke remains a separate access-tree write; Rules read that live path so a revocation cancels future access. In-flight already-accepted messages are ordered before revocation's observed state; define and test the exact session-level linearization policy.

## 8. Derived projections and fanout

| Existing path | Proposal | Source and guarantees |
|---|---|---|
| `room_message_index/R` | Derived room-local projection, retain old data during migration | Replay `commits` in room version order; upsert by global message cursor; store sender/deleted only. Exact badge baseline may be stale until projection checkpoint catches up; realtime unread event is immediate. Compare API unread against full projection at canary. |
| `user_sync_events/U/R` | Legacy compatibility projection | Derive from commit records. Idempotency key `(room, roomVersion, uid)`; persist projection checkpoint and retry. Keep dual reads/fanout until minimum supported client and cursor barriers are proven. For large global rooms, retire only after compatibility attestation. |
| `user_account_events/U` | Coalesced invalidation projection | Source is room commit plus membership changes. Multiple room invalidations can be coalesced to latest cursor; client treats it as “refresh summary,” not a message. `user_rooms` membership projection lets the account worker find rooms. Reconciliation compares membership source and account list. |
| `user_rooms/U` | Derived room-list projection, authorization is never based on this path | Membership commit/outbox drives upsert/remove; periodic reconciliation repairs misses. Room `members/U` and live session remain authority for reads/writes. |
| `unread_state/U/R` | Move/alias to `rooms/R/read_state/U` plus small summary projection | Room-local state is primary for cursor authorization and monotonicity. Account summary can lag; initial baseline/reconnect API reads reconcile. Never expose another user's read state. |
| `push_outbox` | Move durable intent inside room commit; keep current root outbox as projection during cutover | Commit source creates one record per message/mutation requiring notification. Worker claims by commit key, checks recipient's current room membership and read cursor, then sends. Retry is idempotent at Zo Stream's job state; provider delivery can still duplicate. |

An asynchronous projection does not remove work; it moves it off the request path and adds queue delay, checkpoints, retries, and reconciliation. Room-local commit/outbox cardinality grows with accepted messages. Keep event payloads metadata-only, do not duplicate message bodies in a journal, and do not expire canonical messages. Define retention/backup for processed metadata separately from message retention, with explicit operator policy and restore tests.

## 9. Realtime unread/change synchronization

- Message body remains delivered directly from `rooms/R/messages`; opening a room still downloads only the latest 30 and pagination remains unchanged.
- Every accepted created message in realtime unread mode includes exactly one room unread event and the next unread watermark in the same room CAS update. A rejected CAS changes neither.
- Change events use their own room-local counter and carry only event kind, global cursor/message ID, revision, and commit ID. Legacy `user_sync_events` can be derived from the same commit. Client API sync is used for event gap/body reconciliation, not every normally received message.
- Baseline acquisition captures unread count/read cursor/event watermark at a stable room version. Attach listener after baseline, then reconcile from the returned watermark; if events arrived between baseline and attachment, retained child events recover them. On reconnect, fetch bounded pages; if more than the listener window accumulate, continue paginated recovery until caught up rather than increasing an unbounded listener limit.
- Coalesce recovery requests per `(account, room, targetCursor)`. A single in-flight recovery drains pages; events received during recovery raise the target watermark, not spawn parallel API loops. Reject stale snapshots whose room version/read revision is below cached state. Badge counts are monotonic only where the API count semantics guarantee it; cursor/revision monotonicity is mandatory.
- Mark-as-read uses the independent monotonic read leaf above. Cross-device readers observe that leaf. A mark-as-read racing a message may validly include or exclude the new message based on the exact selected global cursor; it cannot move backwards. Concurrent calls converge to the maximum accepted cursor.
- Listener authorization remains equivalent to current message reads: valid unexpired lease, active room/member, not blocked, private expiry except Watch Together. Revocation/closure causes Firebase cancellation for future events. Clients detach promptly on cancellation and stop presenting protected live state as authorized. Existing local cache follows the current offline/account-isolation policy; this design does not silently delete cached history.

## 10. Performance budget and estimates

### Current measured in-memory baseline

Phase 3's deterministic `ChatApiTest` matrix measured one plain-text global send with Phase 2 enabled. Counts are not Firebase network measurements. Legacy mode: 4 RTDB gets, 1 global cursor transaction, 1 multipath update, 4 SQL queries, and update leaves `7 + 2 × active_members` (12,007 leaves at 6,000 members). Shared-only mode: 3 RTDB gets, 1 global cursor transaction, 1 multipath update, 4 SQL queries, 10 leaves at each tested size, no full member collection read, and no per-member event leaves. The 117-byte shared event sample is synthetic. See [Phase 3 report](ZO_STREAM_CHAT_PHASE_3_BACKEND_OPTIMIZATION_REPORT.md:70).

### Proposed ordinary global send, after CAS retry and projection cutover

| Active members | SQL query estimate | RTDB GETs | Transactions | Conditional room writes | Full member reads in request | Per-member writes in request | Serialized publication payload estimate | Projection work |
|---:|---:|---:|---:|---:|---:|---:|---|---|
| 2 | 4 unchanged | 3–4 (room/member + idempotency; combine/cache only if proven safe) | 1 global ID allocation | 1 | 0 | 0 | Constant in member/history count; message + request + commit + unread/change + outbox, likely near current shared-only payload plus envelope (measure) | One commit consumer; account/push projections as needed |
| 20 | 4 unchanged | 3–4 | 1 | 1 | 0 | 0 | Same asymptotic size | Same; notification recipient work may scale |
| 100 | 4 unchanged | 3–4 | 1 | 1 | 0 | 0 | Same asymptotic size | Same; notification recipient work may scale |
| 1,000 | 4 unchanged | 3–4 | 1 | 1 | 0 | 0 | Same network payload target; Rules evaluation cost at room root must be benchmarked | Same; projection backlog monitored |
| 6,000 | 4 unchanged | 3–4 | 1 | 1 | 0 | 0 | Same network payload target; no member-list or history bytes sent by API | Same; do not fan out global sync events per member |

The `3–4` GET range is an estimate from the current 3-GET shared-only path plus request mapping/current version reads if they cannot be merged. A targeted RTDB `get` at room `state` may combine fields; cache cannot replace commit-time Rules checks. Proposed ordinary send has one conditional room write and no transaction at the room/history node; it retains the existing single global ID transaction. CAS conflicts cause bounded extra reads and one conditional write per retry, at most two retries. No queue removes projection workload: total projection leaves remain O(recipients) when individual push or legacy sync is required. The global room send path is O(1) in member count after legacy fanout retirement.

| Cost | Current legacy | Current shared-only global | Proposed target |
|---|---:|---:|---:|
| API RTDB `get` | 4 | 3 | 3–4 estimated |
| Global cursor transaction | 1 | 1 | 1 retained; fresh cursor after failed CAS |
| Send multipath writes | 1 unconditional | 1 unconditional | 1 Rules-conditional room multipath update |
| Room history transaction/download | 0 | 0 | 0 |
| Request-path member collection read | 1 | 0 | 0 for global send |
| Request-path event fanout writes | 2 × members | 0 | 0 |
| Canonical messages + metadata leaves | `7 + 2M` | 10 | Estimated 10–14 plus request/commit/outbox envelope fields; measure exact serialized JSON |
| SQL | 4 synthetic/instrumented | 4 | 4 estimate; no SQL message write |

Bandwidth to clients remains latest-30 body history plus compact event/read metadata. Firebase's server-side Rules evaluation may inspect room-root data; this is not network download to Laravel but may be a server cost/latency factor. Benchmark 6,000-member room with realistic history sizes, p50/p95/p99, rule evaluation metrics, payload bytes, and storage growth before deciding. Request lock contention falls because Redis is no longer the safety boundary, but per-room CAS conflicts can increase retries during bursts. Track retry ratio and return backpressure rather than unbounded loops.

## 11. Feasibility evidence and test status

### Previously executed, actual local Emulator evidence

The preceding POC was run against `demo-zostream` and the Firebase RTDB Emulator using SDK 8.6.0 with no credentials. It observed: current version accepted; stale version rejected; omitted version guard rejected; omitted required event rejected; ordinary identity rejected; rejected writes left no stale/incomplete siblings; unrestricted Admin owner bypassed Rules; two concurrent PHP writer processes yielded one accepted and one rejected publication with a consistent winning event. The final local probe measured the 336-byte valid update at 5.73 ms and the 338-byte stale rejection at 12.38 ms (one local sample each; not percentiles). See [POC evidence](ZO_STREAM_CHAT_PUBLICATION_SAFETY_POC_REPORT.md:52).

The actual four-worker API fault injection also delayed worker A beyond a two-second Redis lease, let worker B commit, then resumed A. Both canonical messages and both request mappings remained, but `last_message_id`/`sync_cursor` regressed to A and two sends produced only one unread-event row/cursor advance. This is empirical evidence for the race and the need for Firebase-side CAS.

### Required additional tests before implementation approval

| Scenario | Evidence in current emulator proof | Targeted acceptance test still required |
|---|---|---|
| Valid/stale/incomplete publication, atomic sibling rejection | Passed for isolated POC room/version/event/message | Repeat against exact proposed schema, all mandatory fields, immutable-history validation, and unknown-path rejection |
| Concurrent same-version send | Two SDK processes: one accept, one reject | Run with real message/request/unread/change/outbox fields and verify bounded retry yields two ordered successful requests |
| Duplicate request prevention | Existing API idempotent request test and prior concurrent identical-ID HTTP test passed | Rules-level duplicate mapping rejection, same hash returns existing message, different hash returns conflict; timeout-after-commit API retry |
| Actor revoke/block/room close during delayed publication | Not exercised by restricted-writer POC | Emulator race: commit moderation first then stale send denied; send first then moderation next version; session revoke denies listener and later send |
| Read cursor monotonicity/concurrent devices | Not exercised by publication POC | Rules leaf-CAS test for stale lower cursor, equal retry, max cursor, high-water bound, concurrent devices and stale baseline rejection |
| Safe maintenance and projection identities | Not exercised | Assert each identity's exact path allowlist; maintenance closure is CAS; projection identity cannot edit messages/state/members |
| Ambiguous successful commit and recovery | Not exercised through HTTP | Proxy lets Firebase commit then drops response; API looks up request digest and returns original ID; idempotent retry creates no second message/event/outbox |
| Redis interruption/lock expiry with new protocol | Old unconditional flow reproduced; new protocol not run end-to-end | Repeat delayed stale worker and Redis outage with actual API + Rules publisher; verify old attempt fails at Firebase regardless of lock state |
| 500+ event reconnect/gap recovery | Phase 2 emulator/client tests previously cover bounded recovery | Rerun using new commit event keys, coalescing metrics, no API loop, stale baseline rejection |
| Room-size Rules cost | No representative room-size measurement | Seed 2/20/100/1k/6k members and representative histories; measure Rule latency, write latency, evaluation errors and payload |

Do not label the architecture production-safe based only on the earlier proof. The exact schema/rule tests in the right column are acceptance gates. Extend the isolated POC before production source changes; no production Rules or data have been changed.

## 12. Additive migration, compatibility and rollback

1. **Inventory/capture:** Record deployed rules, client-version mix, existing per-room max cursors, request mapping shapes, unread/read revisions, room types, listener paths, Watch Together cases, and retention/backup policy. Export only for staging analysis; do not rewrite history.
2. **Rules groundwork:** Add test-only rules for new room-scoped nodes in emulator. Preserve current client read conditions. Keep client writes denied. Test old and new lease/session revocation, ban/block, private expiry, and Watch Together.
3. **Server adapter:** Add restricted capability stores and fail-closed production configuration. Shadow-log intended commit version/size and compute retry rates in staging; no dual unconditional writer is allowed to claim safety.
4. **Additive event schema:** For new messages, publish old and new metadata projections only if the new canonical commit is already authoritative. Keep message path and IDs unchanged. Existing histories are not copied. Request mappings are lazy-dual-read; first retry against old mapping must resolve it before new publication.
5. **Rebuild derived projections:** Backfill `message_index` metadata by bounded cursor pages from existing messages (not a room-history transaction). Record high-water and replay concurrently committed room events; compare counts/checksums and unread results. Keep the old index readable until verified.
6. **Canary one disposable/staging room:** Run the full race, idempotency, revoke, read, 500+ recovery, rules-size and rollback suite with production-like history. A canary must have no production messages and use demo/staging project only.
7. **Atomic authority cutover:** All writers for the room class switch together to the restricted conditional adapter. No period where one server writer still publishes room correctness fields unconditionally. Feature flag selects protocol per room only after server writer convergence; clients retain same canonical message path and can read old/new metadata.
8. **Client compatibility:** Existing Android/iOS direct message listeners remain. New clients understand version/read/commit metadata; old clients continue using legacy per-user sync projections during a bounded compatibility window. Keep latest-30 and existing local disk caches. Windows/older client deployment support remains an owner decision; do not retire `user_sync_events` without a fleet attestation. Watch Together listener/expiry/host semantics need dedicated regression tests.
9. **Rollback:** Disable new publication for new rooms only after all in-flight commit retries drain. Never revert to unconditional writes against the same room while stale requests may still be in flight. Keep new commit records and canonical messages; switch clients back to legacy sync while a compatibility projection rebuilds from commits. Do not delete history or change message IDs. If Rules/identity configuration is unavailable, fail sends closed and return retryable errors; no owner-credential fallback.

No message-history relocation, copy, truncation, TTL, or automatic deletion is part of this plan.

## 13. Required source areas and ordered implementation phases

1. **Rules/schema tests:** `Library/firebase/database.rules.json`, `tests/firebase/chat_rules_test.py`, existing Emulator harness. Add CAS, allowed-field, immutable-history, actor auth, read monotonicity, role-isolation, and expiry cases.
2. **Restricted store design:** `app/Services/Chat/FirebaseChatStore.php`, service container bindings, `config/firebase.php`; add separate publisher/read/moderation/projection/session adapters and remove unrestricted store access from chat components.
3. **Commit builder/protocol:** `app/Services/Chat/ChatService.php`; create deterministic commit envelope, same-path request digest lookup, bounded stale retry, fresh ID on retry, timeout ambiguity recovery, and request metrics.
4. **Other room mutators:** `react`, `pin`, invite/join/leave, block/ban, `endRoom`, private expiry in `MaintainChat`, room creation, and all controller handlers. Each must use the room version or a narrower verified leaf rule. No unconditional legacy room-state writer remains.
5. **Session authorization:** `ChatController` lease/heartbeat/report paths and `TokenController` grant/revoke; preserve live lease cancellation and ensure session writers cannot publish room data.
6. **Projection/outbox consumers:** `ChatMessageIndex`, `DeliverChatPush`, queue registration/worker, account/user-room sync. Add idempotency keys, checkpoints, repair CLI, lag alerts, and explicit FCM at-least-once contract.
7. **Read/realtime paths:** badge baseline and `read()` in `ChatService`; Android `ChatFirebaseUnreadStream.kt`, `ChatFirebaseStream.kt`, `ZoChatClient.kt`; iOS `ChatFirebaseStream.swift`, `ZoChatClient.swift`; test read cursor across devices, room switching, revocation, offline cache, and legacy mode.
8. **Maintenance/backfill/admin:** audit `MaintainChat`, cursor repair/backfill, moderation tools, and any code outside this repository that writes chat RTDB paths. Add CI grep/static allowlist and deploy identity monitoring.
9. **Staging acceptance and client rollout:** run all tests in §11, then canary; only after security, retry, workload, compatibility, and rollback sign-off may an operator consider a feature flag. This document makes no request to enable any gate.

## 14. Owners' decisions and remaining risks

- What exact block/ban semantics apply to a user already subscribed to a public room, and should old locally cached content remain visible offline after access revocation?
- What is the allowed authorization-revocation latency for existing Firebase listeners, and which session lease claims can Rules reliably inspect at the atomic commit?
- Is one commit/outbox envelope per supported room mutation acceptable for storage growth? What retention/backup policy applies to metadata while message history is never auto-deleted?
- What exact minimum Android/iOS/Windows client versions must remain compatible during the per-user sync projection retirement?
- Does Firebase Rules evaluation at the room ancestor remain within latency/cost limits for 6,000-member rooms with production history size? This is the largest architectural feasibility uncertainty.
- How should the global `last_cursor` contention and abandoned ID gaps be monitored? Gaps are valid; duplicates and per-room ID regression are not.
- Can all external/admin/maintenance chat writers be enumerated and assigned restricted identities? Any unknown unrestricted writer blocks launch.
- Which projection lag and unread badge staleness are acceptable for `room_message_index`, account invalidation, user room list, and push?
- FCM delivery cannot be exactly-once across provider timeout; decide whether duplicate pushes are acceptable and what client deduplication key is supported.

**Final status:** A room-root conditional Rules boundary is the simplest verified *primitive* and the best fit for preserving immediate direct RTDB delivery and existing history paths. The production architecture is not yet verified. Implement only after exact-schema emulator tests and a representative Rules-cost benchmark pass. Keep all production feature gates false; no live Firebase, deploy, source migration, commit, push, or historical message deletion is authorized by this design task.

## References

- [PHP Firebase SDK 8.6.0 testing and Emulator docs](https://firebase-php.readthedocs.io/8.6.0/testing.html)
- [PHP Firebase SDK 8.6.0 changelog](https://github.com/beste/firebase-php/blob/8.6.0/CHANGELOG.md)
- [Firebase Admin limited-privilege authentication](https://firebase.google.com/docs/database/admin/start#authenticate-with-limited-privileges)
- [Realtime Database Security Rules conditions](https://firebase.google.com/docs/database/security/rules-conditions)
- [Publication safety POC report](ZO_STREAM_CHAT_PUBLICATION_SAFETY_POC_REPORT.md)
- [Phase 2 realtime unread report](ZO_STREAM_CHAT_PHASE_2_REALTIME_UNREAD_REPORT.md)
- [Phase 3 backend optimization report](ZO_STREAM_CHAT_PHASE_3_BACKEND_OPTIMIZATION_REPORT.md)
- [Architecture investigation](ZO_STREAM_CHAT_ARCHITECTURE_INVESTIGATION.md)
