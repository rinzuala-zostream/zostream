# Subscription duration root cause analysis

Investigation date: 2026-11-29. Repository: Zo Stream Laravel backend. Reviewed HEAD: `47715161b44afdde4a28818aef7765545771b1ef` (working tree initially clean). References below are repository-relative paths and source line numbers at investigation time.

## 1. Executive summary

**Do not execute the proposed blanket expiry correction.** A subscription row is often an accumulated entitlement, not a single purchased term. Resetting its expiry to original start plus the current plan duration can remove legitimate paid renewals, QR grants and manual extensions.

The following mechanisms are demonstrated by source inspection:

1. The shared duration helper deliberately implements inclusive calendar-date access, rather than the requested exact `start_at + duration_days` rule. For a purchase at 15:00, it produces an expiry 54,001 seconds earlier than the specified rule, for every standard duration.
2. Pending orders snapshot expiry at checkout; activation trusts this saved expiry instead of calculating from the activation timestamp and current entitlement. Delayed or out-of-order successful payments can lose time, even with payment-row locking.
3. Apple IAP and Razorpay verification's fallback path supply a manual start date. The shared activation method treats that as replacement of the existing period, bypassing renewal accumulation and potentially shortening paid access.
4. Active renewals intentionally retain original start while extending expiry; plan changes replace `plan_id` on that accumulated row. Both naturally fail a one-term comparison.
5. QR redemption intentionally adds 30 bonus days even to a non-30-day plan. This is explicitly reflected in API output and tests; do not call it corruption merely because it differs from the plan term.
6. ISP complimentary access and administrator date edits permit periods independent of plan duration. These require provenance-aware auditing.

There are additional confirmed implementation defects and concurrency gaps below. No production row counts, affected customer counts, deployed-code equivalence, historical plan settings, database triggers, or actual incident attribution have been established.

**Constraints observed:** No source changes, migrations, payment activations, jobs, tests that write databases, or corrective SQL were executed. Only this report was created. No customer credentials or records are included.

## 2. Evidence and scope

Repository searches covered subscription model imports, literal table names, writes and relationships, date arithmetic, controllers, routes, services, ISP integrations, commands, jobs/providers, migrations/SQL, seeders, frontend date inputs, and existing tests. No subscription observer, database trigger/procedure definition, or queue job directly writing `n_subscriptions` was found in repository searches. This does not exclude database-side objects or external scripts absent from the checkout.

The configured application timezone is `Asia/Kolkata` (`config/app.php:94`). Database columns are DATETIME in the checked-in subscription migration, not DATE. Live schema is unverified because the migration skips creation if the table already exists.

A standalone PHP invocation loaded Composer autoload only and called the actual helper with fixed Carbon inputs. It did not bootstrap Laravel or connect to a database. At `2026-11-29 15:00:00 Asia/Kolkata`:

| duration_days | Actual helper expiry | Required exact expiry | Difference (seconds) |
|---:|---|---|---:|
| 7 | 2026-12-05 23:59:59 | 2026-12-06 15:00:00 | -54001 |
| 30 | 2026-12-28 23:59:59 | 2026-12-29 15:00:00 | -54001 |
| 120 | 2027-03-28 23:59:59 | 2027-03-29 15:00:00 | -54001 |
| 180 | 2027-05-27 23:59:59 | 2027-05-28 15:00:00 | -54001 |
| 365 | 2027-11-28 23:59:59 | 2027-11-29 15:00:00 | -54001 |

A direct PDO connection attempt using local environment settings failed with code 2002 inside the sandbox. The permitted outside-sandbox retry failed authentication with code 1698. No audit SELECT reached the database. No credentials were printed. No cached Laravel deployment configuration was used; these attempts establish that the local environment credentials were unavailable for this audit, not that production itself is inaccessible.

## 3. Lifecycle and data flow

Standard checkout (`New\SubscriptionController::store`) reads the plan and current category subscription, calculates a projected renewal expiry and inserts a **pending payment**, not a subscription. `New\PaymentController::createRazorpaySubscriptionOrder` follows the same projection pattern. Gateway confirmation later writes the subscription, links the payment and marks it successful.

Gateway polling (`processUserPayments`) and webhook/direct verification (`processGatewayPayment`) share expiry resolution but have different idempotency protection. QR paid checkout delegates to these same controllers. V4 BillingController wraps the existing controllers; it does not implement a separate date policy. Mobile, browser, TV and desktop are selected through plan device type rather than four independent duration engines.

Manual activation creates or updates a subscription and records payment together. Apple IAP delegates here; Amazon delegates here with a receipt expiry override. QR redemption is a separate promotional grant path. ISP onboarding has a separate complimentary synchronization path.

