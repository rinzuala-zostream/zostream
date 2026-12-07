import Foundation
import ZoAnalytics
@main struct ExtraBench {
 static func main() async throws {
  let original=try JSONSerialization.jsonObject(with:Data(contentsOf:URL(fileURLWithPath:CommandLine.arguments[1].replacingOccurrences(of:"ios-simulator-extra-results",with:"ios-simulator-results").replacingOccurrences(of:"ios-extra-results",with:"ios-results")))) as! [String:Any]
  guard FileManager.default.fileExists(atPath:original["database_directory"] as! String) else { throw NSError(domain:"BenchmarkRequiresFreshPrimaryDatabase",code:1) }
  let dir=URL(fileURLWithPath:original["database_directory"] as! String),owner="benchmark-100000",db=ChatDiskStore(directory:dir)
  _=await db.history(owner:owner,key:"global");_=DBTrace.takeDurations()
  var results=[String:Any]()
  var reads=[[String:Any]]()
  for n in [100,1000,10000,50000,100000] {
   let account="benchmark-\(n)"
   let unread=ChatUnreadStore.Room(room_id:"global",key:"global",unread_count:3,last_read_message_id:"10",first_unread_id:"11",last_message_id:"\(n)",event_cursor:"30",read_revision:"2",read_at:"1234")
   let timing=try await measure{try await db.persistUnread(owner:account,metadataKey:"unread",rows:[unread],baselines:["global":unread])}
   var cursor:UInt64=6_000_000
   let reaction=try await measure(15){cursor += 1;try await db.applySyncBatch(key:"global",batch:batch(account,[try message(1,6)],[.init(kind:"reactions",cursor:cursor,message_id:"1")],cursor))}
   let cold=await measure(7){_=await db.checkpoints(owner:"cold-"+UUID().uuidString,key:"global")}
   reads.append(["messages":n,"read_checkpoint":timing,"older_reaction_distinct_events":reaction,"cold_empty_initialization":cold])
  }
  results["read_checkpoint_by_size"]=reads
  _=await db.history(owner:owner,key:"global");_=DBTrace.takeDurations()
  results["post_ledger_single_upsert"]=await measure(15){await db.cachePage(owner:owner,key:"global",roomID:"global",page:ChatPage(messages:[try! message(100000,6)],has_more:false,last_message_id:"100100"))}
  results["post_ledger_transaction100"]=await measure(15){await db.cachePage(owner:owner,key:"global",roomID:"global",page:ChatPage(messages:try! (99901...100000).map{try message($0,6)},has_more:false,last_message_id:"100100"))}
  results["transaction_service_including_commit"]=stats(DBTrace.takeDurations())
  for i in 1...3 {await db.cachePage(owner:owner,key:"room:\(i)",roomID:"\(i)",page:ChatPage(messages:[],has_more:false))}
  var room=0
  results["rapid_room_switch"]=await measure(50){room=room%3+1;check(await db.history(owner:owner,key:"room:\(room)") != nil)}
  let heartbeat=Task { @MainActor in var delays=[Double](); for _ in 0..<100 {let t=now();try await Task.sleep(for:.milliseconds(5));delays.append(max(0,now()-t-5))};return stats(delays)}
  var ledger=await db.checkpoints(owner:owner,key:"global")
  let ledgerStorage=await Task.detached{inspect(file(dir,owner))}.value
  results["ledger_entries"]=Int((ledgerStorage["mutation_ledger_rows_bytes"] as! [[String]])[0][0])!
  var growth=[[String:Any]]()
  for count in [1,100,1000] {
   let rows=try (1...count).map{try message($0,6)}
   let events=rows.map{ChatDurableSyncBatch.Event(kind:"created",cursor:$0.cursor!,message_id:$0.id,message:$0)}
   let before=await Task.detached{inspect(file(dir,owner))}.value
   let start=now();try await db.applySyncBatch(key:"global",batch:batch(owner,rows,events,5_000_000+UInt64(count)))
   let after=await Task.detached{inspect(file(dir,owner))}.value
   growth.append(["canonical_created_events":count,"transaction_latency_ms":now()-start,"before":before,"after":after])
  }
  results["body_bearing_receipts"]=growth
  results["mainactor_5ms_heartbeat_extra_delay"]=try await heartbeat.value
  ledger=await db.checkpoints(owner:owner,key:"global");check(ledger.messageSyncCursor==nil && ledger.changeEventCursor==nil)
  results["transaction_service_receipt_workload"]=stats(DBTrace.takeDurations())
  await db.close()
  results["closed_storage"]=await Task.detached{inspect(file(dir,owner))}.value
  try JSONSerialization.data(withJSONObject:results,options:[.prettyPrinted,.sortedKeys]).write(to:URL(fileURLWithPath:CommandLine.arguments[1]))
  print("Supplemental ledger, body-bearing receipt, room switching, transaction service and MainActor heartbeat checks passed")
 }
}
