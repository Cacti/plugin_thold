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
 * Feature: an administrator installs, upgrades and checks the plugin.
 *
 * Installing registers the plugin's hooks and realms with Cacti and builds its
 * tables; upgrading refuses installs that predate the supported baseline. The
 * schema installer is a recording stand-in, so each scenario reads the tables,
 * columns and hooks the plugin asked Cacti to create.
 *
 * thold_upgrade_database() itself is only exercised through the path that
 * refuses a legacy install: its other paths define IN_PLUGIN_INSTALL, which
 * the schema cache test must find undefined.
 */

uses(TestCase::class);

thold_test_load(dirname(__DIR__, 2) . '/includes/functions.php');
thold_test_load(dirname(__DIR__, 2) . '/includes/polling.php');
thold_test_load(dirname(__DIR__, 2) . '/includes/settings.php');
thold_test_load(dirname(__DIR__, 2) . '/includes/tab.php');
thold_test_load(dirname(__DIR__, 2) . '/includes/database.php');
thold_test_load(dirname(__DIR__, 2) . '/setup.php');
thold_test_load(dirname(__DIR__, 2) . '/includes/upgrade_legacy.php');

/*
 * The schema installer functions of Cacti core. Each call is kept in full for the
 * scenarios, and also in the shape tests/fixtures/upgrade-schema-helpers.php uses, so
 * the schema cache test still sees every table call when this definition comes first.
 */
if (!function_exists('api_plugin_db_table_create')) {
	function api_plugin_db_table_create($plugin, $table, $data) {
		$GLOBALS['bdd_install_schema'][]  = ['api_plugin_db_table_create', $plugin, $table, $data];
		$GLOBALS['schema_calls'][]        = ['api_plugin_db_table_create', defined('IN_PLUGIN_INSTALL')];

		return true;
	}
}

if (!function_exists('api_plugin_db_add_column')) {
	function api_plugin_db_add_column($plugin, $table, $column) {
		$GLOBALS['bdd_install_schema'][]  = ['api_plugin_db_add_column', $plugin, $table, $column];
		$GLOBALS['schema_calls'][]        = ['api_plugin_db_add_column', defined('IN_PLUGIN_INSTALL')];

		return true;
	}
}

if (!function_exists('db_add_index')) {
	function db_add_index($table, $type, $name, $columns) {
		$GLOBALS['bdd_install_schema'][]  = ['db_add_index', $table, $type, $name, $columns];
		$GLOBALS['schema_calls'][]        = ['db_add_index', defined('IN_PLUGIN_INSTALL')];

		return true;
	}
}

if (!function_exists('db_remove_column')) {
	function db_remove_column($table, $column, $log = true, $db_conn = false) {
		CactiStubs::record('db_remove_column', $table, [$column]);

		return true;
	}
}

// The Cacti version the bootstrap detected, restored after the scenarios that pretend otherwise.
$GLOBALS['bdd_install_cacti_version'] = $GLOBALS['config']['cacti_version'];

beforeEach(function () {
	$GLOBALS['bdd_install_schema'] = [];
	$GLOBALS['schema_calls']       = [];
});

afterEach(function () {
	unset($GLOBALS['config']['is_web']);

	$GLOBALS['config']['cacti_version'] = $GLOBALS['bdd_install_cacti_version'];
});

/**
 * The hooks the plugin asked Cacti to register, as [hook => [[function, file], ...]].
 *
 * @return array<string, array<int, array{0: string, 1: string}>>
 */
function bdd_install_hooks() {
	$hooks = [];

	foreach (CactiStubs::callsTo('api_plugin_register_hook') as $call) {
		$hooks[$call['sql']][] = [$call['params']['function'], $call['params']['file']];
	}

	return $hooks;
}

/**
 * The definition handed to Cacti's schema installer for a table.
 *
 * @param string $table
 *
 * @return array<string, mixed>
 */
function bdd_install_table($table) {
	foreach ($GLOBALS['bdd_install_schema'] as $call) {
		if ($call[0] === 'api_plugin_db_table_create' && $call[2] === $table) {
			return $call[3];
		}
	}

	return [];
}

/**
 * The column definitions of a table, keyed by column name.
 *
 * @param string $table
 *
 * @return array<string, array<string, mixed>>
 */
function bdd_install_columns($table) {
	$columns = [];

	foreach (bdd_install_table($table)['columns'] ?? [] as $column) {
		$columns[$column['name']] = $column;
	}

	return $columns;
}

