# Session refresh resilience — 28 December 2026

Server overload could turn a temporary refresh failure into a permanent local
logout. Android mobile/TV cleared preferences on every unsuccessful refresh;
Windows/macOS cleared credentials on every 4xx, including rate limiting. iOS
already preserved temporary failures but did not recognize all explicit session
revocation responses.

## Client behavior

- Network failures, 408, 429, 5xx, unrecognized 4xx and incomplete responses retain
  credentials. Android propagates temporary refresh failures as network errors
  instead of delivering the original 401 as an apparent final login rejection.
- Only explicit invalid/expired/revoked refresh or session codes on 400/401/403,
  or exact legacy server messages, clear credentials. Missing local refresh
  credentials still require sign-in.
- Android refresh is serialized, retries reuse a newer locally saved token, and
  the refresh endpoint cannot recursively authenticate. TV now has the same
  recursion and response-count guards as mobile.
- Late refresh success/failure must not overwrite or clear a newer login.
- There is no automatic retry loop. A later API request/user retry can recover;
  a rate-limited or unavailable service does not receive immediate retries.

## Backend behavior

The existing endpoints, request fields and success payloads are retained.
Refresh rotates both tokens under a primary-key row lock. A nonlocking lookup is
followed by revalidation under that lock, so concurrent refreshes cannot each
commit different pairs from the same refresh token.

For 120 seconds, the immediately preceding refresh token can retrieve exactly
its already committed response. Recovery does not issue another pair or extend
expiry. The next rotation replaces that recovery entry. This covers a lost
response followed by a prompt retry; it cannot recover an old token after the
120-second window or several subsequent rotations.

Recovery requires the same supplied X-Client-Platform and Device-Token header
values as the original request. These headers identify request context, not
independent proof of device identity. Older clients without these headers remain
compatible; possession of the refresh token still authorizes refresh. IP is not
bound, since mobile connections can change networks. Normal token rotation and
revocation continue to apply.

Recovery checks the live session, revocation state, refresh expiry and admin
idle expiry before returning credentials. Deleting/revoking a session prevents
recovery. The recovery response is encrypted with Laravel's APP_KEY, hidden from
model serialization, and returned with no-store cache headers. The encrypted
entry is overwritten at the next rotation or removed when the session is
deleted; the deadline prevents use after 120 seconds even if ciphertext remains
stored.

V4 refresh limits are now 30/minute per hashed refresh-token identifier, plus a
600/minute IP ceiling. Users sharing an IP no longer share the old 30/minute
allowance. HTTP exceptions retain their status and headers through the V4
response middleware, including 429 and Retry-After.

## Release order

1. Back up the database, then run the additive migration before releasing the
   new PHP controller/model:

   ```sh
   php artisan migrate --path=database/migrations/2026_12_28_000001_add_session_refresh_recovery.php --force
   ```

   It adds nullable recovery columns and indexes the previous token. It also
   creates a refresh-token lookup index only if none exists. Index creation can
   take time/lock the table depending on the production MySQL setup and size.
2. Deploy the PHP changes together and rebuild route caches through the usual
   release process. All API workers must share the existing APP_KEY; do not
   regenerate it. No existing session rows need to be deleted.
3. Release Android mobile/TV, Windows, macOS and iOS client updates. Older clients
   can use the backend changes immediately, but their own temporary-error logout
   bug remains until updated. Backend recovery does not protect an old Android
   client that clears credentials immediately after a 5xx response.

For rollback, revert PHP first, then roll back this migration if necessary.
Older PHP ignores the added columns. No production deployment, migration or
credential reset was performed from this workspace.

## Validation

Targeted backend tests cover response replay, fixed deadlines, next-rotation
invalidation, legacy payloads, request context, encrypted storage, revocation,
expiry, logout, V4 envelopes, rate limiting and migration rollback. Admin idle
expiry and V4 playback/security regression tests run alongside them. SQLite
checks do not exercise MySQL multi-process locking; verify concurrent refresh
and logout against staging MySQL before production release.

Client regression tests cover temporary versus terminal errors, later recovery,
shared refresh behavior and stale refresh callbacks. See the task completion
report for actual build/test results and environment limitations.

### Local results

- Backend: 97 tests, 1,091 assertions passed; five PHP 8.5 deprecations.
- Android mobile: production compilation and eight targeted tests passed (six
  authenticator integration checks plus two error-policy checks).
- Android TV: production compilation and two error-policy tests passed.
- Windows: 119 contract assertions passed using a temporary .NET 8 SDK on macOS.
  This does not validate the Windows UI or DPAPI on a Windows installation.
- macOS: native build and six targeted refresh/revocation tests passed. The wider
  ClientTests run reported four category-filter assertions in the untouched
  catalog expectation test; it was not a fully passing broad suite.
- iOS: 32 coordinator assertions passed, including 20 concurrent callers sharing
  one refresh, recovery after temporary failures, explicit rejection, and stale
  success/rejection after account changes. These checks use memory-only storage
  and an API double, not the real keychain. The arm64 simulator build produced
  the app and the new coordinator object with exit status 0. Xcode also printed
  anomalous “command failed with exit code 0” diagnostics and existing Swift
  concurrency/bundle-version warnings. Device signing and live playback were
  not tested.

The iOS coordinator checks can be reproduced without network/keychain access:

```sh
swiftc -parse-as-library \
  'Zo Stream/Api/AuthTokenRefreshCoordinator.swift' \
  'Zo Stream/Request/RefreshTokenRequest.swift' \
  'Zo Stream/Response/RefreshTokenResponse.swift' \
  Tests/AuthTokenRefreshChecks.swift -o /tmp/zostream-ios-refresh-checks
/tmp/zostream-ios-refresh-checks
```
