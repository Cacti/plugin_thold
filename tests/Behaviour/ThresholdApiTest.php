<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

uses(TestCase::class);

require_once dirname(__DIR__, 2) . '/includes/api.php';
require_once dirname(__DIR__) . '/Fixtures/mcp-contract.php';

beforeAll(function () {
	thold_test_load(dirname(__DIR__, 2) . '/includes/functions.php');
	thold_test_load_always(dirname(__DIR__, 2) . '/includes/arrays.php');
	require_once dirname(__DIR__, 2) . '/includes/settings.php';
	thold_config_insert();
});

beforeEach(function () {
	$this->caller     = ['source' => 'cli', 'user_id' => 25];
	$this->definition = [
		'thold_hi'          => 90,
		'thold_low'         => 10,
		'thold_warning_hi'  => 80,
		'thold_warning_low' => 20,
		'trigger'           => 2,
		'warning_trigger'   => 2,
		'repeat_alert'      => 3
	];
	$this->prior = ['thold_alert' => 0, 'thold_fail_count' => 0, 'thold_warning_fail_count' => 0];
});

it('discovers the PHP operations and reads the allowed graph as the explicit user', function () {
	expect(thold_api_capabilities())->toBe(['version' => 1, 'operations' => [
		'hilow.get', 'hilow.evaluate', 'hilow.replay', 'thresholds.find', 'thresholds.validate',
		'threshold.page', 'state.get', 'event.page', 'events.byDevice', 'events.history',
		'acknowledgment.change', 'acknowledgment.apply', 'templates.preview', 'dependencies.describe',
		'notifications.attempts', 'notifications.counts', 'notifications.publishFailures', 'notification.get',
		'baseline.calculate', 'baseline.evaluate', 'time.evaluate', 'samples.register', 'samples.get',
		'samples.submit', 'samples.batch', 'samples.process', 'samples.drain', 'samples.prune'
	]]);
	$_SESSION['sess_user_id']                   = 1;
	CactiStubs::$configOptions['auth_method']   = 1;
	CactiStubs::$configOptions['alert_trigger'] = '2';
	CactiStubs::$allowedGraphs                  = [41];
	CactiStubs::willAlwaysReturn('db_fetch_cell_prepared', 13);
	CactiStubs::willAlwaysReturn('is_realm_allowed', true);
	$row = $this->definition + $this->prior + [
		'local_graph_id'     => '41', 'thold_type' => '0', 'data_type' => 0, 'cdef' => 0,
		'thold_fail_trigger' => '', 'thold_warning_fail_trigger' => '2',
		'lastread'           => '55', 'lastchanged' => null, 'thold_enabled' => 'on', 'template_enabled' => 'on'
	];
	CactiStubs::willReturn('db_fetch_assoc_prepared', [$row]);
	$snapshot = TholdThresholdApi::get($this->caller + ['poller_id' => 3], 127);
	expect($snapshot['definition'])->toBe($this->definition)
		->and($snapshot['state'])->toBe($this->prior)
		->and($snapshot['template_enabled'])->toBeTrue()
		->and(CactiStubs::callsTo('is_graph_allowed')[0]['params'])->toBe([41, 25])
		->and(CactiStubs::callsTo('db_fetch_assoc_prepared')[0]['params'])->toBe([127, 3]);

	$samples  = [['timestamp'=>1, 'value'=>91], ['timestamp'=>2, 'value'=>91], ['timestamp'=>3, 'value'=>65]];
	$expected = TholdSimulationApi::replay($this->caller,$this->definition,$this->prior,$samples);
	expect(TholdSimulationApi::replay($this->caller,$snapshot,$snapshot,$samples))->toBe($expected)
		->and(TholdSimulationApi::replay($this->caller,$snapshot,$this->prior,$samples))->toBe($expected)
		->and(TholdSimulationApi::replay($this->caller,$this->definition,$snapshot,$samples))->toBe($expected)
		->and($expected[1]['triggered'])->toBeTrue();

	foreach ([['local_graph_id' => 12], ['data_type' => 1, 'cdef' => 7], ['thold_type' => 2]] as $change) {
		CactiStubs::willReturn('db_fetch_assoc_prepared', [$change + $row]);
		expect(fn () => TholdThresholdApi::get($this->caller, 127))->toThrow(RuntimeException::class,
			isset($change['local_graph_id']) ? 'NOT_FOUND' : 'UNSUPPORTED_DEFINITION');
	}
	CactiStubs::willReturn('db_fetch_assoc_prepared', false);
	expect(fn () => TholdThresholdApi::get($this->caller, 127))->toThrow(RuntimeException::class, 'UNAVAILABLE')
		->and(fn () => TholdThresholdApi::get($this->caller, 128))->toThrow(RuntimeException::class, 'NOT_FOUND');
});

