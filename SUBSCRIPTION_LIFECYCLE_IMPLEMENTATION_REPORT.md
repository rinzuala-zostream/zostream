# Subscription lifecycle implementation report

Date: 2026-11-29. Based on the complete `SUBSCRIPTION_DURATION_ROOT_CAUSE_ANALYSIS.md`, reviewed before source changes. Implementation is local and uncommitted. **No production deployment, production migration, historical correction, or production record deletion was performed.**

## Executive summary

Standard activation now uses the actual activation timestamp plus the plan's configured days. Active renewals retain aggregate start and remaining entitlement, then add the newly purchased duration exactly once. Expired renewals create a new period while retaining the old row. Pending checkout expiry is an estimate, never settlement authority.

A shared lifecycle service, additive grant ledger, account locks, payment locks and unique activation claims protect payment settlement. Polling and webhook settlement share the same implementation. Apple/Razorpay automated activations no longer pass artificial manual start dates. WiFi multi-plan order lines remain independent. Standard and exception policies are separate.

Legacy access bounds are preserved explicitly: existing rows retain date-inclusive semantics through a NULL expiry marker. New standard periods use exact exclusive expiry. This avoids silently cutting off historical same-day access. All row-aware playback/offline/discount/active-scope checks now respect start and effective expiry. Application/database timestamp convention remains Asia/Kolkata; no timezone conversion of existing data occurs.

## Defects fixed: previous versus new behavior

| Area | Previous | New |
|---|---|---|
| Standard duration | Midnight + D-1, then EOD | Copied activation timestamp + positive configured D days |
| Invalid duration | Clamped to 1 | Rejected; transaction rolls back |
| Active renewal | Competing controller calculations | Shared calculation based on latest locked effective expiry; original start retained |
| Expired period | Helper could preserve old start across unpaid gap | New period starts at activation; historical row retained |
| Access boundaries | Future starts accepted by some readers; expiry rounded to EOD globally | start <= now and effective expiry > now; new standard expiry exclusive |
| Historical EOD access | Implicit, indistinguishable from exact bounds | NULL expiry_mode retains prior inclusive behavior; transition uses its exclusive next-midnight equivalent |
| Pending expiry | Checkout snapshot overwrote latest entitlement | Settlement ignores projection and recomputes against current entitlement |
| Poll retries | Stale pending objects could settle twice | Account then payment lock, status reload and activation claim |
| Different purchases | Stale equal snapshots could lose a term | Every distinct standard purchase adds its duration under account serialization |
| IAP/fallback | Artificial start date replaced active period | Standard renewal unless verified receipt provides authoritative end |
| Apple authenticity | Allowlist plus client transaction string | Authenticated Apple Server API transaction lookup, configured product/plan/bundle/environment and revocation checks |
| Receipt ownership | Pre-check only | Global hashed receipt claim plus owner/plan checks; Apple appAccountToken checked when present |
| Razorpay fallback | Any verified order could select a plan | Provider order notes must match account/plan, amount and currency |
| WiFi webhook | Latest payment line only | All order lines settled; keys include plan for legitimate WiFi lines |
| WiFi/ISP benefits | Could overwrite longer paid expiry; one endpoint inserted overlaps | Maximum existing authorized expiry retained; stable grant identities prevent repeated overlapping activation |
| QR grants | Separate writes | Central grant service; approved +30-day EOD bonus policy retained, with code/account locking |
| Manual payment history | Read/wrote nonexistent subscription fields | Actual plan relationship, end_at/is_active via lifecycle service |
| Public manual activation | Authenticated clients could assert success | Authenticated manual callers require existing admin access; provider handlers use server-only verified context |
| Admin edits | Independent date normalization without grant ledger | Explicit timestamp preservation, date-only form compatibility, explicit authorized shortening/extension, audit event |
| Delete subscription route | Physical subscription deletion | Deactivation retains historical records and dates |
| Maintenance | Potential stale deactivation selection | Account lock and expiry predicate recheck prevents deactivating concurrent renewals |

