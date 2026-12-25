# Identify PHP request CPU before further tuning

The existing slowlog samples elapsed delays. PHP-FPM's native access log can
record request duration and CPU percentage, including short CPU-heavy requests
that never exceed the slowlog threshold. PHP documents `%{microseconds}d` and
`%{total}C` at https://www.php.net/manual/en/install.fpm.configuration.php.

This is temporary diagnostic logging for the shared PHP 8.4 pool, not an
authentication or application behavior change. The local PHP-FPM parser accepted
a repeated `[www]` section with these overrides; validate using the actual VPS
PHP 8.4 binary before reloading. Leave workers at the existing setting.

On the VPS, create the following file only if it does not already exist:

```sh
test ! -e /etc/php/8.4/fpm/pool.d/zz-zostream-cpu-profile.conf &&
cat > /etc/php/8.4/fpm/pool.d/zz-zostream-cpu-profile.conf <<'EOF'
[www]
access.log = /var/log/php8.4-request-cpu.log
access.format = "%f|%m|%{REQUEST_URI}e|%s|%{microseconds}d|%{total}C"
EOF
php-fpm8.4 -t && systemctl reload php8.4-fpm
```

Let normal traffic run for about one minute. Do not generate an artificial load
against the already busy VPS. Capture new completions into a separate file
before summarizing. `timeout` exits with code 124 when the capture window ends;
do not chain the following analysis using `&&`. In an interactive shell, a live
timeout pipeline can signal the summarizer too; the separate file preserves the
capture, and `--foreground` restricts timeout signaling to its child.

```sh
timeout --foreground 60 tail -n 0 -F /var/log/php8.4-request-cpu.log > /tmp/zostream-cpu-sample.log

awk -F'|' '
NF == 6 {
    site = ($1 == "/var/www/zostream.in/public/index.php" ? "ZoStream" : "OtherSites")
    path = $3
    sub(/\?.*/, "", path)
    route = "OTHER"
    if (site == "ZoStream" && path ~ /^\/api\/v4\/(chat\/unread|chat\/rooms\/join|analytic\/presence|analytic\/events\/batch|recommendations\/home|catalog\/items\/search|catalog\/items\/filter|polls|ads\/serve|auth\/otp\/request|auth\/otp\/verify)$/) route = path
    key = site " " $2 " " route " status=" $4
    calls[key]++
    wall[key] += $5 / 1000
    cpu[key] += ($5 / 1000) * ($6 / 100)
}
END {
    for (key in calls) printf "%.1f %d %.1f %.1f %s\n", cpu[key], calls[key], cpu[key]/calls[key], wall[key]/calls[key], key
}' /tmp/zostream-cpu-sample.log | sort -nr | head -n 20
```

The first four columns are total estimated PHP CPU milliseconds, calls, average
PHP CPU milliseconds per request, and average elapsed milliseconds per request.
This ranks by total PHP CPU, rather than by latency or request count alone.
CPU estimates inherit FPM percentage/time rounding. They do not include MySQL,
Redis, external Python/service CPU, or requests still running or not logged.

The summary deliberately prints only allowlisted static paths; dynamic URLs,
tokens, customer IDs, query strings, bodies and headers are not printed. Do not
share the raw access log. Other paths are grouped as `OTHER`. If `OTHER` dominates,
use the deployed route templates to classify it without exposing dynamic values.
The original `%r` format grouped every request as OTHER in the first supplied
sample; using the FastCGI `REQUEST_URI` environment variable restored endpoint
classification. This field can contain query strings, which the summary removes.
If everything is still `OTHER`, inspect the local URI mapping before drawing a
result: some Nginx/FastCGI setups expose `/index.php` instead of the original path.

This is a 60-second capture of logged completions, not a controlled capacity
benchmark. Requests spanning capture boundaries may be included or missed.
Record comparable traffic volume for before/after comparisons. A large total
CPU share warrants optimizing that endpoint. A large
elapsed time with little PHP CPU suggests waiting or descheduling; investigate
the database, locks, external dependency or host contention as appropriate.

After capturing the diagnostic sample, disable the override and reload:

```sh
mv /etc/php/8.4/fpm/pool.d/zz-zostream-cpu-profile.conf \
   /etc/php/8.4/fpm/pool.d/zz-zostream-cpu-profile.conf.disabled &&
php-fpm8.4 -t && systemctl reload php8.4-fpm
```

If the initial configuration test fails, disable the new override using the same
rename, then retest before any reload. Existing pool settings and any previous
access-log settings will apply again. Keep the diagnostic log private and handle
its retention through the server's normal log maintenance process.
