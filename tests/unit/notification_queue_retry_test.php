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

function thold_test_notification_queue_retry_lastPreparedCall() {
		$calls = array_values(array_filter(CactiStubs::$calls, static function ($call) {
			return $call['fn'] === 'db_execute_prepared';
		}));
	
		expect($calls)->not->toBeEmpty();
	
		return end($calls);

}

function thold_test_notification_queue_retry_mailRow($id, $topic = 'thold_mail', $attempts = 0) {
		return [
			'id'            => $id,
			'topic'         => $topic,
			'attempt_count' => $attempts,
			'event_data'    => json_encode([
				'from'        => ['sender@example.com'],
				'to'          => 'recipient@example.com',
				'cc'          => '',
				'bcc'         => '',
				'replyto'     => '',
				'subject'     => 'Threshold alert',
				'body'        => '<body>Alert</body>',
				'body_text'   => 'Alert',
				'attachments' => [],
				'headers'     => [],
				'html'        => true,
			]),
		];

}

beforeAll(function () {
		thold_load_source('includes/functions.php');
	
});

it('retry delay uses bounded exponential backoff', function () {
		expect(thold_notification_retry_delay(-1))->toBe(60);
		expect(thold_notification_retry_delay(0))->toBe(60);
		expect(thold_notification_retry_delay(1))->toBe(60);
		expect(thold_notification_retry_delay(2))->toBe(120);
		expect(thold_notification_retry_delay(4))->toBe(480);
		expect(thold_notification_retry_delay(6))->toBe(1920);
		expect(thold_notification_retry_delay(7))->toBe(3600);
	
});

it('queue status cells follow their header order', function () {
		$cells = thold_notification_queue_status_cells([
			'event_processed'         => 1,
			'error_code'              => 1,
			'attempt_count'           => 4,
			'next_attempt'            => null,
			'event_processed_runtime' => 0.25,
		]);

		expect(array_keys($cells))->toBe(['event_processed', 'error_code', 'attempt_count', 'next_attempt', 'event_processed_runtime']);
		expect(array_values($cells))->toBe(['Done', 'Errored', 4, 'N/A', '0.25']);

		$pending = thold_notification_queue_status_cells(['event_processed' => 0]);
		expect(array_values($pending))->toBe(['Pending', 'N/A', 0, 'N/A', 'N/A']);
	
});

it('successful delivery is terminal', function () {
		thold_notification_record_delivery(42, 77, '', 0.25, 2);

		$call = thold_test_notification_queue_retry_lastPreparedCall();
		$sql  = preg_replace('/\s+/', ' ', $call['sql']);

		expect($call['params'][0])->toBe(0);
		expect($call['params'][1])->toBe('');
		expect($sql)->toContain('next_attempt = CASE id');
		expect($sql)->toContain('THEN NULL');
		expect(array_slice($call['params'], 2, 2))->toBe([42, 3]);
		expect($call['params'][7])->toBe(1);
		expect(array_slice($call['params'], -4))->toBe([42, 0.25, 42, 77]);
		expect($sql)->toContain('AND process_id = ?');
	
});

it('transient failure releases the claim and schedules retry', function () {
		thold_notification_record_delivery(42, 77, "smtp\ndown", 0.5);

		$call = thold_test_notification_queue_retry_lastPreparedCall();
		$sql  = preg_replace('/\s+/', ' ', $call['sql']);

		expect($sql)->toContain('THEN FROM_UNIXTIME');
		expect($sql)->toContain('process_id = CASE id');
		expect($sql)->toContain('THEN 0');
		expect(array_slice($call['params'], 0, 6))->toBe([1, 'smtp down', 42, 1, 42, 60]);
		expect($call['params'][8])->toBe(0);
		expect(array_slice($call['params'], -4))->toBe([42, 0.5, 42, 77]);
	
});

it('fifth failure is terminal', function () {
		thold_notification_record_delivery(42, 77, 'permanent failure', 0.5, 4);

		$call = thold_test_notification_queue_retry_lastPreparedCall();
		$sql  = preg_replace('/\s+/', ' ', $call['sql']);

		expect($sql)->toContain('THEN NULL');
		expect(array_slice($call['params'], 0, 4))->toBe([1, 'permanent failure', 42, 5]);
		expect($call['params'][7])->toBe(1);
		expect(array_slice($call['params'], -4))->toBe([42, 0.5, 42, 77]);
	
});

it('failure message fits the queue column', function () {
		thold_notification_record_delivery(42, 77, str_repeat('x', 200), 0.5);

		$call = thold_test_notification_queue_retry_lastPreparedCall();

		expect(strlen($call['params'][1]))->toBe(128);
	
});

it('claim and both drains ignore retries that are not ready', function () {
		thold_notification_claim(77);

		$claims = array_filter(CactiStubs::$calls, static function ($call) {
			return $call['fn'] === 'db_execute_prepared' &&
				strpos($call['sql'], 'SET process_id = ?') !== false;
		});

		expect($claims)->toHaveCount(1);
		$claim = reset($claims);
		expect($claim['sql'])->toContain('(next_attempt IS NULL OR next_attempt <= NOW())');

		thold_notification_execute(77);

		$queries = array_filter(CactiStubs::$calls, static function ($call) {
			return $call['fn'] === 'db_fetch_assoc_prepared' &&
				strpos($call['sql'], 'notification_queue') !== false;
		});

		expect($queries)->toHaveCount(2);

		foreach ($queries as $call) {
			expect($call['sql'])->toContain('(next_attempt IS NULL OR next_attempt <= NOW())');
		}
	
});