it('checks the viewer realm before looking up a threshold', function () {
	CactiStubs::$configOptions['auth_method'] = 0;
	expect(fn () => TholdThresholdApi::get($this->caller, 0))->toThrow(InvalidArgumentException::class)
		->and(fn () => TholdThresholdApi::get($this->caller, 1))->toThrow(RuntimeException::class, 'FORBIDDEN')
		->and(CactiStubs::callsTo('db_fetch_assoc_prepared'))->toBeEmpty();
});

it('matches the counters and direction persisted by a live poll', function ($reading, $direction, $alerts, $warnings) {
	$state    = ['thold_alert' => $direction, 'thold_fail_count' => $alerts, 'thold_warning_fail_count' => $warnings];
	$decision = TholdEvaluationApi::evaluate($this->caller, $this->definition, $state, ['value' => $reading, 'timestamp' => 100]);

	$poll = ThresholdScenario::threshold($state + [
		'thold_fail_trigger' => 2, 'thold_warning_fail_trigger' => 2, 'lastread' => $reading
	] + $this->definition)->poll();
	$counts = $poll->persistedFailCounts();

	expect($decision['state'])->toBe([
		'thold_alert'              => $poll->persistedAlertState() ?? $direction,
		'thold_fail_count'         => $counts['alert'] ?? $alerts,
		'thold_warning_fail_count' => $counts['warning'] ?? $warnings
	]);
})->with([
	'alert'                       => [95, 0, 0, 0],
	'low alert'                   => [5, 0, 0, 0],
	'warning'                     => [15, 0, 0, 0],
	'warning pending after alert' => [83, 2, 2, 0],
	'warning takes over'          => [85, 2, 2, 1],
	'warning persists'            => [85, 2, 2, 2],
	'alert equality'              => [90, 0, 0, 0],
	'warning equality'            => [80, 0, 0, 0],
	'missing'                     => ['U', 2, 2, 0],
	'recovery'                    => [55, 2, 2, 0]
]);

it('replays a plugin metric without reads, writes, hooks or notification side effects', function () {
	$samples = [];

	foreach ([80, 99, 99, 99, null, 81, 70] as $i => $value) {
		$samples[] = ['timestamp' => 300 * $i, 'value' => $value];
	}

	$before  = CactiStubs::$calls;
	$history = TholdSimulationApi::replay(['user_id' => 7, 'source' => 'poller', 'poller_id' => 2],
		$this->definition, $this->prior, $samples);
	expect(array_column($history, 'level'))->toBe(['normal', 'alert', 'alert', 'alert', 'missing', 'warning', 'recovery'])
		->and(array_column($history, 'triggered'))->toBe([false, false, true, true, false, false, false])
		->and($history[3]['repeat'])->toBeTrue()
		->and($history[4]['state'])->toBe($history[3]['state'])
		->and($history[5]['state']['thold_fail_count'])->toBe(3)
		->and($history[6]['state'])->toBe($this->prior)
		->and(CactiStubs::$calls)->toBe($before);
});

it('freezes counts during maintenance and handles an unset limit and a zero bound', function () {
	$definition = ['thold_low' => 0, 'thold_warning_low' => null] + $this->definition;
	$step       = TholdEvaluationApi::evaluate($this->caller, $definition, $this->prior,
		['value' => -1, 'timestamp' => 0, 'maintenance' => true]);
	expect($step['level'])->toBe('alert')->and($step['state']['thold_fail_count'])->toBe(0);
});

