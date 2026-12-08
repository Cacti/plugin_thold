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

use Symfony\Component\Process\Process;

final class McpProviderTest extends TestCase {
	public function testOrdinaryThresholdOperationsWorkWithoutMcp(): void {
		// Other tests load the optional contract double into their PHP process.
		$script = <<<'PHP'
$config['base_path'] = dirname($argv[1], 2);
require $argv[1] . '/setup.php';
require $argv[1] . '/includes/functions.php';
$disabled = ['thold_enabled' => 'off', 'template_enabled' => 'on'];
echo json_encode([plugin_thold_version()['name'], get_thold_severity($disabled) === THOLD_SEVERITY_DISABLED,
	class_exists('AbilitiesError', false), function_exists('thold_abilities_register')], JSON_THROW_ON_ERROR);
PHP;
		$process = new Process([PHP_BINARY, '-r', $script, dirname(__DIR__, 2)]);
		$process->mustRun();
		self::assertSame(['thold', true, false, false], json_decode($process->getOutput(), true, 8, JSON_THROW_ON_ERROR));
	}

	public function testDiscoveryDeclaresTheReadOnlyGraphOperation(): void {
		self::loadPluginSource('includes/mcp.php');
		$registrar = new class {
			public array $tools = [];
			public function register(string $name, array $definition): void {
				$this->tools[$name] = $definition;
			}
		};
		thold_abilities_register($registrar);

		self::assertSame(['thold-get-graph-threshold-status'], array_keys($registrar->tools));
		$tool = $registrar->tools['thold-get-graph-threshold-status'];
		self::assertSame(['graphId'], $tool['input_schema']['required']);
		self::assertSame(['type' => 'integer', 'minimum' => 1], $tool['input_schema']['properties']['graphId']);
		self::assertFalse($tool['input_schema']['additionalProperties']);
		self::assertSame(['readOnly' => true, 'destructive' => false, 'idempotent' => true], $tool['annotations']);
		self::assertSame('thold_mcp_can_view', $tool['permission']);
		self::assertSame('thold_mcp_graph_threshold_status', $tool['execute']);
	}

	public function testViewerRealmChecksTheTokenOwner(): void {
		require_once dirname(__DIR__) . '/Fixtures/mcp-contract.php';
		self::loadPluginSource('includes/mcp.php');
		$_SESSION['sess_user_id'] = 1;
		CactiStubs::$configOptions['auth_method'] = 0;
		self::assertFalse(thold_mcp_can_view(25));
		CactiStubs::$configOptions['auth_method'] = 1;
		self::assertFalse(thold_mcp_can_view(0));
		self::assertSame([], CactiStubs::callsTo('db_fetch_cell_prepared'));

		self::assertFalse(thold_mcp_can_view(25));
		self::assertSame([], CactiStubs::callsTo('is_realm_allowed'));
		CactiStubs::willAlwaysReturn('db_fetch_cell_prepared', 13);
		CactiStubs::willReturn('is_realm_allowed', false);
		CactiStubs::willReturn('is_realm_allowed', true);
		self::assertFalse(thold_mcp_can_view(25));
		self::assertTrue(thold_mcp_can_view(25));
		self::assertSame(['thold', 'thold_graph.php'], CactiStubs::callsTo('db_fetch_cell_prepared')[0]['params']);
		self::assertSame([[113, 25], [113, 25]], array_column(CactiStubs::callsTo('is_realm_allowed'), 'params'));
	}

	public function testHiddenGraphsAndFailedQueriesReturnDistinctErrors(): void {
		require_once dirname(__DIR__) . '/Fixtures/mcp-contract.php';
		self::loadPluginSource('includes/mcp.php');
		$_SESSION['sess_user_id'] = 1;
		CactiStubs::$allowedGraphs = [41];
		CactiStubs::willAlwaysReturn('db_fetch_assoc_prepared', false);

		foreach ([[0, 41, 'NOT_FOUND', 'GRAPH_NOT_FOUND'], [25, 42, 'NOT_FOUND', 'GRAPH_NOT_FOUND'],
			[25, 41, 'UNAVAILABLE', 'THRESHOLD_DATA_UNAVAILABLE']] as [$actor, $graph, $status, $reason]) {
			try {
				thold_mcp_graph_threshold_status($actor, (object) ['graphId' => $graph]);
				self::fail('Expected a protocol error.');
			} catch (AbilitiesError $error) {
				self::assertSame([$status, $reason], [$error->status, $error->reason]);
			}
		}

		self::assertSame([[42, 25], [41, 25]], array_column(CactiStubs::callsTo('is_graph_allowed'), 'params'));
		self::assertSame([[41]], array_column(CactiStubs::callsTo('db_fetch_assoc_prepared'), 'params'));
	}
}
