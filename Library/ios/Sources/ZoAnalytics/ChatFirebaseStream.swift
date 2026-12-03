import Foundation

public struct ChatFirebaseToken: Decodable, Sendable {
    public let firebase_uid: String
    public let custom_token: String
    public let display_name: String?
    public let is_admin: Bool?
}

@MainActor
public protocol ChatFirebaseSource: AnyObject {
    func authenticate(owner: String, loadToken: @escaping @MainActor @Sendable () async throws -> ChatFirebaseToken) async throws -> String
    func invalidate(owner: String, uid: String)
    func observe(path: String, limit: UInt?, afterCursor: UInt64?, onValue: @escaping @MainActor @Sendable ([String: Any]) -> Void,
                 onError: @escaping @MainActor @Sendable () -> Void) -> @MainActor @Sendable () -> Void
}

struct ChatFirebaseLease: Decodable {
    let room_projection_refreshed: Bool
    let refresh_after_seconds: Int
}

struct ChatFirebaseSync: Decodable {
    struct Event: Decodable {
        let kind: String
        let cursor: UInt64
        let message_id: String?
        let message: ChatMessage?
    }
    let cursor_expired: Bool
    let next_cursor: UInt64
    let has_more: Bool
    let events: [Event]
}

@MainActor
final class ChatFirebaseStream {
    private let source: ChatFirebaseSource
    private let owner: String
    private let roomID: String?
    private let active: () -> Bool
    private let token: @MainActor @Sendable () async throws -> ChatFirebaseToken
    private let lease: (String?) async throws -> ChatFirebaseLease
    private let sync: (String, UInt64) async throws -> ChatFirebaseSync
    private let connection: (Bool) -> Void
    private let changed: (String, String?) -> Void
    private let message: (ChatMessage, Bool) -> Void
    private var observations: [@MainActor @Sendable () -> Void] = []
    private var deliveredMessages: Set<String> = []
    private var lifecycle: Task<Void, Never>?
    private var drainTask: Task<Void, Never>?
    private var generation = 0
    private var closed = false
    private var connected = false
    private var pending = false
    private var lastDrainAt = -1.0
    private var retrySeconds = 1
    private(set) var cursor: UInt64

    init(source: ChatFirebaseSource, owner: String, roomID: String?, cursor: UInt64,
         active: @escaping () -> Bool, token: @escaping @MainActor @Sendable () async throws -> ChatFirebaseToken,
         lease: @escaping (String?) async throws -> ChatFirebaseLease,
         sync: @escaping (String, UInt64) async throws -> ChatFirebaseSync,
         connection: @escaping (Bool) -> Void, changed: @escaping (String, String?) -> Void,
         message: @escaping (ChatMessage, Bool) -> Void) {
        self.source = source; self.owner = owner; self.roomID = roomID; self.cursor = cursor
        self.active = active; self.token = token; self.lease = lease; self.sync = sync
        self.connection = connection; self.changed = changed; self.message = message
    }

    private func valid(_ run: Int) -> Bool { !closed && generation == run && active() }

    func start() {
        let run = generation
        lifecycle = Task { [weak self] in
            guard let self, self.valid(run) else { return }
            do {
                let uid = try await self.source.authenticate(owner: self.owner, loadToken: self.token)
                guard self.valid(run) else { return }
                while !Task.isCancelled && self.valid(run) {
                    let grant: ChatFirebaseLease
                    do {
                        grant = try await self.lease(self.roomID)
                    } catch let failure as ChatFailure where failure.statusCode == 401 {
                        self.source.invalidate(owner: self.owner, uid: uid)
                        throw failure
                    }
                    guard self.valid(run) else { return }
                    if self.roomID != nil && !grant.room_projection_refreshed {
                        self.close()
                        self.changed("access_denied", nil)
                        return
                    }
                    if self.observations.isEmpty { self.attach(uid, run: run) }
                    let seconds = max(1, min(180, grant.refresh_after_seconds))
                    try await Task.sleep(nanoseconds: UInt64(seconds) * 1_000_000_000)
                }
            } catch {
                if !Task.isCancelled && self.valid(run) { self.recover() }
            }
        }
    }

