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

/**
 * The Devices tab of a notification list: which devices it lists, and which
 * thresholds associating or removing a list on a device changes.
 */

function thold_test_notify_list_devices_deviceWithOneHiddenThreshold(): void {
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'FROM thold_data AS td', [['id' => '11']]);

}

function thold_test_notify_list_devices_thresholdStatements(): array {
		$statements = [];
	
		foreach (CactiStubs::callsTo('db_execute_prepared') as $call) {
			if (!str_contains($call['sql'], 'UPDATE host')) {
				$statements[] = [preg_replace('/\s+/', ' ', $call['sql']), $call['params']];
			}
		}
	
		return $statements;

}

beforeAll(function () {
		thold_load_source('includes/functions.php');
	
});

it('associating changes only the thresholds the user may view', function () {
		thold_test_notify_list_devices_deviceWithOneHiddenThreshold();

		expect(thold_notify_list_set_device(3, 4, true, 2, 1, 1))->toBeTrue();

		expect(thold_test_notify_list_devices_thresholdStatements())->toBe([
			['UPDATE thold_data SET notify_warning = ? WHERE id IN (?)', [3, 11]],
			["UPDATE thold_data SET notify_warning_extra = '' WHERE id IN (?)", [11]],
			['UPDATE thold_data SET notify_alert = ? WHERE id IN (?)', [3, 11]],
			["UPDATE thold_data SET notify_extra = '' WHERE id IN (?)", [11]],
			['DELETE FROM plugin_thold_threshold_contact WHERE thold_id IN (?)', [11]],
		]);

		$lookup = CactiStubs::callsTo('db_fetch_assoc_prepared')[0];
		expect(preg_replace('/\s+/', ' ', $lookup['sql']))->toContain('WHERE (td.host_id = ? AND (tt.notify_templated = "" OR tt.notify_templated IS NULL))');
		expect($lookup['params'])->toBe([4]);

		$hosts = array_column(CactiStubs::callsTo('db_execute_prepared'), 'params');
		expect($hosts[0])->toBe([3, 4]);
		expect($hosts[1])->toBe([2, 4]);
	
});

it('setting the list only leaves the other settings', function () {
		thold_test_notify_list_devices_deviceWithOneHiddenThreshold();

		expect(thold_notify_list_set_device(3, 4, true, 2, 2, 2))->toBeTrue();

		expect(thold_test_notify_list_devices_thresholdStatements())->toBe([
			['UPDATE thold_data SET notify_warning = ? WHERE id IN (?)', [3, 11]],
			['UPDATE thold_data SET notify_alert = ? WHERE id IN (?)', [3, 11]],
		]);
	
});

it('removing clears only the thresholds the user may view', function () {
		thold_test_notify_list_devices_deviceWithOneHiddenThreshold();

		expect(thold_notify_list_set_device(3, 4, false, 0, 1, 1))->toBeTrue();

		expect(thold_test_notify_list_devices_thresholdStatements())->toBe([
			['UPDATE thold_data SET notify_warning = 0 WHERE id IN (?) AND notify_warning = ?', [11, 3]],
			['UPDATE thold_data SET notify_alert = 0 WHERE id IN (?) AND notify_alert = ?', [11, 3]],
		]);
		expect(CactiStubs::callsTo('db_execute_prepared')[0]['params'])->toBe([0, 4]);
	
});

it('a device with no viewable thresholds changes only its own settings', function () {
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'FROM thold_data AS td', []);
		CactiStubs::willReturn('db_execute_prepared', false);

		expect(thold_notify_list_set_device(3, 4, true, 2, 1, 1))->toBeFalse();
		expect(thold_test_notify_list_devices_thresholdStatements())->toBe([]);
		expect(CactiStubs::callsTo('db_execute_prepared'))->toHaveCount(2);
	
});

it('the tab lists only devices the user may view', function () {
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

		expect($call['sql'])->toBe('(h.hostname ' . thold_rlike_clause('core') . ' OR h.description ' . thold_rlike_clause('core') . ') AND h.site_id = 1 AND h.host_template_id = 7 AND (h.thold_send_email > 1 AND h.thold_host_email = 3)');
		expect($call['params'])->toBe(['(SELECT s.name FROM sites AS s WHERE s.id = h1.site_id) DESC', '30,30']);
		expect($total)->toBe(2);
		expect(array_column($hosts, 'site_name'))->toBe(['HQ', '']);
	
});

it('an unfiltered tab passes no filter', function () {
		$total = -1;
		$hosts = thold_notify_list_devices([
			'rfilter'          => '',
			'site_id'          => '-1',
			'host_template_id' => '-1',
			'associated'       => 'false',
		], 3, '`description` ASC', 30, 1, $total);

		$call = CactiStubs::callsTo('get_allowed_devices')[0];

		expect($call['sql'])->toBe('');
		expect($call['params'])->toBe(['`description` ASC', '0,30']);
		expect($hosts)->toBe([]);
		expect($total)->toBe(0);
	
});
