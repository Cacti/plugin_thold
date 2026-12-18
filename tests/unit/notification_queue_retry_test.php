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

function notification_queue_retry_lastPreparedCall() {
	$calls = array_values(array_filter(CactiStubs::$calls, static function ($call) {
		return $call['fn'] === 'db_execute_prepared';
	}));

	PHPUnit\Framework\Assert::assertNotEmpty($calls);

	return end($calls);
}

function notification_queue_retry_mailRow($id, $topic = 'thold_mail', $attempts = 0) {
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

beforeAll(function (): void {
	TestCase::loadPluginSource('includes/functions.php');
});

test('retry delay uses bounded exponential backoff', function (): void {
	$this->assertSame(60, thold_notification_retry_delay(-1));
	$this->assertSame(60, thold_notification_retry_delay(0));
	$this->assertSame(60, thold_notification_retry_delay(1));
	$this->assertSame(120, thold_notification_retry_delay(2));
	$this->assertSame(480, thold_notification_retry_delay(4));
	$this->assertSame(1920, thold_notification_retry_delay(6));
	$this->assertSame(3600, thold_notification_retry_delay(7));
});

test('queue status cells follow their header order', function (): void {
	$cells = thold_notification_queue_status_cells([
		'event_processed'         => 1,
		'error_code'              => 1,
		'attempt_count'           => 4,
		'next_attempt'            => null,
		'event_processed_runtime' => 0.25,
	]);

	$this->assertSame(
		['event_processed', 'error_code', 'attempt_count', 'next_attempt', 'event_processed_runtime'],
		array_keys($cells)
	);
	$this->assertSame(['Done', 'Errored', 4, 'N/A', '0.25'], array_values($cells));

	$pending = thold_notification_queue_status_cells(['event_processed' => 0]);
	$this->assertSame(['Pending', 'N/A', 0, 'N/A', 'N/A'], array_values($pending));
});

test('successful delivery is terminal', function (): void {
	thold_notification_record_delivery(42, 77, '', 0.25, 2);

	$call = notification_queue_retry_lastPreparedCall();
	$sql  = preg_replace('/\s+/', ' ', $call['sql']);

	expect($call['params'][0])->toBe(0);
	expect($call['params'][1])->toBe('');
	expect($sql)->toContain('next_attempt = CASE id');
	expect($sql)->toContain('THEN NULL');
	$this->assertSame([42, 3], array_slice($call['params'], 2, 2));
	expect($call['params'][7])->toBe(1);
	$this->assertSame([42, 0.25, 42, 77], array_slice($call['params'], -4));
	expect($sql)->toContain('AND process_id = ?');
});

test('transient failure releases the claim and schedules retry', function (): void {
	thold_notification_record_delivery(42, 77, "smtp\ndown", 0.5);

	$call = notification_queue_retry_lastPreparedCall();
	$sql  = preg_replace('/\s+/', ' ', $call['sql']);

	expect($sql)->toContain('THEN FROM_UNIXTIME');
	expect($sql)->toContain('process_id = CASE id');
	expect($sql)->toContain('THEN 0');
	$this->assertSame([1, 'smtp down', 42, 1, 42, 60], array_slice($call['params'], 0, 6));
	expect($call['params'][8])->toBe(0);
	$this->assertSame([42, 0.5, 42, 77], array_slice($call['params'], -4));
});

test('fifth failure is terminal', function (): void {
	thold_notification_record_delivery(42, 77, 'permanent failure', 0.5, 4);

	$call = notification_queue_retry_lastPreparedCall();
	$sql  = preg_replace('/\s+/', ' ', $call['sql']);

	expect($sql)->toContain('THEN NULL');
	$this->assertSame([1, 'permanent failure', 42, 5], array_slice($call['params'], 0, 4));
	expect($call['params'][7])->toBe(1);
	$this->assertSame([42, 0.5, 42, 77], array_slice($call['params'], -4));
});

test('failure message fits the queue column', function (): void {
	thold_notification_record_delivery(42, 77, str_repeat('x', 200), 0.5);

	$call = notification_queue_retry_lastPreparedCall();

	$this->assertSame(128, strlen($call['params'][1]));
});

test('claim and both drains ignore retries that are not ready', function (): void {
	thold_notification_claim(77);

	$claims = array_filter(CactiStubs::$calls, static function ($call) {
		return $call['fn'] === 'db_execute_prepared' &&
			strpos($call['sql'], 'SET process_id = ?') !== false;
	});

	expect($claims)->toHaveCount(1);
	$claim = reset($claims);
	$this->assertStringContainsString('(next_attempt IS NULL OR next_attempt <= NOW())', $claim['sql']);

	thold_notification_execute(77);

	$queries = array_filter(CactiStubs::$calls, static function ($call) {
		return $call['fn'] === 'db_fetch_assoc_prepared' &&
			strpos($call['sql'], 'notification_queue') !== false;
	});

	expect($queries)->toHaveCount(2);

	foreach ($queries as $call) {
		$this->assertStringContainsString('(next_attempt IS NULL OR next_attempt <= NOW())', $call['sql']);
	}
});

test('individual device mail failure uses the retry recorder', function (): void {
	CactiStubs::$configOptions['alert_deadnotify_one_mail'] = '';
	CactiStubs::willReturnFor('db_fetch_assoc_prepared', "topic IN ('thold_dhost_mail'", [
		notification_queue_retry_mailRow(51, 'thold_dhost_mail', 2),
	]);
	CactiStubs::willReturn('mailer', 'temporary SMTP failure');

	process_device_notifications(77, 'all', 0);

	$call = notification_queue_retry_lastPreparedCall();

	$this->assertSame([1, 'temporary SMTP failure', 51, 3, 51, 240], array_slice($call['params'], 0, 6));
	$this->assertSame([51, $call['params'][10], 51, 77], array_slice($call['params'], -4));
	expect($call['params'][8])->toBe(0);
	expect($call['sql'])->toContain('process_id = CASE id');
});

test('grouped device mail records every attempt', function (): void {
	CactiStubs::$configOptions['alert_deadnotify_one_mail'] = 'on';
	CactiStubs::$configOptions['alert_deadnotify_subject']  = 'Device alerts';
	CactiStubs::willReturnFor('db_fetch_assoc_prepared', "topic IN ('thold_dhost_mail'", [
		notification_queue_retry_mailRow(61, 'thold_dhost_mail', 0),
		notification_queue_retry_mailRow(63, 'thold_dhost_mail', 0),
		notification_queue_retry_mailRow(62, 'thold_uhost_mail', 3),
		notification_queue_retry_mailRow(64, 'thold_uhost_mail', 4),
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
	$this->assertSame([61, 1, 63, 1, 62, 4, 64, 5], array_slice($calls[0]['params'], 2, 8));
	$this->assertSame([61, 60, 63, 60, 62, 480, 64], array_slice($calls[0]['params'], 10, 7));
	$this->assertSame([61, 63, 62, 64], array_slice($calls[0]['params'], 17, 4));
	$this->assertSame([61, 0, 63, 0, 62, 0, 64, 1], array_slice($calls[0]['params'], 21, 8));
	$this->assertSame([61, 63, 62, 64], array_slice($calls[0]['params'], 29, 4));
	$this->assertSame([61, 63, 62, 64, 77], array_slice($calls[0]['params'], -5));
	expect($calls[0]['params'][1])->toBe('temporary SMTP failure');
});

test('grouped delivery handles empty invalid and successful batches', function (): void {
	$this->assertTrue(thold_notification_record_deliveries([], 77, '', 0.25));
	$this->assertTrue(thold_notification_record_deliveries([-1 => 0], 77, '', 0.25));
	expect(CactiStubs::$calls)->toBe([]);

	CactiStubs::willReturn('db_affected_rows', 2);
	$this->assertTrue(thold_notification_record_deliveries([81 => 0, 82 => 4], 77, '', 0.25));

	$calls = array_values(array_filter(CactiStubs::$calls, static function ($call) {
		return $call['fn'] === 'db_execute_prepared' && strpos($call['sql'], 'attempt_count = CASE id') !== false;
	}));

	expect($calls)->toHaveCount(1);
	expect($calls[0]['params'][0])->toBe(0);
	expect($calls[0]['params'][1])->toBe('');
	$this->assertSame([81, 82, 77], array_slice($calls[0]['params'], -3));
	expect($calls[0]['sql'])->not->toContain('FROM_UNIXTIME');
	expect($calls[0]['sql'])->toContain('process_id = CASE id');
	expect($calls[0]['sql'])->toContain('THEN process_id');
	$this->assertStringContainsString('THEN NOW()', $calls[0]['sql']);
	$this->assertSame([81, 1, 82, 1], array_slice($calls[0]['params'], 10, 4));
});

test('grouped terminal failures stay claimed and complete', function (): void {
	CactiStubs::willReturn('db_affected_rows', 2);
	$this->assertTrue(thold_notification_record_deliveries([91 => 4, 92 => 5], 77, 'permanent failure', 0.5));

	$call = notification_queue_retry_lastPreparedCall();

	$this->assertSame([91, 5, 92, 6], array_slice($call['params'], 2, 4));
	$this->assertSame([91, 1, 92, 1], array_slice($call['params'], 10, 4));
	expect($call['sql'])->not->toContain('FROM_UNIXTIME');
	expect($call['sql'])->toContain('THEN process_id');
	$this->assertStringContainsString('THEN NOW()', $call['sql']);
});

test('non device mail failure uses the retry recorder', function (): void {
	CactiStubs::willReturnFor('db_fetch_assoc_prepared', "topic NOT IN ('thold_dhost_mail'", [
		notification_queue_retry_mailRow(71, 'thold_mail', 1),
	]);
	CactiStubs::willReturn('mailer', 'temporary SMTP failure');

	process_non_device_notifications(77, 'all', 0);

	$call = notification_queue_retry_lastPreparedCall();

	$this->assertSame([1, 'temporary SMTP failure', 71, 2, 71, 120], array_slice($call['params'], 0, 6));
	$this->assertSame([71, $call['params'][10], 71, 77], array_slice($call['params'], -4));
	expect($call['params'][8])->toBe(0);
	expect($call['sql'])->toContain('process_id = CASE id');
});
