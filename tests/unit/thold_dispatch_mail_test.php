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
 * the core offers it and falls back to mailer() on older cores.
 *
 * The notification API functions are declared once for the whole test process,
 * so they only report the API as available while a test turns the switch on.
 */

if (!function_exists('api_notification_email_supports_multiple_to')) {
	function api_notification_email_supports_multiple_to() {
		return !empty($GLOBALS['thold_test_notification_api']);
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
	$GLOBALS['thold_test_notification_sent']   = [];
	$GLOBALS['thold_test_notification_result'] = true;
});

afterEach(function () {
	unset($GLOBALS['thold_test_notification_api'], $GLOBALS['thold_test_notification_sent'], $GLOBALS['thold_test_notification_result']);
});

it('sends through api_notification_send when the core supports multiple recipients', function () {
	expect(thold_test_dispatch_mail('ops@example.org, noc@example.org', 'bcc@example.org'))->toBe('');

	$sent = $GLOBALS['thold_test_notification_sent'];

	expect($sent)->toHaveCount(1);
	expect($sent[0]['subject'])->toBe('ALERT: Disk');
	expect($sent[0]['recipients'])->toBe('ops@example.org');
	expect($sent[0]['channels'])->toBe(['email']);
	expect($sent[0]['options']['email']['to'])->toBe('ops@example.org, noc@example.org');
	expect($sent[0]['options']['email']['bcc'])->toBe('bcc@example.org');
	expect($sent[0]['options']['email']['cc'])->toBeNull();
	expect($sent[0]['options']['email']['reply_to'])->toBeNull();
	expect($sent[0]['options']['email']['html'])->toBeTrue();
	expect(CactiStubs::$mail)->toBe([]);
});

it('passes array attachments and headers through and ignores other types', function () {
	thold_test_dispatch_mail('ops@example.org', '', ['X-Thold' => '1'], [['attachment' => 'graph']]);
	thold_test_dispatch_mail('ops@example.org', '', 'not-an-array', 'not-an-array');

	$sent = $GLOBALS['thold_test_notification_sent'];

	expect($sent[0]['options']['email']['headers'])->toBe(['X-Thold' => '1']);
	expect($sent[0]['options']['email']['attachments'])->toBe([['attachment' => 'graph']]);
	expect($sent[1]['options']['email']['headers'])->toBe([]);
	expect($sent[1]['options']['email']['attachments'])->toBe([]);
});

it('uses the whole recipient string when it holds no usable address', function () {
	thold_test_dispatch_mail(' , ');

	expect($GLOBALS['thold_test_notification_sent'][0]['recipients'])->toBe(' , ');
});

it('reports a failed delivery through the notification API', function () {
	$GLOBALS['thold_test_notification_result'] = false;

	expect(thold_test_dispatch_mail())->toBe('Notification delivery failed via api_notification_send.');
});

it('falls back to mailer when the core cannot send to multiple recipients', function () {
	$GLOBALS['thold_test_notification_api'] = false;
	CactiStubs::willReturn('mailer', 'simulated-mailer-error');

	expect(thold_test_dispatch_mail())->toBe('simulated-mailer-error');
	expect($GLOBALS['thold_test_notification_sent'])->toBe([]);
	expect(CactiStubs::$mail)->toHaveCount(1);
	expect(CactiStubs::$mail[0]['to'])->toBe('ops@example.org,noc@example.org');
});
