# Zo Stream Chat — Safe Publication Implementation Report

**Date:** 2026-12-03  
**Status:** Prerequisite security gate evaluated. Production adapter and publication migration were **not** started because the proposed room-root Rules grant failed the mandated attack tests. A separate leaf-scoped, fencing POC passed its listed subset, but does not yet prove projection recovery or production-wide writer coverage. **Keep every production feature gate false.**

## Executive result

The room-root conditional CAS is not a safe production boundary for this schema. Against the actual RTDB Emulator, the restricted publisher could append a valid version/commit/message/event bundle while also deleting or modifying historical and authorization data. A `.write` grant at the room parent authorized descendants, and the rule did not compare all old and proposed children. Replacing the entire messages collection also passed and removed the seeded historical message.

A test-only alternative with no room-ancestor `.write` grant uses create-only leaf Rules, a short-lived room lease with a monotonically increasing fence, per-session server identities, and independently scoped read-state/projection identities. The Emulator rejected the tested history, membership, block, request, event, cross-room, stale-fence, and read-cursor attacks. This proves a narrower primitive, **not** an implementation-ready production protocol. Event/outbox completeness is deliberately recoverable projection work in that fixture and its recovery worker/checkpoint is not implemented or tested. Dynamic identity issuance, every mutation type, and all existing writer migrations also remain open.

Accordingly, implementation stopped before Stage 4. No `FirebaseChatStore`, `ChatService`, client, or production RTDB rules/data were changed for this task. This follows the request's ordered prerequisite: a failed authoritative boundary must not be integrated or bypassed with an unrestricted Admin writer.

## Stage 1 — Emulator-enforced room-root attack results

`tests/Integration/prepare_publication_poc_emulator.py` created a temporary Rules file under `/private/tmp`, based on the repository rules plus the previous room-root CAS fixture. Firebase CLI 15.37.0, Node 24.22.0, and Temurin Java 25.0.3 ran the `demo-zostream` RTDB Emulator on localhost port 9002. The request scripts have explicit demo/port/no-credentials guards. No production Firebase URL or credentials were used.

`tests/Integration/firebase_room_publication_root_attacks.php` seeded disposable records with the emulator owner, then issued malicious requests as the restricted publisher. Every operation included the otherwise-valid version increment, commit, new message, and generic required event unless the test specifically exercised omission.

| Malicious request | Emulator result | Consequence |
|---|---|---|
| Valid send plus delete an unrelated historical message | **Accepted** | The seeded old message was gone. |
| Replace the whole `messages` collection while including a valid commit/event | **Accepted** | The seeded history key was gone. |
| Modify an unrelated old message | **Accepted** | Historical content can be rewritten. |
| Restore a removed member | **Accepted** | Authorization state can be restored. |
| Remove a block | **Accepted** | Block state can be bypassed. |
| Modify another user's read state | **Accepted** | Per-user state can be overwritten. |
| Modify an unrelated idempotency mapping | **Accepted** | Existing retry identity can be changed. |
| Overwrite an older commit or delete an old event | **Accepted** | Audit/sync history is mutable. |
| Add an unexpected path | **Accepted** | The publisher has broader room subtree write authority than the intended mutation. |
| Omit unread/change event, idempotency mapping, or outbox intent while including the generic event required by the POC rule | **Accepted** | The root rule did not enforce these production siblings. |
| Change the commit's declared mutation type to moderation | **Accepted** | The rule only checked a version/message/event shape, not the operation class. |
| Include an otherwise valid mutation to a second room | **Accepted** | The identity was not scoped to the intended room operation. |

The previous POC's exact stale-version replay and omission of its generic event key were rejected. Those checks do not remedy the accepted attacks above. Test code: [root-grant attack matrix](tests/Integration/firebase_room_publication_root_attacks.php).

**Stage 1 conclusion:** Do not use a parent `.write` grant on the history-containing room node. The exact accepted history deletion and unrelated writes make the previous root-CAS POC unsuitable for production. Child `.write` rules cannot narrow a parent grant, and `.validate` is insufficient for deleted/null data.

