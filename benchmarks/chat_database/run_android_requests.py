#!/usr/bin/env python3
"""Temporarily instrument transaction boundaries, build test binary, restore exact source.

Only AtomicLong observers are injected. No SQL, control flow or persisted data changes.
Refuse to overwrite concurrent edits. The original source is restored even on test failure.
"""
from pathlib import Path
import os, re, subprocess
repo=Path(__file__).resolve().parents[2]
app=Path(os.environ.get('ZO_ANDROID_APP','/Volumes/buannel/ZoStreamNew'))
p=app/'app/src/main/java/com/buannel/studio/pvt/ltd/zostream/chat/ChatDiskStore.kt'
original=p.read_bytes(); source=original.decode()
source=re.sub(r'(\w+)\.beginTransaction\(\)',r'\1.beginTransaction().also { ChatBenchmarkCounters.begins.incrementAndGet() }',source)
source=re.sub(r'(\w+)\.setTransactionSuccessful\(\)',r'\1.setTransactionSuccessful().also { ChatBenchmarkCounters.successful.incrementAndGet() }',source)
source+='\ninternal object ChatBenchmarkCounters { @JvmField val begins=java.util.concurrent.atomic.AtomicLong(); @JvmField val successful=java.util.concurrent.atomic.AtomicLong() }\n'
instrumented=source.encode()
env=os.environ.copy();env.update(ZO_CHAT_BENCHMARK='1',ZO_CHAT_REQUEST_OUTPUT=str(repo/'benchmarks/chat_database/android-request-results.json'))
try:
    p.write_bytes(instrumented)
    subprocess.run(['./gradlew',':app:testDebugUnitTest','--tests','*ChatRequestBenchmarkTest','--offline','--rerun'],cwd=app,env=env,check=True)
finally:
    if p.read_bytes()!=instrumented: raise RuntimeError('Concurrent store edits detected; refusing to overwrite them')
    p.write_bytes(original)
