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
 * Warning and restoral notifications reach the right list with a body (#944).
 *
 * With alerts copied to the warning recipients, the message text was only
 * built inside the alert-recipient guard, so a threshold with no alert
 * recipients sent the warning list an empty body. A Time Based alert easing
 * to warning was logged as a warning re-alert, and its alert restoral was
 * routed to the warning list because the warning count includes alert breaches.
 */
final class WarningAndRestoralRoutingTest extends TestCase {
	/**
	 * @return void
	 */
	public static function setUpBeforeClass(): void {
		self::loadPluginSource('includes/functions.php');
		self::loadPluginSourceAlways('includes/arrays.php');
		self::loadPluginConstants();
	}

	/**
	 * Queue the mail so its body can be read, and give list 6 one address while
	 * the alert list stays empty.
	 *
	 * @return void
	 */
	private function onlyAWarningList() {
		CactiStubs::$configOptions['thold_notification_queue']                  = 'on';
		CactiStubs::$configOptions['thold_notify_alerts_to_warning_recipients'] = 'on';

		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT emails FROM plugin_notification_lists', 'warn@example.org');
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT bcc_emails FROM plugin_notification_lists', '');
	}

	/**
	 * The queued mail, decoded.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function queuedMail() {
		$mail = [];

		foreach (CactiStubs::callsTo('db_execute_prepared') as $call) {
			if (strpos($call['sql'], 'INSERT INTO notification_queue') !== false) {
				$mail[] = json_decode($call['params'][7], true);
			}
		}

		return $mail;
	}

	/**
	 * Descriptions of the rows thold_log() wrote.
	 *
	 * @return array<int, string>
	 */
	private function loggedDescriptions() {
		$descriptions = [];

		foreach (CactiStubs::callsTo('sql_save') as $call) {
			if ($call['sql'] === 'plugin_thold_log') {
				$descriptions[] = $call['params']['description'];
			}
		}

		return $descriptions;
	}

	/**
	 * A Time Based threshold with the alert and warning window counts the
	 * polls would have found in the log.
	 *
	 * @param array<string, mixed> $overrides
	 * @param int                  $alerts
	 * @param int                  $warnings
	 *
	 * @return ThresholdScenario
	 */
	private function timeBased(array $overrides, $alerts, $warnings) {
		$scenario = ThresholdScenario::threshold($overrides + [
			'thold_type'       => 2,
			'time_hi'          => 90,
			'time_low'         => 10,
			'time_warning_hi'  => 80,
			'time_warning_low' => 20,
		]);

		// The alert window is counted first, then the warning window.
		$counts = [$alerts, $warnings];

		array_unshift(CactiStubs::$matchedReturns['db_fetch_cell_prepared'], ['SELECT COUNT(id)', function () use (&$counts) {
			return count($counts) ? array_shift($counts) : 0;
		}]);

		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT time FROM plugin_thold_log', false);

		return $scenario;
	}

	/**
	 * @return void
	 */
	public function testHiLowAlertGivesWarningRecipientsTheAlertText(): void {
		$this->onlyAWarningList();

		ThresholdScenario::threshold(['thold_hi' => 90, 'lastread' => 95, 'notify_warning' => 6])->poll();

		$mail = $this->queuedMail();

		$this->assertCount(1, $mail);
		$this->assertSame('warn@example.org', $mail[0]['to']);
		$this->assertStringContainsString('An alert has been issued', $mail[0]['body_text']);
	}

	/**
	 * @return void
	 */
	public function testHiLowRestoralGivesWarningRecipientsTheRestoralText(): void {
		$this->onlyAWarningList();

		ThresholdScenario::threshold([
			'thold_hi'         => 90,
			'lastread'         => 50,
			'thold_alert'      => STAT_HI,
			'thold_fail_count' => 3,
			'notify_warning'   => 6,
		])->poll();

		$mail = $this->queuedMail();

		$this->assertCount(1, $mail);
		$this->assertSame('warn@example.org', $mail[0]['to']);
		$this->assertStringContainsString('returned to normal', $mail[0]['body_text']);
	}

	/**
	 * @return void
	 */
	public function testTimeBasedRestoralGivesWarningRecipientsTheRestoralText(): void {
		$this->onlyAWarningList();

		$this->timeBased([
			'lastread'                  => 50,
			'thold_alert'               => STAT_HI,
			'time_fail_trigger'         => 0,
			'time_warning_fail_trigger' => 5,
			'notify_warning'            => 6,
		], 0, 0)->poll();

		$mail = $this->queuedMail();

		$this->assertCount(1, $mail);
		$this->assertSame('warn@example.org', $mail[0]['to']);
		$this->assertStringContainsString('returned to normal', $mail[0]['body_text']);
	}

	/**
	 * Hi / Low logs this transition as ST_NOTIFYAW.
	 *
	 * @return void
	 */
	public function testTimeBasedAlertEasingToWarningIsLoggedAsAlertToWarning(): void {
		$outcome = $this->timeBased([
			'lastread'                  => 85,
			'thold_alert'               => STAT_HI,
			'time_fail_trigger'         => 3,
			'time_warning_fail_trigger' => 3,
		], 0, 0)->poll();

		$this->assertSame([ST_NOTIFYAW], $outcome->logStatuses());
		$this->assertStringStartsWith('ALERT > WARNING:', $this->loggedDescriptions()[0]);
	}

	/**
	 * Two alert breaches meet an alert trigger of two, and also the warning
	 * trigger of one because the warning count includes them.
	 *
	 * @return void
	 */
	public function testTimeBasedAlertRestoralGoesToTheAlertRecipients(): void {
		$outcome = $this->timeBased([
			'lastread'                  => 50,
			'thold_alert'               => STAT_HI,
			'time_fail_trigger'         => 2,
			'time_warning_fail_trigger' => 1,
			'notify_warning_extra'      => 'warn@example.org',
		], 2, 0)->alertRecipient('ops@example.org')->poll();

		$this->assertSame(1, $outcome->mailCount());
		$this->assertStringStartsWith('ops@example.org', $outcome->recipients()[0]);
		$this->assertSame([ST_NOTIFYRS], $outcome->logStatuses());
	}
}