describe('Feature: installing the plugin registers it with Cacti', function () {
	test('an install on a Cacti older than 1.2 registers and creates nothing', function () {
		// Given a Cacti that predates plugin architecture 1.2
		$GLOBALS['config']['cacti_version'] = '1.1.38';

		// When the plugin is installed
		$result = plugin_thold_install();

		// Then it declines and Cacti is left untouched
		expect($result)->toBeFalse()
			->and(CactiStubs::callsTo('api_plugin_register_hook'))->toBe([])
			->and(CactiStubs::callsTo('api_plugin_register_realm'))->toBe([])
			->and($GLOBALS['bdd_install_schema'])->toBe([]);
	});

	test('the plugin hooks into Cacti where each feature needs it', function ($hook, $function, $file) {
		// Given a fresh install
		plugin_thold_install();

		// When Cacti is asked what the plugin registered
		$registered = bdd_install_hooks();

		// Then the hook is registered once, to the right function in the right file
		expect($registered[$hook] ?? [])->toBe([[$function, $file]]);
	})->with([
		'the page header'                    => ['page_head', 'thold_page_head', 'setup.php'],
		'the tab bar'                        => ['top_header_tabs', 'thold_show_tab', 'includes/tab.php'],
		'the settings page'                  => ['config_settings', 'thold_config_settings', 'includes/settings.php'],
		'threshold checks at poll time'      => ['poller_output', 'thold_poller_output', 'includes/polling.php'],
		'maintenance after each poll'        => ['poller_bottom', 'thold_poller_bottom', 'includes/polling.php'],
		'device up and down tracking'        => ['update_host_status', 'thold_update_host_status', 'includes/polling.php'],
		'the Apply Thresholds device action' => ['device_action_execute', 'thold_device_action_execute', 'setup.php'],
		'saving a device'                    => ['api_device_save', 'thold_api_device_save', 'setup.php'],
		'creating a device'                  => ['api_device_new', 'thold_api_device_new', 'setup.php'],
		'device automation'                  => ['device_threshold_autocreate', 'thold_device_autocreate', 'setup.php'],
		'graphs made from templates'         => ['create_complete_graph_from_template', 'thold_create_graph_thold', 'setup.php'],
		'the graph buttons'                  => ['graph_buttons', 'thold_graph_button', 'setup.php'],
		'removing data sources'              => ['data_source_remove', 'thold_data_source_remove', 'setup.php'],
		'the graph bulk action'              => ['graphs_action_execute', 'thold_graphs_action_execute', 'setup.php'],
		'saving a user'                      => ['user_admin_setup_sql_save', 'thold_user_admin_setup_sql_save', 'setup.php'],
		'the log viewer'                     => ['clog_regex_array', 'thold_clog_regex_array', 'setup.php'],
	]);

	test('the thumbnail and full graph buttons share one handler', function () {
		// Given a fresh install
		plugin_thold_install();

		// When the registrations are read
		$registered = bdd_install_hooks();

		// Then both graph button hooks use the same function
		expect($registered['graph_buttons_thumbnails'])->toBe($registered['graph_buttons']);
	});

	test('every hook the install registers names a function the plugin defines and a file it ships', function () {
		// Given a fresh install
		plugin_thold_install();

		// When each registration is checked against the plugin's code
		$missing = [];

		foreach (bdd_install_hooks() as $hook => $registrations) {
			foreach ($registrations as [$function, $file]) {
				// Optional-integration libraries load only when their hook fires.
				if (!function_exists($function) && str_starts_with($file, 'includes/') && is_readable(dirname(__DIR__, 2) . '/' . $file)) {
					require_once dirname(__DIR__, 2) . '/' . $file;
				}

				if (!function_exists($function) || !is_readable(dirname(__DIR__, 2) . '/' . $file)) {
					$missing[] = $hook . ' -> ' . $function . ' (' . $file . ')';
				}
			}
		}

		// Then none points at a function Cacti could not call
		expect($missing)->toBe([]);
	});

	test('the plugin registers the realms that gate its pages', function ($files, $title) {
		// Given a fresh install
		plugin_thold_install();

		// When the realms are read
		$realms = [];

		foreach (CactiStubs::callsTo('api_plugin_register_realm') as $call) {
			$realms[$call['sql']] = $call['params']['title'];
		}

		// Then the pages are grouped under the right title
		expect($realms[$files] ?? null)->toBe($title);
	})->with([
		'editing thresholds'          => ['thold.php', 'Configure Thresholds'],
		'editing threshold templates' => ['thold_templates.php', 'Configure Threshold Templates'],
		'notification management'     => ['notify_lists.php,notify_queue.php', 'Manage Notification Lists'],
		'viewing thresholds'          => ['thold_graph.php', 'View Thresholds'],
	]);

	test('a fresh install builds the whole schema', function () {
		// Given a fresh install
		plugin_thold_install();

		// When the tables created are listed
		$tables = [];

		foreach ($GLOBALS['bdd_install_schema'] as $call) {
			if ($call[0] === 'api_plugin_db_table_create') {
				$tables[] = $call[2];
			}
		}

		// Then every table the plugin uses is created for the plugin
		expect($tables)->toBe([
			'thold_data',
			'thold_template',
			'plugin_thold_contacts',
			'plugin_thold_template_contact',
			'plugin_thold_threshold_contact',
			'plugin_thold_log',
			'plugin_notification_lists',
			'plugin_thold_host_failed',
			'plugin_thold_daemon_data',
			'plugin_thold_host_template',
			'plugin_thold_host',
			'notification_queue',
			'plugin_thold_dashboard_cache',
		]);
	});

	test('an upgrade of a legacy install is refused before anything is registered', function () {
		// Given an install recorded as version 1.2.4, older than the upgrade baseline
		CactiStubs::willReturnFor('db_fetch_cell', 'FROM plugin_config', '1.2.4');

		// When the plugin is installed as an upgrade
		$result = plugin_thold_install(true);

		// Then it declines and leaves hooks, realms and tables alone
		expect($result)->toBeFalse()
			->and(CactiStubs::callsTo('api_plugin_register_hook'))->toBe([])
			->and(CactiStubs::callsTo('api_plugin_register_realm'))->toBe([])
			->and($GLOBALS['bdd_install_schema'])->toBe([]);
	});

	test('an upgrade of a supported install re-registers the hooks, and re-enables them only if the plugin is enabled', function ($enabled, $expected_enables) {
		// Given a supported install (the database upgrade is then stopped by a legacy version
		// on its own read, so the schema is not touched here)
		CactiStubs::willReturn('db_fetch_cell', '1.8.3');
		CactiStubs::willReturn('db_fetch_cell', '1.2.4');
		CactiStubs::willReturn('api_plugin_is_enabled', $enabled);

		// When the plugin is installed as an upgrade
		plugin_thold_install(true);

		// Then the hooks are registered again, and enabled hooks are switched back on
		expect(bdd_install_hooks())->toHaveKey('poller_output')
			->and(count(CactiStubs::callsTo('api_plugin_enable_hooks')))->toBe($expected_enables);
	})->with([
		'the plugin is enabled'  => [true, 1],
		'the plugin is disabled' => [false, 0],
	]);
});

