#!/usr/bin/env python3
"""Host benchmark: unmodified app actor and SDK, disposable SQLite files."""
from pathlib import Path
import json, subprocess, tempfile, os, shutil
repo = Path(__file__).resolve().parents[2]
app = Path(os.environ.get('ZO_IOS_APP', '/Volumes/buannel/Zo Stream apple thar/Zo Stream'))
chat = (app/'Zo Stream/Pages/ChatView.swift').read_text()
with tempfile.TemporaryDirectory(prefix='zo-benchmark-build-') as tmp:
    p=Path(tmp); s=p/'Sources/Bench'; s.mkdir(parents=True)
    (p/'Package.swift').write_text('// swift-tools-version: 5.9\nimport PackageDescription\nlet package = Package(name:"Bench", platforms:[.macOS(.v13)], dependencies:[.package(name:"ZoAnalytics",path:'+json.dumps(str(repo/'Library/ios'))+')], targets:[.executableTarget(name:"Bench",dependencies:[.product(name:"ZoAnalytics",package:"ZoAnalytics")])])')
    benchmark_source=os.environ.get('ZO_BENCH_SOURCE','Bench.swift')
    support=(app/'Tests/ChatOfflineCacheChecks.swift').read_text().split('@main')[0]
    if benchmark_source == 'RequestBench.swift':
        support=support.replace('var requests: [String] = []','var requests: [String] = []\n    var delivered = 0')
        support=support.replace('return try JSONSerialization.data(withJSONObject: ["success": true, "data": data])', 'delivered += (data["messages"] as? [Any])?.count ?? 0\n            return try JSONSerialization.data(withJSONObject: ["success": true, "data": data])')
    (s/'Support.swift').write_text(support)
    start=chat.index('@MainActor\nfinal class ChatViewModel:')
    (s/'Model.swift').write_text('import Foundation\nimport Combine\nimport ZoAnalytics\n'+chat[chat.index('// Older chat endpoints'):chat.index('struct ChatUnreadBadge: View')]+chat[start:chat.index('private struct ChatMessageAppearance:',start)])
    if benchmark_source != 'Bench.swift':
        (s/'Trace.swift').write_text((repo/'benchmarks/chat_database/Trace.swift').read_text())
    if benchmark_source in ['ExtraBench.swift','DirectBench.swift','ScaleBench.swift']:
        (s/'Helpers.swift').write_text((repo/'benchmarks/chat_database/Bench.swift').read_text().split('@main')[0])
    for f in [app/'Zo Stream/Pages/ChatDiskStore.swift',app/'Zo Stream/Api/ParentalModeStore.swift',repo/'benchmarks/chat_database'/benchmark_source]:
        content=f.read_text()
        if f.name=='ChatDiskStore.swift' and benchmark_source!='Bench.swift' and benchmark_source!='ScaleBench.swift':
            content=content.replace('func exec(_ sql: String, _ values: [String?] = []) throws {','func exec(_ sql: String, _ values: [String?] = []) throws {\n            let measurementStart=ProcessInfo.processInfo.systemUptime*1000; defer { DBTrace.sql(sql, measurementStart) }')
        (s/f.name).write_text(content)
    simulator=os.environ.get('ZO_IOS_SIMULATOR_UDID')
    output=repo/'benchmarks/chat_database'/({'ExtraBench.swift':'ios-simulator-extra-results.json'}.get(benchmark_source,'ios-simulator-results.json') if simulator else {'RequestBench.swift':'ios-request-results.json','ExtraBench.swift':'ios-extra-results.json','DirectBench.swift':'ios-direct-results.json','MigrationBench.swift':'ios-migration-memory.json','ScaleBench.swift':'ios-ledger-scaling.json'}.get(benchmark_source,'ios-results.json'))
    if os.environ.get('ZO_BENCH_OUTPUT_DIR'):
        output=Path(os.environ['ZO_BENCH_OUTPUT_DIR'])/output.name
        output.parent.mkdir(parents=True,exist_ok=True)
    if simulator:
        sdk=subprocess.check_output(['xcrun','--sdk','iphonesimulator','--show-sdk-path'],text=True).strip()
        flags=['-swift-version','5','-D','DEBUG','-g','-Onone','-sdk',sdk,'-target','arm64-apple-ios18.0-simulator','-module-cache-path','/private/tmp/zo-db-simulator-modules']
        library=p/'libZoAnalytics.dylib'
        subprocess.run(['xcrun','swiftc',*flags,'-parse-as-library','-emit-library','-emit-module','-module-name','ZoAnalytics',*[str(f) for f in (repo/'Library/ios/Sources/ZoAnalytics').glob('*.swift')],'-o',str(library),'-emit-module-path',str(p/'ZoAnalytics.swiftmodule')],check=True)
        executable=p/'Bench'
        subprocess.run(['xcrun','swiftc',*flags,'-parse-as-library',*[str(f) for f in s.glob('*.swift')],'-I',str(p),'-L',str(p),'-lZoAnalytics','-Xlinker','-rpath','-Xlinker',str(p),'-o',str(executable)],check=True)
        env=os.environ.copy();env['SIMCTL_CHILD_ZO_BENCH_ENV']='iOS Simulator actual production store; DEBUG arm64 simulator binary; not physical-device performance'
        staging=Path('/private/tmp/zo-db-simulator-artifacts');staging.mkdir(exist_ok=True)
        if benchmark_source=='ExtraBench.swift':
            shutil.copyfile(repo/'benchmarks/chat_database/ios-simulator-results.json',staging/'ios-simulator-results.json')
        staged_output=staging/output.name
        subprocess.run(['xcrun','simctl','spawn',simulator,str(executable),str(staged_output)],check=True,env=env)
        shutil.copyfile(staged_output,output)
    else:
        subprocess.run(['swift','run','--disable-sandbox','--package-path',str(p),'--scratch-path','/private/tmp/zo-db-benchmark-build','--cache-path','/private/tmp/zo-db-benchmark-cache','Bench',str(output)],check=True)
