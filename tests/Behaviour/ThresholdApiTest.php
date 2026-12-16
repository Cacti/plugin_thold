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
	expect(thold_api_capabilities()['version'])->toBe(1)
		->and(thold_api_capabilities()['operations'])->toContain('hilow.get', 'hilow.evaluate', 'hilow.replay', 'samples.submit', 'events.history');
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