describe('Feature: the tables the plugin creates', function () {
	test('each table has the columns, keys and primary key the plugin relies on', function ($table, array $columns, $primary, array $keys) {
		// Given the plugin builds its schema
		thold_setup_database();

		// When the definition of one table is read
		$definition = bdd_install_table($table);
		$actual     = bdd_install_columns($table);

		// Then it declares the columns, the primary key and the keys
		foreach ($columns as $name => $expected) {
			expect($actual)->toHaveKey($name);

			foreach ($expected as $property => $value) {
				expect($actual[$name][$property] ?? null)->toBe($value);
			}
		}

		expect($definition['primary'] ?? null)->toBe($primary)
			->and(array_column($definition['keys'] ?? [], 'name'))->toBe($keys)
			->and($definition['type'])->toBe('InnoDB');
	})->with([
		'thresholds' => ['thold_data', [
			'id'                => ['type' => 'int(11)', 'auto_increment' => true],
			'local_graph_id'    => ['type' => 'int(11)', 'default' => '0'],
			'thold_per_enabled' => ['type' => 'char(3)', 'default' => 'on'],
			'thold_enabled'     => ['type' => "enum('on','off')", 'default' => 'on'],
			'thold_hi'          => ['type' => 'varchar(100)', 'NULL' => true],
			'template_enabled'  => ['type' => 'char(3)', 'default' => ''],
			'acknowledgment'    => ['type' => 'char(3)', 'default' => ''],
		], 'id', ['host_id', 'local_data_id', 'data_template_rrd_id', 'local_graph_id', 'thold_template_id', 'thold_enabled', 'template_enabled', 'tcheck', 'data_template_id', 'graph_template_id']],
		'threshold templates' => ['thold_template', [
			'id'               => ['type' => 'int(11)', 'auto_increment' => true],
			'suggested_name'   => ['type' => 'varchar(255)'],
			'notify_templated' => ['type' => 'char(3)', 'default' => 'on'],
			'thold_enabled'    => ['type' => "enum('on','off')", 'default' => 'on'],
		], 'id', ['id', 'data_source_id', 'data_template_id']],
		'contacts' => ['plugin_thold_contacts', [
			'user_id' => ['type' => 'int(12)', 'NULL' => false],
			'type'    => ['type' => 'varchar(32)'],
			'data'    => ['type' => 'text'],
		], 'id', ['type', 'user_id']],
		'template contacts' => ['plugin_thold_template_contact', [
			'template_id' => ['type' => 'int(12)', 'NULL' => false],
			'contact_id'  => ['type' => 'int(12)', 'NULL' => false],
		], null, ['template_id', 'contact_id']],
		'threshold contacts' => ['plugin_thold_threshold_contact', [
			'thold_id'   => ['type' => 'int(12)', 'NULL' => false],
			'contact_id' => ['type' => 'int(12)', 'NULL' => false],
		], null, ['thold_id', 'contact_id']],
		'the log' => ['plugin_thold_log', [
			'threshold_id'    => ['type' => 'int(10)', 'NULL' => false],
			'threshold_value' => ['type' => 'varchar(64)'],
			'current'         => ['type' => 'varchar(64)', 'default' => ''],
			'status'          => ['type' => 'int(5)'],
			'description'     => ['type' => 'varchar(255)'],
		], 'id', ['time', 'host_id', 'local_graph_id', 'threshold_id', 'threshold_status_time', 'status', 'type']],
		'notification lists' => ['plugin_notification_lists', [
			'emails'     => ['type' => 'varchar(512)'],
			'bcc_emails' => ['type' => 'varchar(512)'],
			'enabled'    => ['type' => 'char(3)', 'default' => ''],
		], 'id', []],
		'devices that are down' => ['plugin_thold_host_failed', [
			'poller_id' => ['type' => 'int(10)', 'default' => '1'],
			'host_id'   => ['type' => 'int(12)', 'unsigned' => true],
		], 'id', []],
		'queued daemon data' => ['plugin_thold_daemon_data', [
			'thread_id'     => ['type' => 'int(11)', 'default' => '0'],
			'rrd_reindexed' => ['type' => 'varchar(600)'],
			'time'          => ['type' => 'timestamp', 'default' => 'CURRENT_TIMESTAMP'],
		], null, ['id']],
		'threshold templates of a device template' => ['plugin_thold_host_template', [
			'host_template_id'  => ['type' => 'int(11)', 'default' => '0'],
			'thold_template_id' => ['type' => 'int(11)', 'default' => '0'],
		], 'id', []],
		'threshold templates of a device' => ['plugin_thold_host', [
			'host_id'           => ['type' => 'int(11)', 'default' => '0'],
			'thold_template_id' => ['type' => 'int(11)', 'default' => '0'],
		], 'id', []],
		'the notification queue' => ['notification_queue', [
			'id'            => ['type' => 'bigint', 'auto_increment' => true],
			'topic'         => ['type' => 'varchar(20)'],
			'event_data'    => ['type' => 'longblob'],
			'attempt_count' => ['type' => 'int', 'default' => '0'],
			'next_attempt'  => ['type' => 'timestamp', 'NULL' => true],
		], 'id', ['topic_processed', 'retry_ready', 'process_id', 'object_id', 'host_id', 'hostname']],
	]);

	test('a contact is unique per user and type', function () {
		// Given the plugin builds its schema
		thold_setup_database();

		// When the unique keys of the contacts table are read
		$unique = bdd_install_table('plugin_thold_contacts')['unique_keys'];

		// Then a user cannot have two contacts of one type
		expect($unique)->toBe([['name' => 'user_id_type', 'columns' => 'user_id`, `type']]);
	});

	test('the log is indexed for the Recovered status lookup', function () {
		// Given the plugin builds its schema
		thold_setup_database();

		// When the keys of the log table are read
		$keys = array_column(bdd_install_table('plugin_thold_log')['keys'], 'columns', 'name');

		// Then threshold, status and time are indexed together
		expect($keys['threshold_status_time'])->toBe('threshold_id`, `status`, `time');
	});

	test('the device table gains the three notification columns of the plugin', function ($column, $type, $nullable, $default) {
		// Given the plugin builds its schema
		thold_setup_database();

		// When the columns added to the core host table are listed
		$added = [];

		foreach ($GLOBALS['bdd_install_schema'] as $call) {
			if ($call[0] === 'api_plugin_db_add_column' && $call[2] === 'host') {
				$added[$call[3]['name']] = $call[3];
			}
		}

		// Then each is added for the plugin with its type and default
		expect($added[$column]['type'])->toBe($type)
			->and($added[$column]['NULL'])->toBe($nullable)
			->and($added[$column]['default'] ?? null)->toBe($default);
	})->with([
		'send email'        => ['thold_send_email', 'int(10)', false, '1'],
		'device email'      => ['thold_host_email', 'int(10)', true, null],
		'failure count'     => ['thold_failure_count', 'int(10)', false, '0'],
	]);

	test('lookups on core tables get the indexes the plugin queries by', function ($table, $name) {
		// Given the plugin builds its schema
		thold_setup_database();

		// When the indexes added to core tables are listed
		$indexes = [];

		foreach ($GLOBALS['bdd_install_schema'] as $call) {
			if ($call[0] === 'db_add_index') {
				$indexes[] = [$call[1], $call[3], $call[4]];
			}
		}

		// Then the index is added on its own column
		expect($indexes)->toContain([$table, $name, [$name]]);
	})->with([
		'data sources by data template' => ['data_local', 'data_template_id'],
		'data sources by data query'    => ['data_local', 'snmp_query_id'],
		'query cache by data query'     => ['host_snmp_cache', 'snmp_query_id'],
	]);

	test('an index Cacti already has on a core table is left in place', function () {
		// Given the core tables already carry the indexes
		CactiStubs::willAlwaysReturn('db_index_exists', true);

		// When the plugin builds its schema
		thold_setup_database();

		// Then none of them is dropped and added again
		$core = array_filter($GLOBALS['bdd_install_schema'], static fn ($call) => $call[0] === 'db_add_index' && in_array($call[1], ['data_local', 'host_snmp_cache'], true));

		expect($core)->toBe([]);
	});

	test('schema setup widens columns without rewriting threshold enable flags', function ($fragment) {
		// Given the plugin builds its schema
		thold_setup_database();

		// When the statements it runs are read
		$statements = array_map(function ($call) {
			return preg_replace('/\s+/', ' ', $call['sql']);
		}, CactiStubs::callsTo('db_execute'));

		// Then the expected statement is among them
		expect($statements)->toContain($fragment)
			->not->toContain('UPDATE thold_data SET thold_enabled = "on" WHERE thold_template_id = 0 OR template_enabled != "on"');
	})->with([
		'a wider settings value' => ["ALTER TABLE settings MODIFY COLUMN `value` varchar(4096) NOT NULL default ''"],
		'a log current column'   => ['ALTER TABLE plugin_thold_log MODIFY COLUMN current varchar(64) NOT NULL default ""'],
	]);

	test('the device screen hooks are registered by the schema build as well', function () {
		// Given the plugin builds its schema on its own
		thold_setup_database();

		// When the hooks it registered are read
		$registered = bdd_install_hooks();

		// Then the device edit and device list hooks exist
		expect($registered['host_edit_bottom'])->toBe([['thold_host_edit_bottom', 'setup.php']])
			->and($registered['device_top'])->toBe([['thold_device_top', 'setup.php']]);
	});

	test('a fresh install gives every required text column of a thold table the default an upgrade gives it', function () {
		// Given the plugin builds its schema as a fresh install does
		thold_setup_database();

		// When the required text columns of the tables an upgrade rewrites are read
		$missing = [];

		foreach ($GLOBALS['bdd_install_schema'] as $call) {
			if ($call[0] !== 'api_plugin_db_table_create' || strpos($call[2], 'thold') === false) {
				continue;
			}

			foreach (bdd_install_columns($call[2]) as $name => $column) {
				if (stripos($column['type'], 'char') !== false && ($column['NULL'] ?? true) === false && !array_key_exists('default', $column)) {
					$missing[] = $call[2] . '.' . $name;
				}
			}
		}

		// Then none is left without the empty default thold_upgrade_database() sets (#934)
		expect($missing)->toBe([]);
	});
});

