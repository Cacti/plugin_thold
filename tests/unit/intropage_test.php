<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

uses(TestCase::class);

require_once __DIR__ . '/dashboard_test.php';

if (!function_exists('exec_background')) {
	function exec_background($filename, $args = '', $redirect_args = '') {
		$GLOBALS['__thold_test_exec_background'][] = [$filename, $args];
	}
}

if (!function_exists('cacti_escapeshellcmd')) {
	function cacti_escapeshellcmd($string) {
		return escapeshellcmd((string) $string);
	}
}

/**
 * The Threshold Dashboard's Intropage panels: their definitions, the
 * registration sync and its cleanup, and the panel rendering for a user and
 * Site scope.
 *
 * Intropage's registration API comes from a stand-in
 * plugins/intropage/includes/registration.php. Every test loads what it needs
 * in setUp(), so any test passes on its own. The two that start without the
 * API are declared first: PHP cannot unload the API once a test loaded it,
 * and process isolation cannot start under Cacti's vendored PHPUnit, so the
 * no-Intropage test skips when an earlier test already loaded it.
 */

if (!defined('INTROPAGE_WITHOUT_API')) {
	define('INTROPAGE_WITHOUT_API', [
		'__pest_evaluable_sync_is_a_no_op_without_intropage',
		'__pest_evaluable_sync_loads_intropage_and_registers_every_card',
	]);
}

