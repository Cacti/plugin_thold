# Optional provider metrics in Thold v1

A Cacti adapter can pass completed measurements from another plugin to Thold. The provider owns collection and retries. Thold persists receipts, evaluates due measurements and hands off notification delivery to its existing queue. Regular RRD polling requires no metric configuration.

## Install and grant access

Use normal plugin installation or upgrade to create the four tables declared in `schema.php`. Both the database and the notification queue must use the local Cacti connection and InnoDB. No additional SQL script, Composer package or queue service is required. Operators who tried an unpublished manual schema should keep it separate and export any test data before upgrading. There is no automatic import from experimental tables.

An administrator provisions at most 32 bindings in the trusted Cacti configuration shared by the provider and its owning poller. Use a dedicated enabled service account per provider. Grant Threshold Status, access to the device and any specified graph, and notification list access when registering a routed metric. The optional collector ID must match the device. The plugin must be enabled. The account also needs permission to read the source plugin. No submitted record can select its own recipients or substitute a different definition.

The example assumes account 25, device 42 on collector 3 and an existing notification list 8. Replace them with the site's authorized IDs. An omitted graph uses the device alone. Set the list ID to zero for event-only processing.

```php
$config['thold_metric_bindings'][7] = [
    'enabled' => true, 'user_id' => 25, 'provider' => 'syslog',
    'device_id' => 42, 'metric' => 'critical_messages_per_minute',
    'units' => 'messages', 'interval' => 60, 'revision' => 1,
    'notification_list_id' => 8,
    'definition' => ['thold_hi' => 90, 'trigger' => 2, 'warning_trigger' => 2, 'repeat_alert' => 3]
];
```

Bindings support effective Hi/Low definitions. Provider history for live time-based and baseline evaluation is unavailable. Use the pure API with an explicit reference when previewing a baseline. The provider and metric are lower-case identifiers starting with a letter, followed by letters, digits or underscores, up to 64 bytes. Units are a nonempty string up to 64 bytes. Use a positive interval in seconds and a positive revision. Optional `dimensions` contain up to 16 string keys of at most 64 bytes with integer or string values of at most 128 bytes. Key order is immaterial. Value types matter.

## Submit from a plugin

After Cacti setup, follow [API discovery](README.md) and require the `samples.register` and `samples.submit` operations. Also check the source plugin before including its API. The adapter derives the account and collector from trusted configuration.

```php
$context = ['source' => 'poller', 'user_id' => 25, 'poller_id' => 3];
$source = $config['base_path'] . '/plugins/syslog/includes/api.php';
if (!api_plugin_is_enabled('syslog') || !is_file($source)) {
    return;
}
require_once $source;
if (!in_array('collector.sample', syslog_api_capabilities()['operations'], true) || !syslog_connect()) {
    return;
}
$binding = TholdSampleApi::register($context, 7);
$minuteEnd = intdiv(time(), 60) * 60;
$record = SyslogCollectorApi::sample($context, 42, $minuteEnd);
$receipt = TholdSampleApi::submit($context, $record);
```

A second provider needs a separate principal and binding. For FlowView, provision the same exporter, listener, interface and direction as its selected stream. For example, `collection_gap` over 600 seconds has units `boolean` and can use `['exporter' => '192.0.2.1', 'listener_id' => 7, 'if_index' => 3, 'direction' => 'ingress']`. Use a bound appropriate to the measurement, such as `thold_hi` of zero. Include any extra engine, filter, revision and filter digest fields returned by the producer. After checking FlowView's `metrics.sample` capability, opening its connection via `flowview_connect(false, false)` and registering the binding, pass the record unchanged.

```php
$end = time() - 1;
$record = FlowCollectorApi::sample($context, [
    'device_id' => 42, 'if_index' => 3, 'direction' => 'ingress',
    'since' => $end - 600, 'until' => $end
], 'collection_gap');
$receipt = TholdSampleApi::submit($context, $record);
```

