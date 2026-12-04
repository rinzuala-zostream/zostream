import Foundation
import ZoAnalytics
@MainActor
private final class FirebaseFixture: ChatFirebaseSource {
    var observers: [String: @MainActor @Sendable ([String: Any]) -> Void] = [:]
    var childObservers: [String: @MainActor @Sendable (String, [String: Any]) -> Void] = [:]
    var initialValues: [String: Any] = [:]
    func authenticate(owner: String, loadToken: @escaping @MainActor @Sendable () async throws -> ChatFirebaseToken) async throws -> String { "uid" }
    func invalidate(owner: String, uid: String) {}
    func observe(path: String, limit: UInt?, afterCursor: UInt64?, onValue: @escaping @MainActor @Sendable ([String: Any]) -> Void,
                 onError: @escaping @MainActor @Sendable () -> Void) -> @MainActor @Sendable () -> Void {
        if path.contains("/messages") { check(afterCursor == nil); check(limit == 30) }
        observers[path] = onValue
        if path == ".info/connected" { onValue(["value": true]) }
        else if limit == nil { onValue(["value": initialValues[path] ?? [:]]) }
        else { onValue(initialValues[path] as? [String: Any] ?? [:]) }
        return { [weak self] in self?.observers.removeValue(forKey: path) }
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

final class LiveProtocol: URLProtocol, @unchecked Sendable {
 static let lock=NSLock();static var histories=0,syncs=0
 override class func canInit(with request:URLRequest)->Bool {true}
 override class func canonicalRequest(for request:URLRequest)->URLRequest{request}
 override func startLoading(){
  let path=request.url!.path;let data:[String:Any]
  if path.hasSuffix("/join") {data=["room_id":"global","room_type":"global","channel":"","websocket_url":"","user_id":"uid","firebase_realtime":true,"sync_cursor":10,"shared_room_events":true]}
  else if path.hasSuffix("/lease"){data=["room_projection_refreshed":true,"refresh_after_seconds":60,"shared_room_events_enabled":true]}
  else {Self.lock.withLock{if path.hasSuffix("/sync"){Self.syncs += 1};if path.hasSuffix("/messages"){Self.histories += 1}};data=["events":[],"next_cursor":10,"has_more":false,"cursor_expired":false]}
  client?.urlProtocol(self,didReceive:HTTPURLResponse(url:request.url!,statusCode:200,httpVersion:nil,headerFields:nil)!,cacheStoragePolicy:.notAllowed)
  client?.urlProtocol(self,didLoad:try! JSONSerialization.data(withJSONObject:["success":true,"data":data]));client?.urlProtocolDidFinishLoading(self)
 }
 override func stopLoading(){}
 static func counts()->[String:Int]{lock.withLock{["history_api":histories,"sync_api":syncs]}}
}
@main struct DirectBench {
 @MainActor static func main() async throws {
  let dir=URL(fileURLWithPath:NSTemporaryDirectory()).appendingPathComponent("zo-direct-bench-"+UUID().uuidString),db=ChatDiskStore(directory:URL(fileURLWithPath:NSTemporaryDirectory()).appendingPathComponent("zo-direct-"+UUID().uuidString))
  _=dir
  var delivered=0,applies=0,failuresRemaining=0
  func snapshot()->[String:Int]{var s=LiveProtocol.counts();s.merge(DBTrace.snapshot()){_,b in b};s["message_records_delivered"]=delivered;s["persistence_callbacks"]=applies;return s}
  var rows=[[String:Any]]()
  func record(_ name:String,_ before:[String:Int]){let a=snapshot();rows.append(["scenario":name,"counts":a.reduce(into:[String:Int]()){r,e in r[e.key]=e.value-(before[e.key] ?? 0)}])}
  func make(_ source:FirebaseFixture,_ owner:String)->ZoChatClient {
   let config=URLSessionConfiguration.ephemeral;config.protocolClasses=[LiveProtocol.self]
   let client=ZoChatClient(baseURL:URL(string:"https://chat.test")!,version:"bench",credentials:{AnalyticsCredentials(accessToken:"test",deviceToken:"phone",ownerKey:owner)},session:URLSession(configuration:config))
   client.firebaseSource=source
   client.durableSyncApplier={batch in applies += 1;if failuresRemaining>0{failuresRemaining -= 1;await db.failNextSyncCommitForTest()};try await db.applySyncBatch(key:"global",batch:batch)}
   return client
  }
  func settle(_ ms:Int=300) async throws {try await Task.sleep(for:.milliseconds(ms))}
  let source=FirebaseFixture(),client=make(source,"direct-owner");_=await db.checkpoints(owner:"direct-owner",key:"global")
  var before=snapshot();_=try await client.join(type:"global",contentId:nil);for _ in 0..<300 where applies<1 {try await settle(10)};record("realtime_initial_recovery",before)
  before=snapshot();delivered += 1
  source.observers["chat_v1/rooms/global/messages"]?(["11":["id":"11","room_id":"global","cursor":11,"revision":2,"sender_id":"bob","sender_name":"Synthetic Bob","client_op_id":"bench-op","body":"Synthetic live message","deleted":false,"spoiler":false,"created_at_iso":"2026-12-04T00:00:00Z"]])
  for _ in 0..<300 where applies<2 {try await settle(10)};try await settle();record("direct_realtime_delivery",before)
  before=snapshot();source.childObservers["chat_v1/rooms/global/change_events"]?("11",["kind":"created","message_id":"11","cursor":11,"sequence":1]);for _ in 0..<300 where applies<3 {try await settle(10)};try await settle();record("matching_shared_created",before)
  client.close()
  let retrySource=FirebaseFixture(),retry=make(retrySource,"failed-owner");_=await db.checkpoints(owner:"failed-owner",key:"global");failuresRemaining=1
  before=snapshot();_=try await retry.join(type:"global",contentId:nil);try await settle(1800);record("failed_persistence_then_recovery",before);retry.close()
  FileHandle.standardError.write(try JSONSerialization.data(withJSONObject:rows,options:[.prettyPrinted]))
  let counts=rows.map{$0["counts"] as! [String:Int]};check(counts[0]["sync_api"]==1);check(counts[1]["sync_api"]==0 && counts[1]["commits"]==1);check(counts[2]["sync_api"]==0 && counts[2]["commits"]==1);check(counts[3]["sync_api"]==1 && counts[3]["rollbacks"]==1 && counts[3]["persistence_callbacks"]==2)
  await db.close()
  try JSONSerialization.data(withJSONObject:["environment":"Actual SDK client, existing Firebase source fixture, synthetic HTTP and actual temporary app SQLite, measured transactions","results":rows],options:[.prettyPrinted,.sortedKeys]).write(to:URL(fileURLWithPath:CommandLine.arguments[1]))
  print("SDK-to-SQLite direct/shared/retry request and transaction counters passed")
 }
}
