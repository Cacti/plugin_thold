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

// Cacti's include/global_constants.php
$GLOBALS['__thold_dash_user'] = 0;

if (!defined('FILTER_VALIDATE_IS_NUMERIC_LIST')) {
	define('FILTER_VALIDATE_IS_NUMERIC_LIST', 100001);
}

// Cacti core functions the dashboard calls that the shared bootstrap does not declare.
if (!function_exists('is_realm_allowed')) {
	function is_realm_allowed($realm, $check_user = false) {
		CactiStubs::record('is_realm_allowed', '', [$realm, $check_user]);

		return CactiStubs::nextReturn('is_realm_allowed', false);
	}
}

if (!function_exists('db_table_exists')) {
	function db_table_exists(...$args) {
		return CactiStubs::nextReturn('db_table_exists', true);
	}
}

// Records as tests/behaviour/install_and_upgrade_test.php does, whichever is defined first
if (!function_exists('api_plugin_db_table_create')) {
	function api_plugin_db_table_create($plugin, $table, $data) {
		$GLOBALS['bdd_install_schema'][] = ['api_plugin_db_table_create', $plugin, $table, $data];
		$GLOBALS['schema_calls'][]       = ['api_plugin_db_table_create', defined('IN_PLUGIN_INSTALL')];

		return true;
	}
}

if (!function_exists('set_user_setting')) {
	function set_user_setting($name, $value, $user = -1) {
		CactiStubs::record('set_user_setting', '', [$name, $value]);
	}
}

if (!function_exists('csrf_check')) {
	function csrf_check($fatal = true) {
		return !empty($GLOBALS['thold_test_csrf_ok']);
	}
}

if (!function_exists('get_allowed_devices')) {
	function get_allowed_devices($sql_where = '', $sql_order = 'description', $sql_limit = '', &$total_rows = 0, $user_id = 0, $device_id = 0) {
		CactiStubs::record('get_allowed_devices', (string) $sql_where);

		return CactiStubs::nextReturn('get_allowed_devices', []);
	}
}

if (!function_exists('get_simple_device_perms')) {
	function get_simple_device_perms($user_id) {
		return CactiStubs::nextReturn('get_simple_device_perms', true);
	}
}

if (!function_exists('set_page_refresh')) {
	function set_page_refresh($refresh) {
		$GLOBALS['thold_test_page_refresh'] = $refresh;
	}
}

if (!function_exists('load_current_session_value')) {
	function load_current_session_value($request_var_name, $session_var_name, $default_value) {
	}
}

if (!function_exists('plugin_thold_csp_nonce')) {
	require_once dirname(__DIR__, 2) . '/includes/display.php';
}

/**
 * The Threshold Dashboard: Site scope, threshold states, the card bodies and
 * their severities, layout and refresh persistence, the toolbar and page, and
 * the AJAX endpoints.
 */

function thold_test_dashboard_row(array $overrides = []): array {
		return $overrides + [
			'id'                         => 1,
			'name'                       => 'raw name',
			'name_cache'                 => 'router - cpu',
			'host_id'                    => 1,
			'local_graph_id'             => 10,
			'thold_template_id'          => 0,
			'template_enabled'           => '',
			'thold_enabled'              => 'on',
			'thold_per_enabled'          => 'on',
			'thold_type'                 => 0,
			'thold_alert'                => 0,
			'thold_hi'                   => '90',
			'thold_low'                  => '',
			'thold_fail_count'           => 0,
			'thold_fail_trigger'         => 1,
			'thold_warning_hi'           => '',
			'thold_warning_low'          => '',
			'thold_warning_fail_count'   => 0,
			'thold_warning_fail_trigger' => 1,
			'time_hi'                    => '',
			'time_low'                   => '',
			'time_fail_trigger'          => 1,
			'time_warning_hi'            => '',
			'time_warning_low'           => '',
			'time_warning_fail_trigger'  => 1,
			'bl_alert'                   => 0,
			'bl_fail_count'              => 0,
			'bl_fail_trigger'            => 1,
			'acknowledgment'             => '',
			'lastread'                   => '50',
			'lastchanged_ts'             => time() - 3600,
			'template_name'              => '',
			'hdescription'               => 'router',
			'hdisabled'                  => '',
			'hstatus'                    => 3,
			'site_id'                    => 0,
			'severity'                   => 5,
			'recovered'                  => 0,
			'bucket'                     => 0,
		];

}

function thold_test_dashboard_fleet(): array {
		return [
			thold_test_dashboard_row(['id' => 1, 'severity' => 1, 'lastread' => '95', 'thold_template_id' => 7, 'template_name' => 'CPU', 'lastchanged_ts' => time() - 90061]),
			thold_test_dashboard_row(['id' => 2, 'severity' => 3, 'host_id' => 2, 'hdescription' => 'switch', 'thold_template_id' => 7, 'template_name' => 'CPU']),
			thold_test_dashboard_row(['id' => 3, 'severity' => 4, 'lastread' => 'n/a', 'acknowledgment' => 'on']),
			thold_test_dashboard_row(['id' => 4, 'severity' => 2, 'thold_type' => 1, 'thold_template_id' => 9]),
			thold_test_dashboard_row(['id' => 5, 'severity' => 6, 'acknowledgment' => 'on', 'name_cache' => '', 'host_id' => 3, 'lastchanged_ts' => 0]),
			thold_test_dashboard_row(['id' => 6, 'severity' => 7, 'host_id' => 4, 'hdisabled' => 'on']),
			thold_test_dashboard_row(['id' => 7, 'thold_type' => 2, 'local_graph_id' => 0, 'host_id' => 5, 'hstatus' => 0, 'site_id' => 4, 'bucket' => 4]),
			thold_test_dashboard_row(['id' => 8, 'recovered' => 1]),
			thold_test_dashboard_row(['id' => 9, 'host_id' => 7, 'hstatus' => 2, 'acknowledgment' => 'on']),
			thold_test_dashboard_row(['id' => 10, 'host_id' => 8, 'hstatus' => 1]),
		];

}

function thold_test_dashboard_seed(array $rows): void {
		// A later match never replaces an earlier one, so start the stubs afresh.
		CactiStubs::reset();
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'FROM plugin_realms', 5);
		CactiStubs::willAlwaysReturn('is_realm_allowed', true);
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'td.acknowledgment, td.lastread', $rows);

}

function thold_test_dashboard_seedLog(): void {
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'FLOOR((tl.time', [
			['bucket' => 0, 'slot' => 0, 'alerts' => 2, 'warnings' => 1, 'realerts' => 1, 'rewarnings' => 0, 'downgrades' => 0, 'restorals' => 0],
			['bucket' => 0, 'slot' => 99, 'alerts' => 2, 'warnings' => 2, 'realerts' => 0, 'rewarnings' => 2, 'downgrades' => 1, 'restorals' => 2],
		]);
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'AS bucket, SUM(', [['bucket' => 0, 'alerts' => 4, 'warnings' => 3, 'realerts' => 1, 'rewarnings' => 2, 'downgrades' => 1, 'restorals' => 2]]);
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'COUNT(*) AS events', [
			['id' => 1, 'events' => 4, 'last' => time() - 60],
			['id' => 2, 'events' => 4, 'last' => time()],
			['id' => 4, 'events' => 1, 'last' => time()],
			['id' => 99, 'events' => 9, 'last' => time()],
		]);
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'ORDER BY tl.time DESC', [
			['time' => time(), 'status' => 4, 'type' => 0, 'current' => '95', 'threshold_id' => 1, 'name' => 'n', 'name_cache' => 'router - cpu', 'local_graph_id' => 10, 'hdescription' => 'router'],
			['time' => time(), 'status' => 0, 'type' => 99, 'current' => '', 'threshold_id' => 2, 'name' => 'm', 'name_cache' => '', 'local_graph_id' => 0, 'hdescription' => ''],
		]);

}

function thold_test_dashboard_capture(callable $fn): string {
		ob_start();
	
		try {
			$fn();
		} finally {
			$output = (string) ob_get_clean();
		}
	
		return $output;

}

function thold_test_dashboard_asCacheViewer(): void {
		thold_dash_user(0);
		thold_dash_window(['begin' => time() - 86400 - (++$GLOBALS['__thold_dash_user']), 'end' => time(), 'custom' => false, 'preset' => GT_LAST_DAY]);
		CactiStubs::$configOptions['auth_method'] = '0';

}

function thold_test_dashboard_seedSnapshot(int $age): void {
		$site4 = thold_dash_empty_data(24, true);
		$site0 = thold_dash_empty_data(24, true);
	
		$site4['states']['alert']      = 2;
		$site4['templates'][7]         = ['name' => 'CPU', 'total' => 2, 'breached' => 2, 'alerting' => 2, 'events' => 3];
		$site0['states']['ok']         = 5;
		$site0['templates'][7]         = ['name' => 'CPU', 'total' => 5, 'breached' => 0, 'alerting' => 0, 'events' => 1];
		$site0['totals']['alerts']     = 1;
		$site0['series']['breaches'][] = 1;
	
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'FROM plugin_thold_dashboard_cache', ['data' => json_encode(['version' => THOLD_DASH_SNAPSHOT_VERSION, 'buckets' => [4 => $site4, 0 => $site0]]), 'last_update' => time() - $age]);

}

