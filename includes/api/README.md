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

Supply a positive integer `user_id` and `source` of `web`, `cli` or `poller`. An optional positive integer `poller_id` restricts the lookup to that poller. Poller calls require it. The source never grants permissions. The lookup checks the Threshold Status realm and the graph for the explicit user. A snapshot includes graph ID, enabled and template flags, last reading, last change, definition, counters and any required time-window history. Every stored lookup checks the active user. Pollers and CLI tools must use real authorized accounts. Extra context keys, sentinel IDs and bypass flags are rejected.

An invalid input throws `InvalidArgumentException` with message `INVALID_ARGUMENT`. Lookup failures throw `RuntimeException` with one of these messages.

| Message | Meaning |
| --- | --- |
| `FORBIDDEN` | Missing required realm, disabled account or provider, or Cacti authentication disabled |
| `NOT_FOUND` | Missing threshold, hidden graph or different poller |
| `UNAVAILABLE` | A query, transaction or required dependency failed |
| `UNSUPPORTED_DEFINITION` | Unsupported type, missing time step or CDEF-adjusted threshold |
| `STALE_EVENT` | Episode changed, already acted on, or no longer active |
| `SAMPLE_CONFLICT` | A retained sample ID has another time or value |
| `EXPIRED` | A new sample is outside its binding’s acceptance window |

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

Set `suppressed` to true to suppress the trigger for that observation. Replay accepts up to 1,000 samples. Each result contains the timestamp, reason, effective limits, level (`normal`, `warning`, `alert`, `missing` or `recovery`) and next state. The direction `thold_alert` is 0 for normal, 1 for low and 2 for high. A level describes the reading even while a counter is below its trigger. `triggered` identifies an alert or warning counter trigger, `repeat` identifies a repeat trigger and `eased` identifies the separate alert-to-warning transition. Replay returns the decisions in order.

The caller selects eligible samples, including any scheduling and exemption rules. These operations never send notifications, alter acknowledgments, register providers or persist samples. The live poller still owns those operations for live thresholds.

## Live thresholds and events

All examples assume the capability check above. Check each additional operation against `$api['operations']` before use. IDs, times and limits are integers. Rows from database reads can contain numeric strings.

- `TholdThresholdApi::page($context, $filter)` uses `threshold.page`. Optional selectors are `device_id`, `graph_id` and `data_source_id`. The result contains `items` in ascending ID order and a nullable `next` cursor to pass as `after`. Page size defaults to 50. Set `limit` from 1 through 500. Empty pages have no next cursor. `find($context, $by, $id, $after = 0, $limit = 100)` returns rows for one selector named `device`, `graph` or `data_source`.
- `TholdStateApi::get($context, $id)` returns `value`, `last_evaluation`, `last_changed`, `active`, `duration` in seconds, `recovered`, `ack_required`, the current `episode` hash, its `event_id` and the evaluator's `state`. An inactive threshold has no episode. Use the state with the definition returned by `TholdThresholdApi::get`.
- `TholdEventApi::page($context, $filter)` accepts the same selectors and cursors plus `threshold_id`, inclusive `since` and `until` Unix seconds. Rows include log ID, time, status, reading, bound and description. Use `before` for descending order. `history($context, $id, $since, $until, $before = 0, $limit = 100)` and `byDevice` return descending rows for a threshold or device with an **exclusive** end second. Pass the last ID as the next `before` cursor.
- `TholdTemplateApi::preview($context, $id, $template = null)` requires template access. Supply the expected linked template ID to detect a different link. Check `template_id`, `controlled`, `differences` and any routing `overrides`. An unlinked threshold returns a null template ID. `TholdThresholdApi::validate($fields)` checks proposed Hi/Low bounds, trigger counts and repeat interval in memory. Continue making configuration changes, detachments and template synchronization through the existing forms.
- `TholdDependencyApi::describe($context, $id)` returns visible `parents`, `children` and advisory `suppressed` when a visible parent is active. More than 500 visible edges returns `UNAVAILABLE`. Callers decide whether to pass suppression to a preview. No edges are installed by default.

## Time and baseline calculations

Use the effective `definition` and `state` from a snapshot, then pass each decision’s complete state to the next call. A time-based definition uses `type` set to `time`, `step` in seconds, `window` and `warning_window` in steps, `time_hi`, `time_low`, optional `time_warning_hi` and `time_warning_low`, `trigger`, `warning_trigger` and `repeat_alert`. The window excludes its left endpoint. Initial history is bounded at 1,000 events. Repeat clocks and the current episode's alert flag survive window rollover. Start a proposed series with the normal state shown above.

For baseline evaluations, supply history in the same units and consolidation as the threshold. `TholdBaselineApi::calculate` accepts up to 10,000 ordered Unix-second keys with finite values, null or `U`. The end is exclusive. It returns a known count, reason and a reference containing MIN, MAX, AVG and LAST. If the caller also supplies percentage bounds `$down` and `$up`, use a list of timestamp/value pairs instead. That form returns `status`, count and, with sufficient history, the mean and percentage bounds. The last reading at each distinct timestamp wins in that form.

```php
$summary = TholdBaselineApi::calculate($context, [10 => -10, 20 => 0, 30 => 'U'], 0, 50, 2);
$sample = ['timestamp' => 55, 'value' => 0, 'reference' => $summary['reference']];
$definition = ['type' => 'baseline', 'bl_type' => 4, 'bl_cf' => 'AVG',
    'bl_pct_down' => 10, 'bl_pct_up' => 20, 'trigger' => 1, 'repeat_alert' => 0];
$decision = TholdEvaluationApi::evaluate($context, $definition, $state, $sample);
```

Missing history returns a null reference. A known reading then yields `unavailable` with reason `insufficient_history` and preserves state. A missing reading remains missing. These functions neither fetch RRD data nor convert a missing sample to zero.

## Acknowledgments and notification history

Use an authorized actor with the threshold management realm. A web adapter performs Cacti’s normal POST and CSRF checks. Pass a nonblank reason of at most 160 bytes. Suspension and resumption require auto-reset. Do not wrap these writes or metric operations in another transaction.

```php
$current = TholdStateApi::get($context, 127);
if ($current['active'] && $current['ack_required']) {
    $auditId = TholdAcknowledgmentApi::change(
        $context, 127, $current['episode'], 'acknowledge', 'Investigating'
    );
}
```

`change` accepts `acknowledge`, `suspend` or `resume`. `apply($context, $id, $event, $reason, $action = 'acknowledge')` accepts an expected event ID or episode hash and returns an audit record with actor, action, threshold, breach, event ID and timestamp. Re-read on `STALE_EVENT`. The API emits `thold_threshold_acknowledged` after commit.

The notification queue realm is required for all queue inspection. `TholdNotificationApi::counts($context)` returns collector-scoped counts of pending, claimed, retrying, failed and completed rows. `get($context, $id)` reports routing, counts, total attempts and earliest retry for one visible threshold. `attempts($context, $id)` returns routing IDs and the most recent 100 attempt records. No inspection claims work or returns message contents. To publish recently observed terminal failures, pass the last returned list of failure IDs to `publishFailures($context, $id, $previous)`. This opt-in observer emits `thold_notification_failed` keyed by queue ID. Subscribers should deduplicate IDs if the observer restarts.

## Optional plugin metrics

See [metric configuration and delivery](metrics.md) for server-side grants, provider examples, storage, limits and recovery. The regular poller needs no provider, service account or separate scheduled job for RRD thresholds. Existing RRD action hooks remain unchanged.