The `/subscriptions/renew` action invokes `NewStreamController::renew` (`app/Http/Controllers/NewStreamController.php:1107`): it rebinds/reset devices and streams, rather than adding a subscription term. Its name must not be taken as evidence of a second duration extension.

## 4. Subscription write-path inventory

Namespaces abbreviated in the table: `New` means `App\Http\Controllers\New`; model is `App\Models\New\Subscription`. Each row names the class and method and the concrete write location, not merely a reference to a reader.

| File | Class / method | Writes and conditions |
|---|---|---|
| `app/Http/Controllers/New/PaymentController.php:52` | New\PaymentController::processUserPayments | Success branch updates `plan_id,end_at,is_active`, optionally start (146–154); inserts all period fields (156–163). Pending payments loaded before transaction; subscription row lock at 134. |
| `app/Http/Controllers/New/PaymentController.php:352` | New\PaymentController::processGatewayPayment | Locks payment (358); updates subscription (407–417), inserts (419–426); links successful payment (430 onward). Used by Razorpay webhook (242), external-order processing (333), and verification (1066). |
| `app/Http/Controllers/New/SubscriptionController.php:593` | New\SubscriptionController::createSubscriptionWithPayment | Manual dates parsed 663–668, expiry chosen 685–693; update 695–706, insert 708–715. Writes plan/start/end/active and clears `renewed_by`. Pending/failed/refunded calls create inactive rows rather than reuse active row. |
| `app/Services/AdminSubscriptionUpdater.php:17` | App\Services\AdminSubscriptionUpdater::update | Transaction, account and subscription locks 19–23; parses supplied dates 48–49; fill/save 65–67. Accepts plan/start/end/active/renewed_by through validated controller input. Device-category switch chooses nearest-duration plan 29–33 and keeps dates unless supplied. |
| `app/Http/Controllers/New/SubscriptionController.php:1062` | New\SubscriptionController::update | Validates dates/plan/state and delegates to AdminSubscriptionUpdater at 1075. |
| `app/Http/Controllers/New/SubscriptionController.php:1092` | New\SubscriptionController::destroy | Deletes row at 1104; dependent records may cascade according to live schema. |
| `app/Services/RedemptionService.php:141` | App\Services\RedemptionService::grantToCategory | Existing active row: end +30 days at 159–160; new row at 164–168 using plan term or generic 30 days. |
| `app/Services/RedemptionService.php:234` | App\Services\RedemptionService::grantToDevice | Existing active row: end +30 at 244–245; new row at 249–253. Called through transactional redeem (78), category/device dispatch; legacy pending activation (116) can dispatch category grants. |
| `app/Isp/Services/ZoStreamSubscriptionService.php:85` | App\Isp\Services\ZoStreamSubscriptionService::activateComplimentaryAccess | Customer expiry or helper at 122–126; latest category row locked 129–135; update 140–145 or insert 147–153. Replaces plan, preserves original start and maximum of existing/target expiry, activates row. Invoked by CustomerOnboardingService at 224. |
| `app/Http/Controllers/ZostreamIspController.php:18` | App\Http\Controllers\ZostreamIspController::subscribeThlaOne | Always inserts Mobile/TV rows at 71–78 using **exact** copied start + configured days (69). Repeated calls create overlapping records. Plan IDs 22/24 at 16. |
| `app/Models/New/Subscription.php:128` | Subscription::extend | Updates start (keeps original unless absent), end and active at 140–144. Public helper capability; no production caller found. Expired row retains old non-null start. |
| `app/Models/New/Subscription.php:147` | Subscription::deactivate | Sets is_active false at 149–151. Public helper; no production caller found. |
| `app/Console/Commands/SubscriptionMaintenance.php:47` | App\Console\Commands\SubscriptionMaintenance::deactivateExpiredSubscriptions | Bulk is_active=false at 61–63 for expiries before today's midnight. Does not recalculate dates. Reminder method (68/109) updates reminder tracking only. |
| `app/Http/Controllers/New/PaymentHistoryController.php:18` | New\PaymentHistoryController::store | Attempts save at 58 after assigning **wrong columns** expiry_date/status (56–57); does not correctly write end_at/is_active. See finding F7. |
| `database/seeders/NDatabaseSeeder.php:11` | Database\Seeders\NDatabaseSeeder::run | Inserts subscriptions at 20–25, uses addYear for plan 4 and separate now calls; not evidence that this seeder ran in production. |
| `app/Http/Controllers/New/PlanController.php:104` | New\PlanController::update | Indirect duration mismatch: changes current duration_days at 122 without rewriting historical entitlement snapshots. Destroy (140/159) can cascade subscription deletion through plan FK. |
| `database/migrations/2026_02_24_191056_create_n_subscriptions_table.php:13` | Anonymous migration::up/down | Defines table, DATETIME fields and cascading plan FK (16–18); down drops table at 26. No duration correction migration found. Never run during audit. |