function thold_test_dashboard_device(array $overrides): array {
		return $overrides + ['status' => 3, 'disabled' => '', 'availability_method' => 2, 'thold_failure_count' => 0, 'status_event_count' => 0];

}

beforeAll(function () {
		thold_load_source('includes/functions.php');
		thold_load_constants();
		thold_load_source('includes/dashboard.php');
	
});

beforeEach(function () {
	$this->user = 1000;

		$GLOBALS['graph_timespans']       = [GT_LAST_DAY => 'Last Day'];
		$GLOBALS['page_refresh_interval'] = [60 => '1 Minute', 300 => '5 Minutes'];
		$GLOBALS['thold_test_csrf_ok']    = false;
		$_SERVER['REQUEST_METHOD']        = 'GET';

		thold_dash_user(++$GLOBALS['__thold_dash_user']);
		thold_dash_window(['begin' => time() - 86400, 'end' => time(), 'custom' => false, 'preset' => GT_LAST_DAY]);
		thold_dash_cut(0, true);

		// Every realm is granted unless a test says otherwise.
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'FROM plugin_realms', 5);
		CactiStubs::willAlwaysReturn('is_realm_allowed', true);
	
});

afterEach(function () {
		thold_dash_user(0);
		unset($_SERVER['REQUEST_METHOD']);

		
});

it('site list normalizes values and all sites', function () {
		expect(thold_dash_site_list('5, 3,x,0,3,-2'))->toBe([0, 3, 5]);
		expect(thold_dash_site_list(['2', [], 'a']))->toBe([2]);
		expect(thold_dash_site_list('3,-1'))->toBe([]);
		expect(thold_dash_site_list(null))->toBe([]);
		expect(thold_dash_site_value([]))->toBe('-1');
		expect(thold_dash_site_value([0, 4]))->toBe('0,4');
		expect(thold_dash_placeholders(3))->toBe('?, ?, ?');
	
});

it('known sites drops deleted sites but keeps no site', function () {
		expect(thold_dash_known_sites([0]))->toBe([0]);

		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'FROM sites WHERE id IN', [['id' => 4]]);

		expect(thold_dash_known_sites([0, 4, 8]))->toBe([0, 4]);
	
});

it('resolve site remembers a requested scope', function () {
		CactiStubs::$requestVars['site'] = '4';
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'FROM sites WHERE id IN', [['id' => 4]]);

		expect(thold_dash_resolve_site())->toBe([4]);
		expect(array_column(CactiStubs::callsTo('set_user_setting'), 'params'))->toBe([['thold_dash_site', '4']]);

		CactiStubs::reset();
		CactiStubs::willReturn('read_user_setting', '0');

		expect(thold_dash_resolve_site())->toBe([0]);
		expect(CactiStubs::callsTo('set_user_setting'))->toBe([]);
	
});

it('site clause matches sites and devices without one', function () {
		expect(thold_dash_site_clause([]))->toBe(['', []]);

		[$clause, $params] = thold_dash_site_clause([0, 2, 3]);

		expect($clause)->toContain('h.site_id IN (?, ?)');
		expect($clause)->toContain('NOT EXISTS (SELECT 1 FROM sites AS ns WHERE ns.id = h.site_id)');
		expect($params)->toBe([2, 3]);
		expect(thold_dash_site_clause([0])[0])->not->toContain('IN (');
	
});

it('where applies the graph permissions of the dashboard user', function () {
		[$where, $params] = thold_dash_where([2], 'tl.time > ?', [9]);

		expect($where)->toBe('WHERE ((h.site_id IN (?)) AND tl.time > ?)');
		expect($params)->toBe([2, 9]);
		expect(thold_dash_where([]))->toBe(['WHERE 1 = 1', []]);

		// With authentication on and no user to render for, nothing is visible.
		CactiStubs::$configOptions['auth_method'] = '1';
		thold_dash_user(0);

		expect(thold_dash_where([]))->toBe(['WHERE 1 = 0', []]);
	
});

it('realm check uses the given user or the session', function () {
		expect(thold_dash_realm_allowed('thold.php', 12))->toBeTrue();
		expect(CactiStubs::callsTo('is_realm_allowed')[0]['params'])->toBe([105, 12]);
		expect(thold_dash_realm_allowed('thold.php'))->toBeTrue();
		expect(CactiStubs::callsTo('is_realm_allowed')[1]['params'])->toBe([105, false]);

		CactiStubs::reset();

		expect(thold_dash_realm_allowed('thold.php', 12))->toBeFalse();
	
});

it('threshold states follow the severity and enabled flags', function () {
		$states = array_map('thold_dash_threshold_state', thold_test_dashboard_fleet());

		expect($states)->toBe(['alert', 'warning', 'notice', 'baseline', 'ack', 'disabled', 'nodevice', 'recovered', 'nodevice', 'nodevice']);
		expect(thold_dash_threshold_state(thold_test_dashboard_row()))->toBe('ok');
		expect(thold_dash_threshold_state(['hstatus' => '3']))->toBe('ok');
		expect(thold_dash_is_breach('notice'))->toBeTrue();
		expect(thold_dash_is_breach('ack'))->toBeFalse();
	
});

it('threshold name falls back to the raw name and then the id', function () {
		expect(thold_dash_threshold_name(thold_test_dashboard_row()))->toBe('router - cpu');
		expect(thold_dash_threshold_name(thold_test_dashboard_row(['name_cache' => ' '])))->toBe('raw name');
		expect(thold_dash_threshold_name(['id' => 4, 'name' => '', 'name_cache' => '']))->toBe('Threshold 4');
		expect(thold_dash_threshold_name(['threshold_id' => 8]))->toBe('Threshold 8');
	
});

it('state counts and their severity', function () {
		thold_test_dashboard_seed(thold_test_dashboard_fleet());

		$counts = thold_dash_state_counts([]);

		expect($counts)->toBe(['alert' => 1, 'baseline' => 1, 'warning' => 1, 'notice' => 1, 'ack' => 1, 'recovered' => 1, 'ok' => 0, 'disabled' => 1, 'nodevice' => 3, 'total' => 10]);
		expect(thold_dash_counts_severity($counts))->toBe('down');
		expect(thold_dash_counts_severity(['ack' => 1]))->toBe('warn');
		expect(thold_dash_counts_severity(['ok' => 2]))->toBe('up');
		expect(thold_dash_counts_severity(['recovered' => 1]))->toBe('up');
		expect(thold_dash_counts_severity([]))->toBe('');

		// Memoized: the threshold query runs once per user and scope.
		thold_dash_state_counts([]);

		expect(array_filter(CactiStubs::callsTo('db_fetch_assoc_prepared'), function ($call) {
			return strpos($call['sql'], 'td.lastread') !== false;
		}))->toHaveCount(1);
	
});

it('caches keep only the current users rows', function () {
		thold_test_dashboard_seed(thold_test_dashboard_fleet());

		$queries = function (): int {
			return cacti_sizeof(array_filter(CactiStubs::callsTo('db_fetch_assoc_prepared'), function ($call) {
				return strpos($call['sql'], 'td.lastread') !== false;
			}));
		};

		$first = thold_dash_user();

		thold_dash_data([]);
		thold_dash_data([]);

		expect($queries())->toBe(1);

		// Another user's render drops the first user's rows, so they are read again
		thold_dash_user(++$GLOBALS['__thold_dash_user']);
		thold_dash_data([]);
		thold_dash_user($first);
		thold_dash_data([]);

		expect($queries())->toBe(3);
	
});

it('the snapshot answers only what a live read would give', function () {
		// Intropage panels are rendered per user, so they are always live
		expect(thold_dash_cache_eligible())->toBeFalse();

		thold_test_dashboard_asCacheViewer();

		expect(thold_dash_cache_eligible())->toBeTrue();

		thold_dash_window(['begin' => 0, 'end' => 60, 'custom' => true, 'preset' => 0]);

		expect(thold_dash_cache_eligible())->toBeFalse();

		thold_dash_window(['begin' => 0, 'end' => 60, 'custom' => false, 'preset' => GT_LAST_DAY + 1]);

		expect(thold_dash_cache_eligible())->toBeFalse();

		thold_dash_window(['begin' => 0, 'end' => 60, 'custom' => false, 'preset' => GT_LAST_DAY]);
		CactiStubs::$configOptions['auth_method'] = '1';

		// With authentication, only a session user whose graph permissions hide nothing
		expect(thold_dash_cache_eligible())->toBeFalse();

		$_SESSION['sess_user_id'] = 7;
		CactiStubs::willReturn('get_simple_graph_perms', true);

		expect(thold_dash_cache_eligible())->toBeTrue();

		CactiStubs::willReturn('get_simple_graph_perms', false);

		expect(thold_dash_cache_eligible())->toBeFalse();
	
});

