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
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 */

/**
 * Verify thold_dispatch_mail() uses api_notification_send() when available
 * and falls back to legacy mailer() on older Cacti cores.
 */
final class TholdNotificationApiDispatchTest extends TestCase {
	public static function setUpBeforeClass(): void {
		self::loadPluginSource('includes/functions.php');
	}

	public function testLegacyFallbackUsesMailerWhenApiUnavailable(): void {
		CactiStubs::willReturn('mailer', 'simulated-mailer-error');

		$err = thold_dispatch_mail(
			['cacti@example.org', 'Cacti'],
			'ops@example.org,noc@example.org',
			'',
			'',
			'',
			'ALERT: CPU',
			'<b>High</b>',
			'High',
			null,
			[],
			true
		);

		$this->assertSame('simulated-mailer-error', $err);
	}

	public function testDispatchesThroughApiNotificationSendWhenAvailable(): void {
		$bootstrap = dirname(__DIR__) . '/bootstrap-unit.php';
		$notify    = dirname(__DIR__, 2) . '/includes/notify.php';

		$probe = <<<'PHP'
require $argv[1];
function api_notification_email_supports_multiple_to(): bool { return true; }
function api_notification_send(string $subject, string $content, $recipients, array $channels = ['email'], array $options = []): bool {
	$GLOBALS['captured_notify'] = compact('subject', 'content', 'recipients', 'channels', 'options');
	return true;
}
require $argv[2];
$err = thold_dispatch_mail(['cacti@example.org', 'Cacti'], 'ops@example.org,noc@example.org', '', 'bcc@example.org', '', 'ALERT: Disk', '<b>Full</b>', 'Full', null, [], true);
echo json_encode(['err' => $err, 'captured' => $GLOBALS['captured_notify']]);
PHP;

		$cmd = sprintf(
			'%s -r %s %s %s',
			escapeshellarg(PHP_BINARY),
			escapeshellarg($probe),
			escapeshellarg($bootstrap),
			escapeshellarg($notify)
		);
		$out = [];
		$rc  = 0;
		exec($cmd, $out, $rc);

		$this->assertSame(0, $rc);
		$decoded = json_decode(implode("\n", $out), true, 512, JSON_THROW_ON_ERROR);
		$this->assertSame('', $decoded['err']);
		$this->assertSame('ALERT: Disk', $decoded['captured']['subject']);
		$this->assertSame('ops@example.org', $decoded['captured']['recipients']);
		$this->assertSame(['email'], $decoded['captured']['channels']);
		$this->assertSame('ops@example.org,noc@example.org', $decoded['captured']['options']['email']['to']);
		$this->assertSame('bcc@example.org', $decoded['captured']['options']['email']['bcc']);
	}
}
