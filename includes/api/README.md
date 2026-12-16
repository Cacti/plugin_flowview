# FlowView internal PHP API v1

Use this entry point after bootstrapping Cacti and loading FlowView setup. The adapter supplies an authenticated Cacti user or service account. Never use caller-supplied request fields as the identity. Grant the account the NetFlow User realm and access to the requested device. The source can be `web`, `cli` or `poller`. A positive `poller_id` restricts the device and is required for poller calls.

```php
$file = $config['base_path'] . '/plugins/flowview/includes/api.php';

if (!api_plugin_is_enabled('flowview') || !is_file($file)) {
	return;
}

require_once $file;
$capabilities = flowview_api_capabilities();

if ($capabilities['version'] !== 1 ||
	array_diff(['query.plan', 'aggregation.topTalkers', 'collector.health'], $capabilities['operations']) ||
	!flowview_connect(false, false)) {
	return;
}

$context = ['user_id' => $userId, 'source' => 'cli'];
$end = time();
$query = [
	'device_id' => 42, 'if_index' => 3, 'direction' => 'ingress',
	'since' => $end - 900, 'until' => $end, 'group_by' => 'source_ip',
	'order_by' => 'bytes', 'limit' => 10
];

$plan = FlowQueryApi::plan($context, $query);
$page = FlowAggregationApi::topTalkers($context, $query);
$health = FlowCollectorApi::getHealth($context, ['device_id' => 42]);
```

## Selection and results

- Select one explicit Cacti device mapping from the stream list. Supply `listener_id` and/or `exporter` (IP address) to resolve multiple streams. The device's interface index matches `src_if` for ingress or `dst_if` for egress. Choose `source_ip` or `destination_ip` independently. Different recorded engine IDs require an explicit `engine_id`. Only use this version when the stored listener, exporter, engine and index distinguish the interface. Raw records do not reliably identify separate routing contexts.
- The window is in Unix seconds. The query includes flows ending at or after `since` and before `until` in the selected export partitions. Set the same time zone for the caller, collector and worker. The API uses the configured PDO connection and requires window functions (MariaDB or MySQL 8). It uses FlowView's partition naming rules and bypasses shared shard results. The catalogue lookup checks only the daily and hourly names overlapping the window, including mixed deployments. A slot is missing if neither cadence covers it. All matching tables contribute. Avoid storing duplicate flows in overlapping partitions.
- Rows sort by stored byte count descending and then packed IP address ascending. Bytes and packets are decimal strings. The sampling mode per talker is `known` with an interval, `unknown` or `mixed`. Counters are never scaled. A missing expected partition makes `complete` false and appears in `missing`. This checks partition presence, not the arrival of every flow.
- Pass a non-null `cursor` as the third argument with the same query. Live results can change between pages. Synchronous pagination stops at 10,000 rows and indicates `truncated` if more were available. `sync` in capabilities specifies 100 rows per page, one hour, three partitions and a five-second query deadline.
- Health reports local listener registration and process evidence separately from exporter activity (idle after five minutes) and Go service health. It probes the configured service only when enabled.

## PHP and Go execution

The configured parallel backend selects the runner. Both use one bounded aggregate over the permitted partitions. They rank across the full window before applying the limit. No user SQL, web request, table list or service endpoint is accepted from the caller. Source IP reports now break equal byte totals by packed address before applying the row limit. To reproduce the viewer's Source IP report with its End Time filter, pass `'inclusive_end' => true`. This selects the viewer's date predicate and includes a flow ending exactly at `until`. The default excludes it. This option is only valid for Source IP reports without a bucket interval. Series and measurements always exclude the upper bound so adjacent windows never count the same record twice.

For service mode, deploy the matching FlowView Query Service binary first. PHP saves a private plan in the existing parallel query table and sends its ID to the configured service. The encoded plan has a 65,535-byte limit (`service_plan_bytes`). The Go service uses its existing worker limit, executes the parameterized query and returns the result through the database. It never uses a shared cache entry for these reads. PHP deletes the plan after the attempt. Abandoned plans expire after 120 seconds.

A timeout raises `TIMEOUT`. A service failure or malformed response raises `UNAVAILABLE`. The caller never receives an implicit job or a second execution on PHP. Use the PHP backend until the service is updated. Scheduled reports and interactive reports keep their existing backend and fallback policy.

## Optional background worker

The queue needs a one-time database setup. Apply `includes/api/jobs.sql` to the FlowView database with an administrative account. Schedule `php plugins/flowview/cli/api_job.php` with the normal Cacti CLI environment. Each invocation removes up to 100 expired jobs and handles at most one ready job. No worker is started by a web request. The synchronous interface works without this table or schedule.

```php
$long = ['since' => $end - 86400] + $query;
$job = FlowJobApi::submit($context, $long);

// In a subsequent call by the same user
$status = FlowJobApi::getStatus($context, $job->id);
if ($status['status'] === 'complete') {
	$page = FlowJobApi::results($context, $job->id, 0, 50);
}
```

A job takes at most 24 hours of data, 25 partitions, 1,000 ranked rows and 60 seconds of query time. Page through the stored result using the returned cursor as the offset and a page size of 1–100. `truncated` indicates more groups than the submitted limit. Jobs expire an hour after submission. Keep the worker scheduled for cleanup. Remove the schedule and retire the table when decommissioning this optional queue.

