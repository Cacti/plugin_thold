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
 * Feature: the housekeeping the plugin does around its data.
 *
 * Acknowledgments and recipients are written to the change log in a fixed
 * form, an imported template is checked against the columns of this install,
 * the device list for a new threshold is narrowed to devices that can still
 * take one, the SNMP agent learns the plugin's MIB, and the plugin cleans up
 * after itself and reports its own resource use.
 */

uses(TestCase::class);

thold_test_load(dirname(__DIR__, 2) . '/includes/functions.php');
thold_test_load(dirname(__DIR__, 2) . '/setup.php');

// Cacti's SNMP agent MIB cache, recorded so the install and uninstall can be read back.
// The class stays declared for the rest of the process, so once this file is loaded
// plugin_thold_install() and plugin_thold_uninstall() take their MIB cache branch in
// every later test as well; nothing else asserts on that branch today.
if (!class_exists('MibCache', false)) {
	class MibCache {
		public function __construct($mib) {
			CactiStubs::record('MibCache', $mib);
		}

		public function install($file, $force = false) {
			CactiStubs::record('MibCache::install', (string) $file, [$force]);
		}

		public function uninstall() {
			CactiStubs::record('MibCache::uninstall');
		}
	}
}

afterEach(function () {
	unset($GLOBALS['thold_start_rusage']);
	$GLOBALS['bdd_house_dirs'] = $GLOBALS['bdd_house_dirs'] ?? [];

	foreach ($GLOBALS['bdd_house_dirs'] as $dir) {
		if (is_dir($dir)) {
			thold_rmtree($dir);
		}
	}

	$GLOBALS['bdd_house_dirs'] = [];
});

/**
 * Program the threshold row ack_logging() and the change log read.
 *
 * @param array<string, mixed> $overrides
 *
 * @return void
 */
function bdd_house_threshold(array $overrides = []) {
	CactiStubs::willReturnFor('db_fetch_row_prepared', 'FROM thold_data', $overrides + [
		'name_cache'      => 'CPU utilisation',
		'host_id'         => 2,
		'thold_hi'        => '90',
		'thold_low'       => '',
		'syslog_enabled'  => '',
		'syslog_facility' => 1,
		'syslog_priority' => 5,
		'lastread'        => '95',
		'local_graph_id'  => 7,
		'data_template_id' => 11,
		'data_source_name' => 'cpu_busy',
	]);
}

/**
 * A scratch directory removed after the scenario.
 *
 * @return string
 */
function bdd_house_tmpdir() {
	$dir = sys_get_temp_dir() . '/bdd-house-' . getmypid() . '-' . count($GLOBALS['bdd_house_dirs'] ?? []);

	mkdir($dir, 0777, true);

	$GLOBALS['bdd_house_dirs'][] = $dir;

	return $dir;
}

describe('Feature: an acknowledgment is recorded in the threshold log and the Cacti log', function () {
	test('the acknowledgment becomes a log entry for the threshold carrying the operator comment', function () {
		// Given a threshold on device 2 reading 95 and an operator comment
		bdd_house_threshold();

		// When the acknowledgment is logged
		ack_logging(5, 'replacing the fan');

		// Then one log row of type 99 names the threshold, device, graph and reading, and quotes the comment
		$rows = CactiStubs::callsTo('sql_save');

		expect($rows)->toHaveCount(1)
			->and($rows[0]['sql'])->toBe('plugin_thold_log')
			->and($rows[0]['params']['type'])->toBe(99)
			->and($rows[0]['params']['status'])->toBe(99)
			->and($rows[0]['params']['threshold_id'])->toBe(5)
			->and($rows[0]['params']['host_id'])->toBe(2)
			->and($rows[0]['params']['local_graph_id'])->toBe(7)
			->and($rows[0]['params']['current'])->toBe('95')
			->and($rows[0]['params']['description'])->toBe('Threshold Name CPU utilisation has been acknowledged. Additional Comments: "replacing the fan"');
	});

	test('the acknowledgment is also written to the Cacti log and the log change time moves', function () {
		// Given a threshold that is acknowledged without a comment
		bdd_house_threshold();

		// When the acknowledgment is logged
		ack_logging(5);

		// Then the Cacti log has a line for it and the log views know something changed
		expect(CactiStubs::$log)->toContain('Threshold TH[5] has been acknowledged. Additional Comments: ')
			->and(CactiStubs::$configOptions['time_last_change_thold_log'])->toBeGreaterThan(0)
			->and(CactiStubs::$configOptions['time_last_change_thold'])->toBeGreaterThan(0);
	});
});

