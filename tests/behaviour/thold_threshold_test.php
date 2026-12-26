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

require_once dirname(__DIR__) . '/fixtures/mcp-contract.php';

beforeAll(function () {
	thold_test_load(dirname(__DIR__, 2) . '/includes/functions.php');
	thold_test_load(dirname(__DIR__, 2) . '/includes/TholdThreshold.php');
	thold_test_load_always(dirname(__DIR__, 2) . '/includes/arrays.php');
});

beforeEach(function () {
	$this->settings = [
		'thold_hi'        => '90', 'thold_low' => '10', 'thold_warning_hi' => '80', 'thold_warning_low' => '20',
		'trigger'         => 2, 'warning_trigger' => 2, 'repeat_alert' => 3,
		'notify_restoral' => true
	];
	$this->normal = ['thold_alert' => 0, 'thold_fail_count' => 0, 'thold_warning_fail_count' => 0];

	$this->samples = static function (array $values): array {
		$samples = [];

		foreach ($values as $i => $value) {
			$samples[] = ['timestamp' => 300 * $i, 'value' => $value];
		}

		return $samples;
	};
});

describe('reading a threshold', function () {
	beforeEach(function () {
		$this->row = [
			'local_graph_id'     => '41', 'thold_type' => '0', 'data_type' => '0', 'cdef' => '0',
			'thold_hi'           => '90', 'thold_low' => '10', 'thold_warning_hi' => '80', 'thold_warning_low' => null,
			'thold_fail_trigger' => '', 'thold_warning_fail_trigger' => '4', 'repeat_alert' => '3', 'restored_alert' => 'on',
			'thold_alert'        => '2', 'thold_fail_count' => '5', 'thold_warning_fail_count' => '0'
		];
		CactiStubs::$configOptions['auth_method']   = 1;
		CactiStubs::$configOptions['alert_trigger'] = '2';
		CactiStubs::$allowedGraphs                  = [41];
		CactiStubs::willAlwaysReturn('db_fetch_cell_prepared', 13);
		CactiStubs::willAlwaysReturn('is_realm_allowed', true);
	});

	it('returns what a poll would use, as the account given', function () {
		$_SESSION['sess_user_id'] = 1;
		CactiStubs::willReturn('db_fetch_assoc_prepared', [$this->row]);
		$result = TholdThreshold::get(25, 127);

		expect($result->error)->toBeNull()
			->and($result->settings)->toBe([
				'thold_hi'        => '90', 'thold_low' => '10', 'thold_warning_hi' => '80', 'thold_warning_low' => '',
				'trigger'         => 2, 'warning_trigger' => 4, 'repeat_alert' => 3,
				'notify_restoral' => false
			])
			->and($result->state)->toBe(['thold_alert' => 2, 'thold_fail_count' => 5, 'thold_warning_fail_count' => 0])
			->and(CactiStubs::callsTo('is_graph_allowed')[0]['params'])->toBe([41, 25])
			->and(CactiStubs::callsTo('is_realm_allowed')[0]['params'])->toBe([113, 25])
			->and(TholdThreshold::replay($result->settings, [['timestamp' => 1, 'value' => 50]], $result->state)->error)->toBeNull();
	});

	it('refuses an account without access before reading the threshold', function (Closure $change) {
		$change();
		$result = TholdThreshold::get(25, 127);
		expect($result->error)->toBe('access_denied')
			->and($result->settings)->toBeNull()
			->and(CactiStubs::callsTo('db_fetch_assoc_prepared'))->toBe([]);
	})->with([
		'no realm'           => [fn () => CactiStubs::willAlwaysReturn('is_realm_allowed', false)],
		'disabled account'   => [fn () => CactiStubs::willReturnFor('db_fetch_cell_prepared', 'FROM user_auth', '')],
		'authentication off' => [function () {
			CactiStubs::$configOptions['auth_method'] = 0;
		}]
	]);

	it('gives a code for a threshold it cannot return', function (mixed $rows, string $error) {
		CactiStubs::willReturn('db_fetch_assoc_prepared', is_array($rows) && $rows ? [$rows + $this->row] : $rows);
		$result = TholdThreshold::get(25, 127);
		expect($result->error)->toBe($error)->and($result->settings)->toBeNull()->and($result->state)->toBeNull();
	})->with([
		'missing'         => [[], 'not_found'],
		'graph not shown' => [['local_graph_id' => '12'], 'not_found'],
		'baseline'        => [['thold_type' => '1'], 'unsupported_threshold'],
		'time based'      => [['thold_type' => '2'], 'unsupported_threshold'],
		'limits by CDEF'  => [['data_type' => '1', 'cdef' => '7'], 'unsupported_threshold'],
		'failed query'    => [false, 'read_failed']
	]);

	it('rejects an ID that cannot exist', function () {
		expect(TholdThreshold::get(0, 127)->error)->toBe('invalid_request')
			->and(TholdThreshold::get(25, 0)->error)->toBe('invalid_request');
	});
});