Model fillable fields are at `app/Models/New/Subscription.php:17–27`; date casts are at 30–36. Plan→subscriptions and payment/device/stream→subscription relationships exist; searches did not reveal additional relationship-mediated subscription writes. `remark` is absent from the model fillable list and original migration; its live presence must be verified before running remark-based queries.

Indirect callers and entrypoints:

- `routes/api.php:318–344`: subscription store/update/delete, device renew, payment polling/IAP/Razorpay, QR paid start/complete.
- `routes/api_v4.php:305–313`: owner-device billing routes. `app/Http/Controllers/Api/V4/BillingController.php:18,43,50,58,63,68` delegate into the paths above; Amazon follows in the same class.
- `app/Http/Controllers/New/QRSessionController.php:351` verify → store at 602; `startSubscriptionPayment` (743) → order creation; `completeSubscriptionPayment` (851) → Razorpay verify at 914. Firebase status writes are not themselves SQL subscription activation.
- `app/Isp/Http/Controllers/PaymentController.php:474` dispatches Cashfree external-order settlement; shared payment activation handles the subscription writes.
- `routes/console.php:21–30` schedules daily midnight deactivation and 10 AM reminders in Asia/Kolkata.
- Legacy `SubscriptionController` uses `SubscriptionModel`, `TVSubscriptionModel`, `BrowserSubscriptionModel`, and `ZonetSubscriptionModel`, whose tables are `plan_subscription`, `tv_subscription`, `browser_subscription`, `zonet_subscriptions`. These are separate stores; no bridge writing n_subscriptions found. Channel subscriptions likewise use separate models/tables.

## 5. Confirmed causes, impact and reproductions

### F1 — Inclusive dates violate the specified standard duration (high; runtime reproduced)

`Subscription::endAtForDuration` at 105–112 copies start, truncates to midnight, adds **days minus one**, then rounds to end of day. Start stored by payment activation remains `now()`. In IST, mismatch is negative time-of-day minus one second: midnight purchases differ by one second; 15:00 purchases by 54,001 seconds. This is not calendar-month arithmetic. Existing reminder and redemption tests reflect date-inclusive behavior, so migration to the requested policy is a behavior change that needs coordinated compatibility handling.

`renewEndAt` at 115–125 extends active expiry by configured days then rounds to end of day. A non-midnight exact expiry produced by the ISP endpoint consequently gains additional hours on subsequent renewal. `endAtIsExpired` (96–102) rounds expiry to end of day even when a writer stored an exact timestamp: persisted expiry and effective access cutoff can disagree.

### F2 — Frozen pending-payment expiry loses entitlements (critical; deterministic source scenario)

Checkout saves calculated expiry (`SubscriptionController:519–554`; `PaymentController:711–737`). `subscriptionEndAtFromPaymentHistory` (`PaymentController:507–525`) returns saved payment expiry whenever present, before calculating a fresh renewal. Activation sets start to its current time for a new row, but end remains checkout-derived.

Reproduce without running production: create an order on Nov 29; pay/activate Dec 2. New start is Dec 2, end is still Dec 28 EOD for a 30-day order. Two orders A/B created against the same existing expiry both snapshot the same next expiry; paying both only reaches that expiry, losing one purchased term. An older order completed after a newer extension can move end backwards. Locks do not repair stale precomputed business values.

WiFi payments are an explicit exception at 513–515: they ignore saved expiry and use 30 days from activation. They can still overwrite a later paid expiry with a shorter complimentary period.

### F3 — Automated requests trigger manual period replacement (critical; deterministic source scenario)

Apple IAP request at `PaymentController:826` and Razorpay **no-existing-payment fallback** at 1221 pass today's date as start. `createSubscriptionWithPayment` normalizes it to midnight and selects a new one-term expiry at `SubscriptionController:685–691`, then resets start at 702–703. For an active subscription with 60 days remaining, purchasing a 30-day plan via these paths can replace it with today's 30-day period. Normal Razorpay verification with an existing pending payment uses processGatewayPayment and instead has F2. Do not generalize fallback behavior to all Razorpay orders.

Amazon activation at `PaymentController:995–1011` passes receipt renewalDate as explicit end; shared code rounds that timestamp to EOD. This is a separate external-provider entitlement rule, not proof that receipt periods should equal one configured term. Provider timezone offsets and precision need validation before normalization changes.

### F4 — Polling lacks payment idempotency under concurrency (high; gap confirmed, incidence unverified)

`processUserPayments:64–68` loads pending payments outside transaction; it never re-locks/re-reads payment status. Two polls or a poll racing a webhook can process the same stale pending object. A payment with no expiry can add the term twice; payments with a saved expiry commonly overwrite rather than add, or duplicate new rows depending on lock/isolation behavior. It is incorrect to assert every retry doubles duration.

