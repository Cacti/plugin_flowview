# FlowView Parallel Query Service

A small Go web service that runs FlowView's parallel (map-reduce) netflow
queries in-process, replacing the PHP fork/exec + database-polling path that is
the main source of query latency today.

It listens on **localhost on an available port**, accepts a list of
already-planned query ids (the rows the PHP side inserts), fans the map phase
out across a bounded worker pool, reuses the existing shard cache so a cold
partition is read **once**, runs the reduce, and writes the same result set the
PHP `results` column holds today. A background scheduler goroutine performs the
cache/partition maintenance that PHP otherwise does on the request's critical
path.

Selecting it is a one-click setting (**FlowView → Parallel Queries → Parallel
Query Backend**); the default remains the Legacy PHP Runner.

---

## 1. Analysis of today's PHP parallel query path

The current parallel engine is a map-reduce over the netflow partition tables,
coordinated entirely through database tables:

| Table | Role |
| ----- | ---- |
| `parallel_database_query` | one row per query (signature, map/reduce SQL, status, `results`) |
| `parallel_database_query_shard` | one row per partition ("shard") to scan |
| `parallel_database_query_shard_cache` | cached map output per `(md5sum, partition)` for full-scan shards |

Flow of a request:

1. **Plan** — `parallel_database_query_request()` identifies the partition
   tables in the time range, computes two md5s (the whole query, and the map
   query *without* its time range → the "tables" signature used for caching),
   and inserts one `parallel_database_query` row plus one
   `parallel_database_query_shard` row per partition. A partition fully covered
   by the time range is flagged `full_scan` (cacheable).
2. **Run** — `parallel_database_query_run()`:
   - `exec_background()` launches **`flowview_runner.php` as a new PHP CLI
     process** per request;
   - then **polls** `parallel_database_query` in a `while (usleep(5000))` loop
     until `status = complete`.
3. **Parent runner** — `parallel_database_parent_runner()` launches up to
   `flowview_parallel_threads` **child PHP processes** (one per shard, again via
   `exec_background`), polls the shard rows until all are `finished`, then runs
   the **reduce** query over the intermediary map table and writes `results`.
4. **Child runner** — `parallel_database_child_runner()` per shard: if
   `full_scan`, read the partition's signature (`MIN(start_time)`,
   `MAX(end_time)`, `MAX(sequence)`) and, while every flow lies inside the
   query's range, reuse a cache row whose signature still matches; else run the
   map query against the partition (optionally over a MaxScale read/write-split
   port, but on the primary when the result is cached) and cache the result
   with the signature read before the scan; insert the shard's rows into the
   intermediary table; mark `finished`.

**The caching insight** (which this service preserves): once a given map
signature has been run against a partition, its result is cached and
**that partition is never read again** for that signature — only the (small)
reduce runs.

**Where the latency comes from**

- **PHP process spawn** — one `flowview_runner.php` per request, then one more
  child PHP process per shard. Interpreter startup + `cli_check.php` bootstrap
  dominates small/cached queries.
- **Database polling** — the parent and the caller both busy-wait on table
  status with `usleep`, adding fixed latency even when the work is already done.
- **Process bookkeeping** — `register_process_start`/`unregister_process`,
  `processes` table rows, signal handling, per-shard `UPDATE`s.

For a cached query the *useful* work is a single reduce, but the fixed cost of
spawning processes and polling tables can be seconds.

## 2. What this service changes

- **No process spawning.** The map phase is a **goroutine worker pool** capped
  at `flowview_parallel_threads` (one shard per partition). No PHP CLI startup,
  no `processes` table churn.
- **No polling.** The caller makes one blocking HTTP call and gets the result
  when it is ready (bounded by `flowview_parallel_runlimit`).
- **Same cache, same semantics.** It reads/writes the existing
  `parallel_database_query_shard_cache` table with the **same key**
  `(md5sum, map_table, map_partition)` and the same checks as the PHP worker:
  a cached result is used, or written, only while the partition's flows all
  lie inside the query's range, and a cached result whose signature no longer
  matches the partition (flows added since, or cached before `max_sequence`
  was kept) is rebuilt.  A scan whose result is cached runs on the primary
  pool its signature was read from, not on MaxScale.  So it interoperates with
  the PHP path and a cold partition is still read only once.