it('cards read a recent snapshot and say when it was taken', function () {
		thold_test_dashboard_asCacheViewer();
		thold_test_dashboard_seedSnapshot(60);

		$data = thold_dash_data([4]);

		expect($data['source'])->toBe('cache');
		expect($data['states']['alert'])->toBe(2);
		expect($data['states']['ok'])->toBe(0);

		// All Sites adds the Sites together
		$all = thold_dash_data([]);

		expect($all['templates'][7])->toBe(['name' => 'CPU', 'total' => 7, 'breached' => 2, 'alerting' => 2, 'events' => 4]);
		expect($all['totals']['alerts'])->toBe(1);
		expect(array_filter(CactiStubs::callsTo('db_fetch_assoc_prepared'), fn ($call) => strpos($call['sql'], 'td.lastread') !== false))->toBe([]);

		$html = thold_dash_render_card('health', [4]);

		expect($html)->toContain('Thresholds by current state · now · as of ' . date('H:i', time() - 60));
		expect(thold_dash_render_card('device_status', [4]))->not->toContain('as of');
	
});

it('a stale snapshot is rebuilt for every threshold and kept', function () {
		thold_test_dashboard_asCacheViewer();
		thold_test_dashboard_seedSnapshot(3600);
		thold_test_dashboard_seedLog();
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'td.acknowledgment, td.lastread', thold_test_dashboard_fleet());
		CactiStubs::willReturnFor('db_fetch_cell', 'GET_LOCK', 1);

		$data = thold_dash_data([4]);

		expect($data['source'])->toBe('live');
		expect($data['states']['nodevice'])->toBe(1);

		$store = CactiStubs::callsTo('db_execute_prepared');

		expect($store)->toHaveCount(1);
		expect($store[0]['sql'])->toContain('REPLACE INTO plugin_thold_dashboard_cache');
		expect($store[0]['params'][0])->toBe('snapshot');
		expect(array_keys(json_decode($store[0]['params'][1], true)['buckets']))->toBe([0, 4]);

		// The snapshot ignores graph permissions and the Site scope
		$threshold_sql = array_values(array_filter(CactiStubs::callsTo('db_fetch_assoc_prepared'), fn ($call) => strpos($call['sql'], 'td.lastread') !== false))[0]['sql'];

		expect($threshold_sql)->not->toContain('h.site_id IN');

		// Both operations must use the same bounded name, even for a long database name.
		$locks = CactiStubs::callsTo('db_fetch_cell');
		expect(preg_match('/^SELECT GET_LOCK\((.+), 0\)$/', $locks[0]['sql'], $match))->toBe(1);
		expect($match[1])->toContain('> 64');
		expect($match[1])->toContain('SHA2(');
		expect($locks[1]['sql'])->toBe('SELECT RELEASE_LOCK(' . $match[1] . ')');
	
});

it('while another request rebuilds the snapshot the scope is read live', function () {
		thold_test_dashboard_asCacheViewer();
		thold_test_dashboard_seed(thold_test_dashboard_fleet());
		thold_test_dashboard_asCacheViewer();
		CactiStubs::willReturnFor('db_fetch_cell', 'GET_LOCK', 0);

		$data = thold_dash_data([4]);

		expect($data['source'])->toBe('live');
		expect(CactiStubs::callsTo('db_execute_prepared'))->toBe([]);
		expect(array_values(array_filter(CactiStubs::callsTo('db_fetch_assoc_prepared'), fn ($call) => strpos($call['sql'], 'td.lastread') !== false))[0]['sql'])->toContain('h.site_id IN (?)');
	
});

it('a card refresh reads live even with a recent snapshot', function () {
		thold_test_dashboard_asCacheViewer();
		thold_test_dashboard_seedSnapshot(60);
		CactiStubs::willReturnFor('db_fetch_cell', 'GET_LOCK', 1);

		thold_dash_live(true);

		try {
			expect(thold_dash_data([4])['source'])->toBe('live');
			expect(CactiStubs::callsTo('db_execute_prepared'))->toHaveCount(1);
		} finally {
			thold_dash_live(false);
		}
	
});

it('the card endpoint reads live only for a refresh', function () {
		$_SERVER['REQUEST_METHOD']           = 'POST';
		$GLOBALS['thold_test_csrf_ok']       = true;
		CactiStubs::$requestVars['card']     = 'run_stats';
		CactiStubs::$requestVars['live']     = '1';

		thold_dash_card_ajax();

		expect(thold_dash_live())->toBeTrue();

		CactiStubs::$requestVars['live'] = '0';

		thold_dash_card_ajax();

		expect(thold_dash_live())->toBeFalse();
	
});

it('with the process registry the snapshot lock is a registered task', function () {
		// Any defined function stands in for core's registry host name lookup
		$GLOBALS['thold_task_registry_hostname']  = 'gethostname';
		$GLOBALS['thold_task_registry_converted'] = true;
		$GLOBALS['thold_task_shutdown']           = true;
		CactiStubs::willAlwaysReturn('db_fetch_insert_id', '23');

		try {
			expect(thold_dash_cache_lock(true))->toBeTrue();
			expect(thold_dash_cache_lock(false))->toBeFalse();

			$removed = array_values(array_filter(CactiStubs::callsTo('db_execute_prepared'), fn ($call) => strpos($call['sql'], 'DELETE FROM processes') !== false));

			expect(CactiStubs::callsTo('db_fetch_cell'))->toBe([]);
			expect(CactiStubs::callsTo('register_process')[0]['params'])->toBe(['thold', 'dashboard_cache', 0, getmypid(), 600]);
			expect(end($removed)['params'])->toBe([23, 'thold', 'dashboard_cache', 0]);
		} finally {
			unset($GLOBALS['thold_task_registry_hostname'], $GLOBALS['thold_task_shutdown'], $GLOBALS['thold_task_ids']);
			$GLOBALS['thold_task_registry_converted'] = false;
		}
	
});

it('the snapshot store guards its table', function () {
		CactiStubs::willReturn('db_table_exists', false);

		expect(thold_dash_cache_get())->toBeNull();

		CactiStubs::willReturnFor('db_fetch_row_prepared', 'FROM plugin_thold_dashboard_cache', ['data' => '{not json', 'last_update' => time()]);

		expect(thold_dash_cache_get())->toBeNull();

		CactiStubs::reset();

		expect(thold_dash_cache_get())->toBeNull();

		// The table is created when it is missing, then registered for removal on uninstall
		$GLOBALS['schema_calls'] = [];
		CactiStubs::willReturn('db_table_exists', false);

		expect(thold_dash_cache_set([], 5))->toBeTrue();
		expect($GLOBALS['schema_calls'][0][0])->toBe('api_plugin_db_table_create');
		expect(thold_dash_cache_max_age())->toBe(900);

		CactiStubs::$configOptions['poller_interval'] = '600';

		expect(thold_dash_cache_max_age())->toBe(1800);
	
});

it('the thold run rebuilds the snapshot only while the dashboard is in use', function () {
		CactiStubs::$configOptions['thold_dash_viewed'] = (string) (time() - 2 * 86400);

		expect(thold_dash_cache_refresh())->toBeFalse();
		expect(CactiStubs::callsTo('db_fetch_cell'))->toBe([]);

		CactiStubs::$configOptions['thold_dash_viewed'] = (string) time();
		CactiStubs::willReturnFor('db_fetch_cell', 'GET_LOCK', 0);

		expect(thold_dash_cache_refresh())->toBeFalse();

		CactiStubs::reset();
		CactiStubs::willReturnFor('db_fetch_cell', 'GET_LOCK', 1);

		expect(thold_dash_cache_refresh(true))->toBeTrue();
		expect(CactiStubs::callsTo('db_execute_prepared')[0]['sql'])->toContain('REPLACE INTO plugin_thold_dashboard_cache');
		expect(thold_dash_window()['preset'])->toBe(GT_LAST_DAY);

		// Over the Last Day the page shows: from the last poll, through core's get_timespan()
		$anchor = time() - 120;
		$before = time();

		CactiStubs::$configOptions['poller_lastrun_1'] = (string) $anchor;

		expect(thold_dash_cache_refresh(true))->toBeTrue();
		expect(thold_dash_window()['end'])->toBe($anchor);

		$taken = (int) CactiStubs::callsTo('db_execute_prepared')[1]['params'][2];

		// Kept with the time it was built, not the poll it covers
		expect($taken)->toBeGreaterThanOrEqual($before);
		expect($taken)->toBeLessThanOrEqual(time());
	
});

it('opening the dashboard is noted at most hourly', function () {
		CactiStubs::$configOptions['thold_dash_viewed'] = (string) (time() - 60);

		thold_dash_mark_viewed();

		expect(CactiStubs::$configOptions['thold_dash_viewed'])->toBe((string) (time() - 60));

		CactiStubs::$configOptions['thold_dash_viewed'] = (string) (time() - 7200);

		thold_dash_mark_viewed();

		expect((int) CactiStubs::$configOptions['thold_dash_viewed'])->toEqualWithDelta(time(), 2);
	
});

