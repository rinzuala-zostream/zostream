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
    func observeMessages(path: String, limit: UInt, coverageVerified: Bool, coveredThrough: UInt64?, onValue: @escaping @MainActor @Sendable ([String: Any]) -> Void,
                         onError: @escaping @MainActor @Sendable () -> Void) -> @MainActor @Sendable () -> Void
    func observeChildren(path: String, limit: UInt, afterCursor: UInt64,
                         onChild: @escaping @MainActor @Sendable (String, [String: Any]) -> Void,
                         onError: @escaping @MainActor @Sendable () -> Void) -> @MainActor @Sendable () -> Void
}

public extension ChatFirebaseSource {
    func observeMessages(path: String, limit: UInt, coverageVerified: Bool, coveredThrough: UInt64?, onValue: @escaping @MainActor @Sendable ([String: Any]) -> Void,
                         onError: @escaping @MainActor @Sendable () -> Void) -> @MainActor @Sendable () -> Void {
        observe(path: path, limit: limit, afterCursor: coverageVerified ? coveredThrough : nil, onValue: onValue, onError: onError)
    }
}

struct ChatFirebaseLease: Decodable {
    let room_projection_refreshed: Bool
    let refresh_after_seconds: Int
    let realtime_unread_enabled: Bool?
    let shared_room_events_enabled: Bool?

    init(room_projection_refreshed: Bool, refresh_after_seconds: Int, realtime_unread_enabled: Bool? = nil,
         shared_room_events_enabled: Bool? = nil) {
        self.room_projection_refreshed = room_projection_refreshed
        self.refresh_after_seconds = refresh_after_seconds
        self.realtime_unread_enabled = realtime_unread_enabled
        self.shared_room_events_enabled = shared_room_events_enabled
    }
}

/// Shares one lease timer and one in-flight renewal across an account's RTDB consumers.
@MainActor
private final class ChatFirebaseLeaseCoordinator {
    private struct Member {
        let roomID: String?
        let renew: (String?) async throws -> ChatFirebaseLease
        let update: (ChatFirebaseLease?, Error?) -> Void
    }
    private final class Session {
        var members: [String: Member] = [:]
        var memberOrder: [String] = []
        var scope: String?
        var task: Task<Void, Never>?
        var pending = false
        var retrySeconds = 1
        var lastGrant: ChatFirebaseLease?
    }
    static let shared = ChatFirebaseLeaseCoordinator()
    private var sessions: [String: Session] = [:]

    func register(owner: String, id: String, roomID: String?, renew: @escaping (String?) async throws -> ChatFirebaseLease,
                  update: @escaping (ChatFirebaseLease?, Error?) -> Void) -> () -> Void {
        let session = sessions[owner] ?? Session()
        sessions[owner] = session
        if session.members[id] == nil { session.memberOrder.append(id) }
        session.members[id] = Member(roomID: roomID, renew: renew, update: update)
        let desired = desiredRoom(session)
        if !session.pending, session.scope == desired, session.task != nil, let grant = session.lastGrant {
            update(grant, nil)
        } else { refresh(owner, session) }
        return { [weak self, weak session] in
            guard let self, let session, self.sessions[owner] === session else { return }
            session.members.removeValue(forKey: id)
            session.memberOrder.removeAll { $0 == id }
            if session.members.isEmpty {
                session.task?.cancel()
                self.sessions.removeValue(forKey: owner)
            } else {
                let desired = self.desiredRoom(session)
                if desired == nil, session.scope != nil { session.scope = nil }
                else { self.refresh(owner, session) }
            }
        }
    }

    private func desiredRoom(_ session: Session) -> String? {
        session.memberOrder.reversed().compactMap { session.members[$0]?.roomID }.first
    }

    private func latestMember(_ session: Session) -> Member? {
        session.memberOrder.reversed().compactMap { session.members[$0] }.first
    }

