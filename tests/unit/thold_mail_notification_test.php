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
 * Delivery of one notification to one recipient list.
 *
 * This was the block repeated at every send site in thold_check_threshold(),
 * so the rules it carries -- when a mail is skipped, which body is built --
 * could only be reached by driving a whole poll.
 */

function thold_mail_notification_threshold(array $overrides = []) {
	return $overrides + [
		'id'                 => 1,
		'name_cache'         => 'CPU',
		'data_source_name'   => 'traffic_in',
		'lastread'           => 95,
		'local_graph_id'     => 7,
		'acknowledgment'     => '',
		'notes'              => '',
		'dnotes'             => '',
		'external_id'        => '',
		'thold_type'         => 0,
		'thold_hi'           => 90,
		'thold_low'          => 10,
		'thold_fail_trigger' => 3,
		'email_body'         => '',
	];
}

function thold_mail_notification_device() {
	return [
		'id'          => 2,
		'description' => 'core-switch-1',
		'hostname'    => '10.0.0.1',
		'location'    => 'rack 4',
		'site_id'     => 1,
	];
}

function thold_mail_notification_deliver($recipients, array $overrides = [], $type = 'alert') {
	$thold  = thold_mail_notification_threshold($overrides);
	$device = thold_mail_notification_device();

	return thold_mail_notification($recipients, 'bcc@example.org', 'ALERT: CPU', $type, 4, [], $thold, $device);
}

function thold_mail_notification_emptyRecipientProvider() {
	return [
		'empty string' => [''],
		'whitespace'   => ['   '],
	];
}

function thold_mail_notification_textTypeProvider() {
	return [
		'alert'    => ['alert', 'thold_alert_text'],
		'warning'  => ['warning', 'thold_warning_text'],
		'restoral' => ['restoral', 'thold_restoral_text'],
	];
}

function thold_mail_notification_bodyOptionProvider() {
	return [
		'alert'    => ['alert', 'thold_alert_text'],
		'warning'  => ['warning', 'thold_warning_text'],
		'restoral' => ['restoral', 'thold_restoral_text'],
	];
}

beforeAll(function (): void {
	TestCase::loadPluginSource('includes/functions.php');
});

test('recipients receive the notification', function (): void {
	thold_mail_notification_deliver('ops@example.org');

	$this->assertCount(1, CactiStubs::$mail);
	$this->assertSame('ops@example.org', CactiStubs::$mail[0]['to']);
	$this->assertSame('bcc@example.org', CactiStubs::$mail[0]['bcc']);
	$this->assertSame('ALERT: CPU', CactiStubs::$mail[0]['subject']);
});

test('nothing is sent without recipients', function ($recipients): void {
	$this->assertSame('', thold_mail_notification_deliver($recipients));
	$this->assertSame([], CactiStubs::$mail);
})->with(thold_mail_notification_emptyRecipientProvider());

test('alert awaiting acknowledgment is mailed', function (): void {
	$this->assertNotSame('', thold_mail_notification_deliver('ops@example.org', ['acknowledgment' => 'on']));
	$this->assertCount(1, CactiStubs::$mail);
});

test('restoral awaiting acknowledgment is mailed', function (): void {
	$this->assertNotSame('', thold_mail_notification_deliver('ops@example.org', ['acknowledgment' => 'on'], 'restoral'));
	$this->assertCount(1, CactiStubs::$mail);
});

test('no message is built when there is no one to mail', function (): void {
	thold_mail_notification_deliver('');

	// Composing a body resolves the device's site; skipping it must not.
	$site_lookups = array_filter(CactiStubs::$calls, static function ($call) {
		return strpos($call['sql'], 'FROM sites') !== false;
	});

	$this->assertSame([], array_values($site_lookups));
});

test('each notification class uses its own body', function ($type, $option): void {
	CactiStubs::$configOptions[$option] = 'body for ' . $type;

	$this->assertSame('body for ' . $type, thold_mail_notification_deliver('ops@example.org', [], $type));
})->with(thold_mail_notification_textTypeProvider());