- **One scan of a cold partition per service.** When reports miss the cache
  of the same partition together (same `md5sum`, table and partition), one
  request scans it and the others wait, then read the partition's signature,
  the range check and the cache again.  They scan only if the result is
  still missing or out of date: the scan failed or was cancelled, the cache
  write failed, or flows arrived meanwhile.  A waiting request gives its
  worker slot back and holds no database connection, a cancelled one leaves
  at once, and warm cache hits and other partitions are not held up.  This
  covers the requests of one service process only, not a second service or
  the PHP workers.  The PHP worker's lock is a task in Cacti's `processes`
  registry: `register_process_start()` admits holders under a lock of its
  own in PHP and signals a local holder that outlives its timeout by its pid,
  which for the service is the whole process.  So the service does not take
  it, and a PHP worker and the service may still scan the same partition at
  the same time; each stages correct rows and the cache keeps one result.
- **Same SQL time zone.** The PHP planner writes the query's time range in the
  SQL time zone Cacti gives its sessions, the main poller's timezone when it
  has one.  The service reads that at startup and sets it on every database
  session, so a range means the same here as in PHP.  Each pool, Cacti,
  FlowView and MaxScale, uses it only once its own server shows it knows the
  zone; otherwise a warning is logged and that pool keeps the server's, as
  Cacti carries on without it.  Load the time zone tables on every server,
  each MaxScale backend included.  A missing grant on `cacti.poller` is
  logged as well.
- **Same reduce, same output.** The reduce runs in SQL over a temporary table
  built from the shard output (mirroring the PHP intermediary map table), so the
  returned rows match the PHP `results` exactly, in column order.
- **Thread count & MaxScale honoured.** `flowview_parallel_threads` bounds the
  pool; when `flowview_use_maxscale` is on, map (read) queries are routed through
  the MaxScale read/write-split port so shards round-robin across backends.
- **Maintenance off the critical path.** A scheduler goroutine expires queries
  past their `time_to_live`, drops cache rows for partitions that have been rolled
  off, and expires the short lived live-partition results; cached results of a
  cold partition are kept until the partition is dropped, the work PHP does
  inline today.

### Map-reduce reduction (unchanged contract)

```
request ──► plan shards (one per partition)
            │
            ├─ shard full_scan & cached?  ── yes ─► reuse cached map output
            │                              no  ─► run map query, cache it
            │   (N shards run concurrently, capped at `threads`)
            ▼
       stage all shard rows in a TEMPORARY table
            ▼
       run the reduce query ──► results (same shape as PHP `results`)
```

## 3. Compilation & install

Requires the Go toolchain (1.21+). On the Cacti host:

```sh
# 1. Compile
cd plugins/flowview/service/flowview-query
go build -o flowview-query .

# 2. Verify it runs with no database (in-memory map-reduce + HTTP bind + health)
./flowview-query -selftest

# 3. Install the binary, config and service unit
sudo install -m 0755 flowview-query /usr/local/bin/flowview-query
sudo install -d -o root -g flowview -m 0750 /etc/flowview
sudo install -m 0640 config.sample.json /etc/flowview/flowview-query.json
sudoedit /etc/flowview/flowview-query.json          # fill in DB host/user/password (see §4)
sudo install -m 0644 flowview-query.service /etc/systemd/system/
```

Cross-compiling from a build host (no Go needed on the Cacti server):

```sh
GOOS=linux GOARCH=amd64 CGO_ENABLED=0 go build -o flowview-query .
# copy the static binary to the Cacti host and continue from step 3 above
```

Then create the service user and start it (see §5).

## 4. Database credentials

The service needs two logical databases (which may be the same server):

- **Cacti control DB** — reads the `settings` table for the live tuning values
  (`flowview_parallel_threads`, `flowview_parallel_runlimit`,
  `flowview_parallel_time_to_live`, `flowview_use_maxscale`).
- **FlowView data DB** — the flow partition tables and the `parallel_*` tables.
  When FlowView shares the Cacti database (`"use_cacti_db": true`, the default),
  this is the same connection.

Create a dedicated, least-privilege user. The service only needs: read the flow
partitions, read/write the three `parallel_*` tables, create/drop its own
`TEMPORARY`/intermediary tables, and read `settings` + `information_schema`.

