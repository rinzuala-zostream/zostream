# Zo Stream Chat — Architecture Investigation and Optimization Feasibility

**Inspection date:** 2026-12-03  
**Scope:** Read-only inspection of available Laravel, Android, iOS, and Windows repositories. No source, schema, Firebase rules/data, or deployments were changed.  
**Evidence labels:** **Verified** means visible in inspected repository code/configuration; **Estimate** is a calculation from stated assumptions; **Unavailable** means the relevant production/configuration/client evidence was not available.

## A. Executive Summary

### Current architecture

- **Verified:** Laravel authenticates chat API requests, resolves the user and room authorization, then reads and writes the chat tree in Firebase Realtime Database (RTDB). `FirebaseChatStore` prefixes all paths with `chat_v1`; it is the persistence abstraction injected into `ChatService` ([FirebaseChatStore.php:9-36](app/Services/Chat/FirebaseChatStore.php:9), [ChatService.php:10-16](app/Services/Chat/ChatService.php:10)).
- **Verified:** Canonical message bodies, room state, membership, blocks, read cursors, reactions, event projections, idempotency records, pins, invitations, reports, and push outbox entries are all written/read through that RTDB abstraction. No chat-specific MySQL message, room, or membership migration/table was found in the inspected Laravel migrations. Existing WhatsApp message tables are a separate integration.
- **Verified:** The send API rechecks room membership/permission, validates message content, allocates a global cursor in an RTDB transaction, gathers members, prepares metadata/event/outbox projections and sends a multipath RTDB update. Ordinary sends also do several RTDB reads before that update. The backend emits a slow-send warning at 1 second with per-stage timings; production logs were unavailable, so the reported historical ~5-second experience cannot be diagnosed from this inspection ([ChatService.php:223-322](app/Services/Chat/ChatService.php:223)).
- **Verified:** Android/iOS subscribe to message content for the room currently being viewed, using a bounded last-30 query. Their launcher unread path is different: it calls Laravel `/unread`; current API response explicitly has `channels: []` and `firebase_realtime: false`. Both apps also prefetch up to 30 message bodies for each unread room. They therefore do not meet the target of no periodic unread API calls/no message-body prefetch for unread badges.
- **Verified:** Server unread calculation itself uses a lightweight RTDB metadata index containing sender ID and deleted flag, not message bodies. It paginates that index after the read cursor to compute exact counts; cost and work rise with unread metadata since the cursor ([ChatMessageIndex.php:7-15,55-105](app/Services/Chat/ChatMessageIndex.php:7)).
- **Verified:** `event()` writes a room metadata index entry and, for each active member, a room sync event and account invalidation event. This produces group-size-dependent backend write amplification, especially in public rooms ([ChatService.php:194-207](app/Services/Chat/ChatService.php:194)).
- **Feasibility:** RTDB-only server-side message content and durable local client databases are feasible. Most of the desired storage placement is already true for message content, but the requirement that MySQL own rooms/memberships is not. Realtime unread badges without repeated API polling are possible, but exact counts for large groups require a clear trade-off between per-recipient writes, lightweight event downloads, and count accuracy. There is no zero-cost exact global unread solution.

### Highest priority findings

1. **High — Unread refresh and eager content fetch:** Android and iOS run an approximately 60-second refresh loop, and preload message pages for rooms with unread messages. The API advertises no realtime unread channel. This is the clearest mismatch with the target and a likely source of avoidable backend work and Firebase/API traffic.
2. **High — RTDB write amplification:** Every room event fans out two event records per active room member. For large public rooms this is O(members × messages), irrespective of the single multipath HTTP update used to publish those values.
3. **High — Send latency has multiple serial operations:** token/session and user authorization, repeated room/member reads, idempotency lookup, cursor transaction, member snapshot, final multipath update, plus optional reply/invite/catalog work. A request that waits on multiple Firebase round trips can accumulate latency. Actual duration contribution is unknown without the existing slow-send logs.
4. **Medium — Storage goal only partially matches:** Chat content is not in MySQL, but room/member/read and many operational projections are also in RTDB. Moving those to relational tables needs a careful migration and revised authorization/read paths.
5. **Medium — Local persistence is file/preferences based in inspected clients:** Android uses `ChatDiskStore` backed by app preferences/JSON, iOS uses a JSON file cache, and Windows uses local JSON. These are persistent caches, but not relational client databases with transactional indexing.

## B. Existing Architecture

### Repositories and coverage

| Component | Available location | Coverage/limitation |
|---|---|---|
| Laravel API | This repository (`app/`, `routes/`, `Library/firebase/`) | Inspected controllers, middleware, service, rules, jobs/config and route registration. |
| Android | `/Volumes/buannel/ZoStreamNew` and shared `Library/android/zoanalytics` | App chat/unread/cache and shared Firebase stream/client inspected. |
| iOS | `/Volumes/buannel/Zo Stream apple thar/Zo Stream` and shared `Library/ios/Sources/ZoAnalytics` | App chat/unread/cache and shared Firebase stream/client inspected. |
| Windows desktop | `/Volumes/buannel/Zo Stream Desktop/windows/Sources` | This is a Windows C# desktop client, not a web chat app. It still has typing and WebSocket/Pusher chat paths. |
| Web user client | Not found in available roots | The API repo contains Laravel/Next.js administration and WhatsApp integration, but no ordinary Zo Stream user chat client was identified. Cannot assess a web user chat listener. |
| Production | No production DB, Firebase usage export, logs, deployment config, or live client fleet access | All sizing/latency figures below are estimates or explicitly unavailable. |

### API and identity flow