it('rejects malformed callers, definitions, counters and unordered readings', function () {
	$sample = ['timestamp' => 10, 'value' => 1];

	foreach ([['user_id' => -1], ['source' => 'poller'], ['bypass' => true], ['poller_id' => 0], ['source' => 'job']] as $invalid) {
		expect(fn () => TholdSimulationApi::replay($invalid + $this->caller, [], [], []))->toThrow(InvalidArgumentException::class);
	}

	foreach ([[['trigger' => -1], [], []], [['thold_hi' => INF], [], []], [[], ['thold_alert' => 5], []],
		[[], [], ['value' => NAN]], [[], [], ['timestamp'  => -1]], [['lastread' => 9], [], []]] as [$def, $state, $input]) {
		expect(fn () => TholdEvaluationApi::evaluate($this->caller, $def + $this->definition, $state + $this->prior, $input + $sample))
			->toThrow(InvalidArgumentException::class, 'INVALID_ARGUMENT');
	}

	expect(fn () => TholdSimulationApi::replay($this->caller, $this->definition, $this->prior, [$sample, $sample]))
		->toThrow(InvalidArgumentException::class);
});

it('shares the strict caller contract across web, CLI and limited services', function () {
	$contexts = json_decode(file_get_contents(__DIR__ . '/../Fixtures/api-callers.json'), true, 512, JSON_THROW_ON_ERROR);

	foreach ($contexts['valid'] as $context) {
		expect(thold_api_user($context))->toBe(25);
	}

	foreach ($contexts['invalid'] as $context) {
		expect(fn () => thold_api_user($context))->toThrow(InvalidArgumentException::class, 'INVALID_ARGUMENT');
	}
});

it('uses the live baseline band for both directions and exact boundaries', function ($type, $value, $alert) {
	$definition = ['type' => 'baseline', 'bl_type' => $type, 'bl_pct_up' => 10, 'bl_pct_down' => 10, 'trigger' => 1, 'repeat_alert' => 0];
	$window     = TholdBaselineApi::calculate($this->caller, [0 => null, 100 => 100, 200 => 100, 300 => 999], 100, 300, 2);
	$decision   = TholdEvaluationApi::evaluate($this->caller, $definition, $this->prior,
		['timestamp' => 300, 'value' => $value, 'reference' => $window['reference']]);
	$poll = ThresholdScenario::threshold([
		'thold_type' => 1, 'bl_ref_time_range' => 3600, 'bl_fail_trigger' => 1, 'lastread' => $value
	] + $definition)->alertRecipient('ops@example.org')->referenceStatistics(100, 100, 100, 100)->poll();

	expect($window['count'])->toBe(2)->and($decision['limits']['thold_low'])->toEqual(90)
		->and($decision['limits']['thold_hi'])->toEqual(110)
		->and($decision['state']['thold_alert'])->toBe($alert)
		->and($poll->thold['bl_alert'])->toBe($alert)
		->and($decision['triggered'])->toBe($poll->mailCount() === 1);
})->with([[0, 111, STAT_HI], [0, 89, STAT_LO], [0, 110, 0], [0, 90, 0], [2, 105, 0], [2, 120, STAT_HI]]);

it('distinguishes unknown from zero and never restores a breach without baseline history', function () {
	$definition = ['type' => 'baseline', 'bl_type' => 0, 'trigger' => 1, 'repeat_alert' => 3];
	$prior      = ['thold_alert' => STAT_HI, 'thold_fail_count' => 3] + $this->prior;
	$history    = [10 => -10, 20 => 0, 30 => 'U', 40 => null, 50 => 11];
	$before     = CactiStubs::$calls;
	expect(TholdBaselineApi::calculate($this->caller, $history, 0, 50, 2)['reference'])
		->toBe(['MIN' => -10.0, 'MAX' => 0.0, 'AVG' => -5.0, 'LAST' => 0.0])
		->and(TholdBaselineApi::calculate($this->caller, $history, 0, 50, 3))
		->toBe(['count' => 2, 'reason' => 'insufficient_history', 'reference' => null]);

	$series = TholdSimulationApi::replay($this->caller, $definition, $prior, [
		['timestamp' => 55, 'value' => 0], ['timestamp' => 56, 'value' => 'U']
	]);
	expect(array_column($series, 'level'))->toBe(['unavailable', 'missing'])
		->and(array_column($series, 'state'))->toBe([$prior, $prior])
		->and(array_column($series, 'triggered'))->toBe([false, false])
		->and(CactiStubs::$calls)->toBe($before);
});