it('sites add up and a missing previous period stays missing', function () {
		$a = thold_dash_empty_data(2, true);
		$b = thold_dash_empty_data(2, false);

		$a['previous']['breaches'] = 3;
		$a['devices'][1]           = ['name' => 'r1', 'total' => 1, 'breached' => 0, 'events' => 0];
		$b['devices'][2]           = ['name' => 'r2', 'total' => 1, 'breached' => 1, 'events' => 2];
		$b['series']['alerts']     = [1, 2, 9];

		$merged = thold_dash_merge([1 => $a, 2 => $b], [], 2, true);

		expect($merged['previous']['breaches'])->toBe(3);
		expect(array_keys($merged['devices']))->toBe([1, 2]);
		expect($merged['series']['alerts'])->toBe([1, 2]);
		expect(thold_dash_merge([1 => $a], [], 2, false)['previous'])->toBeNull();
		expect(thold_dash_merge([1 => $a], [2], 2, true)['devices'])->toBe([]);
	
});

it('the breached list keeps the longest and counts the rest', function () {
		$rows = [];

		foreach (range(1, 120) as $id) {
			$rows[] = thold_test_dashboard_row(['id' => $id, 'severity' => 1, 'lastchanged_ts' => time() - $id]);
		}

		thold_test_dashboard_seed($rows);

		$html = thold_dash_body_breached([]);

		expect(substr_count($html, '<tr><td class="tholdDashName"'))->toBe(100);
		expect($html)->toContain('The 100 longest breached of 120 are shown.');

		thold_dash_body_breached([], 5);

		expect(thold_dash_cut())->toBe(117);
	
});

it('formatters', function () {
		expect(thold_dash_num(null))->toBe('N/A');
		expect(thold_dash_num('x'))->toBe('N/A');
		expect(thold_dash_num(1234.5, 1))->toBe('1,234.5');
		expect(thold_dash_pct(null))->toBe('N/A');
		expect(thold_dash_pct(50.0))->toBe('50%');
		expect(thold_dash_pct(99.5))->toBe('99.5%');
		expect(thold_dash_duration(-1))->toBe('N/A');
		expect(thold_dash_duration(null))->toBe('N/A');
		expect(thold_dash_duration(0))->toBe('0s');
		expect(thold_dash_duration(3600))->toBe('1h');
		expect(thold_dash_duration(90061))->toBe('1d 1h');
		expect(thold_dash_duration(125))->toBe('2m 5s');
		expect(thold_dash_sev('good'))->toBe('up');
		expect(thold_dash_sev('Recovering'))->toBe('warn');
		expect(thold_dash_sev('error'))->toBe('down');
		expect(thold_dash_sev(''))->toBe('none');
		expect(thold_dash_clamp(140))->toBe(100.0);
		expect(thold_dash_clamp('x'))->toBe(0.0);
		expect(thold_dash_clamp(INF))->toBe(0.0);
		expect(thold_dash_delta(5, 0))->toBeNull();
		expect(thold_dash_delta(6, 4))->toBe(50.0);
	
});

it('chart markup', function () {
		expect(thold_dash_empty('a & b'))->toContain('<p class="ccEmpty">a &amp; b</p>');
		expect(thold_dash_ring(40, '40%', 'ok', 'up'))->toContain('--cc-pct:40.00');
		expect(thold_dash_ring(40, '40%'))->not->toContain('ccRingSub');
		expect(thold_dash_tiles([['value' => 1, 'label' => 'L', 'severity' => 'down', 'href' => '/x?a=1&b=2', 'title' => 't']]))->toContain('ccTile--down tholdDashTileLink" href="/x?a=1&amp;b=2" title="t"');
		expect(thold_dash_tiles([['value' => 1, 'label' => 'L']]))->toContain('<div class="ccTile ccTile--none">');
		expect(thold_dash_stat('1', 'x', 0.0))->toContain('ccStatDelta--none');
		expect(thold_dash_stat('1', 'x', 10.0, false))->toContain('ccStatDelta--down');
		expect(thold_dash_stat('1', 'x', -10.0, false))->toContain('ccStatDelta--up');
		expect(thold_dash_stat('1', 'x'))->not->toContain('ccStatDelta');
		expect(thold_dash_pill('w', 'warning'))->toContain('ccPill--warn');
		expect(thold_dash_stack([['count' => 0, 'severity' => 'up', 'label' => 'x']]))->toBe('');
		expect(thold_dash_stack([['count' => 3, 'severity' => 'up', 'label' => 'a'], ['count' => 1, 'severity' => 'down', 'label' => 'b'], ['count' => 0, 'severity' => 'warn', 'label' => 'c']]))->toContain('width:75.00%');

		$gauge = thold_dash_gauge(50, '1 s', 'of 300 s', 'up', [80]);

		expect($gauge)->toContain('stroke-dasharray="50.00 100"');
		expect($gauge)->toContain('ccGaugeTick');
		expect(thold_dash_gauge(0, '0', '', 'up'))->not->toContain('ccGaugeValue ');
		expect(thold_dash_distribution([['label' => 'a', 'value' => 0], ['label' => 'b', 'value' => 4, 'severity' => 'down']]))->toContain('width:100.00%');
		expect(thold_dash_multiline([['values' => [1], 'label' => 'a']], 'x'))->toContain('ccSpark--empty');

		$multi = thold_dash_multiline([['values' => [0, 2, 1], 'label' => 'Alerts'], ['values' => [], 'label' => 'None']], 'x');

		expect($multi)->toContain('ccSparkLine--s1');
		expect($multi)->toContain('ccStackChip--s2');
		expect(thold_dash_polyline([0 => 1.0, 1 => 1.0], 1.0, 0.0, 2))->toBe('0.00,14.00 100.00,14.00');
		expect(thold_dash_th('n', true))->toContain('<th class="tholdDashSortable tholdDashNum" data-sort="num">');
		expect(thold_dash_num_td('x', 'x'))->toContain('data-sort-value=""');
	
});

