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
 * Pins the change-log lines plugin_thold_log_changes() writes for threshold
 * changes and for edited thresholds and templates, including how the alert
 * and warning recipients are assembled from contacts, extra addresses and
 * notification lists.
 */

require_once dirname(__DIR__, 2) . '/includes/functions.php';

if (!defined('POLLER_VERBOSITY_NONE')) {
	define('POLLER_VERBOSITY_NONE', 1);
}

/**
 * Run plugin_thold_log_changes() and return the line it wrote to the Cacti log.
 *
 * @param int    $id      Threshold or template id.
 * @param string $changed Change type.
 * @param array  $message Change context.
 *
 * @return string The message part of the log line, or '' when nothing was written.
 */
function thold_log_changes_line($id, $changed, $message = []) {
	global $config;

	$logfile = tempnam(sys_get_temp_dir(), 'thold-log');

	CactiStubs::$configOptions['thold_log_changes'] = 'on';
	CactiStubs::$configOptions['log_destination']   = 1;
	CactiStubs::$configOptions['log_verbosity']     = 3;
	CactiStubs::$configOptions['path_cactilog']     = $logfile;

	// The log line is only written to the file when the caller is not a web request
	$saved  = $config;
	$config = array_merge($config ?? [], ['is_web' => false]);

	try {
		plugin_thold_log_changes($id, $changed, $message);
	} finally {
		$config = $saved;
	}

	$line = trim((string) file_get_contents($logfile));
	unlink($logfile);

	return $line === '' ? '' : substr($line, strpos($line, 'THOLD: ') + 7);
}

/**
 * Answer the lookups made while describing threshold 5.
 *
 * @param array $thold Columns merged over the threshold row.
 *
 * @return void
 */
function thold_log_changes_threshold(array $thold = []) {
	CactiStubs::willReturnFor('db_fetch_row_prepared', 'FROM thold_data', $thold + [
		'data_template_id' => 3,
		'data_source_name' => 'traffic_in',
	]);
	CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT name', 'Interface Traffic');
}

beforeEach(function () {
	CactiStubs::reset();
});

it('describes a threshold change with its data template and data source', function ($changed, $verb) {
	thold_log_changes_threshold();

	expect(thold_log_changes_line(5, $changed))->toBe("Threshold $verb by User[poller] TH[5] DataTemplate[Interface Traffic] DataSource[traffic_in]");

	expect(CactiStubs::callsTo('db_fetch_row_prepared')[0]['params'])->toBe([5]);
	expect(CactiStubs::callsTo('db_fetch_cell_prepared')[0]['params'])->toBe([3]);
})->with([
	['acknowledge_threshold', 'Acknowledged'],
	['suspend_acknowledge_threshold', 'Acknowledgment Suspended'],
	['resume_acknowledge_threshold', 'Acknowledgment Resumed'],
	['enabled_threshold', 'Enabled'],
	['disabled_threshold', 'Disabled'],
	['reapply_name', 'Reapply Suggested Name'],
	['auto_created', 'Auto-created'],
	['created', 'Created'],
	['deleted', 'Deleted'],
]);

it('adds the deletion note when one is given', function () {
	thold_log_changes_threshold();

	expect(thold_log_changes_line(5, 'deleted', ['first', 'second']))
		->toBe('Threshold Deleted by User[poller] TH[5] DataTemplate[Interface Traffic] DataSource[traffic_in] Note[first, second]');
});

it('writes nothing when change logging is off', function () {
	thold_log_changes_threshold();

	plugin_thold_log_changes(5, 'created');

	expect(CactiStubs::callsTo('db_fetch_row_prepared'))->toBe([]);
});

it('lists contacts, extra addresses and notification lists for a modified threshold', function () {
	thold_log_changes_threshold([
		'thold_type'           => 0,
		'thold_enabled'        => 'on',
		'thold_per_enabled'    => 'on',
		'local_data_id'        => 9,
		'notify_extra'         => 'extra@example.org',
		'notify_alert'         => 7,
		'notify_warning_extra' => 'warn@example.org',
		'notify_warning'       => 8,
	]);
	CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'plugin_thold_threshold_contact', [['data' => 'a@example.org'], ['data' => 'b@example.org']]);
	CactiStubs::willReturnFor('db_fetch_cell_prepared', 'plugin_notification_lists', function ($sql) {
		return 'list@example.org';
	});

	$line = thold_log_changes_line(5, 'modified', [
		'id'                         => 5,
		'template_enabled'           => '',
		'thold_type'                 => 0,
		'thold_hi'                   => 90,
		'thold_low'                  => 10,
		'thold_fail_trigger'         => '',
		'thold_warning_hi'           => 80,
		'thold_warning_low'          => 20,
		'thold_warning_fail_trigger' => '',
		'cdef'                       => 0,
		'repeat_alert'               => '',
	]);

	expect($line)->toBe('Threshold Modified by User[poller] TH[5] DataTemplate[Interface Traffic] DataSource[traffic_in] Type Type[High / Low] Enabled: on High[90] Low[10] Trigger[] WarnHigh[80] WarnLow[20] WarnTrigger[] CDEF[0] ReAlert[] AlertEmails[a@example.org,b@example.org,extra@example.org,list@example.org] WarnEmails[warn@example.org,list@example.org]');
});

