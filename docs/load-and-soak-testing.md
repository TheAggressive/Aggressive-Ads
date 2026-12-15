# Delivery load and soak testing

The Phase 11 HTTP capacity gate exercises the complete native-delivery request
path, not a PHP method in isolation. It sends traffic through the web server,
PHP-FPM, WordPress REST routing, the persistent object cache and MySQL. Every
successful impression is then reconciled against both the durable event ledger
and the reporting rollup.

This is a launch qualification for a named infrastructure profile, not a
universal throughput promise. Repeat it whenever the web tier, PHP worker pool,
object cache, database topology or expected peak traffic changes materially.

## Reference acceptance profile

The checked-in defaults represent **100 completed ad views per second**. Each
view is one fill request followed by one unique impression beacon, so this is at
least 200 application requests per second before unrelated site traffic.

| Measure | Required result |
|---|---:|
| Eligible catalogue | exactly 1,000 live ads on one placement |
| Concurrent connections | 64 |
| Warm fill throughput | at least 250 requests/second |
| Completed fill + impression views | at least 100/second |
| p95 response latency | at most 250 ms |
| p99 response latency | at most 750 ms |
| Unexpected HTTP responses | 0 |
| Operational socket errors | 0 |
| Confirmed beacon durability | exact match to ledger delta |
| Reporting projection | exact match to ledger delta |
| Duplicate token/event rows | 0 |
| New InnoDB deadlocks | 0 |

The default run warms for 20 seconds, measures fill-only capacity for 60
seconds, then holds the mixed fill/impression workload for 15 minutes. Each of
the 64 independent keep-alive clients finishes its current request before
shutdown, so the evaluator requires exact equality among acknowledged beacons,
durable event rows and reporting-rollup increments.

## Environment contract

Run against an isolated staging clone with the same web-server shape, PHP
worker model, OPcache settings, object-cache backend and database topology as
production. The pre/post snapshot fails unless:

- WordPress reports an external object cache;
- an atomic add/increment/delete round trip succeeds;
- the placement holds 1,000 live ads, the fill's candidate read returns its
  limit of them (`Decision_Engine::CANDIDATE_LIMIT`, 500), and every one it
  returns passes the decision engine's eligibility, so the catalogue is one
  delivery would actually serve;
- event reconciliation and retention are scheduled; and
- the event and rollup tables are available.

The seed script always refuses an environment marked `production`. It also
refuses a non-local host unless `AGGR_LOAD_ALLOW_REMOTE_STAGING=1` is present.
The HTTP runner independently refuses a remote target unless
`AGGR_LOAD_REMOTE_CONFIRM=1` is present.

Beacon limits are intentionally per connecting address. A production-equivalent
test therefore needs distributed injectors or a staging-only trusted proxy that
maps the harness's `X-Aggr-Load-IP` header to `REMOTE_ADDR`. Never add that trust
to a public production listener: the application correctly ignores forwarded
headers because an ordinary client can forge them.

## Local stack

`bin/load/stack.sh` builds the reference shape on one host with no Docker and
no root: nginx, PHP-FPM with OPcache (32 children, `pm.max_requests=10000`),
Redis through the Redis Object Cache drop-in, MySQL from `bin/local/mysql.sh`
on its own data directory, and `DISABLE_WP_CRON` as production should have it.
Everything lives under `.cache/load/stack` and listens on loopback only, which
is the only reason its nginx may map `X-Aggr-Load-IP` to `REMOTE_ADDR`.

```bash
bin/load/stack.sh start      # build on first run, then start
bin/load/stack.sh qualify    # seed, snapshot, run the gate, snapshot, evaluate
bin/load/stack.sh stop       # or destroy to delete it
```

It needs nginx, `php-fpm` 8.4+, `mysqld`, `redis-server`, wp-cli and Node. Two
settings are deliberate. nginx keeps no FastCGI connections open to PHP-FPM:
each kept connection pins one child, and with more kept connections than
children, requests waited on idle ones until the client's 5-second timeout.
And wp-cli runs with PHP notices on stderr, because the snapshots are JSON on
stdout and a newer PHP's deprecation notices from inside the wp-cli phar
corrupted them.

## Reproduce the qualification

Seed only the isolated staging site:

```bash
AGGR_LOAD_ALLOW_REMOTE_STAGING=1 wp eval-file bin/load/seed.php
```

Capture evidence before traffic, run the gate, and capture it again:

```bash
wp eval-file bin/load/snapshot.php > before.json

AGGR_LOAD_BASE_URL=https://ads-staging.example.test \
AGGR_LOAD_REMOTE_CONFIRM=1 \
pnpm test:load

wp eval-file bin/load/snapshot.php > after.json
node bin/load/evaluate.mjs before.json after.json .cache/load/result.json
```

`AGGR_LOAD_DURATION`, `AGGR_LOAD_CONNECTIONS`, and every threshold named in
`bin/load/run.mjs` are configurable. Raising a target is valid; lowering one
creates a different capacity profile and must be recorded as such rather than
described as this reference qualification.