    private func refresh(_ owner: String, _ session: Session) {
        let scope = desiredRoom(session)
        guard !session.pending, session.scope != scope || session.task == nil else { return }
        session.task?.cancel(); session.task = nil
        session.scope = scope
        guard let member = latestMember(session) else { return }
        session.pending = true
        session.task = Task { [weak self, weak session] in
            do {
                let grant = try await member.renew(scope)
                guard let self, let session, self.sessions[owner] === session, !Task.isCancelled else { return }
                session.pending = false
                let currentScope = self.desiredRoom(session)
                guard currentScope == session.scope else { self.refresh(owner, session); return }
                session.retrySeconds = 1
                session.lastGrant = grant
                for current in session.members.values {
                    if let roomID = current.roomID, roomID != session.scope {
                        current.update(nil, ChatFailure(message: "Room lease scope changed.", statusCode: 403))
                    } else { current.update(grant, nil) }
                }
                try await Task.sleep(nanoseconds: UInt64(max(1, min(180, grant.refresh_after_seconds))) * 1_000_000_000)
                guard self.sessions[owner] === session else { return }
                session.task = nil
                self.refresh(owner, session)
            } catch {
                guard let self, let session, self.sessions[owner] === session, !Task.isCancelled else { return }
                session.pending = false
                for current in session.members.values { current.update(nil, error) }
                let delay = session.retrySeconds
                session.retrySeconds = min(30, session.retrySeconds * 2)
                let jitteredDelay = min(30.0, Double(delay) * Double.random(in: 0.8...1.2))
                do { try await Task.sleep(nanoseconds: UInt64(jitteredDelay * 1_000_000_000)) } catch { return }
                guard self.sessions[owner] === session else { return }
                session.task = nil
                self.refresh(owner, session)
            }
        }
    }
}

public struct ChatFirebaseUnreadRoomPath: Sendable {
    public let id: String
    public let events: String
    public let readState: String
    public let cursor: UInt64

    public init(id: String, events: String, readState: String, cursor: UInt64) {
        self.id = id; self.events = events; self.readState = readState; self.cursor = cursor
    }
}

struct ChatFirebaseSync: Decodable {
    typealias Event = ChatDurableSyncBatch.Event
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
    private let sync: (String, UInt64, [String]) async throws -> ChatFirebaseSync
    private let connection: (Bool) -> Void
    private let changed: (String, String?) -> Void
    private let message: (ChatMessage, Bool) -> Void
    private var sharedRoomEvents: Bool
    private let persist: (@MainActor (ChatDurableSyncBatch) async throws -> Void)?
    private let messageCoverage: (() -> (Bool, UInt64?))?
    private let streamID = UUID().uuidString
    private var leaseToken = ChatSyncLease()
    private var durableRecords: [String: UInt64] = [:]
    private var directPending = 0
    private var persistenceStopped = false
    private var failedBatch: ChatDurableSyncBatch?
    private(set) var receivedCursor: UInt64 = 0
    private(set) var observedCanonicalCursor: UInt64 = 0
    private func batch(_ source: String, run: Int, from: UInt64?, next: UInt64?, events: [ChatDurableSyncBatch.Event], messages: [ChatMessage]) -> ChatDurableSyncBatch {
        ChatDurableSyncBatch(account: owner, roomID: roomID ?? "", streamID: streamID, generation: run, batchID: UUID().uuidString,
            source: source, requestCursor: from, candidateCursor: next, events: events, messages: messages, lease: leaseToken)
    }
    private func commit(_ batch: ChatDurableSyncBatch) async -> Bool {
        guard let persist else { return true }
        for attempt in 0..<3 {
            guard valid(batch.generation), batch.lease.isValid, !Task.isCancelled else { return false }
            do {
                try await persist(batch)
                return valid(batch.generation) && batch.lease.isValid && !Task.isCancelled
            } catch {
                guard valid(batch.generation), !Task.isCancelled else { return false }
                if attempt < 2 { try? await Task.sleep(nanoseconds: UInt64(attempt + 1) * 1_000_000_000) }
            }
        }
        failedBatch = batch; persistenceStopped = true
        changed("persistence_failed", nil)
        return false
    }
    private var observations: [@MainActor @Sendable () -> Void] = []
    private var sharedObservation: (@MainActor @Sendable () -> Void)?
    private var deliveredMessages: Set<String> = []
    private var directMessageIDs: [String] = []
    private var lifecycle: Task<Void, Never>?
    private var drainTask: Task<Void, Never>?
    private var generation = 0
    private var closed = false
    private var connected = false
    private var pending = false
    private var initialRecoveryPending = true
    private var lastDrainAt = -1.0
    private var retrySeconds = 1
    private var uid: String?
    private var leaseRegistration: (() -> Void)?
    private var changeSequence: UInt64
    private struct SharedChange {
        let cursor: UInt64
        let sequence: UInt64
        let kind: String
        let id: String
    }
    private var sharedChanges: [UInt64: SharedChange] = [:]
    private(set) var leaseRefreshRequestCount = 0
    private(set) var cursor: UInt64