it('uses only the notification lists for a template when legacy notifications are disabled', function () {
	CactiStubs::$configOptions['thold_disable_legacy'] = 'on';
	CactiStubs::willReturnFor('db_fetch_row_prepared', 'FROM thold_template', [
		'data_template_id'     => 3,
		'data_template_name'   => 'Interface Traffic',
		'data_source_name'     => 'traffic_in',
		'thold_type'           => 9,
		'thold_enabled'        => '',
		'notify_extra'         => 'extra@example.org',
		'notify_alert'         => 7,
		'notify_warning_extra' => 'warn@example.org',
		'notify_warning'       => 8,
	]);
	CactiStubs::willReturnFor('db_fetch_cell_prepared', 'plugin_notification_lists', function ($sql) {
		return 'list@example.org';
	});

	$line = thold_log_changes_line(6, 'modified_template', [
		'id'           => 0,
		'thold_type'   => 9,
		'repeat_alert' => '',
	]);

	expect($line)->toBe('Template Created by User[poller] TT[6] DataTemplate[Interface Traffic] DataSource[traffic_in] Enabled: off CDEF[] ReAlert[] AlertEmails[list@example.org] WarnEmails[list@example.org]');
	expect(CactiStubs::callsTo('db_fetch_assoc_prepared')[0]['params'])->toBe([6]);
});

it('falls back to the extra address when a template has no contacts or lists', function () {
	CactiStubs::willReturnFor('db_fetch_row_prepared', 'FROM thold_template', [
		'data_template_id'     => 3,
		'data_template_name'   => 'Interface Traffic',
		'data_source_name'     => 'traffic_in',
		'thold_type'           => 9,
		'thold_enabled'        => 'on',
		'notify_extra'         => 'extra@example.org',
		'notify_alert'         => '',
		'notify_warning_extra' => '',
		'notify_warning'       => '',
	]);

	$line = thold_log_changes_line(6, 'modified_template', [
		'id'           => 6,
		'thold_type'   => 9,
		'repeat_alert' => '',
	]);

	expect($line)->toBe('Template Modified by User[poller] TT[6] DataTemplate[Interface Traffic] DataSource[traffic_in] Enabled: on CDEF[] ReAlert[] AlertEmails[extra@example.org] WarnEmails[]');
});

it('adds no note to a change other than a deletion', function ($changed) {
	thold_log_changes_threshold();

	expect(thold_log_changes_line(5, $changed, ['first', 'second']))->not->toContain('Note[');
})->with(['acknowledge_threshold', 'enabled_threshold', 'disabled_threshold', 'reapply_name', 'auto_created', 'created']);

it('adds no note to a deletion without a message', function () {
	thold_log_changes_threshold();

	expect(thold_log_changes_line(5, 'deleted'))->not->toContain('Note[');
});

it('lists the contacts of a template', function () {
	CactiStubs::willReturnFor('db_fetch_row_prepared', 'FROM thold_template', [
		'data_template_id'     => 3,
		'data_template_name'   => 'Interface Traffic',
		'data_source_name'     => 'traffic_in',
		'thold_type'           => 9,
		'thold_enabled'        => 'on',
		'notify_extra'         => 'extra@example.org',
		'notify_alert'         => '',
		'notify_warning_extra' => '',
		'notify_warning'       => '',
	]);
	CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'plugin_thold_template_contact', [['data' => 'a@example.org'], ['data' => 'b@example.org']]);

	$line = thold_log_changes_line(6, 'modified_template', [
		'id'           => 6,
		'thold_type'   => 9,
		'repeat_alert' => '',
	]);

	expect($line)->toContain('AlertEmails[a@example.org,b@example.org,extra@example.org] WarnEmails[]');
});

it('reads the warning recipients from the warning notification list', function () {
	CactiStubs::$configOptions['thold_disable_legacy'] = 'on';
	CactiStubs::willReturnFor('db_fetch_row_prepared', 'FROM thold_template', [
		'data_template_id'     => 3,
		'data_template_name'   => 'Interface Traffic',
		'data_source_name'     => 'traffic_in',
		'thold_type'           => 9,
		'thold_enabled'        => '',
		'notify_extra'         => '',
		'notify_alert'         => 7,
		'notify_warning_extra' => '',
		'notify_warning'       => 8,
	]);
	CactiStubs::willReturnFor('db_fetch_cell_prepared', 'plugin_notification_lists', 'list@example.org');

	thold_log_changes_line(6, 'modified_template', ['id' => 6, 'thold_type' => 9, 'repeat_alert' => '']);

	$lists = [];

	foreach (CactiStubs::callsTo('db_fetch_cell_prepared') as $call) {
		if (strpos($call['sql'], 'FROM plugin_notification_lists') !== false) {
			$lists[] = $call['params'];
		}
	}

	expect($lists)->toBe([[7], [8]]);
});