test('the sent message is returned for reuse', function (): void {
	CactiStubs::$configOptions['thold_alert_text'] = 'the body';

	$this->assertSame('the body', thold_mail_notification_deliver('ops@example.org'));
});

test('the list format is resolved even when nothing is sent', function (): void {
	thold_mail_notification_deliver('');

	$format_lookups = array_filter(CactiStubs::$calls, static function ($call) {
		return strpos($call['sql'], 'format_file') !== false;
	});

	$this->assertNotEmpty($format_lookups);
});

test('the html body escapes device and threshold values', function ($type, $option): void {
	CactiStubs::$configOptions['base_url'] = 'http://cacti.example.org';
	CactiStubs::$configOptions[$option]    = '<p><DESCRIPTION> <NOTES> <URL></p>';

	$thold  = thold_mail_notification_threshold(['notes' => '<img src=x onerror=alert(1)> on <HOSTNAME>']);
	$device = ['description' => '<script>alert(1)</script>'] + thold_mail_notification_device();

	$body = thold_mail_notification('ops@example.org', '', 'ALERT', $type, 4, [], $thold, $device);

	$this->assertStringStartsWith('<p>&lt;script&gt;alert(1)&lt;/script&gt; &lt;img src=x onerror=alert(1)&gt; on 10.0.0.1 <a href=', $body);
	$this->assertStringNotContainsString('<script>', $body);
	$this->assertStringNotContainsString('<img', $body);
})->with(thold_mail_notification_bodyOptionProvider());

test('tags in the notes still expand in the html body', function (): void {
	CactiStubs::$configOptions['base_url']          = 'http://cacti.example.org';
	CactiStubs::$configOptions['thold_alert_text'] = '<p><NOTES></p>';

	$thold  = thold_mail_notification_threshold(['notes' => 'a < b <URL> <GRAPH>']);
	$device = thold_mail_notification_device();

	$body = thold_mail_notification('ops@example.org', '', 'ALERT', 'alert', 4, [], $thold, $device);

	$this->assertStringStartsWith('<p>a &lt; b <a href=', $body);
	$this->assertStringNotContainsString('&lt;a href', $body);
	$this->assertStringContainsString('<GRAPH>', $body);
});

test('uppercase html in the notes is escaped', function (): void {
	CactiStubs::$configOptions['thold_alert_text'] = '<p><NOTES></p>';

	$thold  = thold_mail_notification_threshold(['notes' => '<SCRIPT>alert(1)</SCRIPT> <B>forged</B> <HOSTNAME>']);
	$device = thold_mail_notification_device();

	$body = thold_mail_notification('ops@example.org', '', 'ALERT', 'alert', 4, [], $thold, $device);

	$this->assertSame('<p>&lt;SCRIPT&gt;alert(1)&lt;/SCRIPT&gt; &lt;B&gt;forged&lt;/B&gt; 10.0.0.1</p>', $body);
});

test('the subject is escaped only where it is placed in the html body', function (): void {
	CactiStubs::$configOptions['thold_notification_queue'] = 'on';

	$host = ['id' => 2];

	thold_mail('ops@example.org', '', 'cacti@example.org', 'Down: <b>sw1</b>', '<p><SUBJECT></p>', '', [], 0, $host);

	$data = [];

	foreach (CactiStubs::callsTo('db_execute_prepared') as $call) {
		if (strpos($call['sql'], 'INSERT INTO notification_queue') !== false) {
			$data = json_decode($call['params'][7], true);
		}
	}

	$this->assertSame('Down: <b>sw1</b>', $data['subject']);
	$this->assertStringContainsString('<p>Down: &lt;b&gt;sw1&lt;/b&gt;</p>', $data['body']);
	$this->assertStringContainsString('Down: <b>sw1</b>', $data['body_text']);
});
