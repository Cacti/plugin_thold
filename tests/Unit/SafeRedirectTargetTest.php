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
 * Return URLs taken from the session or the Referer header must not send the
 * user to another site (#758).
 */
final class SafeRedirectTargetTest extends TestCase {
	/**
	 * @return void
	 */
	public static function setUpBeforeClass(): void {
		self::loadPluginSource('includes/functions.php');
	}

	/**
	 * @return void
	 */
	protected function tearDown(): void {
		unset($_SERVER['HTTP_HOST']);

		parent::tearDown();
	}

	/**
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function targetProvider(): array {
		return [
			'relative page'           => ['thold.php?tab=thold', 'thold.php?tab=thold'],
			'absolute path'           => ['/cacti/graphs_new.php?host_id=3', '/cacti/graphs_new.php?host_id=3'],
			'same host'               => ['https://cacti.example.com/cacti/thold.php', 'https://cacti.example.com/cacti/thold.php'],
			'same host, other case'   => ['https://CACTI.example.com/cacti/thold.php', 'https://CACTI.example.com/cacti/thold.php'],
			'empty'                   => ['', 'fallback.php'],
			'other host'              => ['https://evil.example.net/cacti/thold.php', 'fallback.php'],
			'same host, other port'   => ['https://cacti.example.com:8443/cacti/thold.php', 'fallback.php'],
			'scheme-relative'         => ['//evil.example.net/x', 'fallback.php'],
			'backslash host trick'    => ['/\\evil.example.net', 'fallback.php'],
			'double backslash'        => ['\\\\evil.example.net/thold.php', 'fallback.php'],
			'encoded backslash'       => ['/%5Cevil.example.net', 'fallback.php'],
			'backslash in path'       => ['thold.php\\..\\x', 'fallback.php'],
			'bare double slash'       => ['//', 'fallback.php'],
			'javascript scheme'       => ['javascript:alert(1)', 'fallback.php'],
			'scheme without host'     => ['https:thold.php', 'fallback.php'],
			'unparseable'             => ['https:///thold.php', 'fallback.php'],
			'raw tab before host'     => ["/\t/evil.example.net/thold.php", 'fallback.php'],
			'encoded tab before host' => ['/%09/evil.example.net/thold.php', 'fallback.php'],
			'other control character' => ["/\x0b/evil.example.net/thold.php", 'fallback.php'],
			'encoded query value'     => ['thold.php?rfilter=a%2Fb', 'thold.php?rfilter=a/b'],
		];
	}

	/**
	 * @dataProvider targetProvider
	 *
	 * @param string $url      Candidate return URL.
	 * @param string $expected Redirect target.
	 *
	 * @return void
	 */
	public function testRedirectTarget(string $url, string $expected): void {
		$_SERVER['HTTP_HOST'] = 'cacti.example.com';

		$this->assertSame($expected, thold_safe_redirect_target($url, 'fallback.php'));
	}

	/**
	 * @return void
	 */
	public function testAbsoluteUrlFallsBackWithoutAKnownHost(): void {
		$this->assertSame('fallback.php', thold_safe_redirect_target('https://cacti.example.com/cacti/thold.php', 'fallback.php'));
	}

	/**
	 * @return void
	 */
	public function testSessionAndRefererReturnUrlsAreVetted(): void {
		$plugin = dirname(__DIR__, 2);

		foreach (['thold.php', 'thold_templates.php', 'includes/webapi.php'] as $file) {
			$source = (string) file_get_contents($plugin . '/' . $file);

			$this->assertDoesNotMatchRegularExpression(
				'/\$return_to\s*=\s*\$_(SESSION|SERVER)\[/',
				$source,
				"$file assigns a session or referrer URL to \$return_to without thold_safe_redirect_target()"
			);
		}
	}

	/**
	 * @return void
	 */
	public function testCancelReturnsToALocalPageAndEscapesTheQueryString(): void {
		$_SERVER['HTTP_HOST'] = 'cacti.example.com';
		$url = 'https://cacti.example.com/graph.php?id=1&view=2';

		$this->assertSame('https://cacti.example.com/graph.php?id=1&amp;view=2', html_escape(thold_safe_redirect_target($url, 'thold.php')));
		$this->assertSame('thold.php', thold_safe_redirect_target('https://other.example.org/thold.php', 'thold.php'));
		$source = file_get_contents(dirname(__DIR__, 2) . '/thold.php');
		$this->assertStringContainsString("\$returnTo = html_escape(thold_safe_redirect_target(\$_SESSION['data_return']", $source);
	}
}
