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
 * thold_expand_string() resolves the |pipe| tokens, which come from the data
 * query cache rather than from the threshold row.
 *
 * These values are device-supplied, which is why trigger commands expand them
 * before the <TAG> escaping rather than after.
 */

function thold_test_thold_expand_string_thresholdData(array $overrides = []) {
		return $overrides + [
			'local_graph_id'    => 7,
			'local_data_id'     => 4,
			'data_source_name'  => 'traffic_in',
			'thold_template_id' => 0,
		];

}

function thold_test_thold_expand_string_graphExists() {
		CactiStubs::willReturn('db_fetch_row_prepared', [
			'id'            => 7,
			'host_id'       => 2,
			'snmp_query_id' => 3,
			'snmp_index'    => '1',
		]);

}

beforeAll(function () {
		thold_load_source('includes/functions.php');
	
});

it('shell mode escapes the top level host token for the request device', function () {
		$malicious = "10.0.0.1'; touch /tmp/pwned; echo '";

		$fixtureDir = sys_get_temp_dir() . '/thold-variables-' . uniqid();
		mkdir($fixtureDir, 0777, true);
		file_put_contents($fixtureDir . '/variables.php', "<?php\n\$device_id = 5;\n");

		$originalLibraryPath               = $GLOBALS['config']['library_path'];
		$GLOBALS['config']['library_path'] = $fixtureDir;

		// No graph found for this threshold: db_fetch_row_prepared's first
		// call is the graph_local lookup, its second is thold_substitute_host_data()'s
		// own host lookup.
		CactiStubs::willReturn('db_fetch_row_prepared', []);
		CactiStubs::willReturn('db_fetch_row_prepared', ['hostname' => $malicious]);

		try {
			$result = thold_expand_string(thold_test_thold_expand_string_thresholdData(), 'alert |host_management_ip|', true);
		} finally {
			$GLOBALS['config']['library_path'] = $originalLibraryPath;
			unlink($fixtureDir . '/variables.php');
			rmdir($fixtureDir);
		}

		expect($result)->toBe('alert ' . escapeshellarg($malicious));
	
});

it('host token falls back to the thresholds device', function () {
		CactiStubs::willReturn('db_fetch_row_prepared', []);
		CactiStubs::willReturn('db_fetch_row_prepared', ['hostname' => '192.0.2.9']);

		expect(thold_expand_string(thold_test_thold_expand_string_thresholdData(['host_id' => 9791]), 'alert |host_management_ip|'))->toBe('alert 192.0.2.9');
	
});

it('graph title token is resolved', function () {
		thold_test_thold_expand_string_graphExists();

		expect(thold_expand_string(thold_test_thold_expand_string_thresholdData(), '|graph_title|'))->toBe('Traffic - eth0');
	
});

it('data source name token is resolved', function () {
		thold_test_thold_expand_string_graphExists();

		expect(thold_expand_string(thold_test_thold_expand_string_thresholdData(), '|data_source_name|'))->toBe('traffic_in');
	
});

it('data source description token is resolved from the database', function () {
		thold_test_thold_expand_string_graphExists();
		CactiStubs::willReturn('db_fetch_cell_prepared', 'Router - Traffic');

		expect(thold_expand_string(thold_test_thold_expand_string_thresholdData(), '|data_source_description|'))->toBe('Router - Traffic');
	
});

it('text is passed through expand title for data query tokens', function () {
		thold_test_thold_expand_string_graphExists();
		CactiStubs::willReturn('expand_title', 'alert eth0');

		expect(thold_expand_string(thold_test_thold_expand_string_thresholdData(), 'alert |query_ifName|'))->toBe('alert eth0');
		expect(CactiStubs::callsTo('expand_title'))->not->toBeEmpty();
	
});

it('interface speed falls back to the configured default when unknown', function () {
		thold_test_thold_expand_string_graphExists();
		CactiStubs::$configOptions['thold_empty_if_speed_default'] = '1000000000';
		CactiStubs::willReturn('db_fetch_cell_prepared', '');

		$result = thold_expand_string(thold_test_thold_expand_string_thresholdData(), '|query_ifHighSpeed|');

		expect($result)->not->toContain('|query_ifHighSpeed|');
	
});

it('unthrottled interface speed falls back to the configured default when unknown', function () {
		thold_test_thold_expand_string_graphExists();
		CactiStubs::$configOptions['thold_empty_if_speed_default'] = '1000000000';
		CactiStubs::willReturn('db_fetch_cell_prepared', '');

		$result = thold_expand_string(thold_test_thold_expand_string_thresholdData(), '|query_ifSpeed|');

		expect($result)->not->toContain('|query_ifSpeed|');
	
});