```sql
-- Dedicated service account (adjust host/password/schemas to your deployment)
CREATE USER 'flowview_svc'@'127.0.0.1' IDENTIFIED BY 'STRONG_PASSWORD';

-- Live tuning values from Cacti, and the poller time zone Cacti gives its
-- database sessions, which the service sets on its own so the reports' time
-- ranges mean the same as in PHP
GRANT SELECT ON cacti.settings TO 'flowview_svc'@'127.0.0.1';
GRANT SELECT ON cacti.poller TO 'flowview_svc'@'127.0.0.1';

-- Flow data + the parallel query tables (read flows, read/write parallel_*,
-- create/drop the intermediary + temporary reduce tables).
GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, DROP, CREATE TEMPORARY TABLES
      ON flowview.* TO 'flowview_svc'@'127.0.0.1';

FLUSH PRIVILEGES;
```

If FlowView shares the Cacti schema, grant the data privileges on `cacti.*`
instead of `flowview.*` and set `"use_cacti_db": true`.

If you enable MaxScale, point the service at the **read/write-split listener**
(e.g. port 3307/3308 from `maxscale/maxscale.cnf`) and ensure the service user
exists on all backend servers.

Store the credentials in the config file and keep it `root:flowview 0640`:

```sh
sudo install -d -o root -g flowview -m 0750 /etc/flowview
sudo install -m 0640 config.sample.json /etc/flowview/flowview-query.json
sudoedit /etc/flowview/flowview-query.json   # fill in host/user/password/database
```

Credentials may also be supplied/overridden by environment variables
(useful with systemd `EnvironmentFile=` or a secrets manager):
`CACTI_DB_HOST/PORT/USER/PASS/NAME` and `FLOWVIEW_DB_HOST/PORT/USER/PASS/NAME`.

## 5. Run

```sh
sudo useradd --system --no-create-home --shell /usr/sbin/nologin flowview
sudo install -m 0644 flowview-query.service /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now flowview-query
journalctl -u flowview-query -f
```

On start the service logs the bound address and writes it to `port_file`
(default `/var/run/flowview/flowview-query.port`) so the PHP side can discover
it. The service listens on the same port each time: `listen_port` in the
config file (default `8699` when unset or `0`), or the `FLOWVIEW_QUERY_PORT`
environment variable, which overrides the config file and can be set in the
systemd unit with `Environment=FLOWVIEW_QUERY_PORT=<port>`. If another
process already holds the port, the service logs the error and exits.

It re-reads the FlowView settings from Cacti every `settings_refresh` (60s by
default). `sudo systemctl reload flowview-query` (a SIGHUP) re-reads them at
once; a change to the config file needs `systemctl restart`.

## 6. PHP integration

Integration is **selectable from the FlowView settings page** — no code change
is required to switch:

> **Console → Configuration → Settings → FlowView → Parallel Queries →
> Parallel Query Backend**
>
> - **Legacy PHP Runner** (default) — forks `flowview_runner.php` per query/shard.
> - **FlowView Query Service** — dispatches to this service over localhost.

When the service backend is selected, the parent runner (`flowview_runner.php`)
delegates the whole query to the service via `POST /run` **instead of forking a
PHP worker per shard**. `parallel_database_query_run()` is unchanged: it still
launches `flowview_runner.php`, which now returns as soon as the service has
read the query's shard rows (`parallel_database_query` +
`parallel_database_query_shard`), run the same cache-aware, thread-capped
map-reduce, and written `results` + `status = 'complete'` back. If the service
cannot be reached, the parent runner resets the query to a clean pending state
(`flowview_parallel_reset_query()` — truncates any partially-staged map rows,
returns all shards to `pending`, zeroes the finished/cached counters) and then
falls back to the legacy in-PHP `parallel_database_parent_runner()`, so a
half-finished service attempt never hangs or duplicates data.

Endpoint discovery: set **Query Service URL** explicitly (e.g.
`http://127.0.0.1:8699`), or leave it blank and set **Query Service Port File**
to the path the service writes its bound address to (default
`/var/run/flowview/flowview-query.port`).

Request body (`POST /run`):

```json
{ "query_ids": [ 1337, 1338 ] }
```

Response:

```json
{ "completed": [1337, 1338], "stats": { "1337": { "threads": 4, "shards": 4, "cached": 3 } } }
```

