# Zo Stream Chat — Publication Safety Report

> **Update:** The native RTDB Emulator connection and empirical stale-worker reproduction are now documented in [ZO_STREAM_CHAT_PUBLICATION_SAFETY_POC_REPORT.md](ZO_STREAM_CHAT_PUBLICATION_SAFETY_POC_REPORT.md). The 8.2.0 SDK authentication blocker described below has been resolved by upgrading to 8.6.0. Production publication safety remains unverified; keep all gates false.

**Date:** 2026-12-03  
**Result:** Publication safety is **not verified**. The shared publication safety gate remains false.  
**Scope:** Phase 3 publication ordering across Laravel workers and Phase 2/3 cursor side effects.

## Finding

`ChatService::locked()` currently serializes work using a Redis lock with a 120 second lease and 10 second wait. `send()` reads the room state and request mapping, allocates a global cursor, builds the complete mutation, then calls `FirebaseChatStore::update()`. That store uses an unconditional RTDB multi-location `update()`; it carries no fencing token, compare-and-set condition, or conditional ETag.

If worker A's Redis lease expires while its Firebase request is delayed, worker B can acquire the room lock and publish newer room state. When A resumes, RTDB accepts A's update. A stale write can regress `last_message_id`, room `sync_cursor`, `unread_event_cursor`, shared `change_event_cursor`, and unread-state revisions; it can overwrite a duplicate request mapping, and authorization fields written by membership/block/closure operations can be restored by a stale membership-sensitive mutation. Message records use distinct global cursor keys, so the most direct risk is stale metadata/projections and mappings rather than overwriting an unrelated canonical message row. This ordering risk applies to Phase 2 unread events and Phase 3 dual publication as well as shared-only publication.

An ownership check immediately before `update()` would still leave a race between that check and RTDB's commit. Increasing the lease only moves the failure threshold. RTDB transactions on the whole room would provide an authoritative boundary but require reading and transacting the full room subtree, including message history, which violates this task's payload constraint. A transaction on only room state cannot atomically condition the sibling message, event, idempotency, and outbox paths. With the current RTDB layout and Admin SDK multi-path write, no efficient atomic fencing mechanism was identified. A data-layout/protocol change or RTDB-side serialization boundary is required before asserting safety.

## Code changes

- Added `CHAT_ROOM_LOCK_TTL_SECONDS` and `CHAT_ROOM_LOCK_WAIT_SECONDS` configuration in `config/services.php`. Defaults remain 120 and 10; these values only make shortened local fault tests injectable.
- Made the Firebase service-account path configurable through `FIREBASE_CREDENTIALS` so isolated emulator runs can use a throwaway identity rather than production credentials.
- Added `tests/integration/firebase_emulator_oauth.py`, a local-only OAuth token shim intended for the RTDB Emulator.
- Added `tests/integration/chat_publication_http.py`, a reusable authenticated HTTP concurrency check for distinct sends and duplicate request IDs.

These changes do **not** solve or attest publication safety.

## Integration environment and attempt

- Firebase CLI 15.37.0, Node 24.22.0, and Temurin 25.0.3 were available. The shell default selected OpenJDK 17, which the Firebase CLI rejects; explicitly selecting Temurin 25 allowed startup.
- Started RTDB Emulator using `--project demo-zostream --config firebase.json`. The CLI reported a demo project and loaded repository rules from `Library/firebase/database.rules.json` at `127.0.0.1:9000`.
- Started disposable MariaDB on localhost port 13306 with test-only user/session/catalog data; started isolated Redis on localhost port 16379; launched four PHP built-in HTTP workers at localhost port 18080 with a 2 second test lock lease.
- The API authentication request reached the workers, but FirebaseChatStore failed before the first room write. Kreait/RTDB returned `invalid_grant` for the fake emulator-only service account despite the local token shim. Thus no authenticated API mutation reached the emulator and no concurrency or fault-injection outcome is claimed.
- No production Firebase endpoint was used, no rules were deployed, and no live data was changed. Emulator, Redis, HTTP worker, OAuth shim, and MariaDB processes were stopped after the attempt.

## Verification

- `php artisan test --filter=ChatApiTest`: **32 tests, 554 assertions passed** (PHP 8.5 deprecation notices only).
- These are existing feature tests that bind `MemoryChatStore`; they are not evidence of multi-worker or Firebase Emulator publication safety.
- The HTTP concurrency script and short lock configuration were added but could not be run successfully because the emulator authentication bootstrap failed before room creation.
- No actual before/after Firebase operation counts or publication latency can be reported for this attempt. Existing test matrix counts in `ZO_STREAM_CHAT_PHASE_3_BACKEND_OPTIMIZATION_REPORT.md` remain synthetic/in-memory measurements.

## Gates and acceptance

The defaults remain false: `CHAT_REALTIME_UNREAD_ENABLED`, `CHAT_SHARED_ROOM_EVENTS_ENABLED`, `CHAT_SHARED_ROOM_EVENTS_ONLY`, `CHAT_SHARED_ROOM_EVENTS_COMPATIBILITY_VERIFIED`, and `CHAT_SHARED_ROOM_EVENTS_PUBLICATION_SAFE`.

Phase 3 publication safety acceptance is **incomplete**. Do not enable shared events or claim loss-free ordering until the emulator authentication issue is resolved, the delayed stale-worker and ambiguous-commit scenarios are exercised through actual HTTP workers and FirebaseChatStore, and an RTDB-authoritative safe publication design is implemented and verified. No notification outbox exactly-once guarantee is established by this work.
