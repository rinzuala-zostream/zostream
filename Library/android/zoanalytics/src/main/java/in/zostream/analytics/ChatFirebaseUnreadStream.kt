package `in`.zostream.analytics

import android.os.Handler
import android.os.Looper
import org.json.JSONObject
import java.io.Closeable

/** One foreground RTDB session fans in body-free unread metadata for all authorized rooms. */
internal class ChatFirebaseUnreadStream(
    private val source: ChatFirebaseSource,
    private val owner: String,
    private val accountPath: String,
    rooms: List<RoomPath>,
    accountRoomIds: Set<String>,
    private val active: () -> Boolean,
    private val request: (String, JSONObject?, (JSONObject?, String?) -> Unit) -> Unit,
    private val onEvent: (String, JSONObject) -> Unit,
    private val onReadState: (String, JSONObject) -> Unit,
    private val onRecovery: () -> Unit,
    private val onConnection: (Boolean) -> Unit,
) : Closeable {
    data class RoomPath(val id: String, val events: String, val readState: String, val cursor: Long)

    private val main = Handler(Looper.getMainLooper())
    private val paths = rooms.associateBy { it.id }
    private val expectedAccountRooms = accountRoomIds
    private val cursors = rooms.associate { it.id to it.cursor }.toMutableMap()
    private val readRevisions = mutableMapOf<String, Long>()
    private val observations = mutableListOf<Closeable>()
    private var generation = 0
    private var uid: String? = null
    private var leaseRegistration: Closeable? = null
    private var closed = false
    private var connected = false
    private var recoveryRequested = false
    private var retrySeconds = 1
    internal var leaseRefreshRequestCount = 0
        private set

    fun start() {
        val run = ++generation
        if (closed || !active()) return
        source.authenticate(owner, { result -> request("firebase/token", JSONObject()) { data, _ -> result(data) } }) { user ->
            if (valid(run)) {
                if (user == null) retry(run) else {
                    uid = user
                    leaseRegistration?.close()
                    val registration = ChatFirebaseLeaseCoordinator.register(owner, "unread:$this", null, request) { data, error ->
                        if (!valid(run)) return@register
                        if (data == null) {
                            if (error?.contains("Firebase session", ignoreCase = true) == true) source.invalidate(owner, user)
                            retry(run); return@register
                        }
                        leaseRefreshRequestCount++
                        if (data.has("realtime_unread_enabled") && !data.optBoolean("realtime_unread_enabled")) {
                            close(); onRecovery(); return@register
                        }
                        retrySeconds = 1
                        if (observations.isEmpty()) attach(run)
                    }
                    if (closed) registration.close() else leaseRegistration = registration
                }
            }
        }
    }

    private fun valid(run: Int) = !closed && generation == run && active()

    private fun attach(run: Int) {
        val fail = { if (valid(run)) requestRecovery() }
        observations += source.observe(".info/connected", null, null, { snapshot ->
            if (!valid(run)) return@observe
            val value = snapshot.optBoolean("value")
            if (connected != value) { connected = value; onConnection(value) }
        }, fail)
        observations += source.observe(accountPath, null, null, { snapshot ->
            if (!valid(run)) return@observe
            val value = snapshot.optJSONObject("value") ?: JSONObject()
            val actual = value.keys().asSequence().toSet()
            if (actual != expectedAccountRooms) requestRecovery()
        }, fail)
        for ((roomId, path) in paths) {
            observations += source.observeChildren(path.events, 500, path.cursor, { _, raw ->
                if (!valid(run)) return@observeChildren
                val cursor = raw.optLong("cursor", -1)
                if (cursor < 0) return@observeChildren
                val previous = cursors[roomId] ?: path.cursor
                if (cursor <= previous) return@observeChildren
                if (cursor != previous + 1) { requestRecovery(); return@observeChildren }
                cursors[roomId] = cursor
                onEvent(roomId, JSONObject(raw.toString()).put("event_id", cursor.toString()))
            }, fail)
            observations += source.observe(path.readState, null, null, { snapshot ->
                if (!valid(run)) return@observe
                val state = snapshot.optJSONObject("value") ?: return@observe
                val revision = state.optLong("revision", 0)
                if (revision <= (readRevisions[roomId] ?: 0)) return@observe
                readRevisions[roomId] = revision
                onReadState(roomId, JSONObject(state.toString()).put("read_revision", revision))
            }, fail)
        }
    }

    private fun requestRecovery() {
        if (recoveryRequested || closed) return
        recoveryRequested = true
        onRecovery()
    }

    private fun retry(run: Int) {
        leaseRegistration?.close(); leaseRegistration = null
        observations.forEach { it.close() }; observations.clear()
        connected = false; onConnection(false)
        val delay = retrySeconds
        retrySeconds = (retrySeconds * 2).coerceAtMost(30)
        if (valid(run)) main.postDelayed({ if (valid(run)) start() }, delay * 1_000L)
    }

    override fun close() {
        closed = true; generation++
        leaseRegistration?.close(); leaseRegistration = null
        main.removeCallbacksAndMessages(null)
        observations.forEach { it.close() }; observations.clear()
        connected = false; uid = null
    }
}
