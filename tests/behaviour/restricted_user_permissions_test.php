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

/*
 * Feature: a user who may only see some graphs can only act on the thresholds
 * of those graphs.
 *
 * Realm authorization grants access to a page; the per-graph permission then
 * decides which thresholds, devices and logs the user may see and change. The
 * scenarios use Cacti's allowed-graph answer (CactiStubs::$allowedGraphs) as the
 * user's permission and read what the plugin wrote, hid or refused.
 */

thold_test_load(dirname(__DIR__, 2) . '/includes/functions.php');
thold_test_load(dirname(__DIR__, 2) . '/includes/webapi.php');
thold_test_load(dirname(__DIR__, 2) . '/includes/tab.php');

// Cacti core's device permission check; the unit bootstrap has no stand-in for it.
if (!function_exists('get_simple_device_perms')) {
	function get_simple_device_perms($user_id) {
		return CactiStubs::nextReturn('get_simple_device_perms', true);
	}
}

beforeAll(function () {
	require_once dirname(__DIR__, 2) . '/includes/settings.php';
	thold_config_insert();
});

beforeEach(function () {
	CactiStubs::willAlwaysReturn('api_user_realm_auth', true);
});

afterEach(function () {
	unset($_SESSION['sess_user_id']);
});

/**
 * The stored row of threshold 7, as is_thold_allowed() reads it.
 *
 * @param int $graph_id The graph stored on the row.
 * @param int $data_id  The data source stored on the row.
 *
 * @return void
 */
function bdd_restricted_threshold_row($graph_id, $data_id = 0) {
	CactiStubs::willReturnFor('db_fetch_row_prepared', 'SELECT local_graph_id, local_data_id', [
		'local_graph_id' => $graph_id,
		'local_data_id'  => $data_id,
	]);
}

/**
 * The graph that displays data source 7 when the threshold row stores none.
 *
 * @param int $graph_id
 *
 * @return void
 */
function bdd_restricted_data_source_graph($graph_id) {
	CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT gti.local_graph_id', $graph_id);
}

/**
 * How many statements through db_execute_prepared() were written.
 *
 * @return int
 */
function bdd_restricted_write_count() {
	return count(CactiStubs::callsTo('db_execute_prepared'));
}

/**
 * Run a callable and return what it printed.
 *
 * @param callable $callable
 *
 * @return string
 */
function bdd_restricted_output(callable $callable) {
	ob_start();

	try {
		$callable();
	} finally {
		$output = (string) ob_get_clean();
	}

	return $output;
}

