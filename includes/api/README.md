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
