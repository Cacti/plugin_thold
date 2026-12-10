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

/** Register the optional read-only tool when Cacti MCP discovers this plugin. */
function thold_abilities_register(object $registrar): void {
	$counts = array_fill_keys(['alert', 'baselineAlert', 'warning', 'notice', 'recovered', 'ok', 'acknowledgment', 'disabled'], ['type' => 'integer', 'minimum' => 0]);
	$registrar->register('thold-get-graph-threshold-status', [
		'label' => 'Get threshold status for a graph',
		'description' => 'Count thresholds by status for a visible graph on an up device.',
		'category' => 'inventory',
		'input_schema' => [
			'type' => 'object', 'properties' => ['graphId' => ['type' => 'integer', 'minimum' => 1]],
			'required' => ['graphId'], 'additionalProperties' => false
		],
		'output_schema' => [
			'type' => 'object', 'properties' => $counts, 'required' => array_keys($counts), 'additionalProperties' => false
		],
		'annotations' => ['readOnly' => true, 'destructive' => false, 'idempotent' => true],
		'permission' => 'thold_mcp_can_view',
		'execute' => 'thold_mcp_graph_threshold_status'
	]);
}

/** Resolve the installed viewer realm for the token owner, including group grants. */
function thold_mcp_can_view(int $user_id): bool {
	if ($user_id < 1 || (int) read_config_option('auth_method') === 0) {
		return false;
	}

	$id = (int) db_fetch_cell_prepared('SELECT id FROM plugin_realms WHERE plugin = ? AND FIND_IN_SET(?, file)', ['thold', 'thold_graph.php']);

	return $id > 0 && is_realm_allowed($id + 100, $user_id);
}

/** Return the same status buckets as the Threshold Status view for one visible graph. */
function thold_mcp_graph_threshold_status(int $user_id, stdClass $args): array {
	$graph_id = $args->graphId;
	if ($user_id < 1 || !is_graph_allowed($graph_id, $user_id)) {
		throw new AbilitiesError('NOT_FOUND', 'GRAPH_NOT_FOUND');
	}

	require_once __DIR__ . '/functions.php';

	$states = [1 => 'alert', 2 => 'baselineAlert', 3 => 'warning', 4 => 'notice', '4.5' => 'recovered',
		5 => 'ok', 6 => 'acknowledgment', 7 => 'disabled'];
	$counts = array_fill_keys(array_values($states), 0);
	$rank = thold_status_rank_sql();
	$rows = db_fetch_assoc_prepared("SELECT $rank AS status_rank, COUNT(*) AS thresholds
		FROM thold_data AS td
		INNER JOIN graph_local AS gl ON gl.id = td.local_graph_id
		INNER JOIN host AS h ON h.id = gl.host_id
		WHERE gl.id = ? AND h.status = 3
		GROUP BY status_rank", [$graph_id]);

	if (!is_array($rows)) {
		throw new AbilitiesError('UNAVAILABLE', 'THRESHOLD_DATA_UNAVAILABLE');
	}
	foreach ($rows as $row) {
		$status = $states[(string) (float) $row['status_rank']];
		$counts[$status] = (int) $row['thresholds'];
	}

	return $counts;
}