describe('Feature: a user may only act on graphs they may view', function () {
	test('a threshold without a graph is never permitted, even to a user who may view every graph', function ($graph_id) {
		// Given a user whom Cacti allows every graph
		CactiStubs::willAlwaysReturn('is_graph_allowed', true);

		// When a threshold with no graph is checked
		// Then it is refused without asking Cacti
		expect(is_thold_allowed_graph($graph_id))->toBeFalse();
	})->with([
		'graph id zero'  => [0],
		'an empty id'    => [''],
		'a missing id'   => [null],
	]);

	test('the graph of a threshold is the one stored on its row, else the one drawing its data source', function ($graph_id, $data_id, $drawn_on, $expected, $lookups) {
		// Given a threshold row and a graph that draws the data source
		bdd_restricted_data_source_graph($drawn_on);

		// When the graph to check is resolved
		$resolved = thold_resolve_graph_id($graph_id, $data_id);

		// Then the stored graph wins and the data source is only searched when needed
		expect($resolved)->toBe($expected)
			->and(count(CactiStubs::callsTo('db_fetch_cell_prepared')))->toBe($lookups);
	})->with([
		'a stored graph needs no lookup'                  => [4, 7, 9, 4, 0],
		'a stored graph given as text becomes an integer' => ['4', 7, 9, 4, 0],
		'no stored graph uses the data source graph'      => [0, 7, 9, 9, 1],
		'no graph anywhere'                               => [0, 0, 9, 0, 0],
		'a data source drawn nowhere'                     => [0, 7, false, 0, 1],
	]);

	test('the graph of a stored threshold is read from its row', function ($row, $drawn_on, $expected) {
		// Given what the database holds for threshold 7
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'SELECT local_graph_id, local_data_id', $row);
		bdd_restricted_data_source_graph($drawn_on);

		// When its graph is resolved
		$graph_id = thold_threshold_graph_id(7);

		// Then an unknown threshold has none
		expect($graph_id)->toBe($expected);
	})->with([
		'an unknown threshold'                  => [[], 9, 0],
		'a threshold with its own graph'        => [['local_graph_id' => 4, 'local_data_id' => 7], 9, 4],
		'a threshold found through its data source' => [['local_graph_id' => 0, 'local_data_id' => 7], 9, 9],
	]);

	test('a threshold is allowed when the user may view its graph', function ($row_graph, $allowed, $expected) {
		// Given threshold 7 on a graph and a user with these permissions
		bdd_restricted_threshold_row($row_graph);
		CactiStubs::$allowedGraphs = $allowed;

		// When access to the threshold is checked
		// Then it follows the permission to its graph
		expect(is_thold_allowed(7))->toBe($expected);
	})->with([
		'its graph is viewable'     => [2, [2], true],
		'its graph is not viewable' => [6, [2], false],
		'it has no graph at all'    => [0, [0, 2], false],
	]);

	test('nothing is looked up when the data source or the graph is missing', function ($data_id, $graph_id) {
		// Given an empty id
		// When the check runs
		$on_graph = thold_data_source_on_graph($data_id, $graph_id);

		// Then the answer is no and the database is not asked
		expect($on_graph)->toBeFalse()
			->and(CactiStubs::callsTo('db_fetch_cell_prepared'))->toBe([]);
	})->with([
		'no data source' => [0, 2],
		'no graph'       => [7, 0],
	]);

	test('the graphs that draw a data source are returned as integers', function () {
		// Given two graphs that draw data source 7
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'SELECT DISTINCT gti.local_graph_id', [
			['local_graph_id' => '2'],
			['local_graph_id' => '9'],
		]);

		// When they are listed
		$graphs = thold_data_source_graph_ids(7);

		// Then both ids come back as numbers
		expect($graphs)->toBe([2, 9]);
	});

	test('a data source that no graph draws has no graphs, and nothing is asked without an id', function ($data_id) {
		// Given no graph draws the data source
		// When the graphs are listed
		$graphs = thold_data_source_graph_ids($data_id);

		// Then the list is empty
		expect($graphs)->toBe([]);
	})->with([
		'an id with no graphs' => [7],
		'no id'                => [0],
	]);

	test('the edit form for a new threshold accepts a chosen item without a data source in the request', function () {
		// Given a permitted graph and an item that belongs to data source 7, drawn on graph 2
		CactiStubs::$allowedGraphs = [2];
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'FROM data_template_rrd', 7);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT COUNT(*)', 1);

		// When the form is requested with only the item
		$allowed = thold_edit_allowed(['id' => 0, 'local_data_id' => 0, 'local_graph_id' => 2, 'data_template_rrd_id' => 18]);

		// Then the data source is taken from the item and the form opens
		expect($allowed)->toBeTrue();
	});
});