1. Registered chat routes are under `v2/chat`, using `api.client`, `api.v2`, `auth.token`, and `throttle:chat-api`; send adds `throttle:chat-send` ([routes/api_v2.php:6-49](routes/api_v2.php:6)).
2. `AuthTokenMiddleware` resolves the bearer token to a session record and attaches the trusted user/session identity. The request body is not the authority for sender identity ([AuthTokenMiddleware.php:12-42](app/Http/Middleware/AuthTokenMiddleware.php:12)).
3. `ChatController::handle` obtains the chat user, then dispatches the action. `ChatService::user` queries `user` for UID/name fields and checks admin status through `AdminAccess` ([ChatService.php:48-63](app/Services/Chat/ChatService.php:48)).
4. `ChatService::room` reads RTDB room state and, when a user is supplied, the member record; send permission additionally checks `can_send` in both member and room state ([ChatService.php:65-83](app/Services/Chat/ChatService.php:65)).
5. Session token lease/custom-token paths issue a Firebase custom token and update a 90-second access grant; clients are told to refresh after 30 seconds ([ChatController.php:141-164](app/Http/Controllers/Api/V4/ChatController.php:141)).

### Message send lifecycle (verified)

`POST /v2/chat/rooms/{roomId}/messages` first checks room/send permission in the controller before validating optional payload fields; `ChatService::send` checks the room/member/send permission again inside its lock. It then checks the client request ID for idempotent replay, validates body and optional reply/suggestion/invitation/moment data, allocates a global monotonic cursor using an RTDB transaction, builds a server-owned message record, reads active members, prepares event/index/outbox paths and calls one multipath RTDB update. See [ChatController.php:56-70](app/Http/Controllers/Api/V4/ChatController.php:56) and [ChatService.php:223-322](app/Services/Chat/ChatService.php:223).

| Operation | Verified/estimated work for ordinary new plain-text send |
|---|---|
| SQL authentication | One session-token lookup is expected from `AuthTokenMiddleware` / `SessionTokenModel`; exact SQL and cache-driver behavior were not instrumented here. |
| SQL user/admin | One `user` select in `ChatService::user`; `AdminAccess::isAdmin` can add admin/fallback lookup(s). Expect roughly 2–3 more selects including identity, subject to implementation/cache state. |
| SQL business logic | No MySQL message write/read in the plain send service path. Optional movie suggestion performs a catalog lookup. Rate limiting/cache may use Redis or SQL depending on deployment config. |
| RTDB reads | Controller room state + member; service repeats room state + member; one idempotency key read; one global cursor transaction (read/write round trip); one full active-member snapshot. Roughly five reads plus one transaction before final publication. Optional reply, room invite, and movie paths add work. |
| RTDB writes | One multipath `update` call for canonical message, idempotency mapping, room last message/sync cursor, metadata index, per-member sync/account events, and possible push outbox. Cursor transaction is a separate RTDB operation. Leaf writes are O(active room members). |
| Locking/async | Persistent global/title rooms use a per-request lock; invite rooms use a room lifecycle lock. Push delivery is queued after publication; the configured queue driver/worker availability and dispatch execution mode require deployment confirmation. |

These counts are code-path estimates, not query-log measurements. API middleware, auth-model internals, cache driver, retries, Firebase SDK retry behavior, and deployment configuration can change actual operations. Notably, `room()` is invoked twice for the same send and member listing is a full room membership read. A future safe optimization could pass a validated snapshot into the service only if membership/room mutation races remain closed (for example, version checks or a shared lock); simply removing the second check would weaken correctness.

### RTDB paths found

All paths below sit under `chat_v1/`. This is the observed path inventory from service/store/rule references; it may omit historical orphan data or paths in unavailable deployments.

| Path | Purpose / consumers | Access and indexing evidence |
|---|---|---|
| `last_cursor` | Global transaction-generated message/event cursor. | Server transaction; no client read grant. |
| `rooms/{room}/state` | Room type/name/content, active/send state, expiry/watch state, sync cursor. | Server-managed; client rules inspect state for message access. |
| `rooms/{room}/members/{uid}` | Membership and send capability; full active-member snapshot used for fan-out. | Server-managed; no direct client grant in rules. |
| `rooms/{room}/blocked/{uid}` | Blocked members; message rule denies blocked user. | Server-managed; no direct client grant. |
| `rooms/{room}/messages/{messageId}` | Canonical message bodies and metadata; active room listeners and history API. | Client read rule only at messages path, requiring custom claim, active lease, active room/member, not blocked, and non-expired/active watch. Ordered by `cursor`. |
| `rooms/{room}/last_message_id` | Latest message cursor for descriptors/badges. | Server-managed. |
| `room_message_index/{room}/{paddedCursor}` | Lightweight `{sender_id, deleted}` entries used by unread count. | Server-only from current rules; no client listener currently shown. |
| `room_message_index_ready/progress` | Lazy bounded backfill state for index. | Server-only. |
| `reads/{uid}/{room}` | Per-user monotonic read-through cursor. | Server-only API read/write. |
| `user_rooms/{uid}/{room}` | User's room membership/list index, traversed by unread API. | Server-only API. |
| `room_requests/{room}/{uid}/{requestId}` | Idempotency mapping from client operation UUID to server message ID. | Server-only. Retains no duplicate body, but lifetime/cleanup policy not found. |
| `user_sync_events/{uid}/{room}/{cursor}` | Per-user room sync/event stream. | Backend reads in sync API; `cursor` index configured. |
| `user_account_events/{uid}/{cursor}` | Per-user unread invalidation/account event stream. | Backend reads unread summary; `cursor` index configured. |
| `access/{uid}/{sessionKey}` | Short-lived session lease checked by Firebase rules. | Backend writes; rule checks expiration. |
| `pins`, `reports`, invite/link/invitee paths | Pin/report and invitation state. | Backend paths; no client read grant at these nodes in current rules. |
| `push_outbox/{deliveryId}` | Durable pending push delivery records. | Server-only, `status` indexed. |
| `private_expiries/{room}` | Private-room expiry schedule/index. | Server-only, `.value` index. |
| `room_presence/{room}/{uid}/{session}` | Presence/heartbeat state. | Server use; exact retention/consumer lifecycle needs deployment confirmation. |
| `user_messages` | Legacy/indexed projection reference; `.indexOn` cursor/sender_id in rules. | No current send write found in the inspected send path; confirm old-client/maintenance consumers before removal. |

