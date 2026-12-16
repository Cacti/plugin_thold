<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

// Only run against a disposable Cacti schema. This check creates plugin and user fixtures.
if (PHP_SAPI !== 'cli' || getenv('THOLD_API_DB_CHECK') !== '1') {
	exit(2);
}

chdir(dirname(__DIR__, 4));
require_once './include/cli_check.php';
require_once './plugins/thold/setup.php';
require_once './plugins/thold/includes/api.php';

$checks = 0;
$check  = static function (bool $valid, string $case) use (&$checks): void {
	$checks++;

	if (!$valid) {
		throw new RuntimeException("Failed: $case");
	}
};

$reject = static function (callable $operation, string $token) use ($check): void {
	try {
		$operation();
	} catch (RuntimeException|InvalidArgumentException $e) {
		$check($token === $e->getMessage(), "expected $token, got " . $e->getMessage());

		return;
	}

	$check(false, "expected $token");
};

$fixture = json_decode(file_get_contents(__DIR__ . '/../Fixtures/api-callers.json'), true, 512, JSON_THROW_ON_ERROR);
$service = $fixture['valid']['service'];
$other   = $fixture['other_collector'];
$denied  = $fixture['denied'];
$second  = ['user_id' => 26, 'source' => 'poller', 'poller_id' => 3];

$grant = [
	'enabled'    => true, 'user_id' => 25, 'provider' => 'syslog', 'device_id' => 42, 'graph_id' => 41,
	'metric'     => 'critical_messages', 'units' => 'messages', 'interval' => 60, 'revision' => 1,
	'dimensions' => ['region' => 'west'], 'notification_list_id' => 12,
	'definition' => ['trigger' => 2, 'warning_trigger' => 2, 'repeat_alert' => 0, 'thold_hi' => 90]
];
$config['thold_metric_bindings'] = [
	7 => $grant,
	8 => ['user_id' => 26, 'provider' => 'flowview', 'notification_list_id' => 0] + $grant
];

