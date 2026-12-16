# Thold PHP API v1

A Cacti plugin or command can read a Hi/Low threshold and try a sequence of readings without logging events or changing the live threshold. The same decision function drives the poller and the simulation.

After Cacti has bootstrapped, check the plugin and its capabilities. The caller must build the context from the authenticated account or a configured service account. Never take it from query parameters.

```php
$path = $config['base_path'] . '/plugins/thold/includes/api.php';

if (!api_plugin_is_enabled('thold') || !is_file($path)) {
    return;
}

require_once $path;
$api = thold_api_capabilities();

if ($api['version'] !== 1 || array_diff(['hilow.get', 'hilow.evaluate', 'hilow.replay'], $api['operations'])) {
    return;
}

$context = ['source' => 'cli', 'user_id' => $serviceAccountId];
$snapshot = TholdThresholdApi::get($context, 127);
$definition = $snapshot['definition'];
$state = $snapshot['state'];
$sample = ['timestamp' => 1744110000, 'value' => 95.4];

$decision = TholdEvaluationApi::evaluate($context, $definition, $state, $sample);
$history = TholdSimulationApi::replay($context, $definition, $state, [
    $sample,
    ['timestamp' => 1744110300, 'value' => 98.1],
    ['timestamp' => 1744110600, 'value' => 70.0]
]);
```

## Access and stored data

Supply a positive integer `user_id` and `source` of `web`, `cli` or `poller`. An optional positive integer `poller_id` restricts the lookup to that poller. Poller calls require it. The source never grants permissions. The lookup checks the Threshold Status realm and the graph for the explicit user. A snapshot includes graph ID, enabled and template flags, last reading, last change, definition and counters in one read.

An invalid input throws `InvalidArgumentException` with message `INVALID_ARGUMENT`. Lookup failures throw `RuntimeException` with one of these messages.

| Message | Meaning |
| --- | --- |
| `FORBIDDEN` | No viewer realm or Cacti authentication disabled |
| `NOT_FOUND` | Missing threshold, hidden graph or different poller |
| `UNAVAILABLE` | The threshold query failed |
| `UNSUPPORTED_DEFINITION` | Time, baseline or CDEF-adjusted threshold |

## In-memory inputs and results

Both evaluation and replay accept a full threshold snapshot as the definition and a state snapshot as the initial state. You can also pass the individual `definition` and `state` arrays. Replay carries the decision state forward after every sample.

For a proposed threshold or plugin metric, supply a definition and state directly. This needs no RRD or live threshold. Both calculations use only their arguments.

```php
$definition = [
    'thold_hi' => 90, 'thold_low' => 10,
    'thold_warning_hi' => 80, 'thold_warning_low' => 20,
    'trigger' => 2, 'warning_trigger' => 2, 'repeat_alert' => 3
];
$state = ['thold_alert' => 0, 'thold_fail_count' => 0, 'thold_warning_fail_count' => 0];
```

Limits and readings use the same units. Omitted, null and empty limits are unset. Zero is a valid bound. Supply nonnegative integer triggers, repeat interval and counters. A zero repeat interval disables repeats. Use Unix seconds in increasing order and one sample per timestamp. Null or `U` preserves the previous state. Set `maintenance` to true on a sample to use the poller's maintenance counter rules.

Each result contains the timestamp, effective limits, level (`normal`, `warning`, `alert`, `missing` or `recovery`) and next state. The direction `thold_alert` is 0 for normal, 1 for low and 2 for high. A level describes the reading even while a counter is below its trigger. `triggered` identifies an alert or warning counter trigger, `repeat` identifies a repeat trigger and `eased` identifies the separate alert-to-warning transition. Replay returns the decisions in order.

The caller selects eligible samples, including any scheduling and exemption rules. These operations never send notifications, alter acknowledgments, register providers or persist samples. The live poller still owns those operations for live thresholds.

## Live thresholds

Use `TholdThresholdApi::find($context, $by, $id, $after, $limit)` with `device`, `graph` or `data_source`. Rows include template and graph IDs. Pass the last returned ID as `$after`. `TholdStateApi::get($context, $id)` returns the reading, evaluation and change times, duration in seconds, acknowledgment, recovery state and current episode. Pass the snapshot and its `state` to the evaluator. Stored CDEF and time-series transformations still require their live inputs.