describe('Feature: the change log says which threshold changed and who is told', function () {
	test('the description names the data template and data source after the prefix', function () {
		// Given threshold 5 on data template 11, data source cpu_busy
		bdd_house_threshold();
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'FROM data_template', 'Host CPU');

		// When its change description is built
		$desc = plugin_thold_log_threshold_desc(5, 'Threshold Created by User[1] TH[5]');

		// Then the prefix is followed by the data template and the data source
		expect($desc)->toBe('Threshold Created by User[1] TH[5] DataTemplate[Host CPU] DataSource[cpu_busy]');
	});

	test('alert and warning recipients combine contacts, extra addresses and the notification list', function () {
		// Given two legacy contacts, an extra address and a notification list on the alert, and an extra address and list on the warning
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'FROM plugin_notification_lists', 'list@example.org');
		$thold = ['notify_extra' => 'extra@example.org', 'notify_alert' => 7001, 'notify_warning_extra' => 'warn@example.org', 'notify_warning' => 7002];
		$rows  = [['data' => 'a@example.org'], ['data' => 'b@example.org']];

		// When the recipients are listed for the change log
		[$alert, $warning] = plugin_thold_log_notify_emails($thold, $rows);

		// Then the alert recipients run contacts, extra, list and the warning ones run extra, list
		expect($alert)->toBe('a@example.org,b@example.org,extra@example.org,list@example.org')
			->and($warning)->toBe('warn@example.org,list@example.org');

		// And with no contacts the extra addresses and the list are still named
		[$alert_without_contacts] = plugin_thold_log_notify_emails($thold, []);

		expect($alert_without_contacts)->toBe('extra@example.org,list@example.org');
	});

	test('with legacy notifications disabled only the notification lists are named', function () {
		// Given legacy alerting is switched off and the threshold still carries contacts and extra addresses
		CactiStubs::$configOptions['thold_disable_legacy'] = 'on';
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'FROM plugin_notification_lists', 'list@example.org');
		$thold = ['notify_extra' => 'extra@example.org', 'notify_alert' => 7001, 'notify_warning_extra' => 'warn@example.org', 'notify_warning' => 0];

		// When the recipients are listed for the change log
		[$alert, $warning] = plugin_thold_log_notify_emails($thold, [['data' => 'a@example.org']]);

		// Then the list is named and neither the contacts nor the extra addresses are
		expect($alert)->toBe('list@example.org')
			->and($warning)->toBe('');
	});
});

describe('Feature: an imported threshold template is checked against this install', function () {
	test('a template with a column this install does not have is refused and the column is logged', function () {
		// Given a template whose second column is not one of the template table's columns
		CactiStubs::willReturn('db_column_exists', true);
		CactiStubs::willReturn('db_column_exists', false);

		// When the template is validated
		$valid = validate_template_import_columns(['name' => 'CPU', 'invented_column' => 1, 'data_source_name' => 'cpu']);

		// Then it is refused at the first bad column, which the Cacti log names
		expect($valid)->toBeFalse()
			->and(array_column(CactiStubs::callsTo('db_column_exists'), 'sql'))->toBe(['thold_template', 'thold_template'])
			->and(CactiStubs::$log)->toBe(["Template column 'invented_column' is not valid for a threshold template."]);
	});

	test('a template whose columns all exist is accepted and an empty one is not', function () {
		// Given every column exists
		CactiStubs::willAlwaysReturn('db_column_exists', true);

		// When a template and an empty template are validated
		$full  = validate_template_import_columns(['name' => 'CPU', 'data_source_name' => 'cpu']);
		$empty = validate_template_import_columns([]);

		// Then the first is accepted and the second is refused
		expect($full)->toBeTrue()
			->and($empty)->toBeFalse();
	});
});