describe('Feature: the realm of a user gates every threshold action', function () {
	test('an action is refused without touching the threshold when the user lacks the realm', function ($action) {
		// Given a user without the Configure Thresholds realm, even though graph 2 is viewable
		CactiStubs::willAlwaysReturn('api_user_realm_auth', false);
		CactiStubs::willAlwaysReturn('is_graph_allowed', true);
		bdd_restricted_threshold_row(2);

		// When the action is requested
		$action(7);

		// Then nothing is read or written
		expect(bdd_restricted_write_count())->toBe(0)
			->and(CactiStubs::callsTo('db_fetch_row_prepared'))->toBe([])
			->and(CactiStubs::callsTo('sql_save'))->toBe([]);
	})->with([
		'enable'              => ['thold_threshold_enable'],
		'disable'             => ['thold_threshold_disable'],
		'acknowledge'         => ['thold_threshold_ack'],
		'suspend acknowledge' => ['thold_threshold_suspend_ack'],
		'resume acknowledge'  => ['thold_threshold_resume_ack'],
	]);

	test('an action on a threshold on a forbidden graph changes and logs nothing', function ($action) {
		// Given a user who may not view the threshold's graph
		bdd_restricted_threshold_row(6);
		CactiStubs::$allowedGraphs = [2];

		// When they try to act on it
		$action(7);

		// Then no statement is issued and no log row is saved
		expect(bdd_restricted_write_count())->toBe(0)
			->and(CactiStubs::callsTo('sql_save'))->toBe([]);
	})->with([
		'enable'      => ['thold_threshold_enable'],
		'disable'     => ['thold_threshold_disable'],
		'acknowledge' => ['thold_threshold_ack'],
		'suspend'     => ['thold_threshold_suspend_ack'],
		'resume'      => ['thold_threshold_resume_ack'],
	]);

	test('a notification action reports that it did not run when the user is refused', function ($action, $refuse) {
		// Given a user without the realm, or one who may not view the threshold's graph
		$refuse();

		// When they try to acknowledge, suspend or resume notifications
		// Then the action reports that it did not run
		expect($action(7))->toBeFalse()
			->and(bdd_restricted_write_count())->toBe(0);
	})->with([
		'acknowledge' => ['thold_threshold_ack'],
		'suspend'     => ['thold_threshold_suspend_ack'],
		'resume'      => ['thold_threshold_resume_ack'],
	])->with([
		'without the realm' => [function () {
			CactiStubs::willAlwaysReturn('api_user_realm_auth', false);
			CactiStubs::willAlwaysReturn('is_graph_allowed', true);
			bdd_restricted_threshold_row(2);
		}],
		'on a forbidden graph' => [function () {
			bdd_restricted_threshold_row(6);
			CactiStubs::$allowedGraphs = [2];
		}],
	]);

	test('a user who may view the graph enables or disables the threshold and resets its state', function ($action, $enabled) {
		// Given a viewable graph
		bdd_restricted_threshold_row(2);
		CactiStubs::$allowedGraphs = [2];

		// When they enable or disable threshold 7
		$action(7);

		// Then one statement sets the flag and clears the alert state of threshold 7
		$writes = CactiStubs::callsTo('db_execute_prepared');

		expect($writes)->toHaveCount(1)
			->and($writes[0]['params'])->toBe([7])
			->and(preg_replace('/\s+/', ' ', $writes[0]['sql']))->toContain("SET thold_per_enabled = '$enabled', thold_fail_count = 0, thold_warning_fail_count = 0, bl_fail_count = 0, thold_alert = 0, bl_alert = 0");
	})->with([
		'enable'  => ['thold_threshold_enable', 'on'],
		'disable' => ['thold_threshold_disable', ''],
	]);

	test('a user who may view the graph acknowledges the threshold and the operator note is logged', function () {
		// Given a viewable graph and an operator comment
		bdd_restricted_threshold_row(2);
		CactiStubs::$allowedGraphs = [2];
		CactiStubs::$requestVars['message'] = 'checked the link';
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'SELECT name_cache, host_id', [
			'name_cache'      => 'CPU utilisation',
			'host_id'         => 1,
			'thold_hi'        => '90',
			'thold_low'       => '10',
			'syslog_enabled'  => '',
			'syslog_facility' => '',
			'syslog_priority' => '',
			'lastread'        => '95',
			'local_graph_id'  => 2,
		]);

		// When they acknowledge it
		thold_threshold_ack(7);

		// Then the acknowledgment flag is cleared and the log row carries their note
		$logged = CactiStubs::callsTo('sql_save');

		expect(array_column(CactiStubs::callsTo('db_execute_prepared'), 'params'))->toBe([[7]])
			->and($logged)->toHaveCount(1)
			->and($logged[0]['sql'])->toBe('plugin_thold_log')
			->and($logged[0]['params']['status'])->toBe(99)
			->and($logged[0]['params']['threshold_id'])->toBe(7)
			->and($logged[0]['params']['description'])->toBe('Threshold Name CPU utilisation has been acknowledged. Additional Comments: "checked the link"');
	});
});