it('donut and columns fall back without the core helpers', function () {
		expect(thold_dash_donut([['count' => 0, 'label' => 'a']], '0', 'x'))->toBe('');

		if (!function_exists('card_donut')) {
			expect(thold_dash_donut([['count' => 2, 'label' => 'a'], ['count' => 1, 'label' => 'b']], '3', 'x'))->toContain('ccDistRow');
			expect(thold_dash_columns([], 'x', 'up'))->toContain('ccCols--empty');
			expect(thold_dash_columns([0, 3], 'x', 'down'))->toContain('ccColsBar--down');

			thold_require_extracted_code('function card_donut($parts, $center, $sub, $legend) { return "<svg><title>t</title>" . count($parts) . "</svg>"; }
				function card_columns($values, $label, $severity) { return "core-columns"; }');
		}

		expect(thold_dash_donut([['count' => 2, 'label' => 'a'], ['count' => 1, 'label' => 'b']], '3', 'x'))->toBe('<svg>2</svg>');
		expect(thold_dash_columns([1], 'x', 'up'))->toBe('core-columns');
	
});

it('card chrome carries the hint and tools', function () {
		$html = thold_dash_card_chrome('k', 'Title <b>', 12, true, true, 'down', 'hint', 'BODY');

		expect($html)->toContain('class="ccCard ccW8 ccCardExpandable ccCardExpanded" data-card="k" data-severity="down" data-expandable="1" data-expanded="1"');
		expect($html)->toContain('data-tool="expand"');
		expect($html)->toContain('<p class="tholdDashHint">hint</p>BODY');
		expect($html)->toContain('Title &lt;b&gt;');

		$plain = thold_dash_card_chrome('k', 'T', 0, false, false, '', '', 'B');

		expect($plain)->toContain('ccCard ccW1"');
		expect($plain)->not->toContain('data-tool="expand"');
		expect($plain)->not->toContain('tholdDashHint');
	
});

it('layout normalize keeps known cards and appends new ones', function () {
		expect(thold_dash_layout_normalize(null, ['a', 'b']))->toBe(['order' => ['a', 'b'], 'expanded' => []]);
		expect(thold_dash_layout_normalize(['order' => ['b', 'x', 'b', 1], 'removed' => ['a'], 'expanded' => ['b' => 1, 'x' => 1, 'c' => 0]], ['a', 'b', 'c']))->toBe(['order' => ['b', 'c'], 'expanded' => ['b' => true]]);
		expect(thold_dash_layout_normalize(['order' => ['b']], ['a', 'b']))->toBe(['order' => ['b'], 'expanded' => []]);
	
});

it('layout posted and merged across scopes', function () {
		expect(thold_dash_layout_posted(['a']))->toBe(['order' => [], 'expanded' => [], 'removed' => ['a']]);

		CactiStubs::$requestVars['layout'] = json_encode(['order' => ['b', 'a'], 'expanded' => ['a' => true]]);

		$posted = thold_dash_layout_posted(['a', 'b', 'c']);

		expect($posted)->toBe(['order' => ['b', 'a'], 'expanded' => ['a' => true], 'removed' => ['c']]);
		expect(thold_dash_layout_merge($posted, null, ['a', 'b', 'c']))->toBe($posted);

		$merged = thold_dash_layout_merge($posted, ['order' => ['z', 'a', 'b', 'c', 'y'], 'expanded' => ['z' => true, 'q' => true], 'removed' => ['w', 'c']], ['a', 'b', 'c']);

		expect($merged['order'])->toBe(['z', 'b', 'a', 'y']);
		expect($merged['expanded'])->toBe(['a' => true, 'z' => true]);
		expect($merged['removed'])->toBe(['c', 'w']);

		expect(thold_dash_layout_merge(['order' => ['b', 'a', 'd'], 'expanded' => [], 'removed' => []], ['order' => ['a']], ['a', 'b', 'd']))->toBe(['order' => ['b', 'a', 'd'], 'expanded' => [], 'removed' => []]);
	
});

it('layout store saves and refuses an oversized layout', function () {
		CactiStubs::$requestVars['layout'] = json_encode(['order' => ['a']]);
		CactiStubs::willReturn('read_user_setting', json_encode(['order' => array_map(function ($i) {
			return str_repeat('x', 30) . $i;
		}, range(1, 80))]));

		expect(thold_dash_layout_store('thold_dash_layout', ['a']))->toBe('{"ok":true}');
		expect(CactiStubs::callsTo('set_user_setting')[0]['params'][1])->toBe('{"order":["a"],"expanded":[],"removed":[]}');

		CactiStubs::willReturn('read_user_setting', json_encode(['removed' => array_map(function ($i) {
			return str_repeat('x', 30) . $i;
		}, range(1, 80))]));

		expect(thold_dash_layout_store('thold_dash_layout', ['a']))->toContain('too many cards');
	
});

it('refresh intervals and their persistence', function () {
		expect(thold_dash_refresh_intervals())->toBe([0 => 'No Refresh', 60 => '1 Minute', 300 => '5 Minutes']);

		$GLOBALS['page_refresh_interval'] = null;

		expect(array_keys(thold_dash_refresh_intervals()))->toBe([0, 30, 60, 300]);
		expect(thold_dash_refresh_save('s'))->toContain('Invalid request');

		$_SERVER['REQUEST_METHOD']     = 'POST';
		$GLOBALS['thold_test_csrf_ok'] = true;

		CactiStubs::$requestVars['refresh'] = '45';

		expect(thold_dash_refresh_save('s'))->toContain('Invalid refresh interval');

		CactiStubs::$requestVars['refresh'] = '60';

		expect(thold_dash_refresh_store())->toBe('{"ok":true}');
		expect(array_column(CactiStubs::callsTo('set_user_setting'), 'params'))->toBe([['thold_dash_refresh', 60]]);
	
});

it('core timer mirrors cacti session rules', function () {
		CactiStubs::$configOptions['auth_cache_enabled'] = 'on';
		$_SESSION['cacti_remembers']                     = true;

		expect(thold_dash_core_timer()['seconds'])->toBe(99999999);

		unset($_SESSION['cacti_remembers']);
		CactiStubs::willAlwaysReturn('read_user_setting', 600);

		expect(thold_dash_core_timer())->toBe(['seconds' => 600, 'page' => '/cacti/logout.php?action=timeout', 'logout' => true]);

		CactiStubs::willAlwaysReturn('read_user_setting', 0);

		expect(thold_dash_core_timer()['seconds'])->toBe((int) ini_get('session.gc_maxlifetime'));

		CactiStubs::$configOptions['auth_method'] = 2;

		expect(thold_dash_core_timer()['logout'])->toBeFalse();
	
});

it('page refresh is armed only for an interval', function () {
		unset($GLOBALS['thold_test_page_refresh']);

		thold_dash_print_refresh(0, '/p');

		expect($GLOBALS)->not->toHaveKey('thold_test_page_refresh');

		thold_dash_print_refresh(60, '/p');

		expect($GLOBALS['thold_test_page_refresh'])->toBe(['seconds' => 60, 'page' => '/p', 'logout' => 'false']);
	
});

it('toolbar offers the site filter timespan and catalogue', function () {
		$html = thold_test_dashboard_capture(function () {
			thold_dash_toolbar(['options' => [-1 => 'All Sites', 0 => 'No Site', 4 => 'Edge & Co'], 'selected' => [0, 4]], ['begin' => 0, 'end' => 60, 'custom' => true, 'preset' => 0], ['ack'], ['ack' => ['title' => 'Awaiting']], 60);
		});

		expect($html)->toMatch('/<select id="site" class="tholdSiteFilter (select2-multi-count|multiselect)" multiple/');
		expect($html)->toContain('<option value="4" selected>Edge &amp; Co</option>');
		expect($html)->toContain('<option value="-1">All Sites</option>');
		expect($html)->toContain('<option value="0" selected>Custom</option>');
		expect($html)->toContain('<option value="7">Last Day</option>');
		expect($html)->toContain('<option value="ack">Awaiting</option>');
		expect($html)->toContain('<option value="60" selected>1 Minute</option>');
		expect(thold_dash_select2_multi())->toBe(file_exists($GLOBALS['config']['base_path'] . '/include/js/select2.js'));
	
});

it('health card', function () {
		thold_test_dashboard_seed(thold_test_dashboard_fleet());

		$html = thold_dash_body_health([]);

		expect($html)->toContain('within limits');
		expect($html)->toContain('--cc-pct:33.33');
		expect($html)->toContain('10 thresholds, 6 monitored</p>');
		expect($html)->toContain('<a class="ccTile ccTile--down tholdDashTileLink" href="/cacti/plugins/thold/thold_graph.php?action=thold&amp;state=101&amp;site_id=-1&amp;host_id=-1&amp;thold_template_id=-1&amp;data_template_id=-1&amp;rfilter=&amp;page=1" title="List these thresholds"><span class="ccTileValue">1</span><span class="ccTileLabel">Alert</span>');
		expect($html)->toContain('state=108');
		expect($html)->toContain('href="/cacti/plugins/thold/thold_graph.php?action=hoststat&amp;host_status=-4&amp;site_id=-1&amp;host_template_id=-1&amp;rfilter=&amp;page=1" title="Thresholds on devices that are not up');
		expect(thold_dash_card_state('health', []))->toBe('down');
	
});

it('tiles list one site and say when the list cannot follow the scope', function () {
		expect(thold_dash_list_url([3], 4))->toContain('state=4&site_id=3&');
		expect(thold_dash_list_url([0], 4))->toContain('state=4&site_id=-1&');
		expect(thold_dash_list_url([2, 3], 4))->toContain('state=4&site_id=-1&');

		thold_test_dashboard_seed([thold_test_dashboard_row(['site_id' => 3, 'bucket' => 3]), thold_test_dashboard_row(['id' => 2])]);

		expect(thold_dash_body_health([3]))->not->toContain('single Site');
		expect(thold_dash_body_health([2, 3]))->toContain('so the tiles list all Sites');
		expect(thold_dash_body_health([0]))->toContain('so the tiles list all Sites');
	
});

it('cards report an empty scope', function () {
		thold_test_dashboard_seed([]);

		foreach (['health', 'breached', 'templates', 'types', 'devices', 'offenders', 'ack', 'device_status', 'trend', 'recent'] as $key) {
			expect(thold_dash_card_body($key, []))->toContain('ccEmpty');
		}

		expect(thold_dash_body_events([]))->toContain('No threshold events');
		expect(thold_dash_card_body('unknown', []))->toBe('');
		expect(thold_dash_card_state('unknown', []))->toBe('');
		expect(thold_dash_card_state('ack', []))->toBe('');
		expect(thold_dash_card_state('device_status', []))->toBe('');
		expect(thold_dash_card_hint('unknown'))->toBe('');
	
});

it('health card with only disabled thresholds', function () {
		thold_test_dashboard_seed([thold_test_dashboard_row(['severity' => 7])]);

		expect(thold_dash_body_health([]))->toContain('N/A');
	
});

it('breached card lists alerts first within the row budget', function () {
		thold_test_dashboard_seed(thold_test_dashboard_fleet());

		$html = thold_dash_body_breached([]);

		expect(strpos($html, 'router - cpu'))->toBeLessThan(strpos($html, 'switch'));
		expect($html)->toContain('1d 1h');
		// A Notice has not reached its trigger, so how long it has breached is not known
		expect($html)->toContain('<td class="tholdDashNum" data-sort-value="">n/a</td><td class="tholdDashNum" data-sort-value="">N/A</td>');
		expect($html)->toContain('href="/cacti/graph.php?action=view&amp;local_graph_id=10&amp;rra_id=all"');
		expect(substr_count($html, '<tr><td class="tholdDashName"'))->toBe(4);

		thold_dash_body_breached([], 3);

		expect(thold_dash_cut())->toBe(3);
		expect(thold_dash_take(2, 5, 1))->toBe(2);
		expect(thold_dash_take(9, 2, 1))->toBe(1);
	
});

it('templates card ranks templates by breaches', function () {
		thold_test_dashboard_seed(thold_test_dashboard_fleet());
		thold_test_dashboard_seedLog();

		$html = thold_dash_body_templates([]);

		expect($html)->toContain('ccDistRow');
		expect(strpos($html, '>CPU<'))->toBeLessThan(strpos($html, 'Template 9'));
		expect($html)->toContain('No Template');
		expect(thold_dash_card_state('templates', []))->toBe('down');

		$panel = thold_dash_body_templates([], 4);

		// One bar fits beside the header, a row and the "+N more" line
		expect(substr_count($panel, 'ccDistRow'))->toBe(1);
		expect(thold_dash_cut())->toBe(2);
		expect(substr_count(thold_dash_body_templates([], 3), 'ccDistRow'))->toBe(0);
	
});

it('templates card without breaches shows no bars', function () {
		thold_test_dashboard_seed([thold_test_dashboard_row()]);

		expect(thold_dash_body_templates([]))->not->toContain('ccDistRow');
	
});

it('events and trend cards', function () {
		thold_test_dashboard_seed(thold_test_dashboard_fleet());
		thold_test_dashboard_seedLog();

		$html = thold_dash_body_events([]);

		expect($html)->toContain('<span class="ccStatValue">7</span>');
		expect($html)->toContain('ccStatDelta--none');
		expect($html)->toContain('Re-Alerts (1)');
		expect($html)->toContain('Warnings (4)');
		expect($html)->toContain('Re-Warnings (2)');
		expect(thold_dash_body_trend([]))->toContain('ccSparkLine--s3');
		expect(thold_dash_card_state('events', []))->toBe('down');

		$series = thold_dash_data([])['series'];

		expect(count($series['alerts']))->toBe(24);
		expect($series['alerts'][0])->toBe(3);
		expect($series['warnings'][23])->toBe(5);

		// The columns count only what the headline counts: new alerts and warnings
		expect($series['breaches'][0])->toBe(3);
		expect($series['breaches'][23])->toBe(4);
		expect(array_sum($series['breaches']))->toBe(7);
	
});

it('events card skips the change when the log no longer covers the previous period', function () {
		CactiStubs::$configOptions['thold_log_storage'] = '1';
		thold_test_dashboard_seedLog();

		expect(thold_dash_body_events([]))->not->toContain('ccStatDelta');
	
});

it('event severity falls from alerts to warnings to up', function () {
		$severity = function (array $totals): string {
			CactiStubs::reset();
			CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'AS bucket, SUM(', [['bucket' => 1] + $totals]);
			thold_dash_user(++$GLOBALS['__thold_dash_user']);

			return thold_dash_card_state('trend', [1]);
		};

		expect($severity(['alerts' => 0, 'warnings' => 2]))->toBe('warn');

		// A repeated warning is a warning, not an alert
		expect($severity(['realerts' => 0, 'rewarnings' => 1]))->toBe('warn');
		expect($severity(['realerts' => 1]))->toBe('down');
		expect($severity([]))->toBe('up');
	
});