describe('Feature: an install is checked against the upgrade baseline', function () {
	test('only installs older than the baseline need the legacy upgrade', function ($version, $expected) {
		// Given the version recorded for the plugin
		// When it is compared with the baseline
		// Then only an older, recorded version needs the legacy upgrade
		expect(thold_upgrade_needs_legacy($version))->toBe($expected);
	})->with([
		'nothing recorded'        => [null, false],
		'an old 0.x release'      => ['0.9', true],
		'the last legacy release' => ['1.4.99', true],
		'the baseline plus a patch' => ['1.5.0', false],
		'a later minor release'   => ['1.10', false],
	]);

	test('a refused install is logged with the version found and the baseline', function () {
		// Given an install recorded as 1.2.4
		// When the upgrade is checked
		$blocked = thold_upgrade_blocked_by_legacy('1.2.4');

		// Then it is blocked and the administrator is told what to run
		expect($blocked)->toBeTrue()
			->and(CactiStubs::$log)->toBe(["ERROR: Thold 1.2.4 is older than 1.5 and cannot be upgraded automatically. Run 'php plugins/thold/cli/upgrade_legacy.php' from the Cacti directory first."]);
	});

	test('a fresh install is not blocked and logs nothing', function () {
		// Given no recorded version
		// When the upgrade is checked
		// Then it proceeds quietly
		expect(thold_upgrade_blocked_by_legacy(''))->toBeFalse()
			->and(CactiStubs::$log)->toBe([]);
	});

	test('the version this code ships is not older than the upgrade baseline', function () {
		// Given the plugin's INFO file
		$version = plugin_thold_version()['version'];

		// When it is compared with the baseline
		// Then a fresh install never needs the legacy upgrade
		expect(thold_upgrade_needs_legacy($version))->toBeFalse();
	});

	test('an upgrade check runs on the plugin pages and the pages that manage plugins', function ($page) {
		// Given the administrator is on this page and the recorded version matches the code
		CactiStubs::willAlwaysReturn('get_current_page', $page);
		CactiStubs::willReturnFor('db_fetch_cell', 'FROM plugin_config', plugin_thold_version()['version']);

		// When the upgrade check runs
		$result = plugin_thold_upgrade();

		// Then the recorded version is read and no reinstall happens
		expect($result)->toBeTrue()
			->and(count(CactiStubs::callsTo('db_fetch_cell')))->toBe(1)
			->and(CactiStubs::callsTo('api_plugin_register_hook'))->toBe([]);
	})->with([
		'thold.php'           => ['thold.php'],
		'thold_graph.php'     => ['thold_graph.php'],
		'thold_templates.php' => ['thold_templates.php'],
		'poller.php'          => ['poller.php'],
		'plugins.php'         => ['plugins.php'],
		'clog.php'            => ['clog.php'],
	]);

	test('a legacy install on the web is told why its pages stay broken, and on the command line only the log has it', function ($is_web, $messages) {
		// Given an old install on a plugin page
		$GLOBALS['config']['is_web'] = $is_web;
		CactiStubs::willAlwaysReturn('get_current_page', 'thold.php');
		CactiStubs::willReturnFor('db_fetch_cell', 'FROM plugin_config', '1.2.4');

		// When the upgrade check runs
		$result = plugin_thold_upgrade();

		// Then it returns without installing and the notice appears only on the web
		expect($result)->toBeTrue()
			->and(count(CactiStubs::callsTo('raise_message')))->toBe($messages)
			->and(CactiStubs::callsTo('api_plugin_register_hook'))->toBe([]);
	})->with([
		'on the web'          => [true, 1],
		'on the command line' => [false, 0],
	]);
});