describe('Feature: the lists of thresholds and logs are filtered by the permissions of the user', function () {
	test('the permission policy is applied only to a user with limited permissions', function ($auth, $simple, $user_id, $session, $expected_calls, $expected_user) {
		// Given the authentication mode, the user's permission shape and who is logged in
		CactiStubs::$configOptions['auth_method'] = $auth;
		CactiStubs::willAlwaysReturn('get_simple_graph_perms', $simple);
		CactiStubs::willReturn('get_policy_where', 'WHERE policy_applied');

		if ($session !== null) {
			$_SESSION['sess_user_id'] = $session;
		}

		// When the query clauses are built
		$clauses = thold_allowed_sql_clauses('', 'td.name', '', $user_id, 0, []);

		// Then the policy rewrites the filter only for limited permissions, for the resolved user
		expect(count(CactiStubs::callsTo('get_policy_where')))->toBe($expected_calls)
			->and($clauses[4])->toBe($expected_user)
			->and($clauses[0])->toBe($expected_calls > 0 ? 'WHERE policy_applied' : '');
	})->with([
		'limited user with authentication on'    => [1, false, 0, 9, 1, 9],
		'a user with simple permissions'         => [1, true, 0, 9, 0, 9],
		'authentication turned off'              => [0, false, 0, 9, 0, 0],
		'a caller that has authorised the query' => [1, false, -1, 9, 0, -1],
	]);

	test('with authentication on and nobody logged in there are no clauses', function () {
		// Given authentication is on and there is no session user
		CactiStubs::$configOptions['auth_method'] = 1;

		// When the clauses are built for the current user
		$clauses = thold_allowed_sql_clauses('', 'td.name', '', 0, 0, []);

		// Then the query cannot be built
		expect($clauses)->toBeFalse();
	});

	test('a user with simple permissions sees the lists without a policy filter', function ($function) {
		// Given authentication on and simple permissions for the logged in user
		CactiStubs::$configOptions['auth_method'] = 1;
		CactiStubs::willAlwaysReturn('get_simple_graph_perms', true);
		$_SESSION['sess_user_id'] = 9;

		// When the list is read
		$total = 0;
		$function('', 'td.name', '', $total, 0, 0);

		// Then no policy filter is added to the query
		expect(CactiStubs::callsTo('get_policy_where'))->toBe([]);
	})->with([
		'thresholds'     => ['get_allowed_thresholds'],
		'threshold logs' => ['get_allowed_threshold_logs'],
	]);

	test('a caller that has authorised the request gets the list with no permission filter', function ($function) {
		// Given limited permissions that would normally filter the list
		CactiStubs::$configOptions['auth_method'] = 1;
		CactiStubs::willAlwaysReturn('get_simple_graph_perms', false);
		$_SESSION['sess_user_id'] = 9;

		// When the list is read for user -1
		$total = 0;
		$function('', 'td.name', '', $total, -1, 0);

		// Then no policy filter is added
		expect(CactiStubs::callsTo('get_policy_where'))->toBe([]);
	})->with([
		'thresholds'     => ['get_allowed_thresholds'],
		'threshold logs' => ['get_allowed_threshold_logs'],
	]);
});