it('types card', function () {
		thold_test_dashboard_seed(array_merge(thold_test_dashboard_fleet(), [thold_test_dashboard_row(['id' => 11, 'thold_type' => 7])]));

		$html = thold_dash_body_types([]);

		expect($html)->toContain('Baseline Deviation');
		expect($html)->toContain('<td>High / Low</td><td class="tholdDashNum" data-sort-value="9">9</td><td class="tholdDashNum" data-sort-value="3">3</td>');
	
});

it('devices card', function () {
		thold_test_dashboard_seed(thold_test_dashboard_fleet());
		thold_test_dashboard_seedLog();

		$html = thold_dash_body_devices([]);

		expect($html)->toContain('href="/cacti/plugins/thold/thold_graph.php?action=thold&amp;state=-1&amp;site_id=-1&amp;host_id=1&amp;thold_template_id=-1&amp;data_template_id=-1&amp;rfilter=&amp;page=1"');
		expect($html)->toContain('switch');
		expect($html)->not->toContain('host_id=4');

		thold_test_dashboard_seed([thold_test_dashboard_row(['host_id' => 3, 'hdescription' => '', 'severity' => 1])]);
		thold_dash_user(++$GLOBALS['__thold_dash_user']);

		expect(thold_dash_body_devices([], 1))->toContain('Device 3');
		expect(thold_dash_cut())->toBe(0);
	
});

it('offenders card skips thresholds out of scope', function () {
		thold_test_dashboard_seed(thold_test_dashboard_fleet());
		thold_test_dashboard_seedLog();

		$html = thold_dash_body_offenders([]);

		expect(strpos($html, '>switch<'))->toBeLessThan(strpos($html, '>router<'));
		expect(CactiStubs::callsTo('db_fetch_assoc_prepared')[0]['sql'])->toContain('tl.status IN (3, 4)');
		expect(substr_count($html, '<tr><td class="tholdDashName"'))->toBe(3);
		expect($html)->not->toContain('Threshold 99');
	
});

it('offenders card counts the thresholds past its list', function () {
		$rows   = [];
		$events = [];

		foreach (range(1, 30) as $id) {
			$rows[]   = thold_test_dashboard_row(['id' => $id]);
			$events[] = ['id' => $id, 'events' => $id, 'last' => time()];
		}

		thold_test_dashboard_seed($rows);
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'COUNT(*) AS events', $events);

		expect(thold_dash_body_offenders([]))->toContain('The 25 noisiest of 30 are shown.');

		$shown = substr_count(thold_dash_body_offenders([], 5), '<tr><td class="tholdDashName"');

		expect($shown + thold_dash_cut())->toBe(30);

		// Nothing awaits an acknowledgment, so the log is not searched for when it started to
		expect(array_filter(CactiStubs::callsTo('db_fetch_assoc_prepared'), fn ($call) => strpos($call['sql'], 'AS since') !== false))->toBe([]);
	
});

it('ack card lists oldest first', function () {
		thold_test_dashboard_seed(thold_test_dashboard_fleet());

		// Threshold 5 restored after it alerted: its wait runs from the alert, not the restoral
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'AS since', [['id' => 3, 'since' => time() - 600], ['id' => 5, 'since' => time() - 7200]]);

		$html = thold_dash_body_ack([]);

		expect(strpos($html, 'raw name'))->toBeLessThan(strpos($html, 'router - cpu'));
		expect($html)->toContain('data-sort-value="7200">2h</td>');
		$sql = implode(' ', array_column(CactiStubs::callsTo('db_fetch_assoc_prepared'), 'sql'));

		expect($sql)->toContain('tl.time > IFNULL(ak.acked, 0)');

		// With reset acknowledgment a restoral clears the flag without logging an acknowledgment
		expect(preg_replace('/\s+/', ' ', $sql))->toContain('WHERE a.type = 99 OR (ad.reset_ack = "on" AND a.status IN (0, 5))');
		expect($html)->toContain('Ack Required');
		expect($html)->toContain('state=4&amp;site_id=-1&amp;');
		expect($html)->toContain('List all 2 in the Thresholds tab');
		expect(thold_dash_body_ack([], 10))->not->toContain('Thresholds tab');
		expect(thold_dash_card_state('ack', []))->toBe('warn');
	
});

it('device status card classifies devices as the device status tab does', function () {
		CactiStubs::willReturnFor('db_fetch_assoc', 'FROM host AS h1', [
			thold_test_dashboard_device([]),
			thold_test_dashboard_device(['status' => 3, 'thold_failure_count' => 2, 'status_event_count' => 2]),
			thold_test_dashboard_device(['status' => 2, 'thold_failure_count' => 2, 'status_event_count' => 5]),
			thold_test_dashboard_device(['status' => 1]),
			thold_test_dashboard_device(['status' => 0]),
			thold_test_dashboard_device(['status' => 4]),
			thold_test_dashboard_device(['disabled' => 'on', 'availability_method' => 0]),
			thold_test_dashboard_device(['availability_method' => 0, 'status' => 1]),
		]);

		// The override reached on an up device makes it Down; a recovering device stays Recovering
		expect(thold_dash_device_counts([]))->toBe(['up' => 1, 'down' => 2, 'recovering' => 1, 'unknown' => 1, 'error' => 1, 'disabled' => 1, 'notmon' => 2]);

		$html = thold_dash_body_device_status([]);

		expect($html)->toContain('href="/cacti/plugins/thold/thold_graph.php?action=hoststat&amp;host_status=3&amp;site_id=-1&amp;host_template_id=-1&amp;rfilter=&amp;page=1"');
		expect($html)->toContain('host_status=-5&amp;');
		expect($html)->toContain('<span class="ccTileValue">1</span><span class="ccTileLabel">Error</span>');
		expect(thold_dash_card_state('device_status', []))->toBe('down');
	
});

