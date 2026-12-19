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
 * thold_expand_string() resolves the |pipe| tokens, which come from the data
 * query cache rather than from the threshold row.
 *
 * These values are device-supplied, which is why trigger commands expand them
 * before the <TAG> escaping rather than after.
 */
beforeAll(function (): void {
	TestCase::loadPluginSource('includes/functions.php');
});

function expand_string_threshold_data(array $overrides = []): array {
	return $overrides + [
		'local_graph_id'    => 7,
		'local_data_id'     => 4,
		'data_source_name'  => 'traffic_in',
		'thold_template_id' => 0,
	];
}

function expand_string_graph_exists(): void {
	CactiStubs::willReturn('db_fetch_row_prepared', [
		'id'            => 7,
		'host_id'       => 2,
		'snmp_query_id' => 3,
		'snmp_index'    => '1',
	]);
}

describe('thold_expand_string()', function (): void {
	/*
	 * Outside the per-graph SNMP substitution below (no graph found for this
	 * threshold), a |host_management_ip| token is still resolved against
	 * whatever device the current request is for. Real Cacti's
	 * lib/variables.php sets $device_id as a side effect of the include()
	 * inside thold_expand_string(), so this points library_path at a
	 * one-off fixture that does the same, rather than the shared
	 * tests/fixtures/cacti-lib one every other test here uses - which
	 * every other test in this file has typically already include_once()'d
	 * by the time this runs, so reusing it would silently no-op.
	 */
	it('escapes the top-level host token for the request device in shell mode', function (): void {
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
			$result = thold_expand_string(expand_string_threshold_data(), 'alert |host_management_ip|', true);
		} finally {
			$GLOBALS['config']['library_path'] = $originalLibraryPath;
			unlink($fixtureDir . '/variables.php');
			rmdir($fixtureDir);
		}

		expect($result)->toBe('alert ' . escapeshellarg($malicious));
	});

	/*
	 * Without a graph, |host_management_ip| resolves against the threshold's
	 * own device (#979). $device_id was never set in real Cacti, so the token
	 * was left in place with an undefined variable warning.
	 */
	it('falls back to the threshold device for host tokens', function (): void {
		CactiStubs::willReturn('db_fetch_row_prepared', []);
		CactiStubs::willReturn('db_fetch_row_prepared', ['hostname' => '192.0.2.9']);

		expect(thold_expand_string(expand_string_threshold_data(['host_id' => 9791]), 'alert |host_management_ip|'))
			->toBe('alert 192.0.2.9');
	});

	it('resolves the graph title token', function (): void {
		expand_string_graph_exists();

		expect(thold_expand_string(expand_string_threshold_data(), '|graph_title|'))->toBe('Traffic - eth0');
	});

	it('resolves the data source name token', function (): void {
		expand_string_graph_exists();

		expect(thold_expand_string(expand_string_threshold_data(), '|data_source_name|'))->toBe('traffic_in');
	});

	it('resolves the data source description token from the database', function (): void {
		expand_string_graph_exists();
		CactiStubs::willReturn('db_fetch_cell_prepared', 'Router - Traffic');

		expect(thold_expand_string(expand_string_threshold_data(), '|data_source_description|'))
			->toBe('Router - Traffic');
	});

	it('passes text through expand_title for data query tokens', function (): void {
		expand_string_graph_exists();
		CactiStubs::willReturn('expand_title', 'alert eth0');

		expect(thold_expand_string(expand_string_threshold_data(), 'alert |query_ifName|'))->toBe('alert eth0')
			->and(CactiStubs::callsTo('expand_title'))->not->toBeEmpty();
	});

	it('falls back to the configured default when interface speed is unknown', function (): void {
		expand_string_graph_exists();
		CactiStubs::$configOptions['thold_empty_if_speed_default'] = '1000000000';
		CactiStubs::willReturn('db_fetch_cell_prepared', '');

		$result = thold_expand_string(expand_string_threshold_data(), '|query_ifHighSpeed|');

		expect($result)->not->toContain('|query_ifHighSpeed|');
	});

	it('falls back to the configured default when unthrottled interface speed is unknown', function (): void {
		expand_string_graph_exists();
		CactiStubs::$configOptions['thold_empty_if_speed_default'] = '1000000000';
		CactiStubs::willReturn('db_fetch_cell_prepared', '');

		$result = thold_expand_string(expand_string_threshold_data(), '|query_ifSpeed|');

		expect($result)->not->toContain('|query_ifSpeed|');
	});

	it('returns text unchanged when the graph is missing', function (): void {
		CactiStubs::willReturn('db_fetch_row_prepared', []);

		expect(thold_expand_string(expand_string_threshold_data(), 'static text'))->toBe('static text');
	});

	/*
	 * An empty template falls back to the threshold template's suggested name,
	 * which is itself a token string and gets expanded in turn.
	 */
	it('falls back to the expanded template suggested name for an empty string', function (): void {
		expand_string_graph_exists();
		CactiStubs::willReturn('db_fetch_cell_prepared', 'Suggested |data_source_name|');

		$result = thold_expand_string(expand_string_threshold_data(['thold_template_id' => 5]), '');

		expect($result)->toBe('Suggested traffic_in');
	});

	it('trims surrounding whitespace', function (): void {
		CactiStubs::willReturn('db_fetch_row_prepared', []);

		expect(thold_expand_string(expand_string_threshold_data(), '  alert  '))->toBe('alert');
	});

	/*
	 * In $shell mode (used when building a trigger command line), host and
	 * data-query token values come from the polled device and must be shell-
	 * escaped rather than substituted raw, or a malicious sysDescr/community/
	 * custom field could inject shell syntax into the command.
	 */
	it('escapes host token values in shell mode', function (): void {
		CactiStubs::willReturn('db_fetch_row_prepared', [
			'id'            => 7,
			'host_id'       => 2,
			'snmp_query_id' => '0',
			'snmp_index'    => '',
		]);

		$malicious = "evil'; touch /tmp/pwned; echo '";
		CactiStubs::willReturn('substitute_host_data', $malicious);

		$result = thold_expand_string(expand_string_threshold_data(), 'alert |host_description|', true);

		expect($result)->toBe('alert ' . escapeshellarg($malicious));
	});

	/*
	 * When the graph has an SNMP data query attached, host/query tokens are
	 * resolved through substitute_snmp_query_data() (so query-indexed fields
	 * work too) rather than through substitute_host_data() alone - and the
	 * result is still escaped before landing in the command.
	 */
	it('resolves host tokens through substitute_snmp_query_data when a graph query is attached in shell mode', function (): void {
		expand_string_graph_exists();

		$malicious = "evil'; touch /tmp/pwned; echo '";
		CactiStubs::willReturn('substitute_snmp_query_data', $malicious);

		$result = thold_expand_string(expand_string_threshold_data(), 'alert |host_description|', true);

		expect($result)->toBe('alert ' . escapeshellarg($malicious))
			->and(CactiStubs::callsTo('substitute_snmp_query_data'))->not->toBeEmpty();
	});

	/*
	 * Non-shell callers (email/HTML rendering) must not be affected by the
	 * shell-escaping added for the trigger-command path.
	 */
	it('leaves host token values unescaped in non-shell mode', function (): void {
		expand_string_graph_exists();
		CactiStubs::willReturn('expand_title', 'alert eth0');

		expect(thold_expand_string(expand_string_threshold_data(), 'alert |query_ifName|', false))
			->toBe('alert eth0');
	});

	/*
	 * A single strtr() pass replaces host/query tokens against the original
	 * string only and never re-scans inserted values, so one token's
	 * resolved value containing another token's literal text can't be
	 * substituted a second time outside of its own quoting.
	 */
	it('does not re-substitute a host token literal inside another value in shell mode', function (): void {
		CactiStubs::willReturn('db_fetch_row_prepared', [
			'id'            => 7,
			'host_id'       => 2,
			'snmp_query_id' => '0',
			'snmp_index'    => '',
		]);

		$malicious = "'; touch /tmp/pwned; echo '";
		CactiStubs::willReturn('substitute_host_data', '|host_bar|');
		CactiStubs::willReturn('substitute_host_data', $malicious);

		$result = thold_expand_string(expand_string_threshold_data(), 'cmd |host_foo| |host_bar|', true);

		expect($result)->toBe('cmd ' . escapeshellarg('|host_bar|') . ' ' . escapeshellarg($malicious));
	});

	/*
	 * A single strtr() pass also protects |graph_title|,
	 * |data_source_description|, and |data_source_name|: a resolved value
	 * containing another one of these tokens' literal text can't be
	 * substituted a second time outside of its own quoting.
	 */
	it('does not re-substitute a direct token literal inside another value in shell mode', function (): void {
		expand_string_graph_exists();

		$malicious = "'; touch /tmp/pwned; echo '";
		CactiStubs::willReturn('get_graph_title', '|data_source_name|');
		CactiStubs::willReturn('db_fetch_cell_prepared', $malicious);

		$result = thold_expand_string(
			expand_string_threshold_data(['data_source_name' => $malicious]),
			'cmd |graph_title| |data_source_description|',
			true
		);

		expect($result)->toBe('cmd ' . escapeshellarg('|data_source_name|') . ' ' . escapeshellarg($malicious));
	});

	/*
	 * Every phase (host/query tokens, custom data, direct tokens) defers its
	 * quoted value behind an opaque placeholder and only reveals it in one
	 * final pass, so an earlier phase's resolved value containing a later
	 * phase's literal token text can't be re-substituted by that later
	 * phase and have its quoting broken.
	 */
	it('does not re-substitute across phases in shell mode', function (): void {
		CactiStubs::willReturn('db_fetch_row_prepared', [
			'id'            => 7,
			'host_id'       => 2,
			'snmp_query_id' => '0',
			'snmp_index'    => '',
		]);

		$malicious = "'; touch /tmp/pwned; echo '";
		CactiStubs::willReturn('substitute_host_data', '|data_source_name|');

		$result = thold_expand_string(
			expand_string_threshold_data(['data_source_name' => $malicious]),
			'cmd |host_description|',
			true
		);

		expect($result)->toBe('cmd ' . escapeshellarg('|data_source_name|'));
	});
});