describe('Feature: the device list is filtered by the permissions of the user', function () {
	/**
	 * The text of the device query the plugin issued.
	 *
	 * @return string
	 */
	$device_query = function () {
		$queries = array_values(array_filter(CactiStubs::callsTo('db_fetch_assoc'), function ($call) {
			return strpos($call['sql'], 'FROM host AS h1') !== false;
		}));

		return preg_replace('/\s+/', ' ', $queries[0]['sql'] ?? '');
	};

	test('nobody logged in sees no devices and nothing is queried', function () {
		// Given no session user
		// When the device list is requested
		$total   = 0;
		$devices = thold_get_allowed_devices('', 'description', '', $total, 0, 0);

		// Then it is empty and the database is not asked
		expect($devices)->toBe([])
			->and(CactiStubs::callsTo('db_fetch_assoc'))->toBe([]);
	});

	test('a user with limited permissions sees the devices their policy allows', function () use ($device_query) {
		// Given a limited user and a policy that narrows the device filter
		CactiStubs::$configOptions['auth_method'] = 1;
		CactiStubs::willAlwaysReturn('get_simple_device_perms', false);
		CactiStubs::willReturn('get_policy_where', 'WHERE policy_applied');
		CactiStubs::willReturnFor('db_fetch_assoc', 'FROM host AS h1', [['id' => 3, 'description' => 'edge']]);
		$_SESSION['sess_user_id'] = 9;

		// When the device list is requested
		$total   = 0;
		$devices = thold_get_allowed_devices('', 'description', '', $total, 0, 0);

		// Then the policy is part of the query and the allowed rows come back
		expect($device_query())->toContain('WHERE policy_applied')
			->and($devices)->toBe([['id' => 3, 'description' => 'edge']]);
	});

	test('a user with simple permissions or no authentication is not filtered by policy', function ($auth, $simple) {
		// Given a logged in user whose permissions need no policy
		CactiStubs::$configOptions['auth_method'] = $auth;
		CactiStubs::willAlwaysReturn('get_simple_device_perms', $simple);
		$_SESSION['sess_user_id'] = 9;

		// When the device list is requested
		$total = 0;
		thold_get_allowed_devices('', 'description', '', $total, 0, 0);

		// Then no policy is applied
		expect(CactiStubs::callsTo('get_policy_where'))->toBe([]);
	})->with([
		'simple permissions'    => [1, true],
		'authentication is off' => [0, false],
	]);

	test('a caller that has authorised the request needs no session', function () use ($device_query) {
		// Given nobody in the session and limited permissions
		CactiStubs::$configOptions['auth_method'] = 1;
		CactiStubs::willAlwaysReturn('get_simple_device_perms', false);
		CactiStubs::willReturnFor('db_fetch_assoc', 'FROM host AS h1', [['id' => 3]]);

		// When the list is requested as user -1
		$total   = 0;
		$devices = thold_get_allowed_devices('', 'description', '', $total, -1, 0);

		// Then the devices are listed without a policy filter
		expect($devices)->toBe([['id' => 3]])
			->and(CactiStubs::callsTo('get_policy_where'))->toBe([]);
	});

	test('a single device can be asked for', function () use ($device_query) {
		// Given a logged in user with simple permissions
		$_SESSION['sess_user_id'] = 9;

		// When device 5 is requested
		$total = 0;
		thold_get_allowed_devices('', 'description', '', $total, 0, 5);

		// Then the query is limited to that device
		expect($device_query())->toContain('WHERE h.id = 5');
	});

	test('disabled devices are hidden when the user has chosen to hide them', function ($setting, $hidden) use ($device_query) {
		// Given the user's hide-disabled preference
		CactiStubs::willAlwaysReturn('read_user_setting', $setting);
		$_SESSION['sess_user_id'] = 9;

		// When the device list is requested
		$total = 0;
		thold_get_allowed_devices('', 'description', '', $total, 0, 0);

		// Then disabled devices are excluded only when the preference is on
		expect(strpos($device_query(), '(h.disabled = "" OR h.disabled IS NULL)') !== false)->toBe($hidden);
	})->with([
		'preference on'  => ['on', true],
		'preference off' => ['', false],
	]);

	test('the page of devices is ordered and limited as asked', function () use ($device_query) {
		// Given a logged in user
		$_SESSION['sess_user_id'] = 9;

		// When the second page of devices is requested
		$total = 0;
		thold_get_allowed_devices('', 'hostname DESC', '30,30', $total, 0, 0);

		// Then the query carries the order and the limit
		expect($device_query())->toContain('ORDER BY hostname DESC LIMIT 30,30');
	});

	test('a host table without the graph count column gets the counts from the graph and data tables', function ($has_column, $joined) use ($device_query) {
		// Given whether the host table carries the cached graph counts
		CactiStubs::willAlwaysReturn('db_column_exists', $has_column);
		$_SESSION['sess_user_id'] = 9;

		// When the device list is requested
		$total = 0;
		thold_get_allowed_devices('', 'description', '', $total, 0, 0);

		// Then the counts are joined in only when the column is missing
		expect(strpos($device_query(), 'FROM data_local GROUP BY host_id') !== false)->toBe($joined);
	})->with([
		'column present' => [true, false],
		'column missing' => [false, true],
	]);
});