it('matches the live time-based classifier and breach count', function ($value, $alert) {
	$definition = ['type' => 'time', 'time_hi' => 90, 'time_low' => 10, 'trigger' => 1, 'warning_trigger' => 1,
		'step'               => 60, 'window' => 2, 'warning_window' => 2, 'repeat_alert' => 0];
	$decision = TholdEvaluationApi::evaluate($this->caller, $definition, $this->prior, ['timestamp' => 300, 'value' => $value]);
	$poll     = ThresholdScenario::threshold(['thold_type' => 2, 'time_fail_trigger' => 1, 'time_hi' => 90, 'time_low' => 10,
		'lastread'                                            => $value])->alertRecipient('ops@example.org')->poll();

	expect($decision['state']['thold_alert'])->toBe($alert)
		->and($poll->persistedAlertState() ?? 0)->toBe($alert)
		->and($decision['state']['thold_fail_count'])->toBe($poll->persistedFailCounts()['alert'])
		->and($decision['triggered'])->toBe($poll->mailCount() === 1);
})->with([[90, 0], [10, 0], [91, STAT_HI], [9, STAT_LO]]);

it('uses the open time boundary, repeat clock, maintenance and explicit suppression', function () {
	$definition = ['type' => 'time', 'time_hi' => 90, 'time_warning_hi' => 80, 'trigger' => 1, 'warning_trigger' => 2,
		'step'               => 60, 'window' => 5, 'warning_window' => 4, 'repeat_alert' => 3];
	$before = CactiStubs::$calls;
	$series = TholdSimulationApi::replay($this->caller, $definition, $this->prior, [
		['timestamp' => 60, 'value' => 99], ['timestamp'   => 120, 'value' => 99], ['timestamp' => 180, 'value' => 99],
		['timestamp' => 240, 'value' => 'U'], ['timestamp' => 300, 'value' => 20],
		['timestamp' => 480, 'value' => 82], ['timestamp'  => 540, 'value' => 82, 'suppressed' => true],
		['timestamp' => 600, 'value' => 99, 'maintenance' => true]
	]);

	expect(array_column($series, 'level'))->toBe(['alert', 'alert', 'alert', 'missing', 'recovery', 'warning', 'warning', 'alert'])
		->and(array_column($series, 'triggered'))->toBe([true, false, true, false, false, false, false, false])
		->and($series[2]['repeat'])->toBeTrue()->and($series[3]['state'])->toBe($series[2]['state'])
		->and($series[5]['state']['thold_fail_count'])->toBe(0)
		->and($series[6]['reason'])->toBe('suppressed')->and($series[7]['reason'])->toBe('maintenance')
		->and(CactiStubs::$calls)->toBe($before);
});

it('bounds work and rejects malformed windows, cursors and requested operations', function () {
	$fail = [
		fn () => TholdBaselineApi::calculate($this->caller, [], 10, 10),
		fn () => TholdBaselineApi::calculate($this->caller, [3 => 3, 1 => 1], 0, 10),
		fn () => TholdBaselineApi::calculate($this->caller, [0 => NAN], 0, 10),
		fn () => TholdBaselineApi::calculate($this->caller, [PHP_FLOAT_MAX, PHP_FLOAT_MAX], 0, 10),
		fn () => TholdThresholdApi::page($this->caller, ['limit' => 501]),
		fn () => TholdThresholdApi::page($this->caller, ['after' => -1]),
		fn () => TholdEventApi::page($this->caller, ['since' => 2, 'until' => 1]),
		fn () => TholdEventApi::page($this->caller, ['sql' => 'invalid']),
		fn () => TholdAcknowledgmentApi::apply($this->caller, 10, 3, '  '),
		fn () => TholdSimulationApi::replay($this->caller, [], [], array_fill(0, 1001, [])),
		fn () => TholdSimulationApi::replay($this->caller, [], [], ['bad'])
	];

	foreach ($fail as $operation) {
		expect($operation)->toThrow(InvalidArgumentException::class, 'INVALID_ARGUMENT');
	}
});