Different device-category purchases remain independent. Same-category purchases apply the **new** plan duration and preserve days; no price prorating was introduced. Authorized administrator plan/device transfer behavior and associated stream/device handling remain in AdminSubscriptionUpdater. Plan deletion already rejects plans with subscriptions and was left unchanged.

## Files created

- `app/Services/SubscriptionLifecycleService.php`: calculation, grants, settlement, account locking, activation keys, ledger and manual-date policy.
- `app/Services/AppleSubscriptionVerifier.php`: transaction-ID-only provider lookup using existing Firebase JWT dependency and Laravel HTTP client.
- `config/subscriptions.php`: emergency pause for new grants (`SUBSCRIPTION_GRANTS_ENABLED`, default true).
- `database/migrations/2026_11_29_000001_add_subscription_lifecycle_ledger.php`: additive marker, ledger and lookup index.
- `database/sql/subscription_lifecycle_read_only_audit.sql`: separate read-only evidence collection, index inspection and EXPLAIN queries.
- `tests/Feature/SubscriptionLifecycleTest.php`: isolated fixed-clock service/controller/payment/exception tests, all 20 actual plan IDs.
- `tests/Feature/AppleSubscriptionVerifierTest.php`: authenticated-provider response, rejected receipt and missing-configuration tests.
- `tests/Unit/SubscriptionDurationTest.php`: month/leap/year boundaries, safe copies, expired renewal and invalid durations.
- `tests/Integration/subscription-concurrency.php`: guarded standalone multi-process InnoDB harness using only a specifically named temporary database/socket.
- `SUBSCRIPTION_LIFECYCLE_IMPLEMENTATION_REPORT.md`: this report.

## Files modified

Runtime:

- `app/Models/New/Subscription.php`
- `app/Services/AdminSubscriptionUpdater.php`
- `app/Services/RedemptionService.php`
- `app/Http/Controllers/New/PaymentController.php`
- `app/Http/Controllers/New/SubscriptionController.php`
- `app/Http/Controllers/New/PaymentHistoryController.php`
- `app/Http/Controllers/New/OfflineController.php`
- `app/Http/Controllers/New/DashboardController.php`
- `app/Http/Controllers/NewStreamController.php`
- `app/Http/Controllers/ZostreamIspController.php`
- `app/Isp/Services/ZoStreamSubscriptionService.php`
- `app/Console/Commands/SubscriptionMaintenance.php`
- `config/services.php`
- `database/seeders/NDatabaseSeeder.php` (demo duration arithmetic only; never executed).

Existing fixtures/assertions adapted to additive schema and explicit start requirements:

- `tests/Feature/AdminUsernameSearchTest.php`
- `tests/Feature/CustomerDashboardTest.php`
- `tests/Feature/ExternalSubscriptionHistoryTest.php`
- `tests/Feature/OfflineAccessTest.php`
- `tests/Feature/RedemptionCodeTest.php`
- `tests/Feature/SmartEngagementTest.php`
- `tests/Feature/SubscriptionMaintenanceTest.php`
- `tests/Feature/V4PlaybackSecurityTest.php`
- `tests/Feature/ZoStreamComplimentaryAccessTest.php`

V4 BillingController and paid QR controllers continue delegating through existing adapters; their source files and endpoint paths were unchanged. No unrelated legacy subscription tables were modified. The original investigation report remains an investigation-time record.

## Architecture and grant policies

`SubscriptionLifecycleService::settle` is the subscription settlement entrypoint for a verified payment row. `grant` applies a standard or explicitly classified exception. `record` persists the grant evidence inside the caller's transaction; admin device/stream work remains with the existing admin updater. Playback uses indexed entitlement rows, without reading the ledger.

For activation T, configured duration D and effective previous expiry E:

- Fresh/expired standard: new row [T,T+D).
- Active standard: keep aggregate start; grant [E,E+D), set end to E+D.
- A future scheduled row is not active and is not made accessible by a normal purchase. It remains intact while the new paid period starts now. Any resulting scheduled overlap is an audit candidate, not grounds for destructive consolidation.
- QR bonus: approved fixed +30 calendar days with EOD access, even for a non-30-day plan. Generic fresh grants select a 30-day plan; explicit fresh grants use the plan duration. Existing EOD bonus semantics use the inclusive marker.
- Manual: explicit timestamp overrides retain precision; date-only forms retain midnight/EOD interpretation. Existing authorized active expiry is a floor. Per the subsequent administrator-policy instruction, AdminSubscriptionUpdater allows explicit shortening as well as extension; the standard purchase/benefit floor is unchanged.
- ISP: customer expiry alignment (and inclusive-date fallback when no valid customer expiry exists) remains an exception; later existing paid expiry and paid plan/quality are retained. Repeated benefits use stable identities. Initial Thla 1 benefit is keyed by normalized phone and plan.
- WiFi: approved 30-date inclusive complimentary benefit from activation, bounded below by existing entitlement, with independent Mobile/TV order lines; a benefit does not replace a higher paid plan.
- External receipt: verified provider expiry retains its instant, rather than rounding to EOD. Apple auto-renewable expiresDate and Amazon renewalDate use this policy; missing or expired provider periods are rejected rather than fabricated from a local plan term. Apple non-renewing purchases use configured standard duration. Existing later paid access remains a floor.

The ledger records account/subscription/plan, duration snapshot where applicable, category, source/kind, activation key, payment link where available, grant bounds, expiry mode, previous/resulting expiry, reason and timestamp. Standard duration snapshots are immutable after purchase. No historical events were fabricated; inherited aggregate provenance is explicitly `unknown`. New manual entries without a real transaction identity are intentional distinct grants (generated UUID); callers needing replay semantics must supply a stable transaction ID.

## Transactions, concurrency and idempotency

All integrated entitlement writers lock the account row before mutating that account's payment, subscription or devices. Settlement reloads and locks the payment, rechecks success/refund state, selects the latest started unexpired category entitlement under lock, inserts the unique activation claim, writes entitlement and payment success in one transaction. The account lock also protects first purchases where there is no subscription row to lock. Transactions retry deadlocks up to three times at the outer transaction boundary.

A successful historical payment replay returns its existing subscription without creating a fabricated grant. A refunded payment cannot activate. A failed payment creates no grant, but a later verified successful confirmation can settle once. The ledger unique hash uses gateway plus transaction/receipt identity; WiFi adds plan ID to distinguish authorized order lines. Missing receipt identities fall back to a payment-row identity. No global transaction_id uniqueness constraint was added to payment histories.

Atomic claim insertion prevents replay across accounts even when both accounts race. A unique-key loser can receive a retryable activation error rather than a success replay response; its entire attempted grant rolls back. On retry the persisted owner/plan is checked. External provider verification and gateway status calls occur before entitlement locks. Device reset/invoice work in gateway processing occurs after commit; manual device reset remains transactional to preserve the existing all-or-nothing admin behavior.

The service and controllers do not introduce workers, polling loops, network services or scheduled jobs. The emergency flag pauses new grants and leaves existing access and successful payment replay available. It is not a safe way to restore old settlement code: see rollback constraints.

## Migrations and indexes

The additive migration:

1. Adds nullable `n_subscriptions.expiry_mode`. Existing rows remain NULL, with no date updates/backfill.
2. Creates `n_subscription_grants` with a unique activation hash and indexes on subscription, payment and account/created_at. It has no cascading FKs that could delete grant evidence.
3. Adds `(user_id,is_active,end_at)` only when an existing index does not already have this prefix, reusing the earlier engagement index where present.

`down()` deliberately retains marker/ledger/indexes; application rollback must not erase evidence or reinterpret exact rows as historical dates. This behavior is documented, intentional and tested through application rollback/retry scenarios rather than a destructive migration down.

