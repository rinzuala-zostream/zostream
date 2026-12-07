# Mobile chat contract

Android and iOS use ZoStream bearer authentication for chat. Message sends go through `/api/v2/chat` so the server checks membership and send permission before writing the canonical message to RTDB. Room membership, invitations, reactions, reads, pins, reports, moderation, and event synchronization go through the server API. Typing indicators have been removed. Watch Together playback/control is outside this change.

## Realtime access

Updated SDK requests advertise `X-Chat-Protocol: rtdb-2`. Join and unread responses advertise `firebase_realtime: true` only to those clients. Older clients retain the HTTP history/sync path.

`POST firebase/token` verifies the ZoStream session and mints a Firebase custom token with the SQL user UID, a session-bound `chat_session` claim and `chat_name`. The native adapters use a separate named `ZoStreamChat` Firebase app; users do not see another login.

`POST firebase/lease` accepts an optional `active_room_id`. It checks the current SQL session and room membership, renews `chat_v1/access/{uid}/{sessionHash}/expires_at` for at most 90 seconds (never beyond bearer expiry), and requests renewal after 30 seconds. A removed/expired room returns `room_projection_refreshed: false`, causing the SDK to detach and clear the transcript. Revoked ZoStream sessions cannot renew; outstanding RTDB access can last up to the existing 90-second lease.

RTDB rules allow an active member with a valid chat lease to read that room's canonical `rooms/{room}/messages` stream. Mobile clients use the message stream as the only chat-data RTDB subscription; event metadata and unread summaries are fetched through server APIs. Message bodies are stored once in the canonical room stream instead of being copied into every member's `user_messages` projection. Writes remain server-owned.

## Messages and sync

Cursor allocation additionally logs `Slow chat cursor allocation` when it takes at least one second or needs more than one attempt. Each attempt includes `snapshot_ms`, `write_ms` and exception/cause class names on failure, alongside the total attempt count and commit status. This distinguishes transaction conflicts from a slow individual RTDB request without logging credentials or changing the five-attempt allocation policy. A successful allocation may leave a gap if later publication fails, as before.

The standard server send path reads room state, the sender's membership and the request deduplication entry concurrently under the existing room lock. These are fresh, narrow reads; no authorization data is cached and no room transcript or full room parent is downloaded for preflight. Authorization and route/body validation still run before a duplicate receipt can be returned. The Firebase factory shares its OAuth cache and cURL connection pool between these reads and subsequent SDK transactions/writes. PHP cURL enables concurrency; hosts without cURL and disposable emulators retain sequential SDK reads.

Slow-send logs (at least 1,000 ms) now expose `send_preflight_reads_ms`, `firebase_update_ms` and `push_queue_submission_ms` separately, alongside cursor/projection/lock timings. `room_authorization_ms` now measures validation after the preflight reads; compare total/preflight timings rather than the old authorization field alone. Deploy `app/Services/Chat/ChatService.php` and `app/Services/Chat/FirebaseChatStore.php` together. This server optimization needs no new environment flag, database migration or mobile protocol change. Production latency must be measured after deployment; local transport tests do not establish VPS timing.

Global, movie and episode rooms use `POST rooms/join`. Private rooms require an accepted invitation and use `POST invite-rooms/{room}/join`. A removed member cannot reactivate themselves by joining again.

`POST rooms/{room}/messages` accepts `room_id`, `body` (1,000 characters), UUID `request_id`, `spoiler`, and optional `reply_to_id`, movie suggestion ID, room invitation ID or movie moment. Current Android and iOS clients send `room_id` in the body; when present, the backend first authorizes the sender for the route room, then rejects a body/route mismatch. Sender identity comes from the authenticated SQL row. Reply targets must exist in the same room; movie suggestion fields are resolved from the published catalog; moments must match the room's title.

A shared cache lock serializes room mutations. An RTDB transaction allocates a monotonic numeric cursor. One multi-location update writes the canonical message, request deduplication mapping, room cursor, per-member sync events, account invalidations and notification outbox entries. The message body is written once regardless of room size. Retrying the same request ID returns the existing message.