Global RTDB rules default to `.read: false` and `.write: false`. The only chat client data grant found is `rooms/$room/messages` ([database.rules.json:3-4,78-124](Library/firebase/database.rules.json:3)). Backend service-account calls bypass client rules. Current indexes include message `cursor`, `user_sync_events.cursor`, `user_account_events.cursor`, `push_outbox.status`, `private_expiries.value`, and legacy `user_messages.cursor/sender_id`. The padded room metadata index is queried by key; no `.indexOn` for it is declared. A web/client subscribing to `chat_v1` root was not found in Android/iOS; the inspected mobile listeners are room-scoped.

### History, sync, and local cache

- Laravel history validates room access and returns at most 30 canonical message records per page. It queries RTDB ordered by cursor; sync reads per-user room events and then fetches canonical message records for created/deleted events ([ChatService.php:327-394](app/Services/Chat/ChatService.php:327)).
- Android/iOS have Firebase streams for the open room and API history/sync paths for paging and metadata/reconciliation ([ChatFirebaseStream.kt:89-100](Library/android/zoanalytics/src/main/java/in/zostream/analytics/ChatFirebaseStream.kt:89), [ChatFirebaseStream.swift:111-118](Library/ios/Sources/ZoAnalytics/ChatFirebaseStream.swift:111)).
- Android `ChatDiskStore` persists message pages/ranges as app-local JSON/preferences data, not an SQL/Room database. iOS `ChatDiskStore` persists a JSON file under app support. Windows `ChatDiskStore.cs` uses local JSON. These caches allow offline reopening, but they need explicit schema/version handling and transactional durability analysis before being treated as full local databases.
- Mobile unread tracker state/badges persists locally; read cursor updates are queued locally when offline and flushed later. Server read cursor is RTDB `reads/{uid}/{room}`. This supports cross-device read state through server reconciliation, though offline clients can temporarily differ.
- Message ID and cursor are currently the same global server-assigned numeric value. Client request UUID is separate idempotency identity. Local latest cached message ID, API room sync cursor and account-event cursor are distinct concepts and should remain separately represented in future sync designs.

### Queues, scheduled tasks, WebSockets, notifications

- Push outbox entries are added with message/event writes. `DeliverChatPush` claims/delivers the outbox record; `chat:maintain` periodically recovers pending work. `config/queue.php` defaults to a database queue unless overridden. Production queue driver, worker count and process manager status are unavailable.
- RTDB is the mobile ordinary message live path. API sync and presence/heartbeat remain backend endpoints. Watch Together uses separate real-time functionality and should be preserved independently.
- Windows desktop source still contains typing state/API calls and Pusher/WebSocket chat event handling (`windows/Sources/Chat.cs`, `ChatUnread.cs`, `ChatSocketPool.cs`). This diverges from the Android/iOS RTDB ordinary-message path and from the requested typing removal discussed earlier. Several client-called typing/socket endpoint contracts were not found in the inspected `routes/api_v2.php`; verify deployed or separately registered route sources before drawing an outage conclusion.
- No production Reverb/Pusher process topology was available. The report cannot claim whether a WebSocket server is enabled in production.

## C. Evidence-Based Findings

| Severity | Finding and evidence | Impact | Recommended correction for a future implementation |
|---|---|---|---|
| High | Send repeats room and member validation: controller then `ChatService::send`; service reads state/member again ([ChatController.php:56-61](app/Http/Controllers/Api/V4/ChatController.php:56), [ChatService.php:234-247](app/Services/Chat/ChatService.php:234)). | At least two serial pairs of RTDB reads per send; adds latency and backend/network work. | Consolidate to one authoritative validation snapshot under a concurrency-safe version/lock design; do not accept client permission claims. |
| High | Cursor allocation is an RTDB transaction before the message multipath update ([FirebaseChatStore.php:62-73](app/Services/Chat/FirebaseChatStore.php:62)). | Adds a network operation; transaction contention can grow as global message volume rises. A failure after cursor allocation can leave harmless gaps. | Consider room-local sequence or another collision-safe ID scheme; retain idempotency. Do not introduce a global hot counter without load evidence. |
| High | Per-active-member event fan-out writes both room sync and account event leaves ([ChatService.php:199-207](app/Services/Chat/ChatService.php:199)). | O(N) write amplification per message; high load in large public groups. | Share lightweight metadata for large public rooms or use coarse invalidations/reconciliation; choose exactness/latency vs fan-out explicitly. |
| High | `/unread` returns no realtime channels and `firebase_realtime=false`; mobile polling loops run about once per minute ([ChatService.php:445-446](app/Services/Chat/ChatService.php:445), Android [ChatUnreadTracker.kt:119-126](</Volumes/buannel/ZoStreamNew/app/src/main/java/com/buannel/studio/pvt/ltd/zostream/chat/ChatUnreadTracker.kt:119>), iOS [ChatView.swift:202-270](</Volumes/buannel/Zo Stream apple thar/Zo Stream/Zo Stream/Pages/ChatView.swift:202>)). | API/backend work continues while chat is not open; badge freshness can be delayed roughly a minute. | Replace periodic polling with scoped unread metadata listener or event-driven invalidation and bounded reconciliation. |
| High | Both Android and iOS prefetch up to 30 message bodies per unread room ([ChatUnreadTracker.kt:64-97](</Volumes/buannel/ZoStreamNew/app/src/main/java/com/buannel/studio/pvt/ltd/zostream/chat/ChatUnreadTracker.kt:64>), [ChatView.swift:134-164](</Volumes/buannel/Zo Stream apple thar/Zo Stream/Zo Stream/Pages/ChatView.swift:134>)). | Downloads content when only a count/badge may be needed, scaling with number of unread rooms. | Remove background body prefetch for badge calculation; fetch history when room opens or a user explicitly chooses it. |
| High | Exact unread calculation pages through lightweight metadata and is keyed by room, user, read cursor and room revision with short cache TTL ([ChatMessageIndex.php:55-79](app/Services/Chat/ChatMessageIndex.php:55)). | No body transfer, but work is O(unread metadata) on cache miss; a new room revision makes prior cache keys obsolete. | Use recipient count aggregates for small rooms and a shared metadata stream or coalesced invalidations for large groups. Measure before choosing granularity. |
| Medium | Chat room/member/read state is not relational despite target calling for MySQL ownership; `room()` and membership methods read RTDB. | Permission state and catalog/user records are split between SQL and RTDB; server database cannot efficiently join/report chat room state. | Plan schema migration for relational room/member state with staged verification and a clear authority cutover. |
| Medium | Mobile local caches are not transactional DB engines (Android preference/JSON cache; iOS JSON file; Windows JSON). | Large histories, concurrent writes, partial cache corruption, and migration may be harder to manage. | Consider SQLite/Room/Core Data equivalent with indexed room/cursor keys, transactions, and cache eviction policy. This is an implementation choice, not a prerequisite for RTDB server storage. |
| Medium | Route list does not show several client-facing paths that appear in desktop/client code, such as typing/realtime auth. | Contract drift or unregistered endpoints may break feature behavior; deployment-specific routes are unknown. | Inventory deployed route table and supported app versions before changing/removing any contracts. |
| Medium | Typing still exists in Windows desktop source (`Chat.cs` typing state and `rooms/{room}/typing` call); API route not found in this route table. | Typing removal goal is incomplete across available clients, and stale calls can waste requests. | Include Windows and older-version compatibility in a coordinated typing-feature retirement. |
| Low/Medium | Metadata index backfill lazily scans canonical message history in 100-record batches and writes progress markers ([ChatMessageIndex.php:17-52](app/Services/Chat/ChatMessageIndex.php:17)). | First unread request for a room can do substantial RTDB work if index is not ready. | Preflight index completeness and monitor backfill duration before any cutover; keep bounded/restartable migration. |

