package `in`.zostream.analytics

import android.os.Handler
import android.os.Looper
import org.json.JSONArray
import org.json.JSONObject
import java.io.Closeable

/** Native Firebase adapters live in the mobile apps, keeping the reusable client SDK independent. */
interface ChatFirebaseSource {
    fun authenticate(owner: String, loadToken: ((JSONObject?) -> Unit) -> Unit, ready: (String?) -> Unit)
    fun invalidate(owner: String, uid: String)
    fun observe(path: String, limit: Int?, afterCursor: Long?, onValue: (JSONObject) -> Unit, onError: () -> Unit): Closeable
    fun observeMessages(path: String, limit: Int, coverageVerified: Boolean, coveredThrough: Long?, onValue: (JSONObject) -> Unit, onError: () -> Unit): Closeable =
        observe(path, limit, coveredThrough.takeIf { coverageVerified }, onValue, onError)
    fun observeChildren(path: String, limit: Int, afterCursor: Long, onChild: (String, JSONObject) -> Unit, onError: () -> Unit): Closeable
}

/** One lease timer/request stream per API session, shared by account and room consumers. */
internal object ChatFirebaseLeaseCoordinator {
    private data class Member(
        val roomId: String?,
        val request: (String, JSONObject?, (JSONObject?, String?) -> Unit) -> Unit,
        val update: (JSONObject?, String?) -> Unit,
    )
    private class Session(val owner: String) {
        val members = linkedMapOf<String, Member>()
        var scope: String? = null
        var pending = false
        var retrySeconds = 1
        var lastGrant: JSONObject? = null
        val handler = Handler(Looper.getMainLooper())
        var timer: Runnable? = null
    }
    private val sessions = mutableMapOf<String, Session>()

    @Synchronized fun register(owner: String, id: String, roomId: String?, request: (String, JSONObject?, (JSONObject?, String?) -> Unit) -> Unit,
                               update: (JSONObject?, String?) -> Unit): Closeable {
        val session = sessions.getOrPut(owner) { Session(owner) }
        session.members[id] = Member(roomId, request, update)
        val desired = session.members.values.lastOrNull { it.roomId != null }?.roomId
        if (!session.pending && session.scope == desired && session.timer != null) session.lastGrant?.let { update(JSONObject(it.toString()), null) }
        else refresh(session)
        return Closeable { synchronized(this) {
            val current = sessions[owner] ?: return@synchronized
            current.members.remove(id)
            if (current.members.isEmpty()) {
                current.timer?.let(current.handler::removeCallbacks)
                sessions.remove(owner)
            } else {
                val desired = current.members.values.lastOrNull { it.roomId != null }?.roomId
                if (desired == null && current.scope != null) current.scope = null // Existing access lease still covers unread; use account scope at the next server deadline.
                else refresh(current)
            }
        } }
    }

    @Synchronized private fun refresh(session: Session) {
        val scope = session.members.values.lastOrNull { it.roomId != null }?.roomId
        if (session.pending || (session.scope == scope && session.timer != null)) return
        session.timer?.let(session.handler::removeCallbacks); session.timer = null
        session.scope = scope
        val member = session.members.values.lastOrNull() ?: return
        session.pending = true
        val body = JSONObject().also { if (scope != null) it.put("active_room_id", scope) }
        member.request("firebase/lease", body) { data, error ->
            synchronized(this) {
                if (sessions[session.owner] !== session) return@request
                session.pending = false
                val updatedScope = session.members.values.lastOrNull { it.roomId != null }?.roomId
                if (updatedScope != session.scope) { refresh(session); return@request }
                if (data == null) {
                    val delay = session.retrySeconds
                    session.retrySeconds = (session.retrySeconds * 2).coerceAtMost(30)
                    session.members.values.toList().forEach { it.update(null, error) }
                    val timer = Runnable { synchronized(this) { if (sessions[session.owner] === session) { session.timer = null; refresh(session) } } }
                    val jitteredDelay = (delay * 1_000.0 * kotlin.random.Random.nextDouble(0.8, 1.2)).toLong().coerceAtMost(30_000L)
                    session.timer = timer; session.handler.postDelayed(timer, jitteredDelay)
                    return@request
                }
                session.retrySeconds = 1
                session.lastGrant = JSONObject(data.toString())
                session.members.values.toList().forEach { member ->
                    if (member.roomId != null && member.roomId != session.scope) member.update(null, "Room lease scope changed")
                    else member.update(JSONObject(data.toString()), null)
                }
                val delay = data.optLong("refresh_after_seconds", 30).coerceIn(1, 180) * 1_000L
                val timer = Runnable { synchronized(this) { if (sessions[session.owner] === session) { session.timer = null; refresh(session) } } }
                session.timer = timer; session.handler.postDelayed(timer, delay)
            }
        }
    }
}

