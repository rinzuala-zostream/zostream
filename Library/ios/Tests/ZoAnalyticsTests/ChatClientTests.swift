import Foundation
import XCTest
@testable import ZoAnalytics

private final class ChatURLProtocol: URLProtocol {
    static var intercept: ((ChatURLProtocol) -> Bool)?
    static var handle: ((URLRequest) throws -> (Int, String))?
    var delayedFailure: DispatchWorkItem?
    override class func canInit(with request: URLRequest) -> Bool { true }
    override class func canonicalRequest(for request: URLRequest) -> URLRequest { request }
    override func startLoading() {
        if Self.intercept?(self) == true { return }
        do {
            let (status, body) = try Self.handle!(request)
            client?.urlProtocol(self, didReceive: HTTPURLResponse(url: request.url!, statusCode: status, httpVersion: nil, headerFields: ["Content-Type":"application/json"])!, cacheStoragePolicy: .notAllowed)
            client?.urlProtocol(self, didLoad: Data(body.utf8))
            client?.urlProtocolDidFinishLoading(self)
        } catch { client?.urlProtocol(self, didFailWithError: error) }
    }
    override func stopLoading() { delayedFailure?.cancel() }
}

@MainActor
private final class FirebaseFixture: ChatFirebaseSource {
    var observers: [String: @MainActor @Sendable ([String: Any]) -> Void] = [:]
    var messageCursors: [UInt64?] = []
    var childObservers: [String: @MainActor @Sendable (String, [String: Any]) -> Void] = [:]
    var initialValues: [String: Any] = [:]
    func authenticate(owner: String, loadToken: @escaping @MainActor @Sendable () async throws -> ChatFirebaseToken) async throws -> String { "uid" }
    func invalidate(owner: String, uid: String) {}
    func observe(path: String, limit: UInt?, afterCursor: UInt64?, onValue: @escaping @MainActor @Sendable ([String: Any]) -> Void,
                 onError: @escaping @MainActor @Sendable () -> Void) -> @MainActor @Sendable () -> Void {
        observers[path] = onValue
        if path.hasSuffix("/messages") { messageCursors.append(afterCursor) }
        if path == ".info/connected" { onValue(["value": true]) }
        else if limit == nil { onValue(["value": initialValues[path] ?? [:]]) }
        else { onValue(initialValues[path] as? [String: Any] ?? [:]) }
        return { [weak self] in self?.observers.removeValue(forKey: path) }
    }
    func observeMessages(path: String, limit: UInt, coverageVerified: Bool, coveredThrough: UInt64?,
                         onValue: @escaping @MainActor @Sendable ([String: Any]) -> Void,
                         onError: @escaping @MainActor @Sendable () -> Void) -> @MainActor @Sendable () -> Void {
        return observe(path: path, limit: limit, afterCursor: coverageVerified ? coveredThrough : nil,
                       onValue: onValue, onError: onError)
    }
    func observeChildren(path: String, limit: UInt, afterCursor: UInt64,
                         onChild: @escaping @MainActor @Sendable (String, [String: Any]) -> Void,
                         onError: @escaping @MainActor @Sendable () -> Void) -> @MainActor @Sendable () -> Void {
        childObservers[path] = onChild
        let rows = initialValues[path] as? [String: [String: Any]] ?? [:]
        rows.sorted { (($0.value["cursor"] as? NSNumber)?.uint64Value ?? 0) < (($1.value["cursor"] as? NSNumber)?.uint64Value ?? 0) }
            .filter { (($0.value["cursor"] as? NSNumber)?.uint64Value ?? 0) > afterCursor }
            .suffix(Int(limit)).forEach { onChild($0.key, $0.value) }
        return { [weak self] in self?.childObservers.removeValue(forKey: path) }
    }
}