## D. Current vs Proposed Architecture

| Target requirement | Status | Evidence / gap |
|---|---|---|
| Laravel authenticates user and validates room send permission | **Already implemented, with duplicate checks** | Auth token middleware + controller/service room authorization. |
| Do not trust client sender identity/authoritative timestamp | **Already implemented** | Authenticated UID and backend timestamp/cursor are used. |
| RTDB as only permanent server-side message content storage | **Already implemented for observed chat messages** | Canonical message records in `rooms/{room}/messages`; no chat MySQL message table found. Full deployment/table scan not available. |
| MySQL owns rooms/membership/permissions | **Not implemented** | Service reads these from RTDB. |
| Local persistent client message DB | **Partially implemented** | Persistent cache exists, but inspected storage is JSON/preferences/file rather than indexed transactional DB. |
| Realtime open-room messages via Firebase | **Already implemented on Android/iOS** | Scoped listener path `rooms/{room}/messages`, limit 30. Web app unavailable. |
| Realtime unread count updates outside open chat | **Not implemented to target** | `/unread` response has no channels/realtime; clients poll and prefetch. |
| No unnecessary Laravel polling | **Not implemented to target** | Mobile unread periodic API loop; desktop unread WebSocket path present. |
| No separate WebSocket for ordinary messages | **Partially implemented** | Android/iOS use RTDB for live room messages; Windows client retains Pusher/WebSocket event usage. Watch Together sockets are separate and should remain. |
| No automatic deletion/expiry of old messages | **Mostly implemented in message retention, verify deployments** | Private room state expires, but no message TTL/deletion job found. Do not infer production retention configuration. |
| Low Firebase bandwidth and low write amplification | **Requires redesign/measurement** | Current content is scoped, but unread body prefetch, repeated API summary reads, metadata scans and member fanout remain. |
| Preserve block/member/room security | **Already implemented in RTDB rules + server checks** | Custom token/session lease and rules condition on membership/block/room state. Deployment rule version must be verified. |

## E. Unread Count Architecture Recommendation

### Current behavior

`ChatService::unread` reads the account cursor and `user_rooms`, resolves each room, reads read cursor and last message ID, then invokes `ChatMessageIndex::unread`. The index excludes the sender's own messages and deleted records, and counts metadata after the read cursor. It does not download message bodies just to count. Index coverage is lazily ensured, and API cache keys include the room revision. Mobile clients call this endpoint periodically; they also download history pages for unread rooms. No Firebase unread listener is enabled by the current API response.

### Option comparison

| Option | Download/listeners | Write/CPU cost | Accuracy and edge cases | Best fit |
|---|---|---|---|---|
| **A. Timestamp query over messages** | Must retrieve matching message records to count; RTDB does not return a free aggregate count. Body bandwidth can be high. | Few server writes; client work/download is high. | Timestamp ties, clock skew, own messages, deletes and member join boundary complicate exact counts. | Not recommended for badge-only use. |
| **B. Timestamp query over lightweight metadata** | Small records, but every matching metadata row still downloads; listeners on all joined rooms multiply subscriptions. | Message metadata write once per room. | Exact if stable cursor, sender, visibility/deleted and membership semantics are represented; reconnect and deletion deltas needed. | Small/medium rooms or single shared global metadata stream. Prefer cursor over client timestamp. |
| **C. Shared room sequence + per-user last-read cursor** | Minimal summary bandwidth if count can be inferred; no message bodies. | One room sequence update per message; one read cursor write per user read. | `lastSequence - lastRead` overcounts own messages, deleted messages, membership gaps and excluded content. Needs auxiliary aggregates to be exact. | Approximate unread or rooms where all messages count uniformly. |
| **D. Per-user/per-room exact counter** | Tiny listener/read per user-room; scalable download for a user with modest room count. | Each message updates each recipient's count: O(room size) writes, with atomic/concurrent counter complexity. | Can be exact when sender exclusion, deletion and membership boundaries update the counter consistently; multi-device reads need monotonic cursor semantics. | Private chats and small groups. |
| **E. Global per-user exact counter** | One small summary per user. | Still needs fanout to every affected member and careful room-category accounting. | Hard to account for room scope filters, membership changes, blocks, deletes and reads consistently. | Derived cache/summary only when built from a reliable room-level event/counter model. |
| **F. Hybrid** | Small-room counters; large-room shared lightweight stream/coalesced invalidation; one initial/recovery baseline. | Small rooms O(N) counter writes; large rooms avoid per-user writes or batch them; backend reconcile on gaps. | Exactness available with deliberate event/counter schema; large room listener transfers metadata to connected eligible clients, not bodies. | Recommended. |