Live schema/indexes remain unverified. Before release, inspect actual column types, storage engine, account UID lookup/index, existing marker/table conflicts, payment lookup indexes and existing duplicate order rows. The script uses string UIDs in the ledger because legacy account IDs are strings. No production constraints are proposed blindly. Existing payment gateway/order lookups should have an appropriate index; add a separate reviewed non-unique index only if live EXPLAIN shows it is absent. Table size/locking and disk availability for DDL must be reviewed before the migration.

## Entitlement and API safety

No blanket expiry correction, historical plan rewrite, subscription deletion or automatic recovery was run. The deletion endpoint retains the row and reports deactivation. Current accumulated rows remain valid even when their span exceeds a single current plan duration.

Existing serialized subscription date format (`F j, Y`), response envelopes and routes remain; expiry_mode is hidden from serialized subscriptions. Explicit receipt offsets are converted into the existing application timezone before DATETIME persistence. Device limits, quality, PPV duration and streaming ownership remain in existing models/controllers. The touched device redemption path now validates PPV target availability, as required by the existing unpublished-content regression test.

Authentication/validation tightening can return 403/409/422/503 for previously accepted unverified requests. This is intentional: a client assertion of payment success is not a valid entitlement. Legitimate checkout and provider verification endpoints retain their contracts and require no new request fields. Existing authorized admin manual routes continue to work. Apple needs server configuration before rollout, not a simultaneous client update.

## Apple configuration and primary references

Configure securely, without committing secrets:

- `APPLE_SERVER_ISSUER_ID`, `APPLE_SERVER_KEY_ID`, `APPLE_SERVER_PRIVATE_KEY` (ES256 App Store Connect key; literal escaped newlines supported).
- `APPLE_SERVER_BUNDLE_ID`, `APPLE_SERVER_ENVIRONMENT` (Production by default; Sandbox explicitly for isolated provider testing).
- `APPLE_SERVER_PLAN_PRODUCTS`: JSON object mapping actual backend plan IDs to approved product IDs, for example `{"22":"YOUR_APPROVED_PRODUCT_ID"}`.
- Retain the existing Apple account allowlist.

The verifier obtains signedTransactionInfo directly from Apple's authenticated HTTPS endpoint; it does not accept client-supplied decoded JWS. It validates transaction ID, configured bundle/product/environment/type, revocation and appAccountToken when present. The existing JWT library signs the server request. Independent client-JWS certificate-chain validation was not added because client receipts are not used as the source of truth. Older receipts without appAccountToken rely on authenticated account plus globally exclusive first claim; prove stronger StoreKit-account binding in a separate client/provider integration if needed.

