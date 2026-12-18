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

require_once dirname(__DIR__, 2) . '/setup.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';

test('form field helpers return translated definitions', function (): void {
	$timespan = thold_graph_timespan_form_field([7 => 'Last Day'], '|arg1:graph_timespan|');
	expect($timespan['friendly_name'])->toBe('Graph Timespan');
	expect($timespan['description'])->toContain('Graph Timespan');
	expect($timespan['value'])->toBe('|arg1:graph_timespan|');

	$ack = thold_acknowledgment_form_field('persist_ack');
	expect($ack['friendly_name'])->toBe('Acknowledgment Options');
	expect($ack['description'])->toContain('Persistent Acknowledgment');
	expect($ack['value'])->toBe('persist_ack');
	expect($ack['items'])->toHaveCount(3);

	$cdef = thold_cdef_form_field(['cdef' => 4]);
	expect($cdef['friendly_name'])->toBe('Threshold CDEF');
	expect($cdef['value'])->toBe(4);
	$this->assertArrayHasKey(0, $cdef['array']);
});

test('reports threshold creation results for non empty and empty messages', function (): void {
	thold_report_template_creation_result(2, 'Threshold created');
	thold_report_template_creation_result(0, '');

	$this->assertCount(2, CactiStubs::callsTo('raise_message'));
});

test('invokes template creation reporting from data source and graph actions', function (): void {
	$_SERVER['REQUEST_METHOD']                    = 'POST';
	CactiStubs::$requestVars['selected_items']    = serialize([10]);
	CactiStubs::$requestVars['thold_template_id'] = 5;
	CactiStubs::willReturnFor('db_fetch_row_prepared', 'FROM thold_template', ['id' => 5, 'data_source_name' => 'traffic_in']);
	CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'FROM data_template_rrd', []);

	try {
		$this->assertSame('plugin_thold_create', thold_data_source_action_execute('plugin_thold_create'));
		$this->assertSame('plugin_thold_create', thold_graphs_action_execute('plugin_thold_create'));
	} finally {
		unset($_SERVER['REQUEST_METHOD']);
	}

	$this->assertCount(2, CactiStubs::callsTo('raise_message'));
});
