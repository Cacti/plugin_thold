# Replaying readings through a Hi / Low threshold

Before you change a threshold's limits, you can see which alerts, warnings and
restorals the new ones would have sent. A replay runs past readings through the
same decision a poll makes. It sends nothing and stores nothing.

Use the command from a shell, and the PHP class from another plugin.

## Command

```sh
rrdtool fetch rra/12/345.rrd AVERAGE -s -1d | awk '/^[0-9]+:/ {print $1, $2}' > readings.txt
php plugins/thold/cli/replay_threshold.php --user-id=1 --threshold-id=7 --high=80 --trigger=3 --samples=readings.txt
```

The options that are given replace the threshold's own settings. Without
`--threshold-id` the command replays just the limits you give. Each output line
has the time, the value, the level, the alert and warning counts after it, and
the notification that would go out:

```
time	value	level	alert_count	warning_count	notification
1796000000	85	alert	1	0	-
1796000300	86	alert	2	0	-
1796000600	91	alert	3	0	alert
1796000900	42	normal	0	0	restoral
```

Run it with `--help` for every option. On an error it prints the reason to
standard error and exits with status 1.

A reading must be in the units of the threshold, after any CDEF, percentage or
RPN expression. Use the column of `rrdtool fetch` that belongs to the
threshold's data source, as `$2` does above for the first one.

## PHP class

```php
$file = $config['base_path'] . '/plugins/thold/includes/TholdThreshold.php';

if (!api_plugin_is_enabled('thold') || !is_file($file)) {
	return;
}

require_once $file;

$threshold = TholdThreshold::get($user_id, 7);

if ($threshold->error !== null) {
	// One of the codes below.
	return;
}

$replay = TholdThreshold::replay(['thold_hi' => '80', 'trigger' => 3] + $threshold->settings, [
	['timestamp' => 1796000000, 'value' => 85],
	['timestamp' => 1796000300, 'value' => null],
	['timestamp' => 1796000600, 'value' => 91, 'maintenance' => true]
]);

foreach ($replay->steps as $step) {
	print $step['timestamp'] . ' ' . $step['level'] . ' ' . ($step['notification'] ?? '-') . PHP_EOL;
}
```

| Method | Returns |
| --- | --- |
| `TholdThreshold::get($user_id, $threshold_id)` | `TholdThresholdResult` with `settings`, `state` and `error` |
| `TholdThreshold::replay($settings, $samples, $state)` | `TholdReplayResult` with `steps`, `state` and `error` |

`get()` checks that the user may view thresholds and the threshold's graph. The
caller must make sure `$user_id` is the person asking. `replay()` uses only its
arguments, so it checks no permissions.

| Setting | Value |
| --- | --- |
| `thold_hi`, `thold_low`, `thold_warning_hi`, `thold_warning_low` | A number, or `''` when the limit is unset |
| `trigger`, `warning_trigger` | Breaches in a row before the notification. With 0 the first one is never sent |
| `repeat_alert` | Alert again whenever the breach count is a multiple of this, or 0 for never |
| `notify_restoral` | `false` when the threshold sends no restoral notification |

Pass up to 1,000 samples, oldest first. A `value` of `null` is a missing
reading, which a poll skips. If *Consider Unknown Data as Zero* is on, pass 0
instead. To go on from an earlier point, or from the threshold's present
counts, pass that result's `state` as `$state`.

Each step has the sample's `timestamp` and `value`, its `level` (`normal`,
`warning`, `alert` or `missing`), the `notification` due (`alert`, `warning`,
`alert_to_warning`, `restoral` or `null`), `repeat` (`true` for a re-alert) and
the `state` it leaves.

| Error | Meaning |
| --- | --- |
| `invalid_request` | An ID, setting, sample or state is not valid |
| `access_denied` | The user is missing, disabled or may not view thresholds, or Cacti authentication is off |
| `not_found` | The threshold does not exist or the user may not view its graph |
| `unsupported_threshold` | It is a Baseline or Time Based threshold, or a CDEF changes its limits |
| `read_failed` | The threshold could not be read; the Cacti log has the reason |

## What a replay leaves out

A replay says which notifications are due. Whether one reaches anybody also
depends on things a poll checks at that moment, such as the notification lists,
an acknowledged alert, the global notification switches and device status.
