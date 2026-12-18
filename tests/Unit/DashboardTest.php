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

// Records as tests/Behaviour/InstallAndUpgradeTest.php does, whichever is defined first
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
final class DashboardTest extends TestCase {
	/**
	 * Every test renders for its own user so the per-user memoization in
	 * includes/dashboard.php never leaks a previous test's rows.
	 *
	 * @var int
	 */
	private static $user = 1000;

	/**
	 * @return void
	 */
	public static function setUpBeforeClass(): void {
		self::loadPluginSource('includes/functions.php');
		self::loadPluginConstants();
		self::loadPluginSource('includes/dashboard.php');
	}

	/**
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$GLOBALS['graph_timespans']       = [GT_LAST_DAY => 'Last Day'];
		$GLOBALS['page_refresh_interval'] = [60 => '1 Minute', 300 => '5 Minutes'];
		$GLOBALS['thold_test_csrf_ok']    = false;
		$_SERVER['REQUEST_METHOD']        = 'GET';

		thold_dash_user(++self::$user);
		thold_dash_window(['begin' => time() - 86400, 'end' => time(), 'custom' => false, 'preset' => GT_LAST_DAY]);
		thold_dash_cut(0, true);

		// Every realm is granted unless a test says otherwise.
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'FROM plugin_realms', 5);
		CactiStubs::willAlwaysReturn('is_realm_allowed', true);
	}

	/**
	 * @return void
	 */
	protected function tearDown(): void {
		thold_dash_user(0);
		unset($_SERVER['REQUEST_METHOD']);

		parent::tearDown();
	}

	/**
	 * Verify that the device pager reads a fresh count after a state change.
	 *
	 * @return void
	 */
	public function testDeviceStatusCountTracksChangesBetweenRequests(): void {
		$count = 0;
		$where = 'h.status = 1';

		CactiStubs::willReturn('db_fetch_cell', '0');
		CactiStubs::willReturn('db_fetch_cell', '1');

		thold_get_allowed_devices($where, 'h.description', 10, $count, -1);
		$this->assertSame('0', $count);

		thold_get_allowed_devices($where, 'h.description', 10, $count, -1);
		$this->assertSame('1', $count);

		foreach (CactiStubs::callsTo('db_fetch_cell') as $call) {
			$this->assertStringContainsString($where, $call['sql']);
		}
	}