it('device status card follows the site scope', function () {
		CactiStubs::willReturnFor('db_fetch_assoc', 'FROM host AS h1', [thold_test_dashboard_device(['status' => 2])]);

		expect(thold_dash_card_state('device_status', [4]))->toBe('warn');
		expect(CactiStubs::callsTo('db_fetch_assoc')[0]['sql'])->toContain('(h.site_id IN (4))');

		$html = thold_dash_body_device_status([0, 4]);

		expect($html)->not->toContain('>Error<');
		expect(CactiStubs::callsTo('db_fetch_assoc')[1]['sql'])->toContain('(h.site_id IN (4) OR (h.id IS NULL OR NOT EXISTS (SELECT 1 FROM sites AS ns WHERE ns.id = h.site_id)))');
		expect($html)->toContain('so the tiles list all Sites');
		expect(thold_dash_body_device_status([4]))->toContain('host_status=2&amp;site_id=4&amp;');
		// The tab's No Site leaves out devices whose Site was deleted, so No Site lists all Sites
		expect(thold_dash_hoststat_url([0], 2))->toBe('/cacti/plugins/thold/thold_graph.php?action=hoststat&host_status=2&site_id=-1&host_template_id=-1&rfilter=&page=1');
		expect(thold_dash_body_device_status([0]))->toContain('so the tiles list all Sites');

		CactiStubs::reset();
		CactiStubs::willReturnFor('db_fetch_assoc', 'FROM host AS h1', [thold_test_dashboard_device([])]);
		thold_dash_user(++$GLOBALS['__thold_dash_user']);

		expect(thold_dash_card_state('device_status', []))->toBe('up');

		CactiStubs::reset();
		CactiStubs::willReturnFor('db_fetch_assoc', 'FROM host AS h1', [thold_test_dashboard_device([]), thold_test_dashboard_device(['status' => 4])]);
		thold_dash_user(++$GLOBALS['__thold_dash_user']);

		// An Error device makes the card red, like its tile
		expect(thold_dash_card_state('device_status', []))->toBe('down');
	
});

it('recent card labels every event', function () {
		thold_test_dashboard_seedLog();

		$html = thold_dash_body_recent([], 5);

		expect($html)->toContain('ccPill--down">Alert<');
		expect($html)->toContain('Acknowledged');
		expect($html)->toContain('<td class="tholdDashName" title="m">m</td>');

		// The per-poll Baseline and Time Based breach samples are not events
		expect(CactiStubs::callsTo('db_fetch_assoc_prepared')[0]['sql'])->toContain('WHERE (tl.status NOT IN (1, 6) AND tl.time BETWEEN ? AND ?');

		$labels = [];

		foreach ([[4, 0], [2, 0], [3, 0], [8, 0], [7, 0], [5, 0], [0, 99]] as [$status, $type]) {
			$labels[] = thold_dash_event_label($status, $type)[0];
		}

		expect($labels)->toBe(['Alert', 'Re-Alert', 'Warning', 'Re-Warning', 'Alert to Warning', 'Restored', 'Acknowledged']);
	
});

it('run statistics from the poller hook', function () {
		CactiStubs::$configOptions['stats_thold']     = 'Time:240.00 Tholds:12 TotalDevices:4 DownDevices:1 NewDownDevices:0 junk';
		CactiStubs::$configOptions['poller_interval'] = '300';

		$run = thold_dash_run_stats();

		expect($run['daemon'])->toBeFalse();
		expect($run['runs'][0]['stats']['Tholds'])->toBe(12.0);
		expect(thold_dash_run_severity($run))->toBe('warn');

		$html = thold_dash_body_run_stats();

		expect($html)->toContain('stroke-dasharray="80.00 100"');
		expect($html)->toContain('Main Poller');
		expect($html)->not->toContain('Threshold Daemon');

		CactiStubs::$configOptions['stats_thold'] = 'Time:1.00';

		expect(thold_dash_card_state('run_stats', []))->toBe('up');
	
});

it('run statistics from the daemon', function () {
		CactiStubs::$configOptions['thold_daemon_enable']    = 'on';
		CactiStubs::$configOptions['stats_thold_1']          = 'Time:2.50 TotalDevices:4 DownDevices:0 NewDownDevices:0 Threads:2 Thresholds:30';
		CactiStubs::$configOptions['thold_daemon_heartbeat'] = (string) microtime(true);
		CactiStubs::willReturn('db_fetch_assoc', [['id' => 1, 'name' => 'Main'], ['id' => 2, 'name' => 'Remote']]);
		CactiStubs::willReturn('db_fetch_cell', 3);

		$run = thold_dash_run_stats();

		expect($run['daemon'])->toBeTrue();
		expect($run['interval'])->toBe(300);
		expect($run['runs'])->toHaveCount(1);
		expect($run['queued'])->toBe(3);
		expect(thold_dash_run_severity($run))->toBe('up');

		CactiStubs::willReturn('db_fetch_assoc', [['id' => 1, 'name' => 'Main']]);

		$html = thold_dash_body_run_stats();

		expect($html)->toContain('Heartbeat');
		expect($html)->toContain('<td class="tholdDashNum" data-sort-value="30">30</td>');

		// The daemon evaluates on its own, so the poller's run time is its housekeeping
		expect($html)->toContain('housekeeping of a 300 s polling interval');
		expect($html)->toContain('>Housekeeping<');
		expect($html)->not->toContain('Run Time');

		CactiStubs::$configOptions['thold_daemon_heartbeat'] = '';
		CactiStubs::willReturn('db_fetch_assoc', []);

		$html = thold_dash_body_run_stats();

		expect($html)->toContain('Not Running');
		expect($html)->toContain('No threshold run');
		expect(thold_dash_run_severity(['daemon' => true, 'heartbeat' => 0.0, 'interval' => 300, 'runs' => []]))->toBe('down');
		expect(thold_dash_run_severity(['daemon' => false, 'heartbeat' => 0.0, 'interval' => 300, 'runs' => []]))->toBe('');
	
});

it('run statistics fit the panel rows', function () {
		CactiStubs::$configOptions['thold_daemon_enable']    = 'on';
		CactiStubs::$configOptions['thold_daemon_heartbeat'] = (string) microtime(true);

		foreach (range(1, 6) as $id) {
			CactiStubs::$configOptions['stats_thold_' . $id] = 'Time:1.00 TotalDevices:4 DownDevices:0 Thresholds:3';
		}

		CactiStubs::willAlwaysReturn('db_fetch_assoc', array_map(fn ($id) => ['id' => $id, 'name' => 'Collector ' . $id], range(1, 6)));

		expect(substr_count(thold_dash_body_run_stats(), '<td>Collector '))->toBe(6);

		// The daemon note, gauge and header take five of eight rows, one goes to "+N more"
		expect(substr_count(thold_dash_body_run_stats(8), '<td>Collector '))->toBe(2);
		expect(thold_dash_cut())->toBe(4);
		expect(substr_count(thold_dash_card_body('run_stats', [], 5), '<td>Collector '))->toBe(1);
	
});

it('notification queue card', function () {
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'FROM notification_queue', ['pending' => 2, 'retrying' => 1, 'sent' => 3, 'failed' => 1]);

		$html = thold_dash_body_notify([4]);

		expect($html)->toContain('75% of notifications delivered');
		expect($html)->toContain('href="/cacti/plugins/thold/notify_queue.php"');
		expect(thold_dash_card_state('notify', [4]))->toBe('down');
		expect(CactiStubs::callsTo('db_fetch_row_prepared')[0]['sql'])->toContain('WHERE (h.site_id IN (?))');

		CactiStubs::reset();
		CactiStubs::willReturn('db_fetch_row_prepared', ['retrying' => 1]);

		expect(thold_dash_card_state('notify', []))->toBe('warn');

		CactiStubs::willReturn('db_fetch_row_prepared', []);

		expect(thold_dash_body_notify([]))->not->toContain('delivered');
		expect(CactiStubs::callsTo('db_fetch_row_prepared')[1]['sql'])->not->toContain('nq.host_id IN');
		expect(thold_dash_card_state('notify', []))->toBe('up');
	
});

it('notification queue counts only devices the user may see', function () {
		CactiStubs::$configOptions['auth_method'] = '1';
		CactiStubs::willReturn('get_allowed_devices', [['id' => '4'], ['id' => '9']]);

		thold_dash_notify_counts([]);
		thold_dash_notify_counts([2]);

		$calls = CactiStubs::callsTo('db_fetch_row_prepared');

		expect($calls[0]['sql'])->toContain('WHERE nq.host_id IN (4, 9)');
		expect($calls[1]['sql'])->toContain('WHERE (h.site_id IN (?)) AND nq.host_id IN (4, 9)');
		expect(CactiStubs::callsTo('get_allowed_devices'))->toHaveCount(1);

		thold_dash_user(++$GLOBALS['__thold_dash_user']);
		thold_dash_notify_counts([]);

		expect(CactiStubs::callsTo('db_fetch_row_prepared')[2]['sql'])->toContain('WHERE 1 = 0');
	
});