### Recommendation by room type

- **Private chats and small groups:** Maintain per-user/per-room exact unread count plus monotonic `read_cursor`; perform message and counter updates as one atomic multipath update where feasible. Exclude sender at write time. Deletion/tombstone and block semantics must reverse/update affected counts. Apply a configurable small-room member threshold based on measurements, not an assumed universal number.
- **Large public/global rooms:** Avoid per-message per-member counter writes. Publish a compact, sequenced metadata event (cursor, sender, deleted/revision, membership epoch if needed) that authorized clients can listen to while the app is foregrounded, even when the chat screen is closed. The client updates the badge locally, ignoring own sends, deduplicating cursor, and reconciling after gaps. This still transfers one small metadata event to each subscribed client; it trades Firebase downloads for much lower backend fanout. If that download is too high, coalesce to dirty/room revision and fetch an exact count on app foreground or visible badge, accepting bounded staleness or API reconciliation.
- **Global launcher badge:** Derive from room-level exact counters for small rooms plus global-room client delta or a server-computed summary. Do not increment one universal per-user total on every public message for thousands of users unless measured egress/write cost supports it.
- **All clients:** Persist baseline count + event cursor + per-room read cursor locally; deduplicate by cursor, reconcile after disconnect/event gaps, and update across devices via server cursor/summary. Mark-as-read should be monotonic (`max(existing, requested)`), batched when safe, and based on visible messages rather than scroll-to-bottom alone.

No design can simultaneously guarantee exact immediate global unread totals, zero per-user fanout, zero client metadata delivery, and zero server computation. Owner must decide acceptable staleness and global-room delivery model.

## F. Proposed Firebase RTDB Structure

This is a target proposal, not a current schema change. Keep canonical message content in RTDB and store relational room/membership authority in MySQL. Avoid duplicating message bodies in SQL.

```text
chat_v2/
  rooms/{roomId}/messages/{messageId}       # canonical body + immutable sender/time/type + revision
  rooms/{roomId}/message_meta/{cursor}      # sender, deleted/tombstone, revision; no body
  rooms/{roomId}/state/{revision,active,...} # only if operational flags intentionally remain RTDB
  reads/{uid}/{roomId}                      # monotonic read cursor, if RTDB remains read-state store
  unread/{uid}/{roomId}                     # exact small-room count + first cursor (optional)
  room_events/{roomId}/{cursor}             # compact event stream for large rooms
  user_events/{uid}/{cursor}                # membership/room changes and invalidation cursor
  requests/{roomId}/{uid}/{clientRequestId} # short-lived idempotency mapping, no body
  access/{uid}/{sessionKey}                 # short-lived Firebase lease
  push_outbox/{deliveryId}                  # durable notification delivery state, no transcript copy
```

**Ownership:** Laravel is authoritative for auth, room membership/permissions, room lifecycle and validating writes. RTDB owns message content and realtime message/meta distribution. MySQL owns users and proposed relational room/member records. Client may write only user-scoped read cursor if rules can enforce monotonicity and membership safely; otherwise retain Laravel read API. Clients must never write messages directly unless rules can validate all required permissions and server-owned fields; current server-mediated send is safer.

**Indexes:** Keep `messages.cursor` for bounded history queries; metadata/event paths should preferably use cursor-padded keys and key range queries or explicit `.indexOn` for queried child. Add indexes only after confirming Firebase query shape and emulator/rules behavior. Do not grant `.read` at `chat_v1` root. Path grants should constrain room membership, block/ban and lease exactly as current rules do.

For large room metadata delivery, a room-scoped listener should not expose content or hidden private room data. RTDB rules are authorization gates, not post-download filters: all children under an authorized readable node are potentially visible. Keep event records minimal and split paths where metadata recipients differ from message-content recipients.

## G. Proposed Client Synchronization Architecture

1. **Startup:** Load local user-scoped unread summary and local room/message cache immediately; show cached values as provisional. Attach only a compact unread/event listener for rooms the user is entitled to track. Request a baseline from Laravel only if cache absent or event cursor indicates a gap/epoch change.
2. **Foreground use outside chat:** Maintain scoped metadata/unread listeners, not message-body listeners for every joined room. Foreground app resume revalidates session lease and reconciles cursor. Background lifecycle detaches listeners as platform policy allows; push notifications remain a separate hint, not source of truth.
3. **Open room:** Fetch one bounded history page (up to 30), prefer local cached page, attach one room message listener limited to latest window and a sync/event cursor for edits, tombstones, reactions and membership changes. Do not reopen/recreate listeners unnecessarily during UI navigation; make listener ownership lifecycle explicit.
4. **Pagination:** Fetch older/newer pages by stable cursor. Persist message rows and page coverage transactionally. Avoid unread-based background fetch; when user opens room, position near unread boundary and fetch context around it.
5. **Live receive:** Deduplicate by server message ID/cursor, upsert into local DB, update local last cursor and unread state. Do not trust client timestamp or sender fields for authorization. Avoid counting own messages as unread.
6. **Read state:** When a message is actually visible according to UI policy, advance local pending read cursor monotonically. Debounce/batch server writes; flush on lifecycle transitions and reconnect. Server applies max(existing, incoming), validates membership and message existence/room relation.
7. **Reconnect:** Revalidate session/room access, compare local event cursor and room revision with server baseline, consume a bounded event page. If cursor expired or event stream incomplete, fetch only necessary metadata and a current history window; never redownload whole room history by default.
8. **Edits/deletes/reactions:** Represent changes as versioned events/tombstones. Upsert event into cached row; if cursor is too old, reconcile only rows in affected range/current page. Existing code supports deleted state and reactions in records/events, but an edit/delete write route was not found in scanned controller/service routes; confirm any admin/other service before promising parity.
9. **Logout/account switch:** Detach listeners, cancel tasks, clear or switch user-scoped local cache, revoke/expire lease. Do not expose cached private room content under another account on shared devices.

