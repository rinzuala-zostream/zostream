import Foundation
// Only compiled into disposable measurement executables; production files are unchanged.
enum DBTrace {
 static let lock=NSLock()
 static var begins=0,commits=0,rollbacks=0,implicitWrites=0,depth=0
 static var started:Double=0, durations=[Double]()
 static func sql(_ sql:String,_ start:Double) { lock.withLock {
  let end=ProcessInfo.processInfo.systemUptime*1000
  if sql.hasPrefix("BEGIN") { begins += 1;depth += 1;started=start }
  if sql=="COMMIT" { commits += 1;depth=max(0,depth-1);durations.append(end-started) }
  if sql=="ROLLBACK" { rollbacks += 1;depth=max(0,depth-1) }
  if depth==0 && ["INSERT","UPDATE","DELETE"].contains(where:sql.hasPrefix) { implicitWrites += 1 }
 } }
 static func snapshot()->[String:Int] {lock.withLock{["transaction_begins":begins,"commits":commits,"rollbacks":rollbacks,"implicit_write_statements":implicitWrites]}}
 static func takeDurations()->[Double] {lock.withLock{let v=durations;durations=[];return v}}
}
