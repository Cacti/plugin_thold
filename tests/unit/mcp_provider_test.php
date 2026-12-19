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

use Symfony\Component\Process\Process;

test('ordinary threshold operations work without mcp', function (): void {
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
	expect(json_decode($process->getOutput(), true, 8, JSON_THROW_ON_ERROR))->toBe(['thold', true, false, false]);
});

test('discovery declares the read only graph operation', function (): void {
	TestCase::loadPluginSource('includes/mcp.php');
	$registrar = new class {
		public array $tools = [];
		public function register(string $name, array $definition): void {
			$this->tools[$name] = $definition;
		}
	};
	thold_abilities_register($registrar);

	expect(array_keys($registrar->tools))->toBe(['thold-get-graph-threshold-status']);
	$tool = $registrar->tools['thold-get-graph-threshold-status'];
	expect($tool['input_schema']['required'])->toBe(['graphId']);
	expect($tool['input_schema']['properties']['graphId'])->toBe(['type' => 'integer', 'minimum' => 1]);
	expect($tool['input_schema']['additionalProperties'])->toBeFalse();
	expect($tool['annotations'])->toBe(['readOnly' => true, 'destructive' => false, 'idempotent' => true]);
	expect($tool['permission'])->toBe('thold_mcp_can_view');
	expect($tool['execute'])->toBe('thold_mcp_graph_threshold_status');
});

test('viewer realm checks the token owner', function (): void {
	require_once dirname(__DIR__) . '/Fixtures/mcp-contract.php';
	TestCase::loadPluginSource('includes/mcp.php');
	$_SESSION['sess_user_id'] = 1;
	CactiStubs::$configOptions['auth_method'] = 0;
	expect(thold_mcp_can_view(25))->toBeFalse();
	CactiStubs::$configOptions['auth_method'] = 1;
	expect(thold_mcp_can_view(0))->toBeFalse();
	expect(CactiStubs::callsTo('db_fetch_cell_prepared'))->toBe([]);

	expect(thold_mcp_can_view(25))->toBeFalse();
	expect(CactiStubs::callsTo('is_realm_allowed'))->toBe([]);
	CactiStubs::willAlwaysReturn('db_fetch_cell_prepared', 13);
	CactiStubs::willReturn('is_realm_allowed', false);
	CactiStubs::willReturn('is_realm_allowed', true);
	expect(thold_mcp_can_view(25))->toBeFalse();
	expect(thold_mcp_can_view(25))->toBeTrue();
	expect(CactiStubs::callsTo('db_fetch_cell_prepared')[0]['params'])->toBe(['thold', 'thold_graph.php']);
	expect(array_column(CactiStubs::callsTo('is_realm_allowed'), 'params'))->toBe([[113, 25], [113, 25]]);
});

test('hidden graphs and failed queries return distinct errors', function (): void {
	require_once dirname(__DIR__) . '/Fixtures/mcp-contract.php';
	TestCase::loadPluginSource('includes/mcp.php');
	$_SESSION['sess_user_id'] = 1;
	CactiStubs::$allowedGraphs = [41];
	CactiStubs::willAlwaysReturn('db_fetch_assoc_prepared', false);

	foreach ([[0, 41, 'NOT_FOUND', 'GRAPH_NOT_FOUND'], [25, 42, 'NOT_FOUND', 'GRAPH_NOT_FOUND'],
		[25, 41, 'UNAVAILABLE', 'THRESHOLD_DATA_UNAVAILABLE']] as [$actor, $graph, $status, $reason]) {
		try {
			thold_mcp_graph_threshold_status($actor, (object) ['graphId' => $graph]);
			test()->fail('Expected a protocol error.');
		} catch (AbilitiesError $error) {
			expect([$error->status, $error->reason])->toBe([$status, $reason]);
		}
	}

	expect(array_column(CactiStubs::callsTo('is_graph_allowed'), 'params'))->toBe([[42, 25], [41, 25]]);
	expect(array_column(CactiStubs::callsTo('db_fetch_assoc_prepared'), 'params'))->toBe([[41]]);
});
