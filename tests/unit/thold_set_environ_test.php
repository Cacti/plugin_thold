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

/**
 * thold_set_environ() exports the threshold context that a trigger command
 * reads from its environment.
 *
 * With the notification queue on, thold_putenv() accumulates the pairs and
 * returns them instead of calling putenv(), which is what makes the function
 * observable here.
 */

function thold_set_environ_threshold(array $overrides = []) {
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

function thold_set_environ_device(array $overrides = []) {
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

function thold_set_environ_environment(array $thold, array $device) {
	$pairs = thold_set_environ('', $thold, $device, 42, 7, 'traffic_in');
	$map   = [];

	foreach ($pairs as $pair) {
		[$name, $value] = explode('=', $pair, 2);

		$map[$name] = $value;
	}

	return $map;
}

beforeAll(function (): void {
	TestCase::loadPluginSource('includes/functions.php');
});

beforeEach(function (): void {
CactiStubs::$configOptions['thold_notification_queue'] = 'on';
	CactiStubs::$configOptions['base_url']                 = 'http://cacti.example.org';
});

test('threshold and device context is exported', function (): void {
	$env = thold_set_environ_environment(thold_set_environ_threshold(), thold_set_environ_device());

	$this->assertSame('3', $env['THOLD_ID']);
	$this->assertSame('router1', $env['THOLD_DESCRIPTION']);
	$this->assertSame('10.0.0.1', $env['THOLD_HOSTNAME']);
	$this->assertSame('42', $env['THOLD_CURRENTVALUE']);
	$this->assertSame('traffic_in', $env['THOLD_DSNAME']);
	$this->assertSame('device note', $env['THOLD_DEVICENOTE']);
});

test('each call starts from an empty environment', function (): void {
	thold_set_environ_environment(thold_set_environ_threshold(), thold_set_environ_device());
	$env = thold_set_environ_environment(thold_set_environ_threshold(['id' => 9]), thold_set_environ_device());

	$this->assertSame('9', $env['THOLD_ID']);
	$this->assertCount(1, array_keys(array_filter(array_keys($env), function ($name) {
		return $name === 'THOLD_ID';
	})));
});

test('static threshold exports its bounds and no duration', function (): void {
	$env = thold_set_environ_environment(thold_set_environ_threshold(), thold_set_environ_device());

	$this->assertSame('90', $env['THOLD_HI']);
	$this->assertSame('10', $env['THOLD_LOW']);
	$this->assertSame('3', $env['THOLD_TRIGGER']);
	$this->assertSame('', $env['THOLD_DURATION']);
});

test('time based threshold exports the time bounds and aduration', function (): void {
	$env = thold_set_environ_environment(thold_set_environ_threshold(['thold_type' => 2]), thold_set_environ_device());

	$this->assertSame('80', $env['THOLD_HI']);
	$this->assertSame('20', $env['THOLD_LOW']);
	$this->assertSame('2', $env['THOLD_TRIGGER']);
	$this->assertNotSame('', $env['THOLD_DURATION']);
});

test('baseline threshold exports empty bounds', function (): void {
	$env = thold_set_environ_environment(thold_set_environ_threshold(['thold_type' => 1]), thold_set_environ_device());

	$this->assertSame('', $env['THOLD_HI']);
	$this->assertSame('', $env['THOLD_LOW']);
	$this->assertSame('', $env['THOLD_TRIGGER']);
	$this->assertSame('', $env['THOLD_DURATION']);
});

test('notes are tag expanded when present', function (): void {
	$env = thold_set_environ_environment(thold_set_environ_threshold(['notes' => 'see <HOSTNAME>']), thold_set_environ_device());

	$this->assertSame('see 10.0.0.1', $env['THOLD_NOTES']);
});

test('notes are empty when the threshold has none', function (): void {
	$env = thold_set_environ_environment(thold_set_environ_threshold(), thold_set_environ_device());

	$this->assertSame('', $env['THOLD_NOTES']);
});

test('external id is always exported so an earlier value cannot linger', function (): void {
	$env = thold_set_environ_environment(thold_set_environ_threshold(), thold_set_environ_device());
	$this->assertSame('', $env['THOLD_EXTERNAL_ID']);

	$env = thold_set_environ_environment(thold_set_environ_threshold(['external_id' => 'INC-42']), thold_set_environ_device());
	$this->assertSame('INC-42', $env['THOLD_EXTERNAL_ID']);
});

test('exporting directly clears variables an earlier command set', function (): void {
	CactiStubs::$configOptions['thold_notification_queue'] = '';
	putenv('THOLD_SUBJECT=Device down');

	try {
		thold_set_environ_environment(thold_set_environ_threshold(['external_id' => 'INC-42']), thold_set_environ_device());

		$this->assertFalse(getenv('THOLD_SUBJECT'));
		$this->assertSame('INC-42', getenv('THOLD_EXTERNAL_ID'));
	} finally {
		thold_clear_environ();
	}
});

test('unknown threshold type exports an empty type name', function (): void {
	$env = thold_set_environ_environment(thold_set_environ_threshold(['thold_type' => 99]), thold_set_environ_device());

	$this->assertSame('', $env['THOLD_THOLDTYPE']);
});

test('graph url is exported', function (): void {
	$env = thold_set_environ_environment(thold_set_environ_threshold(), thold_set_environ_device());

	$this->assertSame('http://cacti.example.org/graph.php?local_graph_id=7', $env['THOLD_URL']);
});