After a passing run, also inspect web, PHP, object-cache and database logs for
worker crashes, restarts outside configured recycling, OOM events, evictions,
connection exhaustion, slow queries and replication lag. The automated result
proves request behavior and write accounting; it cannot see an infrastructure
signal the environment did not expose.

## Recorded reference qualification

The reference profile passed again on 15 December 2026, on the current decision
engine, through `bin/load/stack.sh` on the same host as before:

- Intel Core i9-13900K, 16 physical cores/32 threads and 31 GiB RAM, under WSL2;
- nginx 1.24.0 with eight workers and no FastCGI keepalive;
- PHP-FPM 8.5.6 with OPcache enabled, a dynamic 32-child pool and
  `pm.max_requests=10000`;
- WordPress 7.2, 1,000 live ads with real default line items, 500 of them read
  per fill and all 500 eligible;
- Redis 8.12.2 through the Redis Object Cache drop-in (Predis); and
- MySQL 8.0.46 on the same host.

| Measure | Recorded result |
|---|---:|
| Fill-only throughput | 729.32 requests/second |
| Mixed throughput | 474.39 requests/second |
| Completed views | 237.20/second; 213,525 total |
| Fill-only latency | p50 84.00 ms; p95 114.62 ms; p99 150.82 ms |
| Mixed latency | p50 127.11 ms; p95 197.65 ms; p99 242.36 ms |
| Slowest completed mixed request | 678.90 ms |
| HTTP/socket/timeout/parser errors | 0 |
| Ledger delta | 213,525 |
| Reporting-rollup delta | 213,525 |
| Duplicate event pairs / new deadlocks | 0 / 0 |

Web-server, PHP-FPM and Redis logs showed only normal worker recycling. The
completed-view rate is more than twice the 100-view/second target.

**Why it had to be re-run.** The August result below was measured on the
delivery path that preceded the decision engine (#98, #105), and the harness
had drifted from the plugin since: the seed invented line item ids that
delivery has refused since #391, the snapshot counted the pre-P10 `impression`
event instead of `served`, and the catalogue check demanded 1,000 candidates
from a read capped at 500. Re-running it found a quadratic step in the decision
pipeline: marking the losers compared every loser with every candidate, about
250,000 comparisons a fill. A warm 500-candidate decision fell from 18.75 ms to
1.42 ms when it became one pass, and `DecisionPipelineTest` now fails if marking
stops being linear.

The difference from August's throughput is the decision engine doing more per
fill (eligibility, schedule, targeting, frequency, pacing and priority over 500
candidates) than the old direct read did. Before the fix the same stack managed
about 312 fills a second and missed the p95 limit.

### August 2026 (superseded)

The reference profile passed on 23 August 2026. This was an isolated,
single-host staging stack over loopback, not a claim about arbitrary hosting:

- Intel Core i9-13900K, 16 physical cores/32 threads and 31 GiB RAM;
- nginx 1.24.0 with eight workers;
- PHP-FPM 8.5.6 with OPcache enabled, a dynamic 32-child pool and
  `pm.max_requests=10000`;
- WordPress 7.1 and exactly 1,000 independently eligible ads;
- Redis 7.0.15 through a persistent Predis object cache with verified atomic
  counters; and
- MySQL 8.0.46 on the same host.

| Measure | Recorded result |
|---|---:|
| Fill-only throughput | 1,228.93 requests/second |
| Mixed throughput | 926.44 requests/second |
| Completed views | 463.22/second; 416,936 total |
| Mixed latency | p50 66.54 ms; p95 94.31 ms; p99 132.55 ms |
| Slowest completed mixed request | 691.55 ms |
| HTTP/socket/timeout/parser errors | 0 |
| Ledger delta | 416,936 |
| Reporting-rollup delta | 416,936 |
| Duplicate event pairs / new deadlocks | 0 / 0 |

The run crossed repeated cache-expiry and PHP worker-recycling boundaries.
Web-server, PHP-FPM and Redis logs contained no upstream errors, abnormal worker
exits or cache errors. The FPM pool reached its configured ceiling under the
closed-loop capacity load, but the completed-view rate retained more than four
times the 100-view/second acceptance target. Re-run this gate on the actual
production topology before relying on that deployment's capacity.

## Harness regression coverage

`bin/load/evaluate.test.mjs` proves the evidence gate fails closed on ledger or
rollup drift, a catalogue the fill cannot fully read or would refuse to serve, a missing persistent/atomic cache, a new InnoDB deadlock, or an
unconfirmed remote target. `bin/load/mixed-view.test.mjs` covers duration and
percentile rules, response parsing, and exact fill/beacon accounting through a
real loopback HTTP server. The load fixture and snapshot PHP are included in
PHPCS; the Node tools are included in formatting and the normal tool-test lane.
