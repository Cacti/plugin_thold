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

/**
 * The Devices tab of a notification list: which devices it lists, and which
 * thresholds associating or removing a list on a device changes.
 */

function notify_list_devices_deviceWithOneHiddenThreshold() : void {
	CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'FROM thold_data AS td', [['id' => '11']]);
}

function notify_list_devices_thresholdStatements() : array {
	$statements = [];

	foreach (CactiStubs::callsTo('db_execute_prepared') as $call) {
		if (!str_contains($call['sql'], 'UPDATE host')) {
			$statements[] = [preg_replace('/\s+/', ' ', $call['sql']), $call['params']];
		}
	}

	return $statements;
}

beforeAll(function (): void {
	TestCase::loadPluginSource('includes/functions.php');
});

test('associating changes only the thresholds the user may view', function (): void {
	notify_list_devices_deviceWithOneHiddenThreshold();

	$this->assertTrue(thold_notify_list_set_device(3, 4, true, 2, 1, 1));

	$this->assertSame([
		['UPDATE thold_data SET notify_warning = ? WHERE id IN (?)', [3, 11]],
		["UPDATE thold_data SET notify_warning_extra = '' WHERE id IN (?)", [11]],
		['UPDATE thold_data SET notify_alert = ? WHERE id IN (?)', [3, 11]],
		["UPDATE thold_data SET notify_extra = '' WHERE id IN (?)", [11]],
		['DELETE FROM plugin_thold_threshold_contact WHERE thold_id IN (?)', [11]],
	], notify_list_devices_thresholdStatements());

	$lookup = CactiStubs::callsTo('db_fetch_assoc_prepared')[0];
	$this->assertStringContainsString('WHERE td.host_id = ? AND (tt.notify_templated = "" OR tt.notify_templated IS NULL)', preg_replace('/\s+/', ' ', $lookup['sql']));
	$this->assertSame([4], $lookup['params']);

	$hosts = array_column(CactiStubs::callsTo('db_execute_prepared'), 'params');
	$this->assertSame([3, 4], $hosts[0], 'The device itself is set to the list.');
	$this->assertSame([2, 4], $hosts[1], 'The device keeps the requested global/list election.');
});

test('setting the list only leaves the other settings', function (): void {
	notify_list_devices_deviceWithOneHiddenThreshold();

	$this->assertTrue(thold_notify_list_set_device(3, 4, true, 2, 2, 2));

	$this->assertSame([
		['UPDATE thold_data SET notify_warning = ? WHERE id IN (?)', [3, 11]],
		['UPDATE thold_data SET notify_alert = ? WHERE id IN (?)', [3, 11]],
	], notify_list_devices_thresholdStatements());
});

test('removing clears only the thresholds the user may view', function (): void {
	notify_list_devices_deviceWithOneHiddenThreshold();

	$this->assertTrue(thold_notify_list_set_device(3, 4, false, 0, 1, 1));

	$this->assertSame([
		['UPDATE thold_data SET notify_warning = 0 WHERE id IN (?) AND notify_warning = ?', [11, 3]],
		['UPDATE thold_data SET notify_alert = 0 WHERE id IN (?) AND notify_alert = ?', [11, 3]],
	], notify_list_devices_thresholdStatements());
	$this->assertSame([0, 4], CactiStubs::callsTo('db_execute_prepared')[0]['params']);
});

test('adevice with no viewable thresholds changes only its own settings', function (): void {
	CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'FROM thold_data AS td', []);
	CactiStubs::willReturn('db_execute_prepared', false);

	$this->assertFalse(thold_notify_list_set_device(3, 4, true, 2, 1, 1));
	$this->assertSame([], notify_list_devices_thresholdStatements());
	$this->assertCount(2, CactiStubs::callsTo('db_execute_prepared'));
});

test('the tab lists only devices the user may view', function (): void {
	CactiStubs::willReturn('get_allowed_devices', [
		['id' => 4, 'site_id' => 1, 'description' => 'core-1'],
		['id' => 5, 'site_id' => 0, 'description' => 'edge-2'],
	]);
	CactiStubs::willReturn('db_fetch_assoc', [['id' => 1, 'name' => 'HQ']]);

	$total = -1;
	$hosts = thold_notify_list_devices([
		'rfilter'          => 'core',
		'site_id'          => '1',
		'host_template_id' => '7',
		'associated'       => 'true',
	], 3, '`site_name` DESC', 30, 2, $total);

	$call = CactiStubs::callsTo('get_allowed_devices')[0];

	$this->assertSame('(h.hostname ' . thold_rlike_clause('core') . ' OR h.description ' . thold_rlike_clause('core') . ') AND h.site_id = 1 AND h.host_template_id = 7 AND (h.thold_send_email > 1 AND h.thold_host_email = 3)', $call['sql']);
	$this->assertSame(['(SELECT s.name FROM sites AS s WHERE s.id = h1.site_id) DESC', '30,30'], $call['params']);
	$this->assertSame(2, $total);
	$this->assertSame(['HQ', ''], array_column($hosts, 'site_name'));
});

test('an unfiltered tab passes no filter', function (): void {
	$total = -1;
	$hosts = thold_notify_list_devices([
		'rfilter'          => '',
		'site_id'          => '-1',
		'host_template_id' => '-1',
		'associated'       => 'false',
	], 3, '`description` ASC', 30, 1, $total);

	$call = CactiStubs::callsTo('get_allowed_devices')[0];

	$this->assertSame('', $call['sql']);
	$this->assertSame(['`description` ASC', '0,30'], $call['params']);
	$this->assertSame([], $hosts);
	$this->assertSame(0, $total);
});