describe('replaying readings', function () {
	it('makes the decisions and sends the notifications a live poll does', function (array $values, array $change, array $start = []) {
		$settings = $change + $this->settings;
		$state    = $start + $this->normal;
		$replay   = TholdThreshold::replay($settings, ($this->samples)($values), $state);
		$sent     = [ST_NOTIFYAL => 'alert', ST_NOTIFYRA => 'alert', ST_NOTIFYWA => 'warning', ST_NOTIFYRAW => 'warning',
			ST_NOTIFYAW             => 'alert_to_warning', ST_NOTIFYRS => 'restoral'];
		expect($replay->error)->toBeNull()->and($replay->steps)->toHaveCount(count($values));

		foreach ($values as $i => $value) {
			CactiStubs::reset();
			$poll = ThresholdScenario::threshold($state + [
				'lastread'           => $value ?? 'U',
				'thold_fail_trigger' => $settings['trigger'], 'thold_warning_fail_trigger' => $settings['warning_trigger'],
				'restored_alert'     => $settings['notify_restoral'] ? '' : 'on'
			] + $settings)->alertRecipient('ops@example.org')->poll();

			$counts = $poll->persistedFailCounts();
			$state  = [
				'thold_alert'              => $poll->persistedAlertState() ?? $state['thold_alert'],
				'thold_fail_count'         => $counts['alert'] ?? $state['thold_fail_count'],
				'thold_warning_fail_count' => $counts['warning'] ?? $state['thold_warning_fail_count']
			];
			$logged = array_values(array_intersect($poll->logStatuses(), array_keys($sent)));

			expect($replay->steps[$i]['state'])->toBe($state, "State after reading $i")
				->and($replay->steps[$i]['notification'])->toBe($logged ? $sent[$logged[0]] : null, "Notification for reading $i")
				->and($replay->steps[$i]['repeat'])->toBe((bool) array_intersect($logged, [ST_NOTIFYRA, ST_NOTIFYRAW]), "Repeat for reading $i");
		}

		expect($replay->state)->toBe($state);
	})->with([
		'alert, repeat and restoral'          => [[95, 95, 95, 95, 95, 95, 50, 50], []],
		'low alert'                           => [[5, 5, 50], []],
		'warning, repeat and restoral'        => [[85, 85, 85, 15, 50], []],
		'alert eases to a warning'            => [[95, 95, 85, 85, 85, 50], []],
		'alert eases and returns to normal'   => [[95, 95, 85, 50], []],
		'alert takes over from a warning'     => [[85, 85, 95, 95, 50], ['trigger' => 1]],
		'later warning follows an alert'      => [[95, 85, 50], ['trigger' => 1, 'warning_trigger' => 1]],
		'eased after the warning was counted' => [[95, 85, 85, 85], ['trigger' => 1, 'warning_trigger' => 3, 'repeat_alert' => 0]],
		'eased with a warning count left'     => [[85, 85, 50], ['repeat_alert' => 0], ['thold_alert' => 2, 'thold_fail_count' => 2, 'thold_warning_fail_count' => 2]],
		'readings on the limits'              => [[90, 80, 20, 10], ['trigger' => 1, 'warning_trigger' => 1]],
		'missing readings'                    => [[95, null, 95, null, 50], []],
		'no restoral wanted'                  => [[95, 95, 50], ['notify_restoral' => false]],
		'a limit of zero'                     => [[-1, -1, 5], ['thold_low' => '0', 'thold_warning_low' => '']],
		'never long enough'                   => [[95, 50, 95, 50], []]
	]);

	it('holds the counts and sends nothing during maintenance, like a live poll', function () {
		$sample = ['timestamp' => 1, 'value' => 95, 'maintenance' => true];
		$state  = ['thold_alert' => 2, 'thold_fail_count' => 2] + $this->normal;
		$replay = TholdThreshold::replay($this->settings, [$sample, ['timestamp' => 2, 'value' => 50] + $sample], $state);
		expect(array_column($replay->steps, 'notification'))->toBe([null, null])
			->and($replay->steps[0]['state'])->toBe($state)
			->and($replay->state)->toBe($this->normal);

		$poll = ThresholdScenario::threshold($state + ['lastread' => 95, 'thold_fail_trigger' => 2] + $this->settings)->inMaintenance()->poll();
		expect($poll->persistedFailCounts()['alert'])->toBe(2)->and($poll->mailCount())->toBe(0);

		// The warning has lasted long enough to take over, but maintenance holds its message back.
		$eased = TholdThreshold::replay($this->settings, [['timestamp' => 1, 'value' => 85, 'maintenance' => true]],
			['thold_alert' => 2, 'thold_fail_count' => 2, 'thold_warning_fail_count' => 2]);
		expect($eased->steps[0]['level'])->toBe('warning')->and($eased->steps[0]['notification'])->toBeNull();
	});

	it('carries on from the state another replay returned, without touching Cacti', function () {
		$samples = ($this->samples)([95, 95, 85, 85, null, 50]);
		$before  = CactiStubs::$calls;
		$whole   = TholdThreshold::replay($this->settings, $samples);
		$first   = TholdThreshold::replay($this->settings, array_slice($samples, 0, 3));
		$second  = TholdThreshold::replay($this->settings, array_slice($samples, 3), $first->state);
		expect([...$first->steps, ...$second->steps])->toBe($whole->steps)
			->and(CactiStubs::$calls)->toBe($before);
	});

	it('accepts a few settings and no readings', function () {
		expect(array_column(TholdThreshold::replay(['thold_hi' => 5], ($this->samples)([6, '4.5', 1]))->steps, 'notification'))->toBe(['alert', 'restoral', null])
			->and(TholdThreshold::replay(['thold_hi' => 5], [])->state)->toBe($this->normal);
	});

	it('rejects what a threshold or poll could not have', function (array $settings, mixed $sample, array $state) {
		$result = TholdThreshold::replay($settings + $this->settings, [['timestamp' => 5, 'value' => 1], $sample], $state);
		expect($result->error)->toBe('invalid_request')->and($result->steps)->toBe([])->and($result->state)->toBeNull();
	})->with([
		'limit that is text'    => [['thold_hi' => 'high'], ['timestamp' => 6, 'value' => 1], []],
		'limit without end'     => [['thold_hi' => INF], ['timestamp' => 6, 'value' => 1], []],
		'negative trigger'      => [['trigger' => -1], ['timestamp' => 6, 'value' => 1], []],
		'trigger as text'       => [['warning_trigger' => '2'], ['timestamp' => 6, 'value' => 1], []],
		'restoral as text'      => [['notify_restoral' => 'on'], ['timestamp' => 6, 'value' => 1], []],
		'setting with a typo'   => [['tholdhi' => 5], ['timestamp' => 6, 'value' => 1], []],
		'unknown alert state'   => [[], ['timestamp' => 6, 'value' => 1], ['thold_alert' => 3]],
		'negative count'        => [[], ['timestamp' => 6, 'value' => 1], ['thold_fail_count' => -1]],
		'state with a typo'     => [[], ['timestamp' => 6, 'value' => 1], ['count' => 1]],
		'same time twice'       => [[], ['timestamp' => 5, 'value' => 1], []],
		'time as text'          => [[], ['timestamp' => '6', 'value' => 1], []],
		'no value'              => [[], ['timestamp' => 6], []],
		'value that is text'    => [[], ['timestamp' => 6, 'value' => 'U'], []],
		'value not a number'    => [[], ['timestamp' => 6, 'value' => NAN], []],
		'maintenance as number' => [[], ['timestamp' => 6, 'value' => 1, 'maintenance' => 1], []],
		'sample with a typo'    => [[], ['timestamp' => 6, 'value' => 1, 'maint' => true], []],
		'sample not an array'   => [[], 6, []]
	]);

	it('limits the number of readings and wants them as a list', function () {
		$samples = ($this->samples)(array_fill(0, 1001, 1));
		expect(TholdThreshold::replay($this->settings, $samples)->error)->toBe('invalid_request')
			->and(TholdThreshold::replay($this->settings, array_slice($samples, 1))->steps)->toHaveCount(1000)
			->and(TholdThreshold::replay($this->settings, ['a' => $samples[0]])->error)->toBe('invalid_request');
	});
});