it('individual device mail failure uses the retry recorder', function () {
		CactiStubs::$configOptions['alert_deadnotify_one_mail'] = '';
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', "topic IN ('thold_dhost_mail'", [
			thold_test_notification_queue_retry_mailRow(51, 'thold_dhost_mail', 2),
		]);
		CactiStubs::willReturn('mailer', 'temporary SMTP failure');

		process_device_notifications(77, 'all', 0);

		$call = thold_test_notification_queue_retry_lastPreparedCall();

		expect(array_slice($call['params'], 0, 6))->toBe([1, 'temporary SMTP failure', 51, 3, 51, 240]);
		expect(array_slice($call['params'], -4))->toBe([51, $call['params'][10], 51, 77]);
		expect($call['params'][8])->toBe(0);
		expect($call['sql'])->toContain('process_id = CASE id');
	
});

it('grouped device mail records every attempt', function () {
		CactiStubs::$configOptions['alert_deadnotify_one_mail'] = 'on';
		CactiStubs::$configOptions['alert_deadnotify_subject']  = 'Device alerts';
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', "topic IN ('thold_dhost_mail'", [
			thold_test_notification_queue_retry_mailRow(61, 'thold_dhost_mail', 0),
			thold_test_notification_queue_retry_mailRow(63, 'thold_dhost_mail', 0),
			thold_test_notification_queue_retry_mailRow(62, 'thold_uhost_mail', 3),
			thold_test_notification_queue_retry_mailRow(64, 'thold_uhost_mail', 4),
		]);
		CactiStubs::willReturn('mailer', 'temporary SMTP failure');
		CactiStubs::willReturn('db_affected_rows', 4);

		process_device_notifications(77, 'all', 0);

		$calls = array_values(array_filter(CactiStubs::$calls, static function ($call) {
			return $call['fn'] === 'db_execute_prepared' && strpos($call['sql'], 'attempt_count') !== false;
		}));

		expect($calls)->toHaveCount(1);
		expect($calls[0]['sql'])->toContain('attempt_count = CASE id');
		expect($calls[0]['sql'])->toContain('event_processed = CASE id');
		expect(array_slice($calls[0]['params'], 2, 8))->toBe([61, 1, 63, 1, 62, 4, 64, 5]);
		expect(array_slice($calls[0]['params'], 10, 7))->toBe([61, 60, 63, 60, 62, 480, 64]);
		expect(array_slice($calls[0]['params'], 17, 4))->toBe([61, 63, 62, 64]);
		expect(array_slice($calls[0]['params'], 21, 8))->toBe([61, 0, 63, 0, 62, 0, 64, 1]);
		expect(array_slice($calls[0]['params'], 29, 4))->toBe([61, 63, 62, 64]);
		expect(array_slice($calls[0]['params'], -5))->toBe([61, 63, 62, 64, 77]);
		expect($calls[0]['params'][1])->toBe('temporary SMTP failure');
	
});

it('grouped delivery handles empty invalid and successful batches', function () {
		expect(thold_notification_record_deliveries([], 77, '', 0.25))->toBeTrue();
		expect(thold_notification_record_deliveries([-1 => 0], 77, '', 0.25))->toBeTrue();
		expect(CactiStubs::$calls)->toBe([]);

		CactiStubs::willReturn('db_affected_rows', 2);
		expect(thold_notification_record_deliveries([81 => 0, 82 => 4], 77, '', 0.25))->toBeTrue();

		$calls = array_values(array_filter(CactiStubs::$calls, static function ($call) {
			return $call['fn'] === 'db_execute_prepared' && strpos($call['sql'], 'attempt_count = CASE id') !== false;
		}));

		expect($calls)->toHaveCount(1);
		expect($calls[0]['params'][0])->toBe(0);
		expect($calls[0]['params'][1])->toBe('');
		expect(array_slice($calls[0]['params'], -3))->toBe([81, 82, 77]);
		expect($calls[0]['sql'])->not->toContain('FROM_UNIXTIME');
		expect($calls[0]['sql'])->toContain('process_id = CASE id');
		expect($calls[0]['sql'])->toContain('THEN process_id');
		expect($calls[0]['sql'])->toContain('THEN NOW()');
		expect(array_slice($calls[0]['params'], 10, 4))->toBe([81, 1, 82, 1]);
	
});

it('grouped terminal failures stay claimed and complete', function () {
		CactiStubs::willReturn('db_affected_rows', 2);
		expect(thold_notification_record_deliveries([91 => 4, 92 => 5], 77, 'permanent failure', 0.5))->toBeTrue();

		$call = thold_test_notification_queue_retry_lastPreparedCall();

		expect(array_slice($call['params'], 2, 4))->toBe([91, 5, 92, 6]);
		expect(array_slice($call['params'], 10, 4))->toBe([91, 1, 92, 1]);
		expect($call['sql'])->not->toContain('FROM_UNIXTIME');
		expect($call['sql'])->toContain('THEN process_id');
		expect($call['sql'])->toContain('THEN NOW()');
	
});

it('non device mail failure uses the retry recorder', function () {
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', "topic NOT IN ('thold_dhost_mail'", [
			thold_test_notification_queue_retry_mailRow(71, 'thold_mail', 1),
		]);
		CactiStubs::willReturn('mailer', 'temporary SMTP failure');

		process_non_device_notifications(77, 'all', 0);

		$call = thold_test_notification_queue_retry_lastPreparedCall();

		expect(array_slice($call['params'], 0, 6))->toBe([1, 'temporary SMTP failure', 71, 2, 71, 120]);
		expect(array_slice($call['params'], -4))->toBe([71, $call['params'][10], 71, 77]);
		expect($call['params'][8])->toBe(0);
		expect($call['sql'])->toContain('process_id = CASE id');
	
});
