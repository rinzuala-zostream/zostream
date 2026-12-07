# Mobile Incremental Chat Synchronization

## Source changes

Android:

- `MobileChatFirebase.kt` now exposes `observeMessages(...)`, which requires an
  explicit verified-coverage flag and covered cursor. Verified ranges use an
  incremental RTDB cursor; unknown coverage intentionally falls back to the
  bounded latest page.
- `ChatDialog.kt` now loads the room checkpoint after join and primes the shared
  Firebase adapter for `rooms/<room>/messages` before room listeners attach.
- `Library/android/zoanalytics/.../ChatFirebaseStream.kt` now calls the
  coverage-aware `observeMessages(...)` API at the actual listener attachment
  point. `ZoChatClient.kt` exposes a room-scoped checkpoint provider and
  rejects stale room/account generations; `ChatDialog.kt` supplies the verified
  cursor and clears it on room changes.
- Existing `ChatDiskStore` checkpoint/range logic remains authoritative and is
  not replaced by maximum cached ID heuristics.

iOS:

- `Api/MobileChatFirebase.swift` now exposes the equivalent
  `observeMessages(...)` API with the same verified-coverage requirement.
- Existing `ChatDiskStore` range and checkpoint validation remains unchanged.
- `ChatView.swift` now loads the joined room checkpoint and primes
  `MobileChatFirebase.shared` before making the room visible; the listener uses
  the verified cursor only when `verifiedRanges` exists and `unverifiedTail` is
  false.
- `Library/ios/Sources/ZoAnalytics/ChatFirebaseStream.swift` now invokes the
  coverage-aware source API when attaching the room listener. `ZoChatClient.swift`
  passes a room-scoped provider, while `ChatView.swift` supplies coverage only
  for the current account, selection and room generation.

The helpers preserve open-room listener ownership, cancellation, account/room
generation checks, and bounded recovery. Production feature gates remain false.

The existing Android chat UI was not redesigned. `ChatDialog.join()` primes the
coverage hint before `setRoomVisible`; existing listener cleanup handles room
leave. Existing SwiftUI layout, composer, reactions, pins, scrolling, and Watch
Together code remain unchanged; `ChatView.connect()` performs the equivalent
checkpoint handoff before making the room visible.

## Query behavior

- First open or unknown coverage: latest bounded page (30 messages).
- Verified contiguous coverage: query starts strictly after the durable covered
  cursor; cached bodies are not re-read from RTDB.
- Older pagination remains SQLite-first and requests a server page only when the
  requested range is not covered.
- Realtime delivery remains open-room-only; unread metadata listeners remain
  body-free.

## Verification

The changed SDK and app were compiled with the writable disposable cache:

```text
GRADLE_USER_HOME=/private/tmp/zo-gradle ./gradlew :zoanalytics:testDebugUnitTest :app:testDebugUnitTest \
  --tests com.buannel.studio.pvt.ltd.zostream.chat.ChatHistoryTest \
  --tests com.buannel.studio.pvt.ltd.zostream.chat.ChatUnreadTrackerTest
BUILD SUCCESSFUL
```

```text
git diff --check — PASS
```

iOS application simulator builds remain host-blocked by CoreSimulator
permissions. The shared SDK was verified with writable host caches:

```text
HOME=/private/tmp/zo-swift-home CLANG_MODULE_CACHE_PATH=/private/tmp/zo-swift-cache \
SWIFT_MODULECACHE_PATH=/private/tmp/zo-swift-cache swift test --package-path Library/ios \
  --scratch-path /private/tmp/zo-swift --filter ChatClientTests.testMessageListenerUsesOnlyVerifiedContiguousCoverage
PASS (1 test)
```
The full SDK suite also passed (30 tests, 0 failures) in the same environment.

Android app synchronization tests passed with a writable disposable Gradle
cache:

```text
GRADLE_USER_HOME=/private/tmp/zo-gradle ./gradlew :app:testDebugUnitTest \
  --tests com.buannel.studio.pvt.ltd.zostream.chat.ChatHistoryTest \
  --tests com.buannel.studio.pvt.ltd.zostream.chat.ChatUnreadTrackerTest
BUILD SUCCESSFUL
```

## Remaining dependencies

No shared-SDK handoff remains outstanding. The listener receives a checkpoint
only when the store reports non-empty verified ranges, no known missing ranges,
no unverified tail and a positive server message cursor; otherwise it
deliberately uses latest-30 recovery. The cursor is used only as the RTDB
message query's ordered boundary, never as a substitute for coverage proof or
as a maximum cached ID. No backend rules, publication path, feature gate,
SQLite schema, or historical data was changed.