describe('Feature: an upgrade keeps the schema it builds and runs once', function () {
	test('the upgrade widens the threshold name without changing whether it may be empty', function () {
		// Given the schema the plugin builds and the statement the upgrade widens the name with
		thold_setup_database();
		$source = (string) file_get_contents(dirname(__DIR__, 2) . '/includes/database.php');

		preg_match('/MODIFY COLUMN name varchar\(255\) ([^\'"]*)[\'"]/', $source, $alter);

		// When the two are compared
		$nullable = bdd_install_columns('thold_data')['name']['NULL'];

		// Then both allow an empty name, so neither undoes the other on the next upgrade
		expect($nullable)->toBeTrue()
			->and(trim($alter[1] ?? ''))->toBe('NULL');
	});

	test('a device or device template is associated with a threshold template once', function ($table, $key, array $columns) {
		// Given a database whose association tables lack their unique keys
		thold_setup_database();

		$declared = bdd_install_table($table)['unique_keys'] ?? [];
		$added    = array_values(array_filter($GLOBALS['bdd_install_schema'], function ($call) use ($table) {
			return $call[0] === 'db_add_index' && $call[1] === $table;
		}));
		$deduped  = array_values(array_filter(CactiStubs::callsTo('db_execute'), function ($call) use ($table) {
			return strpos($call['sql'], "DELETE newer FROM $table AS newer") !== false;
		}));

		// Then the repeats are removed first, and the unique key is declared and added
		expect($declared)->toBe([['name' => $key, 'columns' => implode('`, `', $columns)]])
			->and($added)->toBe([['db_add_index', $table, 'UNIQUE INDEX', $key, $columns]])
			->and($deduped)->toHaveCount(1)
			->and(preg_replace('/\s+/', ' ', $deduped[0]['sql']))->toContain("ON newer.{$columns[0]} = older.{$columns[0]} AND newer.{$columns[1]} = older.{$columns[1]} AND newer.id > older.id");
	})->with([
		'device'          => ['plugin_thold_host', 'host_thold_template', ['host_id', 'thold_template_id']],
		'device template' => ['plugin_thold_host_template', 'host_template_thold_template', ['host_template_id', 'thold_template_id']],
	]);

	test('a unique key that is already there is left alone, and a missing table is not deduplicated', function () {
		// Given both keys present and the device template table missing
		CactiStubs::willAlwaysReturn('db_index_exists', true);
		CactiStubs::willReturnFor('db_table_exists', 'plugin_thold_host_template', false);

		thold_setup_database();

		$deduped = array_filter(CactiStubs::callsTo('db_execute'), function ($call) {
			return strpos($call['sql'], 'DELETE newer FROM') !== false;
		});

		// Then no index is added and only the device table is deduplicated
		expect(array_filter($GLOBALS['bdd_install_schema'], fn($call) => $call[0] === 'db_add_index' && strpos($call[1], 'plugin_thold_host') === 0))->toBe([])
			->and(array_values(array_map(fn($call) => preg_replace('/\s+/', ' ', $call['sql']), $deduped)))->toHaveCount(1)
			->and(array_values($deduped)[0]['sql'])->toContain('DELETE newer FROM plugin_thold_host AS newer');
	});
});

