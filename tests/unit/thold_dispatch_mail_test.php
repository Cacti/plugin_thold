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
 * Delivery of one notification to one recipient list.
 *

/*
 * thold_dispatch_mail() hands threshold mail to Cacti's notification API when
 * the core offers it and can carry the message, and falls back to mailer()
 * otherwise, including when the API reports a failed delivery.
 *
 * The notification API functions are declared once for the whole test process,
 * so they only report the API as available while a test turns the switch on.
 */

if (!function_exists('api_notification_email_supports_multiple_to')) {
	function api_notification_email_supports_multiple_to() {
		return !empty($GLOBALS['thold_test_notification_api']);
	}
}

if (!function_exists('api_notification_dependencies_available')) {
	function api_notification_dependencies_available() {
		return $GLOBALS['thold_test_notification_deps'] ?? true;
	}
}

if (!function_exists('api_notification_send')) {
	function api_notification_send($subject, $content, $recipients, array $channels = ['email'], array $options = []) {
		$GLOBALS['thold_test_notification_sent'][] = compact('subject', 'content', 'recipients', 'channels', 'options');

		return $GLOBALS['thold_test_notification_result'] ?? true;
	}
}

function thold_test_dispatch_mail(string $to = 'ops@example.org,noc@example.org', string $bcc = '', $headers = [], $attachments = null) {
	return thold_dispatch_mail(['cacti@example.org', 'Cacti'], $to, '', $bcc, '', 'ALERT: Disk', '<b>Full</b>', 'Full', $attachments, $headers, true);
}

beforeAll(function () {
	thold_load_source('includes/notify.php');
});

beforeEach(function () {
	$GLOBALS['thold_test_notification_api']    = true;
	$GLOBALS['thold_test_notification_deps']   = true;
	$GLOBALS['thold_test_notification_sent']   = [];
	$GLOBALS['thold_test_notification_result'] = true;
});

afterEach(function () {
	unset(
		$GLOBALS['thold_test_notification_api'],
		$GLOBALS['thold_test_notification_deps'],
		$GLOBALS['thold_test_notification_sent'],
		$GLOBALS['thold_test_notification_result']
	);
});

it('sends through api_notification_send when the core supports multiple recipients', function () {
	expect(thold_test_dispatch_mail('ops@example.org, noc@example.org', 'bcc@example.org'))->toBe('');

	$sent = $GLOBALS['thold_test_notification_sent'];

	expect($sent)->toHaveCount(1);
	expect($sent[0]['subject'])->toBe('ALERT: Disk');
	expect($sent[0]['recipients'])->toBe([['name' => '', 'email' => 'ops@example.org']]);
	expect($sent[0]['channels'])->toBe(['email']);
	expect($sent[0]['options']['email']['to'])->toBe('ops@example.org, noc@example.org');
	expect($sent[0]['options']['email']['bcc'])->toBe('bcc@example.org');
	expect($sent[0]['options']['email']['cc'])->toBeNull();
	expect($sent[0]['options']['email']['reply_to'])->toBeNull();
	expect($sent[0]['options']['email']['html'])->toBeTrue();
	expect(CactiStubs::$mail)->toBe([]);
});

it('takes the primary recipient from the address list, not from a comma split', function () {
	thold_test_dispatch_mail('"Last, First" <a@example.org>,b@example.org');

	expect($GLOBALS['thold_test_notification_sent'][0]['recipients'])->toBe([['name' => 'Last, First', 'email' => 'a@example.org']]);
});

describe('thold_first_recipient()', function () {
	it('reads the first recipient of a list', function (string $to, ?array $expected) {
		expect(thold_first_recipient($to))->toBe($expected);
	})->with([
		'bare address'            => ['ops@example.org', ['name' => '', 'email' => 'ops@example.org']],
		'two addresses'           => [' ops@example.org , noc@example.org', ['name' => '', 'email' => 'ops@example.org']],
		'name with a comma'       => ['"Last, First" <a@example.org>, b@example.org', ['name' => 'Last, First', 'email' => 'a@example.org']],
		'escaped quote'           => ['"Say \\"hi, you\\"" <a@example.org>', ['name' => 'Say "hi, you"', 'email' => 'a@example.org']],
		'unquoted name'           => ['Ops Team <ops@example.org>,x@example.org', ['name' => 'Ops Team', 'email' => 'ops@example.org']],
		'comma inside the angles' => ['<a,b@example.org>, c@example.org', ['name' => '', 'email' => 'a,b@example.org']],
		'leading empty entries'   => [' , ,ops@example.org', ['name' => '', 'email' => 'ops@example.org']],
		'nothing usable'          => [' , ', null],
		'empty'                   => ['', null],
	]);
});

it('passes array attachments and headers through', function () {
	thold_test_dispatch_mail('ops@example.org', '', ['X-Thold' => '1'], [['attachment' => 'graph']]);

	$sent = $GLOBALS['thold_test_notification_sent'];

	expect($sent[0]['options']['email']['headers'])->toBe(['X-Thold' => '1']);
	expect($sent[0]['options']['email']['attachments'])->toBe([['attachment' => 'graph']]);
});

it('uses the whole recipient string when it holds no usable address', function () {
	thold_test_dispatch_mail(' , ');

	expect($GLOBALS['thold_test_notification_sent'][0]['recipients'])->toBe(' , ');
});

it('retries with mailer when the notification API reports a failed delivery', function () {
	$GLOBALS['thold_test_notification_result'] = false;
	CactiStubs::willReturn('mailer', 'simulated-mailer-error');

	expect(thold_test_dispatch_mail())->toBe('simulated-mailer-error');
	expect($GLOBALS['thold_test_notification_sent'])->toHaveCount(1);
	expect(CactiStubs::$mail)->toHaveCount(1);
});

it('delivers through mailer when the notification API fails and mailer succeeds', function () {
	$GLOBALS['thold_test_notification_result'] = false;

	expect(thold_test_dispatch_mail())->toBe('');
	expect(CactiStubs::$mail)->toHaveCount(1);
});

it('uses mailer when the notification dependencies are missing', function () {
	$GLOBALS['thold_test_notification_deps'] = false;

	expect(thold_test_dispatch_mail())->toBe('');
	expect($GLOBALS['thold_test_notification_sent'])->toBe([]);
	expect(CactiStubs::$mail)->toHaveCount(1);
});

it('uses mailer for headers or attachments the notification API cannot carry', function () {
	thold_test_dispatch_mail('ops@example.org', '', 'X-Thold: 1');
	thold_test_dispatch_mail('ops@example.org', '', [], '/tmp/graph.png');

	expect($GLOBALS['thold_test_notification_sent'])->toBe([]);
	expect(CactiStubs::$mail)->toHaveCount(2);
	expect(CactiStubs::$mail[1]['attachments'])->toBe('/tmp/graph.png');
});

it('falls back to mailer when the core cannot send to multiple recipients', function () {
	$GLOBALS['thold_test_notification_api'] = false;
	CactiStubs::willReturn('mailer', 'simulated-mailer-error');

	expect(thold_test_dispatch_mail())->toBe('simulated-mailer-error');
	expect($GLOBALS['thold_test_notification_sent'])->toBe([]);
	expect(CactiStubs::$mail)->toHaveCount(1);
	expect(CactiStubs::$mail[0]['to'])->toBe('ops@example.org,noc@example.org');
});
