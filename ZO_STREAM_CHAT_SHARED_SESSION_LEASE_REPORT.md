# Zo Stream Chat — Shared Firebase Session Lease Report

**Prepared:** 2026-12-04  
**Status:** Shared renewal ownership is implemented in Android and iOS SDKs. Local unit suites pass. No backend lease contract, Firebase rules, publication protocol, feature gate, or live data was changed.

## Previous session architecture

The Firebase token route verifies the Laravel session, checks any supplied `active_room_id` using the current room authorization path, writes one `chat_v1/access/{uid}/{session-key}` expiry with a 90-second maximum lifetime, and returns `refresh_after_seconds: 30`. The token variant additionally mints a Firebase custom token. The lease variant does not mint one. The access rule checks the expiry on RTDB reads; room rules independently check active room state, membership, block status, and room expiry/Watch Together exception.

Android and iOS each had separate lease loops in `ChatFirebaseUnreadStream` and `ChatFirebaseStream`. Thus, with both account unread and a transcript active, each could renew twice per minute. Room navigation did not require a new Firebase identity in the app adapters: both adapters already share the named `ZoStreamChat` Firebase app and single-flight sign-in, returning the current UID for the same owner. A new room still needs its own Laravel authorization check.

## Implemented shared ownership

Both SDKs now keep one lease coordinator per authenticated owner. Account and transcript consumers register with that coordinator; it owns the single timer and in-flight renewal, fans out the server response and capability flags, and closes when its final consumer unregisters. A room opening or room switch causes a scoped Laravel lease request so the new room is checked. Closing the room does not make a redundant account-scope request; the next server-defined renewal uses account scope. A mismatched room scope is denied to that room consumer rather than treating another room's grant as interchangeable.

The coordinator follows `refresh_after_seconds` (30 seconds from the current server), retries with bounded exponential backoff up to 30 seconds, and stops when there are no consumers. Lease failures drive the existing recovery path, which detaches protected listeners; 401 invalidates the matching Firebase source owner. Existing session lease expiry, room authorization, feature rollback, and explicit logout/revocation behavior are unchanged. No lease duration was increased.

The Firebase adapters already own the shared Firebase app/database instance and coalesce same-owner custom-token sign-in. No additional Firebase connection or auth layer was introduced. Account unread listeners remain body-free; active-room message and shared-change listeners remain room-scoped.

## Backend audit and operation counts

No backend operation was removed. A lease call still needs the Laravel session lookup, authenticated actor resolution, current room authorization when scoped, and an access-expiry write. The code performs one Firebase multi-location update call for the access path. Removing any of those checks or writes would weaken authorization or lease validity. The token route only mints a token when the SDK source actually needs Firebase sign-in; a valid same-owner Firebase auth state is reused.

The following compares steady state with both unread and one room consumer active. Before counts are derived from the two old 30-second loops; after counts were measured in mocked SDK tests, which used a one-second server interval and observed one initial account lease, one room authorization transition, and one shared renewal. The five-minute values are interval-based client estimates, not production telemetry.

| Scenario | Before | After | Evidence / note |
| --- | ---: | ---: | --- |
| Cold Firebase authentication | Up to 1 custom-token request per SDK sign-in | 1; same-owner sign-in is already single-flight and reused | Existing app adapter behavior; no production request telemetry |
| Five minutes, unread only | 10 lease renewals | 10 lease renewals | One consumer already had one loop; no claimed reduction |
| Five minutes, unread + room, steady state | 20 lease renewals | 10 lease renewals | Old two loops vs one coordinator; 50% fewer renewals |
| Open one room while unread is active | 1 room-scoped request in addition to account renewal as applicable | 1 room-scoped request | Required room check retained |
| Switch through 10 rooms | 10 room authorization requests; token exchange reused | 10 room authorization requests; token exchange reused | Room checks are intentionally retained |
| Open/close 20 times | Room-open checks plus two independent timers while active | 20 room-open checks; close does not force another API request | Action-count estimate; duration-dependent renewals excluded |
| API lease SQL work | `N × Q` | `N × Q` | `Q` is unchanged per-call session/actor/room work; exact route query count was not separately instrumented |
| Firebase access updates | One update per lease call | One update per lease call | Same endpoint behavior; 20 to 10 updates per steady five-minute in-room interval |

The dedicated iOS mocked coordination test observed three lease calls across unread start, room authorization, and the next one-second renewal. Android added the same direct coordinator request-count test; the Android SDK test task passed. These tests measure mock transport invocations, not Firebase billing, production SQL, or physical-device network traffic.

## Client and lifecycle behavior

