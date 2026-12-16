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
 * thold_substitute_host_data() and thold_substitute_custom_data() resolve
 * |host_*| and |custom_*| tokens from device/data-source-input tables that
 * an operator (not an admin) controls, so $shell mode must escape them.
 */
final class TholdSubstituteHostDataTest extends TestCase {
	/**
	 * @return void
	 */
	public static function setUpBeforeClass(): void {
		self::loadPluginSource('includes/functions.php');
	}

	/**
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		unset($_SESSION['sess_host_cache_array']);
	}

	/**
	 * A device column already cached from an earlier lookup is returned
	 * straight out of $_SESSION, without hitting the database again.
	 *
	 * @return void
	 */
	public function testCachedHostColumnIsReturnedUnescapedOutsideShellMode(): void {
		CactiStubs::willReturn('db_fetch_row_prepared', ['description' => 'router1', 'hostname' => '10.0.0.1']);

		$this->assertSame('router1', thold_substitute_host_data('|host_description|', '|', '|', 2));

		// The second call must not query again: it is served from the cache
		// populated by the first.
		$this->assertCount(1, CactiStubs::callsTo('db_fetch_row_prepared'));
		$this->assertSame('router1', thold_substitute_host_data('|host_description|', '|', '|', 2));
		$this->assertCount(1, CactiStubs::callsTo('db_fetch_row_prepared'));
	}

	public function testHostCacheEvictsTheOldestDeviceWithoutRenumberingIds(): void {
		CactiStubs::willAlwaysReturn('db_fetch_row_prepared', ['hostname' => 'router']);

		for ($id = 1; $id <= 1025; $id++) {
			thold_substitute_host_data('|host_hostname|', '|', '|', $id);
		}

		$this->assertCount(1024, $_SESSION['sess_host_cache_array']);
		$this->assertArrayNotHasKey(1, $_SESSION['sess_host_cache_array']);
		$this->assertArrayHasKey(2, $_SESSION['sess_host_cache_array']);
		$this->assertArrayHasKey(1025, $_SESSION['sess_host_cache_array']);

		thold_substitute_host_data('|host_hostname|', '|', '|', 2);
		$this->assertCount(1025, CactiStubs::callsTo('db_fetch_row_prepared'));
		thold_substitute_host_data('|host_hostname|', '|', '|', 1);
		$this->assertCount(1026, CactiStubs::callsTo('db_fetch_row_prepared'));
		$this->assertArrayNotHasKey(2, $_SESSION['sess_host_cache_array']);
	}

	/**
	 * @return void
	 */
	public function testCachedHostColumnIsEscapedInShellMode(): void {
		$malicious = "evil'; touch /tmp/pwned; echo '";
		CactiStubs::willReturn('db_fetch_row_prepared', ['description' => $malicious, 'hostname' => '10.0.0.1']);

		$result = thold_substitute_host_data('|host_description|', '|', '|', 3, true);

		$this->assertSame(escapeshellarg($malicious), $result);
	}

	/**
	 * |host_management_ip| is not a plain device column: it falls through to
	 * the hostname-substitution path rather than the cache-hit return.
	 *
	 * @return void
	 */
	public function testManagementIpFallsThroughToTheHostnameSubstitution(): void {
		CactiStubs::willReturn('db_fetch_row_prepared', ['description' => 'router1', 'hostname' => '10.0.0.1']);

		$this->assertSame('ping 10.0.0.1', thold_substitute_host_data('ping |host_management_ip|', '|', '|', 4));
	}

	/**
	 * @return void
	 */
	public function testManagementIpIsEscapedInShellMode(): void {
		$malicious = "10.0.0.1'; touch /tmp/pwned; echo '";
		CactiStubs::willReturn('db_fetch_row_prepared', ['description' => 'router1', 'hostname' => $malicious]);

		$result = thold_substitute_host_data('ping |host_management_ip|', '|', '|', 5, true);

		$this->assertSame('ping ' . escapeshellarg($malicious), $result);
	}

	/**
	 * The custom_* tokens come from data source input fields (e.g. an SNMP
	 * community string), which is data an operator, not an admin, controls.
	 *
	 * @return void
	 */
	public function testCustomDataValueIsEscapedInShellMode(): void {
		$malicious = "public'; touch /tmp/pwned; echo '";

		CactiStubs::willReturn('db_fetch_assoc', [['id' => 9]]);
		CactiStubs::willReturn('db_fetch_assoc_prepared', [
			['name' => 'snmp_community', 'value' => $malicious],
		]);

		$result = thold_substitute_custom_data('alert |custom_snmp_community|', '|', '|', 4, true);

		$this->assertSame('alert ' . escapeshellarg($malicious), $result);
	}

