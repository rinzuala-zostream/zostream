import Foundation
import ZoAnalytics
@main struct ScaleBench {
 static func main() async throws {
  let dir=URL(fileURLWithPath:NSTemporaryDirectory()).appendingPathComponent("zo-ledger-scaling-"+UUID().uuidString)
  let owner="exact-ledger",db=ChatDiskStore(directory:dir)
  let rows=try (1...1000).map{try message($0)}
  await db.cachePage(owner:owner,key:"global",roomID:"global",page:ChatPage(messages:rows,has_more:false,last_message_id:"1000"))
  var results=[[String:Any]]()
  for count in [0,1,100,1000,10000] {
   if count>0 {let events=(1...count).map{ChatDurableSyncBatch.Event(kind:"room_state_invalidated",cursor:UInt64($0),message_id:"\($0)")};try await db.applySyncBatch(key:"global",batch:batch(owner,[],events))}
   var timing=[String:Any]()
   for size in [1,30,100] {let values=try (1...size).map{try message($0,6)};timing["\(size)"]=await measure(15){await db.cachePage(owner:owner,key:"global",roomID:"global",page:ChatPage(messages:values,has_more:false,last_message_id:"1000"))}}
   let observed=await Task.detached{inspect(file(dir,owner))}.value
   let actual=Int((observed["mutation_ledger_rows_bytes"] as! [[String]])[0][0])!
   check(actual==count)
   results.append(["ledger_entries":actual,"latency":timing])
  }
  await db.close()
  try JSONSerialization.data(withJSONObject:["environment":"macOS DEBUG production store, independent 1000-message room, exact 0/1/100/1000/10000 mutation rows, no trace hooks","results":results],options:[.prettyPrinted,.sortedKeys]).write(to:URL(fileURLWithPath:CommandLine.arguments[1]))
  print("Exact ledger cardinality scaling benchmark passed")
 }
}