it('hints tell live cards from timespan cards', function () {
		foreach (array_keys(thold_dash_card_catalog()) as $key) {
			expect(thold_dash_card_hint($key))->not->toBe('');
		}

		expect(thold_dash_card_hint('health'))->toEndWith('· now');
		expect(thold_dash_card_hint('events'))->toEndWith('· Last Day');

		CactiStubs::$configOptions['thold_log_storage'] = '-1';

		expect(thold_dash_retention())->toBe(0);

		thold_dash_window(['begin' => time() - 90 * 86400, 'end' => time(), 'custom' => true, 'preset' => 0]);
		CactiStubs::$configOptions['thold_log_storage'] = '';

		expect(thold_dash_retention())->toBe(31);
		expect(thold_dash_card_hint('recent'))->toContain('the log is kept for 31 days');
		expect(thold_dash_card_hint('recent'))->toContain(' to ');
	
});

it('buckets cover the timespan', function () {
		expect(thold_dash_bucket_count(['begin' => 0, 'end' => 86400]))->toBe(24);
		expect(thold_dash_bucket_seconds(['begin' => 0, 'end' => 86400]))->toBe(3600);
		expect(thold_dash_bucket_count(['begin' => 0, 'end' => 150]))->toBe(2);
		expect(thold_dash_bucket_count(['begin' => 0, 'end' => 30]))->toBe(1);
	
});

it('cards need the realms of their pages', function () {
		CactiStubs::willAlwaysReturn('is_realm_allowed', false);

		$meta = thold_dash_card_meta();

		expect($meta)->not->toHaveKey('run_stats');
		expect($meta)->not->toHaveKey('notify');
		expect($meta)->toHaveKey('health');
		expect(thold_dash_render_card('run_stats', []))->toBe('');
		expect(thold_dash_card_available('unknown'))->toBeFalse();
	
});

it('render card wraps the body in chrome', function () {
		thold_test_dashboard_seed(thold_test_dashboard_fleet());

		$html = thold_dash_render_card('ack', [], true);

		expect($html)->toContain('data-card="ack" data-severity="warn"');
		expect($html)->toContain('ccCardExpanded');
	
});

it('site options list sites holding thresholds', function () {
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'SELECT DISTINCT h.site_id', [['site_id' => 4], ['site_id' => 0]]);
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'FROM sites WHERE id IN', [['id' => 4, 'name' => 'Edge'], ['id' => 8, 'name' => 'Old']]);

		expect(thold_dash_site_options([8]))->toBe([-1 => 'All Sites', 0 => 'No Site', 4 => 'Edge', 8 => 'Old']);
		expect(CactiStubs::callsTo('db_fetch_assoc_prepared')[1]['params'])->toBe([4, 8]);

		// One DISTINCT query, not the threshold rows
		expect(CactiStubs::callsTo('db_fetch_assoc_prepared')[0]['sql'])->not->toContain('td.lastread');

		CactiStubs::reset();

		expect(thold_dash_site_options())->toBe([-1 => 'All Sites', 0 => 'No Site']);
	
});

it('card endpoint renders known cards for a valid post', function () {
		expect(thold_dash_card_ajax())->toContain('Invalid request');
		expect(thold_dash_layout_save())->toContain('Invalid request');

		$_SERVER['REQUEST_METHOD']       = 'POST';
		$GLOBALS['thold_test_csrf_ok']   = true;
		CactiStubs::$requestVars['card'] = 'nope';

		expect(thold_dash_card_ajax())->toContain('Unknown card');

		thold_test_dashboard_seed(thold_test_dashboard_fleet());
		CactiStubs::$requestVars['card']     = 'ack';
		CactiStubs::$requestVars['expanded'] = '1';

		$response = json_decode(thold_dash_card_ajax(), true);

		expect($response['card'])->toBe('ack');
		expect($response['html'])->toContain('ccCardExpanded');

		CactiStubs::$requestVars['layout'] = json_encode(['order' => ['ack']]);

		expect(thold_dash_layout_save())->toBe('{"ok":true}');
	
});

it('card requests use the timespan the page shows', function () {
		expect(thold_dash_posted_window())->toBeNull();

		CactiStubs::$requestVars += ['span_preset' => '0', 'span_begin' => '1000', 'span_end' => '5000'];

		expect(thold_dash_posted_window())->toBe(['begin' => 1000, 'end' => 5000, 'custom' => true, 'preset' => 0]);

		// A preset is worked out again from now
		CactiStubs::$requestVars['span_preset'] = (string) GT_LAST_DAY;

		$window = thold_dash_posted_window();

		expect($window['end'] - $window['begin'])->toBe(86400);
		expect($window['end'])->toBeGreaterThanOrEqual(time() - 5);
		expect($window['custom'])->toBeFalse();

		// Anchored to the last poll, as the page is
		$anchor = time() - 120;

		CactiStubs::$configOptions['poller_lastrun_1'] = (string) $anchor;

		expect(thold_dash_posted_window()['end'])->toBe($anchor);

		unset(CactiStubs::$configOptions['poller_lastrun_1']);

		// A calendar period ending in the future stops at now unless graphs may show the future
		$GLOBALS['thold_test_future_span'] = true;

		expect(thold_dash_posted_window()['end'])->toBeLessThanOrEqual(time());

		// first_weekdayid, then allow_graph_dates_in_future
		CactiStubs::willReturn('read_user_setting', '1');
		CactiStubs::willReturn('read_user_setting', 'on');

		expect(thold_dash_posted_window()['end'])->toBeGreaterThan(time() + 3000);

		unset($GLOBALS['thold_test_future_span']);

		CactiStubs::$requestVars['span_end'] = '1000';

		expect(thold_dash_posted_window())->toBeNull();

		CactiStubs::$requestVars['span_end'] = '5e3';

		expect(thold_dash_posted_window())->toBeNull();

		CactiStubs::$requestVars['span_end'] = (string) PHP_INT_MAX;

		expect(thold_dash_posted_window())->toBeNull();

		CactiStubs::$requestVars['span_begin'] = (string) PHP_INT_MIN;
		CactiStubs::$requestVars['span_end']   = '5000';

		expect(thold_dash_posted_window())->toBeNull();

		// The card endpoint renders for the posted range
		thold_test_dashboard_seed(thold_test_dashboard_fleet());
		$_SERVER['REQUEST_METHOD']     = 'POST';
		$GLOBALS['thold_test_csrf_ok'] = true;
		CactiStubs::$requestVars       = ['card' => 'health', 'span_preset' => '0', 'span_begin' => '1000', 'span_end' => '5000'];

		thold_dash_card_ajax();

		expect(thold_dash_window()['begin'])->toBe(1000);

		CactiStubs::$requestVars = ['cards' => '{}', 'span_preset' => '0', 'span_begin' => '2000', 'span_end' => '5000'];

		thold_dash_cards_ajax();

		expect(thold_dash_window()['begin'])->toBe(2000);

		thold_dash_live(false);
	
});

it('refresh all renders the cards live from one dataset', function () {
		expect(thold_dash_cards_ajax())->toContain('Invalid request');

		thold_test_dashboard_seed(thold_test_dashboard_fleet());
		$_SERVER['REQUEST_METHOD']        = 'POST';
		$GLOBALS['thold_test_csrf_ok']    = true;
		CactiStubs::$requestVars['cards'] = json_encode(['ack' => true, 'nope' => false, 'breached' => false]);

		$response = json_decode(thold_dash_cards_ajax(), true);

		expect(array_keys($response['cards']))->toBe(['ack', 'breached']);
		expect($response['cards']['ack'])->toContain('ccCardExpanded');
		expect($response['cards']['breached'])->not->toContain('ccCardExpanded');
		expect(thold_dash_live())->toBeTrue();
		expect(array_filter(CactiStubs::callsTo('db_fetch_assoc_prepared'), fn ($call) => strpos($call['sql'], 'td.lastread') !== false))->toHaveCount(1);

		CactiStubs::$requestVars['cards'] = 'not json';

		expect(thold_dash_cards_ajax())->toBe('{"cards":[]}');

		thold_dash_live(false);
	
});

it('dashboard is the first threshold tab', function () {
		CactiStubs::$requestVars['action'] = 'dashboard';

		$html = thold_test_dashboard_capture('thold_tabs');

		expect($html)->toContain("<li><a class='tab selected' href='/cacti/plugins/thold/thold_graph.php?action=dashboard'>Dashboard</a></li>");
		expect(strpos($html, 'action=dashboard'))->toBeLessThan(strpos($html, 'action=thold'));
	
});

it('page prints the toolbar grid and adapter', function () {
		thold_test_dashboard_seed(thold_test_dashboard_fleet());
		CactiStubs::willAlwaysReturn('read_user_setting', '');

		$html = thold_test_dashboard_capture('thold_dash_page');

		expect($html)->toContain('plugins/thold/css/dashboard.css');
		expect($html)->toContain('plugins/thold/js/thold_dashboard.js?v=');
		expect($html)->toContain('<div id="thold_dashboard" class="ccGrid" data-scope="-1"');
		expect($html)->toContain('data-reload="thold_graph.php?action=dashboard&amp;site=-1"');
		expect(substr_count($html, '<section class="ccCard'))->toBe(13);
		expect($html)->toContain('initTholdDashboard();');
		expect($html)->toContain('"health":"Threshold Health"');
	
});
