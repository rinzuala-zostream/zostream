import Foundation
import SQLite3
import Darwin
import ZoAnalytics
@main struct MigrationBench {
 static func main() async throws {
  guard let source=ProcessInfo.processInfo.environment["ZO_MIGRATION_SOURCE"] else{throw NSError(domain:"MissingMigrationSource",code:1)}
  let dir=URL(fileURLWithPath:NSTemporaryDirectory()).appendingPathComponent("zo-import-memory-"+UUID().uuidString),owner="migration-isolated"
  try FileManager.default.createDirectory(at:dir,withIntermediateDirectories:true)
  let sourceFile=dir.appendingPathComponent(Data(owner.utf8).base64EncodedString()+".json")
  try FileManager.default.copyItem(at:URL(fileURLWithPath:source),to:sourceFile)
  let db=ChatDiskStore(directory:dir)
  _=await db.checkpoints(owner:"warmup",key:"global");await db.close()
  func peak()->Int64{var r=rusage();getrusage(RUSAGE_SELF,&r);return Int64(r.ru_maxrss)}
  let before=peak(),start=ProcessInfo.processInfo.systemUptime
  let history=await db.history(owner:owner,key:"global")
  let elapsed=(ProcessInfo.processInfo.systemUptime-start)*1000,after=peak()
  precondition(history?.messages.count==30 && history?.messages.last?.id=="100000")
  await db.close()
  let result:[String:Any]=["environment":"macOS DEBUG actual actor importer; fixture generated in separate Python process; no message list constructed here","source_bytes":try FileManager.default.attributesOfItem(atPath:sourceFile.path)[.size]!,"baseline_process_peak_rss_bytes":before,"post_import_process_peak_rss_bytes":after,"increase_in_process_high_water_bytes":max(0,after-before),"import_and_latest30_ms":elapsed,"source_retained":FileManager.default.fileExists(atPath:sourceFile.path)]
  try JSONSerialization.data(withJSONObject:result,options:[.prettyPrinted,.sortedKeys]).write(to:URL(fileURLWithPath:CommandLine.arguments[1]))
  print("Isolated SQLite importer memory benchmark passed")
 }
}
