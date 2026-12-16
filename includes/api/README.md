# FlowView internal PHP API v1

Use this entry point after bootstrapping Cacti and loading FlowView setup. The adapter supplies an authenticated Cacti user or service account. Never use caller-supplied request fields as the identity. Grant the account the NetFlow User realm and access to the requested device. The source can be `web`, `cli` or `poller`. A positive `poller_id` restricts the device and is required for poller calls.

```php
$file = $config['base_path'] . '/plugins/flowview/includes/api.php';

if (!api_plugin_is_enabled('flowview') || !is_file($file)) {
	return;
}

require_once $file;
$capabilities = flowview_api_capabilities();

if (!in_array('aggregation.topTalkers', $capabilities['operations'], true) || !flowview_connect(false, false)) {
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
- The window is in Unix seconds. The query includes flows ending at or after `since` and before `until` in the selected export partitions. Set the same time zone for the caller, collector and worker. The API uses the configured PDO connection and requires window functions (MariaDB or MySQL 8). It uses FlowView's partition naming rules and bypasses shared shard results. This runner uses PHP. Go execution remains separate.
- Rows sort by stored byte count descending and then packed IP address ascending. Bytes and packets are decimal strings. The sampling mode per talker is `known` with an interval, `unknown` or `mixed`. Counters are never scaled. A missing expected partition makes `complete` false and appears in `missing`. This checks partition presence, not the arrival of every flow.
- Pass a non-null `cursor` as the third argument with the same query. Live results can change between pages. Synchronous pagination stops at 10,000 rows and indicates `truncated` if more were available. `sync` in capabilities specifies 100 rows per page, one hour, three partitions and a five-second query deadline.
- Health reports local listener registration and process evidence separately from exporter activity (idle after five minutes) and Go service health. It probes the configured service only when enabled.

## Optional background worker

The queue needs a one-time database setup. Apply `includes/api/jobs.sql` to the FlowView database with an administrative account. Schedule `php plugins/flowview/cli/api_job.php` with the normal Cacti CLI environment. Each invocation removes expired jobs and handles at most one ready job. No worker is started by a web request. The synchronous interface works without this table or schedule.

```php
$query['since'] = $end - 86400;
$job = FlowJobApi::submit($context, $query);

// In a subsequent call by the same user
$status = FlowJobApi::getStatus($context, $job->id);
if ($status['status'] === 'complete') {
	$page = FlowJobApi::results($context, $job->id, 0, 50);
}
```

A job takes at most 24 hours of data, 25 partitions, 1,000 ranked rows and 60 seconds of query time. Page through the stored result using the returned cursor as the offset and a page size of 1–100. `truncated` indicates more groups than the submitted limit. Jobs expire an hour after submission. Keep the worker scheduled for cleanup. Remove the schedule and retire the table when decommissioning this optional queue.

The worker rechecks the pinned stream and permissions. A lost worker's 90-second lease can be reclaimed. A transient failure can retry once. `cancel($context, $id)` prevents publication of running work and cancels queued work. A running statement can finish before its deadline. States are `queued`, `running`, `complete`, `failed` and `cancelled`.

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
$id = FlowFilterApi::create($context, $scope, 'Web traffic', $fields);
$saved = FlowFilterApi::get($context, $scope, $id);
$query['filter_id'] = $id;
$series = FlowAggregationApi::timeSeries($context, $query, 60);
$pairs = FlowConversationApi::group($context, $query);
$comparison = FlowBaselineApi::compare($context, $query, 3);
```

`FlowFilterApi::validate($fields)` normalizes values. To replace a definition pass the context, scope, ID, revision, name and fields to `update`. Creating and editing require the Filter administration realm. Queries pin the listener and exporter. A changed filter invalidates the job with `STALE_FILTER`. Unsupported legacy expressions such as negative port selectors, NAT fields or TCP flags fail closed. Web adapters must enforce POST and the existing CSRF check before a write.

`timeSeries` buckets by elapsed seconds from the requested start, sorted by bucket and stored bytes. Each row reports decimal strings for bytes, packets and flows plus bits, packets and flows per second over the actual bucket length. An empty bucket has no row. `group` orders endpoint pairs by packed IP and port within each protocol, reporting `a_to_b` and `b_to_a` in bytes for flows in the selected direction. `compare` compares bytes with the preceding 1–12 equal windows. Missing partitions return `insufficient_coverage`.

## Other operations

- `FlowInterfaceApi::resolve($context, $scope, $localDataId)` resolves the interface index from Cacti's SNMP cache. Supply `if_index` in the scope when omitting the data source.
- `FlowApplicationApi::resolve($context, $scope, $appId)` returns the stored classification or `known=false`. `FlowGeoApi::lookup($context, $scope, $ip)` returns nullable network and country details.
- `FlowStorageApi::get($context, $query)` reports the planned tables, missing slots, retention and the caller's recent materialization and cache records.
- `FlowCollectorApi::observe($context, $scope, $previous)` compares consecutive observations for exporter and gap hooks. Retain its return value for the next poll. Filter edits and job completion emit their own hooks.
- `FlowCollectorApi::sample($context, $query, $metric)` produces a completed interval for `traffic_volume`, `conversations`, `new_conversations`, `exporter_silence` or `collection_gap`. A new conversation is an endpoint and port pair with its protocol absent from the immediately preceding equal interval. Missing partitions or more than 100 pairs in either required window yield null. Dimensions distinguish engines, structured filters and saved filter revisions. Register the same dimensions on the receiving metric. A consumer may submit the returned record to Thold. No Thold installation is required.