describe('the Hi / Low decision for a handler run on its own', function () {
	it('is the one the poll stored, or a fresh one from the threshold row', function () {
		$row     = ['lastread' => '95', 'thold_hi' => '90', 'thold_low' => '', 'thold_warning_hi' => '', 'thold_warning_low' => '',
			'thold_alert' => 0, 'thold_fail_count' => 1, 'thold_warning_fail_count' => 0, 'repeat_alert' => 0];
		$context = ['trigger' => 2, 'warning_trigger' => 2];
		$fresh   = thold_hilow_decision($row, 2, 2, false);

		expect($fresh['level'])->toBe('alert')->and($fresh['notify'])->toBeTrue()
			->and(thold_hilow_step($row, $context, false))->toBe($fresh)
			->and(thold_hilow_step($row, $context + ['decision' => ['level' => 'stored']], false))->toBe(['level' => 'stored']);
	});
});

describe('the replay_threshold.php command', function () {
	beforeEach(function () {
		// Run the real command and decisions beside stand-ins for Cacti and the stored threshold.
		$this->root = sys_get_temp_dir() . '/thold-replay-' . bin2hex(random_bytes(4));
		$plugin     = dirname(__DIR__, 2);
		mkdir($this->root . '/include', 0700, true);
		mkdir($this->root . '/plugins/thold/cli', 0700, true);
		mkdir($this->root . '/plugins/thold/includes', 0700);
		$this->files = [
			'include/cli_check.php'                      => "<?php const COPYRIGHT_YEARS = '2026';
				function cacti_sizeof(\$array) { return is_array(\$array) ? sizeof(\$array) : 0; }
				\$settings = ['general' => []];
				function read_config_option(\$name) {
					// Cacti looks for defaults in this global, so the command must leave it alone.
					if (\$GLOBALS['settings'] !== ['general' => []]) { throw new Error('The command changed \$settings'); }
					return \$name === 'auth_method' ? 1 : 2;
				}
				function db_fetch_cell_prepared(\$sql, \$params) { return 1; }
				function is_realm_allowed(\$realm, \$user) { return \$user === 25; }
				function is_graph_allowed(\$graph, \$user) { return true; }
				function db_fetch_assoc_prepared(\$sql, \$params) { return [['local_graph_id' => 1, 'thold_type' => 0, 'data_type' => 0, 'cdef' => 0,
					'thold_hi' => '90', 'thold_low' => '', 'thold_warning_hi' => '', 'thold_warning_low' => '', 'thold_fail_trigger' => '2',
					'thold_warning_fail_trigger' => '', 'repeat_alert' => 0, 'restored_alert' => '', 'thold_alert' => 2, 'thold_fail_count' => 2,
					'thold_warning_fail_count' => 0]]; }",
			'plugins/thold/INFO'                         => "[info]\nversion = 9.9\n",
			'plugins/thold/cli/replay_threshold.php'     => file_get_contents($plugin . '/cli/replay_threshold.php'),
			'plugins/thold/includes/TholdThreshold.php'  => file_get_contents($plugin . '/includes/TholdThreshold.php'),
			'plugins/thold/includes/constants.php'       => file_get_contents($plugin . '/includes/constants.php'),
			'plugins/thold/includes/evaluate.php'        => file_get_contents($plugin . '/includes/evaluate.php'),
			'plugins/thold/includes/evaluate_hilow.php'  => file_get_contents($plugin . '/includes/evaluate_hilow.php'),
			'plugins/thold/includes/mcp.php'             => file_get_contents($plugin . '/includes/mcp.php')
		];

		foreach ($this->files as $name => $source) {
			file_put_contents($this->root . '/' . $name, $source);
		}

		$this->run = function (array $arguments, string $input = ''): array {
			$process = proc_open([PHP_BINARY, $this->root . '/plugins/thold/cli/replay_threshold.php', ...$arguments],
				[0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
			fwrite($pipes[0], $input);
			fclose($pipes[0]);
			$output = stream_get_contents($pipes[1]);
			$errors = stream_get_contents($pipes[2]);

			return [proc_close($process), $output, $errors];
		};
	});

	afterEach(function () {
		foreach (array_keys($this->files) as $name) {
			unlink($this->root . '/' . $name);
		}

		foreach (['plugins/thold/cli', 'plugins/thold/includes', 'plugins/thold', 'plugins', 'include', ''] as $directory) {
			rmdir($this->root . '/' . $directory);
		}
	});

	it('replays proposed limits from the readings of rrdtool fetch or a list', function () {
		$input = "# traffic\n\n100: 9.5e+01\n400: -nan\n700,95\n1000 95 maintenance\n1300, 50\n";
		expect(($this->run)(['--high=90', '--trigger=2'], $input))->toBe([0, implode(PHP_EOL, [
			"time\tvalue\tlevel\talert_count\twarning_count\tnotification",
			"100\t9.5e+01\talert\t1\t0\t-",
			"400\tU\tmissing\t1\t0\t-",
			"700\t95\talert\t2\t0\talert",
			"1000\t95\talert\t2\t0\t-",
			"1300\t50\tnormal\t0\t0\trestoral"
		]) . PHP_EOL, '']);
	});

	it('starts from a stored threshold, with or without its state', function () {
		$stored = ['--user-id=25', '--threshold-id=7'];
		expect(($this->run)($stored, "1,95\n2,50\n")[1])->toContain("1\t95\talert\t1\t0\t-")->toContain("2\t50\tnormal\t0\t0\t-")
			->and(($this->run)([...$stored, '--current-state'], "1,50\n")[1])->toContain("1\t50\tnormal\t0\t0\trestoral")
			->and(($this->run)([...$stored, '--high=', '--low=60'], "1,95\n2,50\n")[1])->toContain("1\t95\tnormal")->toContain("2\t50\talert")
			->and(($this->run)([...$stored, '--current-state', '--repeat=3'], "1,95\n")[1])->toContain("1\t95\talert\t3\t0\talert (repeat)")
			->and(($this->run)(['--user-id=26', '--threshold-id=7'])[2])->toContain('access_denied');
	});

	it('stops on a mistake instead of replaying something else', function (array $arguments, string $input, string $error) {
		[$status, $output, $errors] = ($this->run)($arguments, $input);
		expect($status)->toBe(1)->and($output)->toBe('')->and($errors)->toContain($error);
	})->with([
		'nothing to try'       => [[], '', 'at least one limit'],
		'mistyped setting'     => [['--high=90', '--triger=2'], '', '--triger=2'],
		'setting given twice'  => [['--high=90', '--high=80'], '', '--high=80'],
		'missing value'        => [['--high'], '', '--high'],
		'limit that is text'   => [['--high=lots'], '', '--high needs a number'],
		'trigger with a point' => [['--high=90', '--trigger=1.5'], '', '--trigger needs a whole number'],
		'negative trigger'     => [['--high=90', '--trigger=-1'], '', 'invalid_request'],
		'threshold, no user'   => [['--threshold-id=7'], '', 'go together'],
		'state, no threshold'  => [['--high=90', '--current-state'], '', '--current-state needs'],
		'empty file name'       => [['--high=90', '--samples='], '', '--samples needs a file name'],
		'file not there'       => [['--high=90', '--samples=/nonexistent/readings'], '', 'Cannot read'],
		'line without a value' => [['--high=90'], "1,2\n3\n", 'Line 2'],
		'value that is text'   => [['--high=90'], "1,high\n", 'on line 1'],
		'time going back'      => [['--high=90'], "5,1\n4,1\n", 'on line 2'],
		'too many readings'    => [['--high=90'], implode("\n", array_map(static fn ($i) => "$i,1", range(1, 1001))), 'more than 1000']
	]);

	it('prints its usage and version', function () {
		[$status, $help] = ($this->run)(['--help']);
		expect($status)->toBe(0)->and($help)->toContain('usage: replay_threshold.php')
			->and(($this->run)(['--version'])[1])->toBe('Thold Replay Utility, Version 9.9, 2026' . PHP_EOL);
	});
});