internal class ChatFirebaseStream(
    private val source: ChatFirebaseSource,
    private val owner: String,
    private val roomId: String?,
    initialCursor: Long,
    private val active: () -> Boolean,
    private val request: (String, JSONObject?, (JSONObject?, String?) -> Unit) -> Unit,
    private val connection: (Boolean) -> Unit,
    private val changed: (String, String?) -> Unit,
    private val message: (JSONObject, Boolean) -> Unit,
    sharedRoomEvents: Boolean = false,
    initialChangeSequence: Long = 0,
    private val persist: ((ChatDurableSyncBatch, (Boolean) -> Unit) -> Unit)? = null,
    private val messageCoverage: (() -> Pair<Boolean, Long?>)? = null,
) : Closeable {
    private val main = Handler(Looper.getMainLooper())
    private val observations = mutableListOf<Closeable>()
    private var cursor = initialCursor
    private val streamId = java.util.UUID.randomUUID().toString()
    private var lease = ChatSyncLease()
    private val durableRecords = mutableMapOf<String, Long>()
    private var directPending = 0
    private var failedBatch: ChatDurableSyncBatch? = null
    private var persistenceStopped = false
    internal var observedCanonicalCursor = 0L
        private set
    internal var receivedCursor = initialCursor
        private set
    private fun batch(source: String, run: Int, from: Long?, next: Long?, events: JSONArray, messages: JSONArray) =
        ChatDurableSyncBatch(owner, roomId.orEmpty(), streamId, run, java.util.UUID.randomUUID().toString(), source, from, next, events, messages, lease)

    private fun commit(batch: ChatDurableSyncBatch, attempt: Int = 0, completion: (Boolean) -> Unit) {
        if (!valid(batch.generation) || !batch.lease.isValid) return
        val hook = persist ?: run { completion(true); return }
        val once = java.util.concurrent.atomic.AtomicBoolean(false)
        hook(batch) { success -> main.post {
            if (!once.compareAndSet(false, true) || !valid(batch.generation) || !batch.lease.isValid) return@post
            if (success) { completion(true) }
            else if (attempt < 2) main.postDelayed({ commit(batch, attempt + 1, completion) }, (attempt + 1) * 1_000L)
            else { failedBatch = batch; persistenceStopped = true; changed("persistence_failed", null); completion(false) }
        } }
    }

    private var changeSequence = initialChangeSequence
    private data class SharedChange(val cursor: Long, val sequence: Long, val kind: String, val id: String)
    private val sharedChanges = sortedMapOf<Long, SharedChange>()
    private val deliveredMessages = mutableSetOf<String>()
    private val directMessageIds = linkedSetOf<String>()
    private var sharedRoomEvents = sharedRoomEvents
    private var sharedObservation: Closeable? = null
    private var closed = false
    private var online = false
    private var draining = false
    private var pending = false
    private var initialRecoveryPending = true
    private var generation = 0
    private var retryMs = 1_000L
    private var lastDrainAt = 0L
    private var uid: String? = null
    private var leaseRegistration: Closeable? = null
    internal var leaseRefreshRequestCount = 0
        private set
    private val drainTask = Runnable { drain() }
    private val authenticateTask = Runnable { start() }
    val lastCursor get() = cursor

    private fun valid(run: Int) = !closed && generation == run && active()

    fun start() {
        val run = ++generation
        lease.invalidate(); lease = ChatSyncLease()
        persistenceStopped = false
        if (!valid(run)) return
        source.authenticate(owner, { result -> request("firebase/token", JSONObject()) { data, _ -> result(data) } }) { user ->
            if (valid(run)) {
                if (user == null) recover() else {
                    uid = user
                    leaseRegistration?.close()
                    val registration = ChatFirebaseLeaseCoordinator.register(owner, "room:${roomId ?: "account"}:$this", roomId, request) { data, error ->
                        if (!valid(run)) return@register
                        if (data == null) {
                            if (error?.contains("Firebase session", ignoreCase = true) == true) source.invalidate(owner, user)
                            if (error?.contains("Room lease scope", ignoreCase = true) == true) {
                                close(); changed("access_denied", null); return@register
                            }
                            recover(); return@register
                        }
                        leaseRefreshRequestCount++
                        if (roomId != null && !data.optBoolean("room_projection_refreshed")) {
                            close(); changed("access_denied", null); return@register
                        }
                        setSharedRoomEvents(data.optBoolean("shared_room_events_enabled", sharedRoomEvents), run)
                        if (observations.isEmpty()) attach(user, run)
                    }
                    if (closed) registration.close() else leaseRegistration = registration
                }
            }
        }
    }

    private fun attach(user: String, run: Int) {
        val denied = {
            if (valid(run)) {
                source.invalidate(owner, user)
                recover()
            }
        }
        val scope = roomId
        observations += source.observe(".info/connected", null, null, { value ->
            if (valid(run)) {
                val connected = value.optBoolean("value")
                val changedConnection = online != connected
                online = connected
                if (changedConnection) {
                    connection(connected)
                    if (connected) scheduleDrain()
                }
            }
        }, denied)
        if (scope != null) {
            // Sync metadata can advance before this independent Firebase callback.
            // Filter replay against the attachment boundary, then deduplicate IDs.
            val messageStartCursor = cursor
            // History loads separately and sync recovers events after this boundary.
            // Query the same boundary used by the callback instead of downloading
            // the old latest page and discarding it. This is not cache coverage.
            observations += source.observe("chat_v1/rooms/$scope/messages", 30, messageStartCursor, { snapshot ->
            if (valid(run)) {
                retryMs = 1_000
                snapshot.keys().forEach { key ->
                    val record = snapshot.optJSONObject(key) ?: return@forEach
                    val id = record.optString("id")
                    if (id.isBlank() || id == "null" || record.optLong("cursor") <= messageStartCursor || !deliveredMessages.add(id)) return@forEach
                    liveMessage(record)?.let { item ->
                        observedCanonicalCursor = maxOf(observedCanonicalCursor, record.optLong("cursor"))
                        message(item, false)
                        if (persist == null) {
                            directMessageIds += id
                        } else {
                            directPending++
                            commit(batch("direct", run, null, null, JSONArray(), JSONArray().put(item))) { success ->
                                directPending--
                                if (success) {
                                    durableRecords[id] = item.optLong("cursor")
                                    directMessageIds += id
                                    if (sharedChanges.isNotEmpty() || pending) scheduleDrain()
                                }
                            }
                        }
                        while (directMessageIds.size > 100) directMessageIds.remove(directMessageIds.first())
                    }
                }
                if (!sharedRoomEvents && (persist == null || initialRecoveryPending)) scheduleDrain()
            }
            }, denied)
        }
        if (sharedRoomEvents) attachSharedEvents(run)
    }

    private fun attachSharedEvents(run: Int) {
        val scope = roomId ?: return
        if (sharedObservation != null) return
        sharedObservation = source.observeChildren(
            "chat_v1/rooms/$scope/change_events", 500, cursor, { _, row ->
                if (!valid(run)) return@observeChildren
                val sequence = row.optLong("sequence")
                val eventCursor = row.optLong("cursor")
                if (sequence <= changeSequence || sequence <= 0 || eventCursor <= 0) return@observeChildren
                receivedCursor = maxOf(receivedCursor, eventCursor)
                val id = row.optString("message_id")
                sharedChanges[sequence] = SharedChange(eventCursor, sequence, row.optString("kind"), id)
                scheduleDrain()
            }, { if (valid(run)) { uid?.let { source.invalidate(owner, it) }; recover() } })
    }

    private fun setSharedRoomEvents(enabled: Boolean, run: Int) {
        if (sharedRoomEvents == enabled) return
        sharedRoomEvents = enabled
        if (enabled) attachSharedEvents(run)
        else {
            sharedObservation?.close(); sharedObservation = null
            scheduleDrain()
        }
    }

    private fun scheduleDrain() {
        pending = true
        if (draining) return
        main.removeCallbacks(drainTask)
        val sinceLast = android.os.SystemClock.elapsedRealtime() - lastDrainAt
        main.postDelayed(drainTask, maxOf(300, 1_000 - sinceLast))
    }

    private fun drain() {
        val run = generation
        if (!valid(run) || !online || !pending || draining || persistenceStopped || (persist != null && directPending > 0)) return
        pending = false
        lastDrainAt = android.os.SystemClock.elapsedRealtime()
        val scope = roomId ?: return
        if (persist == null && sharedRoomEvents && coalesceDeliveredCreates() && !initialRecoveryPending) {
            draining = false
            return
        }
        draining = true
        if (persist != null && sharedRoomEvents && !initialRecoveryPending) {
            val creates = JSONArray()
            var sequence = changeSequence
            var nextCursor = cursor
            while (true) {
                val next = sharedChanges[sequence + 1] ?: break
                if (next.kind != "created" || durableRecords[next.id] != next.cursor) break
                creates.put(JSONObject().put("kind", "created").put("cursor", next.cursor).put("sequence", next.sequence).put("message_id", next.id))
                sequence = next.sequence; nextCursor = maxOf(nextCursor, next.cursor)
            }
            if (creates.length() > 0) {
                val acceptedSequence = sequence; val acceptedCursor = nextCursor
                commit(batch("shared", run, cursor, acceptedCursor, creates, JSONArray())) { success ->
                    draining = false
                    if (success) {
                        cursor = acceptedCursor; changeSequence = acceptedSequence
                        sharedChanges.keys.removeAll { it <= changeSequence }
                        if (sharedChanges.isNotEmpty() || pending) scheduleDrain()
                    }
                }
                return
            }
        }
        val knownIds = sharedChanges.values.asSequence()
            .filter { it.kind == "created" && (if (persist == null) deliveredMessages.contains(it.id) else durableRecords[it.id] == it.cursor) && it.id.matches(Regex("^[A-Za-z0-9_-]{1,128}$")) }
            .map { it.id }.plus(directMessageIds.asSequence()).distinct().take(100).toList()
        val knownQuery = if (knownIds.isEmpty()) "" else "&known_message_ids=" + java.net.URLEncoder.encode(knownIds.joinToString(","), "UTF-8")
        request("rooms/$scope/sync?cursor=$cursor$knownQuery", null) { data, _ ->
            if (valid(run)) {
                if (data == null) {
                    draining = false
                    pending = true
                    main.postDelayed(drainTask, retryMs)
                    retryMs = (retryMs * 2).coerceAtMost(30_000)
                    return@request
                }
                val next = data.optLong("next_cursor", cursor)
                receivedCursor = maxOf(receivedCursor, next)
                val events = data.optJSONArray("events") ?: JSONArray()
                val messages = JSONArray()
                for (i in 0 until events.length()) events.getJSONObject(i).optJSONObject("message")?.let { messages.put(it) }
                commit(batch("sync", run, cursor, next, events, messages)) applied@ { success ->
                draining = false
                if (!success) return@applied
                retryMs = 1_000; initialRecoveryPending = false
                if (data.optBoolean("cursor_expired")) changed("reconcile", null)
                for (index in 0 until events.length()) {
                    val event = events.getJSONObject(index)
                    dispatch(event, event.optJSONObject("message"))
                    val sequence = event.optLong("sequence")
                    if (sequence > changeSequence) changeSequence = sequence
                    directMessageIds.remove(event.optString("message_id"))
                    if (!valid(run)) return@applied
                }
                cursor = maxOf(cursor, next)
                sharedChanges.keys.removeAll { it <= changeSequence }
                if (data.optBoolean("has_more") || pending) scheduleDrain()
                }
            }
        }
    }

    private fun coalesceDeliveredCreates(): Boolean {
        while (true) {
            val next = sharedChanges[changeSequence + 1] ?: break
            if (next.kind != "created" || !deliveredMessages.contains(next.id)) break
            changeSequence = next.sequence
            cursor = maxOf(cursor, next.cursor)
            sharedChanges.remove(next.sequence)
            directMessageIds.remove(next.id)
        }
        return sharedChanges.isEmpty()
    }

    private fun liveMessage(record: JSONObject): JSONObject? {
        if (!record.has("sender_id") || !record.has("created_at_iso")) return null
        return JSONObject().put("id", record.getString("id")).put("room_id", record.getString("room_id"))
            .put("user_id", record.getString("sender_id")).put("display_name", record.getString("sender_name"))
            .put("is_admin", record.optBoolean("sender_is_admin")).put("request_id", record.getString("client_op_id"))
            .put("body", record.opt("body")).put("deleted", record.optBoolean("deleted")).put("spoiler", record.optBoolean("spoiler"))
            .put("created_at", record.getString("created_at_iso")).put("cursor", record.optLong("cursor")).put("revision", record.optLong("revision", 1))
            .put("movie_suggestion", record.optJSONObject("suggestion")).put("room_invite", record.optJSONObject("invitation"))
            .put("watch_invite", record.optJSONObject("watch_invite")).put("moment", record.optJSONObject("moment"))
            .put("reply_to_id", record.opt("reply_to_id")).put("reply", record.optJSONObject("reply"))
    }

    private fun dispatch(event: JSONObject, payload: JSONObject?) {
        val kind = event.optString("kind")
        val id = event.optString("message_id").takeIf { it.toLongOrNull() != null }
        if (persist != null && kind in listOf("reactions", "pins")) return // Host presents committed mutation state.
        when {
            kind == "created" && payload != null && id != null && deliveredMessages.add(id) -> message(payload, false)
            kind == "created" && payload == null && id != null && deliveredMessages.contains(id) -> Unit
            kind == "deleted" && payload != null -> message(payload, false)
            kind == "room_invite_status" -> changed("sync", id)
            kind != "read" -> changed(kind, id)
        }
    }

    private fun recover() {
        reset()
        if (closed || !active()) return
        connection(false)
        main.postDelayed(authenticateTask, retryMs)
        retryMs = (retryMs * 2).coerceAtMost(30_000)
    }

    private fun reset() {
        lease.invalidate()
        durableRecords.clear(); directPending = 0
        if (persist != null) { deliveredMessages.clear(); directMessageIds.clear() }
        generation++
        leaseRegistration?.close(); leaseRegistration = null
        observations.forEach { it.close() }
        observations.clear()
        sharedObservation?.close(); sharedObservation = null
        leaseRegistration?.close(); leaseRegistration = null
        main.removeCallbacksAndMessages(null)
        online = false; pending = false; draining = false
    }

    override fun close() {
        closed = true
        reset()
    }
}
