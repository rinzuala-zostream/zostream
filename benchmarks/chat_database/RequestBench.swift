import Foundation
import Combine
import ZoAnalytics

@main struct RequestBench {
 @MainActor static func main() async throws {
  let directory=URL(fileURLWithPath:NSTemporaryDirectory()).appendingPathComponent("zo-request-bench-"+UUID().uuidString)
  let disk=ChatDiskStore(directory:directory),owner="alice:phone"
  let factory:@MainActor ()->ZoChatClient = { let c=URLSessionConfiguration.ephemeral;c.protocolClasses=[CacheURLProtocol.self];return ZoChatClient(baseURL:URL(string:Api.baseURL)!,version:"benchmark",credentials:{AnalyticsCredentials(accessToken:"test",deviceToken:"phone",ownerKey:owner)},session:URLSession(configuration:c)) }
  func model(_ store:ChatDiskStore)->ChatViewModel {ChatViewModel(diskStore:store,clientFactory:factory)}
  var results=[[String:Any]]()
  func snapshot()->[String:Int] {var s=DBTrace.snapshot();s["history_api"]=CacheURLProtocol.script.historyRequests.count;s["sync_api"]=CacheURLProtocol.script.requests.filter{$0.contains("/sync?")}.count;s["message_records_delivered"]=CacheURLProtocol.script.delivered;return s}
  func record(_ name:String,_ before:[String:Int]) {let after=snapshot();results.append(["scenario":name,"counts":after.mapValues{$0}.reduce(into:[String:Int]()){r,e in r[e.key]=e.value-(before[e.key] ?? 0)}])}
  func settle(_ store:ChatDiskStore) async throws {
   try await Task.sleep(for:.milliseconds(150))
   for _ in 0..<3 { _=await store.revision(owner:owner,key:"global");try await Task.sleep(for:.milliseconds(20)) }
   _=await store.revision(owner:owner,key:"global")
   let trace=DBTrace.snapshot();precondition(trace["transaction_begins"]==trace["commits"]!+trace["rollbacks"]!)
  }
  var before=snapshot();let first=model(disk);await first.start(type:"global",contentId:nil,playbackSessionId:nil,playbackToken:{nil});try await settle(disk);precondition(first.messages.count==30);record("first_room_open",before);first.stop()
  before=snapshot();let cached=model(disk);await cached.start(type:"global",contentId:nil,playbackSessionId:nil,playbackToken:{nil});try await settle(disk);precondition(cached.messages.count==30);record("cached_room_reopen",before)
  before=snapshot();await cached.loadOlder();try await settle(disk);precondition(cached.messages.first?.id=="36");record("missing_older_pagination",before);cached.stop()
  let reopened=model(disk);await reopened.start(type:"global",contentId:nil,playbackSessionId:nil,playbackToken:{nil});try await settle(disk)
  before=snapshot();await reopened.loadOlder();try await settle(disk);precondition(reopened.messages.first?.id=="36");record("cached_older_pagination",before);reopened.stop();await disk.close()
  before=snapshot();let restarted=ChatDiskStore(directory:directory),last=model(restarted);await last.start(type:"global",contentId:nil,playbackSessionId:nil,playbackToken:{nil});try await settle(restarted);precondition(last.messages.count==30);record("app_restart_store_and_model",before);last.stop();await restarted.close()
  try JSONSerialization.data(withJSONObject:["environment":"macOS app model, scripted legacy HTTP transport, actual SQLite; counts are deltas; explicit DB transactions and implicit SQL writes separate","results":results],options:[.prettyPrinted,.sortedKeys]).write(to:URL(fileURLWithPath:CommandLine.arguments[1]))
  print("Request-count benchmark passed")
 }
}