By comparison, `processGatewayPayment:357–375` locks and rechecks payment success, protecting repeat processing of the **same row**. Apple success lookup (`793`) and Amazon lookup (`869`) precede creation and are not a transactionally unique activation claim. Generic manual activation does not deduplicate transaction IDs. No checked-in creation migration establishes n_payment_histories uniqueness; the live indexes remain unknown. WiFi intentionally creates two payment lines with the same order ID, so a naive global transaction_id uniqueness constraint would break existing behavior.

### F5 — One-row accumulation and plan reassignment invalidate one-term audit (legitimate behavior with high correction risk)

Active standard renewal keeps start and adds new plan days, then sets current plan_id (`PaymentController:144–154,407–417`; `SubscriptionController:695–706`). Two paid 30-day terms can occupy a roughly 60-day row. Same category plan changes carry remaining time by days, without price prorating; different category purchases normally use different rows. Admin switching preserves dates. Neither is evidence of corruption from a single-term SQL comparison.

Model `extend` preserves old start even when expired; if later used on an expired row it spans the expired gap. This is a confirmed latent helper behavior, not a demonstrated active production caller.

### F6 — Approved exceptions create longer/shorter periods (classification, not automatically bugs)

`RedemptionService:159,244` adds fixed 30 days to active entitlements, including plans with other durations. `Api/V4/RedemptionController:116–117` advertises extension_days=30, and `tests/Feature/RedemptionCodeTest.php:297–306` explicitly expects a 90-day initial grant followed by +30. Generic grants select a 30-day plan for new access; active grants may retain another plan. Preserve these bonuses.

Administrator explicit dates (`AdminSubscriptionUpdater:48–49`; `SubscriptionController:663–668`) legitimately override standard term. ISP onboarding aligns to customer expiry and preserves a later existing expiry (`ZoStreamSubscriptionService:122–145`), while preserving original start even on an expired row. This can reactivate historical rows spanning long gaps; requires separate reporting. WiFi payment activation instead resets to 30 days and can shorten existing access (F2).

### F7 — PaymentHistoryController uses incompatible fields (high functional defect; live outcome unverified)

`PaymentHistoryController:40–58` reads duration_days and expiry_date from Subscription instead of plan.duration_days/end_at and assigns expiry_date/status instead of end_at/is_active. Those attributes have no model accessors and are absent from the supplied schema/original migration. A success request can fail date arithmetic or save unknown columns and roll back, leaving payment/access unrecorded. Exact runtime error depends on live schema and installed Carbon behavior. It does not demonstrate a successful end_at mutation.

### F8 — Historical/configuration and seed inconsistencies (medium; historical execution unverified)

Plan update at `PlanController:122` allows changing duration_days; old rows then compare against today's term, not the purchased term. No immutable purchased duration exists on Subscription. Seeder `NDatabaseSeeder:14` labels Kar 1 as 30 days, and at 21 uses addYear with hardcoded plan_id=4; a leap-spanning calendar year may be 366 days. Seeder plan insert also references older device-limit columns, so it may fail against current schema before subscriptions are inserted. No evidence it configured listed production plan IDs.

No current n_subscriptions purchase calculation using addMonth/addMonths was found. Calendar-month operations elsewhere concern ISP billing and analytics rather than these direct subscription period writes. Do not attribute the incident to calendar months without deployed-history evidence.

## 6. Other suspected issues and limits

- Active selection at `Subscription:76–80` ignores start_at and uses today's midnight rather than current instant. Future rows may be selected for renewal or treated as usable by consumers relying only on isActive. Exact future-access exposure depends on each consumer; some readers explicitly filter start.
- Multiple active rows can exist: subscribeThlaOne always inserts; pending/failed manual entries later activate through a different shared selection path; concurrent first purchases have no common account/category lock across writers. Existing-row locks do not prove absent-row safety across all isolation levels. MySQL deadlocks/gap locking need controlled integration tests.
- `.first()` in payment activation has no end ordering, unlike checkout's latest expiry. With duplicates it can choose a shorter/different row and reassign its plan.
- `renewed_by` is cleared on manual/shared activation, accepted as admin input, and not maintained by payment activation. It cannot reliably identify renewal chains. Remark is not a reliable lifecycle ledger either.
- Date casts (`Subscription:30–32`) serialize dates as `F j, Y`, losing timestamp in API output, but do not by themselves truncate persisted DATETIME values. Client round-trip loss is possible; no affected client request captured.
- Carbon copy operations in shared helpers prevent modifying the caller's start. Separate now calls in redemption, ISP and seeder can cross midnight and produce further boundary discrepancies; not observed in data.
- Amazon SKU selection (`PaymentController::amazonTermSkuForPlan`, 1044–1063) prioritizes plan names over duration and otherwise accepts duration ranges (for example 28–31 maps to month). Receipt expiry is then authoritative. A provider calendar term can differ from fixed configured days; actual receipt examples and provider configuration are needed to establish incidence. This is distinct from local addMonth arithmetic.
- Apple endpoint allows an allowlisted account and trusts supplied transaction/plan without receipt validation in this method. External verification policy is unverified; do not infer actual fraudulent activations. Generic with-payment entry accepts status=success and amounts independently of gateway confirmation; route authorization must be reviewed before its policy is changed.
- Normal polling failure/pending and gateway failure branches do not create active access. Manual failed/pending entry creates inactive rows. Duplicate success webhooks through the locked path are protected. Queue retries are relevant if a future worker calls an unprotected path; no direct subscription mutation queue job was found.
- Early invalid-plan return in polling occurs after beginTransaction (`PaymentController:124–129`) without explicit rollback; review transaction cleanup and partial side effects. Manual creation does use a transaction. Outbound device reset and invoice effects require retry analysis independently of subscription dates.

