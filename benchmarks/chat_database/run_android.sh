#!/bin/sh
set -eu
REPO=$(CDPATH= cd -- "$(dirname -- "$0")/../.." && pwd)
APP=${ZO_ANDROID_APP:-/Volumes/buannel/ZoStreamNew}
cd "$APP"
export ZO_CHAT_BENCHMARK=1
export ZO_CHAT_BENCHMARK_OUTPUT="$REPO/benchmarks/chat_database/android-results.json"
./gradlew -I "$REPO/benchmarks/chat_database/android.init.gradle" :app:testDebugUnitTest --tests '*ChatDatabaseBenchmarkTest' --offline --rerun
