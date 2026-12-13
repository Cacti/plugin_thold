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
final class NotifyListDevicesTest extends TestCase {
	/**
	 * @return void
	 */
	public static function setUpBeforeClass(): void {
		self::loadPluginSource('includes/functions.php');
	}

	/**
	 * Device 4 carries thresholds 11 and 12; the permission-filtered lookup
	 * returns only 11, the one the user may view.
	 *
	 * @return void
	 */
	private function deviceWithOneHiddenThreshold(): void {
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'FROM thold_data AS td', [['id' => '11']]);
	}

	/**
	 * The threshold statements the last call ran, with their parameters.
	 *
	 * @return array<int, array{0: string, 1: array<int|string, mixed>}>
	 */
	private function thresholdStatements(): array {
		$statements = [];

		foreach (CactiStubs::callsTo('db_execute_prepared') as $call) {
			if (!str_contains($call['sql'], 'UPDATE host')) {
				$statements[] = [preg_replace('/\s+/', ' ', $call['sql']), $call['params']];
			}
		}

		return $statements;
	}

	/**
	 * Associating a list sets it, clears the extra addresses and removes the
	 * legacy contacts only on the thresholds the user may view.
	 *
	 * @return void
	 */
	public function testAssociatingChangesOnlyTheThresholdsTheUserMayView(): void {
		$this->deviceWithOneHiddenThreshold();

		$this->assertTrue(thold_notify_list_set_device(3, 4, true, 2, 1, 1));

		$this->assertSame([
			['UPDATE thold_data SET notify_warning = ? WHERE id IN (?)', [3, 11]],
			["UPDATE thold_data SET notify_warning_extra = '' WHERE id IN (?)", [11]],
			['UPDATE thold_data SET notify_alert = ? WHERE id IN (?)', [3, 11]],
			["UPDATE thold_data SET notify_extra = '' WHERE id IN (?)", [11]],
			['DELETE FROM plugin_thold_threshold_contact WHERE thold_id IN (?)', [11]],
		], $this->thresholdStatements());

		$lookup = CactiStubs::callsTo('db_fetch_assoc_prepared')[0];
		$this->assertStringContainsString('WHERE td.host_id = ? AND (tt.notify_templated = "" OR tt.notify_templated IS NULL)', preg_replace('/\s+/', ' ', $lookup['sql']));
		$this->assertSame([4], $lookup['params']);

		$hosts = array_column(CactiStubs::callsTo('db_execute_prepared'), 'params');
		$this->assertSame([3, 4], $hosts[0], 'The device itself is set to the list.');
		$this->assertSame([2, 4], $hosts[1], 'The device keeps the requested global/list election.');
	}

	/**
	 * With action 2 the list is set without clearing anything else.
	 *
	 * @return void
	 */
	public function testSettingTheListOnlyLeavesTheOtherSettings(): void {
		$this->deviceWithOneHiddenThreshold();

		$this->assertTrue(thold_notify_list_set_device(3, 4, true, 2, 2, 2));

		$this->assertSame([
			['UPDATE thold_data SET notify_warning = ? WHERE id IN (?)', [3, 11]],
			['UPDATE thold_data SET notify_alert = ? WHERE id IN (?)', [3, 11]],
		], $this->thresholdStatements());
	}

	/**
	 * Removing a list clears it only from viewable thresholds that use it.
	 *
	 * @return void
	 */
	public function testRemovingClearsOnlyTheThresholdsTheUserMayView(): void {
		$this->deviceWithOneHiddenThreshold();

		$this->assertTrue(thold_notify_list_set_device(3, 4, false, 0, 1, 1));

		$this->assertSame([
			['UPDATE thold_data SET notify_warning = 0 WHERE id IN (?) AND notify_warning = ?', [11, 3]],
			['UPDATE thold_data SET notify_alert = 0 WHERE id IN (?) AND notify_alert = ?', [11, 3]],
		], $this->thresholdStatements());
		$this->assertSame([0, 4], CactiStubs::callsTo('db_execute_prepared')[0]['params']);
	}

	/**
	 * A device with no viewable thresholds has only its own settings changed,
	 * and a failed statement is reported.
	 *
	 * @return void
	 */
	public function testADeviceWithNoViewableThresholdsChangesOnlyItsOwnSettings(): void {
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'FROM thold_data AS td', []);
		CactiStubs::willReturn('db_execute_prepared', false);

		$this->assertFalse(thold_notify_list_set_device(3, 4, true, 2, 1, 1));
		$this->assertSame([], $this->thresholdStatements());
		$this->assertCount(2, CactiStubs::callsTo('db_execute_prepared'));
	}

	/**
	 * The tab lists devices through get_allowed_devices(), with its filter,
	 * order and page, and adds each device's site name.
	 *
	 * @return void
	 */
	public function testTheTabListsOnlyDevicesTheUserMayView(): void {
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
	}

	/**
	 * With every filter at "all" the tab asks for every permitted device, and
	 * an empty page returns no rows.
	 *
	 * @return void
	 */
	public function testAnUnfilteredTabPassesNoFilter(): void {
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
	}
}