// Simulate a worker disconnecting between staging a transition and commit.
// This child owns a fresh connection. Intentionally issue no rollback or commit.
if (($argv[1] ?? '') === 'interrupted') {
	$check(db_begin_transaction(), 'worker transaction');
	$check((int) db_fetch_cell('SELECT binding_id FROM plugin_thold_metric_binding WHERE binding_id = 7 FOR UPDATE') === 7, 'worker lock');
	$receipt = (int) db_fetch_cell("SELECT id FROM plugin_thold_metric_sample WHERE binding_id = 7 AND sample_id = 'two' FOR UPDATE");
	$check($receipt > 0, 'uncommitted candidate');
	$check(db_execute_prepared("UPDATE plugin_thold_metric_sample SET status = 'done' WHERE id = ?", [$receipt]), 'staged completion');
	$check(db_execute_prepared("INSERT INTO plugin_thold_metric_event
		(binding_id, receipt_id, event_time, revision, transition, reason, state)
		VALUES (7, ?, ?, 1, 'alert', 'breach_up', '{}')", [$receipt, time()]), 'staged event');
	$check(db_execute('UPDATE plugin_thold_metric_binding SET last_time = 99 WHERE binding_id = 7'), 'staged cursor');
	exit(27);
}

// Each contender bootstraps Cacti and owns a different database connection.
if (($argv[1] ?? '') === 'contender') {
	print "ready\n";

	if (trim((string) fgets(STDIN)) === 'register') {
		print TholdSampleApi::register($service, 7) . PHP_EOL;
	}
	$time    = (int) fgets(STDIN);
	$receipt = TholdSampleApi::submit($service, [
		'provider' => 'syslog', 'binding_id' => 7, 'sample_id' => 'concurrent', 'timestamp' => $time, 'value' => 15
	]);
	print $receipt['receipt'] . PHP_EOL;

	exit;
}

print PHP_VERSION . ' / ' . db_fetch_cell('SELECT VERSION()') . PHP_EOL;
$check(!db_table_exists('thold_data'), 'requires a fresh Cacti schema');
$check(plugin_thold_install() !== false, 'clean install');
$check(db_table_exists('plugin_thold_metric_sample'), 'plugin metric schema');
set_config_option('auth_method', '1');
set_config_option('graph_auth_method', '3');
set_config_option('thold_notification_queue', 'on');
set_config_option('thold_log_storage', '1');

$seed = static function (string $sql, array $values = []): void {
	if (!db_execute_prepared($sql, $values)) {
		throw new RuntimeException('Fixture failed at line ' . debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0]['line']);
	}
};
$seed("INSERT INTO plugin_config (directory, status, version) VALUES ('syslog', 1, '1'), ('flowview', 1, '1'), ('thold', 1, ?)", [plugin_thold_version()['version']]);
$seed("INSERT INTO host (id, description, hostname, poller_id) VALUES (42, 'Sample', 'device.test', 3)");
$seed('INSERT INTO graph_local (id, host_id) VALUES (41, 42), (43, 42)');
$seed("INSERT INTO graph_templates_graph (local_graph_id, title_cache) VALUES (41, 'Visible'), (43, 'Hidden')");
$seed("INSERT INTO user_auth (id, username, enabled, policy_graphs, policy_hosts) VALUES
	(25, 'metric-one', 'on', 2, 2), (26, 'metric-two', 'on', 2, 2), (44, 'denied', 'on', 2, 2)");
$seed('INSERT INTO user_auth_perms (user_id, type, item_id) VALUES (25, 1, 41), (26, 1, 41)');
$seed("INSERT INTO user_auth_realm (user_id, realm_id) SELECT 25, id + 100 FROM plugin_realms WHERE plugin='thold'");
$seed("INSERT INTO user_auth_realm (user_id, realm_id) SELECT 26, id + 100 FROM plugin_realms WHERE plugin='thold' AND file='thold_graph.php'");
$seed("INSERT INTO plugin_notification_lists (id, name, enabled, description, emails, bcc_emails)
	VALUES (12, 'Test', 'on', 'Local only', 'test@example.invalid', 'private@example.invalid')");
$seed("INSERT INTO thold_template (id, name, thold_hi, thold_fail_trigger, thold_warning_fail_trigger) VALUES (11, 'Reference', '92', 2, 2)");
$seed("INSERT INTO thold_data (id, name, host_id, local_graph_id, local_data_id, thold_hi, thold_fail_trigger, thold_warning_fail_trigger,
	thold_alert, thold_fail_count, acknowledgment, reset_ack, thold_template_id, template_enabled, lasttime, lastchanged)
	VALUES (127, 'Sample', 42, 41, 501, '90', 2, 2, 2, 2, 'on', 'on', 11, 'on', NOW(), NOW()),
	(128, 'Other', 42, 43, 502, '90', 2, 2, 2, 2, 'on', 'on', 0, '', NOW(), NOW()),
	(129, 'Second', 42, 41, 503, '90', 2, 2, 0, 0, '', '', 0, '', NOW(), NOW())");
$seed('INSERT INTO plugin_thold_log (id, time, host_id, local_graph_id, threshold_id, status, type)
	VALUES (301, 100, 42, 41, 127, 4, 0), (302, 200, 42, 41, 127, 2, 0), (303, 300, 42, 43, 128, 4, 0)');

$hooks = [];
/**
 * Capture real post-commit hook data, including identity.
 *
 * @param array $event Observed event.
 *
 * @return array Unmodified event.
 */
function thold_api_test_event(array $event): array {
	$GLOBALS['hooks'][] = $event;

	return $event;
}

foreach (['thold_threshold_breached', 'thold_threshold_recovered', 'thold_threshold_acknowledged'] as $name) {
	$seed("INSERT INTO plugin_hooks (name, hook, `function`, file, status) VALUES ('thold', ?, 'thold_api_test_event', 'setup.php', 1)", [$name]);
}

$check(thold_mcp_can_view(25) && !thold_mcp_can_view(44), 'limited realm');
$check(is_device_allowed(42, 25), 'allowed device');
$check(is_graph_allowed(41, 25), 'allowed graph');
$check(!is_graph_allowed(43, 25), 'hidden graph');
// Race two first registrations before testing concurrent submissions.
$workers = [];

for ($i = 0; $i < 2; $i++) {
	$process = proc_open([PHP_BINARY, __FILE__, 'contender'], [['pipe', 'r'], ['pipe', 'w'], STDERR], $pipes);
	$check(is_resource($process), 'start contender');
	$workers[] = [$process, $pipes];
	stream_set_timeout($pipes[1], 15);
	$check(trim((string) fgets($pipes[1])) === 'ready', 'contender ready');
}

foreach ($workers as [, $pipes]) {
	fwrite($pipes[0], "register\n");
}

foreach ($workers as [, $pipes]) {
	$check((int) fgets($pipes[1]) === 7, 'same binding for simultaneous registration');
}
$check(TholdSampleApi::register($service, 7) === 7, 'register');
$check(TholdSampleApi::register($second, 8) === 8, 'independent provider');
$check(TholdSampleApi::get($service, 7)['metadata']['metric'] === 'critical_messages', 'metric adapter');

$now     = time();
$first   = ['provider' => 'syslog', 'binding_id' => 7, 'sample_id' => 'one', 'timestamp' => $now - 100, 'value' => 99];
$breach  = ['sample_id' => 'two', 'timestamp' => $now - 90] + $first;
$missing = ['sample_id' => 'unknown', 'timestamp' => $now - 80, 'value' => null] + $first;
$batch   = [$breach, $first, $missing, $first];
$ids     = TholdSampleApi::batch($service, $batch);
$check($ids[1] === $ids[3] && $ids[0] !== $ids[1] && TholdSampleApi::submit($service, $first) === $ids[1], 'deduplicate and reorder');
$check(TholdSampleApi::submit($second, ['provider' => 'flowview', 'binding_id' => 8] + $first) !== $ids[1], 'independent identity');
$reject(fn () => TholdSampleApi::batch($service, [['sample_id' => 'rollback'] + $first, ['value' => 0] + $first]), 'SAMPLE_CONFLICT');
$check(!db_fetch_cell("SELECT id FROM plugin_thold_metric_sample WHERE sample_id = 'rollback'"), 'atomic conflict');

$interrupted = proc_open([PHP_BINARY, __FILE__, 'interrupted'], [STDIN, STDOUT, STDERR], $pipes);
$check(is_resource($interrupted) && proc_close($interrupted) === 27, 'interrupted worker reached the staged update');
$check(TholdSampleApi::submit($service, $breach)['status'] === 'pending'
	&& TholdSampleApi::get($service, 7)['timestamp']          === null
	&& !db_fetch_cell('SELECT COUNT(*) FROM plugin_thold_metric_event'), 'disconnect rolls back all staged writes');

$seed("UPDATE plugin_notification_lists SET enabled = '' WHERE id = 12");
$reject(fn () => TholdSampleApi::process($service, 7), 'UNAVAILABLE');
$check(!db_fetch_cell('SELECT COUNT(*) FROM plugin_thold_metric_event') && !$hooks && TholdSampleApi::get($service, 7)['timestamp'] === null, 'failed handoff rolls back');
$seed("UPDATE plugin_notification_lists SET enabled = 'on' WHERE id = 12");
$check(array_column(TholdSampleApi::process($service, 7), 'transition') === ['breached'], 'reclaim after interrupted handoff');
$live = TholdSampleApi::get($service, 7);
$check($live['state']['thold_fail_count'] === 2 && $live['lastread'] === null, 'missing preserves active breach');
$check(cacti_sizeof($hooks) === 1 && $hooks[0]['transition'] === 'alert' && $hooks[0]['receipt_id'] === $ids[0]['receipt'], 'one breach hook');
$check(array_column(TholdSampleApi::batch($service, $batch), 'receipt') === array_column($ids, 'receipt') && TholdSampleApi::process($service, 7) === [] && cacti_sizeof($hooks) === 1, 'no replay');
$check((int) db_fetch_cell('SELECT COUNT(*) FROM notification_queue') === 1, 'one delivery');

$late     = ['sample_id' => 'out-of-order', 'timestamp' => $now - 95, 'value' => 0] + $first;
$restored = ['sample_id' => 'ok', 'timestamp' => $now - 70, 'value' => 0] + $first;
TholdSampleApi::submit($service, $late);
$check(TholdSampleApi::process($service, 7) === [] && TholdSampleApi::get($service, 7) === $live, 'late does not rewind state');
$check(db_fetch_cell("SELECT status FROM plugin_thold_metric_sample WHERE sample_id = 'out-of-order'") === 'late', 'late marked');
$check(db_fetch_cell("SELECT status FROM plugin_thold_metric_sample WHERE sample_id = 'unknown'") === 'missing', 'missing marked');
TholdSampleApi::submit($service, $restored);
TholdSampleApi::poll(3);
$check(cacti_sizeof($hooks) === 2 && $hooks[1]['transition'] === 'recovery' && $hooks[0]['event_id'] !== $hooks[1]['event_id'], 'recovery once');
$check(TholdSampleApi::get($service, 7)['state']['thold_alert'] === 0, 'zero recovers');
$queue = db_fetch_assoc('SELECT q.id, q.topic, q.event_data, e.id AS event_id FROM notification_queue q
	INNER JOIN plugin_thold_metric_event e ON q.id = e.queue_id ORDER BY q.id');
$check(cacti_sizeof($queue) === 2 && $queue[0]['topic'] === 'thold_mail', 'transactional queue');

foreach ($queue as $mail) {
	$message = json_decode($mail['event_data'], true, 512, JSON_THROW_ON_ERROR);
	$check($message['metric_event_id'] === (int) $mail['event_id'] && $message['to'] === 'test@example.invalid'
		&& $message['bcc']                === 'private@example.invalid', 'queue identity and route');
}

$reject(fn () => TholdSampleApi::register($denied, 7), 'FORBIDDEN');
$reject(fn () => TholdSampleApi::submit($second, $first), 'FORBIDDEN');
$reject(fn () => TholdSampleApi::get($other, 7), 'NOT_FOUND');
$reject(fn () => TholdSampleApi::process($fixture['valid']['web'], 7), 'FORBIDDEN');
$reject(fn () => TholdSampleApi::submit($service, ['sample_id' => 'expired', 'timestamp' => $now - 86401] + $first), 'EXPIRED');
$reject(fn () => TholdSampleApi::batch($service, [$first, ['value' => 0] + $first]), 'SAMPLE_CONFLICT');
$reject(fn () => TholdSampleApi::batch($service, array_fill(0, 101, $first)), 'INVALID_ARGUMENT');
$reject(fn () => TholdSampleApi::submit($service, ['provider' => 'flowview'] + $first), 'INVALID_ARGUMENT');
$reject(fn () => TholdSampleApi::submit($service, ['value' => INF] + $first), 'INVALID_ARGUMENT');
$config['thold_metric_bindings'][7]['revision']++;
$reject(fn () => TholdSampleApi::submit($service, $first), 'UNAVAILABLE');
$config['thold_metric_bindings'][7]            = $grant;
$config['thold_metric_bindings'][7]['enabled'] = false;
$reject(fn () => TholdSampleApi::process($service, 7), 'FORBIDDEN');
$config['thold_metric_bindings'][7] = $grant;
$seed("UPDATE plugin_config SET status = 0 WHERE directory='syslog'");
$reject(fn () => TholdSampleApi::submit($service, $first), 'FORBIDDEN');
$seed("UPDATE plugin_config SET status = 1 WHERE directory='syslog'");

$reject(fn () => TholdThresholdApi::get($service, 128), 'NOT_FOUND');
$reject(fn () => TholdThresholdApi::get($other, 127), 'NOT_FOUND');
$reject(fn () => TholdThresholdApi::get($denied, 127), 'FORBIDDEN');
$page = TholdThresholdApi::page($service, ['limit' => 1, 'device_id' => 42]);
$check($page['next'] === 127 && cacti_sizeof($page['items']) === 1, 'first threshold page');
$page = TholdThresholdApi::page($service, ['after' => $page['next'], 'graph_id' => 41, 'data_source_id' => 503]);
$check($page['next'] === null && (int) $page['items'][0]['id'] === 129, 'second threshold page');
$check(!TholdThresholdApi::page($other)['items'] && !TholdThresholdApi::page($service, ['graph_id' => 43])['items'], 'hidden pages');
$logs = TholdEventApi::page($service, ['since' => 150, 'until' => 300, 'threshold_id' => 127]);
$check(cacti_sizeof($logs['items']) === 1 && (int) $logs['items'][0]['id'] === 302, 'history filters');
$seed('INSERT INTO plugin_thold_api_dependencies (parent_id, child_id) VALUES (127, 129), (128, 129)');
$edges = TholdDependencyApi::describe($service, 129);
$check($edges['suppressed'] && $edges['parents'] === [127], 'only visible parent participates');
$check(TholdDependencyApi::describe($service, 127)['children'] === [129], 'visible children');
$state = TholdStateApi::get($service, 127);
$check($state['active'] && $state['ack_required'] && $state['event_id'] === 302 && !$state['recovered'], 'live state');
$preview = TholdTemplateApi::preview($service, 127);
$check($preview['controlled'] && $preview['differences']['thold_hi']['template'] == 92, 'preview differences');
$check(TholdTemplateApi::preview($service, 129)['template_id'] === null, 'no template');
$reject(fn () => TholdAcknowledgmentApi::apply($service, 128, 303, 'hidden'), 'NOT_FOUND');
$reject(fn () => TholdAcknowledgmentApi::apply($second, 127, 302, 'viewer only'), 'FORBIDDEN');
$reject(fn () => TholdAcknowledgmentApi::apply($service, 127, 301, 'old'), 'STALE_EVENT');
$ack = TholdAcknowledgmentApi::apply($service, 127, 302, 'Investigating');
$check($ack['user_id'] === 25 && $ack['breach_id'] === 302 && $hooks[2] === $ack, 'acknowledgment hook');
$check(str_contains(db_fetch_cell_prepared('SELECT description FROM plugin_thold_log WHERE id = ?', [$ack['event_id']]), 'Investigating'), 'actor audit');
$reject(fn () => TholdAcknowledgmentApi::apply($service, 127, 302, 'retry'), 'STALE_EVENT');
TholdAcknowledgmentApi::apply($service, 127, 302, 'continue', 'resume');
$check(TholdStateApi::get($service, 127)['ack_required'], 'resumed');
TholdAcknowledgmentApi::apply($service, 127, 302, 'pause', 'suspend');
$check(!TholdStateApi::get($service, 127)['ack_required'], 'suspended');
$seed("INSERT INTO notification_queue (object_id, host_id, topic, event_processed, process_id, attempt_count, error_code) VALUES
	(127, 42, 'thold_mail', 0, 0, 0, 0), (127, 42, 'thold_mail', 0, 90, 2, 1),
	(127, 42, 'thold_cmd', 0, 0, 1, 1), (127, 42, 'thold_mail', 1, 0, 3, 1), (127, 42, 'thold_mail', 1, 0, 1, 0)");
$before = db_fetch_assoc('SELECT * FROM notification_queue ORDER BY id');
$stats  = TholdNotificationApi::get($service, 127);
$check(array_values($stats['counts']) === [1, 1, 1, 1, 1] && $stats['attempts'] === 7, 'exclusive buckets');
$check(cacti_sizeof(TholdNotificationApi::attempts($service, 127)['attempts']) === 5, 'authorized queue history');
$check(array_sum(TholdNotificationApi::counts($service)) === 7 && !array_sum(TholdNotificationApi::counts($other)), 'collector totals');
$check(db_fetch_assoc('SELECT * FROM notification_queue ORDER BY id') === $before, 'inspection never claims');
$reject(fn () => TholdNotificationApi::get($second, 127), 'FORBIDDEN');

// Both retry transactions start before the binding is released. A repeatable-read
// snapshot from grant validation must not obscure the winner's new receipt.
$check(db_begin_transaction(), 'start parent transaction');

try {
	db_fetch_cell('SELECT binding_id FROM plugin_thold_metric_binding WHERE binding_id = 7 FOR UPDATE');
	$reject(fn () => TholdSampleApi::register($service, 7), 'UNAVAILABLE');
	$seed('UPDATE plugin_thold_metric_binding SET revision = revision WHERE binding_id = 7');

	foreach ($workers as [, $pipes]) {
		fwrite($pipes[0], ($now - 60) . PHP_EOL);
		fclose($pipes[0]);
	}

	usleep(250000);
} finally {
	$check(db_rollback_transaction(), 'outer transaction still owned by caller');
}

$receipts = [];

foreach ($workers as [$process, $pipes]) {
	$receipts[] = (int) fgets($pipes[1]);
	fclose($pipes[1]);
	$check(proc_close($process) === 0, 'contender completed');
}
$check($receipts[0] > 0 && $receipts[0] === $receipts[1], 'same receipt for simultaneous retries');
$check(TholdSampleApi::register($service, 7) === 7 && TholdSampleApi::get($service, 7)['timestamp'] == $now - 70, 'repeat registration preserves state');

// Emulate old receipts and retain a pending sample, even if its receipt time predates retention.
$seed("UPDATE plugin_thold_metric_sample SET completed = 100, event_time = 100 WHERE status <> 'pending'");
$seed("UPDATE plugin_thold_metric_sample SET received = 100 WHERE status = 'pending'");
$seed('UPDATE plugin_thold_metric_event SET event_time = 100');
$seed("UPDATE plugin_thold_metric_sample SET event_time = UNIX_TIMESTAMP() + 3600 WHERE sample_id = 'concurrent'");
set_config_option('thold_log_storage', '-1');
$check(TholdSampleApi::process($service, 7) === [], 'future work not processed');
$check(!db_fetch_cell("SELECT COUNT(*) FROM plugin_thold_metric_sample WHERE binding_id = 7 AND status <> 'pending' AND payload IS NOT NULL"), 'prune terminal payloads');
$check(TholdSampleApi::submit($service, $first)['receipt'] === $ids[1]['receipt'], 'indefinite receipt retention');
set_config_option('thold_log_storage', '1');
TholdSampleApi::process($service, 7);
$check((int) db_fetch_cell('SELECT COUNT(*) FROM plugin_thold_metric_event') === 2, 'undelivered queue references survive');
$seed('UPDATE notification_queue SET event_processed = 1 WHERE object_id = 0');
TholdSampleApi::process($service, 7);
$check((int) db_fetch_cell('SELECT COUNT(*) FROM plugin_thold_metric_event') === 0, 'expired delivered events removed');
$check((int) db_fetch_cell('SELECT COUNT(*) FROM plugin_thold_metric_sample WHERE binding_id = 7') === 1, 'one pending receipt retained');
$check(db_fetch_cell("SELECT payload FROM plugin_thold_metric_sample WHERE sample_id = 'concurrent'") !== null, 'pending payload intact');
$reject(fn () => TholdSampleApi::submit($service, ['timestamp' => 100] + $first), 'EXPIRED');

$check(thold_upgrade_database(true) !== false, 'populated upgrade');
$check(thold_upgrade_database(true) !== false, 'repeat upgrade');
$check(TholdSampleApi::get($service, 7)['timestamp'] == $now - 70, 'upgrade preserves cursor');
$check(TholdStateApi::get($service, 127)['event_id'] === 302, 'upgrade preserves RRD state');
print "$checks database checks passed\n";