describe('Feature: the Thold tab is shown only to users who may view thresholds', function () {
	test('a user without the view realm gets no tab', function () {
		// Given a user without the View Thresholds realm
		CactiStubs::willAlwaysReturn('api_user_realm_auth', false);

		// When the tab is drawn
		$html = bdd_restricted_output('thold_show_tab');

		// Then nothing is printed
		expect($html)->toBe('');
	});

	test('a user with the view realm gets a link to the threshold views', function ($page, $image) {
		// Given a user with the realm on a page
		CactiStubs::willAlwaysReturn('get_current_page', $page);
		$GLOBALS['config']['url_path'] = '/cacti/';

		// When the tab is drawn
		$html = bdd_restricted_output('thold_show_tab');

		// Then the link points at the threshold graph page, highlighted on the plugin's own pages
		expect($html)->toContain('href="/cacti/plugins/thold/thold_graph.php"')
			->and($html)->toContain($image);
	})->with([
		'on another page'                 => ['graph_view.php', 'tab_thold.gif'],
		'on the threshold graph page'     => ['thold_graph.php', 'tab_thold_down.gif'],
		'on the failures view'            => ['thold_view_failures.php', 'tab_thold_down.gif'],
	]);
});

describe('Feature: saving and adding thresholds from a template honours graph permissions', function () {
	test('a template-linked save on a forbidden graph is refused before anything is written', function () {
		// Given a user who may view graph 2 only and a form for graph 6 that follows a template
		CactiStubs::$allowedGraphs = [2];
		CactiStubs::$requestVars   = ['id' => '0', 'local_graph_id' => '6', 'template_enabled' => 'on'];

		// When the form is saved
		$return_url = null;
		$result     = save_thold($return_url);

		// Then it is refused with a permission message and no statement is issued
		$messages = array_column(array_column(CactiStubs::callsTo('raise_message'), 'params'), 0);

		expect($result)->toBeFalse()
			->and($messages)->toBe(['Permission Denied'])
			->and(bdd_restricted_write_count())->toBe(0);
	});

	test('a permitted user adds a threshold from a template to a graph', function () {
		// Given graph 2 is viewable and a template matches its data source
		CactiStubs::$allowedGraphs = [2];
		bdd_restricted_add_from_template_lookups();

		// When the user adds template 3 to graph 2
		bdd_restricted_add_from_template(2);

		// Then one threshold is saved on that graph, linked to the template, and the user is told
		$saves = CactiStubs::callsTo('sql_save');

		expect($saves)->toHaveCount(1)
			->and((int) $saves[0]['params']['local_graph_id'])->toBe(2)
			->and((int) $saves[0]['params']['host_id'])->toBe(1)
			->and((int) $saves[0]['params']['thold_template_id'])->toBe(3)
			->and(array_column(array_column(CactiStubs::callsTo('raise_message'), 'params'), 0))
			->toBe(["Created Threshold for the Graph 'Load' using the Data Source 'load_1min'<br>"]);
	});

	test('a graph that already has a threshold from the template gets no second one', function () {
		// Given graph 2 is viewable and already has a threshold from template 3
		CactiStubs::$allowedGraphs = [2];
		bdd_restricted_add_from_template_lookups();
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'SELECT id FROM thold_data', [['id' => 9]]);

		// When the user adds template 3 to graph 2 again
		bdd_restricted_add_from_template(2);

		// Then nothing is saved and the user is told it already exists
		expect(CactiStubs::callsTo('sql_save'))->toBe([])
			->and(array_column(array_column(CactiStubs::callsTo('raise_message'), 'params'), 0))
			->toBe(['Threshold(s) Already Exists - No Thresholds Created']);
	});
});