SDKs listen to the shared room message stream for live messages and their personal sync feeds for state changes. A matching canonical Firebase message also completes the Android send UI before its HTTP response returns. Unread summaries update badges first, then a bounded background worker caches only the first unread window (at most 30 messages) for each room with unread messages. A cached complete first page is reused on subsequent summaries. If only part of that window is cached, the worker requests just the remaining capacity with `after` and `limit`; it never follows `has_more` to prefetch subsequent pages. Prefetching does not join a room or acknowledge reads. Joining or accepting an invitation does not copy old messages into a member feed.

Unread summaries honor the launcher's `type` and `content_id`. Main chat counts Global and ordinary private rooms; a player additionally counts only its current movie/episode and matching Watch Together rooms. Other titles never inflate the main badge or another player's badge. Both native clients also filter cached/broad legacy summaries before displaying badges or prefetching histories.

Unread counts and first-unread lookups use the server-only `chat_v1/room_message_index/{room}/{paddedMessageCursor}` index. Each entry contains only `sender_id` and `deleted`; message bodies, replies and cards are not downloaded to calculate a badge. Message publication updates this index in the same RTDB multi-location write as the canonical record. Any future message deletion path must update the index entry and room `sync_cursor` in that same write. Clients cannot read or write this index under the existing deny-by-default rules; ordering by its padded keys requires no new Firebase rules/index deployment.

Existing rooms are backfilled once in batches of 100, with a fixed upper cursor and a committed progress checkpoint. An interrupted backfill resumes at the last completed batch. Deploy the updated backend writers together before warming indexes; do not run older writers that omit the index alongside the updated backend. For large existing rooms, run `php artisan chat:index-messages global` (or the canonical `movie-12`/private room ID) on the server before user traffic reaches the new code, so their first chat opening does not wait for the backfill. Other rooms upgrade on first access. Counting still scans eligible compact metadata in bounded pages; per-user results are shared across API workers for 15 seconds, keyed by read position and room revision so a send or read acknowledgement immediately selects a fresh result. Cache eviction affects performance only; the index remains in Firebase.

Heartbeat presence writes and membership checks remain immediate. Only the displayed `online_count` is shared across viewers for five seconds, with a shared lock preventing concurrent cache misses from each downloading the room presence tree. Counts can therefore lag a join/leave by up to five seconds; push suppression still reads the current session presence. All API hosts must use the same database/Redis cache store for this reduction in room scans.

Opening chat requests `messages?initial=1`: the response starts at the first eligible unread message, contains at most 30 messages, and uses `initial_after` to distinguish forward unread pagination from latest-page history when nothing is unread. The native opening transcript also includes up to ten adjacent older messages above the unread marker. It reuses downloaded context, or requests one `before={first_unread_id}&limit=10` page if that context is missing; background unread prefetch still caches only the first unread window. The marker appears partway down the viewport so older and unread messages are visible together. Scrolling toward newer messages fetches one `after` page at a time, starting roughly three rows before the end on Android or within 35% of a viewport (minimum 180 points) on iOS; scrolling toward older messages fetches one `before` page. There is no automatic drain of unread pages, including on reconnect/reopen. An explicit jump to latest fetches only that final page.

Native disk caches store downloaded records, covered cursor ranges and a monotonic latest known message ID, so a late background prefetch cannot replace newer metadata. Reopening selects a window beginning at the remaining first unread message; cached pages display without fetching those pages again. Missing ranges go to the authenticated backend and are cached as they load. A cached reply/live message outside a downloaded interval does not conceal a missing page. The transcript listener rejoins at the current room cursor before reattaching after hiding, rather than replaying every missed unread body. Recovery checks at most one delta page and one bounded cached tail page for updates.

Loading/caching never marks messages read. Only visible message rows enqueue a read-through acknowledgement; the read endpoint advances that cursor monotonically. Android badges immediately exclude locally viewed messages while acknowledgement is pending, keep at most one read request per room in flight, and retain acknowledged cursors in the account/device cache so an older unread summary cannot restore a cleared count. Reopening uses pending visible reads as well as acknowledged reads to place the new-message marker, even offline, and skips the viewer's own messages when resolving the next unread body inside a downloaded interval. If the opening interval is unavailable, the clients fetch it instead of displaying disconnected cache islands. Unread summaries and read acknowledgements include account snapshot cursors so late responses cannot overwrite a newer badge.