## H. Backend Optimization Plan

### Target send path

```text
Client: room_id + body/type + client_request_uuid + optional minimal metadata
  -> Laravel auth middleware resolves trusted uid/session
  -> validate user state and canonical room/member/send permission
  -> validate content and request UUID; check idempotency mapping
  -> allocate collision-safe message cursor/ID (prefer room-local sequence design review)
  -> RTDB multipath publish: message + request map + room summary + metadata/event + bounded outbox
  -> return canonical server message/ID
  -> recipient RTDB listeners receive; clients persist locally
```

### Safe optimization opportunities

- Remove duplicate room/member reads only after designing a concurrency-safe authorization snapshot. The second check currently prevents a membership revocation race; preserve that property through a shared transaction/version/lock model.
- Avoid downloading a full `members` node for every large-room send. MySQL membership supports targeted recipient/permission queries or asynchronous/coalesced fanout, but changing to SQL means room/message publication consistency and large group delivery need an outbox/worker model.
- Consider room-local sequence or collision-resistant client/server ID paired with a separate event cursor to remove the global `last_cursor` hotspot. Client-generated ID can be idempotency key, but should not define authority or permit collision/ordering abuse without validation.
- Keep one atomic multipath RTDB update for canonical message and derived RTDB projections when RTDB owns them. Request mapping should be written atomically with message. Keep it body-free and define a retention window longer than supported retry horizon; after expiry, a late retry must still not create a duplicate (e.g. server uniqueness constraint or durable compact key).
- Separate push outbox from synchronous send latency. Message endpoint should not wait for FCM. Confirm queue dispatch is truly asynchronous in production; code comment notes `afterResponse` can execute synchronously at termination. Use a durable outbox and worker with retries/backoff/claim lease, idempotent delivery.
- Cache user/admin state only with explicit invalidation on account/admin/restriction changes and a short bounded TTL. For room authorization, immediate revocation is more important; do not use an uninvalidated long TTL. Existing Firebase lease caps read access at ~90 seconds and refreshes every 30 seconds, but API send authorization must check live state or a reliably invalidated cache.
- Cache catalog metadata and room descriptors selectively. Measure Redis hit rate and invalidation correctness. Do not cache permissions across block, ban, member removal, room closure or session revocation without an invalidation mechanism.
- Use `ChatService`'s current >=1 second slow-send stage logs as first diagnostic, correlate with Firebase request timing and lock waits. No production log values were supplied.

### Failure and consistency handling

- Cursor transaction succeeds but multipath update fails: leaves cursor gap; no message. This is safe for ordering if clients do not assume contiguous IDs.
- Multipath request times out after commit: client retries same request UUID; mapping resolves committed message. This is current idempotency design. The retry lookup is a separate Firebase read.
- Multipath update partially failing: RTDB multipath update is intended as atomic path update, but verify SDK/API behavior and failure surface for the deployed version. Do not treat a timeout as proof of failure.
- Concurrent read acknowledgements: maintain monotonic max cursor and ensure stale device update cannot move backwards. Current code uses room lock/read max semantics ([ChatService.php:449 onward](app/Services/Chat/ChatService.php:449)).
- Permission race: recheck under a synchronization boundary that also orders block/removal/room-end mutation with send. Current per-room lock on invite rooms and narrower request lock on persistent rooms deserve concurrency tests before changing.

## I. Performance Comparison

### Measurement limitations and assumptions

No production request logs, RTDB usage/billing export, sampled JSON payloads, active-user distribution, room member counts, SQL slow/query log, Redis stats, mobile network traces, or load-test results were available. The estimates below are **not measured usage**.

Assumptions for rough scale illustrations only:

- one unread refresh per foreground client per minute while continuously active (upper-bound; app lifecycle and retry behavior can reduce it);
- one message produces two per-active-member event entries (`user_sync_events` and `user_account_events`) in addition to room-level message/index/summary writes;
- metadata event payload 30–80 bytes before RTDB protocol overhead; canonical serialized text message 0.4–1.2 KB before protocol overhead; these sizes must be replaced with sampled actual payloads;
- all scenario users are eligible listeners/members of the one public room for the public-room calculation. Real audience/room overlap is unknown.

### API polling request illustration

| Continuously foreground clients | `/unread` refreshes/day at one/minute | If foreground 8 hours/day |
|---:|---:|---:|
| 100 | 144,000 | 48,000 |
| 500 | 720,000 | 240,000 |
| 1,000 | 1,440,000 | 480,000 |
| 6,000 | 8,640,000 | 2,880,000 |

This excludes room open/history/sync/read calls and failed retries. It is API traffic, not Firebase downloaded bytes. Current unread API itself performs per-room RTDB metadata work, so request count alone understates backend operation cost.

### Public-room event fanout illustration

Assuming every message is published to N active members, with two per-member event leaves per message:

| Daily messages | Members | Per-member event leaf updates/day | Metadata bytes delivered if every member listens (30–80 B/event) |
|---:|---:|---:|---:|
| 400 | 100 | 80,000 | 1.2–3.2 MB/day aggregate |
| 1,000 | 500 | 1,000,000 | 15–40 MB/day aggregate |
| 1,000 | 1,000 | 2,000,000 | 30–80 MB/day aggregate |
| 5,000 | 6,000 | 60,000,000 | 0.9–2.4 GB/day aggregate |

The write count is derived from two event entries/member/message. Actual API update call count can remain one per send, while leaf writes and fan-out work still scale. The metadata-download column is a proposed shared-stream illustration, not current client behavior or Firebase billing measurement.

### Current vs target directional comparison

