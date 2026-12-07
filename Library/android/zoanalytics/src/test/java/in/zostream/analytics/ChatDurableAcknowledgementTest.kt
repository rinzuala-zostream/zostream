package `in`.zostream.analytics
import android.os.Looper
import org.json.JSONObject
import org.junit.Assert.*
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.Shadows.shadowOf
import org.robolectric.annotation.Config
import java.io.Closeable
import java.time.Duration

@RunWith(RobolectricTestRunner::class)
@Config(sdk = [28])
class ChatDurableAcknowledgementTest {
    private class Source : ChatFirebaseSource {
        val values = mutableMapOf<String, (JSONObject) -> Unit>()
        val children = mutableMapOf<String, (String, JSONObject) -> Unit>()
        override fun authenticate(owner: String, loadToken: ((JSONObject?) -> Unit) -> Unit, ready: (String?) -> Unit) = ready("uid")
        override fun invalidate(owner: String, uid: String) {}
        override fun observe(path: String, limit: Int?, afterCursor: Long?, onValue: (JSONObject) -> Unit, onError: () -> Unit): Closeable {
            values[path] = onValue
            if (path.contains("/messages")) { assertEquals(30, limit); assertNull(afterCursor) }
            if (path == ".info/connected") onValue(JSONObject().put("value", true))
            return Closeable { values.remove(path) }
        }
        override fun observeChildren(path: String, limit: Int, afterCursor: Long, onChild: (String, JSONObject) -> Unit, onError: () -> Unit): Closeable {
            children[path] = onChild; return Closeable { children.remove(path) }
        }
    }
    @Test fun failedLeaseRenewalRetriesWhileConsumerStaysRegistered() {
        var attempts = 0
        val lease = ChatFirebaseLeaseCoordinator.register("lease-retry-${System.nanoTime()}", "receiver", "r", { _, _, done ->
            attempts++
            if (attempts == 1) done(null, "Temporary connection failure")
            else done(JSONObject().put("room_projection_refreshed", true).put("refresh_after_seconds", 60), null)
        }, { _, _ -> })
        shadowOf(Looper.getMainLooper()).idleFor(Duration.ofSeconds(2))
        assertEquals(2, attempts)
        lease.close()
    }

    @Test fun canonicalMessageStillArrivesAfterSyncCursorAdvances() {
        val source = Source()
        val received = mutableListOf<String>()
        val stream = ChatFirebaseStream(source, "receiver-${System.nanoTime()}", "r", 10, { true }, { path, _, done ->
            done(if (path == "firebase/lease") JSONObject().put("room_projection_refreshed", true).put("refresh_after_seconds", 60)
                else JSONObject().put("next_cursor", 20), null)
        }, {}, { _, _ -> }, { row, _ -> received.add(row.getString("id")) })
        stream.start()
        shadowOf(Looper.getMainLooper()).idleFor(Duration.ofSeconds(1))
        assertEquals(20L, stream.lastCursor)
        val record = JSONObject().put("id", "11").put("room_id", "r").put("cursor", 11)
            .put("sender_id", "bob").put("sender_name", "Bob").put("client_op_id", "op")
            .put("body", "Hello").put("created_at_iso", "2026-12-04T00:00:00Z")
        val callback = source.values.getValue("chat_v1/rooms/r/messages")
        callback(JSONObject().put("11", record))
        callback(JSONObject().put("11", record))
        assertEquals(listOf("11"), received)
        stream.close()
    }

    @Test fun directAndSharedCreateWaitForCommitWithoutAnotherSync() {
        val source = Source(); var requests = 0
        val pending = mutableListOf<Pair<ChatDurableSyncBatch, (Boolean) -> Unit>>()
        val stream = ChatFirebaseStream(source, "durable-${System.nanoTime()}", "r", 10, { true }, { path, _, done ->
            if (path == "firebase/lease") done(JSONObject().put("room_projection_refreshed", true).put("refresh_after_seconds", 60).put("shared_room_events_enabled", true), null)
            else { requests++; done(JSONObject().put("next_cursor", 10), null) }
        }, {}, { _, _ -> }, { _, _ -> }, sharedRoomEvents = true, persist = { batch, done -> pending.add(batch to done) })
        val main = shadowOf(Looper.getMainLooper())
        stream.start(); main.idleFor(Duration.ofSeconds(1))
        assertEquals(1, pending.size); pending.removeAt(0).second(true); main.idle()
        val record = JSONObject().put("id", "11").put("room_id", "r").put("cursor", 11).put("revision", 2)
            .put("sender_id", "bob").put("sender_name", "Bob").put("client_op_id", "op").put("body", "body").put("created_at_iso", "2026-12-04T00:00:00Z")
        source.values.getValue("chat_v1/rooms/r/messages")(JSONObject().put("11", record))
        source.children.getValue("chat_v1/rooms/r/change_events")("11", JSONObject().put("kind", "created").put("message_id", "11").put("cursor", 11).put("sequence", 1))
        main.idleFor(Duration.ofSeconds(1))
        assertEquals(1, requests); assertEquals(10L, stream.lastCursor)
        assertEquals("direct", pending.single().first.source)
        pending.removeAt(0).second(true); main.idleFor(Duration.ofSeconds(1))
        assertEquals("shared", pending.single().first.source); assertEquals(10L, stream.lastCursor)
        pending.removeAt(0).second(true); main.idle()
        assertEquals(11L, stream.lastCursor); assertEquals(1, requests)
        stream.close()
    }
    @Test fun retriesAreBoundedAndObsoleteAcknowledgementsIgnored() {
        val source = Source(); var applies = 0; var failures = 0; var requests = 0
        val stream = ChatFirebaseStream(source, "failed-${System.nanoTime()}", "r", 10, { true }, { path, _, done ->
            if (path == "firebase/lease") done(JSONObject().put("room_projection_refreshed", true).put("refresh_after_seconds", 60), null)
            else { requests++; done(JSONObject().put("next_cursor", 50), null) }
        }, {}, { kind, _ -> if (kind == "persistence_failed") failures++ }, { _, _ -> }, persist = { _, done -> applies++; done(false) })
        val main = shadowOf(Looper.getMainLooper()); stream.start(); main.idleFor(Duration.ofSeconds(12))
        assertEquals(3, applies); assertEquals(1, failures); assertEquals(1, requests)
        assertEquals(10L, stream.lastCursor); assertEquals(50L, stream.receivedCursor)
        stream.close()
        var ack: ((Boolean) -> Unit)? = null; var lease: ChatSyncLease? = null
        val late = ChatFirebaseStream(source, "late-${System.nanoTime()}", "r", 10, { true }, { path, _, done ->
            done(if (path == "firebase/lease") JSONObject().put("room_projection_refreshed", true).put("refresh_after_seconds", 60) else JSONObject().put("next_cursor", 60), null)
        }, {}, { _, _ -> }, { _, _ -> }, persist = { batch, done -> lease = batch.lease; ack = done })
        late.start(); main.idleFor(Duration.ofSeconds(1)); assertNotNull(ack)
        late.close(); assertFalse(lease!!.isValid); ack!!(true); main.idle(); assertEquals(10L, late.lastCursor)
    }
}