The worker rechecks the pinned stream and permissions. A lost worker's 90-second lease can be reclaimed. A transient failure can retry once. `cancel($context, $id)` prevents publication of running work and cancels queued work. A running statement can finish before its deadline. States are `queued`, `running`, `complete`, `failed` and `cancelled`. Expired handles immediately return `NOT_FOUND` even before deletion. Submitting twice creates separate requests. Persist the handle and poll it to resume. Cancelling twice returns false on the second call.

Invalid fields raise `InvalidArgumentException('INVALID_ARGUMENT')`. Operational `RuntimeException` messages are `FORBIDDEN`, `NOT_FOUND` (also hidden or expired), `AMBIGUOUS_INTERFACE`, `UNAVAILABLE`, `NOT_READY`, `QUERY_TOO_LARGE` and `TIMEOUT`. Query failures never enqueue work implicitly.

## Filters, traffic and history

`FlowQueryApi::run($context, $query, $cursor)` accepts a `filters` map. Each key accepts one value or up to 32 alternatives. Different keys and a saved filter are combined with AND. Address fields accept IPv4, IPv6 or CIDR. Use integers for numeric fields. These fields also work as `group_by` values.

- `source_ip` and `destination_ip`
- `source_port`, `destination_port` and `protocol`
- `source_as`, `destination_as` and `application`
- `source_interface` and `destination_interface`

```php
$scope = ['device_id' => 42, 'listener_id' => 7, 'exporter' => '192.0.2.1'];
$fields = ['destination_port' => [80, 443], 'protocol' => 6];
$saved = FlowFilterApi::get($context, $scope, 2);
$query['filter_id'] = $saved['id'];
$query['filters'] = FlowFilterApi::validate($fields);
$series = FlowAggregationApi::timeSeries($context, $query, 60);
$pairs = FlowConversationApi::group($context, $query);
$comparison = FlowBaselineApi::compare($context, $query, 3);
```

`FlowFilterApi::validate($fields)` normalizes values. Use the Filter editor for configuration changes. The API only reads saved filters. The example assumes an enabled filter 2 visible on listener 7, device 42. Use the original short window from the first example. Queries pin the listener and exporter. A changed filter invalidates the job with `STALE_FILTER`. Unsupported legacy expressions such as negative port selectors, NAT fields or TCP flags raise `UNSUPPORTED_FILTER`. For a change observer, pass the previous revision or null to `FlowFilterApi::observe($context, $scope, 2, $previous)` and retain the returned revision. Ordinary reads do not fire a hook.

`timeSeries` buckets by elapsed seconds from the requested start, sorted by bucket and stored bytes. Each row reports decimal strings for bytes, packets and flows plus bits, packets and flows per second over the actual bucket length. An empty bucket has no row. `group` orders endpoint pairs by packed IP and port within each protocol, reporting `a_to_b` and `b_to_a` in bytes plus `a_to_b_packets` and `b_to_a_packets` in packets for flows in the selected direction. These are decimal strings. `compare` compares bytes with the preceding 1–12 equal windows. Missing partitions return `insufficient_coverage`.

## Other operations

- `FlowInterfaceApi::resolve($context, $scope, $localDataId)` resolves the interface index from Cacti's SNMP cache. Supply `if_index` in the scope when omitting the data source.
- `FlowApplicationApi::resolve($context, $scope, $appId)` returns the stored classification or `known=false`. `FlowGeoApi::lookup($context, $scope, $ip)` returns nullable network and country details.
- `FlowStorageApi::get($context, $query)` reports the planned tables, missing slots, retention and the caller's recent materialization and cache records.
- `FlowCollectorApi::observe($context, $scope, $previous)` compares consecutive observations for exporter and gap hooks. Retain its return value for the next poll. The observer publishes `flowview_exporter_offline`, `flowview_exporter_online` and `flowview_collection_gap`. Filter observations and completed jobs emit `flowview_filter_changed` and `flowview_query_completed`. Events contain `event_id`, `time`, the affected `id` and `user_id`. Deduplicate by event ID.
- `FlowCollectorApi::sample($context, $query, $metric)` produces a completed interval for `traffic_volume`, `conversations`, `new_conversations`, `exporter_silence` or `collection_gap`. A new conversation is an endpoint and port pair with its protocol absent from the immediately preceding equal interval. Missing partitions or more than 100 pairs in either required window yield null. Dimensions distinguish engines, structured filters and saved filter revisions. Register the same dimensions on the receiving metric. A consumer may submit the returned record to Thold. No Thold installation is required.

## Repeat the comparison

Install Cacti's locked development dependencies and put the plugin under `plugins/flowview`. Run these commands in that directory. Set `PHPIMAGE` to a Linux PHP CLI test image with Cacti's required extensions, PDO MySQL and cURL. The script uses Docker, Bash and OpenSSL on the host. It builds Go from the checkout and requires access to the configured Go module source. It starts an isolated database with no published ports and removes the containers and temporary files on exit.

```sh
../../include/vendor/bin/pest --configuration=phpunit.xml tests/Unit/InternalApiTest.php
FLOWVIEW_BENCHMARK=1 bash tests/Runner/run.sh mysql:8.4
FLOWVIEW_BENCHMARK=1 bash tests/Runner/run.sh mariadb:11.8
```

The Pest fixture calls the live report, PHP API and Go service using two test exporters, two hourly tables and an isolated permission fixture. It checks the end boundary before comparing the common window. Set `FLOWVIEW_BENCHMARK=1` to add 10,000 flows. Each path runs two warm-ups and eleven timed reads. The report includes median and nearest-rank p95 wall time, peak additional PHP memory and median database Questions excluding the two measurement reads. This measures one local client with warm data. It does not estimate concurrent throughput or Go process memory.
