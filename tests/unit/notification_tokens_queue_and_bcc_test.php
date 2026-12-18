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
 * Notification tokens, the queued object id, the queue placeholder name, bcc
 * on separately sent mail and the limits a Time Based trap reports.
 */

function notification_tokens_queue_and_bcc_restoredThreshold($subject) {
	CactiStubs::$configOptions['thold_enable_per_thold_body'] = 'on';
	CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT base_value', 1000);
	CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT hostname', '10.0.0.1');
	CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT s.name', 'Berlin');

	return [
		'id'                     => 3,
		'name'                   => 'CPU utilisation',
		'name_cache'             => 'CPU utilisation',
		'host_id'                => 2,
		'local_graph_id'         => 7,
		'data_source_name'       => 'traffic_in',
		'data_type'              => 0,
		'thold_type'             => 0,
		'lastread'               => 50,
		'thold_hi'               => 90,
		'thold_low'              => 10,
		'show_units'             => '',
		'units_suffix'           => '',
		'decimals'               => 2,
		'location'               => 'rack 4',
		'email_subject_restoral' => $subject,
	];
}

function notification_tokens_queue_and_bcc_limitTags() : array {
	return [
		'the tag the settings page documents' => ['<THRESHOLDVALUE>'],
		'the tag earlier releases accepted'   => ['<THOLDVALUE>'],
	];
}

function notification_tokens_queue_and_bcc_queuedObjects() : array {
	return [
		'a threshold id on the row' => [['id' => 2, 'thold_id' => 41], 41],
		'only a device id'          => [['id' => 2], 2],
	];
}

function notification_tokens_queue_and_bcc_timeBasedThreshold() {
	return [
		'name'                   => 'CPU',
		'name_cache'             => 'CPU utilisation',
		'thold_type'             => 2,
		'thold_hi'               => 90,
		'thold_low'              => 10,
		'time_hi'                => 70,
		'time_low'               => 30,
		'time_warning_hi'        => 60,
		'time_warning_low'       => 40,
		'thold_template_id'      => 0,
		'snmp_event_category'    => '',
		'snmp_event_description' => '<HI>/<LOW>',
	];
}

beforeAll(function (): void {
	TestCase::loadPluginSource('includes/functions.php');
	TestCase::loadPluginSourceAlways('includes/arrays.php');
	TestCase::loadPluginConstants();
});

beforeEach(function (): void {
CactiStubs::$configOptions['thold_from_email'] = 'cacti@example.org';
	CactiStubs::$configOptions['thold_from_name']  = 'Cacti';
});

test('restoral subject fills both spellings of the value tag', function ($tag): void {
	$thold = notification_tokens_queue_and_bcc_restoredThreshold("back to normal, value $tag");

	$this->assertSame('back to normal, value 50', get_email_subject('NORMAL', false, 50, false, true, $thold));
})->with(notification_tokens_queue_and_bcc_limitTags());

test('queued mail keeps the object id it was built with', function ($host, $expected): void {
	CactiStubs::$configOptions['thold_notification_queue'] = 'on';

	thold_mail('ops@example.org', '', '', 'ALERT: CPU', 'Body', [], [], 0, $host);

	$calls = CactiStubs::callsTo('db_execute_prepared');

	$this->assertCount(1, $calls);
	$this->assertSame($expected, $calls[0]['params'][2]);
})->with(notification_tokens_queue_and_bcc_queuedObjects());

test('queued payload without an id is stored with object id zero', function (): void {
	$data = ['subject' => 'S'];
	$host = [];

	thold_notification_add('thold_mail', $data, 'id', 0, $host);

	$this->assertSame(0, CactiStubs::callsTo('db_execute_prepared')[0]['params'][2]);
});

test('an unnamed object is queued with the correctly spelled placeholder', function (): void {
	$data = ['data' => ['id' => 1]];
	$host = [];

	thold_notification_add('thold_cmd', $data, 'id', 0, $host);

	$this->assertSame('Not Specified', CactiStubs::callsTo('db_execute_prepared')[0]['params'][3]);
});

test('separately sent mail keeps its bcc recipients', function (): void {
	CactiStubs::$configOptions['thold_send_email_separately'] = 'on';
	$host = ['id' => 2];

	thold_mail('a@example.org,b@example.org', 'audit@example.org', '', 'ALERT: CPU', 'Body', [], [], 0, $host);

	$this->assertSame(['a@example.org', 'b@example.org'], array_column(CactiStubs::$mail, 'to'));
	$this->assertSame(['audit@example.org', 'audit@example.org'], array_column(CactiStubs::$mail, 'bcc'));
});

test('time based trap reports the alert limits', function (): void {
	$data = get_thold_snmp_data('traffic_in', notification_tokens_queue_and_bcc_timeBasedThreshold(), ['hostname' => 'core-1'], 95);

	$this->assertSame(70, $data['eventHigh']);
	$this->assertSame(30, $data['eventLow']);
	$this->assertSame('70/30', $data['eventDescription']);
});