## 7. Database audit — unverified; read-only query pack

No database findings are claimed. Run on an authorized read-only connection or replica with a consistent snapshot and application-aligned session timezone. Inspect schema first; omit remark projection/grouping if absent. Restrict exported identifiers and remarks to authorized investigators. Use `NOW()` consistently with stored timestamp convention; changing a session timezone does not convert existing DATETIME contents.

```sql
SELECT @@session.time_zone, @@global.time_zone, @@transaction_isolation, NOW(), UTC_TIMESTAMP();
SHOW CREATE TABLE n_subscriptions;
SHOW CREATE TABLE n_plans;
SHOW CREATE TABLE n_payment_histories;
SHOW INDEX FROM n_payment_histories;
SELECT TRIGGER_NAME, EVENT_MANIPULATION, ACTION_TIMING, ACTION_STATEMENT
FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE()
  AND EVENT_OBJECT_TABLE IN ('n_subscriptions','n_plans','n_payment_histories');
SELECT ROUTINE_NAME, ROUTINE_TYPE FROM information_schema.ROUTINES
WHERE ROUTINE_SCHEMA=DATABASE();
```

Requested mismatch audit (candidates for classification, **not a corruption list**):

```sql
SELECT s.id AS subscription_id, s.user_id, s.plan_id,
 p.name AS plan_name, p.device_type, p.duration_days AS expected_days,
 s.start_at, s.end_at AS actual_expiry,
 DATE_ADD(s.start_at, INTERVAL p.duration_days DAY) AS expected_expiry,
 ROUND(TIMESTAMPDIFF(SECOND,s.start_at,s.end_at)/86400.0,4) AS actual_days,
 TIMESTAMPDIFF(SECOND,DATE_ADD(s.start_at,INTERVAL p.duration_days DAY),s.end_at)
   AS difference_seconds,
 s.is_active, s.renewed_by, s.remark, s.created_at, s.updated_at
FROM n_subscriptions s JOIN n_plans p ON p.id=s.plan_id
WHERE s.end_at <> DATE_ADD(s.start_at,INTERVAL p.duration_days DAY)
ORDER BY ABS(difference_seconds) DESC;
```

Group shorter/longer candidates by requested dimensions (high-cardinality remarks may need controlled classification):