| Category | Current inspected behavior | Proposed direction | Expected dominant factor / caveat |
|---|---|---|---|
| App startup/unread | `/unread` scans user's room list and exact unread metadata; clients may prefetch up to 30 bodies per unread room. | Load cached badge; one compact baseline if needed; no body prefetch. | Current API and prefetch can dominate if many unread rooms. Number of rooms/user and cache readiness unknown. |
| Unread updates | Approximately minute polling; no RTDB unread channels returned. | Small-room counter listeners + shared lightweight large-room event or invalidation stream. | Event stream bytes scale with connected listeners × messages; per-user counters scale writes × membership. |
| Room summary | API derives room list from RTDB user room index and room state. | MySQL room/member query and compact summary projection. | SQL indexes/query plan need schema design. |
| Initial message loading | API history page max 30; RTDB stream has last-30 bounded room query. | Same bounded window, read from local DB first; fetch only cache misses. | Actual RTDB listener snapshot re-delivery semantics/payload size need Firebase SDK/network measurement. |
| Realtime message delivery | Active room content listener only on mobile; no evidence all rooms subscribe to bodies. | Keep this scoped listener. | Main bandwidth is room message volume × serialized body × active open-room listeners. |
| Older pages | API reads RTDB history pages up to 30. | Local cache then cursor page on demand. | User scrolling depth and payload size dominate. |
| Reopen cached room | Local JSON/preferences/file cache used, with reconciliation. | Indexed local DB; fetch only changed event ranges. | Current cache hit rates and reconciliation deltas unavailable. |
| Reconnect | Room stream plus API sync/recovery; event gap semantics need validation. | Cursor-based catch-up with bounded fallback. | Offline duration, event retention and cursor expiry must be defined. |
| Edit/delete | `deleted` fields/events are recognized by index/history/sync; mutation route not found in inspected API. | Versioned change events/tombstones and local upsert. | Feature parity cannot be confirmed until all admin/legacy paths inspected. |
| Protocol overhead | Not measured. | Same Firebase transport, with fewer/lighter subscribed paths. | Must use RTDB usage dashboard and packet/payload samples; RTDB bandwidth is not Firestore per-document billing. |

At 5,000 daily public messages, a user who listens to only compact metadata would receive roughly 150–400 KB/day of raw metadata in the simplified assumption; all 6,000 such users would receive 0.9–2.4 GB/day aggregate. If every one also streamed full 0.4–1.2 KB message bodies, that illustrative aggregate would be 12–36 GB/day. Actual room open rate, compression, initial snapshots, protocol overhead, reconnect retransfers and SDK delta behavior are unknown. This demonstrates why unread listeners should carry metadata only and why event fanout/download trade-offs need real telemetry.

**Most likely bandwidth source:** For users who rarely open chat but stay foregrounded, current body prefetch for every unread room plus repeated unread summaries may outweigh a single compact badge stream. For chat-heavy users, active room content and older-page downloads likely dominate. Cannot confirm which category is largest without Firebase usage export and app network traces.

## J. Security and Consistency Risks

- Keep server-derived UID, display/admin state, timestamp/cursor and permissions authoritative. Do not accept client `sender_id`, `is_admin`, room membership or write timestamp as authority.
- Preserve Firebase custom token claims plus lease expiry, active room/member checks, blocked-user denial and room expiry/watch exception. Rules check visibility at the `messages` path; moving metadata to another path must give it equally narrow authorization.
- Session lease is refreshed every 30 seconds and currently capped at 90 seconds. Revocation may therefore remain effective in Firebase only after the grant expires unless lease is explicitly removed; verify sign-out/revoke path and acceptable bound. API send middleware separately checks session token on each request.
- Moving room/member authority to MySQL introduces dual-store consistency: RTDB rules currently inspect RTDB room/member/block values. Either maintain a secure projection with ordered revocations or route all reads through Laravel; never silently allow stale Firebase permission projections.
- Block/unblock and room closure must be ordered with message send and listener authorization. Ensure existing clients promptly detach and purge inaccessible cached content after removal/block. Whether every product block means “hide sender’s messages” or “deny blocked user from room” needs product definition.
- RTDB rules are not query filters. A readable room message node exposes all matching children under that grant; do not put private metadata under a broader readable path.
- Global cursor is not contiguous per room; do not infer unread by raw cursor subtraction. Sender exclusion/deleted handling currently use metadata index.
- Client request IDs should be unguessable UUIDs and idempotency mappings scoped to authenticated UID and room. Define retention/fallback after mapping expiry so delayed retries cannot duplicate a message.
- Reactions currently modify canonical message records and fan out sync events; concurrent reaction updates must be transactionally merged or protected against lost updates. Preserve moderator/admin audit trail if moving metadata.
- Automatic private room expiration in room state is distinct from message retention. No message TTL/deletion job was found. Production RTDB TTL or backup policy unavailable and must be checked before guaranteeing retention.
- Old client compatibility is material: Android/iOS/Windows use different transport and some endpoints are absent from scanned route file. A migration must support existing versions or impose a deliberate minimum client version.

## K. Implementation Roadmap (Proposed; not executed)