    init(source: ChatFirebaseSource, owner: String, roomID: String?, cursor: UInt64,
         active: @escaping () -> Bool, token: @escaping @MainActor @Sendable () async throws -> ChatFirebaseToken,
         lease: @escaping (String?) async throws -> ChatFirebaseLease,
         sync: @escaping (String, UInt64, [String]) async throws -> ChatFirebaseSync,
         connection: @escaping (Bool) -> Void, changed: @escaping (String, String?) -> Void,
         message: @escaping (ChatMessage, Bool) -> Void, sharedRoomEvents: Bool = false,
         initialChangeSequence: UInt64 = 0,
         persist: (@MainActor (ChatDurableSyncBatch) async throws -> Void)? = nil,
         messageCoverage: (() -> (Bool, UInt64?))? = nil) {
        self.persist = persist
        self.messageCoverage = messageCoverage
        self.source = source; self.owner = owner; self.roomID = roomID; self.cursor = cursor
        self.active = active; self.token = token; self.lease = lease; self.sync = sync
        self.connection = connection; self.changed = changed; self.message = message
        self.sharedRoomEvents = sharedRoomEvents
        self.changeSequence = initialChangeSequence
    }

    private func valid(_ run: Int) -> Bool { !closed && generation == run && active() }

    func start() {
        let run = generation
        leaseToken.invalidate(); leaseToken = ChatSyncLease(); persistenceStopped = false
        lifecycle = Task { [weak self] in
            guard let self, self.valid(run) else { return }
            do {
                let uid = try await self.source.authenticate(owner: self.owner, loadToken: self.token)
                self.uid = uid
                guard self.valid(run) else { return }
                self.leaseRegistration?()
                let registration = ChatFirebaseLeaseCoordinator.shared.register(owner: self.owner,
                    id: "room:\(self.roomID ?? "account"):\(ObjectIdentifier(self))", roomID: self.roomID, renew: self.lease) { [weak self] grant, error in
                    guard let self, self.valid(run) else { return }
                    guard let grant else {
                        if let failure = error as? ChatFailure, failure.statusCode == 401 { self.source.invalidate(owner: self.owner, uid: uid) }
                        if let failure = error as? ChatFailure, failure.statusCode == 403 {
                            self.close(); self.changed("access_denied", nil); return
                        }
                        self.recover(); return
                    }
                    self.leaseRefreshRequestCount += 1
                    self.setSharedRoomEvents(grant.shared_room_events_enabled ?? self.sharedRoomEvents, run: run)
                    if self.roomID != nil && !grant.room_projection_refreshed {
                        self.close(); self.changed("access_denied", nil); return
                    }
                    if self.observations.isEmpty { self.attach(uid, run: run) }
                }
                if self.closed { registration() } else { self.leaseRegistration = registration }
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
            // Sync metadata and canonical messages arrive independently.
            // A later sync cursor must not suppress an unseen live message.
            let messageStartCursor = cursor
            // History is loaded separately; sync recovers every event after this
            // boundary. Do not download the old latest page merely to discard it
            // below. This is a live-feed boundary, not proof of cache coverage.
            observations.append(source.observe(path: "chat_v1/rooms/\(roomID)/messages", limit: 30,
                afterCursor: messageStartCursor, onValue: { [weak self] snapshot in
                guard let self, self.valid(run) else { return }
                self.retrySeconds = 1
                for value in snapshot.values {
                    guard let record = value as? [String: Any], let id = record["id"] as? String,
                          let recordCursor = (record["cursor"] as? NSNumber)?.uint64Value,
                          recordCursor > messageStartCursor, self.deliveredMessages.insert(id).inserted,
                          let message = self.liveMessage(record) else { continue }
                    self.observedCanonicalCursor = max(self.observedCanonicalCursor, recordCursor)
                    self.message(message, false)
                    if self.persist != nil {
                        self.directPending += 1
                        let batch = self.batch("direct", run: run, from: nil, next: nil, events: [], messages: [message])
                        Task { [weak self] in
                            guard let self else { return }
                            let accepted = await self.commit(batch)
                            guard self.valid(run) else { return }
                            self.directPending -= 1
                            if accepted {
                                self.durableRecords[id] = message.cursor ?? recordCursor
                                self.directMessageIDs.removeAll { $0 == id }; self.directMessageIDs.append(id)
                                if !self.sharedChanges.isEmpty || self.pending { self.scheduleDrain() }
                            }
                        }
                    } else {
                        self.directMessageIDs.removeAll { $0 == id }
                        self.directMessageIDs.append(id)
                    }
                    if self.directMessageIDs.count > 100 { self.directMessageIDs.removeFirst(self.directMessageIDs.count - 100) }
                }
                if !self.sharedRoomEvents && (self.persist == nil || self.initialRecoveryPending) { self.scheduleDrain() }
            }, onError: failed))
            if sharedRoomEvents { attachSharedEvents(run: run, onError: failed) }
        }
    }

    private func attachSharedEvents(run: Int, onError: @escaping @MainActor @Sendable () -> Void) {
        guard sharedObservation == nil, let roomID else { return }
        sharedObservation = source.observeChildren(path: "chat_v1/rooms/\(roomID)/change_events", limit: 500,
            afterCursor: cursor, onChild: { [weak self] _, row in
                guard let self, self.valid(run),
                      let rawSequence = row["sequence"] as? NSNumber,
                      let rawCursor = row["cursor"] as? NSNumber else { return }
                let sequence = rawSequence.uint64Value
                guard sequence > self.changeSequence, sequence > 0, rawCursor.uint64Value > 0 else { return }
                self.receivedCursor = max(self.receivedCursor, rawCursor.uint64Value)
                self.sharedChanges[sequence] = SharedChange(cursor: rawCursor.uint64Value, sequence: sequence,
                    kind: row["kind"] as? String ?? "", id: row["message_id"] as? String ?? "")
                self.scheduleDrain()
            }, onError: onError)
    }

    private func setSharedRoomEvents(_ enabled: Bool, run: Int) {
        guard enabled != sharedRoomEvents else { return }
        sharedRoomEvents = enabled
        if enabled {
            let failed: @MainActor @Sendable () -> Void = { [weak self] in
                guard let self, self.valid(run) else { return }
                self.uid.map { self.source.invalidate(owner: self.owner, uid: $0) }
                self.recover()
            }
            attachSharedEvents(run: run, onError: failed)
        } else {
            sharedObservation?(); sharedObservation = nil
            scheduleDrain()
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
        if persist == nil && sharedRoomEvents && coalesceDeliveredCreates() && !initialRecoveryPending {
            drainTask = nil
            return
        }
        if persistenceStopped || (persist != nil && directPending > 0) { pending = true; drainTask = nil; return }
        do {
            if persist != nil && sharedRoomEvents && !initialRecoveryPending {
                var sequence = changeSequence, nextCursor = cursor
                var creates: [ChatDurableSyncBatch.Event] = []
                while let next = sharedChanges[sequence + 1], next.kind == "created", durableRecords[next.id] == next.cursor {
                    creates.append(.init(kind: "created", cursor: next.cursor, sequence: next.sequence, message_id: next.id))
                    sequence = next.sequence; nextCursor = max(nextCursor, next.cursor)
                }
                if !creates.isEmpty {
                    let accepted = await commit(batch("shared", run: run, from: cursor, next: nextCursor, events: creates, messages: []))
                    guard valid(run) else { return }
                    drainTask = nil
                    if accepted {
                        cursor = nextCursor; changeSequence = sequence
                        sharedChanges = sharedChanges.filter { $0.key > changeSequence }
                        if !sharedChanges.isEmpty || pending { scheduleDrain() }
                    }
                    return
                }
            }
            var knownIDs: [String] = []
            for change in sharedChanges.values.sorted(by: { $0.sequence < $1.sequence }) where
                change.kind == "created" && (persist == nil ? deliveredMessages.contains(change.id) : durableRecords[change.id] == change.cursor)
                    && change.id.range(of: "^[A-Za-z0-9_-]{1,128}$", options: .regularExpression) != nil {
                if !knownIDs.contains(change.id) { knownIDs.append(change.id) }
                if knownIDs.count == 100 { break }
            }
            for id in directMessageIDs where !knownIDs.contains(id) && knownIDs.count < 100 { knownIDs.append(id) }
            let response = try await sync(roomID, cursor, knownIDs)
            guard valid(run) else { return }
            receivedCursor = max(receivedCursor, response.next_cursor)
            let accepted = await commit(batch("sync", run: run, from: cursor, next: response.next_cursor,
                events: response.events, messages: response.events.compactMap(\.message)))
            guard valid(run) else { return }
            if !accepted { drainTask = nil; return }
            if response.cursor_expired { changed("reconcile", nil) }
            for event in response.events {
                dispatch(event.kind, id: event.message_id, eventCursor: event.cursor, payload: event.message)
                if let sequence = event.sequence, sequence > changeSequence { changeSequence = sequence }
                if let id = event.message_id { directMessageIDs.removeAll { $0 == id } }
                guard valid(run) else { return }
            }
            cursor = max(cursor, response.next_cursor)
            sharedChanges = sharedChanges.filter { $0.key > changeSequence }
            initialRecoveryPending = false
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

    private func coalesceDeliveredCreates() -> Bool {
        while let next = sharedChanges[changeSequence + 1], next.kind == "created",
              deliveredMessages.contains(next.id) {
            changeSequence = next.sequence
            cursor = max(cursor, next.cursor)
            sharedChanges.removeValue(forKey: next.sequence)
            directMessageIDs.removeAll { $0 == next.id }
        }
        return sharedChanges.isEmpty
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
        if persist != nil && ["reactions", "pins"].contains(kind) { return } // Host presents committed mutation state.
        switch (kind, payload) {
        case ("created", .some(let item)):
            if deliveredMessages.insert(item.id).inserted { message(item, false) }
        case ("created", .none): break
        case ("deleted", .some(let item)): message(item, false)
        case ("room_invite_status", _): changed("sync", id)
        case ("read", _): break
        default: changed(kind, id)
        }
    }

    private func recover() {
        leaseRegistration?(); leaseRegistration = nil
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
        leaseToken.invalidate(); durableRecords.removeAll(); directPending = 0
        if persist != nil { deliveredMessages.removeAll(); directMessageIDs.removeAll() }
        generation += 1
        leaseRegistration?(); leaseRegistration = nil
        lifecycle?.cancel(); lifecycle = nil
        drainTask?.cancel(); drainTask = nil
        observations.forEach { $0() }; observations.removeAll()
        sharedObservation?(); sharedObservation = nil
        connected = false; pending = false
    }

    func close() {
        closed = true
        leaseRegistration?(); leaseRegistration = nil
        reset()
        uid = nil
    }
}

@MainActor
final class ChatFirebaseUnreadStream {
    private let source: ChatFirebaseSource
    private let owner: String
    private let accountPath: String
    private let rooms: [String: ChatFirebaseUnreadRoomPath]
    private let expectedAccountRooms: Set<String>
    private let active: () -> Bool
    private let token: @MainActor @Sendable () async throws -> ChatFirebaseToken
    private let lease: @MainActor @Sendable () async throws -> ChatFirebaseLease
    private let event: (String, [String: Any]) -> Void
    private let readState: (String, [String: Any]) -> Void
    private let recoverSummary: () -> Void
    private let connection: (Bool) -> Void
    private var observations: [@MainActor @Sendable () -> Void] = []
    private var cursors: [String: UInt64]
    private var readRevisions: [String: UInt64] = [:]
    private var lifecycle: Task<Void, Never>?
    private var generation = 0
    private var closed = false
    private var connected = false
    private var recoveryRequested = false
    private var retrySeconds = 1
    private var uid: String?
    private var leaseRegistration: (() -> Void)?
    private(set) var leaseRefreshRequestCount = 0

    init(source: ChatFirebaseSource, owner: String, accountPath: String, rooms: [ChatFirebaseUnreadRoomPath], accountRoomIDs: Set<String>,
         active: @escaping () -> Bool, token: @escaping @MainActor @Sendable () async throws -> ChatFirebaseToken,
         lease: @escaping @MainActor @Sendable () async throws -> ChatFirebaseLease,
         event: @escaping (String, [String: Any]) -> Void,
         readState: @escaping (String, [String: Any]) -> Void,
         recoverSummary: @escaping () -> Void, connection: @escaping (Bool) -> Void) {
        self.source = source; self.owner = owner; self.accountPath = accountPath
        self.rooms = Dictionary(rooms.map { ($0.id, $0) }, uniquingKeysWith: { _, last in last })
        self.expectedAccountRooms = accountRoomIDs
        self.cursors = Dictionary(rooms.map { ($0.id, $0.cursor) }, uniquingKeysWith: { _, last in last })
        self.active = active; self.token = token; self.lease = lease; self.event = event
        self.readState = readState; self.recoverSummary = recoverSummary; self.connection = connection
    }

    private func valid(_ run: Int) -> Bool { !closed && generation == run && active() }

    func start() {
        let run = generation
        lifecycle?.cancel()
        lifecycle = Task { [weak self] in
            guard let self, self.valid(run) else { return }
            do {
                self.uid = try await self.source.authenticate(owner: self.owner, loadToken: self.token)
                guard self.valid(run) else { return }
                self.leaseRegistration?()
                let registration = ChatFirebaseLeaseCoordinator.shared.register(owner: self.owner,
                    id: "unread:\(ObjectIdentifier(self))", roomID: nil, renew: { _ in try await self.lease() }) { [weak self] grant, error in
                    guard let self, self.valid(run) else { return }
                    guard let grant else { self.retry(); return }
                    self.leaseRefreshRequestCount += 1
                    if grant.realtime_unread_enabled == false {
                        self.close(); self.recoverSummary(); return
                    }
                    self.retrySeconds = 1
                    if self.observations.isEmpty { self.attach(run) }
                }
                if self.closed { registration() } else { self.leaseRegistration = registration }
            } catch let failure as ChatFailure {
                if failure.statusCode == 401, let uid = self.uid { self.source.invalidate(owner: self.owner, uid: uid) }
                if self.valid(run) { self.retry() }
            } catch {
                if self.valid(run) { self.retry() }
            }
        }
    }

    private func attach(_ run: Int) {
        let failed: @MainActor @Sendable () -> Void = { [weak self] in
            guard let self, self.valid(run) else { return }
            self.requestRecovery()
        }
        observations.append(source.observe(path: ".info/connected", limit: nil, afterCursor: nil, onValue: { [weak self] snapshot in
            guard let self, self.valid(run), let value = snapshot["value"] as? Bool, value != self.connected else { return }
            self.connected = value; self.connection(value)
        }, onError: failed))
        observations.append(source.observe(path: accountPath, limit: nil, afterCursor: nil, onValue: { [weak self] snapshot in
            guard let self, self.valid(run) else { return }
            let value = snapshot["value"] as? [String: Any] ?? [:]
            if Set(value.keys) != self.expectedAccountRooms { self.requestRecovery() }
        }, onError: failed))
        for (roomID, path) in rooms {
            observations.append(source.observeChildren(path: path.events, limit: 500, afterCursor: path.cursor, onChild: { [weak self] _, row in
                guard let self, self.valid(run), let raw = row["cursor"] as? NSNumber else { return }
                let cursor = raw.uint64Value
                let previous = self.cursors[roomID] ?? path.cursor
                if cursor <= previous { return }
                guard cursor == previous + 1 else { self.requestRecovery(); return }
                self.cursors[roomID] = cursor
                var delivered = row
                delivered["event_id"] = String(cursor)
                self.event(roomID, delivered)
            }, onError: failed))
            observations.append(source.observe(path: path.readState, limit: nil, afterCursor: nil, onValue: { [weak self] snapshot in
                guard let self, self.valid(run), let state = snapshot["value"] as? [String: Any] else { return }
                let revision = (state["revision"] as? NSNumber)?.uint64Value ?? 0
                guard revision > (self.readRevisions[roomID] ?? 0) else { return }
                self.readRevisions[roomID] = revision
                var delivered = state
                delivered["read_revision"] = String(revision)
                self.readState(roomID, delivered)
            }, onError: failed))
        }
    }

    private func requestRecovery() {
        guard !recoveryRequested, !closed else { return }
        recoveryRequested = true
        recoverSummary()
    }

    private func retry() {
        leaseRegistration?(); leaseRegistration = nil
        generation += 1
        observations.forEach { $0() }; observations.removeAll()
        lifecycle?.cancel(); lifecycle = nil
        connected = false; connection(false)
        let delay = retrySeconds
        retrySeconds = min(30, retrySeconds * 2)
        let run = generation
        lifecycle = Task { [weak self] in
            do { try await Task.sleep(nanoseconds: UInt64(delay) * 1_000_000_000) } catch { return }
            guard let self, self.valid(run) else { return }
            self.start()
        }
        requestRecovery()
    }

    func close() {
        guard !closed else { return }
        closed = true; generation += 1
        leaseRegistration?(); leaseRegistration = nil
        lifecycle?.cancel(); lifecycle = nil
        observations.forEach { $0() }; observations.removeAll()
        connected = false; uid = nil
    }
}