it('normalizes failed transactions and does not roll back the caller on a failed begin', function () {
	CactiStubs::willReturn('db_begin_transaction', false);
	expect(fn () => thold_api_transaction(fn () => 1))->toThrow(RuntimeException::class, 'UNAVAILABLE')
		->and(CactiStubs::callsTo('db_rollback_transaction'))->toBeEmpty();

	CactiStubs::willReturn('db_commit_transaction', false);
	expect(fn () => thold_api_transaction(fn () => 1))->toThrow(RuntimeException::class, 'UNAVAILABLE')
		->and(CactiStubs::callsTo('db_rollback_transaction'))->toHaveCount(1);
	CactiStubs::willReturn('db_execute_prepared', false);
	expect(fn () => thold_api_transaction(fn () => thold_api_write('fixture failure', [])))->toThrow(RuntimeException::class, 'UNAVAILABLE')
		->and(CactiStubs::callsTo('db_rollback_transaction'))->toHaveCount(2);
});

it('rejects malformed reference and time history inputs without consulting storage', function () {
	$base   = ['type' => 'baseline', 'bl_type' => 1, 'trigger' => 1, 'repeat_alert' => 1];
	$time   = ['type' => 'time', 'step' => 60, 'window' => 50, 'warning_window' => 1, 'trigger' => 1, 'warning_trigger' => 1, 'repeat_alert' => 0, 'time_hi' => 90];
	$sample = ['timestamp' => 1001, 'value' => 92];
	$before = CactiStubs::$calls;

	foreach ([
		[$base + ['unknown' => 0], [], $sample],
		[$base + ['bl_pct_up' => 'oops'], [], $sample],
		[$base, [], $sample + ['reference' => []]],
		[$base, [], $sample + ['reference' => ['MIN' => 10, 'MAX' => 12, 'AVG' => INF, 'LAST' => 10]]],
		[$time, ['thold_fail_count' => -1], $sample],
		[$time, ['events' => 'bad'], $sample],
		[$time, ['events' => [['time' => 1001, 'status' => ST_NOTIFYAL]]], $sample],
		[$time, [], ['value' => INF] + $sample]
	] as [$definition, $state, $input]) {
		expect(fn () => TholdEvaluationApi::evaluate($this->caller, $definition, $state + $this->prior, $input))
			->toThrow(InvalidArgumentException::class, 'INVALID_ARGUMENT');
	}

	$events = array_map(static fn ($second) => ['time' => $second, 'status' => ST_TRIGGERA], range(1, 1000));
	expect(fn () => TholdEvaluationApi::evaluate($this->caller, $time, $this->prior + ['events' => $events], $sample))
		->toThrow(RuntimeException::class, 'UNAVAILABLE')
		->and(fn () => TholdBaselineApi::calculate($this->caller, [], 10, 20, 1, 2, -1))->toThrow(InvalidArgumentException::class)
		->and(fn () => TholdBaselineApi::calculate($this->caller, [[]], 10, 20, 1, 1, 1))->toThrow(InvalidArgumentException::class)
		->and(CactiStubs::$calls)->toBe($before);
});

it('keeps storage and rollback diagnostics out of public errors and requires insert identity', function () {
	$unavailable                              = static fn () => throw new RuntimeException('driver detail');
	CactiStubs::$configOptions['auth_method'] = 1;
	CactiStubs::willAlwaysReturn('db_fetch_cell_prepared', $unavailable);
	CactiStubs::willAlwaysReturn('db_rollback_transaction', $unavailable);
	expect(fn () => TholdThresholdApi::get($this->caller, 1))->toThrow(RuntimeException::class, 'UNAVAILABLE')
		->and(fn () => thold_api_transaction($unavailable))->toThrow(RuntimeException::class, 'UNAVAILABLE')
		->and(fn () => thold_api_insert_id())->toThrow(RuntimeException::class, 'UNAVAILABLE');
});