function intropage_root() : string {
	$root = sys_get_temp_dir() . '/thold-intropage-' . getmypid();
	$file = $root . '/plugins/intropage/includes/registration.php';

	if (is_file($file)) {
		return $root;
	}

	@mkdir(dirname($file), 0777, true);

	file_put_contents($file, '<?php
		function intropage_registration_request_var_types() { return ["string" => "", "numeric_list" => ""]; }
		function intropage_get_panel_registrations($plugin) { return $GLOBALS["thold_test_ip"]["registered"]; }
		function intropage_register_panel($panel) { $GLOBALS["thold_test_ip"]["calls"][] = ["register", $panel["panel_id"]]; return $GLOBALS["thold_test_ip"]["result"]; }
		function intropage_update_panel_registration($id, $fields) { $GLOBALS["thold_test_ip"]["calls"][] = ["update", $id, isset($fields["enabled"])]; return true; }
		function intropage_unregister_panel($id) { $GLOBALS["thold_test_ip"]["calls"][] = ["unregister", $id]; return true; }
		function intropage_unregister_plugin_panels($plugin) { $GLOBALS["thold_test_ip"]["calls"][] = ["unregister_plugin", $plugin]; return 1; }
		function get_panel_lines_count($height, $user_id) { return $height === "double" ? 10 : 5; }
		function save_panel_result($panel, $user_id) { $GLOBALS["thold_test_ip"]["saved"][] = [$panel, $user_id]; }
	');

	return $root;
}

function intropage_registered(array $enabled = []) : void {
	foreach (thold_intropage_panels() as $panel) {
		$GLOBALS['thold_test_ip']['registered'][] = ['panel_id' => $panel['panel_id'], 'enabled' => $enabled[$panel['panel_id']] ?? 1];
	}
}

afterAll(function (): void {
	$root = sys_get_temp_dir() . '/thold-intropage-' . getmypid();

	@unlink($root . '/plugins/intropage/includes/registration.php');
	@rmdir($root . '/plugins/intropage/includes');
	@rmdir($root . '/plugins/intropage');
	@rmdir($root . '/plugins');
	@rmdir($root);
});

describe('intropage', function (): void {
beforeEach(function (): void {
	TestCase::loadPluginSource('includes/functions.php');

	if (!defined('ST_RESTORAL')) {
		TestCase::loadPluginConstants();
	}

	TestCase::loadPluginSource('includes/intropage.php');
	TestCase::loadPluginSource('includes/polling.php');

	if (!str_contains($this->name(), 'sync_is_a_no_op_without_intropage') && !str_contains($this->name(), 'sync_loads_intropage_and_registers_every_card')) {
		require_once intropage_root() . '/plugins/intropage/includes/registration.php';
	}

	$GLOBALS['thold_test_ip']   = ['registered' => [], 'result' => true, 'calls' => [], 'saved' => []];
	$GLOBALS['graph_timespans'] = [GT_LAST_DAY => 'Last Day'];

	CactiStubs::willReturnFor('db_fetch_cell_prepared', 'FROM plugin_config', '2.0');
});

test('sync is a no-op without intropage', function (): void {
	if (function_exists('intropage_register_panel')) {
		$this->markTestSkipped('Intropage\'s registration API was loaded by an earlier test in this process.');
	}

	$this->assertSame('string', thold_intropage_site_var_type());
	$this->assertSame(5, thold_intropage_lines(['height' => 'double'], 1));

	thold_intropage_sync(true);

	$this->assertSame([], CactiStubs::callsTo('set_config_option'));
});

test('sync loads intropage and registers every card', function (): void {
	$GLOBALS['config']['base_path'] = intropage_root();
	CactiStubs::willAlwaysReturn('api_plugin_is_enabled', true);

	thold_intropage_sync();

	$ids = array_column(thold_intropage_panels(), 'panel_id');

	expect($ids)->toHaveCount(13);
	$this->assertSame(array_map(function ($id) {
		return ['register', $id];
	}, $ids), $GLOBALS['thold_test_ip']['calls']);
	$this->assertSame(thold_intropage_hash(thold_intropage_panels()), CactiStubs::$configOptions['thold_intropage_sync'] ?? null);
});

test('panel definitions fit intropage limits', function (): void {
	foreach (thold_intropage_panels() as $panel) {
		$this->assertMatchesRegularExpression('/^[a-z0-9_]{1,50}$/', $panel['panel_id']);
		$this->assertLessThanOrEqual(30, strlen($panel['name']));
		$this->assertLessThanOrEqual(200, strlen($panel['description']));
		$this->assertLessThanOrEqual(30, strlen($panel['update_func']));
		expect($panel['level'])->toBe(1);
		$this->assertSame([['name' => 'site', 'type' => 'numeric_list', 'required' => false, 'default' => '-1']], $panel['request_vars']);
		$this->assertFileExists(dirname(__DIR__, 2) . '/' . substr($panel['include_file'], strlen('plugins/thold/')));
		expect($panel['width'])->toBe($panel['panel_id'] === 'thold_dash_recent' ? 'half-panel' : 'quarter-panel');
	}
});

test('sync skips when nothing changed', function (): void {
	intropage_registered();
	CactiStubs::$configOptions['thold_intropage_sync'] = thold_intropage_hash(thold_intropage_panels());

	thold_intropage_sync();

	expect($GLOBALS['thold_test_ip']['calls'])->toBe([]);
});

test('sync keeps disabled panels disabled and withdraws stale ones', function (): void {
	intropage_registered(['thold_dash_health' => 0]);
	$GLOBALS['thold_test_ip']['registered'][] = ['panel_id' => 'thold_dash_gone', 'enabled' => 1];
	$GLOBALS['thold_test_ip']['result']       = ['bad width'];

	thold_intropage_sync();

	$calls = $GLOBALS['thold_test_ip']['calls'];

	$this->assertContains(['update', 'thold_dash_health', false], $calls);
	$this->assertContains(['unregister', 'thold_dash_gone'], $calls);
	$this->assertStringContainsString('Unable to register the Intropage panel thold_dash_events: bad width', implode("\n", CactiStubs::$log));
	$this->assertArrayNotHasKey('thold_intropage_sync', CactiStubs::$configOptions);
});

test('unregister withdraws the panels and the sync state', function (): void {
	thold_intropage_unregister();

	$this->assertSame([['unregister_plugin', 'thold']], $GLOBALS['thold_test_ip']['calls']);
	$this->assertSame(['thold_intropage_sync'], CactiStubs::callsTo('db_execute_prepared')[0]['params']);
});

test('poller bottom resyncs on the main poller only', function (): void {
	$GLOBALS['config']['poller_id'] = 2;

	thold_poller_bottom();

	expect($GLOBALS['thold_test_ip']['calls'])->toBe([]);

	$GLOBALS['config']['poller_id'] = 1;

	thold_poller_bottom();

	expect($GLOBALS['thold_test_ip']['calls'])->toHaveCount(13);

	unset($GLOBALS['config']['poller_id']);
});

test('helpers', function (): void {
	$this->assertSame('health', thold_intropage_card_key('thold_dash_health'));
	$this->assertSame('', thold_intropage_card_key('thold_dash_nope'));
	$this->assertSame('', thold_intropage_card_key('mikrotik_fleet_overview'));
	$this->assertSame(['red', 'yellow', 'green', 'grey'], array_map('thold_intropage_alarm', ['down', 'warning', 'up', '']));
	$this->assertSame("<link rel='stylesheet' href='/cacti/plugins/thold/css/dashboard.css?v=2.0'>", thold_intropage_css_link());
	$this->assertSame('/cacti/plugins/thold/thold_graph.php?action=dashboard&site=0,4', thold_intropage_dashboard_url([0, 4]));
	$this->assertSame(10, thold_intropage_lines(['height' => 'double'], 1));
	$this->assertSame(5, thold_intropage_lines([], 1));
});

test('render notices for unknown and forbidden panels', function (): void {
	$this->assertStringContainsString('no longer available', thold_intropage_render('', [])['data']);

	CactiStubs::willReturnFor('db_fetch_cell_prepared', 'FROM plugin_realms', 0);

	$result = thold_intropage_render('run_stats', []);

	expect($result['data'])->toContain('do not have permission');
	expect($result['alarm'])->toBe('grey');
});

test('render fits the card to the panel rows', function (): void {
	thold_dash_user(4001);
	thold_dash_window(['begin' => time() - 86400, 'end' => time(), 'custom' => false, 'preset' => GT_LAST_DAY]);
	CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'td.acknowledgment, td.lastread', dashboard_fleet());

	$result = thold_intropage_render('breached', [], 3);

	expect($result['alarm'])->toBe('red');
	$this->assertStringStartsWith("<link rel='stylesheet'", $result['data']);
	expect($result['data'])->toContain('<p class="tholdDashHint">Thresholds past their limits · now</p>');
	$this->assertStringContainsString('href="/cacti/plugins/thold/thold_graph.php?action=dashboard&amp;site=-1">+3 more</a>', $result['data']);

	thold_dash_user(0);
});

test('render replaces an oversized card with alink', function (): void {
	$rows = [];

	for ($i = 1; $i <= 400; $i++) {
		$rows[] = dashboard_row(['id' => $i, 'severity' => 1, 'name_cache' => str_repeat('n', 300) . $i]);
	}

	thold_dash_user(4002);
	CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'td.acknowledgment, td.lastread', $rows);

	$result = thold_intropage_render('breached', [], 1000);

	expect($result['data'])->toContain('Open the Threshold Dashboard');
	$this->assertLessThan(1000, strlen($result['data']));

	thold_dash_user(0);
});

test('update renders for the user and site then saves', function (): void {
	CactiStubs::willReturnFor('db_fetch_cell_prepared', 'FROM plugin_realms', 5);
	CactiStubs::willAlwaysReturn('is_realm_allowed', true);
	CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'FROM sites WHERE id IN', [['id' => 4]]);
	CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'td.acknowledgment, td.lastread', [dashboard_row(['acknowledgment' => 'on', 'site_id' => 4, 'bucket' => 4])]);

	thold_intropage_update(['panel_id' => 'thold_dash_ack', 'id' => 3, 'vars' => ['site' => [4, 9]]], 4003);

	[$panel, $user] = $GLOBALS['thold_test_ip']['saved'][0];

	expect($user)->toBe(4003);
	expect($panel['alarm'])->toBe('yellow');
	expect($panel['data'])->toContain('router - cpu');
	$this->assertSame(0, thold_dash_user());
	$this->assertStringContainsString('h.site_id IN (?)', CactiStubs::callsTo('db_fetch_assoc_prepared')[1]['sql']);
});

