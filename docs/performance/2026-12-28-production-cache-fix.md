# Production config/route cache fix — 28 December 2026

## Applied change

The user authorized a backend/server CPU fix, preferring no client update.
The existing SSH connection was used to apply a bounded compatibility patch and
activate Laravel config and route caches in /var/www/zostream.in.

Three production source files changed:

- config/services.php now reads APPLE_IAP_USER_IDS into
  services.apple_server.allowed_user_ids, preserving the prior parsing/default.
- PaymentController reads that config value instead of runtime env(), preserving
  the Apple IAP allowlist when Laravel skips .env loading under config caching.
- The existing Firebase test route reads config('firebase.database_url') instead
  of runtime env(). The route itself was not invoked during verification.

No Android, TV, iOS, macOS or Windows update is required for this server change.
No API endpoint/payload, token expiry, authentication rule or payment entitlement
was deliberately changed. No migration, Redis flush, .env edit, service setting
change or service restart was performed. Existing server untracked files were
left alone; no production git reset/commit was performed.

## Deployment safeguards

- Original source hashes matched the local originals before deployment.
- Backups, private staged caches and a manifest are retained at:
  /var/backups/zostream-cpu-cache-20261228-045228
- Config and route caches were built in a private staging directory first.
- Hashed effective-config parity, effective Apple allowlist parity and all 699
  route method/URI/middleware entries matched before and after caching.
- Staged health returned 200; protected account and analytics routes returned
  401 without credentials.
- Actual FPM timestamp validation was enabled, with a two-second recheck interval.
  Source changes were given time to become visible before activating caches.
- Cache files were promoted with atomic replacement and the cache directory's
  existing www-data owner/group, using standard readable cache-file permissions.
- Live local HTTPS origin health returned 200 and protected account 401 after
  activation. An automatic rollback path was prepared for validation failure;
  no rollback was needed.
- The .env file hash remained unchanged. Config/route caches are active.

## Measured before and after

Two ordinary-traffic captures, approximately 60 seconds each, used the same
/proc counters and PHP-FPM request CPU log. No synthetic traffic was generated.

| Metric | Before | After |
| --- | ---: | ---: |
| Completed FPM requests | 3,859 | 3,829 |
| Completed requests/second | 64.28 | 63.78 |
| Host busy CPU: user + system + IRQ/softIRQ | 67.16% | 40.17% |
| One-second busy CPU peak in capture | 97.8% | 65.3% |
| Host idle CPU | 28.25% | 51.25% |
| Host steal | 2.06% | 4.51% |
| PHP process CPU seconds | 118.66 | 55.66 |
| PHP process CPU cores, approximately | 1.98 | 0.93 |
| ZoStream estimated FPM CPU seconds | 119.77 | 54.30 |
| ZoStream completions | 3,857 | 3,826 |
| Mean ZoStream estimated PHP CPU/request | 31.05 ms | 14.19 ms |
| MySQL process CPU seconds | 21.60 | 22.27 |

Mean estimated PHP CPU/request decreased by approximately 54.3%, with less than
1% difference in overall completion rate. Host busy CPU fell about 27 percentage
points. These are distinct metrics: this is not a claim that whole-host CPU fell
54%. Traffic mix and external conditions varied; this was not a controlled
capacity benchmark or proof of a fixed maximum supported user count.

Matched route/status comparisons reinforce the broad startup-cost improvement:

| Route/status | Mean PHP CPU before | After |
| --- | ---: | ---: |
| Presence 200 | 26.46 ms | 10.24 ms |
| Presence 401 | 25.54 ms | 8.02 ms |
| Event batch 200 | 43.88 ms | 27.69 ms |
| Catalog filter 200 | 36.61 ms | 19.70 ms |
| Search 200 | 33.12 ms | 17.03 ms |
| Ads 200 | 27.60 ms | 11.36 ms |
| Mobile profile 200 | 25.32 ms | 9.88 ms |

Presence mean elapsed response time changed from 47.06 to 15.89 ms; its sampled
p95 elapsed time changed from 115.64 to 24.06 ms. FPM CPU estimates inherit its
accounting/rounding. /proc process aggregation can undercount short-lived workers.
The observed improvement should be monitored through longer busy periods.

The after capture contained 620 ZoStream 401 responses versus 621 before. The
CPU reduction therefore did not require weakening authentication or making all
failed requests succeed. That client/auth traffic remains a separate follow-up.
No 5xx completions appeared in either comparison window; that is not a guarantee
against failures outside those windows or an upstream timeout before completion.

## Validation

75 local feature tests passed with 992 assertions, covering cached-config
allowlist behavior, subscription/Apple payment lifecycle, analytics and V4 API
contracts. Five existing PHP 8.5 deprecations were reported by the local runner.
Local private config/route cache builds succeeded. Production PHP 8.4 lint and
git diff whitespace checks passed for the deployed source changes.

## Keep the fix in future releases

Ensure these source changes are included in the next application release. After
updating environment/configuration or routes, rebuild the respective caches via
the normal release workflow:

```sh
cd /var/www/zostream.in
php artisan config:cache
php artisan route:cache
```

Do not leave a release at optimize:clear with config/route caches absent. Avoid
flushing the application Redis cache during CPU comparisons; doing so introduces
cold report/recommendation work and changes the workload. No worker-count or
hardware increase is justified solely by these short samples.