Because the service shares the `parallel_database_query_shard_cache` table with
the legacy path, a partition cached by one backend is reused by the other.

## 7. Endpoints

| Method & path | Auth | Purpose |
| ------------- | ---- | ------- |
| `POST /run` | token | Run the given `{"query_ids":[...]}` to completion; returns per-query stats. |
| `GET  /health` | none | Liveness + DB ping + current thread setting + wait metrics. |
| `POST /maintenance` | token | Run one scheduler pass now (expiry/cleanup). |
| `POST /cache/invalidate?md5sum=<sig>` | token | Drop cached shards for a deleted query/filter signature. |

All state-changing endpoints require `POST`; a `GET` to them returns
`405 Method Not Allowed`. When an auth token is configured (see §9) they also
require a matching `Authorization: Bearer <token>` header and otherwise return
`401 Unauthorized`. `/health` is always open (and never touches state) so it can
be used as a liveness probe.

Besides `status` and `threads`, `/health` returns a `metrics` object that
shows where reports wait, to help decide on `flowview_parallel_threads`.  The
counts run from the service's start:

- `shards`: `active` shards, the current `limit`, shards `waiting` for a
  worker slot now, and `waits`, the time each shard that had to wait for a
  slot waited.
- `requests`: the duration of each `/run` request; `cancelled` counts those
  that ended because the client went away or the run limit passed.
- `cache_hits` and `map_scans`: shards served from the shard cache, and
  shards that read their partition, counted when the map query succeeds.
- `pools`: for each distinct database pool (`flowview`; `cacti` when it is a
  separate pool; `maxscale` when configured), the `max_open`, `open`, `in_use`
  and `idle` connections, and `wait_count` and `wait_seconds`, the waits for a
  free connection.

Timings are an aggregate `count`, `sum_seconds` and `counts` per bucket, where
`counts[i]` is the number at most `bounds_seconds[i]` and above the bound
before it, and the last count is the number above the last bound.  No metric
carries a query id, SQL, address or partition name.  Many `waiting` shards and
slot waits with few connection waits mean the worker limit is the bottleneck;
growing `wait_count` with free slots means the database pool is.

## 8. Scheduler

A goroutine runs every `scheduler_interval` (and once at startup):

- expires `parallel_database_query` rows past `time_to_live` and drops their
  intermediary map tables;
- drops cache rows whose partition table no longer exists (rolled-off data);
- expires the short lived (60 second) live-partition results that the PHP
  workers store with `map_partition = 'live'`.  Cached results of a cold
  partition are never aged out, as the materialization of a filter is built
  from them.

Deleting a saved query or filter should call `POST /cache/invalidate` with that
signature so its cache does not linger until TTL.

## 9. Security & network exposure

The service is unauthenticated by default and is intended to listen on
**loopback only**:

- `listen_host` **must** resolve to a loopback address (`127.0.0.1`, `::1`,
  `localhost`). The service refuses to start on a routable address so it cannot
  be accidentally exposed without authentication.
- For any deployment where the loopback assumption does not hold (e.g. a shared
  host, or when you front the service with a reverse proxy on another
  interface), set a **shared secret**: `auth_token` in the config file (or the
  `FLOWVIEW_QUERY_TOKEN` environment variable) **and** the matching **FlowView →
  Parallel Queries → Query Service Token** setting. State-changing requests then
  require `Authorization: Bearer <token>`; Cacti sends it automatically.
- The **database/MaxScale connections may target separate hosts.** The systemd
  unit therefore does **not** apply `IPAddressAllow`/`IPAddressDeny` egress
  filters (those would block reaching a remote DB). Only the HTTP *listener* is
  loopback-bound. If your database is local and you want to additionally sandbox
  egress, you can add `IPAddressAllow=localhost` / `IPAddressDeny=any` to the
  unit yourself.

## Files

| File | Purpose |
| ---- | ------- |
| `main.go` | flags, config/DB wiring, listener, `-selftest` |
| `types.go` | request/response + ordered-row JSON |
| `config.go` | config load, DB pools, live Cacti settings |
| `query.go` | map-reduce engine, worker pool, shard cache, reduce |
| `scheduler.go` | background cache/partition maintenance |
| `server.go` | HTTP handlers |
| `demo.go` | in-memory self-test |
| `config.sample.json` | sample configuration |
| `flowview-query.service` | systemd unit |