final class ChatClientTests: XCTestCase {
    @MainActor
    func testMessageListenerUsesRecoveryBoundaryWithoutClaimingCacheCoverage() async throws {
        let fixture = FirebaseFixture()
        let stream = ChatFirebaseStream(source: fixture, owner: "coverage-owner", roomID: "r", cursor: 50,
            active: { true }, token: { ChatFirebaseToken(firebase_uid: "uid", custom_token: "token", display_name: nil, is_admin: nil) },
            lease: { _ in ChatFirebaseLease(room_projection_refreshed: true, refresh_after_seconds: 30) },
            sync: { _, _, _ in ChatFirebaseSync(cursor_expired: false, next_cursor: 0, has_more: false, events: []) },
            connection: { _ in }, changed: { _, _ in }, message: { _, _ in },
            messageCoverage: { (true, 42) })
        stream.start()
        for _ in 0..<50 where fixture.messageCursors.isEmpty { await Task.yield() }
        XCTAssertEqual(fixture.messageCursors, [50])
        stream.close()

        let fallback = ChatFirebaseStream(source: fixture, owner: "fallback-owner", roomID: "r", cursor: 75,
            active: { true }, token: { ChatFirebaseToken(firebase_uid: "uid", custom_token: "token", display_name: nil, is_admin: nil) },
            lease: { _ in ChatFirebaseLease(room_projection_refreshed: true, refresh_after_seconds: 30) },
            sync: { _, _, _ in ChatFirebaseSync(cursor_expired: false, next_cursor: 0, has_more: false, events: []) },
            connection: { _ in }, changed: { _, _ in }, message: { _, _ in })
        fallback.start()
        for _ in 0..<50 where fixture.messageCursors.count < 2 { await Task.yield() }
        XCTAssertEqual(fixture.messageCursors.last!, 75)
        fallback.close()
    }
    @MainActor
    func testIncrementalListenerStillRecoversMoreThanThirtyMissedMessages() async throws {
        let fixture = FirebaseFixture()
        var received: [String] = []
        var requested: [UInt64] = []
        let stream = ChatFirebaseStream(source: fixture, owner: "missed-history", roomID: "r", cursor: 50,
            active: { true }, token: { throw CancellationError() },
            lease: { _ in ChatFirebaseLease(room_projection_refreshed: true, refresh_after_seconds: 60) },
            sync: { _, cursor, _ in
                requested.append(cursor)
                let end: UInt64 = cursor == 50 ? 85 : 115
                let events = try ((cursor + 1)...end).map { number in
                    let message = try JSONDecoder().decode(ChatMessage.self, from: Data(
                        "{\"id\":\"\(number)\",\"room_id\":\"r\",\"user_id\":\"bob\",\"request_id\":\"op\",\"display_name\":\"Bob\",\"body\":\"Hello\",\"spoiler\":false,\"deleted\":false,\"created_at\":\"2026-12-07T00:00:00Z\"}".utf8))
                    return ChatFirebaseSync.Event(kind: "created", cursor: number, sequence: number, message_id: String(number), message: message)
                }
                return ChatFirebaseSync(cursor_expired: false, next_cursor: end, has_more: end < 115, events: events)
            }, connection: { _ in }, changed: { _, _ in }, message: { item, _ in received.append(item.id) })
        stream.start(); defer { stream.close() }
        for _ in 0..<300 where stream.cursor < 115 { try await Task.sleep(for: .milliseconds(10)) }
        XCTAssertEqual(fixture.messageCursors, [50])
        XCTAssertEqual(requested, [50, 85])
        XCTAssertEqual(received, (51...115).map(String.init))
        XCTAssertEqual(stream.cursor, 115)
    }

    @MainActor
    func testUnreadStreamClosesAndRequestsLegacyRecoveryWhenFlagIsDisabled() async throws {
        let fixture = FirebaseFixture()
        var recoveries = 0
        let stream = ChatFirebaseUnreadStream(source: fixture, owner: "alice", accountPath: "chat_v1/user_rooms/alice",
            rooms: [], accountRoomIDs: [], active: { true },
            token: { ChatFirebaseToken(firebase_uid: "uid", custom_token: "token", display_name: nil, is_admin: nil) },
            lease: { ChatFirebaseLease(room_projection_refreshed: true, refresh_after_seconds: 30, realtime_unread_enabled: false) },
            event: { _, _ in }, readState: { _, _ in }, recoverSummary: { recoveries += 1 }, connection: { _ in })
        stream.start()
        for _ in 0..<20 where recoveries == 0 { try await Task.sleep(for: .milliseconds(5)) }
        XCTAssertEqual(recoveries, 1)
        XCTAssertEqual(stream.leaseRefreshRequestCount, 1)
        XCTAssertTrue(fixture.observers.isEmpty)
        stream.close()
    }

    @MainActor
    func testUnreadAndRoomConsumersShareOneLeaseRenewalSchedule() async throws {
        let fixture = FirebaseFixture()
        fixture.initialValues["chat_v1/user_rooms/alice"] = ["r": true]
        var leaseScopes: [String] = []
        let unread = ChatFirebaseUnreadStream(source: fixture, owner: "lease-coordinator-test", accountPath: "chat_v1/user_rooms/alice",
            rooms: [], accountRoomIDs: ["r"], active: { true },
            token: { ChatFirebaseToken(firebase_uid: "uid", custom_token: "token", display_name: nil, is_admin: nil) },
            lease: {
                leaseScopes.append("account")
                return ChatFirebaseLease(room_projection_refreshed: true, refresh_after_seconds: 1)
            }, event: { _, _ in }, readState: { _, _ in }, recoverSummary: {}, connection: { _ in })
        unread.start()
        for _ in 0..<20 where fixture.observers["chat_v1/user_rooms/alice"] == nil { try await Task.sleep(for: .milliseconds(5)) }

        let room = ChatFirebaseStream(source: fixture, owner: "lease-coordinator-test", roomID: "r", cursor: 0,
            active: { true }, token: { ChatFirebaseToken(firebase_uid: "uid", custom_token: "token", display_name: nil, is_admin: nil) },
            lease: { roomID in
                leaseScopes.append(roomID ?? "account")
                return ChatFirebaseLease(room_projection_refreshed: true, refresh_after_seconds: 1)
            }, sync: { _, _, _ in ChatFirebaseSync(cursor_expired: false, next_cursor: 0, has_more: false, events: []) },
            connection: { _ in }, changed: { _, _ in }, message: { _, _ in })
        room.start()
        for _ in 0..<100 where fixture.observers["chat_v1/rooms/r/messages"] == nil { try await Task.sleep(for: .milliseconds(5)) }
        try await Task.sleep(for: .milliseconds(1150))

        XCTAssertEqual(leaseScopes.count, 3, "account and transcript must share the single 1-second renewal cadence")
        XCTAssertEqual(leaseScopes.first, "account")
        XCTAssertEqual(leaseScopes.last, "r")
        room.close(); unread.close()
    }