	/**
	 * A threshold row as thold_dash_thresholds() selects it.
	 *
	 * @param array $overrides Columns to change.
	 *
	 * @return array
	 */
	public static function row(array $overrides = []): array {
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

	/**
	 * One threshold in every state, on three devices and two templates.
	 *
	 * @return array
	 */
	public static function fleet(): array {
		return [
			self::row(['id' => 1, 'severity' => 1, 'lastread' => '95', 'thold_template_id' => 7, 'template_name' => 'CPU', 'lastchanged_ts' => time() - 90061]),
			self::row(['id' => 2, 'severity' => 3, 'host_id' => 2, 'hdescription' => 'switch', 'thold_template_id' => 7, 'template_name' => 'CPU']),
			self::row(['id' => 3, 'severity' => 4, 'lastread' => 'n/a', 'acknowledgment' => 'on']),
			self::row(['id' => 4, 'severity' => 2, 'thold_type' => 1, 'thold_template_id' => 9]),
			self::row(['id' => 5, 'severity' => 6, 'acknowledgment' => 'on', 'name_cache' => '', 'host_id' => 3, 'lastchanged_ts' => 0]),
			self::row(['id' => 6, 'severity' => 7, 'host_id' => 4, 'hdisabled' => 'on']),
			self::row(['id' => 7, 'thold_type' => 2, 'local_graph_id' => 0, 'host_id' => 5, 'hstatus' => 0, 'site_id' => 4, 'bucket' => 4]),
			self::row(['id' => 8, 'recovered' => 1]),
			self::row(['id' => 9, 'host_id' => 7, 'hstatus' => 2, 'acknowledgment' => 'on']),
			self::row(['id' => 10, 'host_id' => 8, 'hstatus' => 1]),
		];
	}

	/**
	 * Answer the threshold query with $rows.
	 *
	 * @param array $rows The threshold rows.
	 *
	 * @return void
	 */
	private function seed(array $rows): void {
		// A later match never replaces an earlier one, so start the stubs afresh.
		CactiStubs::reset();
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'FROM plugin_realms', 5);
		CactiStubs::willAlwaysReturn('is_realm_allowed', true);
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'td.acknowledgment, td.lastread', $rows);
	}

	/**
	 * Answer the log queries: totals, buckets, grouped breaches and recent rows.
	 *
	 * @return void
	 */
	private function seedLog(): void {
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

	/**
	 * Capture what a callable prints.
	 *
	 * @param callable $fn The callable.
	 *
	 * @return string
	 */
	private function capture(callable $fn): string {
		ob_start();

		try {
			$fn();
		} finally {
			$output = (string) ob_get_clean();
		}

		return $output;
	}

	public function testSiteListNormalizesValuesAndAllSites(): void {
		$this->assertSame([0, 3, 5], thold_dash_site_list('5, 3,x,0,3,-2'));
		$this->assertSame([2], thold_dash_site_list(['2', [], 'a']));
		$this->assertSame([], thold_dash_site_list('3,-1'));
		$this->assertSame([], thold_dash_site_list(null));
		$this->assertSame('-1', thold_dash_site_value([]));
		$this->assertSame('0,4', thold_dash_site_value([0, 4]));
		$this->assertSame('?, ?, ?', thold_dash_placeholders(3));
	}

	public function testKnownSitesDropsDeletedSitesButKeepsNoSite(): void {
		$this->assertSame([0], thold_dash_known_sites([0]));

		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'FROM sites WHERE id IN', [['id' => 4]]);

		$this->assertSame([0, 4], thold_dash_known_sites([0, 4, 8]));
	}

	public function testResolveSiteRemembersARequestedScope(): void {
		CactiStubs::$requestVars['site'] = '4';
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'FROM sites WHERE id IN', [['id' => 4]]);

		$this->assertSame([4], thold_dash_resolve_site());
		$this->assertSame([['thold_dash_site', '4']], array_column(CactiStubs::callsTo('set_user_setting'), 'params'));

		CactiStubs::reset();
		CactiStubs::willReturn('read_user_setting', '0');

		$this->assertSame([0], thold_dash_resolve_site());
		$this->assertSame([], CactiStubs::callsTo('set_user_setting'));
	}

	public function testSiteClauseMatchesSitesAndDevicesWithoutOne(): void {
		$this->assertSame(['', []], thold_dash_site_clause([]));

		[$clause, $params] = thold_dash_site_clause([0, 2, 3]);

		$this->assertStringContainsString('h.site_id IN (?, ?)', $clause);
		$this->assertStringContainsString('NOT EXISTS (SELECT 1 FROM sites AS ns WHERE ns.id = h.site_id)', $clause);
		$this->assertSame([2, 3], $params);
		$this->assertStringNotContainsString('IN (', thold_dash_site_clause([0])[0]);
	}

	public function testWhereAppliesTheGraphPermissionsOfTheDashboardUser(): void {
		[$where, $params] = thold_dash_where([2], 'tl.time > ?', [9]);

		$this->assertSame('WHERE (h.site_id IN (?)) AND tl.time > ?', $where);
		$this->assertSame([2, 9], $params);
		$this->assertSame(['WHERE 1 = 1', []], thold_dash_where([]));

		// With authentication on and no user to render for, nothing is visible.
		CactiStubs::$configOptions['auth_method'] = '1';
		thold_dash_user(0);

		$this->assertSame(['WHERE 1 = 0', []], thold_dash_where([]));
	}

	public function testRealmCheckUsesTheGivenUserOrTheSession(): void {
		$this->assertTrue(thold_dash_realm_allowed('thold.php', 12));
		$this->assertSame([105, 12], CactiStubs::callsTo('is_realm_allowed')[0]['params']);
		$this->assertTrue(thold_dash_realm_allowed('thold.php'));
		$this->assertSame([105, false], CactiStubs::callsTo('is_realm_allowed')[1]['params']);

		CactiStubs::reset();

		$this->assertFalse(thold_dash_realm_allowed('thold.php', 12));
	}

	public function testThresholdStatesFollowTheSeverityAndEnabledFlags(): void {
		$states = array_map('thold_dash_threshold_state', self::fleet());

		$this->assertSame(['alert', 'warning', 'notice', 'baseline', 'ack', 'disabled', 'nodevice', 'recovered', 'nodevice', 'nodevice'], $states);
		$this->assertSame('ok', thold_dash_threshold_state(self::row()));
		$this->assertSame('ok', thold_dash_threshold_state(['hstatus' => '3']));
		$this->assertTrue(thold_dash_is_breach('notice'));
		$this->assertFalse(thold_dash_is_breach('ack'));
	}

	public function testThresholdNameFallsBackToTheRawNameAndThenTheId(): void {
		$this->assertSame('router - cpu', thold_dash_threshold_name(self::row()));
		$this->assertSame('raw name', thold_dash_threshold_name(self::row(['name_cache' => ' '])));
		$this->assertSame('Threshold 4', thold_dash_threshold_name(['id' => 4, 'name' => '', 'name_cache' => '']));
		$this->assertSame('Threshold 8', thold_dash_threshold_name(['threshold_id' => 8]));
	}

	public function testStateCountsAndTheirSeverity(): void {
		$this->seed(self::fleet());

		$counts = thold_dash_state_counts([]);

		$this->assertSame(['alert' => 1, 'baseline' => 1, 'warning' => 1, 'notice' => 1, 'ack' => 1, 'recovered' => 1, 'ok' => 0, 'disabled' => 1, 'nodevice' => 3, 'total' => 10], $counts);
		$this->assertSame('down', thold_dash_counts_severity($counts));
		$this->assertSame('warn', thold_dash_counts_severity(['ack' => 1]));
		$this->assertSame('up', thold_dash_counts_severity(['ok' => 2]));
		$this->assertSame('up', thold_dash_counts_severity(['recovered' => 1]));
		$this->assertSame('', thold_dash_counts_severity([]));

		// Memoized: the threshold query runs once per user and scope.
		thold_dash_state_counts([]);

		$this->assertCount(1, array_filter(CactiStubs::callsTo('db_fetch_assoc_prepared'), function ($call) {
			return strpos($call['sql'], 'td.lastread') !== false;
		}));
	}

	public function testCachesKeepOnlyTheCurrentUsersRows(): void {
		$this->seed(self::fleet());

		$queries = function (): int {
			return cacti_sizeof(array_filter(CactiStubs::callsTo('db_fetch_assoc_prepared'), function ($call) {
				return strpos($call['sql'], 'td.lastread') !== false;
			}));
		};

		$first = thold_dash_user();

		thold_dash_data([]);
		thold_dash_data([]);

		$this->assertSame(1, $queries());

		// Another user's render drops the first user's rows, so they are read again
		thold_dash_user(++self::$user);
		thold_dash_data([]);
		thold_dash_user($first);
		thold_dash_data([]);

		$this->assertSame(3, $queries());
	}

	/**
	 * Render as a web user who sees every graph, for the last day, with a
	 * window of its own so no earlier test's memo answers.
	 *
	 * @return void
	 */
	private function asCacheViewer(): void {
		thold_dash_user(0);
		thold_dash_window(['begin' => time() - 86400 - (++self::$user), 'end' => time(), 'custom' => false, 'preset' => GT_LAST_DAY]);
		CactiStubs::$configOptions['auth_method'] = '0';
	}

	/**
	 * A snapshot holding two Sites.
	 *
	 * @param int $age Seconds since it was taken.
	 *
	 * @return void
	 */
	private function seedSnapshot(int $age): void {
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

	public function testTheSnapshotAnswersOnlyWhatALiveReadWouldGive(): void {
		// Intropage panels are rendered per user, so they are always live
		$this->assertFalse(thold_dash_cache_eligible());

		$this->asCacheViewer();

		$this->assertTrue(thold_dash_cache_eligible());

		thold_dash_window(['begin' => 0, 'end' => 60, 'custom' => true, 'preset' => 0]);

		$this->assertFalse(thold_dash_cache_eligible());

		thold_dash_window(['begin' => 0, 'end' => 60, 'custom' => false, 'preset' => GT_LAST_DAY + 1]);

		$this->assertFalse(thold_dash_cache_eligible());

		thold_dash_window(['begin' => 0, 'end' => 60, 'custom' => false, 'preset' => GT_LAST_DAY]);
		CactiStubs::$configOptions['auth_method'] = '1';

		// With authentication, only a session user whose graph permissions hide nothing
		$this->assertFalse(thold_dash_cache_eligible());

		$_SESSION['sess_user_id'] = 7;
		CactiStubs::willReturn('get_simple_graph_perms', true);

		$this->assertTrue(thold_dash_cache_eligible());

		CactiStubs::willReturn('get_simple_graph_perms', false);

		$this->assertFalse(thold_dash_cache_eligible());
	}

	public function testCardsReadARecentSnapshotAndSayWhenItWasTaken(): void {
		$this->asCacheViewer();
		$this->seedSnapshot(60);

		$data = thold_dash_data([4]);

		$this->assertSame('cache', $data['source']);
		$this->assertSame(2, $data['states']['alert']);
		$this->assertSame(0, $data['states']['ok']);

		// All Sites adds the Sites together
		$all = thold_dash_data([]);

		$this->assertSame(['name' => 'CPU', 'total' => 7, 'breached' => 2, 'alerting' => 2, 'events' => 4], $all['templates'][7]);
		$this->assertSame(1, $all['totals']['alerts']);
		$this->assertSame([], array_filter(CactiStubs::callsTo('db_fetch_assoc_prepared'), fn ($call) => strpos($call['sql'], 'td.lastread') !== false));

		$html = thold_dash_render_card('health', [4]);

		$this->assertStringContainsString('Thresholds by current state · now · as of ' . date('H:i', time() - 60), $html);
		$this->assertStringNotContainsString('as of', thold_dash_render_card('device_status', [4]));
	}

	public function testAStaleSnapshotIsRebuiltForEveryThresholdAndKept(): void {
		$this->asCacheViewer();
		$this->seedSnapshot(3600);
		$this->seedLog();
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'td.acknowledgment, td.lastread', self::fleet());
		CactiStubs::willReturnFor('db_fetch_cell', 'GET_LOCK', 1);

		$data = thold_dash_data([4]);

		$this->assertSame('live', $data['source']);
		$this->assertSame(1, $data['states']['nodevice']);

		$store = CactiStubs::callsTo('db_execute_prepared');

		$this->assertCount(1, $store);
		$this->assertStringContainsString('REPLACE INTO plugin_thold_dashboard_cache', $store[0]['sql']);
		$this->assertSame('snapshot', $store[0]['params'][0]);
		$this->assertSame([0, 4], array_keys(json_decode($store[0]['params'][1], true)['buckets']));

		// The snapshot ignores graph permissions and the Site scope
		$threshold_sql = array_values(array_filter(CactiStubs::callsTo('db_fetch_assoc_prepared'), fn ($call) => strpos($call['sql'], 'td.lastread') !== false))[0]['sql'];

		$this->assertStringNotContainsString('h.site_id IN', $threshold_sql);

		// Both operations must use the same bounded name, even for a long database name.
		$locks = CactiStubs::callsTo('db_fetch_cell');
		$this->assertSame(1, preg_match('/^SELECT GET_LOCK\((.+), 0\)$/', $locks[0]['sql'], $match));
		$this->assertStringContainsString('> 64', $match[1]);
		$this->assertStringContainsString('SHA2(', $match[1]);
		$this->assertSame('SELECT RELEASE_LOCK(' . $match[1] . ')', $locks[1]['sql']);
	}

	public function testWhileAnotherRequestRebuildsTheSnapshotTheScopeIsReadLive(): void {
		$this->asCacheViewer();
		$this->seed(self::fleet());
		$this->asCacheViewer();
		CactiStubs::willReturnFor('db_fetch_cell', 'GET_LOCK', 0);

		$data = thold_dash_data([4]);

		$this->assertSame('live', $data['source']);
		$this->assertSame([], CactiStubs::callsTo('db_execute_prepared'));
		$this->assertStringContainsString('h.site_id IN (?)', array_values(array_filter(CactiStubs::callsTo('db_fetch_assoc_prepared'), fn ($call) => strpos($call['sql'], 'td.lastread') !== false))[0]['sql']);
	}

	public function testACardRefreshReadsLiveEvenWithARecentSnapshot(): void {
		$this->asCacheViewer();
		$this->seedSnapshot(60);
		CactiStubs::willReturnFor('db_fetch_cell', 'GET_LOCK', 1);

		thold_dash_live(true);

		try {
			$this->assertSame('live', thold_dash_data([4])['source']);
			$this->assertCount(1, CactiStubs::callsTo('db_execute_prepared'));
		} finally {
			thold_dash_live(false);
		}
	}

	public function testTheCardEndpointReadsLiveOnlyForARefresh(): void {
		$_SERVER['REQUEST_METHOD']           = 'POST';
		$GLOBALS['thold_test_csrf_ok']       = true;
		CactiStubs::$requestVars['card']     = 'run_stats';
		CactiStubs::$requestVars['live']     = '1';

		thold_dash_card_ajax();

		$this->assertTrue(thold_dash_live());

		CactiStubs::$requestVars['live'] = '0';

		thold_dash_card_ajax();

		$this->assertFalse(thold_dash_live());
	}

	public function testWithTheProcessRegistryTheSnapshotLockIsARegisteredTask(): void {
		// Any defined function stands in for core's registry host name lookup
		$GLOBALS['thold_task_registry_hostname']  = 'gethostname';
		$GLOBALS['thold_task_registry_converted'] = true;
		$GLOBALS['thold_task_shutdown']           = true;
		CactiStubs::willAlwaysReturn('db_fetch_insert_id', '23');

		try {
			$this->assertTrue(thold_dash_cache_lock(true));
			$this->assertFalse(thold_dash_cache_lock(false));

			$removed = array_values(array_filter(CactiStubs::callsTo('db_execute_prepared'), fn ($call) => strpos($call['sql'], 'DELETE FROM processes') !== false));

			$this->assertSame([], CactiStubs::callsTo('db_fetch_cell'));
			$this->assertSame(['thold', 'dashboard_cache', 0, getmypid(), 600], CactiStubs::callsTo('register_process')[0]['params']);
			$this->assertSame([23, 'thold', 'dashboard_cache', 0], end($removed)['params']);
		} finally {
			unset($GLOBALS['thold_task_registry_hostname'], $GLOBALS['thold_task_shutdown'], $GLOBALS['thold_task_ids']);
			$GLOBALS['thold_task_registry_converted'] = false;
		}
	}

	public function testTheSnapshotStoreGuardsItsTable(): void {
		CactiStubs::willReturn('db_table_exists', false);

		$this->assertNull(thold_dash_cache_get());

		CactiStubs::willReturnFor('db_fetch_row_prepared', 'FROM plugin_thold_dashboard_cache', ['data' => '{not json', 'last_update' => time()]);

		$this->assertNull(thold_dash_cache_get());

		CactiStubs::reset();

		$this->assertNull(thold_dash_cache_get());

		// The table is created when it is missing, then registered for removal on uninstall
		$GLOBALS['schema_calls'] = [];
		CactiStubs::willReturn('db_table_exists', false);

		$this->assertTrue(thold_dash_cache_set([], 5));
		$this->assertSame('api_plugin_db_table_create', $GLOBALS['schema_calls'][0][0]);
		$this->assertSame(900, thold_dash_cache_max_age());

		CactiStubs::$configOptions['poller_interval'] = '600';

		$this->assertSame(1800, thold_dash_cache_max_age());
	}

	public function testTheTholdRunRebuildsTheSnapshotOnlyWhileTheDashboardIsInUse(): void {
		CactiStubs::$configOptions['thold_dash_viewed'] = (string) (time() - 2 * 86400);

		$this->assertFalse(thold_dash_cache_refresh());
		$this->assertSame([], CactiStubs::callsTo('db_fetch_cell'));

		CactiStubs::$configOptions['thold_dash_viewed'] = (string) time();
		CactiStubs::willReturnFor('db_fetch_cell', 'GET_LOCK', 0);

		$this->assertFalse(thold_dash_cache_refresh());

		CactiStubs::reset();
		CactiStubs::willReturnFor('db_fetch_cell', 'GET_LOCK', 1);

		$this->assertTrue(thold_dash_cache_refresh(true));
		$this->assertStringContainsString('REPLACE INTO plugin_thold_dashboard_cache', CactiStubs::callsTo('db_execute_prepared')[0]['sql']);
		$this->assertSame(GT_LAST_DAY, thold_dash_window()['preset']);

		// Over the Last Day the page shows: from the last poll, through core's get_timespan()
		$anchor = time() - 120;
		$before = time();

		CactiStubs::$configOptions['poller_lastrun_1'] = (string) $anchor;

		$this->assertTrue(thold_dash_cache_refresh(true));
		$this->assertSame($anchor, thold_dash_window()['end']);

		$taken = (int) CactiStubs::callsTo('db_execute_prepared')[1]['params'][2];

		// Kept with the time it was built, not the poll it covers
		$this->assertGreaterThanOrEqual($before, $taken);
		$this->assertLessThanOrEqual(time(), $taken);
	}

	public function testOpeningTheDashboardIsNotedAtMostHourly(): void {
		CactiStubs::$configOptions['thold_dash_viewed'] = (string) (time() - 60);

		thold_dash_mark_viewed();

		$this->assertSame((string) (time() - 60), CactiStubs::$configOptions['thold_dash_viewed']);

		CactiStubs::$configOptions['thold_dash_viewed'] = (string) (time() - 7200);

		thold_dash_mark_viewed();

		$this->assertEqualsWithDelta(time(), (int) CactiStubs::$configOptions['thold_dash_viewed'], 2);
	}

	public function testSitesAddUpAndAMissingPreviousPeriodStaysMissing(): void {
		$a = thold_dash_empty_data(2, true);
		$b = thold_dash_empty_data(2, false);

		$a['previous']['breaches'] = 3;
		$a['devices'][1]           = ['name' => 'r1', 'total' => 1, 'breached' => 0, 'events' => 0];
		$b['devices'][2]           = ['name' => 'r2', 'total' => 1, 'breached' => 1, 'events' => 2];
		$b['series']['alerts']     = [1, 2, 9];

		$merged = thold_dash_merge([1 => $a, 2 => $b], [], 2, true);

		$this->assertSame(3, $merged['previous']['breaches']);
		$this->assertSame([1, 2], array_keys($merged['devices']));
		$this->assertSame([1, 2], $merged['series']['alerts']);
		$this->assertNull(thold_dash_merge([1 => $a], [], 2, false)['previous']);
		$this->assertSame([], thold_dash_merge([1 => $a], [2], 2, true)['devices']);
	}

	public function testTheBreachedListKeepsTheLongestAndCountsTheRest(): void {
		$rows = [];

		foreach (range(1, 120) as $id) {
			$rows[] = self::row(['id' => $id, 'severity' => 1, 'lastchanged_ts' => time() - $id]);
		}

		$this->seed($rows);

		$html = thold_dash_body_breached([]);

		$this->assertSame(100, substr_count($html, '<tr><td class="tholdDashName"'));
		$this->assertStringContainsString('The 100 longest breached of 120 are shown.', $html);

		thold_dash_body_breached([], 5);

		$this->assertSame(117, thold_dash_cut());
	}

	public function testFormatters(): void {
		$this->assertSame('N/A', thold_dash_num(null));
		$this->assertSame('N/A', thold_dash_num('x'));
		$this->assertSame('1,234.5', thold_dash_num(1234.5, 1));
		$this->assertSame('N/A', thold_dash_pct(null));
		$this->assertSame('50%', thold_dash_pct(50.0));
		$this->assertSame('99.5%', thold_dash_pct(99.5));
		$this->assertSame('N/A', thold_dash_duration(-1));
		$this->assertSame('N/A', thold_dash_duration(null));
		$this->assertSame('0s', thold_dash_duration(0));
		$this->assertSame('1h', thold_dash_duration(3600));
		$this->assertSame('1d 1h', thold_dash_duration(90061));
		$this->assertSame('2m 5s', thold_dash_duration(125));
		$this->assertSame('up', thold_dash_sev('good'));
		$this->assertSame('warn', thold_dash_sev('Recovering'));
		$this->assertSame('down', thold_dash_sev('error'));
		$this->assertSame('none', thold_dash_sev(''));
		$this->assertSame(100.0, thold_dash_clamp(140));
		$this->assertSame(0.0, thold_dash_clamp('x'));
		$this->assertSame(0.0, thold_dash_clamp(INF));
		$this->assertNull(thold_dash_delta(5, 0));
		$this->assertSame(50.0, thold_dash_delta(6, 4));
	}

	public function testChartMarkup(): void {
		$this->assertStringContainsString('<p class="ccEmpty">a &amp; b</p>', thold_dash_empty('a & b'));
		$this->assertStringContainsString('--cc-pct:40.00', thold_dash_ring(40, '40%', 'ok', 'up'));
		$this->assertStringNotContainsString('ccRingSub', thold_dash_ring(40, '40%'));
		$this->assertStringContainsString('ccTile--down tholdDashTileLink" href="/x?a=1&amp;b=2" title="t"', thold_dash_tiles([['value' => 1, 'label' => 'L', 'severity' => 'down', 'href' => '/x?a=1&b=2', 'title' => 't']]));
		$this->assertStringContainsString('<div class="ccTile ccTile--none">', thold_dash_tiles([['value' => 1, 'label' => 'L']]));
		$this->assertStringContainsString('ccStatDelta--none', thold_dash_stat('1', 'x', 0.0));
		$this->assertStringContainsString('ccStatDelta--down', thold_dash_stat('1', 'x', 10.0, false));
		$this->assertStringContainsString('ccStatDelta--up', thold_dash_stat('1', 'x', -10.0, false));
		$this->assertStringNotContainsString('ccStatDelta', thold_dash_stat('1', 'x'));
		$this->assertStringContainsString('ccPill--warn', thold_dash_pill('w', 'warning'));
		$this->assertSame('', thold_dash_stack([['count' => 0, 'severity' => 'up', 'label' => 'x']]));
		$this->assertStringContainsString('width:75.00%', thold_dash_stack([['count' => 3, 'severity' => 'up', 'label' => 'a'], ['count' => 1, 'severity' => 'down', 'label' => 'b'], ['count' => 0, 'severity' => 'warn', 'label' => 'c']]));

		$gauge = thold_dash_gauge(50, '1 s', 'of 300 s', 'up', [80]);

		$this->assertStringContainsString('stroke-dasharray="50.00 100"', $gauge);
		$this->assertStringContainsString('ccGaugeTick', $gauge);
		$this->assertStringNotContainsString('ccGaugeValue ', thold_dash_gauge(0, '0', '', 'up'));
		$this->assertStringContainsString('width:100.00%', thold_dash_distribution([['label' => 'a', 'value' => 0], ['label' => 'b', 'value' => 4, 'severity' => 'down']]));
		$this->assertStringContainsString('ccSpark--empty', thold_dash_multiline([['values' => [1], 'label' => 'a']], 'x'));

		$multi = thold_dash_multiline([['values' => [0, 2, 1], 'label' => 'Alerts'], ['values' => [], 'label' => 'None']], 'x');

		$this->assertStringContainsString('ccSparkLine--s1', $multi);
		$this->assertStringContainsString('ccStackChip--s2', $multi);
		$this->assertSame('0.00,14.00 100.00,14.00', thold_dash_polyline([0 => 1.0, 1 => 1.0], 1.0, 0.0, 2));
		$this->assertStringContainsString('<th class="tholdDashSortable tholdDashNum" data-sort="num">', thold_dash_th('n', true));
		$this->assertStringContainsString('data-sort-value=""', thold_dash_num_td('x', 'x'));
	}

	public function testDonutAndColumnsFallBackWithoutTheCoreHelpers(): void {
		$this->assertSame('', thold_dash_donut([['count' => 0, 'label' => 'a']], '0', 'x'));

		if (!function_exists('card_donut')) {
			$this->assertStringContainsString('ccDistRow', thold_dash_donut([['count' => 2, 'label' => 'a'], ['count' => 1, 'label' => 'b']], '3', 'x'));
			$this->assertStringContainsString('ccCols--empty', thold_dash_columns([], 'x', 'up'));
			$this->assertStringContainsString('ccColsBar--down', thold_dash_columns([0, 3], 'x', 'down'));

			self::requireExtractedCode('function card_donut($parts, $center, $sub, $legend) { return "<svg><title>t</title>" . count($parts) . "</svg>"; }
				function card_columns($values, $label, $severity) { return "core-columns"; }');
		}

		$this->assertSame('<svg>2</svg>', thold_dash_donut([['count' => 2, 'label' => 'a'], ['count' => 1, 'label' => 'b']], '3', 'x'));
		$this->assertSame('core-columns', thold_dash_columns([1], 'x', 'up'));
	}

	public function testCardChromeCarriesTheHintAndTools(): void {
		$html = thold_dash_card_chrome('k', 'Title <b>', 12, true, true, 'down', 'hint', 'BODY');

		$this->assertStringContainsString('class="ccCard ccW8 ccCardExpandable ccCardExpanded" data-card="k" data-severity="down" data-expandable="1" data-expanded="1"', $html);
		$this->assertStringContainsString('data-tool="expand"', $html);
		$this->assertStringContainsString('<p class="tholdDashHint">hint</p>BODY', $html);
		$this->assertStringContainsString('Title &lt;b&gt;', $html);

		$plain = thold_dash_card_chrome('k', 'T', 0, false, false, '', '', 'B');

		$this->assertStringContainsString('ccCard ccW1"', $plain);
		$this->assertStringNotContainsString('data-tool="expand"', $plain);
		$this->assertStringNotContainsString('tholdDashHint', $plain);
	}

	public function testLayoutNormalizeKeepsKnownCardsAndAppendsNewOnes(): void {
		$this->assertSame(['order' => ['a', 'b'], 'expanded' => []], thold_dash_layout_normalize(null, ['a', 'b']));
		$this->assertSame(['order' => ['b', 'c'], 'expanded' => ['b' => true]], thold_dash_layout_normalize(['order' => ['b', 'x', 'b', 1], 'removed' => ['a'], 'expanded' => ['b' => 1, 'x' => 1, 'c' => 0]], ['a', 'b', 'c']));
		$this->assertSame(['order' => ['b'], 'expanded' => []], thold_dash_layout_normalize(['order' => ['b']], ['a', 'b']));
	}

	public function testLayoutPostedAndMergedAcrossScopes(): void {
		$this->assertSame(['order' => [], 'expanded' => [], 'removed' => ['a']], thold_dash_layout_posted(['a']));

		CactiStubs::$requestVars['layout'] = json_encode(['order' => ['b', 'a'], 'expanded' => ['a' => true]]);

		$posted = thold_dash_layout_posted(['a', 'b', 'c']);

		$this->assertSame(['order' => ['b', 'a'], 'expanded' => ['a' => true], 'removed' => ['c']], $posted);
		$this->assertSame($posted, thold_dash_layout_merge($posted, null, ['a', 'b', 'c']));

		$merged = thold_dash_layout_merge($posted, ['order' => ['z', 'a', 'b', 'c', 'y'], 'expanded' => ['z' => true, 'q' => true], 'removed' => ['w', 'c']], ['a', 'b', 'c']);

		$this->assertSame(['z', 'b', 'a', 'y'], $merged['order']);
		$this->assertSame(['a' => true, 'z' => true], $merged['expanded']);
		$this->assertSame(['c', 'w'], $merged['removed']);

		$this->assertSame(['order' => ['b', 'a', 'd'], 'expanded' => [], 'removed' => []], thold_dash_layout_merge(['order' => ['b', 'a', 'd'], 'expanded' => [], 'removed' => []], ['order' => ['a']], ['a', 'b', 'd']));
	}

	public function testLayoutStoreSavesAndRefusesAnOversizedLayout(): void {
		CactiStubs::$requestVars['layout'] = json_encode(['order' => ['a']]);
		CactiStubs::willReturn('read_user_setting', json_encode(['order' => array_map(function ($i) {
			return str_repeat('x', 30) . $i;
		}, range(1, 80))]));

		$this->assertSame('{"ok":true}', thold_dash_layout_store('thold_dash_layout', ['a']));
		$this->assertSame('{"order":["a"],"expanded":[],"removed":[]}', CactiStubs::callsTo('set_user_setting')[0]['params'][1]);

		CactiStubs::willReturn('read_user_setting', json_encode(['removed' => array_map(function ($i) {
			return str_repeat('x', 30) . $i;
		}, range(1, 80))]));

		$this->assertStringContainsString('too many cards', thold_dash_layout_store('thold_dash_layout', ['a']));
	}

	public function testRefreshIntervalsAndTheirPersistence(): void {
		$this->assertSame([0 => 'No Refresh', 60 => '1 Minute', 300 => '5 Minutes'], thold_dash_refresh_intervals());

		$GLOBALS['page_refresh_interval'] = null;

		$this->assertSame([0, 30, 60, 300], array_keys(thold_dash_refresh_intervals()));
		$this->assertStringContainsString('Invalid request', thold_dash_refresh_save('s'));

		$_SERVER['REQUEST_METHOD']     = 'POST';
		$GLOBALS['thold_test_csrf_ok'] = true;

		CactiStubs::$requestVars['refresh'] = '45';

		$this->assertStringContainsString('Invalid refresh interval', thold_dash_refresh_save('s'));

		CactiStubs::$requestVars['refresh'] = '60';

		$this->assertSame('{"ok":true}', thold_dash_refresh_store());
		$this->assertSame([['thold_dash_refresh', 60]], array_column(CactiStubs::callsTo('set_user_setting'), 'params'));
	}

	public function testCoreTimerMirrorsCactiSessionRules(): void {
		CactiStubs::$configOptions['auth_cache_enabled'] = 'on';
		$_SESSION['cacti_remembers']                     = true;

		$this->assertSame(99999999, thold_dash_core_timer()['seconds']);

		unset($_SESSION['cacti_remembers']);
		CactiStubs::willAlwaysReturn('read_user_setting', 600);

		$this->assertSame(['seconds' => 600, 'page' => '/cacti/logout.php?action=timeout', 'logout' => true], thold_dash_core_timer());

		CactiStubs::willAlwaysReturn('read_user_setting', 0);

		$this->assertSame((int) ini_get('session.gc_maxlifetime'), thold_dash_core_timer()['seconds']);

		CactiStubs::$configOptions['auth_method'] = 2;

		$this->assertFalse(thold_dash_core_timer()['logout']);
	}

	public function testPageRefreshIsArmedOnlyForAnInterval(): void {
		unset($GLOBALS['thold_test_page_refresh']);

		thold_dash_print_refresh(0, '/p');

		$this->assertArrayNotHasKey('thold_test_page_refresh', $GLOBALS);

		thold_dash_print_refresh(60, '/p');

		$this->assertSame(['seconds' => 60, 'page' => '/p', 'logout' => 'false'], $GLOBALS['thold_test_page_refresh']);
	}

	public function testToolbarOffersTheSiteFilterTimespanAndCatalogue(): void {
		$html = $this->capture(function () {
			thold_dash_toolbar(['options' => [-1 => 'All Sites', 0 => 'No Site', 4 => 'Edge & Co'], 'selected' => [0, 4]], ['begin' => 0, 'end' => 60, 'custom' => true, 'preset' => 0], ['ack'], ['ack' => ['title' => 'Awaiting']], 60);
		});

		$this->assertMatchesRegularExpression('/<select id="site" class="tholdSiteFilter (select2-multi-count|multiselect)" multiple/', $html);
		$this->assertStringContainsString('<option value="4" selected>Edge &amp; Co</option>', $html);
		$this->assertStringContainsString('<option value="-1">All Sites</option>', $html);
		$this->assertStringContainsString('<option value="0" selected>Custom</option>', $html);
		$this->assertStringContainsString('<option value="7">Last Day</option>', $html);
		$this->assertStringContainsString('<option value="ack">Awaiting</option>', $html);
		$this->assertStringContainsString('<option value="60" selected>1 Minute</option>', $html);
		$this->assertSame(file_exists($GLOBALS['config']['base_path'] . '/include/js/select2.js'), thold_dash_select2_multi());
	}

	public function testHealthCard(): void {
		$this->seed(self::fleet());

		$html = thold_dash_body_health([]);

		$this->assertStringContainsString('within limits', $html);
		$this->assertStringContainsString('--cc-pct:33.33', $html);
		$this->assertStringContainsString('10 thresholds, 6 monitored</p>', $html);
		$this->assertStringContainsString('<a class="ccTile ccTile--down tholdDashTileLink" href="/cacti/plugins/thold/thold_graph.php?action=thold&amp;state=101&amp;site_id=-1&amp;host_id=-1&amp;thold_template_id=-1&amp;data_template_id=-1&amp;rfilter=&amp;page=1" title="List these thresholds"><span class="ccTileValue">1</span><span class="ccTileLabel">Alert</span>', $html);
		$this->assertStringContainsString('state=108', $html);
		$this->assertStringContainsString('href="/cacti/plugins/thold/thold_graph.php?action=hoststat&amp;host_status=-4&amp;site_id=-1&amp;host_template_id=-1&amp;rfilter=&amp;page=1" title="Thresholds on devices that are not up', $html);
		$this->assertSame('down', thold_dash_card_state('health', []));
	}

	public function testTilesListOneSiteAndSayWhenTheListCannotFollowTheScope(): void {
		$this->assertStringContainsString('state=4&site_id=3&', thold_dash_list_url([3], 4));
		$this->assertStringContainsString('state=4&site_id=-1&', thold_dash_list_url([0], 4));
		$this->assertStringContainsString('state=4&site_id=-1&', thold_dash_list_url([2, 3], 4));

		$this->seed([self::row(['site_id' => 3, 'bucket' => 3]), self::row(['id' => 2])]);

		$this->assertStringNotContainsString('single Site', thold_dash_body_health([3]));
		$this->assertStringContainsString('so the tiles list all Sites', thold_dash_body_health([2, 3]));
		$this->assertStringContainsString('so the tiles list all Sites', thold_dash_body_health([0]));
	}

	public function testCardsReportAnEmptyScope(): void {
		$this->seed([]);

		foreach (['health', 'breached', 'templates', 'types', 'devices', 'offenders', 'ack', 'device_status', 'trend', 'recent'] as $key) {
			$this->assertStringContainsString('ccEmpty', thold_dash_card_body($key, []), $key);
		}

		$this->assertStringContainsString('No threshold events', thold_dash_body_events([]));
		$this->assertSame('', thold_dash_card_body('unknown', []));
		$this->assertSame('', thold_dash_card_state('unknown', []));
		$this->assertSame('', thold_dash_card_state('ack', []));
		$this->assertSame('', thold_dash_card_state('device_status', []));
		$this->assertSame('', thold_dash_card_hint('unknown'));
	}

	public function testHealthCardWithOnlyDisabledThresholds(): void {
		$this->seed([self::row(['severity' => 7])]);

		$this->assertStringContainsString('N/A', thold_dash_body_health([]));
	}

	public function testBreachedCardListsAlertsFirstWithinTheRowBudget(): void {
		$this->seed(self::fleet());

		$html = thold_dash_body_breached([]);

		$this->assertLessThan(strpos($html, 'switch'), strpos($html, 'router - cpu'));
		$this->assertStringContainsString('1d 1h', $html);
		// A Notice has not reached its trigger, so how long it has breached is not known
		$this->assertStringContainsString('<td class="tholdDashNum" data-sort-value="">n/a</td><td class="tholdDashNum" data-sort-value="">N/A</td>', $html);
		$this->assertStringContainsString('href="/cacti/graph.php?action=view&amp;local_graph_id=10&amp;rra_id=all"', $html);
		$this->assertSame(4, substr_count($html, '<tr><td class="tholdDashName"'));

		thold_dash_body_breached([], 3);

		$this->assertSame(3, thold_dash_cut());
		$this->assertSame(2, thold_dash_take(2, 5, 1));
		$this->assertSame(1, thold_dash_take(9, 2, 1));
	}

	public function testTemplatesCardRanksTemplatesByBreaches(): void {
		$this->seed(self::fleet());
		$this->seedLog();

		$html = thold_dash_body_templates([]);

		$this->assertStringContainsString('ccDistRow', $html);
		$this->assertLessThan(strpos($html, 'Template 9'), strpos($html, '>CPU<'));
		$this->assertStringContainsString('No Template', $html);
		$this->assertSame('down', thold_dash_card_state('templates', []));

		$panel = thold_dash_body_templates([], 4);

		// One bar fits beside the header, a row and the "+N more" line
		$this->assertSame(1, substr_count($panel, 'ccDistRow'));
		$this->assertSame(2, thold_dash_cut());
		$this->assertSame(0, substr_count(thold_dash_body_templates([], 3), 'ccDistRow'));
	}

	public function testTemplatesCardWithoutBreachesShowsNoBars(): void {
		$this->seed([self::row()]);

		$this->assertStringNotContainsString('ccDistRow', thold_dash_body_templates([]));
	}

	public function testEventsAndTrendCards(): void {
		$this->seed(self::fleet());
		$this->seedLog();

		$html = thold_dash_body_events([]);

		$this->assertStringContainsString('<span class="ccStatValue">7</span>', $html);
		$this->assertStringContainsString('ccStatDelta--none', $html);
		$this->assertStringContainsString('Re-Alerts (1)', $html);
		$this->assertStringContainsString('Warnings (4)', $html);
		$this->assertStringContainsString('Re-Warnings (2)', $html);
		$this->assertStringContainsString('ccSparkLine--s3', thold_dash_body_trend([]));
		$this->assertSame('down', thold_dash_card_state('events', []));

		$series = thold_dash_data([])['series'];

		$this->assertSame(24, count($series['alerts']));
		$this->assertSame(3, $series['alerts'][0]);
		$this->assertSame(5, $series['warnings'][23]);

		// The columns count only what the headline counts: new alerts and warnings
		$this->assertSame(3, $series['breaches'][0]);
		$this->assertSame(4, $series['breaches'][23]);
		$this->assertSame(7, array_sum($series['breaches']));
	}

	public function testEventsCardSkipsTheChangeWhenTheLogNoLongerCoversThePreviousPeriod(): void {
		CactiStubs::$configOptions['thold_log_storage'] = '1';
		$this->seedLog();

		$this->assertStringNotContainsString('ccStatDelta', thold_dash_body_events([]));
	}

	public function testEventSeverityFallsFromAlertsToWarningsToUp(): void {
		$severity = function (array $totals): string {
			CactiStubs::reset();
			CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'AS bucket, SUM(', [['bucket' => 1] + $totals]);
			thold_dash_user(++self::$user);

			return thold_dash_card_state('trend', [1]);
		};

		$this->assertSame('warn', $severity(['alerts' => 0, 'warnings' => 2]));

		// A repeated warning is a warning, not an alert
		$this->assertSame('warn', $severity(['realerts' => 0, 'rewarnings' => 1]));
		$this->assertSame('down', $severity(['realerts' => 1]));
		$this->assertSame('up', $severity([]));
	}

	public function testTypesCard(): void {
		$this->seed(array_merge(self::fleet(), [self::row(['id' => 11, 'thold_type' => 7])]));

		$html = thold_dash_body_types([]);

		$this->assertStringContainsString('Baseline Deviation', $html);
		$this->assertStringContainsString('<td>High / Low</td><td class="tholdDashNum" data-sort-value="9">9</td><td class="tholdDashNum" data-sort-value="3">3</td>', $html);
	}

	public function testDevicesCard(): void {
		$this->seed(self::fleet());
		$this->seedLog();

		$html = thold_dash_body_devices([]);

		$this->assertStringContainsString('href="/cacti/plugins/thold/thold_graph.php?action=thold&amp;state=-1&amp;site_id=-1&amp;host_id=1&amp;thold_template_id=-1&amp;data_template_id=-1&amp;rfilter=&amp;page=1"', $html);
		$this->assertStringContainsString('switch', $html);
		$this->assertStringNotContainsString('host_id=4', $html);

		$this->seed([self::row(['host_id' => 3, 'hdescription' => '', 'severity' => 1])]);
		thold_dash_user(++self::$user);

		$this->assertStringContainsString('Device 3', thold_dash_body_devices([], 1));
		$this->assertSame(0, thold_dash_cut());
	}

	public function testOffendersCardSkipsThresholdsOutOfScope(): void {
		$this->seed(self::fleet());
		$this->seedLog();

		$html = thold_dash_body_offenders([]);

		$this->assertLessThan(strpos($html, '>router<'), strpos($html, '>switch<'));
		$this->assertStringContainsString('tl.status IN (3, 4)', CactiStubs::callsTo('db_fetch_assoc_prepared')[0]['sql']);
		$this->assertSame(3, substr_count($html, '<tr><td class="tholdDashName"'));
		$this->assertStringNotContainsString('Threshold 99', $html);
	}

	public function testOffendersCardCountsTheThresholdsPastItsList(): void {
		$rows   = [];
		$events = [];

		foreach (range(1, 30) as $id) {
			$rows[]   = self::row(['id' => $id]);
			$events[] = ['id' => $id, 'events' => $id, 'last' => time()];
		}

		$this->seed($rows);
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'COUNT(*) AS events', $events);

		$this->assertStringContainsString('The 25 noisiest of 30 are shown.', thold_dash_body_offenders([]));

		$shown = substr_count(thold_dash_body_offenders([], 5), '<tr><td class="tholdDashName"');

		$this->assertSame(30, $shown + thold_dash_cut());

		// Nothing awaits an acknowledgment, so the log is not searched for when it started to
		$this->assertSame([], array_filter(CactiStubs::callsTo('db_fetch_assoc_prepared'), fn ($call) => strpos($call['sql'], 'AS since') !== false));
	}

	public function testAckCardListsOldestFirst(): void {
		$this->seed(self::fleet());

		// Threshold 5 restored after it alerted: its wait runs from the alert, not the restoral
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'AS since', [['id' => 3, 'since' => time() - 600], ['id' => 5, 'since' => time() - 7200]]);

		$html = thold_dash_body_ack([]);

		$this->assertLessThan(strpos($html, 'router - cpu'), strpos($html, 'raw name'));
		$this->assertStringContainsString('data-sort-value="7200">2h</td>', $html);
		$sql = implode(' ', array_column(CactiStubs::callsTo('db_fetch_assoc_prepared'), 'sql'));

		$this->assertStringContainsString('tl.time > IFNULL(ak.acked, 0)', $sql);

		// With reset acknowledgment a restoral clears the flag without logging an acknowledgment
		$this->assertStringContainsString('WHERE a.type = 99 OR (ad.reset_ack = "on" AND a.status IN (0, 5))', preg_replace('/\s+/', ' ', $sql));
		$this->assertStringContainsString('Ack Required', $html);
		$this->assertStringContainsString('state=4&amp;site_id=-1&amp;', $html);
		$this->assertStringContainsString('List all 2 in the Thresholds tab', $html);
		$this->assertStringNotContainsString('Thresholds tab', thold_dash_body_ack([], 10));
		$this->assertSame('warn', thold_dash_card_state('ack', []));
	}

	/**
	 * A device as the Device Status tab lists it.
	 *
	 * @param array $overrides Columns to change.
	 *
	 * @return array
	 */
	private static function device(array $overrides): array {
		return $overrides + ['status' => 3, 'disabled' => '', 'availability_method' => 2, 'thold_failure_count' => 0, 'status_event_count' => 0];
	}

	public function testDeviceStatusCardClassifiesDevicesAsTheDeviceStatusTabDoes(): void {
		CactiStubs::willReturnFor('db_fetch_assoc', 'FROM host AS h1', [
			self::device([]),
			self::device(['status' => 3, 'thold_failure_count' => 2, 'status_event_count' => 2]),
			self::device(['status' => 2, 'thold_failure_count' => 2, 'status_event_count' => 5]),
			self::device(['status' => 1]),
			self::device(['status' => 0]),
			self::device(['status' => 4]),
			self::device(['disabled' => 'on', 'availability_method' => 0]),
			self::device(['availability_method' => 0, 'status' => 1]),
		]);

		// The override reached on an up device makes it Down; a recovering device stays Recovering
		$this->assertSame(['up' => 1, 'down' => 2, 'recovering' => 1, 'unknown' => 1, 'error' => 1, 'disabled' => 1, 'notmon' => 2], thold_dash_device_counts([]));

		$html = thold_dash_body_device_status([]);

		$this->assertStringContainsString('href="/cacti/plugins/thold/thold_graph.php?action=hoststat&amp;host_status=3&amp;site_id=-1&amp;host_template_id=-1&amp;rfilter=&amp;page=1"', $html);
		$this->assertStringContainsString('host_status=-5&amp;', $html);
		$this->assertStringContainsString('<span class="ccTileValue">1</span><span class="ccTileLabel">Error</span>', $html);
		$this->assertSame('down', thold_dash_card_state('device_status', []));
	}

	public function testDeviceStatusCardFollowsTheSiteScope(): void {
		CactiStubs::willReturnFor('db_fetch_assoc', 'FROM host AS h1', [self::device(['status' => 2])]);

		$this->assertSame('warn', thold_dash_card_state('device_status', [4]));
		$this->assertStringContainsString('(h.site_id IN (4))', CactiStubs::callsTo('db_fetch_assoc')[0]['sql']);

		$html = thold_dash_body_device_status([0, 4]);

		$this->assertStringNotContainsString('>Error<', $html);
		$this->assertStringContainsString('(h.site_id IN (4) OR (h.id IS NULL OR NOT EXISTS (SELECT 1 FROM sites AS ns WHERE ns.id = h.site_id)))', CactiStubs::callsTo('db_fetch_assoc')[1]['sql']);
		$this->assertStringContainsString('so the tiles list all Sites', $html);
		$this->assertStringContainsString('host_status=2&amp;site_id=4&amp;', thold_dash_body_device_status([4]));
		// The tab's No Site leaves out devices whose Site was deleted, so No Site lists all Sites
		$this->assertSame('/cacti/plugins/thold/thold_graph.php?action=hoststat&host_status=2&site_id=-1&host_template_id=-1&rfilter=&page=1', thold_dash_hoststat_url([0], 2));
		$this->assertStringContainsString('so the tiles list all Sites', thold_dash_body_device_status([0]));

		CactiStubs::reset();
		CactiStubs::willReturnFor('db_fetch_assoc', 'FROM host AS h1', [self::device([])]);
		thold_dash_user(++self::$user);

		$this->assertSame('up', thold_dash_card_state('device_status', []));

		CactiStubs::reset();
		CactiStubs::willReturnFor('db_fetch_assoc', 'FROM host AS h1', [self::device([]), self::device(['status' => 4])]);
		thold_dash_user(++self::$user);

		// An Error device makes the card red, like its tile
		$this->assertSame('down', thold_dash_card_state('device_status', []));
	}

	public function testRecentCardLabelsEveryEvent(): void {
		$this->seedLog();

		$html = thold_dash_body_recent([], 5);

		$this->assertStringContainsString('ccPill--down">Alert<', $html);
		$this->assertStringContainsString('Acknowledged', $html);
		$this->assertStringContainsString('<td class="tholdDashName" title="m">m</td>', $html);

		// The per-poll Baseline and Time Based breach samples are not events
		$this->assertStringContainsString('WHERE tl.status NOT IN (1, 6) AND tl.time BETWEEN ? AND ?', CactiStubs::callsTo('db_fetch_assoc_prepared')[0]['sql']);

		$labels = [];

		foreach ([[4, 0], [2, 0], [3, 0], [8, 0], [7, 0], [5, 0], [0, 99]] as [$status, $type]) {
			$labels[] = thold_dash_event_label($status, $type)[0];
		}

		$this->assertSame(['Alert', 'Re-Alert', 'Warning', 'Re-Warning', 'Alert to Warning', 'Restored', 'Acknowledged'], $labels);
	}

	public function testRunStatisticsFromThePollerHook(): void {
		CactiStubs::$configOptions['stats_thold']     = 'Time:240.00 Tholds:12 TotalDevices:4 DownDevices:1 NewDownDevices:0 junk';
		CactiStubs::$configOptions['poller_interval'] = '300';

		$run = thold_dash_run_stats();

		$this->assertFalse($run['daemon']);
		$this->assertSame(12.0, $run['runs'][0]['stats']['Tholds']);
		$this->assertSame('warn', thold_dash_run_severity($run));

		$html = thold_dash_body_run_stats();

		$this->assertStringContainsString('stroke-dasharray="80.00 100"', $html);
		$this->assertStringContainsString('Main Poller', $html);
		$this->assertStringNotContainsString('Threshold Daemon', $html);

		CactiStubs::$configOptions['stats_thold'] = 'Time:1.00';

		$this->assertSame('up', thold_dash_card_state('run_stats', []));
	}

	public function testRunStatisticsFromTheDaemon(): void {
		CactiStubs::$configOptions['thold_daemon_enable']    = 'on';
		CactiStubs::$configOptions['stats_thold_1']          = 'Time:2.50 TotalDevices:4 DownDevices:0 NewDownDevices:0 Threads:2 Thresholds:30';
		CactiStubs::$configOptions['thold_daemon_heartbeat'] = (string) microtime(true);
		CactiStubs::willReturn('db_fetch_assoc', [['id' => 1, 'name' => 'Main'], ['id' => 2, 'name' => 'Remote']]);
		CactiStubs::willReturn('db_fetch_cell', 3);

		$run = thold_dash_run_stats();

		$this->assertTrue($run['daemon']);
		$this->assertSame(300, $run['interval']);
		$this->assertCount(1, $run['runs']);
		$this->assertSame(3, $run['queued']);
		$this->assertSame('up', thold_dash_run_severity($run));

		CactiStubs::willReturn('db_fetch_assoc', [['id' => 1, 'name' => 'Main']]);

		$html = thold_dash_body_run_stats();

		$this->assertStringContainsString('Heartbeat', $html);
		$this->assertStringContainsString('<td class="tholdDashNum" data-sort-value="30">30</td>', $html);

		// The daemon evaluates on its own, so the poller's run time is its housekeeping
		$this->assertStringContainsString('housekeeping of a 300 s polling interval', $html);
		$this->assertStringContainsString('>Housekeeping<', $html);
		$this->assertStringNotContainsString('Run Time', $html);

		CactiStubs::$configOptions['thold_daemon_heartbeat'] = '';
		CactiStubs::willReturn('db_fetch_assoc', []);

		$html = thold_dash_body_run_stats();

		$this->assertStringContainsString('Not Running', $html);
		$this->assertStringContainsString('No threshold run', $html);
		$this->assertSame('down', thold_dash_run_severity(['daemon' => true, 'heartbeat' => 0.0, 'interval' => 300, 'runs' => []]));
		$this->assertSame('', thold_dash_run_severity(['daemon' => false, 'heartbeat' => 0.0, 'interval' => 300, 'runs' => []]));
	}

	public function testRunStatisticsFitThePanelRows(): void {
		CactiStubs::$configOptions['thold_daemon_enable']    = 'on';
		CactiStubs::$configOptions['thold_daemon_heartbeat'] = (string) microtime(true);

		foreach (range(1, 6) as $id) {
			CactiStubs::$configOptions['stats_thold_' . $id] = 'Time:1.00 TotalDevices:4 DownDevices:0 Thresholds:3';
		}

		CactiStubs::willAlwaysReturn('db_fetch_assoc', array_map(fn ($id) => ['id' => $id, 'name' => 'Collector ' . $id], range(1, 6)));

		$this->assertSame(6, substr_count(thold_dash_body_run_stats(), '<td>Collector '));

		// The daemon note, gauge and header take five of eight rows, one goes to "+N more"
		$this->assertSame(2, substr_count(thold_dash_body_run_stats(8), '<td>Collector '));
		$this->assertSame(4, thold_dash_cut());
		$this->assertSame(1, substr_count(thold_dash_card_body('run_stats', [], 5), '<td>Collector '));
	}

	public function testNotificationQueueCard(): void {
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'FROM notification_queue', ['pending' => 2, 'retrying' => 1, 'sent' => 3, 'failed' => 1]);

		$html = thold_dash_body_notify([4]);

		$this->assertStringContainsString('75% of notifications delivered', $html);
		$this->assertStringContainsString('href="/cacti/plugins/thold/notify_queue.php"', $html);
		$this->assertSame('down', thold_dash_card_state('notify', [4]));
		$this->assertStringContainsString('WHERE (h.site_id IN (?))', CactiStubs::callsTo('db_fetch_row_prepared')[0]['sql']);

		CactiStubs::reset();
		CactiStubs::willReturn('db_fetch_row_prepared', ['retrying' => 1]);

		$this->assertSame('warn', thold_dash_card_state('notify', []));

		CactiStubs::willReturn('db_fetch_row_prepared', []);

		$this->assertStringNotContainsString('delivered', thold_dash_body_notify([]));
		$this->assertStringNotContainsString('nq.host_id IN', CactiStubs::callsTo('db_fetch_row_prepared')[1]['sql']);
		$this->assertSame('up', thold_dash_card_state('notify', []));
	}

	public function testNotificationQueueCountsOnlyDevicesTheUserMaySee(): void {
		CactiStubs::$configOptions['auth_method'] = '1';
		CactiStubs::willReturn('get_allowed_devices', [['id' => '4'], ['id' => '9']]);

		thold_dash_notify_counts([]);
		thold_dash_notify_counts([2]);

		$calls = CactiStubs::callsTo('db_fetch_row_prepared');

		$this->assertStringContainsString('WHERE nq.host_id IN (4, 9)', $calls[0]['sql']);
		$this->assertStringContainsString('WHERE (h.site_id IN (?)) AND nq.host_id IN (4, 9)', $calls[1]['sql']);
		$this->assertCount(1, CactiStubs::callsTo('get_allowed_devices'));

		thold_dash_user(++self::$user);
		thold_dash_notify_counts([]);

		$this->assertStringContainsString('WHERE 1 = 0', CactiStubs::callsTo('db_fetch_row_prepared')[2]['sql']);
	}

	public function testHintsTellLiveCardsFromTimespanCards(): void {
		foreach (array_keys(thold_dash_card_catalog()) as $key) {
			$this->assertNotSame('', thold_dash_card_hint($key), $key);
		}

		$this->assertStringEndsWith('· now', thold_dash_card_hint('health'));
		$this->assertStringEndsWith('· Last Day', thold_dash_card_hint('events'));

		CactiStubs::$configOptions['thold_log_storage'] = '-1';

		$this->assertSame(0, thold_dash_retention());

		thold_dash_window(['begin' => time() - 90 * 86400, 'end' => time(), 'custom' => true, 'preset' => 0]);
		CactiStubs::$configOptions['thold_log_storage'] = '';

		$this->assertSame(31, thold_dash_retention());
		$this->assertStringContainsString('the log is kept for 31 days', thold_dash_card_hint('recent'));
		$this->assertStringContainsString(' to ', thold_dash_card_hint('recent'));
	}

	public function testBucketsCoverTheTimespan(): void {
		$this->assertSame(24, thold_dash_bucket_count(['begin' => 0, 'end' => 86400]));
		$this->assertSame(3600, thold_dash_bucket_seconds(['begin' => 0, 'end' => 86400]));
		$this->assertSame(2, thold_dash_bucket_count(['begin' => 0, 'end' => 150]));
		$this->assertSame(1, thold_dash_bucket_count(['begin' => 0, 'end' => 30]));
	}

	public function testCardsNeedTheRealmsOfTheirPages(): void {
		CactiStubs::willAlwaysReturn('is_realm_allowed', false);

		$meta = thold_dash_card_meta();

		$this->assertArrayNotHasKey('run_stats', $meta);
		$this->assertArrayNotHasKey('notify', $meta);
		$this->assertArrayHasKey('health', $meta);
		$this->assertSame('', thold_dash_render_card('run_stats', []));
		$this->assertFalse(thold_dash_card_available('unknown'));
	}

	public function testRenderCardWrapsTheBodyInChrome(): void {
		$this->seed(self::fleet());

		$html = thold_dash_render_card('ack', [], true);

		$this->assertStringContainsString('data-card="ack" data-severity="warn"', $html);
		$this->assertStringContainsString('ccCardExpanded', $html);
	}

	public function testSiteOptionsListSitesHoldingThresholds(): void {
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'SELECT DISTINCT h.site_id', [['site_id' => 4], ['site_id' => 0]]);
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'FROM sites WHERE id IN', [['id' => 4, 'name' => 'Edge'], ['id' => 8, 'name' => 'Old']]);

		$this->assertSame([-1 => 'All Sites', 0 => 'No Site', 4 => 'Edge', 8 => 'Old'], thold_dash_site_options([8]));
		$this->assertSame([4, 8], CactiStubs::callsTo('db_fetch_assoc_prepared')[1]['params']);

		// One DISTINCT query, not the threshold rows
		$this->assertStringNotContainsString('td.lastread', CactiStubs::callsTo('db_fetch_assoc_prepared')[0]['sql']);

		CactiStubs::reset();

		$this->assertSame([-1 => 'All Sites', 0 => 'No Site'], thold_dash_site_options());
	}

	public function testCardEndpointRendersKnownCardsForAValidPost(): void {
		$this->assertStringContainsString('Invalid request', thold_dash_card_ajax());
		$this->assertStringContainsString('Invalid request', thold_dash_layout_save());

		$_SERVER['REQUEST_METHOD']       = 'POST';
		$GLOBALS['thold_test_csrf_ok']   = true;
		CactiStubs::$requestVars['card'] = 'nope';

		$this->assertStringContainsString('Unknown card', thold_dash_card_ajax());

		$this->seed(self::fleet());
		CactiStubs::$requestVars['card']     = 'ack';
		CactiStubs::$requestVars['expanded'] = '1';

		$response = json_decode(thold_dash_card_ajax(), true);

		$this->assertSame('ack', $response['card']);
		$this->assertStringContainsString('ccCardExpanded', $response['html']);

		CactiStubs::$requestVars['layout'] = json_encode(['order' => ['ack']]);

		$this->assertSame('{"ok":true}', thold_dash_layout_save());
	}

	public function testCardRequestsUseTheTimespanThePageShows(): void {
		$this->assertNull(thold_dash_posted_window());

		CactiStubs::$requestVars += ['span_preset' => '0', 'span_begin' => '1000', 'span_end' => '5000'];

		$this->assertSame(['begin' => 1000, 'end' => 5000, 'custom' => true, 'preset' => 0], thold_dash_posted_window());

		// A preset is worked out again from now
		CactiStubs::$requestVars['span_preset'] = (string) GT_LAST_DAY;

		$window = thold_dash_posted_window();

		$this->assertSame(86400, $window['end'] - $window['begin']);
		$this->assertGreaterThanOrEqual(time() - 5, $window['end']);
		$this->assertFalse($window['custom']);

		// Anchored to the last poll, as the page is
		$anchor = time() - 120;

		CactiStubs::$configOptions['poller_lastrun_1'] = (string) $anchor;

		$this->assertSame($anchor, thold_dash_posted_window()['end']);

		unset(CactiStubs::$configOptions['poller_lastrun_1']);

		// A calendar period ending in the future stops at now unless graphs may show the future
		$GLOBALS['thold_test_future_span'] = true;

		$this->assertLessThanOrEqual(time(), thold_dash_posted_window()['end']);

		// first_weekdayid, then allow_graph_dates_in_future
		CactiStubs::willReturn('read_user_setting', '1');
		CactiStubs::willReturn('read_user_setting', 'on');

		$this->assertGreaterThan(time() + 3000, thold_dash_posted_window()['end']);

		unset($GLOBALS['thold_test_future_span']);

		CactiStubs::$requestVars['span_end'] = '1000';

		$this->assertNull(thold_dash_posted_window());

		CactiStubs::$requestVars['span_end'] = '5e3';

		$this->assertNull(thold_dash_posted_window());

		CactiStubs::$requestVars['span_end'] = (string) PHP_INT_MAX;

		$this->assertNull(thold_dash_posted_window());

		CactiStubs::$requestVars['span_begin'] = (string) PHP_INT_MIN;
		CactiStubs::$requestVars['span_end']   = '5000';

		$this->assertNull(thold_dash_posted_window());

		// The card endpoint renders for the posted range
		$this->seed(self::fleet());
		$_SERVER['REQUEST_METHOD']     = 'POST';
		$GLOBALS['thold_test_csrf_ok'] = true;
		CactiStubs::$requestVars       = ['card' => 'health', 'span_preset' => '0', 'span_begin' => '1000', 'span_end' => '5000'];

		thold_dash_card_ajax();

		$this->assertSame(1000, thold_dash_window()['begin']);

		CactiStubs::$requestVars = ['cards' => '{}', 'span_preset' => '0', 'span_begin' => '2000', 'span_end' => '5000'];

		thold_dash_cards_ajax();

		$this->assertSame(2000, thold_dash_window()['begin']);

		thold_dash_live(false);
	}

	public function testRefreshAllRendersTheCardsLiveFromOneDataset(): void {
		$this->assertStringContainsString('Invalid request', thold_dash_cards_ajax());

		$this->seed(self::fleet());
		$_SERVER['REQUEST_METHOD']        = 'POST';
		$GLOBALS['thold_test_csrf_ok']    = true;
		CactiStubs::$requestVars['cards'] = json_encode(['ack' => true, 'nope' => false, 'breached' => false]);

		$response = json_decode(thold_dash_cards_ajax(), true);

		$this->assertSame(['ack', 'breached'], array_keys($response['cards']));
		$this->assertStringContainsString('ccCardExpanded', $response['cards']['ack']);
		$this->assertStringNotContainsString('ccCardExpanded', $response['cards']['breached']);
		$this->assertTrue(thold_dash_live());
		$this->assertCount(1, array_filter(CactiStubs::callsTo('db_fetch_assoc_prepared'), fn ($call) => strpos($call['sql'], 'td.lastread') !== false));

		CactiStubs::$requestVars['cards'] = 'not json';

		$this->assertSame('{"cards":[]}', thold_dash_cards_ajax());

		thold_dash_live(false);
	}

	public function testDashboardIsTheFirstThresholdTab(): void {
		CactiStubs::$requestVars['action'] = 'dashboard';

		$html = $this->capture('thold_tabs');

		$this->assertStringContainsString("<li><a class='tab selected' href='/cacti/plugins/thold/thold_graph.php?action=dashboard'>Dashboard</a></li>", $html);
		$this->assertLessThan(strpos($html, 'action=thold'), strpos($html, 'action=dashboard'));
	}

	public function testPagePrintsTheToolbarGridAndAdapter(): void {
		$this->seed(self::fleet());
		CactiStubs::willAlwaysReturn('read_user_setting', '');

		$html = $this->capture('thold_dash_page');

		$this->assertStringContainsString('plugins/thold/css/dashboard.css', $html);
		$this->assertStringContainsString('plugins/thold/js/thold_dashboard.js?v=', $html);
		$this->assertStringContainsString('<div id="thold_dashboard" class="ccGrid" data-scope="-1"', $html);
		$this->assertStringContainsString('data-reload="thold_graph.php?action=dashboard&amp;site=-1"', $html);
		$this->assertSame(13, substr_count($html, '<section class="ccCard'));
		$this->assertStringContainsString('initTholdDashboard();', $html);
		$this->assertStringContainsString('"health":"Threshold Health"', $html);
	}
}