| Phase | Objective and dependencies | Required areas / tests | Benefit and regression risks | Rollback approach |
|---|---|---|---|---|
| 0. Instrument & inventory | Establish production truth before design cutover: slow-send stage logs, SQL query counts, RTDB usage/download, listener counts, queue latency, room/member distribution, deployed route table/rules and client version mix. | Observability configuration, log sampling, Firebase usage export, API query tracing; privacy review; no production load test required initially. | Establishes dominant bottleneck. Risk is telemetry overhead/sensitive logs; sample and redact bodies/tokens. | Disable added metrics; no data path changes. |
| 1. Unread behavior cleanup | Stop background message-body prefetch for badge-only work; document listener lifecycle and client cache state; baseline current behavior. | Android `ChatUnreadTracker.kt`, iOS `ChatView.swift`, tests for unread persistence/offline/reconnect/own messages. | Lowers avoidable body downloads quickly. Risk: cache/UI previously depended on prefetched rows. | Feature flag to restore prefetch while preserving old API. |
| 2. Unread contract/design | Choose exactness/staleness and room-size thresholds; define compact metadata event, baseline cursor, gap recovery and cross-device semantics. | API `ChatService`/controller, Firebase path/rules emulator tests, Android/iOS listener owner. | Removes periodic polling if safely delivered. Risk: metadata listener fanout/download and rule exposure. | Continue `/unread` polling as fallback; dual-read summaries during rollout. |
| 3. Local transactional cache | Replace/augment JSON caches with indexed per-user local DB and migration/versioning. | Android app chat cache; iOS `ChatDiskStore`; Windows only if in scope; pagination, event upsert, logout/account isolation tests. | Faster reopen/offline and reliable incremental updates. Risk: cache migration/corruption and disk growth. | Keep old JSON cache read fallback until new DB validated; caches are reconstructible. |
| 4. Relational room/membership authority | Create MySQL room/member/block/read-state schema and indexes; backfill from RTDB with stable snapshot/replay cursor, compare counts/checksums, then feature-flag authority. | Laravel migrations/models/services/routes; membership/block/closure/auth tests; admin tooling and reporting impact. | Target storage ownership, better indexed queries and SQL-level administration. Risk: stale dual writes and rule projection mismatch. | Re-enable RTDB authority and replay captured events; do not delete old data until retention/verification approved. |
| 5. Send path reduction | Reduce repeated reads and global cursor contention under concurrency-safe locking; establish durable idempotency/outbox retry behavior. | `ChatController`, `ChatService`, `FirebaseChatStore`, queue jobs; race/timeout/retry/block tests; load tests in staging only. | Lower latency and CPU/network work. Risk: duplicate sends, stale auth, cursor gaps, lost reactions or pushes. | Feature-flag old flow; keep idempotency compatibility and old cursor-readable history. |
| 6. Transport convergence | Remove ordinary-message WebSocket path from supported clients while preserving Watch Together WebSocket behavior; explicitly retire typing everywhere if still desired. | Windows `Chat.cs`, `ChatUnread.cs`, shared socket integration, API routes, app version compatibility tests. | One ordinary chat delivery model. Risk: older desktop versions and route/contract mismatch. | Keep legacy endpoint/channel during compatibility window; dual-delivery only temporarily and deduplicate. |
| 7. Retention and cleanup policy | Decide archive/backup/idempotency/event retention without deleting message history. | Firebase backup/export policy, event compaction design, privacy/admin policy, recovery test. | Bounds metadata/outbox growth while preserving required messages. Risk: accidental history loss or unread/sync gaps. | No deletion until restore test, owner approval and retention policy sign-off. |

### Migration safety and rollback principles

- Do not copy message bodies to permanent SQL tables. Keep RTDB canonical message bodies throughout.
- Backfill relational metadata only (room/member/block/read state as approved), with version/cursor tracking. Compare room counts, active memberships and authorization decisions before traffic cutover.
- Use a staged authority switch: read from current RTDB state, dual-write metadata to proposed SQL, reconcile changes, then canary SQL reads/writes while retaining a verified reverse path. Dual-writing must have ordering, idempotency and an outbox/replay mechanism; do not treat two independent writes as atomic.
- Preserve old IDs/cursors and all history paths. Rollback should switch metadata authority/read path, not delete or rewrite canonical message records.
- Deploy server support before clients, maintain backward-compatible API response fields, then canary clients by version/platform. Remove legacy paths only after active-version evidence and owner approval.
- Run tests listed per phase and staging concurrency/network fault scenarios before production rollout. No tests were run as this is an investigation-only deliverable.

## L. Final Recommendation

The requested architecture is **feasible**, with an important nuance: “RTDB only for messages” is already true for canonical message bodies, while the current implementation also uses RTDB for rooms, memberships, reads and operational projections. Moving those records to MySQL is a meaningful authority migration, not a simple storage toggle. Keep message bodies and history in RTDB and do not create a permanent MySQL duplicate.

Recommended direction:

1. First measure real send-stage latency and RTDB/API usage; existing slow-send instrumentation can identify whether 5-second sends are lock wait, Firebase transaction/read latency, final update, or optional payload work.
2. Remove unread-page body prefetch from badge-only flows and replace periodic summary polling with a scoped, compact metadata/invalidation listener plus cursor-based exact reconciliation.
3. Use per-user exact counters for private/small rooms, and shared lightweight metadata or coalesced invalidation for large public rooms. Define acceptable badge staleness and group threshold using production member/activity data.
4. Move room/member/permission authority to relational tables only with staged backfill and revocation-safe Firebase read projections or server-mediated metadata. Preserve current security rule guarantees and Watch Together behavior.
5. Replace local JSON caches with transactional local databases if offline scale/reliability warrants it; maintain bounded active-room listeners and cursor-based recovery.
6. Align Windows/older client transport and typing behavior; web chat cannot be evaluated until its repository is identified.

### Decisions needed before implementation

- For large public/global rooms, is a small metadata stream with client-side exact count acceptable, or is bounded-staleness invalidation plus occasional exact API reconciliation preferred?
- What member count should separate small-group per-user counters from large-room shared metadata? Derive threshold from real group size/message volume and Firebase write/download costs.
- Are unread counts expected to synchronize immediately across multiple devices and while the app is backgrounded, or is foreground-only realtime sufficient with push/resume reconciliation?
- Should block mean denying room access as current rules do, hiding the blocked sender's prior messages, or both? How should unread counts change when blocking/unblocking?
- Which clients/versions are supported during migration, including Windows desktop? Is there a web user client outside the supplied workspace?
- What message/event/idempotency retention and backup/restore policy is required? No automatic message deletion should be enabled without explicit policy approval.
- What is the acceptable permission-revocation latency for RTDB listeners given the current 30-second refresh / 90-second lease window?

### Unavailable verification

- Production send logs and the observed ~5-second send samples.
- Production SQL/Redis/Firebase configuration, metrics, usage exports, payload samples and active user/room distribution.
- Deployed Firebase rules/data and backup/TTL policy.
- Web user chat source, full admin moderation source outside inspected routes, and exact supported client version population.
- Production queue worker and WebSocket/Reverb/Pusher topology.

This report documents repository evidence and a future plan only. No implementation, migration, rule/data change, test execution or deployment was performed.
