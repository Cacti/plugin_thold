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
 * This was the block repeated at every send site in thold_check_threshold(),
 * so the rules it carries -- when a mail is skipped, which body is built --
 * could only be reached by driving a whole poll.
 */
final class TholdMailNotificationTest extends TestCase {
	/**
	 * @return void
	 */
	public static function setUpBeforeClass(): void {
		self::loadPluginSource('includes/functions.php');
	}

	/**
	 * @param array<string, mixed> $overrides
	 *
	 * @return array<string, mixed>
	 */
	private function threshold(array $overrides = []) {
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

	/**
	 * @return array<string, mixed>
	 */
	private function device() {
		return [
			'id'          => 2,
			'description' => 'core-switch-1',
			'hostname'    => '10.0.0.1',
			'location'    => 'rack 4',
			'site_id'     => 1,
		];
	}

	/**
	 * @param string               $recipients
	 * @param array<string, mixed> $overrides
	 * @param string               $type
	 *
	 * @return string
	 */
	private function deliver($recipients, array $overrides = [], $type = 'alert') {
		$thold  = $this->threshold($overrides);
		$device = $this->device();

		return thold_mail_notification($recipients, 'bcc@example.org', 'ALERT: CPU', $type, 4, [], $thold, $device);
	}

	/**
	 * @return void
	 */
	public function testRecipientsReceiveTheNotification(): void {
		$this->deliver('ops@example.org');

		$this->assertCount(1, CactiStubs::$mail);
		$this->assertSame('ops@example.org', CactiStubs::$mail[0]['to']);
		$this->assertSame('bcc@example.org', CactiStubs::$mail[0]['bcc']);
		$this->assertSame('ALERT: CPU', CactiStubs::$mail[0]['subject']);
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function emptyRecipientProvider() {
		return [
			'empty string' => [''],
			'whitespace'   => ['   '],
		];
	}

	/**
	 * @dataProvider emptyRecipientProvider
	 *
	 * @param string $recipients
	 *
	 * @return void
	 */
	public function testNothingIsSentWithoutRecipients($recipients): void {
		$this->assertSame('', $this->deliver($recipients));
		$this->assertSame([], CactiStubs::$mail);
	}

	/**
	 * acknowledgment = "on" means the breach is waiting for the operator, not
	 * that it was acknowledged, so alerts and warnings still go out (#729).
	 *
	 * @return void
	 */
	public function testAlertAwaitingAcknowledgmentIsMailed(): void {
		$this->assertNotSame('', $this->deliver('ops@example.org', ['acknowledgment' => 'on']));
		$this->assertCount(1, CactiStubs::$mail);
	}

	/**
	 * A restoral is mailed before the operator acknowledged the breach too
	 * (#747).
	 *
	 * @return void
	 */
	public function testRestoralAwaitingAcknowledgmentIsMailed(): void {
		$this->assertNotSame('', $this->deliver('ops@example.org', ['acknowledgment' => 'on'], 'restoral'));
		$this->assertCount(1, CactiStubs::$mail);
	}

	/**
	 * Building the body queries, so an empty recipient list must not pay for a
	 * message nobody receives.
	 *
	 * @return void
	 */
	public function testNoMessageIsBuiltWhenThereIsNoOneToMail(): void {
		$this->deliver('');

		// Composing a body resolves the device's site; skipping it must not.
		$site_lookups = array_filter(CactiStubs::$calls, static function ($call) {
			return strpos($call['sql'], 'FROM sites') !== false;
		});

		$this->assertSame([], array_values($site_lookups));
	}

	/**
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function textTypeProvider() {
		return [
			'alert'    => ['alert', 'thold_alert_text'],
			'warning'  => ['warning', 'thold_warning_text'],
			'restoral' => ['restoral', 'thold_restoral_text'],
		];
	}

	/**
	 * Each class of notification takes its body from its own setting.
	 *
	 * @dataProvider textTypeProvider
	 *
	 * @param string $type
	 * @param string $option
	 *
	 * @return void
	 */
	public function testEachNotificationClassUsesItsOwnBody($type, $option): void {
		CactiStubs::$configOptions[$option] = 'body for ' . $type;

		$this->assertSame('body for ' . $type, $this->deliver('ops@example.org', [], $type));
	}

	/**
	 * @return void
	 */
	public function testTheSentMessageIsReturnedForReuse(): void {
		CactiStubs::$configOptions['thold_alert_text'] = 'the body';

		$this->assertSame('the body', $this->deliver('ops@example.org'));
	}

	/**
	 * @return void
	 */
	public function testTheListFormatIsResolvedEvenWhenNothingIsSent(): void {
		$this->deliver('');

		$format_lookups = array_filter(CactiStubs::$calls, static function ($call) {
			return strpos($call['sql'], 'format_file') !== false;
		});

		$this->assertNotEmpty($format_lookups);
	}

	/**
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function bodyOptionProvider() {
		return [
			'alert'    => ['alert', 'thold_alert_text'],
			'warning'  => ['warning', 'thold_warning_text'],
			'restoral' => ['restoral', 'thold_restoral_text'],
		];
	}

	/**
	 * The device description and the threshold notes are typed by users; in
	 * the HTML body they must arrive as text, while the <URL> link stays a link.
	 *
	 * @dataProvider bodyOptionProvider
	 *
	 * @param string $type
	 * @param string $option
	 *
	 * @return void
	 */
	public function testTheHtmlBodyEscapesDeviceAndThresholdValues($type, $option): void {
		CactiStubs::$configOptions['base_url'] = 'http://cacti.example.org';
		CactiStubs::$configOptions[$option]    = '<p><DESCRIPTION> <NOTES> <URL></p>';

		$thold  = $this->threshold(['notes' => '<img src=x onerror=alert(1)> on <HOSTNAME>']);
		$device = ['description' => '<script>alert(1)</script>'] + $this->device();

		$body = thold_mail_notification('ops@example.org', '', 'ALERT', $type, 4, [], $thold, $device);

		$this->assertStringStartsWith('<p>&lt;script&gt;alert(1)&lt;/script&gt; &lt;img src=x onerror=alert(1)&gt; on 10.0.0.1 <a href=', $body);
		$this->assertStringNotContainsString('<script>', $body);
		$this->assertStringNotContainsString('<img', $body);
	}

	/**
	 * Tags written in the threshold notes still expand in the HTML body: <URL>
	 * becomes a link rather than escaped markup, and <GRAPH> is left for
	 * thold_mail() to embed.
	 *
	 * @return void
	 */
	public function testTagsInTheNotesStillExpandInTheHtmlBody(): void {
		CactiStubs::$configOptions['base_url']          = 'http://cacti.example.org';
		CactiStubs::$configOptions['thold_alert_text'] = '<p><NOTES></p>';

		$thold  = $this->threshold(['notes' => 'a < b <URL> <GRAPH>']);
		$device = $this->device();

		$body = thold_mail_notification('ops@example.org', '', 'ALERT', 'alert', 4, [], $thold, $device);

		$this->assertStringStartsWith('<p>a &lt; b <a href=', $body);
		$this->assertStringNotContainsString('&lt;a href', $body);
		$this->assertStringContainsString('<GRAPH>', $body);
	}

	/**
	 * Only the notification tags survive in the notes; uppercase HTML that
	 * merely looks like a tag is escaped.
	 *
	 * @return void
	 */
	public function testUppercaseHtmlInTheNotesIsEscaped(): void {
		CactiStubs::$configOptions['thold_alert_text'] = '<p><NOTES></p>';

		$thold  = $this->threshold(['notes' => '<SCRIPT>alert(1)</SCRIPT> <B>forged</B> <HOSTNAME>']);
		$device = $this->device();

		$body = thold_mail_notification('ops@example.org', '', 'ALERT', 'alert', 4, [], $thold, $device);

		$this->assertSame('<p>&lt;SCRIPT&gt;alert(1)&lt;/SCRIPT&gt; &lt;B&gt;forged&lt;/B&gt; 10.0.0.1</p>', $body);
	}

	/**
	 * The subject is a plain-text header, but <SUBJECT> puts it in the HTML
	 * body; the text alternative reads as typed.
	 *
	 * @return void
	 */
	public function testTheSubjectIsEscapedOnlyWhereItIsPlacedInTheHtmlBody(): void {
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
	}
}
