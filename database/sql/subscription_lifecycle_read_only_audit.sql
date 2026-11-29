-- READ ONLY. Run on a permitted replica/snapshot. Values are candidates, not corruption proof.
SELECT @@session.time_zone, NOW(), UTC_TIMESTAMP();
SHOW CREATE TABLE n_subscriptions;
SHOW INDEX FROM n_subscriptions;
SHOW INDEX FROM n_payment_histories;
SHOW INDEX FROM user;

-- Unknown historical provenance; accumulated rows must not be reset to a single term.
SELECT s.id,s.plan_id,p.device_type,p.duration_days,s.start_at,s.end_at,s.expiry_mode,
 TIMESTAMPDIFF(SECOND,DATE_ADD(s.start_at,INTERVAL p.duration_days DAY),s.end_at) AS difference_seconds,
 s.is_active,s.renewed_by,s.created_at,s.updated_at
FROM n_subscriptions s JOIN n_plans p ON p.id=s.plan_id
WHERE s.end_at<>DATE_ADD(s.start_at,INTERVAL p.duration_days DAY)
ORDER BY s.id;

SELECT p.id,p.name,p.device_type,p.duration_days FROM n_plans p
WHERE (p.id IN (19,20,21,39) AND p.duration_days<>7)
 OR (p.id IN (22,23,24,40) AND p.duration_days<>30)
 OR (p.id IN (25,26,27,41) AND p.duration_days<>120)
 OR (p.id IN (28,29,30,42) AND p.duration_days<>180)
 OR (p.id IN (31,32,33,43) AND p.duration_days<>365);

SELECT p.id,p.name,p.device_type,s.is_active,DATE(s.created_at) AS creation_day,
 (s.renewed_by IS NOT NULL) AS has_renewed_by,
 CASE WHEN s.end_at<DATE_ADD(s.start_at,INTERVAL p.duration_days DAY) THEN 'shorter' ELSE 'longer' END AS direction,
 COUNT(*) AS records
FROM n_subscriptions s JOIN n_plans p ON p.id=s.plan_id
WHERE s.end_at<>DATE_ADD(s.start_at,INTERVAL p.duration_days DAY)
GROUP BY p.id,p.name,p.device_type,s.is_active,DATE(s.created_at),(s.renewed_by IS NOT NULL),direction;
-- Add remark grouping from the original investigation only if the live schema contains that column.

SELECT s.id,s.plan_id,s.start_at,s.end_at,s.is_active
FROM n_subscriptions s LEFT JOIN n_plans p ON p.id=s.plan_id
WHERE p.id IS NULL OR s.start_at IS NULL OR s.end_at IS NULL OR s.end_at<s.start_at
 OR s.start_at>NOW()
 OR (s.is_active=1 AND ((s.expiry_mode='instant' AND s.end_at<=NOW())
     OR (s.expiry_mode IS NULL AND s.end_at<CURRENT_DATE())))
 OR (s.is_active=0 AND s.end_at>NOW());

SELECT a.id,b.id AS overlapping_id,a.user_id,pa.device_type
FROM n_subscriptions a JOIN n_subscriptions b ON a.user_id=b.user_id AND a.id<b.id
JOIN n_plans pa ON pa.id=a.plan_id JOIN n_plans pb ON pb.id=b.plan_id
WHERE a.is_active=1 AND b.is_active=1 AND pa.device_type=pb.device_type
 AND a.start_at<b.end_at AND b.start_at<a.end_at;

SELECT payment_gateway,transaction_id,user_id,plan_id,COUNT(*) AS payment_lines,
 SUM(status='success') AS successful_lines
FROM n_payment_histories WHERE movie_id IS NULL
GROUP BY payment_gateway,transaction_id,user_id,plan_id HAVING COUNT(*)>1;
-- WiFi order IDs across Mobile/TV are intentionally shared. Do not merge those lines.

SELECT g.id,g.source,g.kind,g.duration_days,g.grant_start,g.grant_end,g.previous_expiry,
 g.resulting_expiry,g.historical_provenance,g.payment_id,h.status,h.plan_id AS paid_plan
FROM n_subscription_grants g LEFT JOIN n_payment_histories h ON h.id=g.payment_id
ORDER BY g.id;

SELECT s.id,s.end_at,g.resulting_expiry AS last_grant_expiry
FROM n_subscriptions s JOIN n_subscription_grants g ON g.subscription_id=s.id
WHERE g.id=(SELECT MAX(g2.id) FROM n_subscription_grants g2 WHERE g2.subscription_id=s.id)
 AND s.end_at<g.resulting_expiry;

EXPLAIN SELECT * FROM user WHERE uid='AUDIT_PLACEHOLDER_UID' FOR UPDATE;
EXPLAIN SELECT * FROM n_subscriptions WHERE user_id='AUDIT_PLACEHOLDER_UID'
 AND is_active=1 AND end_at>=CURRENT_DATE() ORDER BY end_at DESC;
-- FOR UPDATE appears only in EXPLAIN: no rows are modified or locked by this query pack.