```sql
SELECT s.plan_id,p.name,p.device_type,p.duration_days,s.remark,
 (s.renewed_by IS NOT NULL) AS has_renewed_by,s.is_active,
 DATE(s.created_at) AS creation_day,
 CASE WHEN s.end_at < DATE_ADD(s.start_at,INTERVAL p.duration_days DAY)
      THEN 'shorter' ELSE 'longer' END AS direction,
 COUNT(*) AS records,
 MIN(TIMESTAMPDIFF(SECOND,s.start_at,s.end_at)) AS min_seconds,
 MAX(TIMESTAMPDIFF(SECOND,s.start_at,s.end_at)) AS max_seconds
FROM n_subscriptions s JOIN n_plans p ON p.id=s.plan_id
WHERE s.end_at <> DATE_ADD(s.start_at,INTERVAL p.duration_days DAY)
GROUP BY s.plan_id,p.name,p.device_type,p.duration_days,s.remark,
 (s.renewed_by IS NOT NULL),s.is_active,DATE(s.created_at),direction;

SELECT id,name,device_type,duration_days,is_active,created_at,updated_at
FROM n_plans ORDER BY id;
SELECT id,name,duration_days FROM n_plans
WHERE (id IN (19,20,21,39) AND duration_days<>7)
 OR (id IN (22,23,24,40) AND duration_days<>30)
 OR (id IN (25,26,27,41) AND duration_days<>120)
 OR (id IN (28,29,30,42) AND duration_days<>180)
 OR (id IN (31,32,33,43) AND duration_days<>365);

SELECT s.id,s.plan_id,s.start_at,s.end_at,s.is_active,
 CASE WHEN p.id IS NULL THEN 'orphan'
      WHEN s.start_at IS NULL OR s.end_at IS NULL THEN 'null_period'
      WHEN s.end_at<s.start_at THEN 'reversed'
      WHEN s.start_at>NOW() THEN 'future_start'
      WHEN s.is_active=1 AND s.end_at<NOW() THEN 'active_past_timestamp'
      WHEN s.is_active=0 AND s.end_at>NOW() THEN 'inactive_future_expiry'
 END AS candidate
FROM n_subscriptions s LEFT JOIN n_plans p ON p.id=s.plan_id
WHERE p.id IS NULL OR s.start_at IS NULL OR s.end_at IS NULL
 OR s.end_at<s.start_at OR s.start_at>NOW()
 OR (s.is_active=1 AND s.end_at<NOW())
 OR (s.is_active=0 AND s.end_at>NOW());

SELECT a.id AS first_id,b.id AS second_id,a.user_id,pa.device_type,
 a.start_at,a.end_at,b.start_at AS other_start,b.end_at AS other_end,
 a.is_active,b.is_active AS other_active
FROM n_subscriptions a JOIN n_subscriptions b ON a.user_id=b.user_id AND a.id<b.id
JOIN n_plans pa ON pa.id=a.plan_id JOIN n_plans pb ON pb.id=b.plan_id
WHERE pa.device_type=pb.device_type
 AND a.start_at<b.end_at AND b.start_at<a.end_at;

SELECT payment_gateway,transaction_id,user_id,plan_id,COUNT(*) AS lines,
 SUM(status='success') AS successful_lines,
 COUNT(DISTINCT subscription_id) AS subscriptions
FROM n_payment_histories WHERE movie_id IS NULL AND transaction_id IS NOT NULL
GROUP BY payment_gateway,transaction_id,user_id,plan_id HAVING COUNT(*)>1;

SELECT s.id,s.plan_id,s.start_at,s.end_at,h.id AS payment_id,h.plan_id AS paid_plan,
 h.status,h.payment_gateway,h.payment_type,h.payment_date,h.expiry_date,h.meta
FROM n_subscriptions s JOIN n_payment_histories h ON h.subscription_id=s.id
WHERE h.movie_id IS NULL ORDER BY s.id,h.payment_date,h.id;
```

Inspect zero-date strings in permissive historical schemas separately; timestamp arithmetic may return NULL and evade inequality predicates. Compare active-past records against current EOD policy before declaring access-state errors. Inactive future rows can be failed/pending entries. Overlaps can include intentional history; inspect active state/payment provenance. Duplicate order lines across different plans are expected for WiFi. Sum of successful payment counts alone cannot establish paid days: include overrides, refunds, plan changes and promotional grants.

Historical plan changes require backups/binlogs/admin events: current updated_at identifies a possible change, not the prior duration or changed field. Reconcile each candidate against payment chronology, redemption records/result JSON, admin_plan_switch stream events, ISP customer expiry and authorized support grants. No counts are available until these queries are run successfully.

## 8. Proposed correction risk and recovery if already applied

The supplied UPDATE affects active, already-started, future-expiry rows regardless of why they differ. It can:

- Remove repeated paid renewal terms while retaining the oldest start.
- Remove QR bonus days and authorized manual/ISP extensions.
- Reprice history implicitly after plan reassignment or plan-duration edits.
- Turn an active accumulated row into already-expired access if original start is old enough.
- Add hours to inclusive-date periods, while unrelated paid-time loss remains undetected.
- Miss inactive pending rows, orphan plans, null dates and already-expired damaged access.

Do not run it. Preview exact predicates with SELECT and classify every candidate before proposing any record-specific action. Neither is_active nor renewed_by distinguishes exceptions reliably.

If already executed: obtain execution time and exact statement; compare a point-in-time restore/backup with current rows in an isolated read-only environment. Binlog before-images, if available, give strongest evidence of old expiry. A spike of updated_at values plus end=start+current duration is only a candidate signature, since normal writes can match it. Reconstruct previous maximum authorized entitlement from successful payments, grant results, stream admin switch data, support approvals and logs; expiry_date may itself contain F2's stale snapshot, so it is not conclusive. Refunds must be reconciled. Without prior expiry or complete event history, exact restoration cannot be guaranteed. Preserve evidence and produce a reviewed per-row restoration proposal; do not overwrite newer renewals. No restoration performed here.

## 9. Recommended permanent design

Introduce one in-process SubscriptionLifecycle service behind existing controllers and response shapes. Separate standard purchase, renewal, explicit manual period, promotional days, complimentary ISP access and provider-defined receipt expiry. Do not make exceptions silently masquerade as standard plan duration.