- Startup still restores the existing cached unread state and requests the authoritative baseline through existing flows. Realtime unread listeners do not read message bodies.
- Realtime mode continues to avoid routine unread summary polling. Feature-off clients keep the existing legacy path.
- Incoming unread metadata and read-state snapshots continue to flow to the existing badge callbacks.
- Opening a room adds the authorized room listeners and one scoped grant. Switching rooms detaches the previous stream through existing room lifecycle cleanup and checks the next room.
- Shared room-event capability changes are broadcast to all registered consumers; disabled capabilities detach the corresponding listener on the next lease response.
- Closing a transcript unregisters its room consumer; the unread consumer remains active and renews under account scope at the next deadline.
- Firebase SDK connection ownership remains the app's shared Firebase instance. No new connection or listener-per-room renewal timer was added.
- Logout/account changes continue to close client streams; coordinator registrations are removed and stale-generation callbacks are ignored by existing stream guards.

This SDK-only change does not add new operating-system background/foreground hooks or alter movie-playback lifecycle behavior. Those remain owned by the host apps and were not verified on physical devices. It also does not change the app's existing policy for already cached badge/history data after access is revoked; RTDB listener cancellation prevents continued authorized live delivery, while HTTP recovery and UI cache handling remain as before.

## Feature gates and publication scope

All five existing gates remain false by default in `config/services.php`: `CHAT_REALTIME_UNREAD_ENABLED`, `CHAT_SHARED_ROOM_EVENTS_ENABLED`, `CHAT_SHARED_ROOM_EVENTS_ONLY`, `CHAT_SHARED_ROOM_EVENTS_COMPATIBILITY_VERIFIED`, and `CHAT_SHARED_ROOM_EVENTS_PUBLICATION_SAFE`. No environment value was changed.

The next successful server lease response remains the rollback signal. At the current server interval this is bounded by 30 seconds for an active connected coordinator; an offline client cannot receive the changed capability until it reconnects. Unread falls back through its existing recovery callback, and disabled shared-room events detach through existing stream code. This task did not change or claim to resolve the publication-safety blocker; experimental room-root CAS and leaf fencing remain out of scope.

## Modified files

- `Library/android/zoanalytics/src/main/java/in/zostream/analytics/ChatFirebaseStream.kt` — shared Android lease coordinator and transcript registration.
- `Library/android/zoanalytics/src/main/java/in/zostream/analytics/ChatFirebaseUnreadStream.kt` — account unread registration; independent renewal loop removed.
- `Library/android/zoanalytics/src/test/java/in/zostream/analytics/ChatRoomSwitchTest.kt` — shared renewal/request-count regression test.
- `Library/ios/Sources/ZoAnalytics/ChatFirebaseStream.swift` — shared iOS coordinator; transcript and unread consumers register with it.
- `Library/ios/Tests/ZoAnalyticsTests/ChatClientTests.swift` — shared renewal/request-count regression test.

## Verification

- `php artisan test --filter=ChatApiTest`: **32 tests, 554 assertions passed**. This validates existing endpoint/auth contracts; no backend code changed in this task.
- Android `./gradlew :app:testDebugUnitTest :zoanalytics:testDebugUnitTest --offline`: **BUILD SUCCESSFUL**. This includes the new coordinator test and the full app and SDK unit suites.
- iOS `swift test --scratch-path /private/tmp/zostream-shared-session-ios-build --cache-path /private/tmp/zostream-shared-session-ios-cache`: **27 tests passed** (18 chat SDK, 9 playback SDK), including the new shared-schedule test.
- `git diff --check`: passed after the implementation edits.
- Firebase Emulator authorization tests: attempted, but this run could not connect to `127.0.0.1:9000` because the current execution environment denied local socket access. Prior Phase 2/3 reports document successful rule tests against a local demo emulator; this turn made no Firebase rule changes.
- iOS host-app offline-cache checks: **passed** using `Tests/run_chat_offline_cache_checks.py` (unread metadata without history prefetch, bounded room opening, pagination, cached reopen, read acknowledgement, offline display, gap protection, account isolation, and revocation).
- Physical Android/iOS lifecycle checks were not run in this task.

## Limits and deployment

The five-minute reduction is demonstrated with mocked lease transports and derived from the 30-second interval; production API, SQL, Firebase operation, and Firebase wire-byte counters are not present. Exact SQL-query savings are consequently expressed per fewer lease request, not as a measured fixed number. The host applications' background suspension and foreground movie-playback behavior need device-level verification before claiming those lifecycle properties.

No deployment, commit, push, production Firebase access, live data modification, message deletion, SQLite migration, or feature-gate change was performed. Deployment is not required for this client-side optimization; release the updated SDKs with the current backend contract and retain all existing production gates in their current disabled state.
