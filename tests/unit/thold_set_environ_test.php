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
 * thold_set_environ() exports the threshold context that a trigger command
 * reads from its environment.
 *
 * With the notification queue on, thold_putenv() accumulates the pairs and
 * returns them instead of calling putenv(), which is what makes the function
 * observable here.
 */

function thold_test_thold_set_environ_threshold(array $overrides = []) {
		return $overrides + [
			'id'                 => 3,
			'local_data_id'      => 4,
			'local_graph_id'     => 7,
			'name_cache'         => 'CPU',
			'notes'              => '',
			'dnotes'             => 'device note',
			'external_id'        => '',
			'thold_type'         => 0,
			'thold_hi'           => 90,
			'thold_low'          => 10,
			'thold_fail_trigger' => 3,
			'time_hi'            => 80,
			'time_low'           => 20,
			'time_fail_trigger'  => 2,
			'time_fail_length'   => 300,
		];

}

function thold_test_thold_set_environ_device(array $overrides = []) {
		return $overrides + [
			'description'       => 'router1',
			'hostname'          => '10.0.0.1',
			'location'          => 'rack 4',
			'site_id'           => 1,
			'status'            => 3,
			'status_fail_date'  => '2026-01-01 00:00:00',
			'status_rec_date'   => '2026-01-02 00:00:00',
			'status_last_error' => '',
		];

}

function thold_test_thold_set_environ_environment(array $thold, array $device) {
		$pairs = thold_set_environ('', $thold, $device, 42, 7, 'traffic_in');
		$map   = [];
	
		foreach ($pairs as $pair) {
			[$name, $value] = explode('=', $pair, 2);
	
			$map[$name] = $value;
		}
	
		return $map;

}

beforeAll(function () {
		thold_load_source('includes/functions.php');
	
});

beforeEach(function () {
		CactiStubs::$configOptions['thold_notification_queue'] = 'on';
		CactiStubs::$configOptions['base_url']                 = 'http://cacti.example.org';
	
});

it('threshold and device context is exported', function () {
		$env = thold_test_thold_set_environ_environment(thold_test_thold_set_environ_threshold(), thold_test_thold_set_environ_device());

		expect($env['THOLD_ID'])->toBe('3');
		expect($env['THOLD_DESCRIPTION'])->toBe('router1');
		expect($env['THOLD_HOSTNAME'])->toBe('10.0.0.1');
		expect($env['THOLD_CURRENTVALUE'])->toBe('42');
		expect($env['THOLD_DSNAME'])->toBe('traffic_in');
		expect($env['THOLD_DEVICENOTE'])->toBe('device note');
	
});

it('each call starts from an empty environment', function () {
		thold_test_thold_set_environ_environment(thold_test_thold_set_environ_threshold(), thold_test_thold_set_environ_device());
		$env = thold_test_thold_set_environ_environment(thold_test_thold_set_environ_threshold(['id' => 9]), thold_test_thold_set_environ_device());

		expect($env['THOLD_ID'])->toBe('9');
		expect(array_keys(array_filter(array_keys($env), function ($name) {
			return $name === 'THOLD_ID';
		})))->toHaveCount(1);
	
});

it('static threshold exports its bounds and no duration', function () {
		$env = thold_test_thold_set_environ_environment(thold_test_thold_set_environ_threshold(), thold_test_thold_set_environ_device());

		expect($env['THOLD_HI'])->toBe('90');
		expect($env['THOLD_LOW'])->toBe('10');
		expect($env['THOLD_TRIGGER'])->toBe('3');
		expect($env['THOLD_DURATION'])->toBe('');
	
});

it('time based threshold exports the time bounds and a duration', function () {
		$env = thold_test_thold_set_environ_environment(thold_test_thold_set_environ_threshold(['thold_type' => 2]), thold_test_thold_set_environ_device());

		expect($env['THOLD_HI'])->toBe('80');
		expect($env['THOLD_LOW'])->toBe('20');
		expect($env['THOLD_TRIGGER'])->toBe('2');
		expect($env['THOLD_DURATION'])->not->toBe('');
	
});

it('baseline threshold exports empty bounds', function () {
		$env = thold_test_thold_set_environ_environment(thold_test_thold_set_environ_threshold(['thold_type' => 1]), thold_test_thold_set_environ_device());

		expect($env['THOLD_HI'])->toBe('');
		expect($env['THOLD_LOW'])->toBe('');
		expect($env['THOLD_TRIGGER'])->toBe('');
		expect($env['THOLD_DURATION'])->toBe('');
	
});

it('notes are tag expanded when present', function () {
		$env = thold_test_thold_set_environ_environment(thold_test_thold_set_environ_threshold(['notes' => 'see <HOSTNAME>']), thold_test_thold_set_environ_device());

		expect($env['THOLD_NOTES'])->toBe('see 10.0.0.1');
	
});

it('notes are empty when the threshold has none', function () {
		$env = thold_test_thold_set_environ_environment(thold_test_thold_set_environ_threshold(), thold_test_thold_set_environ_device());

		expect($env['THOLD_NOTES'])->toBe('');
	
});

it('external id is always exported so an earlier value cannot linger', function () {
		$env = thold_test_thold_set_environ_environment(thold_test_thold_set_environ_threshold(), thold_test_thold_set_environ_device());
		expect($env['THOLD_EXTERNAL_ID'])->toBe('');

		$env = thold_test_thold_set_environ_environment(thold_test_thold_set_environ_threshold(['external_id' => 'INC-42']), thold_test_thold_set_environ_device());
		expect($env['THOLD_EXTERNAL_ID'])->toBe('INC-42');
	
});

it('exporting directly clears variables an earlier command set', function () {
		CactiStubs::$configOptions['thold_notification_queue'] = '';
		putenv('THOLD_SUBJECT=Device down');

		try {
			thold_test_thold_set_environ_environment(thold_test_thold_set_environ_threshold(['external_id' => 'INC-42']), thold_test_thold_set_environ_device());

			expect(getenv('THOLD_SUBJECT'))->toBeFalse();
			expect(getenv('THOLD_EXTERNAL_ID'))->toBe('INC-42');
		} finally {
			thold_clear_environ();
		}
	
});

it('unknown threshold type exports an empty type name', function () {
		$env = thold_test_thold_set_environ_environment(thold_test_thold_set_environ_threshold(['thold_type' => 99]), thold_test_thold_set_environ_device());

		expect($env['THOLD_THOLDTYPE'])->toBe('');
	
});

it('graph url is exported', function () {
		$env = thold_test_thold_set_environ_environment(thold_test_thold_set_environ_threshold(), thold_test_thold_set_environ_device());

		expect($env['THOLD_URL'])->toBe('http://cacti.example.org/graph.php?local_graph_id=7');
	
});