    @MainActor
    func testSharedRoomListenerDetachesOnLeaseRollback() async throws {
        let fixture = FirebaseFixture()
        var leases = 0
        let stream = ChatFirebaseStream(source: fixture, owner: "owner", roomID: "17", cursor: 0,
            active: { true }, token: { ChatFirebaseToken(firebase_uid: "uid", custom_token: "token", display_name: nil, is_admin: nil) },
            lease: { _ in
                leases += 1
                return ChatFirebaseLease(room_projection_refreshed: true, refresh_after_seconds: 1,
                    shared_room_events_enabled: leases == 1)
            }, sync: { _, _, _ in ChatFirebaseSync(cursor_expired: false, next_cursor: 0, has_more: false, events: []) },
            connection: { _ in }, changed: { _, _ in }, message: { _, _ in }, sharedRoomEvents: true)
        stream.start()
        for _ in 0..<100 where fixture.childObservers["chat_v1/rooms/17/change_events"] == nil {
            try await Task.sleep(for: .milliseconds(5))
        }
        XCTAssertNotNil(fixture.childObservers["chat_v1/rooms/17/change_events"])
        try await Task.sleep(for: .milliseconds(1150))
        XCTAssertNil(fixture.childObservers["chat_v1/rooms/17/change_events"])
        XCTAssertEqual(stream.leaseRefreshRequestCount, 2)
        stream.close()
    }

    @MainActor
    func testUnreadMetadataStreamDeduplicatesAndRecoversMissingRoomSequence() async throws {
        let fixture = FirebaseFixture()
        fixture.initialValues["chat_v1/user_rooms/alice"] = ["r": true]
        var events: [[String: Any]] = []
        var reads: [[String: Any]] = []
        var recoveries = 0
        let stream = ChatFirebaseUnreadStream(source: fixture, owner: "alice", accountPath: "chat_v1/user_rooms/alice",
            rooms: [ChatFirebaseUnreadRoomPath(id: "r", events: "chat_v1/rooms/r/unread_events",
                readState: "chat_v1/unread_state/alice/r", cursor: 2)], accountRoomIDs: ["r"],
            active: { true }, token: { ChatFirebaseToken(firebase_uid: "uid", custom_token: "token", display_name: nil, is_admin: nil) },
            lease: { ChatFirebaseLease(room_projection_refreshed: true, refresh_after_seconds: 30) },
            event: { _, value in events.append(value) }, readState: { _, value in reads.append(value) },
            recoverSummary: { recoveries += 1 }, connection: { _ in })
        stream.start()
        for _ in 0..<20 where fixture.childObservers["chat_v1/rooms/r/unread_events"] == nil {
            try await Task.sleep(for: .milliseconds(5))
        }
        let path = "chat_v1/rooms/r/unread_events"
        XCTAssertNotNil(fixture.childObservers[path])
        XCTAssertEqual(stream.leaseRefreshRequestCount, 1)
        fixture.childObservers[path]?("e3", ["cursor": 3, "kind": "created", "message_id": "51", "sender_id": "bob"])
        fixture.childObservers[path]?("e3", ["cursor": 3, "kind": "created", "message_id": "51", "sender_id": "bob"])
        XCTAssertEqual(events.count, 1)
        XCTAssertNil(events.first?["body"])
        fixture.childObservers[path]?("e4", ["cursor": 4, "kind": "created", "message_id": "52", "sender_id": "bob"])
        fixture.childObservers[path]?("e6", ["cursor": 6, "kind": "created", "message_id": "54", "sender_id": "bob"])
        XCTAssertEqual(recoveries, 1)
        let readPath = "chat_v1/unread_state/alice/r"
        fixture.observers[readPath]?(["value": ["revision": 2, "event_cursor": 4, "read_cursor": "51"]])
        fixture.observers[readPath]?(["value": ["revision": 1, "event_cursor": 3, "read_cursor": "50"]])
        XCTAssertEqual(reads.count, 1)
        XCTAssertEqual(reads.first?["read_revision"] as? String, "2")
        stream.close()
        XCTAssertTrue(fixture.observers.isEmpty)
    }