- `register($context, $metric, $definition = null, $listId = 0)` accepts the provisioned integer ID or the exact metadata array with optional expected limits and list. It returns the ID. Repeating registration preserves existing state.
- `get($context, $id)` returns binding ID, provider, revision, metadata, definition, state, last reading and timestamp. A changed definition, revision or metadata fails closed. Keep an existing binding immutable. Drain old work before retiring a binding. Changing the metric identity requires a new grant and registration.
- `submit($context, $sample)` accepts the producer's metadata or `provider` and `binding_id`, plus `timestamp` in UTC Unix seconds, a finite numeric `value` or null, and a stable `sample_id` of 1–128 ASCII letters, digits, periods, underscores, colons or hyphens. Values use floating-point precision. Null means unknown and preserves breach counters. A zero is a reading. `batch($context, $samples)` accepts 1–100 records for the same binding in one transaction and returns receipts in input order.
- A receipt contains the integer `receipt` and `status`. A successful first submission returns after commit with status `pending`. An identical retry returns the same ID and current status. A conflicting retry raises `SAMPLE_CONFLICT` and rolls back the whole batch. A new key older than 24 hours or more than one interval ahead raises `EXPIRED`. Lookups of retained matching receipts precede age checks.
- The owning poller processes due work through `thold_poller_bottom`. A trusted CLI or poller can call `process($context, $key, $limit = 100)` for one binding, or `drain($context)` for all its authorized configured bindings, oldest first. A failed binding remains pending and returns an error token without blocking later bindings. CLI processing returns committed transition records including event, binding, receipt, device, graph, timestamp, reason, level and repeat status. The transition is `breached` or `recovered`. No transitions yields an empty list.
- Processing takes up to 100 due records per binding, ordered by time and receipt ID. Any time at or behind the committed cursor becomes `late` and leaves the state unchanged. An unknown reading becomes `missing` and advances the cursor. Other processed readings become `done`. Disabling the grant, account or provider pauses work. Preserve the grant for outstanding retries and restore it unchanged to resume.

## Storage and recovery

| Table | Identity and retained data |
| --- | --- |
| `plugin_thold_metric_binding` | Separate binding ID and unique provider plus identity digest of device, graph, metric and sorted dimensions. Holds the authorized owner, metadata, immutable definition, revision, state and cursor. No synthetic RRD rows. |
| `plugin_thold_metric_sample` | Unique binary provider, binding and sample ID. SHA-256 covers event time and normalized value. UTC receipt and completion times are separate. The pending payload snapshots the validated definition and value, capped at 8 KiB. |
| `plugin_thold_metric_event` | One event per triggering receipt, with resulting state, reason, revision and optional queue ID. |
| `plugin_thold_api_dependencies` | Unique parent and child pairs for advisory, permission-filtered dependency reads. No configuration write endpoint. |

First registrations serialize on the service account. Submissions and workers lock the binding before opening a read snapshot. A single transaction updates the state, inserts the event and any `thold_mail` queue row, and completes the receipt. Existing queue workers handle actual delivery. An interrupted transaction rolls back and the next pass can retry. A disabled, empty or unavailable route leaves the binding pending. BCC-only lists are supported. The transaction covers queue insertion, not delivery by an external mail server.

After commit, Thold emits `thold_threshold_breached` or `thold_threshold_recovered` for provider transitions with stable event and receipt IDs. Subscriber callbacks are best effort. A failed callback cannot roll back the operation or cause a second queue insertion. Deduplicate using provider, binding and event ID. The existing RRD action hooks are unchanged.

Each pass or `prune($context, $key)` clears at most 500 completed payloads older than 24 hours and removes at most 500 events and 500 receipts. The latter follow `thold_log_storage` in days, with a 24-hour minimum and a 31-day fallback. Negative retention keeps receipts and events indefinitely. Undelivered queue entries protect their events. Referenced receipts and pending work are never deleted. Explicit pruning returns the deleted receipt count.

## Database verification

Against a **fresh disposable Cacti database only**, run `THOLD_API_DB_CHECK=1 php plugins/thold/tests/bin/metric-api-check.php` from the Cacti root. The CLI harness installs Thold, creates test users, two providers and a local queue fixture, and exercises competing registrations and submissions, interrupted processing, access changes, retention and repeated upgrades. It does not start a delivery worker. Discard the database afterward.