it('text is returned unchanged when the graph is missing', function () {
		CactiStubs::willReturn('db_fetch_row_prepared', []);

		expect(thold_expand_string(thold_test_thold_expand_string_thresholdData(), 'static text'))->toBe('static text');
	
});

it('empty string falls back to the expanded template suggested name', function () {
		thold_test_thold_expand_string_graphExists();
		CactiStubs::willReturn('db_fetch_cell_prepared', 'Suggested |data_source_name|');

		$result = thold_expand_string(thold_test_thold_expand_string_thresholdData(['thold_template_id' => 5]), '');

		expect($result)->toBe('Suggested traffic_in');
	
});

it('surrounding whitespace is trimmed', function () {
		CactiStubs::willReturn('db_fetch_row_prepared', []);

		expect(thold_expand_string(thold_test_thold_expand_string_thresholdData(), '  alert  '))->toBe('alert');
	
});

it('shell mode escapes host token values', function () {
		CactiStubs::willReturn('db_fetch_row_prepared', [
			'id'            => 7,
			'host_id'       => 2,
			'snmp_query_id' => '0',
			'snmp_index'    => '',
		]);

		$malicious = "evil'; touch /tmp/pwned; echo '";
		CactiStubs::willReturn('substitute_host_data', $malicious);

		$result = thold_expand_string(thold_test_thold_expand_string_thresholdData(), 'alert |host_description|', true);

		expect($result)->toBe('alert ' . escapeshellarg($malicious));
	
});

it('shell mode resolves host tokens through snmp query data when a graph query is attached', function () {
		thold_test_thold_expand_string_graphExists();

		$malicious = "evil'; touch /tmp/pwned; echo '";
		CactiStubs::willReturn('substitute_snmp_query_data', $malicious);

		$result = thold_expand_string(thold_test_thold_expand_string_thresholdData(), 'alert |host_description|', true);

		expect($result)->toBe('alert ' . escapeshellarg($malicious));
		expect(CactiStubs::callsTo('substitute_snmp_query_data'))->not->toBeEmpty();
	
});

it('non shell mode leaves host token values unescaped', function () {
		thold_test_thold_expand_string_graphExists();
		CactiStubs::willReturn('expand_title', 'alert eth0');

		expect(thold_expand_string(thold_test_thold_expand_string_thresholdData(), 'alert |query_ifName|', false))->toBe('alert eth0');
	
});

it('shell mode does not re substitute a host token literal inside another value', function () {
		CactiStubs::willReturn('db_fetch_row_prepared', [
			'id'            => 7,
			'host_id'       => 2,
			'snmp_query_id' => '0',
			'snmp_index'    => '',
		]);

		$malicious = "'; touch /tmp/pwned; echo '";
		CactiStubs::willReturn('substitute_host_data', '|host_bar|');
		CactiStubs::willReturn('substitute_host_data', $malicious);

		$result = thold_expand_string(thold_test_thold_expand_string_thresholdData(), 'cmd |host_foo| |host_bar|', true);

		expect($result)->toBe('cmd ' . escapeshellarg('|host_bar|') . ' ' . escapeshellarg($malicious));
	
});

it('shell mode does not re substitute a direct token literal inside another value', function () {
		thold_test_thold_expand_string_graphExists();

		$malicious = "'; touch /tmp/pwned; echo '";
		CactiStubs::willReturn('get_graph_title', '|data_source_name|');
		CactiStubs::willReturn('db_fetch_cell_prepared', $malicious);

		$result = thold_expand_string(
			thold_test_thold_expand_string_thresholdData(['data_source_name' => $malicious]),
			'cmd |graph_title| |data_source_description|',
			true
		);

		expect($result)->toBe('cmd ' . escapeshellarg('|data_source_name|') . ' ' . escapeshellarg($malicious));
	
});

it('shell mode does not re substitute across phases', function () {
		CactiStubs::willReturn('db_fetch_row_prepared', [
			'id'            => 7,
			'host_id'       => 2,
			'snmp_query_id' => '0',
			'snmp_index'    => '',
		]);

		$malicious = "'; touch /tmp/pwned; echo '";
		CactiStubs::willReturn('substitute_host_data', '|data_source_name|');

		$result = thold_expand_string(
			thold_test_thold_expand_string_thresholdData(['data_source_name' => $malicious]),
			'cmd |host_description|',
			true
		);

		expect($result)->toBe('cmd ' . escapeshellarg('|data_source_name|'));
	
});
