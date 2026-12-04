package `in`.zostream.analytics

import org.json.JSONArray
import java.util.concurrent.atomic.AtomicBoolean

/** Revoked on listener replacement, account change, room switch or close. */
class ChatSyncLease {
    private val active = AtomicBoolean(true)
    val isValid get() = active.get()
    internal fun invalidate() { active.set(false) }
}

/** Candidate progress describes applied local work, never complete server coverage. */
data class ChatDurableSyncBatch(
    val account: String,
    val roomId: String,
    val streamId: String,
    val generation: Int,
    val batchId: String,
    val source: String,
    val requestCursor: Long?,
    val candidateCursor: Long?,
    val events: JSONArray,
    val messages: JSONArray,
    val lease: ChatSyncLease,
)
