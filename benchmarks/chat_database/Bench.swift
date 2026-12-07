import Foundation
import SQLite3
import ZoAnalytics
import Darwin
func check(_ value: Bool, _ message: String = "Benchmark invariant failed") { precondition(value, message) }

func now() -> Double { ProcessInfo.processInfo.systemUptime * 1000 }
func rss() -> UInt64 { var r = rusage(); getrusage(RUSAGE_SELF, &r); return UInt64(r.ru_maxrss) }
func stats(_ a: [Double]) -> [String:Double] { let s=a.sorted(); return ["samples":Double(s.count),"median_ms":s[s.count/2],"p95_ms":s[min(s.count-1,Int(ceil(Double(s.count)*0.95))-1)],"max_ms":s.last!] }
func measure(_ count:Int=25, _ op:() async throws -> Void) async rethrows -> [String:Double] { var samples=[Double](); for _ in 0..<count { let t=now(); try await op(); samples.append(now()-t) }; return stats(samples) }
func message(_ id:Int, _ rev:Int=5) throws -> ChatMessage {
    let row:[String:Any] = ["id":"\(id)","room_id":"global","user_id":"sender-\(id%17)","request_id":"synthetic-\(id)","display_name":"Synthetic Viewer \(id%17)","body":String(repeating:"A synthetic chat message about this movie. ",count:7),"spoiler":false,"deleted":false,"created_at":"2026-12-04T10:20:30Z","cursor":id*10,"revision":rev,"reactions":[["emoji":"👍","count":3],["emoji":"❤️","count":2]],"my_reactions":["👍"],"reply_to_id":"\(max(1,id-1))","reply":["id":"\(max(1,id-1))","user_id":"sender-2","display_name":"Synthetic Viewer 2","body":"Earlier synthetic message","spoiler":false,"deleted":false]]
    return try JSONDecoder().decode(ChatMessage.self,from:JSONSerialization.data(withJSONObject:row))
}
func batch(_ owner:String,_ rows:[ChatMessage],_ events:[ChatDurableSyncBatch.Event]=[],_ cursor:UInt64=2_000_000)->ChatDurableSyncBatch { ChatDurableSyncBatch(account:owner,roomID:"global",streamID:"bench",generation:1,batchID:UUID().uuidString,source:"sync",requestCursor:0,candidateCursor:cursor,events:events,messages:rows,lease:ChatSyncLease()) }
func file(_ dir:URL,_ owner:String)->URL { dir.appendingPathComponent(Data(owner.utf8).base64EncodedString().replacingOccurrences(of:"/",with:"_")+".sqlite") }
func inspect(_ path:URL)->[String:Any] {
    var db:OpaquePointer?; check(sqlite3_open_v2(path.path,&db,SQLITE_OPEN_READONLY,nil)==SQLITE_OK); defer { sqlite3_close(db) }
    func query(_ sql:String)->[[String]] { var s:OpaquePointer?; check(sqlite3_prepare_v2(db,sql,-1,&s,nil)==SQLITE_OK,sql); defer { sqlite3_finalize(s) }; var rows=[[String]](); while sqlite3_step(s)==SQLITE_ROW { rows.append((0..<sqlite3_column_count(s)).map { sqlite3_column_text(s,$0).map{String(cString:$0)} ?? "NULL" }) }; return rows }
    func size(_ p:String)->UInt64 { ((try? FileManager.default.attributesOfItem(atPath:p)[.size]) as? NSNumber)?.uint64Value ?? 0 }
    return ["db_bytes":size(path.path),"wal_bytes":size(path.path+"-wal"),"shm_bytes":size(path.path+"-shm"),"rows":query("SELECT COUNT(*),COUNT(DISTINCT message_id) FROM chat_messages"),"mutation_ledger_rows_bytes":query("SELECT COUNT(*),COALESCE(SUM(length(CAST(mutation_key AS BLOB))+length(cursor)),0) FROM mutation_ledger"),"checkpoint_payload_bytes":query("SELECT COALESCE(SUM(length(CAST(payload AS BLOB))),0) FROM room_checkpoints"),"receipt_rows_bytes":query("SELECT COUNT(*),COALESCE(SUM(length(CAST(value AS BLOB))),0) FROM cache_metadata WHERE metadata_key LIKE 'sync_batch:%'"),"plans":["latest":query("EXPLAIN QUERY PLAN SELECT payload FROM chat_messages WHERE account='benchmark' AND room_key='global' ORDER BY message_num DESC LIMIT 30"),"older":query("EXPLAIN QUERY PLAN SELECT payload FROM chat_messages WHERE account='benchmark' AND room_key='global' AND message_num<50000 AND deleted=0 ORDER BY message_num DESC LIMIT 31")]]
}
@main struct Bench {
 static func main() async throws {
    let dir=URL(fileURLWithPath:NSTemporaryDirectory()).appendingPathComponent("zo-db-bench-"+UUID().uuidString); try FileManager.default.createDirectory(at:dir,withIntermediateDirectories:true)
    var results=[[String:Any]]()
    for n in [100,1000,10000,50000,100000] {
        let owner="benchmark-\(n)", db=ChatDiskStore(directory:dir); var timings=[String:Any]()
        timings["initialization"]=await measure(7) { await db.close(); _=await db.checkpoints(owner:owner,key:"global") }
        var peak=rss(); let t=now()
        for start in stride(from:1,through:n,by:1000) { let rows=try (start...min(n,start+999)).map{try message($0)}; await db.cachePage(owner:owner,key:"global",roomID:"global",page:ChatPage(messages:rows,has_more:false,last_message_id:"\(n)")); peak=max(peak,rss()) }
        let importMS=now()-t; let initialStorage=await Task.detached { inspect(file(dir,owner)) }.value
        check(await db.executionIsOffMainForTest())
        let phases=await db.phasesForTest()
        timings["latest30"]=await measure { check(await db.history(owner:owner,key:"global")?.messages.count==30) }
        let paginationRSSBefore=rss()
        timings["older30"]=await measure { check(await db.cachedPage(owner:owner,key:"global",before:"\(n-29)")?.messages.count==30) }
        let paginationRSSAfter=rss()
        timings["cached_range_checkpoint"]=await measure { _=await db.checkpoints(owner:owner,key:"global") }
        let single=try message(n,6), thirty=try (n-29...n).map{try message($0,6)}, hundred=try (n-99...n).map{try message($0,6)}
        for (name,rows) in [("single_upsert",[single]),("transaction30",thirty),("transaction100",hundred)] {
            timings[name]=await measure(15) { await db.cachePage(owner:owner,key:"global",roomID:"global",page:ChatPage(messages:rows,has_more:false,last_message_id:"\(n)")) }
        }
        timings["durable_batch100"]=try await measure(15) { try await db.applySyncBatch(key:"global",batch:batch(owner,hundred)) }
        let duplicate=batch(owner,hundred); try await db.applySyncBatch(key:"global",batch:duplicate)
        timings["duplicate_batch_replay"]=try await measure { try await db.applySyncBatch(key:"global",batch:duplicate) }
        let old=try message(1,6)
        var reactionCursor:UInt64=2_000_001
        timings["older_reaction_update"]=try await measure(15) { reactionCursor += 1; try await db.applySyncBatch(key:"global",batch:batch(owner,[old],[.init(kind:"reactions",cursor:reactionCursor,message_id:"1")])) }
        timings["read_outbox_update"]=try await measure { try await db.persistReadOutbox(owner:owner,pending:["global":UInt64(n)],acknowledged:[:]) }
        let unread=ChatUnreadStore.Room(room_id:"global",key:"global",unread_count:3,last_read_message_id:"10",first_unread_id:"11",last_message_id:"\(n)",event_cursor:"30",read_revision:"2",read_at:"1234")
        try await db.persistUnread(owner:owner,metadataKey:"unread",rows:[unread],baselines:["global":unread])
        timings["read_checkpoint"]=try await measure {try await db.persistUnread(owner:owner,metadataKey:"unread",rows:[unread],baselines:["global":unread])}
        timings["unread_restore"]=await measure { let value:[ChatUnreadStore.Room]?=await db.readMetadata(owner:owner,key:"unread",as:[ChatUnreadStore.Room].self); check(value?.count==1) }
        // Every child issues actor work without a blocking bridge. Queue probes measure scheduling + waiting.
        let workloadStart=now()
        let contention=try await withThrowingTaskGroup(of:(String,Double).self,returning:[String:[Double]].self) { g in
            for i in 1...100 { let row=try message(n+i); g.addTask { let t=now(); try await db.applySyncBatch(key:"global",batch:batch(owner,[row],[],UInt64(3_000_000+i))); return ("incoming_transaction",now()-t) } }
            for i in 1...25 { g.addTask { let t=now(); _=await db.cachedPage(owner:owner,key:"global",before:"\(n-i)"); return ("pagination",now()-t) }; g.addTask { let t=now(); try await db.persistReadOutbox(owner:owner,pending:["global":UInt64(n+i)],acknowledged:[:]); return ("checkpoint_transaction",now()-t) }; g.addTask { let t=now(); check(await db.executionIsOffMainForTest()); return ("queue_probe",now()-t) } }
            var values=[String:[Double]](); for try await (k,v) in g { values[k,default:[]].append(v) }; return values
        }
        let workloadMS=now()-workloadStart
        check(await db.pendingReads(owner:owner)["global"]==UInt64(n+25))
        check(try await db.syncPresentation(owner:owner,key:"global",ids:["\(n)"]).messages.first?.revision==6)
        timings["room_reopen"]=await measure { _=await db.history(owner:owner,key:"global") }
        timings["account_switch"]=await measure(15) { _=await db.history(owner:"other-\(n)",key:"global"); check(await db.history(owner:owner,key:"global") != nil) }
        timings["close_reopen"]=await measure(7) { await db.close(); check(await db.history(owner:owner,key:"global") != nil) }
        var ledgerGrowth=[[String:Any]]()
        for count in [1,100,1000,10000] {
            let events=(1...count).map{ChatDurableSyncBatch.Event(kind:"room_state_invalidated",cursor:UInt64(4_000_000+$0),message_id:"\($0)")}
            try await db.applySyncBatch(key:"global",batch:batch(owner,[],events,UInt64(4_000_000+count)))
            let observed=await Task.detached{inspect(file(dir,owner))}.value
            let mutationStats=(observed["mutation_ledger_rows_bytes"] as! [[String]])[0]
            var scaling=[String:Any]()
            for (name,rows) in [("single",[single]),("thirty",thirty),("hundred",hundred)] {
                scaling[name]=await measure(15){await db.cachePage(owner:owner,key:"global",roomID:"global",page:ChatPage(messages:rows,has_more:false,last_message_id:"\(n)"))}
            }
            ledgerGrowth.append(["submitted_distinct_events":count,"ledger_entries":Int(mutationStats[0])!,"ledger_key_cursor_bytes":Int(mutationStats[1])!,"write_latencies":scaling,"storage":observed])
        }
        var bodyReceipts=[[String:Any]]()
        if n==100000 {
            for count in [1,100,1000] {
                let rows=try (1...count).map{try message($0,6)}
                let events=rows.map{ChatDurableSyncBatch.Event(kind:"created",cursor:$0.cursor!,message_id:$0.id,message:$0)}
                let before=await Task.detached{inspect(file(dir,owner))}.value
                let timing=try await measure(7){try await db.applySyncBatch(key:"global",batch:batch(owner,rows,events,5_000_000+UInt64(count)))}
                let after=await Task.detached{inspect(file(dir,owner))}.value
                bodyReceipts.append(["canonical_created_events":count,"repetitions":7,"latency":timing,"before":before,"after":after])
            }
        }
        let storage=await Task.detached{inspect(file(dir,owner))}.value; check((storage["rows"] as! [[String]])[0]==["\(n+100)","\(n+100)"])
        // Three independent real JSON-to-SQLite migrations at every scale; retain all sources.
        var migrationTimes=[Double](), sourceBytes=0
        for sample in 0..<3 { let legacyOwner="migration-\(n)-\(sample)"; let rows=try (1...n).map{try message($0)}; let h=ChatDiskStore.History(roomID:"global",messages:rows,firstUnreadID:nil,hasOlder:false,hasNewer:false,ranges:[[1,UInt64(n)]],latestMessageID:"\(n)"); let hobj=try JSONSerialization.jsonObject(with:JSONEncoder().encode(h)); let data=try JSONSerialization.data(withJSONObject:["histories":["global":hobj],"metadata":[:]]); let path=file(dir,legacyOwner).deletingPathExtension().appendingPathExtension("json"); try data.write(to:path); sourceBytes=data.count; let t=now(); check(await db.history(owner:legacyOwner,key:"global")?.messages.count==30); migrationTimes.append(now()-t); check(FileManager.default.fileExists(atPath:path.path)) }
        await db.close()
        let result:[String:Any] = ["messages":n,"latency":timings,"import_ms":importMS,"initial_storage":initialStorage,"final_storage":storage,"concurrent_latency":contention.mapValues(stats),"concurrent_workload_ms":workloadMS,"ledger_growth":ledgerGrowth,"body_bearing_receipts":bodyReceipts,"migration":stats(migrationTimes),"json_source_bytes":sourceBytes,"process_peak_rss_bytes":max(peak,rss()),"pagination_highwater_before_bytes":paginationRSSBefore,"pagination_highwater_after_bytes":paginationRSSAfter,"thread_phases":Array(phases).sorted()]
        results.append(result)
        let output:[String:Any]=["environment":ProcessInfo.processInfo.environment["ZO_BENCH_ENV"] ?? "macOS Swift DEBUG host; actual app actor and system SQLite; synthetic data; process-wide RSS high water, not live allocations", "database_directory":dir.path,"results":results]
        try JSONSerialization.data(withJSONObject:output,options:[.prettyPrinted,.sortedKeys]).write(to:URL(fileURLWithPath:CommandLine.arguments[1]))
        print("iOS host benchmark completed \(n) messages, import \(importMS) ms")
    }
 }
}