describe('Feature: the legacy CLI migrates each threshold and template independently', function () {
	beforeEach(function () {
		require_once dirname(__DIR__) . '/fixtures/upgrade-schema-helpers.php';

		// Load the real version gates and migrations without running the CLI dispatcher.
		if (!function_exists('thold_upgrade_legacy_database')) {
			$source = file_get_contents(dirname(__DIR__, 2) . '/cli/upgrade_legacy.php');
			$start  = strpos($source, 'function thold_legacy_steps(');
			$end    = strpos($source, 'function display_version(');

			$this::requireExtractedCode(substr($source, $start, $end - $start));
		}
	});

	test('only empty bodies inherit the matching global alert or warning', function () {
		$db = new PDO('sqlite::memory:');
		$db->exec('CREATE TABLE thold_data (email_body TEXT, email_body_warn TEXT)');
		$db->exec("INSERT INTO thold_data VALUES ('', 'Local warning'), ('Local alert', '')");
		$db->exec('CREATE TABLE thold_template AS SELECT * FROM thold_data');

		CactiStubs::$configOptions['thold_alert_text']   = 'Global alert';
		CactiStubs::$configOptions['thold_warning_text'] = 'Global warning';
		thold_upgrade_legacy_database('1.0.5');

		foreach (CactiStubs::callsTo('db_execute_prepared') as $call) {
			if (str_contains($call['sql'], 'SET email_body')) {
				$db->prepare($call['sql'])->execute($call['params']);
			}
		}

		$expected = [
			['Global alert', 'Local warning'],
			['Local alert', 'Global warning'],
		];

		expect($db->query('SELECT * FROM thold_data ORDER BY rowid')->fetchAll(PDO::FETCH_NUM))->toBe($expected)
			->and($db->query('SELECT * FROM thold_template ORDER BY rowid')->fetchAll(PDO::FETCH_NUM))->toBe($expected);
	});

	test('the last change comes from the most recent qualifying log entry for each threshold', function () {
		$db = new PDO('sqlite::memory:');
		$db->exec('CREATE TABLE plugin_thold_log (threshold_id INTEGER, time INTEGER, status INTEGER)');
		$db->exec('INSERT INTO plugin_thold_log VALUES (7, 100, 0), (7, 120, 4), (8, 200, 1), (8, 250, 99), (9, 300, 99)');

		thold_upgrade_legacy_database('1.2.3');

		// The outer joined UPDATE is MySQL-specific. Run its log selection against the fixture.
		$sql = implode("\n", array_column(CactiStubs::callsTo('db_execute'), 'sql'));
		expect(preg_match('/LEFT JOIN \((.*?)\) AS ptl/s', $sql, $matches))->toBe(1);

		$rows = $db->query($matches[1])->fetchAll(PDO::FETCH_NUM);
		sort($rows);

		expect($rows)->toBe([[7, 120], [8, 200]]);
	});
});