    @MainActor
    func testOnlyExplicitTranscriptVisibilitySuppressesPushAndHidingClearsIt() async throws {
        let config = URLSessionConfiguration.ephemeral
        config.protocolClasses = [ChatURLProtocol.self]
        let shown = expectation(description: "Visible transcript heartbeat")
        let hidden = expectation(description: "Hidden transcript heartbeat")
        ChatURLProtocol.handle = { request in
            if request.url!.path.hasSuffix("/heartbeat") {
                var data = request.httpBody ?? Data()
                if data.isEmpty, let stream = request.httpBodyStream {
                    stream.open(); defer { stream.close() }
                    var buffer = [UInt8](repeating: 0, count: 4096)
                    while true {
                        let count = stream.read(&buffer, maxLength: buffer.count)
                        if count <= 0 { break }
                        data.append(contentsOf: buffer.prefix(count))
                    }
                }
                let body = try JSONSerialization.jsonObject(with: data) as! [String: Any]
                let visible = body["visible"] as! Bool
                XCTAssertEqual(body["chat_visible"] as? Bool, visible)
                if visible { shown.fulfill() } else { hidden.fulfill() }
                return (200, #"{"success":true,"data":{"online_count":1}}"#)
            }
            return (200, #"{"success":true,"data":{"room_id":"17","room_type":"global","channel":"","websocket_url":"","user_id":"uid"}}"#)
        }
        defer { ChatURLProtocol.handle = nil }
        let client = ZoChatClient(baseURL: URL(string: "https://example.test")!, version: "test",
            credentials: { AnalyticsCredentials(accessToken: "token", deviceToken: "device", ownerKey: "owner") }, session: URLSession(configuration: config))
        XCTAssertFalse(client.suppressPushWhenVisible, "Playback and overlay clients must not mute chat notifications")
        client.suppressPushWhenVisible = true
        client.setRoomVisible(true)
        _ = try await client.join(type: "global", contentId: nil)
        await fulfillment(of: [shown], timeout: 3)
        client.close()
        await fulfillment(of: [hidden], timeout: 3)
    }

    @MainActor
    func testCanonicalFirebaseReceiptCompletesSendWhileHTTPIsStalled() async throws {
        let fixture = FirebaseFixture()
        let config = URLSessionConfiguration.ephemeral
        config.protocolClasses = [ChatURLProtocol.self]
        let posted = expectation(description: "HTTP send started")
        let initialSync = expectation(description: "Initial RTDB recovery complete")
        ChatURLProtocol.intercept = { proto in
            if proto.request.url?.path.hasSuffix("/messages") == true, proto.request.httpMethod == "POST" {
                posted.fulfill()
                let failure = DispatchWorkItem { proto.client?.urlProtocol(proto, didFailWithError: URLError(.timedOut)) }
                proto.delayedFailure = failure
                DispatchQueue.main.asyncAfter(deadline: .now() + 3, execute: failure)
                return true // Server accepted the write but its HTTP response is stalled.
            }
            return false
        }
        ChatURLProtocol.handle = { request in
            let path = request.url!.path
            let payload: String
            if path.hasSuffix("/join") {
                payload = #"{"room_id":"17","room_type":"global","channel":"","websocket_url":"","user_id":"uid","firebase_realtime":true,"sync_cursor":4}"#
            } else if path.hasSuffix("/lease") {
                payload = #"{"room_projection_refreshed":true,"refresh_after_seconds":60}"#
            } else {
                payload = #"{"events":[],"next_cursor":4,"has_more":false,"cursor_expired":false}"#
                initialSync.fulfill()
            }
            return (200, "{\"success\":true,\"data\":" + payload + "}")
        }
        defer { ChatURLProtocol.handle = nil; ChatURLProtocol.intercept = nil }
        let client = ZoChatClient(baseURL: URL(string: "https://example.test")!, version: "test",
            credentials: { AnalyticsCredentials(accessToken: "token", deviceToken: "device", ownerKey: "owner") }, session: URLSession(configuration: config))
        client.firebaseSource = fixture
        _ = try await client.join(type: "global", contentId: nil)
        defer { client.close() }
        await fulfillment(of: [initialSync], timeout: 3)
        for _ in 0..<20 { await Task.yield() }
        var finished = false
        let send = Task {
            let result = try await client.sendMessage(roomID: "17", payload: ["body": "Hello", "request_id": "op-123"])
            finished = true
            return result
        }
        await fulfillment(of: [posted], timeout: 3)
        for _ in 0..<100 where fixture.observers["chat_v1/rooms/17/messages"] == nil { await Task.yield() }
        XCTAssertNotNil(fixture.observers["chat_v1/rooms/17/messages"])
        var records: [String: Any] = [:]
        let ignoredReceipts = expectation(description: "Other operations remain unconfirmed")
        ignoredReceipts.expectedFulfillmentCount = 2
        client.onMessage = { message in if message.id != "503" { ignoredReceipts.fulfill() } }
        func receipt(_ id: String, sender: String, operation: String, cursor: Int) {
            records[id] = [
                "id": id, "room_id": "17", "sender_id": sender, "sender_name": sender, "client_op_id": operation,
                "body": "Hello", "spoiler": false, "deleted": false, "created_at_iso": "2026-11-27T00:00:00Z", "cursor": cursor
            ]
            fixture.observers["chat_v1/rooms/17/messages"]?(records)
        }
        receipt("501", sender: "bob", operation: "op-123", cursor: 5)
        receipt("502", sender: "uid", operation: "different-op", cursor: 6)
        await fulfillment(of: [ignoredReceipts], timeout: 2)
        XCTAssertFalse(finished, "Another sender or operation cannot confirm this send")
        receipt("503", sender: "uid", operation: "op-123", cursor: 7)
        let message = try await send.value
        XCTAssertTrue(finished)
        XCTAssertEqual(message.id, "503")

        let secondPost = expectation(description: "Next send started")
        ChatURLProtocol.intercept = { proto in
            guard proto.request.url?.path.hasSuffix("/messages") == true else { return false }
            secondPost.fulfill()
            return true
        }
        let interrupted = Task { try await client.sendMessage(roomID: "17", payload: ["body": "Second", "request_id": "op-456"]) }
        await fulfillment(of: [secondPost], timeout: 3)
        client.close()
        do { _ = try await interrupted.value; XCTFail("Closing chat must cancel pending sends") }
        catch { XCTAssertTrue(error is CancellationError) }
    }

    @MainActor
    func testUnconfirmedSendStillReportsTimeout() async throws {
        let config = URLSessionConfiguration.ephemeral
        config.protocolClasses = [ChatURLProtocol.self]
        ChatURLProtocol.handle = { _ in throw URLError(.timedOut) }
        defer { ChatURLProtocol.handle = nil }
        let client = ZoChatClient(baseURL: URL(string: "https://example.test")!, version: "test",
            credentials: { AnalyticsCredentials(accessToken: "token", deviceToken: "device", ownerKey: "owner") }, session: URLSession(configuration: config))
        defer { client.close() }
        do {
            _ = try await client.sendMessage(roomID: "17", payload: ["body": "Hello", "request_id": "op-123"])
            XCTFail("Unconfirmed sends must not report success")
        } catch { XCTAssertEqual((error as? URLError)?.code, .timedOut) }
    }

    @MainActor
    func testCanonicalMessageArrivesAfterSyncCursorAdvances() async throws {
        let fixture = FirebaseFixture()
        var received: [String] = []
        let stream = ChatFirebaseStream(source: fixture, owner: "receiver-race", roomID: "r", cursor: 10,
            active: { true }, token: { throw CancellationError() },
            lease: { _ in ChatFirebaseLease(room_projection_refreshed: true, refresh_after_seconds: 60) },
            sync: { _, _, _ in ChatFirebaseSync(cursor_expired: false, next_cursor: 20, has_more: false, events: []) },
            connection: { _ in }, changed: { _, _ in }, message: { item, _ in received.append(item.id) })
        stream.start()
        defer { stream.close() }
        try await Task.sleep(for: .milliseconds(500))
        XCTAssertEqual(stream.cursor, 20)
        let snapshot: [String: Any] = ["11": [
            "id": "11", "room_id": "r", "cursor": 11, "sender_id": "bob", "sender_name": "Bob",
            "client_op_id": "op", "body": "Hello", "spoiler": false, "deleted": false,
            "created_at_iso": "2026-12-04T00:00:00Z"
        ]]
        fixture.observers["chat_v1/rooms/r/messages"]?(snapshot)
        fixture.observers["chat_v1/rooms/r/messages"]?(snapshot)
        XCTAssertEqual(received, ["11"])
    }

    @MainActor
    func testReceiptArrivingBeforeInitialRecoveryIsStillDelivered() async {
        let fixture = FirebaseFixture()
        let delivered = expectation(description: "Receipt received during startup")
        let stream = ChatFirebaseStream(source: fixture, owner: "owner", roomID: "17", cursor: 4,
            active: { true }, token: { throw CancellationError() },
            lease: { _ in ChatFirebaseLease(room_projection_refreshed: true, refresh_after_seconds: 60) },
            sync: { _, _, _ in ChatFirebaseSync(cursor_expired: false, next_cursor: 4, has_more: false, events: []) },
            connection: { _ in }, changed: { _, _ in }, message: { item, _ in
                XCTAssertEqual(item.id, "501")
                delivered.fulfill()
            })
        stream.start()
        defer { stream.close() }
        for _ in 0..<100 where fixture.observers["chat_v1/rooms/17/messages"] == nil { await Task.yield() }
        XCTAssertNotNil(fixture.observers["chat_v1/rooms/17/messages"])
        fixture.observers["chat_v1/rooms/17/messages"]?(["501": [
            "id": "501", "room_id": "17", "sender_id": "uid", "sender_name": "Me", "client_op_id": "op",
            "body": "Hello", "spoiler": false, "deleted": false, "created_at_iso": "2026-11-27T00:00:00Z", "cursor": 5
        ]])
        await fulfillment(of: [delivered], timeout: 3)
    }

    @MainActor
    func testFirebaseDeliversLiveMessageWithoutAnotherSQLRequestAndDetaches() async {
        let fixture = FirebaseFixture()
        let catchUp = expectation(description: "SQL catch-up")
        let delivered = expectation(description: "RTDB message")
        let reaction = expectation(description: "Shared reaction event")
        var syncs = 0
        let stream = ChatFirebaseStream(source: fixture, owner: "owner", roomID: "17", cursor: 4,
            active: { true }, token: { throw CancellationError() },
            lease: { _ in ChatFirebaseLease(room_projection_refreshed: true, refresh_after_seconds: 60) },
            sync: { _, cursor, knownIDs in
                XCTAssertGreaterThanOrEqual(cursor, 4)
                syncs += 1
                if syncs == 1 { catchUp.fulfill() }
                XCTAssertTrue(knownIDs.isEmpty)
                let events = syncs > 1 ? [ChatFirebaseSync.Event(kind: "reactions", cursor: 6, sequence: 6, message_id: "501", message: nil)] : []
                if !events.isEmpty { return ChatFirebaseSync(cursor_expired: false, next_cursor: 6, has_more: false, events: events) }
                return ChatFirebaseSync(cursor_expired: false, next_cursor: 4, has_more: false, events: [])
            }, connection: { _ in }, changed: { kind, id in
                if kind == "reactions" && id == "501" { reaction.fulfill() }
            }, message: { item, overlay in
                XCTAssertEqual(item.user_id, "bob")
                XCTAssertFalse(overlay)
                delivered.fulfill()
            }, sharedRoomEvents: true, initialChangeSequence: 4)
        stream.start()
        await fulfillment(of: [catchUp], timeout: 3)
        XCTAssertNotNil(fixture.childObservers["chat_v1/rooms/17/change_events"])
        fixture.observers["chat_v1/rooms/17/messages"]?(["00000000000000000501": [
            "id": "501", "room_id": "17", "sender_id": "bob", "sender_name": "#Bob", "client_op_id": "request",
            "body": "Live", "spoiler": false, "deleted": false, "created_at_iso": "2026-11-27T00:00:00Z", "cursor": 5
        ]])
        await fulfillment(of: [delivered], timeout: 3)
        fixture.childObservers["chat_v1/rooms/17/change_events"]?("00000000000000000005", ["cursor": 5, "sequence": 5, "kind": "created", "message_id": "501"])
        try? await Task.sleep(for: .milliseconds(1200))
        XCTAssertEqual(syncs, 1, "Direct Firebase message delivery should suppress an unnecessary sync request")
        fixture.childObservers["chat_v1/rooms/17/change_events"]?("00000000000000000006", ["cursor": 6, "sequence": 6, "kind": "reactions", "message_id": "501"])
        await fulfillment(of: [reaction], timeout: 3)
        XCTAssertEqual(syncs, 2, "Reactions still use authorized sync")
        stream.close()
        XCTAssertTrue(fixture.observers.isEmpty)
    }
    func testMovieSuggestionQueryAndCacheRoundTrip() throws {
        XCTAssertNil(ChatMovieSuggestion.query(in: "/av"))
        XCTAssertEqual(ChatMovieSuggestion.query(in: "/ava"), "ava")
        XCTAssertNil(ChatMovieSuggestion.query(in: "/ava tar"))
        XCTAssertNil(ChatMovieSuggestion.query(in: "/watch"))
        XCTAssertNil(ChatMovieSuggestion.query(in: "/invite"))
        let data = Data(#"{"id":"1","room_id":"2","user_id":"alice","request_id":"r","display_name":"Alice","body":"Movie suggestion: Avatar","spoiler":false,"deleted":false,"created_at":"2026-11-25T00:00:00Z","movie_suggestion":{"id":"movie-1","title":"Avatar","poster":"https://example.test/poster.jpg"}}"#.utf8)
        let message = try JSONDecoder().decode(ChatMessage.self, from: data)
        let saved = try JSONEncoder().encode(message)
        let restored = try JSONDecoder().decode(ChatMessage.self, from: saved)
        XCTAssertEqual(restored.movie_suggestion?.id, "movie-1")
        XCTAssertEqual(restored.movie_suggestion, message.movie_suggestion)
        let old = try JSONDecoder().decode(ChatMessage.self, from: Data(#"{"id":"2","room_id":"2","user_id":"alice","request_id":"old","display_name":"Alice","body":"Old cached message","spoiler":false,"deleted":false,"created_at":"2026-11-25T00:00:00Z"}"#.utf8))
        XCTAssertNil(old.movie_suggestion)
    }

    func testInteractionMetadataDecodesWithoutRevealingSpoilerQuotes() throws {
        let message = try JSONDecoder().decode(ChatMessage.self, from: Data(#"{"id":"1","room_id":"2","user_id":"alice","request_id":"request","display_name":"Alice","body":"Reply","spoiler":false,"deleted":false,"created_at":"2026-10-30T10:00:00Z","reply_to_id":"9","reply":{"id":"9","user_id":"bob","display_name":"Bob","body":null,"spoiler":true,"deleted":false},"reactions":[{"emoji":"😂","count":2}],"my_reactions":["😂"],"moment":{"seconds":755,"content_type":"movie","content_id":"film-a"}}"#.utf8))
        XCTAssertEqual(message.reply_to_id, "9")
        XCTAssertTrue(message.reply?.spoiler == true)
        XCTAssertNil(message.reply?.body)
        XCTAssertEqual(message.reactions?.first?.count, 2)
        XCTAssertEqual(message.my_reactions, ["😂"])
        XCTAssertEqual(message.moment?.seconds, 755)
    }

    @MainActor
    func testInitialHistoryRequestsUnreadPositionAndMessagesTogether() async throws {
        let configuration = URLSessionConfiguration.ephemeral
        configuration.protocolClasses = [ChatURLProtocol.self]
        ChatURLProtocol.handle = { request in
            XCTAssertEqual(request.url?.path, "/api/v2/chat/rooms/1/messages")
            XCTAssertEqual(request.url?.query, "initial=1")
            return (200, #"{"success":true,"data":{"messages":[],"has_more":false,"first_unread_id":"9","initial_after":"8"}}"#)
        }
        let client = ZoChatClient(baseURL: URL(string: "https://example.test")!, version: "test", credentials: {
            AnalyticsCredentials(accessToken: "token", deviceToken: "device", ownerKey: "alice")
        }, session: URLSession(configuration: configuration))
        defer { client.close() }
        let page = try await client.history(roomId: "1", initial: true)
        XCTAssertEqual(page.first_unread_id, "9")
        XCTAssertEqual(page.initial_after, "8")
        ChatURLProtocol.handle = { request in
            XCTAssertEqual(request.url?.query, "initial=1&latest=1")
            return (200, #"{"success":true,"data":{"messages":[],"has_more":true,"first_unread_id":"9","initial_after":null}}"#)
        }
        let firstPage = try await client.history(roomId: "1", initial: true, latest: true)
        XCTAssertTrue(firstPage.has_more)
        XCTAssertNil(firstPage.initial_after)
        let legacy = try JSONDecoder().decode(ChatPage.self, from: Data(#"{"messages":[],"has_more":false}"#.utf8))
        XCTAssertNil(legacy.first_unread_id)
        XCTAssertNil(legacy.initial_after)
    }

    @MainActor
    func testDisconnectedTranscriptRecoversWithoutReopeningAndStopsOnClose() async throws {
        let configuration = URLSessionConfiguration.ephemeral
        configuration.protocolClasses = [ChatURLProtocol.self]
        ChatURLProtocol.handle = { _ in
            (200, #"{"success":true,"data":{"room_id":"1","room_type":"global","channel":"private-chat.1","websocket_url":"","user_id":"alice"}}"#)
        }
        let client = ZoChatClient(baseURL: URL(string: "https://example.test")!, version: "test", credentials: {
            AnalyticsCredentials(accessToken: "token", deviceToken: "device", ownerKey: "alice")
        }, session: URLSession(configuration: configuration))
        var polls = 0
        client.onChanged = { kind, _ in if kind == "poll" { polls += 1 } }
        defer { client.close() }
        _ = try await client.join(type: "global", contentId: nil)
        XCTAssertFalse(client.isConnected)
        try await Task.sleep(nanoseconds: 5_200_000_000)
        XCTAssertEqual(polls, 1)
        client.close()
        // Retain an observer to check that close cancels recovery, not just callbacks.
        client.onChanged = { kind, _ in if kind == "poll" { polls += 1 } }
        try await Task.sleep(nanoseconds: 5_200_000_000)
        XCTAssertEqual(polls, 1)
    }

    @MainActor
    func testResponseFormatsMatchAndroidAndPreserveServerErrors() async throws {
        struct Rooms: Decodable { let rooms: [String] }
        let configuration = URLSessionConfiguration.ephemeral
        configuration.protocolClasses = [ChatURLProtocol.self]
        let client = ZoChatClient(baseURL: URL(string: "https://example.test")!, version: "test", credentials: {
            AnalyticsCredentials(accessToken: "token", deviceToken: "device", ownerKey: "alice")
        }, session: URLSession(configuration: configuration))
        defer { client.close() }
        for body in [
            #"{"success":true,"data":{"rooms":["1"]}}"#,
            #"{"success":1,"data":{"rooms":["1"]}}"#,
            #"{"success":"true","data":{"rooms":["1"]}}"#,
            #"{"status":"success","result":{"rooms":["1"]}}"#,
            #"{"data":{"rooms":["1"]}}"#,
            #"{"rooms":["1"]}"#,
        ] {
            ChatURLProtocol.handle = { _ in (200, body) }
            let value = try await client.request("invite-rooms", as: Rooms.self)
            XCTAssertEqual(value.rooms, ["1"])
        }
        for (status, body) in [
            (403, #"{"success":false,"data":{},"message":"Room ended"}"#),
            (200, #"{"success":false,"rooms":["1"],"error":{"message":"Room ended"}}"#),
        ] {
            ChatURLProtocol.handle = { _ in (status, body) }
            do {
                let _: Rooms = try await client.request("invite-rooms", as: Rooms.self)
                XCTFail("A failed response must not be decoded as successful data")
            } catch { XCTAssertEqual(error.localizedDescription, "Room ended") }
        }
    }

    @MainActor
    func testExpiredCredentialRefreshRetriesOnceAndKeepsDeviceIdentity() async throws {
        struct Value: Decodable { let ok: Bool }
        let configuration = URLSessionConfiguration.ephemeral
        configuration.protocolClasses = [ChatURLProtocol.self]
        var token = "old-token"
        var requests = 0
        ChatURLProtocol.handle = { request in
            requests += 1
            XCTAssertEqual(request.value(forHTTPHeaderField: "Device-Token"), "device-a")
            XCTAssertEqual(request.value(forHTTPHeaderField: "X-Playback-Token"), "play-a")
            XCTAssertEqual(request.url?.path, "/api/v2/chat/rooms/1/messages")
            if requests == 1 { return (401, "{\"success\":false,\"data\":null,\"message\":\"Expired\"}") }
            XCTAssertEqual(request.value(forHTTPHeaderField: "Authorization"), "Bearer new-token")
            return (200, "{\"success\":true,\"data\":{\"ok\":true}}")
        }
        let client = ZoChatClient(baseURL: URL(string:"https://example.test")!, version:"test", credentials: {
            AnalyticsCredentials(accessToken:token,deviceToken:"device-a",ownerKey:"alice")
        }, playbackToken: { "play-a" }, refreshCredentials: { failed in
            XCTAssertEqual(failed,"old-token"); token = "new-token"
        }, session: URLSession(configuration:configuration))
        let result = try await client.request("rooms/1/messages", as: Value.self)
        XCTAssertTrue(result.ok); XCTAssertEqual(requests,2)
        client.close()
    }

    func testHistoryDecodesLargeStringIdentifiersAndDeletedMessages() throws {
        let data = Data(#"{"messages":[{"id":"9007199254740993","room_id":"2","user_id":"alice","request_id":"request","display_name":"Alice","body":null,"spoiler":false,"deleted":true,"created_at":"2026-10-24 10:00:00"}],"has_more":true}"#.utf8)
        let page = try JSONDecoder().decode(ChatPage.self,from:data)
        XCTAssertEqual(page.messages.first?.id,"9007199254740993")
        XCTAssertNil(page.messages.first?.body)
        XCTAssertTrue(page.messages.first!.deleted)
        XCTAssertTrue(page.has_more)
    }

    func testPrivateWatchCardAndRoomMetadataDecodeWithoutChangingPrivateRoomType() throws {
        let data = Data(#"{"id":"12","room_id":"2","user_id":"alice","request_id":"request","display_name":"Alice","body":"Watch Film A together","spoiler":false,"deleted":false,"created_at":"2026-10-27T10:00:00Z","watch_invite":{"session_id":"5","content_type":"movie","content_id":"film-a","content_title":"Film A"}}"#.utf8)
        let message = try JSONDecoder().decode(ChatMessage.self, from: data)
        XCTAssertEqual(message.watch_invite?.session_id, "5")
        XCTAssertEqual(message.watch_invite?.content_title, "Film A")
        let roomData = Data(#"{"room_id":"2","room_type":"invite","channel":"private-chat.2","websocket_url":"","user_id":"alice","is_host":true,"content_type":null,"watch_session":{"session_id":"5","content_type":"movie","content_id":"film-a","content_title":"Film A"}}"#.utf8)
        let room = try JSONDecoder().decode(ChatRoom.self, from: roomData)
        XCTAssertNil(room.content_type)
        XCTAssertEqual(room.watch_session?.session_id, "5")
    }

    func testOnlyClientChatEventsAreAllowlisted() {
        XCTAssertTrue(ProductEvent.supportedNames.contains("chat_opened"))
        XCTAssertTrue(ProductEvent.supportedNames.contains("chat_closed"))
        XCTAssertFalse(ProductEvent.supportedNames.contains("chat_message_sent"))
        XCTAssertFalse(ProductEvent.supportedNames.contains("chat_message_reported"))
    }
}

extension ChatClientTests {
    @MainActor func testDurableCommitGatesSharedCreateAndAvoidsAnotherSync() async throws {
        let fixture = FirebaseFixture(); var syncs = 0
        var waiting: [(ChatDurableSyncBatch, CheckedContinuation<Void, Error>)] = []
        let stream = ChatFirebaseStream(source: fixture, owner: "durable-sync", roomID: "r", cursor: 10,
            active: { true }, token: { throw CancellationError() },
            lease: { _ in ChatFirebaseLease(room_projection_refreshed: true, refresh_after_seconds: 60, shared_room_events_enabled: true) },
            sync: { _, _, _ in syncs += 1; return ChatFirebaseSync(cursor_expired: false, next_cursor: 10, has_more: false, events: []) },
            connection: { _ in }, changed: { _, _ in }, message: { _, _ in }, sharedRoomEvents: true,
            persist: { batch in try await withCheckedThrowingContinuation { waiting.append((batch, $0)) } })
        stream.start(); defer { stream.close() }
        for _ in 0..<200 where waiting.isEmpty { try await Task.sleep(for: .milliseconds(10)) }
        XCTAssertEqual(waiting.count, 1); waiting.removeFirst().1.resume()
        try await Task.sleep(for: .milliseconds(30))
        fixture.observers["chat_v1/rooms/r/messages"]?(["11": ["id": "11", "room_id": "r", "cursor": 11, "revision": 2,
            "sender_id": "bob", "sender_name": "Bob", "client_op_id": "op", "body": "Hello", "deleted": false,
            "spoiler": false, "created_at_iso": "2026-12-04T00:00:00Z"]])
        fixture.childObservers["chat_v1/rooms/r/change_events"]?("11", ["kind": "created", "message_id": "11", "cursor": 11, "sequence": 1])
        try await Task.sleep(for: .milliseconds(1200))
        XCTAssertEqual(syncs, 1); XCTAssertEqual(stream.cursor, 10); XCTAssertEqual(waiting.first?.0.source, "direct")
        waiting.removeFirst().1.resume()
        for _ in 0..<200 where waiting.isEmpty { try await Task.sleep(for: .milliseconds(10)) }
        XCTAssertEqual(waiting.first?.0.source, "shared"); XCTAssertEqual(stream.cursor, 10)
        waiting.removeFirst().1.resume(); try await Task.sleep(for: .milliseconds(30))
        XCTAssertEqual(stream.cursor, 11); XCTAssertEqual(syncs, 1)
    }
    @MainActor func testDurableFailureStopsAfterThreeAttemptsWithoutAdvancing() async throws {
        let fixture = FirebaseFixture(); var syncs = 0; var attempts = 0; var failed = false
        let stream = ChatFirebaseStream(source: fixture, owner: "durable-failure", roomID: "r", cursor: 10,
            active: { true }, token: { throw CancellationError() },
            lease: { _ in ChatFirebaseLease(room_projection_refreshed: true, refresh_after_seconds: 60) },
            sync: { _, _, _ in syncs += 1; return ChatFirebaseSync(cursor_expired: false, next_cursor: 500, has_more: false, events: []) },
            connection: { _ in }, changed: { kind, _ in if kind == "persistence_failed" { failed = true } }, message: { _, _ in },
            persist: { _ in attempts += 1; throw NSError(domain: "InjectedDiskFailure", code: 1) })
        stream.start(); defer { stream.close() }
        for _ in 0..<500 where !failed { try await Task.sleep(for: .milliseconds(10)) }
        XCTAssertTrue(failed); XCTAssertEqual(attempts, 3); XCTAssertEqual(syncs, 1)
        XCTAssertEqual(stream.cursor, 10); XCTAssertEqual(stream.receivedCursor, 500)
    }
}

extension ChatClientTests {
    @MainActor func testLateDurableAcknowledgementAfterRoomReplacementIsIgnored() async throws {
        let fixture = FirebaseFixture()
        var continuation: CheckedContinuation<Void, Error>?
        var acceptedLease: ChatSyncLease?
        var accountMatches = true
        let stream = ChatFirebaseStream(source: fixture, owner: "late-ack", roomID: "r", cursor: 10,
            active: { accountMatches }, token: { throw CancellationError() },
            lease: { _ in ChatFirebaseLease(room_projection_refreshed: true, refresh_after_seconds: 60) },
            sync: { _, _, _ in ChatFirebaseSync(cursor_expired: false, next_cursor: 9000, has_more: false, events: []) },
            connection: { _ in }, changed: { _, _ in }, message: { _, _ in },
            persist: { batch in acceptedLease = batch.lease; try await withCheckedThrowingContinuation { continuation = $0 } })
        stream.start()
        for _ in 0..<200 where continuation == nil { try await Task.sleep(for: .milliseconds(10)) }
        XCTAssertNotNil(continuation)
        accountMatches = false
        stream.close()
        XCTAssertFalse(acceptedLease?.isValid ?? true)
        continuation?.resume()
        try await Task.sleep(for: .milliseconds(30))
        XCTAssertEqual(stream.cursor, 10)
    }
}