it('keeps notification history separate from time window counts and resets episodes on recovery', function ($values, $priorCount, $sent, $expected) {
	$definition = ['type' => 'time', 'time_hi' => 90, 'trigger' => 1, 'warning_trigger' => 2,
		'step'               => 60, 'window' => 3, 'warning_window' => 3, 'repeat_alert' => 0];
	$samples = [];

	foreach ($values as $i => $value) {
		$samples[] = ['timestamp' => ($i + 1) * 60, 'value' => $value];
	}
	$decisions = TholdSimulationApi::replay($this->caller, $definition, $this->prior, $samples);
	$last      = end($decisions);
	CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT rrd_step', 60);
	CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT COUNT(id)', $priorCount);
	CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT time FROM plugin_thold_log', time() - 60 * (cacti_sizeof($values) - 1));
	CactiStubs::willReturnFor('db_fetch_cell_prepared', 'FROM plugin_thold_log AS tl', $sent ? 1 : 0);
	$poll = ThresholdScenario::threshold(['thold_type' => 2, 'time_fail_trigger' => 1, 'time_fail_length' => 3,
		'thold_alert'                                     => $sent ? STAT_HI : 0, 'repeat_alert' => 0, 'time_hi' => 90, 'lastread' => 95])
		->alertRecipient('ops@example.org')->poll();

	expect($poll->mailCount() === 1)->toBe($expected)
		->and($last['triggered'])->toBe($expected)
		->and($last['state']['thold_fail_count'])->toBe($poll->persistedFailCounts()['alert']);
})->with([
	'continuing alert outside window'                  => [[95, 95, 95, 95], 2, true, false],
	'new breach with prior notification inside window' => [[95, 50, 95], 1, false, true]
]);

it('keeps separate alert and warning clocks and rejects invalid timestamps', function () {
	$definition = ['type' => 'time', 'time_hi' => 90, 'time_warning_hi' => 80, 'trigger' => 2, 'warning_trigger' => 1,
		'step'               => 60, 'window' => 3, 'warning_window' => 3, 'repeat_alert' => 3];
	$sample = ['timestamp' => 300, 'value' => 85];
	$first  = TholdEvaluationApi::evaluate($this->caller, $definition, $this->prior, $sample);
	$second = TholdEvaluationApi::evaluate($this->caller, $definition, $first['state'], ['timestamp' => 360, 'value' => 83]);
	expect($second['state']['last_warning'])->toBe(300)
		->and($second['state']['last_alert'])->toBe(0)
		->and(fn () => TholdEvaluationApi::evaluate($this->caller, $definition, ['last_alert' => 301] + $this->prior, $sample))
		->toThrow(InvalidArgumentException::class, 'INVALID_ARGUMENT');
});

it('keeps live baseline diagnostics consistent with the simulated bound', function ($reading, $direction, $description) {
	$definition = ['type' => 'baseline', 'bl_type' => 0, 'bl_pct_up' => 10, 'bl_pct_down' => 10, 'trigger' => 1, 'repeat_alert' => 0];
	$decision   = TholdEvaluationApi::evaluate($this->caller, $definition, $this->prior, [
		'timestamp' => 300, 'value' => $reading, 'reference' => ['MIN' => 100, 'MAX' => 100, 'AVG' => 100, 'LAST' => 100]
	]);
	$debug = $GLOBALS['debug'] ?? false;
	ob_start();

	try {
		$GLOBALS['debug'] = true;
		$poll             = ThresholdScenario::threshold(['thold_type' => 1, 'bl_ref_time_range' => 3600, 'bl_fail_trigger' => 1, 'lastread' => $reading]
			+ $definition)->referenceStatistics(100, 100, 100, 100)->poll();
	} finally {
		$GLOBALS['debug'] = $debug;
		$message          = ob_get_clean();
	}

	expect($decision['state']['thold_alert'])->toBe($direction)
		->and($poll->thold['bl_alert'])->toBe($direction)
		->and($message)->toContain($description);
})->with([
	[89, STAT_LO, 'Below baseline threshold'],
	[100, STAT_NORMAL, 'Check against baseline: OK'],
	[111, STAT_HI, 'Above baseline threshold']
]);