test('update refuses auser without the view realm', function (): void {
	thold_intropage_update(['panel_id' => 'thold_dash_health'], 0);

	[$panel] = $GLOBALS['thold_test_ip']['saved'][0];

	expect($panel['data'])->toContain('do not have permission to view the Threshold Dashboard');
	expect($panel['alarm'])->toBe('grey');

	// A real user the realm is not granted to
	CactiStubs::willReturnFor('db_fetch_cell_prepared', 'FROM plugin_realms', 5);

	thold_intropage_update(['panel_id' => 'thold_dash_health'], 4005);

	[$panel, $user] = $GLOBALS['thold_test_ip']['saved'][1];

	expect($user)->toBe(4005);
	expect($panel['data'])->toContain('do not have permission to view the Threshold Dashboard');
	$this->assertSame([105, 4005], CactiStubs::callsTo('is_realm_allowed')[0]['params']);
});

test('update scopes each panel user by their own graph permissions', function (): void {
	CactiStubs::$configOptions['auth_method'] = '1';
	CactiStubs::willReturnFor('db_fetch_cell_prepared', 'FROM plugin_realms', 5);
	CactiStubs::willAlwaysReturn('is_realm_allowed', true);
	CactiStubs::willAlwaysReturn('get_policy_where', 'WHERE gl.id IN (SELECT policy_marker)');

	$seen = [];

	CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'FROM thold_data', function ($sql) use (&$seen) {
		$seen[] = $_SESSION;

		return [];
	});

	// What the poller's session holds after rendering an earlier user
	$_SESSION = ['sess_user_id' => 4003, 'sess_simple_perms' => true, 'sess_user_config_array' => ['hide_disabled' => 'on'], 'sess_user_realms' => [105 => true]];
	$before   = $_SESSION;

	CactiStubs::willAlwaysReturn('get_simple_graph_perms', true);
	thold_intropage_update(['panel_id' => 'thold_dash_events', 'id' => 3, 'vars' => []], 4003);

	$this->assertSame([], CactiStubs::callsTo('get_policy_where'));

	CactiStubs::willAlwaysReturn('get_simple_graph_perms', false);
	thold_intropage_update(['panel_id' => 'thold_dash_events', 'id' => 4, 'vars' => []], 4004);

	$queries = array_column(CactiStubs::callsTo('db_fetch_assoc_prepared'), 'sql');
	$scoped  = array_values(array_filter($queries, fn ($sql) => strpos($sql, 'policy_marker') !== false));

	$this->assertNotEmpty(array_filter($scoped, fn ($sql) => strpos($sql, 'FROM thold_data') !== false), 'the threshold query carries the policy');
	$this->assertNotEmpty(array_filter($scoped, fn ($sql) => strpos($sql, 'FROM plugin_thold_log') !== false), 'the log query carries the policy');

	// No per-user session cache reaches either render, and the session comes back as it was
	expect($seen)->not->toBeEmpty();

	foreach ($seen as $session) {
		expect($session)->toBe(['sess_user_id' => 4003]);
	}

	expect($_SESSION)->toBe($before);
	$this->assertSame(0, thold_dash_user());
});
});