For standard grants, capture one immutable activation instant T and plan duration D. Compute end from the same base using days, with no midnight/EOD normalization. Prefer UTC internally and convert at API/UI boundaries; plan the DATETIME transition carefully because current values may be IST. Reject invalid durations rather than clamping to one. Expiry is an exclusive bound. A fresh term is [T,T+D days); active renewal starts at max(T,current_end) and adds D. Preserve original aggregate row start when accumulating; record each individual grant's start/end separately. Historical aggregate duration need not equal one term.

Use a small immutable grant/event table (or a carefully extended existing payment/event ledger) recording source identity, account/category, plan/duration snapshot, term start/end, prior/resulting expiry, reason and actor. Manual/promo grants need explicit day delta or authorized override metadata. No new service or queue infrastructure is required. Provider receipt entitlements need explicit provider policy and monotonic reconciliation rather than EOD rounding.

Within one DB transaction: lock the existing user/account row in a consistent order, claim the uniquely identified activation, load/lock category entitlement, apply grant, and mark payment successful. All writers must follow this convention, including admin/ISP. Use unique activation identity based on gateway/order/**line or plan** (WiFi orders have multiple legitimate lines); receipts may use their own unique provider identity. Do not impose global order uniqueness without modeling these lines. The common account lock protects first purchases too. Define deadlock retry behavior using the same immutable idempotency key.

Never trust projected checkout expiry as an activation instruction. Checkout can return an estimate; activate against current locked state. Verify paid plan/amount/receipt and ownership server-side. Emit invoices/other external effects after commit with existing delivery deduplication. Keep category-aware indexed queries and one authoritative lookup per activation; no full-history scan on playback or each purchase. Use a cached/materialized entitlement row for reads and event ledger for audits.

Maintain legacy response formatting initially through a serializer, while computing exact timestamps internally. Version any necessary timestamp-output additions. Support old routes as adapters. Define plan changes explicitly: current implementation carries days forward within category; retain that entitlement until a different approved upgrade/downgrade/proration policy exists. Category transfer via admin needs its own audited event, not a duration rewrite. Preserve all existing approved expiry bounds during transition.

## 10. Step-by-step implementation proposal (not implemented)

1. Run read-only schema/plan/index audits and deploy-history comparison; establish candidate counts and entitlement provenance. Confirm production code revision.
2. Confirm exact-instant standard expiry, same-category carryover, cross-category transfer, QR +30 policy, ISP rules and provider receipt policy with business owners using this report.
3. Add isolated meaningful regression coverage with fixed clock and real-MySQL concurrency integration tests; encode current exception policies separately from new standard semantics.
4. Add minimal grant ledger/idempotency schema and required indexes through a separately reviewed migration; inventory duplicates first and preserve WiFi order lines. Backfill evidence-backed events only, mark unknown provenance.
5. Implement lifecycle service and adapt manual/admin, checkout settlement, IAP, QR and ISP one path at a time. Fix invalid PaymentHistoryController fields through the same service. Keep external API contracts.
6. Re-read/lock payment state in polling, claim receipt activations atomically, serialize category writes on account row, remove checkout-expiry authority. Avoid provider network I/O inside entitlement transactions where possible.
7. Shadow-calculate new expected expiry without writing entitlement changes; review differences with exceptions separated. Add metrics for activation replay, expiry decrease, stale order age and duplicate category rows.
8. Deploy new-grant behavior gradually; leave historical paid expiry unchanged. Prepare per-record corrections only from confirmed evidence, with old/new values and reasons for review.
9. Validate customer access and paid-time preservation after rollout; reconcile payment/grant totals. Re-run grouped read-only audit as a classification report, not equality enforcement on aggregate rows.

## 11. Regression test plan

Use fixed instants and explicit timezone; assert stored raw timestamps, effective access and payment/grant counts. These are proposed tests, not test runs in this investigation. T is activation time, E is current exclusive expiry, D is purchased configured days.

| Scenario | Expected start/end and assertions |
|---|---|
| Fresh 7/30/120/180/365 | Parameterize every listed plan ID: Kar 19/20/21/39, Thla1 22/23/24/40, Thla4 25/26/27/41, Thla6 28/29/30/42, Kum1 31/32/33/43. New row start=T, end=T+D days; one activation; device type matches DB plan. |
| End of month | T=2026-01-31 15:00 IST, D=30 → 2026-03-02 15:00 IST; no month overflow arithmetic. Test all durations. |
| February ordinary/leap | T=2027-02-01 12:00, D=30 → Mar 3 12:00; T=2028-02-01 12:00 → Mar 2 12:00. |
| Leap-spanning year | T=2027-03-01 12:00, D=365 → 2028-02-29 12:00, not Mar 1. T=2028-02-29 12:00 → 2029-02-28 12:00. |
| Year end | T=2026-12-31 23:30, D=7 → 2027-01-07 23:30. No day truncation. |
| Active same-plan renewal | E>T: aggregate start retained; end=E+D days; grant start=E; repeated distinct purchases each add D. |
| Expired renewal | E<T: new term start=T,end=T+D; preserve old record/grant history without charging expired gap. |
| Exact expiry boundary | At T=E treat prior term as expired; new term [T,T+D). Access fails at E absent a new grant. |
| Same-category plan change | Preserve remaining paid days under existing carryover policy; end=E+newD, no application of oldD; audit old/new plans. Aggregate start retained; grant starts E. |
| Device-category change | Normal purchase uses separate category entitlement [T,T+D), retaining other category's E. Explicit admin transfer preserves approved bounds and logs transfer. |
| Duplicate webhook/poll/receipt | Same activation identity produces one grant and unchanged start/end on every replay; race polling with webhook and repeat both. |
| Two concurrent distinct purchases | Under account lock, end=max(T,E)+D1+D2 in either completion order; no lost term, duplicate active projection or replay grant. Test absent and existing category rows. |
| Pending activation later | Checkout at C, activate at T>C: fresh start=T,end=T+D. Return checkout estimate separately. Do not use C-derived expiry. |
| Out-of-order payments | Older order cannot move current expiry backwards; every newly successful distinct order adds its days once. |
| Manual extension | Approved +B keeps start and results in E+B days, with actor/reason and replay protection. Explicit historical override is separately authorized, audited and not confused with purchase. |
| QR paid activation | Both QR flows delegate to same service and settle once. Failed/expired session alone cannot create access; confirmed paid orders remain recoverable independent of UI retry. |
| QR promotional activation | New plan-bound grant uses D; generic new grant uses a 30-day plan; active grant adds explicitly approved 30 days to E, even on 120/180/365-day plan. Same code replay adds nothing. |
| ISP complimentary | Preserve greater existing paid E when granting free access; customer-expiry alignment is a classified exception. Repeat onboarding produces no overlapping duplicate grant. |
| Amazon receipt expiry | Persist/reconcile verified provider instant with timezone intact under approved provider policy; do not round to EOD or shorten existing paid entitlement accidentally. |
| Apple and Razorpay fallback | Active E retained and extended; automatic input must not invoke manual start replacement. Verify duplicate receipts/orders and payment-plan mapping. |
| Timezones | Equivalent T in UTC/IST/offset request yields same stored instant and end. Verify DATETIME storage convention, JSON formatting, client round trips, midnight crossing. Add DST-zone tests if accepted, while using UTC elapsed duration internally. |
| Failed/pending/refunded | Failed/pending payment gives no new active grant; current paid E unchanged. Refund uses explicit approved reversal policy rather than silent term reset. |
| Queue/recovery retry | Failure before commit leaves no activation; retry grants once. Failure after commit returns existing result; invoice retry does not alter dates. |
| Admin plan/device edit | Dates retained unless explicit approved edit, duplicate-category conflict rejected, devices/streams updated atomically; event retains old/new bounds. |
| Plan config changes | Future grants use new duration; purchased snapshots and old entitlement end unchanged; audit uses historical snapshot. |
| Invalid plan/duration and wrong fields | Reject missing/inactive/incompatible plan and D<=0 without payment success or partial writes; PaymentHistoryController uses actual model schema. |

## 12. Deployment and rollback strategy

Before implementation deployment, retain verified backup/PITR capability and read-only baseline exports of candidate bounds and provenance. Use staging data with masked identifiers, fixed-clock unit tests and MySQL parallel transaction tests. Do not run the application's database-mutating feature suite against production during investigation.

Deploy additive schema first, then compatible adapters under a reversible feature switch. Shadow results and canary new purchases by flow/category; monitor grants per payment line, expiry decreases, failed settlement, lock contention and entitlement checks. Fail closed for unverified payment success but preserve preexisting access. Disable broad data repair throughout rollout.

Rollback service routing with a reviewed configuration change while retaining ledger/idempotency records and paid expiry values; do not drop ledger tables or blindly restore a database over newer purchases. Old code must not replay already-claimed payments after rollback: reconcile its success markers and all in-flight orders first. Pause affected settlement processing if necessary while keeping existing entitlement reads available. Any corrective data rollback requires per-record before-images plus reconciliation of grants made since deployment. Resume only after duplicate protection is verified across old and new paths.

## 13. Decision and unresolved evidence

Proceed next with database evidence collection and review of the proposed design. No implementation approval is requested or presumed here. The source establishes duration-policy inconsistency, stale expiry authority, replacement of active periods in specific automated flows, and missing replay protection in polling. It does not establish which production customers experienced them. Production counts, historical plan changes, schema constraints, correction execution history and external-provider policies remain unverified. Preserve legitimate accumulated entitlements when resolving those questions.