describe('Feature: the legacy upgrade keeps what the schema build would lose', function () {
	test('settings that followed old columns are kept before the build adds those columns', function () {
		// Given a 1.0.5 install with a per-threshold body and trigger commands, and no misspelled column
		CactiStubs::willReturn('db_column_exists', true);
		CactiStubs::willReturn('db_column_exists', true);
		CactiStubs::willReturn('db_column_exists', false);

		thold_legacy_preserve_columns('1.0.5');

		// Then both settings are switched on and nothing is altered
		expect(CactiStubs::$configOptions['thold_enable_per_thold_body'] ?? null)->toBe('on')
			->and(CactiStubs::$configOptions['thold_enable_scripts'] ?? null)->toBe('on')
			->and(CactiStubs::callsTo('db_execute'))->toBe([]);
	});

	test('the misspelled acknowledgement column is renamed, or merged and dropped', function (array $exists, array $statements) {
		// Given a 1.2 install with the misspelled column and maybe the correct one as well
		foreach ($exists as $answer) {
			CactiStubs::willReturn('db_column_exists', $answer);
		}

		thold_legacy_preserve_columns('1.2');

		// Then its values survive under the correct name
		expect(array_map(fn($call) => preg_replace('/\s+/', ' ', $call['sql']), CactiStubs::callsTo('db_execute')))->toBe($statements)
			->and(CactiStubs::$configOptions)->not->toHaveKey('thold_enable_scripts');
	})->with([
		'only the misspelled column' => [[true, false], ['ALTER TABLE thold_data CHANGE COLUMN acknowledgement acknowledgment char(3) NOT NULL default ""']],
		'both columns'               => [[true, true], ['UPDATE thold_data SET acknowledgment = acknowledgement WHERE acknowledgment = ""', 'ALTER TABLE thold_data DROP COLUMN acknowledgement']],
	]);

	test('an install from 1.2.1 on needs nothing kept', function () {
		thold_legacy_preserve_columns('1.2.1');

		expect(CactiStubs::callsTo('db_column_exists'))->toBe([])
			->and(CactiStubs::callsTo('db_execute'))->toBe([]);
	});
});

describe('Feature: only one request runs an upgrade', function () {
	afterEach(function () {
		unset($GLOBALS['thold_task_registry_hostname'], $GLOBALS['thold_task_shutdown'], $GLOBALS['thold_task_ids'], $GLOBALS['thold_upgrade_lease']);
		$GLOBALS['thold_task_registry_converted'] = false;
	});

	test('repairs and the legacy CLI stop when another upgrade is running', function () {
		CactiStubs::willReturnFor('db_fetch_cell', 'GET_LOCK', 0);

		expect(thold_repair_schema('name_cache'))->toContain('Another Thold upgrade')
			->and(thold_repair_schema('local_graph_id'))->toContain('Another Thold upgrade')
			->and(thold_run_locked_upgrade(fn () => test()->fail('Unexpected migration'), '1.2.4'))->toContain('Another Thold upgrade')
			->and(CactiStubs::callsTo('db_column_exists'))->toBe([])
			->and(CactiStubs::callsTo('db_execute'))->toBe([])
			->and(CactiStubs::callsTo('db_execute_prepared'))->toBe([]);

		$calls = CactiStubs::callsTo('db_fetch_cell');
		expect($calls)->toHaveCount(3);

		foreach ($calls as $call) {
			expect($call['sql'])->toContain('GET_LOCK');
		}
	});

	test('a legacy CLI that lost the race does not replay old steps', function () {
		CactiStubs::willReturnFor('db_fetch_cell', 'GET_LOCK', 1);
		CactiStubs::willReturnFor('db_fetch_cell', 'FROM plugin_config', '1.8.3');

		expect(thold_run_locked_upgrade(fn () => test()->fail('Unexpected migration'), '1.2.4'))->toContain('version changed')
			->and(CactiStubs::callsTo('db_execute'))->toBe([])
			->and(CactiStubs::callsTo('db_execute_prepared'))->toBe([]);

		$calls = CactiStubs::callsTo('db_fetch_cell');
		expect($calls[0]['sql'])->toContain('GET_LOCK')
			->and($calls[1]['sql'])->toContain('FROM plugin_config')
			->and($calls[2]['sql'])->toContain('RELEASE_LOCK');
	});

	test('an interrupted legacy upgrade releases its lock', function () {
		CactiStubs::willReturnFor('db_fetch_cell', 'GET_LOCK', 1);
		CactiStubs::willReturnFor('db_fetch_cell', 'FROM plugin_config', '1.2.4');

		expect(fn () => thold_run_locked_upgrade(static function () {
			throw new RuntimeException('migration interrupted');
		}, '1.2.4'))->toThrow(RuntimeException::class, 'migration interrupted');

		$calls = CactiStubs::callsTo('db_fetch_cell');
		expect($calls[2]['sql'])->toContain('RELEASE_LOCK');
	});

	test('on Cacti 1.2 the upgrade holds a named lock and releases it', function ($granted) {
		// Given a Cacti without the cluster-wide process registry
		CactiStubs::willReturnFor('db_fetch_cell', 'GET_LOCK', $granted);

		// When the upgrade lock is taken and released
		$held = thold_upgrade_lock();
		thold_upgrade_unlock();

		$sql = array_map(fn($call) => $call['sql'], CactiStubs::callsTo('db_fetch_cell'));

		// Then the named lock is asked for without waiting and released
		expect($held)->toBe($granted === 1)
			->and($sql)->toBe(["SELECT GET_LOCK(CONCAT(DATABASE(), ':thold_upgrade'), 0)", "SELECT RELEASE_LOCK(CONCAT(DATABASE(), ':thold_upgrade'))"]);
	})->with([
		'granted' => [1],
		'held by another request' => [0],
	]);

	test('with the process registry the upgrade registers a task and removes it', function () {
		// Given a host-aware Cacti whose registry admits the task
		// Any defined function stands in for core's registry host name lookup
		$GLOBALS['thold_task_registry_hostname']  = 'gethostname';
		$GLOBALS['thold_task_registry_converted'] = true;
		$GLOBALS['thold_task_shutdown']           = true;
		CactiStubs::willAlwaysReturn('db_fetch_insert_id', '17');

		// When the upgrade lock is taken and released
		$held = thold_upgrade_lock();
		thold_upgrade_unlock();

		$removed = array_values(array_filter(CactiStubs::callsTo('db_execute_prepared'), fn($call) => strpos($call['sql'], 'DELETE FROM processes') !== false));

		// Then the upgrade task row it registered is the one removed, and no named lock is used
		expect($held)->toBeTrue()
			->and(CactiStubs::callsTo('db_fetch_cell'))->toBe([])
			->and(end($removed)['params'])->toBe([17, 'thold', 'upgrade', 0]);
	});
});