## Private rooms and moderation

Create/invite endpoints use existing phone lookup, contact picker, user long-press, invitation list and deep-link screens. Invitation tokens are random and bound to the recipient's ZoStream account. Sharing `/invite` creates a card; opening it creates a pending invitation and does not admit someone until they accept. Only the creator can invite additional people or end a room.

Ordinary private rooms expire one hour after their last message. Reads and reactions do not extend this period. Expiry is enforced during authorization and in `chat:maintain`. Rooms marked as Watch Together content or actively watching are excluded from ordinary-chat expiry.

Reactions use desired active/inactive state. Pins require existing ZoStream administrator access. Reports persist the reporter, message and reason.

Room creators can block a member from an ordinary private room; ZoStream administrators can block members from any room. The action is available from a non-own message's existing long-press menu. `POST rooms/{room}/blocks` accepts `user_id` and optional `blocked` (default `true`). The backend records `rooms/{room}/blocked/{uid}`, marks membership inactive and prevents the user from sending through API authorization. RTDB rules also deny blocked UIDs access to the room message path, so an existing listener is revoked. An authorized creator can unblock the member with `blocked: false`; administrators can unblock any member. This is room-scoped moderation, not a personal user-to-user hide/block list.

## Push policy and operation

- Private room messages notify members except the sender.
- Global/movie/episode messages do not notify the room; replies notify the original author and reactions notify the message author.
- Self-actions never notify the actor. A private reply produces only one notification per recipient.
- Invitations notify their intended recipient.
- Messages, replies and reactions do not push while the recipient has that exact chat tab visible. Playback overlays and Watch Together control connections do not mute notifications. Other tabs and background delivery retain the normal push policy.

Transcript clients explicitly include `chat_visible` in the existing sequenced room heartbeat. The delivery worker checks this expiring presence immediately before sending; the native Android/iOS foreground handlers also suppress an already in-flight push if its room is currently displayed. Hiding, switching rooms and backgrounding clear visibility. Queued message/reply pushes are cancelled if already read, and message-based pushes are cancelled if their target was deleted. Chat FCM/APNs payloads expire after at most one hour offline.

Outbox rows are included in the originating RTDB update. Delivery is attempted after the HTTP response; the scheduler recovers pending rows. The delivery job rechecks membership, room expiry and invitation status. It claims an entry before FCM I/O and does not automatically replay an ambiguous sending/failed entry, avoiding duplicate pushes. FCM currently uses the account's existing `user.token` field. Android chat keys use the app's existing message/invitation notification channels and are never treated as movie IDs.

Deploy the RTDB rules before enabling the new backend and releasing the updated mobile apps. Configure `FIREBASE_DATABASE_URL` and the existing Firebase service account with RTDB and custom-token signing access. API and queue hosts must share the same database/Redis cache lock store. Keep the existing Laravel scheduler and queue worker running; `chat:maintain` runs every minute. No production deployment or live FCM delivery is performed by the local tests.

## Validation

`php vendor/bin/phpunit tests/Feature/ChatApiTest.php tests/Unit/NotificationImagePayloadTest.php`

`swift test --package-path Library/ios --filter ChatClientTests`

Run Android chat SDK/app tests from `ZoStreamNew`. The current unrelated `ActivationQrTest.java` does not compile against the redemption API; a temporary Gradle init-script exclusion can isolate chat tests without changing that source.

Run `python3 tests/firebase/chat_rules_test.py` against a disposable database emulator on `127.0.0.1:19090`. It uses only the `demo-zostream-chat` namespace and no production credentials.

Send acknowledgements: iOS accepts either the authenticated API response or a canonical RTDB message matching the pending request ID, room, sender and account. The first confirmation completes the send and cancels the outstanding HTTP task; an unconfirmed timeout preserves the draft and operation ID for retry. No additional listener or RTDB read is opened for this confirmation. Watch Together command handling is unchanged. Push delivery is queued normally rather than executed with `afterResponse`; a sync queue configuration falls back to the database queue, which needs an active database worker. Queue submission failure after a committed write leaves the durable pending outbox for `chat:maintain` and does not report that send as failed.