/**
 * The lookups a single-graph "add from template" makes for graph 2, device 1 and template 3.
 *
 * @return void
 */
function bdd_restricted_add_from_template_lookups() {
	$columns = [
		'bl_alert', 'bl_cf', 'bl_fail_count', 'bl_fail_trigger', 'bl_pct_down', 'bl_pct_up',
		'bl_ref_time_range', 'bl_type', 'cdef', 'data_type', 'decimals', 'email_body',
		'email_body_restoral', 'email_body_warn', 'email_subject', 'email_subject_restoral',
		'email_subject_warn', 'exempt', 'expression', 'external_id', 'format_file',
		'graph_timespan', 'notes', 'notify_alert', 'notify_extra', 'notify_warning',
		'notify_warning_extra', 'percent_ds', 'persist_ack', 'repeat_alert', 'reset_ack',
		'restored_alert', 'show_units', 'skipscale', 'snmp_event_category',
		'snmp_event_description', 'snmp_event_severity', 'snmp_event_warning_severity',
		'syslog_enabled', 'syslog_facility', 'syslog_priority', 'thold_enabled',
		'thold_fail_trigger', 'thold_hi', 'thold_hrule_alert', 'thold_hrule_warning',
		'thold_low', 'thold_type', 'thold_warning_fail_count', 'thold_warning_fail_trigger',
		'thold_warning_hi', 'thold_warning_low', 'time_fail_length', 'time_fail_trigger',
		'time_hi', 'time_low', 'time_warning_fail_length', 'time_warning_fail_trigger',
		'time_warning_hi', 'time_warning_low', 'trigger_cmd_high', 'trigger_cmd_low',
		'trigger_cmd_norm', 'units_suffix', 'upper_ds',
	];

	$template = array_merge(array_fill_keys($columns, ''), [
		'id'               => 3,
		'data_template_id' => 2,
		'data_source_name' => 'load_1min',
		'suggested_name'   => 'Load Average',
	]);

	CactiStubs::willReturnFor('db_fetch_row_prepared', 'FROM thold_template', $template);
	CactiStubs::willReturnFor('db_fetch_row_prepared', 'SELECT dtr.local_data_id', ['data_template_id' => 2, 'local_data_id' => 7, 'host_id' => 1, 'graph_template_id' => 5]);
	CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'FROM data_template_rrd', [['id' => 18, 'data_input_field_id' => 0]]);
	CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT graph_template_id', 5);
	CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT name', 'Load');
}

/**
 * Run the single-graph "add from template" action for a graph.
 *
 * @param int $local_graph_id
 *
 * @return void
 */
function bdd_restricted_add_from_template($local_graph_id) {
	CactiStubs::$requestVars = ['host_id' => '1', 'local_graph_id' => (string) $local_graph_id, 'thold_template_id' => '3'];

	$saved_method               = $_SERVER['REQUEST_METHOD'] ?? null;
	$_SERVER['REQUEST_METHOD'] = 'POST';

	try {
		// The action ends in a redirect; keep its header call out of the test output.
		bdd_restricted_output('thold_add_graphs_action_execute');
	} finally {
		if ($saved_method === null) {
			unset($_SERVER['REQUEST_METHOD']);
		} else {
			$_SERVER['REQUEST_METHOD'] = $saved_method;
		}
	}
}