## Narrow leaf/fencing POC

Because Stage 1 required evaluating another boundary, a separate temporary Rules fixture was built with `.write: false` at the fixture root and room ancestor. Grants exist only on specific leaves:

- Message records are create-only and validate the message ID/type, current member/can-send state, current block state, room active/expiry with the Watch Together exception, live session lease, and current room fence.
- Request reservations are create-only, actor/session scoped, and must exist before the message leaf can be published. Reusing the reservation is rejected; the API must compare the saved request hash and return the original ID or conflict.
- A coordinator-only compact lease leaf advances a fence. A stale message write using the prior fence is rejected after the fence changes. This is an emulator rule proof; production transaction acquisition/renewal semantics are not integrated.
- Read state has an independent per-user leaf writer and accepts only a monotonic cursor/revision within the room high-water.
- A projection identity can write unread/change/commit rows only after a canonical message exists. It cannot write message content. A publisher, coordinator, ordinary client, or projection identity cannot use the other role's mutation path.

The fixture has **no room-root write grant**. It uses one synthetic actor/session identity (`alice`/`sess`) so the proof does not establish safe dynamic identity issuance for arbitrary production users. It deliberately treats event and commit rows as derived projections; a missing projection row is not an atomic message rejection. A durable body-free source, checkpoint, repair worker, lag contract, and reconnect behavior are not implemented here.

`tests/Integration/firebase_room_publication_leaf_poc.php` ran against a second actual `demo-zostream` RTDB Emulator on `127.0.0.1:9003`; its rules were generated by [the fixture builder](tests/Integration/prepare_room_publication_leaf_poc.py). Results:

- Accepted a valid reserved message create; rejected a duplicate reservation.
- Rejected a multipath update containing a valid new message plus deletion of old history. The update was atomic: the new message was absent and old history remained.
- Rejected whole-collection replacement, unrelated history edit, membership restoration, block removal, read-state modification, old request modification, old commit overwrite, event deletion, unexpected path, missing reservation, cross-room write, moderation-kind message, and attempts by ordinary/projection/coordinator identities to publish a message.
- Rejected stale fence, inactive/no-send/blocked member, closed/expired room, and expired session. Accepted the documented Watch Together expiry exception.
- Accepted a monotonic read advance; rejected a stale lower cursor, cursor above room high-water, and a write to another user's read state.
- Projection identity could create unread/change/commit rows for an already committed message. The fixture defines no projection read grant on the canonical message path; a direct restricted read-denial assertion was not separately executed.

These checks support investigating the leaf/fencing approach further. They do **not** prove all required data is present with every message, that repair is bounded/exact, that all existing writers use the fence, or that production Rules have no alternate path. In particular, the specified “missing required unread/change/outbox” attack is not rejected by this fixture because those values are modeled as derived, replayable projections. Before accepting that choice, implement and test a source scan/checkpoint that prevents stale badge baselines and repairs every missing projection without body downloads or a request loop.

## Stages not started and why

Stages 3–11 depend on a production-shaped Rules boundary and a complete source/projection contract. Neither has passed yet, so no performance benchmark, production adapter, `ChatService` migration, other-writer rewrite, client mutation, durable projector, or HTTP worker fault test was started.

Remaining prerequisite work before Stage 3:

1. Specify the exact leaf protocol for all supported operations, including room creation/join/leave, reactions, pins, moderation, Watch Together, session revoke, and maintenance. The current fixture covers only send reservation/message create, projection leaf writes, and read-state monotonicity.
2. Bind room + actor + session + operation capability without relying on a fixed test identity or an undocumented trust assumption. Prove that credentials for one actor/session/room cannot write another actor/session/room.
3. Put durable body-free unread/change projection input atomically inside a non-deletable canonical source record; test pagination/checkpoint/replay after omitted event writes, worker crashes, and >500 accumulated records. Verify exact baseline behavior while projections lag.
4. Define idempotency reservation transaction behavior for concurrent duplicate IDs, different-payload reuse, abandoned reservations, and successful commit with lost HTTP response.
5. Prove that Firebase lease acquisition, expiration, fencing, renewal, release, and competing workers linearize correctly. A Redis TTL is not sufficient. Exercise authorization revocation exactly before/after message commit.
6. Re-run the complete adversarial matrix against every leaf and every role, including missing event/outbox, old-commit/event deletion, mixed operation types, two-room patches, and all atomic rejection side effects.
7. Audit every actual chat RTDB writer and ensure the unrestricted Admin store cannot be injected or used as a fallback. This includes session, projection, cursor, moderation, maintenance, backfill, reaction/pin, and outbox code.

If the projection recovery contract cannot maintain exact unread baselines without fetching message bodies or polling per message, reject this alternative too. Do not return a stale index count as authoritative.

## Verification and untouched dependencies

- RTDB emulator root attack matrix: ran; unsafe operations above were accepted by the root-rule fixture.
- RTDB emulator leaf/fencing subset: ran; all listed assertions passed on the latest run.
- `php -d memory_limit=512M vendor/bin/phpunit --filter='ChatApiTest|AppleSubscriptionVerifierTest'`: **35 tests, 563 assertions passed; 5 deprecations**.
- PHP syntax checks for both new PHP integration scripts: passed.
- Python compilation for the leaf fixture builder and existing concurrent helper: passed.
- `composer validate --no-check-publish`: passed in the preceding implementation turn. No Composer files were changed during this turn.
- The previous full PHP suite result remains **648 tests, 4,924 assertions, one unrelated `NewEpisodeNotificationTest` failure and one risky test**. The SQLite `episodes` fixture lacks `ppv_gst_enabled` (and related PPV columns) now inserted by the controller; no assertion was weakened.
- Existing Composer update remains 8 package-version changes for `kreait/firebase-php` 8.6.0 / PHP-JWT 7.2.2 and required dependencies. Repository target is PHP 8.4; host PHP 8.5 platform verification flags pre-existing `nette/schema` PHP upper bound. Previous Composer audit reported 51 advisories in 13 packages. These were not changed or audited anew here.
- No Android/iOS app or SDK source was changed in this turn. Client test suites were not rerun because there is no integrated server protocol to exercise.
- `git diff --check`: run after final edits (see turn result).

## Modified files

- `tests/Integration/firebase_room_publication_root_attacks.php` — root grant exploit matrix.
- `tests/Integration/prepare_room_publication_leaf_poc.py` — temporary no-parent-grant rules/config builder.
- `tests/Integration/firebase_room_publication_leaf_poc.php` — leaf/fencing, authorization, history, and read-state tests.
- `ZO_STREAM_CHAT_SAFE_PUBLICATION_IMPLEMENTATION_REPORT.md` — this report.

No production RTDB rules, Laravel writer, client source, live Firebase data, or historical message was changed. No deployment, commit, or push was made. The demo emulators were stopped after testing.

## Final decision

**Production publication safety is not verified. Do not enable any gate and do not integrate the room-root CAS.** The leaf-scoped design is an experimental direction only. Continue with a complete production-shaped projection/idempotency/lease proof and exhaustive writer audit before beginning adapter integration. Keep sends fail-closed if a future restricted writer is unavailable; never fall back to the unrestricted Admin writer.

## References

- [Safe publication architecture design](ZO_STREAM_CHAT_SAFE_PUBLICATION_ARCHITECTURE.md)
- [Publication safety POC report](ZO_STREAM_CHAT_PUBLICATION_SAFETY_POC_REPORT.md)
- [Firebase limited-privilege Admin SDK identities](https://firebase.google.com/docs/database/admin/start#authenticate-with-limited-privileges)
- [Realtime Database Rules conditions and data validation](https://firebase.google.com/docs/database/security/rules-conditions)
- [Realtime Database Security Rules reference](https://firebase.google.com/docs/reference/security/database/)