describe('Feature: the device list for a new threshold only offers devices that can take one', function () {
	test('devices are limited to those that still lack, or may repeat, a graph the template applies to', function () {
		// Given template 3 applies to graph template 5 and devices 1 and 4 can still take it
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'FROM graph_templates AS gt', [['id' => 5]]);
		CactiStubs::willReturnFor('db_fetch_assoc', 'SELECT DISTINCT rs.id', [['id' => 1], ['id' => 4]]);

		// When the device filter for the template is built
		$filter = thold_template_avail_devices(3);

		// Then it lists those devices and the graph templates were looked up for that template alone
		expect($filter)->toBe('h.id IN (1, 4)')
			->and(CactiStubs::callsTo('db_fetch_assoc_prepared')[0]['params'])->toBe([3])
			->and(CactiStubs::callsTo('db_fetch_assoc')[0]['sql'])->toContain('gti IN(5)');
	});

	test('no device qualifies when no graph template applies, and every template is considered without an id', function () {
		// Given no graph template is used by any threshold template
		// When the filter is built for one template and for none
		$one  = thold_template_avail_devices(3);
		$none = thold_template_avail_devices();

		// Then both are empty, and without an id the lookup is not limited to a template
		expect($one)->toBe('')
			->and($none)->toBe('')
			->and(CactiStubs::callsTo('db_fetch_assoc_prepared'))->toHaveCount(1)
			->and(CactiStubs::callsTo('db_fetch_assoc'))->toHaveCount(1);
	});
});

describe('Feature: the SNMP agent learns the plugin\'s MIB', function () {
	test('installing registers the CACTI-THOLD-MIB definition file, forced, and uninstalling removes it', function () {
		// Given the SNMP agent's MIB cache is available
		// When the plugin installs its MIB and later removes it
		thold_snmpagent_cache_install();

		$install = CactiStubs::callsTo('MibCache::install');

		thold_snmpagent_cache_uninstall();

		// Then the MIB of that name is installed from the plugin's own file, then uninstalled
		$names = array_column(CactiStubs::callsTo('MibCache'), 'sql');

		expect($names)->toBe(['CACTI-THOLD-MIB', 'CACTI-THOLD-MIB'])
			->and($install)->toHaveCount(1)
			->and($install[0]['sql'])->toBe($GLOBALS['config']['base_path'] . '/plugins/thold/CACTI-THOLD-MIB')
			->and($install[0]['params'])->toBe([true])
			->and(CactiStubs::callsTo('MibCache::uninstall'))->toHaveCount(1);
	});
});

describe('Feature: the plugin cleans up after itself and reports its own use', function () {
	test('a directory tree is removed with everything in it and a linked directory is left alone', function () {
		// Given a tree with nested files and a symlink to a directory outside it that holds a file
		$outside = bdd_house_tmpdir();
		$tree    = bdd_house_tmpdir();

		file_put_contents($outside . '/keep.txt', 'keep');
		mkdir($tree . '/a/b', 0777, true);
		file_put_contents($tree . '/a/b/old.png', 'x');
		file_put_contents($tree . '/top.txt', 'x');
		symlink($outside, $tree . '/link');

		// When the tree is removed
		$result = thold_rmtree($tree);

		// Then it is gone, the removal says so, and the linked directory still has its file
		expect($result)->toBeTrue()
			->and(file_exists($tree))->toBeFalse()
			->and(file_get_contents($outside . '/keep.txt'))->toBe('keep');
	});

	test('the resource report says it needs a starting point until one is taken, then reports the elapsed time', function () {
		// Given no starting point was taken
		unset($GLOBALS['thold_start_rusage']);

		// When the report is printed
		ob_start();
		thold_display_rusage();
		$without = (string) ob_get_clean();

		// Then it says so
		expect($without)->toContain('ERROR: Can not display RUSAGE please call thold_initialize_rusage first');

		// And after a starting point it reports time, CPU, swaps and pages instead
		thold_initialize_rusage();

		ob_start();
		thold_display_rusage();
		$with = (string) ob_get_clean();

		expect($with)->toContain('Time:')->toContain('User:')->toContain('System:')->toContain('Swaps:')->toContain('Pages:')
			->and($with)->not->toContain('ERROR');
	});
});

