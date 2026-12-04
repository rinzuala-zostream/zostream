import Foundation

/// A thread-safe lifetime token shared with the repository's executor.
public final class ChatSyncLease: @unchecked Sendable {
    private let lock = NSLock()
    private var active = true
    public init() {}
    public var isValid: Bool { lock.lock(); defer { lock.unlock() }; return active }
    func invalidate() { lock.lock(); active = false; lock.unlock() }
}

public struct ChatDurableSyncBatch: Sendable {
    public struct Event: Codable, Sendable {
        public let kind: String
        public let cursor: UInt64
        public let sequence: UInt64?
        public let message_id: String?
        public let message: ChatMessage?
        public init(kind: String, cursor: UInt64, sequence: UInt64? = nil, message_id: String? = nil, message: ChatMessage? = nil) {
            self.kind = kind; self.cursor = cursor; self.sequence = sequence; self.message_id = message_id; self.message = message
        }
    }
    public let account: String
    public let roomID: String
    public let streamID: String
    public let generation: Int
    public let batchID: String
    public let source: String
    public let requestCursor: UInt64?
    public let candidateCursor: UInt64?
    public let events: [Event]
    public let messages: [ChatMessage]
    public let lease: ChatSyncLease

    public init(account: String, roomID: String, streamID: String, generation: Int, batchID: String, source: String,
                requestCursor: UInt64?, candidateCursor: UInt64?, events: [Event], messages: [ChatMessage], lease: ChatSyncLease) {
        self.account = account; self.roomID = roomID; self.streamID = streamID; self.generation = generation
        self.batchID = batchID; self.source = source; self.requestCursor = requestCursor; self.candidateCursor = candidateCursor
        self.events = events; self.messages = messages; self.lease = lease
    }
}