describe('Feature: a page load that finds the plugin out of date upgrades it once', function () {
	test('a request that does not get the upgrade lock, or finds the upgrade done, leaves it alone', function ($lock, array $versions, array $expected) {
		// Given a plugin page and a recorded version older than the code
		CactiStubs::willAlwaysReturn('get_current_page', 'thold.php');
		CactiStubs::willReturnFor('db_fetch_cell', 'FROM plugin_config', function () use (&$versions) {
			return array_shift($versions);
		});
		CactiStubs::willReturnFor('db_fetch_cell', 'GET_LOCK', $lock);

		// When the upgrade check runs
		$result = plugin_thold_upgrade();

		// Then nothing is reinstalled, and a lock that was taken is released
		$asked = array_map(fn($call) => preg_match('/(GET_LOCK|RELEASE_LOCK|plugin_config)/', $call['sql'], $m) ? $m[1] : '', CactiStubs::callsTo('db_fetch_cell'));

		expect($result)->toBeTrue()
			->and($asked)->toBe($expected)
			->and(CactiStubs::callsTo('api_plugin_register_hook'))->toBe([]);
	})->with([
		'another request holds the lock'        => [0, ['1.6'], ['plugin_config', 'GET_LOCK']],
		'the upgrade finished meanwhile'        => [1, ['1.6', plugin_thold_version()['version']], ['plugin_config', 'GET_LOCK', 'plugin_config', 'RELEASE_LOCK']],
	]);

	test('a request that gets the lock while the upgrade is still due runs it and releases the lock', function () {
		// Given a plugin page, an out of date recorded version and a lock that is granted
		// The Cacti version is 1.0 so the reinstall stops at once; the manifest is unreadable so the file prune only logs
		global $config;

		$saved = [$config['base_path'], $config['cacti_version']];
		$root  = sys_get_temp_dir() . '/thold-upgrade-' . bin2hex(random_bytes(4));

		mkdir($root . '/plugins/thold', 0777, true);
		file_put_contents($root . '/plugins/thold/manifest.json', '{not json');
		copy($config['base_path'] . '/plugins/thold/INFO', $root . '/plugins/thold/INFO');

		$config['base_path']     = $root;
		$config['cacti_version'] = '1.0';

		CactiStubs::willAlwaysReturn('get_current_page', 'thold.php');
		CactiStubs::willReturnFor('db_fetch_cell', 'FROM plugin_config', '1.6');
		CactiStubs::willReturnFor('db_fetch_cell', 'GET_LOCK', 1);

		try {
			// When the upgrade check runs
			$result = plugin_thold_upgrade();
		} finally {
			[$config['base_path'], $config['cacti_version']] = $saved;

			unlink($root . '/plugins/thold/manifest.json');
			unlink($root . '/plugins/thold/INFO');
			rmdir($root . '/plugins/thold');
			rmdir($root . '/plugins');
			rmdir($root);
		}

		$asked  = array_map(fn($call) => preg_match('/(GET_LOCK|RELEASE_LOCK|plugin_config)/', $call['sql'], $m) ? $m[1] : '', CactiStubs::callsTo('db_fetch_cell'));
		$pruned = array_filter(CactiStubs::callsTo('cacti_log'), fn($call) => strpos((string) $call['params'][0], 'manifest.json could not be parsed') !== false);

		// Then the upgrade ran between taking the lock and releasing it
		expect($result)->toBeTrue()
			->and($asked)->toBe(['plugin_config', 'GET_LOCK', 'plugin_config', 'RELEASE_LOCK'])
			->and($pruned)->toHaveCount(1);
	});
});