    private func attach(_ uid: String, run: Int) {
        let failed: @MainActor @Sendable () -> Void = { [weak self] in
            if let self, self.valid(run) {
                self.source.invalidate(owner: self.owner, uid: uid)
                self.recover()
            }
        }
        observations.append(source.observe(path: ".info/connected", limit: nil, afterCursor: nil, onValue: { [weak self] snapshot in
            guard let self, self.valid(run), let value = snapshot["value"] as? Bool, self.connected != value else { return }
            self.connected = value
            self.connection(value)
            if value { self.scheduleDrain() }
        }, onError: failed))
        if let roomID {
            observations.append(source.observe(path: "chat_v1/rooms/\(roomID)/messages", limit: 30, afterCursor: nil, onValue: { [weak self] snapshot in
                guard let self, self.valid(run) else { return }
                self.retrySeconds = 1
                for value in snapshot.values {
                    guard let record = value as? [String: Any], let id = record["id"] as? String,
                          let recordCursor = (record["cursor"] as? NSNumber)?.uint64Value,
                          recordCursor > self.cursor, self.deliveredMessages.insert(id).inserted,
                          let message = self.liveMessage(record) else { continue }
                    self.message(message, false)
                }
                self.scheduleDrain()
            }, onError: failed))
        }
    }

    private func scheduleDrain(delay: Double = 0.3) {
        pending = true
        guard drainTask == nil, connected else { return }
        let run = generation
        let sinceLast = ProcessInfo.processInfo.systemUptime - lastDrainAt
        drainTask = Task { [weak self] in
            do { try await Task.sleep(nanoseconds: UInt64(max(delay, 1 - sinceLast) * 1_000_000_000)) } catch { return }
            guard let self, self.valid(run) else { return }
            await self.drain(run)
        }
    }

    private func drain(_ run: Int) async {
        guard connected && pending else { drainTask = nil; return }
        pending = false
        lastDrainAt = ProcessInfo.processInfo.systemUptime
        guard let roomID else { drainTask = nil; return }
        do {
            let response = try await sync(roomID, cursor)
            guard valid(run) else { return }
            if response.cursor_expired { changed("reconcile", nil) }
            for event in response.events {
                dispatch(event.kind, id: event.message_id, eventCursor: event.cursor, payload: event.message)
                guard valid(run) else { return }
            }
            cursor = response.next_cursor
            retrySeconds = 1
            drainTask = nil
            // Live events can arrive before the initial recovery request starts.
            // Drain anything newer than its response cursor as well.
            if response.has_more || pending { scheduleDrain() }
        } catch {
            guard valid(run) else { return }
            drainTask = nil
            scheduleDrain(delay: Double(retrySeconds))
            retrySeconds = min(30, retrySeconds * 2)
        }
    }

    private func liveMessage(_ record: [String: Any]) -> ChatMessage? {
        guard let sender = record["sender_id"] as? String, let createdAt = record["created_at_iso"] as? String else { return nil }
        var fields = record
        fields["user_id"] = sender
        fields["display_name"] = record["sender_name"]
        fields["is_admin"] = record["sender_is_admin"]
        fields["request_id"] = record["client_op_id"]
        fields["created_at"] = createdAt
        fields["movie_suggestion"] = record["suggestion"]
        fields["room_invite"] = record["invitation"]
        guard let data = try? JSONSerialization.data(withJSONObject: fields) else { return nil }
        return try? JSONDecoder().decode(ChatMessage.self, from: data)
    }

    private func dispatch(_ kind: String, id: String?, eventCursor: UInt64, payload: ChatMessage?) {
        switch (kind, payload) {
        case ("created", .some(let item)):
            if deliveredMessages.insert(item.id).inserted { message(item, false) }
        case ("deleted", .some(let item)): message(item, false)
        case ("room_invite_status", _): changed("sync", id)
        case ("read", _): break
        default: changed(kind, id)
        }
    }

    private func recover() {
        reset()
        connection(false)
        let run = generation
        let delay = retrySeconds
        retrySeconds = min(30, retrySeconds * 2)
        lifecycle = Task { [weak self] in
            do { try await Task.sleep(nanoseconds: UInt64(delay) * 1_000_000_000) } catch { return }
            if let self, self.valid(run) { self.start() }
        }
    }

    private func reset() {
        generation += 1
        lifecycle?.cancel(); lifecycle = nil
        drainTask?.cancel(); drainTask = nil
        observations.forEach { $0() }; observations.removeAll()
        connected = false; pending = false
    }

    func close() {
        closed = true
        reset()
    }
}