describe('Feature: threshold references in the Cacti log become links', function () {
	test('each threshold id in a log line links to its edit page under its name, and an unknown id keeps its number', function () {
		// Given a log line naming thresholds 4 and 9, of which only 4 exists
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'FROM thold_data', [
			['id' => 4, 'name' => 'x', 'name_cache' => 'Router CPU', 'local_data_id' => 2],
		]);

		// When the log viewer replaces the reference
		$html = thold_clog_regex_threshold([' TH[4, 9]', ' TH[', '4, 9', ']']);

		// Then each id is its own link to the edit page, the known one under its name
		expect($html)->toBe(
			" TH[<a href='/cacti/plugins/thold/thold.php?action=edit&id=4'>Router CPU</a>]"
			. " TH[<a href='/cacti/plugins/thold/thold.php?action=edit&id=9'>9</a>]"
		);
	});
});

describe('Feature: a threshold reference in the log links once, under its escaped name', function () {
	test('a threshold name is escaped once in its log link', function () {
		// Given a threshold whose name holds an ampersand
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'FROM thold_data', [
			['id' => 4, 'name' => 'x', 'name_cache' => 'R&D <CPU>', 'local_data_id' => 2],
		]);

		// When the log viewer replaces the reference
		$html = thold_clog_regex_threshold([' TH[4]', ' TH[', '4', ']']);

		// Then the name reads as written
		expect($html)->toBe(" TH[<a href='/cacti/plugins/thold/thold.php?action=edit&id=4'>R&amp;D &lt;CPU&gt;</a>]");
	});

	test('a threshold without a cached name links under its data source name, escaped once', function () {
		// Given a threshold with no cached name, on a data source named with an ampersand
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'FROM thold_data', [
			['id' => 5, 'name' => '|data_source_description|', 'name_cache' => '', 'local_data_id' => 2],
		]);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'FROM data_template_data', 'R&D Traffic');

		// When the log viewer replaces the reference
		$html = thold_clog_regex_threshold([' TH[5]', ' TH[', '5', ']']);

		// Then the data source name reads as written
		expect($html)->toBe(" TH[<a href='/cacti/plugins/thold/thold.php?action=edit&id=5'>R&amp;D Traffic</a>]");
	});

	test('an empty item in the id list is skipped instead of reaching the query', function ($ids, $bound, $links) {
		// Given a log line whose id list has an empty item
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'FROM thold_data', []);

		// When the log viewer replaces the reference
		$html  = thold_clog_regex_threshold([' TH[' . $ids . ']', ' TH[', $ids, ']']);
		$calls = CactiStubs::callsTo('db_fetch_assoc_prepared');

		// Then only the ids are looked up, bound, and each links once
		expect($calls)->toHaveCount($bound === [] ? 0 : 1)
			->and($bound === [] ? [] : $calls[0]['params'])->toBe($bound)
			->and(substr_count($html, '<a '))->toBe($links);
	})->with([
		'a trailing comma' => ['1,', [1], 1],
		'only separators'  => [' , ', [], 0],
	]);
});

describe('Feature: messages the plugin raises reach the page one by one', function () {
	test('two messages raised in one request are both kept, each under its own id and at its own level', function () {
		// Given a page that raises a notice and then an error
		// When both are raised
		thold_raise_message('Saved the threshold', MESSAGE_LEVEL_INFO);
		thold_raise_message('The template is missing', MESSAGE_LEVEL_ERROR);

		// Then Cacti receives both, the second under the next id, so neither replaces the other
		$raised = CactiStubs::callsTo('raise_message');

		expect($raised)->toHaveCount(2)
			->and($raised[0]['sql'])->toMatch('/^thold_message_\\d+$/')
			->and((int) substr($raised[1]['sql'], strlen('thold_message_')))->toBe((int) substr($raised[0]['sql'], strlen('thold_message_')) + 1)
			->and($raised[0]['params'])->toBe(['Saved the threshold', MESSAGE_LEVEL_INFO])
			->and($raised[1]['params'])->toBe(['The template is missing', MESSAGE_LEVEL_ERROR]);
	});
});