`TholdEventApi::history` and `byDevice` accept context, threshold or device ID, Unix start and exclusive end, an optional ID to page before and a maximum of 500 rows. `TholdAcknowledgmentApi::change($context, $id, $episode, $action, $reason)` accepts `acknowledge`, `suspend` or `resume`. Read a fresh episode before acting. A stale change fails with `STALE_EVENT`. The log records the actor and reason. The latter two operations require auto-reset.

Threshold administration requires the configuration realm and graph access. Web adapters must perform the usual POST and CSRF checks. `validate($fields)` checks Hi/Low values, warning limits, triggers and repeat interval. Use `create($context, $graphId, $dataTemplateRrdId, $name, $fields)`, `update($context, $id, $fields)` or `setEnabled($context, $id, $enabled)` on TholdThresholdApi. The last method controls the per-threshold switch. A template-managed definition raises `LOCKED_DEFINITION`.

`TholdTemplateApi::preview($context, $id, $templateId)` compares the seven editable Hi/Low fields. `apply($context, $templateId, $ids)` syncs those fields on linked instances. It keeps local overrides and leaves contact lists, commands and other template fields to normal template synchronization. `TholdDependencyApi::describe($context, $id)` explains active parent edges in the optional dependency table. This is advisory. It does not change live poller suppression.

## History and notifications

- `TholdBaselineApi::calculate($context, $samples, $since, $until, $minimum, $down, $up)` computes percentage bounds around the arithmetic mean of distinct timestamps. The result includes `insufficient_history` if too few usable readings fall in the half-open window.
- For a rolling window, supply `mode=time`, `step` in seconds, `time_hi`, `time_low`, optional `time_warning_hi` and `time_warning_low`, the two `time_fail_length` and `time_warning_fail_length` values in steps, the corresponding `time_fail_trigger` and `time_warning_fail_trigger` counts, and `repeat_alert`. Replay from an empty state or the previous decision state. Live classification and repeat timing are reused. Pass chronological samples.
- `TholdNotificationApi::counts($context)` reads mutually exclusive pending, claimed, retrying, failed and completed counts under the queue realm. `attempts($context, $id)` reports routing and the last 100 queue records. Pass the returned IDs from `publishFailures($context, $id, $previousFailedIds)` into the next observation to publish newly observed terminal failures only. These reads never claim queue rows.

## Optional plugin metrics

Review and apply `includes/api/storage.sql` to the Cacti database before enabling this integration. The new tables have no RRD or fake data-source rows. Use a configured service account authorized for the device, threshold configuration and any optional graph and notification list. Registration binds that account to the metric and its dimensions. Use that same account for delivery and processing.

```php
$metric = ['provider' => 'syslog', 'metric' => 'critical_messages_per_minute',
	'device_id' => 42, 'interval' => 60, 'units' => 'messages'];
$key = TholdSampleApi::register($context, $metric, $definition, $notificationListId);

// A completed interval, retried with the same sample ID
$receipt = TholdSampleApi::submit($context, $metric + [
	'value' => 157, 'timestamp' => $minuteEnd, 'sample_id' => 'critical:' . $minuteEnd
]);

// From a trusted CLI or poller adapter on the next pass
$events = TholdSampleApi::drain($context);
TholdSampleApi::prune($context, $key);
```

Register once. A missing value is null. `batch` takes at most 500 records atomically. Submit timestamps in Unix seconds within the last day. A duplicate returns its receipt. Conflicting reuse raises `SAMPLE_CONFLICT`. The adapter must schedule `drain` and cleanup. Each drain selects at most 20 bindings. `process($context, $key, $limit)` consumes up to 500 samples in event order for one binding. An older or equal timestamp becomes late and cannot rewind the state. Completed receipts are eligible for pruning after two days, 500 at a time. Pending records survive cleanup.

Metric transitions and optional notification queue entries commit together. Hooks run after commit and subscribers can deduplicate by event ID. A crash between commit and hook dispatch can lose that callback. The stored transition remains available. Existing RRD processing and notification delivery continue independently.
