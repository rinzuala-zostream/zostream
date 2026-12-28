# Sample PHP execution paths after request-level CPU profiling

The actual FPM probe ruled out shared OPcache fullness/restart pressure and
Xdebug/PCOV in that sample. Token lookup indexes exist. The operator's local
origin health request returned 200 with approximately 10 ms FPM-estimated CPU
and 5.93 ms elapsed time. FPM CPU accounting/percentage rounding can produce a
single CPU estimate exceeding elapsed time; this is not a controlled throughput
benchmark or proof of a precise 10 ms bootstrap floor. The public/.user.ini
contained upload, post size and execution/input time limits only.

The remaining roughly 30 ms/request cost across several authenticated and
rejected routes requires function-level evidence before more runtime tuning.
phpspy can sample running PHP 8.4 FPM workers without a PHP extension or restart.
It samples execution stacks over time, including blocked or descheduled code;
sample frequency must be correlated with FPM CPU metrics, not treated as exact
exclusive CPU time.

Source and supported options were checked against the upstream README:
https://github.com/adsr/phpspy

## Build separately from the application

Run on the VPS. This needs a C compiler, make and binutils/objdump; stop and
inspect the build error if any prerequisite is missing. No Composer changes,
application dependency updates or service restarts are needed.

```sh
git clone --depth 1 https://github.com/adsr/phpspy.git /tmp/zostream-phpspy &&
make -C /tmp/zostream-phpspy
```

## Bounded capture

Capture approximately 20 seconds at 19 Hz on up to four matching processes.
The PHP master may yield no useful samples. PID churn from worker recycling
means this is a sample, not exhaustive coverage of every process. Other sites
share this FPM pool, so filter traces by the application path before attributing
them to Zo Stream. Do not restart or generate load during the capture.

```sh
(
    umask 077
    /tmp/zostream-phpspy/phpspy -V84 -H19 -T4 \
      -P '-x php-fpm8.4' -i20000 -b65536 \
      --event-handler-opts m -r QCUP \
      -o /tmp/zostream-phpspy-traces.txt \
      2>/tmp/zostream-phpspy-errors.txt
)
```

The request-info option explicitly disables query/cookie/URI/path capture. Do
not enable variable, global or PDO argument peeking, or pause-process mode.
The subshell umask keeps diagnostic files private without changing the parent
shell's file permissions for later deployments. No authentication behavior or
system ptrace settings are changed by these commands.

## Summarize

```sh
awk 'BEGIN {RS=""}
index($0, "/var/www/zostream.in/") {
    n=split($0, lines, "\n")
    for (i=1; i<=n; i++)
        if (lines[i] ~ /^0 /) print substr(lines[i], 3)
}' /tmp/zostream-phpspy-traces.txt |
sort | uniq -c | sort -nr | head -n 25

head -n 30 /tmp/zostream-phpspy-errors.txt
```

These are leaf execution-frame counts for traces containing the project path,
without variable values or query strings. The 64 KB buffer and mutex reduce
chunking/interleaving for normal Laravel stacks; unusually deep/truncated traces
need separate handling. If attach/version/permission errors occur, inspect the
error output instead of globally relaxing ptrace/security protections. No
production sampling has yet been performed by this agent.

## Operator capture and limitations

The operator built upstream commit `405cf2a` and supplied the 20-second capture's
leaf summary. Valid project traces included curl_exec (124), PDO execute (30),
prepare (14), password_verify (13), password_hash (13), commit (12), and smaller
connection/Redis/framework groups. The profiler also reported failed reads and
bad addresses. Live stacks can change during asynchronous reads; incomplete
samples may bias counts toward stable waiting frames. These results do not prove
that curl is the largest CPU consumer or that bootstrap is the remaining cause.
Do not enable pause-process mode on the busy production service to address this.

The existing capture can be attributed to application callers without another
sampling run. Inspect the first app/ frame in each complete trace, grouped with
the leaf. This identifies the code initiating external or database calls while
avoiding variables, query strings and arguments:

```sh
python3 - <<'PY'
from collections import Counter
from pathlib import Path
import re

counts = Counter()
for block in Path('/tmp/zostream-phpspy-traces.txt').read_text().split('\n\n'):
    if '/var/www/zostream.in/' not in block:
        continue
    frames = [line for line in block.splitlines() if re.match(r'^\d+ ', line)]
    leaf = next((line[2:] for line in frames if line.startswith('0 ')), None)
    if leaf is None:
        continue
    caller = next((line.split(' ', 1)[1] for line in frames
                   if '/var/www/zostream.in/app/' in line), '(framework/bootstrap)')
    counts[(leaf, caller)] += 1
for (leaf, caller), count in counts.most_common(25):
    print(f'{count:5d} {leaf}\n      <- {caller}')
PY
```

Database digest statistics complement this with cumulative execution counts,
elapsed wait time and rows examined. They must not be interpreted as CPU seconds,
and historical heavy work can remain top-ranked after fixes. Capture current
counter deltas over comparable windows before attributing a persistent cause.
