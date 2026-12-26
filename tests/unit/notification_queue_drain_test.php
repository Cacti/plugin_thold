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
 * One worker is started per poller cycle, so a run has to drain a backlog
 * larger than one claim without running past the next cycle.
 */

function thold_test_notification_queue_drain_claims(): array {
	return array_values(array_filter(CactiStubs::callsTo('db_execute_prepared'), static function ($call) {
		return str_contains($call['sql'], 'SET process_id = ?');
	}));
}

beforeAll(function () {
	thold_load_source('includes/functions.php');
});

beforeEach(function () {
	CactiStubs::$configOptions['thold_notification_suspended'] = '0';
});

it('claims again until the queue returns less than a full claim', function () {
	CactiStubs::willReturn('db_affected_rows', 500);
	CactiStubs::willReturn('db_affected_rows', 500);
	CactiStubs::willReturn('db_affected_rows', 3);

	expect(thold_notification_run(77))->toBe(1003);
	expect(thold_test_notification_queue_drain_claims())->toHaveCount(3);
});

it('claims the oldest notifications first', function () {
	thold_notification_claim(77);

	expect(preg_replace('/\s+/', ' ', thold_test_notification_queue_drain_claims()[0]['sql']))
		->toContain('ORDER BY event_time ASC, id ASC LIMIT 500');
});

it('claims once when the run has a record limit', function () {
	CactiStubs::willAlwaysReturn('db_affected_rows', 500);

	expect(thold_notification_run(77, 10))->toBe(500);
	expect(thold_test_notification_queue_drain_claims())->toHaveCount(1);
});

it('claims once while notifications are suspended', function () {
	CactiStubs::$configOptions['thold_notification_suspended'] = '1';
	CactiStubs::willAlwaysReturn('db_affected_rows', 500);

	expect(thold_notification_run(77))->toBe(500);
	expect(thold_test_notification_queue_drain_claims())->toHaveCount(1);
});

it('stops claiming before the run outlasts the poller interval', function () {
	CactiStubs::$configOptions['poller_interval'] = '1';
	CactiStubs::willAlwaysReturn('db_affected_rows', 500);

	thold_notification_run(77, 'all', static function () {
		usleep(150000);
	});

	expect(count(thold_test_notification_queue_drain_claims()))->toBeGreaterThanOrEqual(1)->toBeLessThanOrEqual(2);
});

it('releases the claim when a later batch fails', function () {
	CactiStubs::willAlwaysReturn('db_affected_rows', 500);
	$heartbeats = 0;

	expect(function () use (&$heartbeats) {
		thold_notification_run(77, 'all', static function () use (&$heartbeats) {
			// The second batch starts after the first one's heartbeats.
			if (++$heartbeats === 6) {
				throw new RuntimeException('lease lost');
			}
		});
	})->toThrow(RuntimeException::class, 'lease lost');

	$calls   = CactiStubs::callsTo('db_execute_prepared');
	$release = end($calls);

	expect(thold_test_notification_queue_drain_claims())->toHaveCount(2);
	expect($release['sql'])->toContain('SET process_id = 0');
	expect($release['params'])->toBe([77]);
});
