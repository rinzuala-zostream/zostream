# Stale-Renewal Race Verification — Final

## Result

**PASS.** The controller-level race completed against disposable MariaDB,
Redis, Laravel workers, dual RTDB proxies, and the native Firebase Emulator.
No production Firebase or historical chat data was accessed.

## Execution and Rules

```text
python3 tests/Integration/atomic_leaf/rules.py
python3 tests/Integration/chat_stale_renewal_race.py
php -l tests/Integration/race_publication.php
python3 -m py_compile tests/Integration/chat_stale_renewal_race.py
git diff --check
```

Loaded Rules SHA-256: `21e53cd5a8018dc83373b29653b1d9c72e490a5a1cd8b38e6e6b3d4161facf75`

Worker PIDs: renewal `28541`; logout `28542`.

## Assertion matrix

All mandatory assertions passed: restricted authorized publication accepted;
renewal held before logout; logout HTTP 200; SQL session removed and durable
outbox `completed`; Firebase tombstone present; delayed write released after
logout; lease snapshots captured; capability unexpired; fence and other
authorization prerequisites valid; actual SDK `PermissionDenied`; complete
publication state unchanged; denial attributable to the revocation tombstone.

Hold started at `1796465771.489150`; confirmed at `1796465771.707976`; logout
completed at `1796465772.084481`; release completed at `1796465772.112709`.

SQL state: `session_present=0`, outbox status `completed`.

Lease before release:

```json
{"expires_at":1796469370941,"revoked":false}
```

Lease after release:

```json
{"expires_at":1796465862120}
```

Tombstone:

```json
{"reason":"logout","revoked_at":1796465772031}
```

The capability remained valid with `56570 ms` remaining. The restricted SDK
returned `Kreait\\Firebase\\Exception\\Database\\PermissionDenied`.

## Publication verification

The authorized control created the complete bundle successfully at version `1`,
cursor/message `1000`, unread sequence `1`, and change sequence `1`. The
rejected post-logout write left all 13 destinations byte-for-byte unchanged:
canonical message, room index, request mapping, request commit/digest,
publication header, latest-message watermark, sync/unread/change cursors, unread
event, shared change event, notification outbox, and sequencing fields.

Raw structured evidence, proxy logs, Emulator logs, and worker logs:
`/private/tmp/zo-revocation-race-r21t1pm5`.

## Modified files

- `tests/Integration/chat_stale_renewal_race.py` — mandatory assertion matrix,
  SQL/outbox checks, snapshots, timestamps, worker PIDs, Rules hash, aggregate
  PASS/FAIL result.
- `tests/Integration/race_publication.php` — complete state snapshots.
- `tests/Integration/atomic_leaf/rules.py` and generated artifact — production
  capability registry path.

All six production feature gates remain false. No deployment, commit, push,
live Firebase access, or message deletion occurred.

## Historical troubleshooting

Earlier setup failures and the obsolete `poc_control/capabilities` fixture path
are superseded by the verified run above.

## Rerun verification (2026-12-07)

The requested integrated harness was executed again:

```text
python3 tests/Integration/atomic_leaf/rules.py
python3 tests/Integration/chat_stale_renewal_race.py
```

Aggregate result: **PASS**. Every assertion remained true: positive control
accepted, renewal held before logout, logout succeeded, SQL outbox completed,
tombstone existed, release followed logout, capability remained unexpired
(`56686 ms`), fence was valid, revoked publication returned actual
`Database\\PermissionDenied`, and the complete publication state was unchanged.

Rules SHA-256 remained
`21e53cd5a8018dc83373b29653b1d9c72e490a5a1cd8b38e6e6b3d4161facf75`.
Renewal/logout worker PIDs were `3398`/`3399`. Raw evidence was preserved at
`/private/tmp/zo-revocation-race-8c2079n4`.