Provider references consulted: [Apple Get Transaction Info](https://developer.apple.com/documentation/appstoreserverapi/get-transaction-info), [Apple JWT authentication](https://developer.apple.com/documentation/appstoreserverapi/generating-json-web-tokens-for-api-requests), [Apple transaction JWS](https://developer.apple.com/documentation/appstoreserverapi/jwstransaction).

## Performance and verification

No ledger scan occurs during playback. Normal activation adds an indexed account lock, a unique-key lookup/insert and a small ledger write. Category selection uses the account/state/expiry prefix and a plan relationship. Existing receipt/payment lookups are reused. Unnecessary normal manual-renew payload/response logging was removed. Reminder scheduling remains unchanged.

Isolated MariaDB 13.0.2 InnoDB EXPLAIN used the unique account UID index (`const`, one row) and `subscription_account_expiry_idx` (`range`, index condition) for representative account/category-bound queries. This is evidence about the isolated schema, **not production EXPLAIN or a production-scale benchmark**. Oracle MySQL was not available for separate verification.

## Regression results

**Full suite: 628 tests passed; 5 PHP 8.5 PDO constant deprecations remain.** **4,527 assertions passed** in the final full run (19.314 seconds, 133 MB); the targeted provider/settlement run also passed 48 tests before the final complete run. PHP syntax checks passed for all 31 changed/new PHP files and `git diff --check` passed. Tests use a fixed clock and forced SQLite `:memory:` configuration; no production-mutating test command was executed.

Coverage includes actual IDs 19–33 and 39–43; 7/30/120/180/365 days; timestamp/JSON preservation; month/leap/year boundaries; active/expired/exact-boundary/future periods; multiple/delayed/out-of-order purchases; same-payment stale-object replay; Apple renewal; Razorpay fallback; exact Amazon provider expiry; WiFi multi-line signed webhook and QR status update; promotional QR policies; ISP idempotency; manual payment renewal; plan/category changes; failed/pending/refunded processing; plan-duration snapshot; transaction rollback/retry; emergency grant pause and historical-day compatibility.

Real multi-process MariaDB/InnoDB harness completed all six checks:

- Eight concurrent settlements of one payment produce one grant and exactly 30 days.
- Six concurrent distinct first purchases share one aggregate row, six grants and exactly 180 days.
- Rolled-back settlement followed by parallel retries grants once.

The concurrency harness exercises the actual shared settlement service from independent PHP processes; controller tests independently cover polling/webhook dispatch into it. It is not a full remote HTTP load test. Provider HTTP responses/Firebase effects are mocked in controller tests. Live Apple/Amazon/Razorpay sandbox purchase verification, remote Firebase behavior, production DDL timing/index plans and Oracle MySQL concurrency remain release validation tasks. No real-money payment was made.

The initial full-suite run hit PHP's 128 MB memory limit; the complete rerun uses 512 MB. Five existing PHP 8.5 PDO constant deprecations remain (application/vendor database configuration); unrelated configuration was not changed just to suppress them. The integration harness initially exposed a cached connection during a schema metadata read and failed authentication before any mutation; it now bootstraps with isolated environment values, purges the cached connection, swaps the schema builder and checks the exact test database/socket before DDL.

## Deployment commands — prepared, NOT executed

Set the release variables to reviewed, built release artifacts and the actual PHP-FPM unit; do not guess production values. Perform provider sandbox tests, database schema checks and a verified backup/PITR checkpoint first. Ensure Apple products and server keys are configured before enabling Apple activation. Retain the application timestamp convention.

From the reviewed release directory:

```sh
# Block competing old/new settlement code during the schema/application transition.
php artisan down --retry=60
php artisan migrate --path=database/migrations/2026_11_29_000001_add_subscription_lifecycle_ledger.php --pretend
# Review generated DDL and existing schema/indexes before this explicitly authorized deployment step.
php artisan migrate --path=database/migrations/2026_11_29_000001_add_subscription_lifecycle_ledger.php --force
php artisan config:cache
php artisan route:cache
sudo systemctl reload "$PHP_FPM_SERVICE"
# Only if existing queue workers are running; no new worker is introduced.
php artisan queue:restart
php artisan up
```

Do not run the demo seeder or audit as a correction. First use staging with new grants paused in managed environment configuration (`SUBSCRIPTION_GRANTS_ENABLED=false`), verify existing access/JSON, then enable grants in the managed configuration and rebuild config cache. Run a controlled provider sandbox purchase and verify payment/grant/entitlement consistency before admitting normal settlement traffic. Use the existing scheduler/worker arrangement; no new persistent process is needed.

Validation command used locally:

```sh
APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE=:memory: APP_CONFIG_CACHE=/tmp/zostream-lifecycle-no-config.php php -d memory_limit=512M vendor/bin/phpunit
```

The standalone concurrency script is hard-restricted to `/tmp/zostream-lifecycle-mariadb.sock` and database `zostream_lifecycle_test`. It must never be repointed at a production socket/database. It recreates only its throwaway schema and requires an isolated server; see the script's guard before running it.

## Rollback strategy and commands — prepared, NOT executed

Prefer keeping the compatibility reader/ledger and rolling forward a fix. A pre-fix application release has unsafe settlement behavior and ignores the pause flag, so it must **not** resume payment writes. For emergency investigation, retain this release, pause new grants using managed configuration and cache it; existing access continues. Gateway callbacks receive retryable failure until safely resumed. Some legacy manual error envelopes return 500 while rolled-back grants remain absent.

For an application rollback requiring old code, enter maintenance first. `SUBSCRIPTION_ROLLBACK_RELEASE` must identify a reviewed artifact retaining expiry_mode-aware reads and ledger idempotency, or settlement endpoints must remain externally disabled until a compatible patch is available:

```sh
php artisan down --retry=60
# Switch the deployment symlink/artifact using the existing deployment system.
# For a Git-managed release checkout, only after preserving local work:
git checkout "$SUBSCRIPTION_ROLLBACK_RELEASE"
php artisan config:cache
php artisan route:cache
sudo systemctl reload "$PHP_FPM_SERVICE"
php artisan queue:restart
# Do NOT run migrate:rollback, drop ledger/marker columns, or restore a DB over newer purchases.
# Run php artisan up only after compatible reads and protected settlement have been verified.
```

Do not rely on a grants flag that old code does not implement. Preserve all grant/payment success markers. Reconcile in-flight receipts and callbacks before resuming settlement; verify successful replays do not grant again. Database repair rollback requires record-specific before-images and reconciliation of later grants, never a blanket reset.

## Separate historical audit and recovery proposal

Use `database/sql/subscription_lifecycle_read_only_audit.sql` on a permitted read-only replica/snapshot after schema deployment. The original investigation report contains the pre-migration query pack and remark-specific optional grouping. The new query pack inspects indexes, expected plan settings, shorter/longer candidates, invalid/orphan/future states, overlapping rows, duplicate same-plan payment lines and ledger reconciliation. Counts and customer attribution remain unverified.

For a suspected previously executed blanket UPDATE:

1. Establish exact SQL/execution time from operator records, DB audit or binlogs. Preserve evidence.
2. Restore the nearest backup/PITR image into a separate isolated environment; compare old bounds to current IDs. Prefer binlog before-images for exact lost expiry.
3. Identify candidate updated_at spikes only as supporting evidence; they do not prove the correction touched a row.
4. Reconcile successful payments, refunds, QR results, ISP customer expiry, support approvals and admin events. A historical payment expiry may itself be stale and is not sufficient proof alone.
5. Prepare a per-record proposal with old raw/effective bounds, current bounds, later grants, justified restored entitlement and evidence confidence. Preserve later purchases and authorized bonus days. Unknown provenance remains unknown.
6. Obtain review of the concrete proposal before any production repair. Exact recovery cannot be guaranteed without prior bounds or complete evidence. No recovery or historical backfill was implemented automatically.

## Remaining limits and release gates

- Live schema, account UID/payment indexes, existing duplicates and deployed provider product mappings must be verified before release.
- Only records passed through the new code get new grant evidence. There is no automatic inference of historical purchases, no plan duration rewrite and no implicit merger of existing overlapping records.
- Older provider receipts lacking an account token cannot independently prove the Apple-account-to-ZoStream-account relationship beyond existing authenticated exclusive claim policy.
- The seed file remains a legacy demo with old schema assumptions; it is not a production repair tool and must not be run as part of this release.
- Actual remote payment capture, provider callback timing, provider credential validity and client purchase UX were not exercised with live accounts. The server-side request contracts and response formats were tested without requiring client updates.
- The additive migration must precede this application's new subscription scopes. Mixed old/new writers are not supported during deployment/rollback.
- Review this diff and staging validation before deployment. Production deployment is intentionally left unexecuted.


## Follow-up: authorized administrator date overrides

The user subsequently authorized administrators to edit subscription dates in either direction. AdminSubscriptionUpdater now applies an explicit end_at exactly as entered (date-only input retains EOD behavior), rather than rejecting or clamping a shorter period. The account/subscription locks, start/end ordering validation, device-category conflict checks and manual_adjustment ledger record remain. Setting expiry in the past revokes current playback; device bindings/history remain. Standard purchases, automated renewals and complimentary/provider grants still preserve existing paid time. No automatic historical rewrite or production repair accompanies this change. Regression coverage verifies shorter future expiry, old/new ledger bounds and past-expiry playback revocation.