	/**
	 * @return void
	 */
	public function testCustomDataValueIsUnescapedOutsideShellMode(): void {
		CactiStubs::willReturn('db_fetch_assoc', [['id' => 9]]);
		CactiStubs::willReturn('db_fetch_assoc_prepared', [
			['name' => 'snmp_community', 'value' => 'public'],
		]);

		$result = thold_substitute_custom_data('alert |custom_snmp_community|', '|', '|', 4, false);

		$this->assertSame('alert public', $result);
	}

	/**
	 * A single strtr() pass replaces against the original string only and
	 * never re-scans inserted values, so one field's value containing
	 * another field's literal token can't be substituted a second time
	 * outside of its own quoting.
	 *
	 * @return void
	 */
	public function testShellModeDoesNotReSubstituteATokenLiteralInsideAnotherValue(): void {
		$malicious = "'; touch /tmp/pwned; echo '";

		CactiStubs::willReturn('db_fetch_assoc', [['id' => 9]]);
		CactiStubs::willReturn('db_fetch_assoc_prepared', [
			['name' => 'description', 'value' => '|custom_secret|'],
			['name' => 'secret', 'value' => $malicious],
		]);

		$result = thold_substitute_custom_data('cmd |custom_description| |custom_secret|', '|', '|', 4, true);

		$this->assertSame(
			'cmd ' . escapeshellarg('|custom_secret|') . ' ' . escapeshellarg($malicious),
			$result
		);
	}

	/**
	 * Without a data source there is nothing to look up, so the text comes
	 * back as given rather than as null.
	 *
	 * @return void
	 */
	public function testNoLocalDataIdReturnsTheTextUnchanged(): void {
		$this->assertSame('alert |custom_snmp_community|', thold_substitute_custom_data('alert |custom_snmp_community|', '|', '|', ''));
		$this->assertCount(0, CactiStubs::callsTo('db_fetch_assoc'));
	}

	/**
	 * A |custom_ token with no closing escape is left as typed. The scan used
	 * to restart from offset 0 when the closing escape was missing, so it found
	 * the same token forever and the poller ran out of memory.
	 *
	 * @return void
	 */
	public function testUnterminatedCustomTokenIsLeftAlone(): void {
		CactiStubs::willReturn('db_fetch_assoc', [['id' => 9]]);
		CactiStubs::willReturn('db_fetch_assoc_prepared', [
			['name' => 'snmp_community', 'value' => 'public'],
		]);

		$result = thold_substitute_custom_data('cmd |custom_snmp_community| then |custom_open', '|', '|', 4, false);

		$this->assertSame('cmd public then |custom_open', $result);

		$lookups = CactiStubs::callsTo('db_fetch_assoc_prepared');
		$this->assertCount(1, $lookups);
		$this->assertSame(['snmp_community'], $lookups[0]['params']);
	}

	/**
	 * Without a data source there is no custom data to substitute.
	 *
	 * @return void
	 */
	public function testCustomDataIsLeftAloneWithoutADataSource(): void {
		$this->assertSame('x |custom_a|', thold_substitute_custom_data('x |custom_a|', '|', '|', ''));
		$this->assertSame([], CactiStubs::callsTo('db_fetch_assoc_prepared'));
	}

	/**
	 * A list of data sources is read as integer ids.
	 *
	 * @return void
	 */
	public function testCustomDataReadsAListOfDataSourcesAsIntegers(): void {
		thold_substitute_custom_data('x |custom_a|', '|', '|', ['3', '4 OR 1=1']);

		$sql = implode("\n", array_column(array_merge(CactiStubs::callsTo('db_fetch_assoc'), CactiStubs::callsTo('db_fetch_assoc_prepared')), 'sql'));

		$this->assertStringContainsString('3,4', str_replace(' ', '', $sql));
		$this->assertStringNotContainsString('OR 1=1', $sql);
	}

	/**
	 * @return void
	 */
	public function testMissingHostDoesNotPoisonTheNextLookup(): void {
		CactiStubs::willReturn('db_fetch_row_prepared', false);
		CactiStubs::willReturn('db_fetch_row_prepared', ['hostname' => 'router']);
		$this->assertSame('', thold_substitute_host_data('|host_management_ip|', '|', '|', 5));
		$this->assertSame('router', thold_substitute_host_data('|host_management_ip|', '|', '|', 5));
	}
}
