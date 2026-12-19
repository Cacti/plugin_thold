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
 * Tag substitution in thold_replace_threshold_tags().
 *
 * The threshold trigger commands are admin-configured templates, but the
 * values substituted into them come from the device table and from user-edited
 * notes. In $shell mode every such value must be quoted so it cannot terminate
 * the command and start another. Email and HTML callers must be unaffected.
 */
beforeAll(function (): void {
	TestCase::loadPluginSource('includes/functions.php');

	// Defines $thold_types, which the <THOLDTYPE> substitution reads.
	TestCase::loadPluginSourceAlways('includes/arrays.php');
});

function replace_tags_threshold(array $overrides = []): array {
	return $overrides + [
		'id'                 => 1,
		'name_cache'         => 'CPU',
		'notes'              => '',
		'dnotes'             => '',
		'external_id'        => '',
		'thold_type'         => 0,
		'thold_hi'           => 90,
		'thold_low'          => 10,
		'thold_fail_trigger' => 3,
		'time_hi'            => 80,
		'time_low'           => 20,
		'time_fail_trigger'  => 2,
		'time_fail_length'   => 300,
		'local_data_id'      => 4,
	];
}

function replace_tags_device(array $overrides = []): array {
	return $overrides + [
		'description' => 'router1',
		'hostname'    => '10.0.0.1',
		'location'    => 'rack 4',
		'site_id'     => 1,
	];
}

function replace_tags_substitute(string $text, array $thold, array $device, bool $shell, mixed $currentval = 42, string $dataSourceName = 'traffic_in'): string {
	return thold_replace_threshold_tags($text, $thold, $device, $currentval, 7, $dataSourceName, $shell);
}

describe('thold_replace_threshold_tags()', function (): void {
	$device_derived_tags = [
		'description' => ['<DESCRIPTION>', 'description', 'device'],
		'hostname'    => ['<HOSTNAME>', 'hostname', 'device'],
		'location'    => ['<LOCATION>', 'location', 'device'],
		'notes'       => ['<NOTES>', 'notes', 'threshold'],
		'device note' => ['<DEVICENOTE>', 'dnotes', 'threshold'],
		'external id' => ['<EXTERNALID>', 'external_id', 'threshold'],
		'name'        => ['<THRESHOLDNAME>', 'name_cache', 'threshold'],
	];

	it('quotes every device-derived tag in shell mode', function (string $tag, string $column, string $source): void {
		$payload = '; touch /tmp/pwned';
		$thold   = replace_tags_threshold($source === 'threshold' ? [$column => $payload] : []);
		$device  = replace_tags_device($source === 'device' ? [$column => $payload] : []);

		$result = replace_tags_substitute("/usr/bin/alert $tag", $thold, $device, true);

		expect($result)->toContain(escapeshellarg($payload))
			->not->toContain('alert ; touch');
	})->with($device_derived_tags);

	/*
	 * A device-controlled value (e.g. description) can contain another tag's
	 * literal placeholder text (e.g. "<HOSTNAME>"). Every value is
	 * substituted in a single strtr() pass over the original text, so that
	 * literal text is never re-scanned and substituted a second time - it
	 * can't land a later value's shell metacharacters outside of its own
	 * quoting.
	 */
	it('does not re-substitute a tag literal inside another value in shell mode', function (): void {
		$thold  = replace_tags_threshold();
		$device = replace_tags_device([
			'description' => '<HOSTNAME>',
			'hostname'    => '; touch /tmp/pwned',
		]);

		$result = replace_tags_substitute('/usr/bin/alert <DESCRIPTION> <HOSTNAME>', $thold, $device, true);

		expect($result)->toContain(escapeshellarg('<HOSTNAME>'))
			->toContain(escapeshellarg('; touch /tmp/pwned'))
			->not->toContain("''; touch");
	});

	it('leaves device-derived tags unquoted in email mode', function (string $tag, string $column, string $source): void {
		$thold  = replace_tags_threshold($source === 'threshold' ? [$column => "O'Brien"] : []);
		$device = replace_tags_device($source === 'device' ? [$column => "O'Brien"] : []);

		$result = replace_tags_substitute("Alert on $tag", $thold, $device, false);

		expect($result)->toContain("O'Brien")
			->not->toContain("'O'\\''Brien'");
	})->with($device_derived_tags);

	/*
	 * The site name comes from the sites table, which an operator edits, so it
	 * needs the same treatment as the device columns.
	 */
	it('quotes the site name in shell mode', function (): void {
		CactiStubs::willReturn('db_fetch_cell_prepared', '$(id)');

		$result = replace_tags_substitute('/usr/bin/alert <SITE>', replace_tags_threshold(), replace_tags_device(), true);

		expect($result)->toContain(escapeshellarg('$(id)'));
	});

	it('falls back to Default when the device has no site', function (): void {
		CactiStubs::willReturn('db_fetch_cell_prepared', '');

		$result = replace_tags_substitute('site=<SITE>', replace_tags_threshold(), replace_tags_device(), false);

		expect($result)->toBe('site=Default');
	});

	/*
	 * The current reading is an RRD value rather than a number in every case;
	 * it must not be able to extend the command line either.
	 */
	it('quotes the current value in shell mode', function (): void {
		$result = replace_tags_substitute('/usr/bin/alert <CURRENTVALUE>', replace_tags_threshold(), replace_tags_device(), true, '; id');

		expect($result)->toContain(escapeshellarg('; id'))
			->not->toContain('alert ; id');
	});

	it('leaves the current value unquoted in email mode', function (): void {
		$result = replace_tags_substitute('value=<CURRENTVALUE>', replace_tags_threshold(), replace_tags_device(), false, 42);

		expect($result)->toBe('value=42');
	});

	/*
	 * The data source name is read straight from the data source table; a
	 * name containing shell metacharacters must not be able to break out of
	 * the configured trigger command.
	 */
	it('quotes the data source name in shell mode', function (): void {
		$result = replace_tags_substitute('/usr/bin/alert <DSNAME>', replace_tags_threshold(), replace_tags_device(), true, 42, '; touch /tmp/pwned');

		expect($result)->toContain(escapeshellarg('; touch /tmp/pwned'))
			->not->toContain('alert ; touch');
	});

	it('leaves the data source name unquoted in email mode', function (): void {
		$result = replace_tags_substitute('ds=<DSNAME>', replace_tags_threshold(), replace_tags_device(), false, 42, "O'Brien");

		expect($result)->toBe("ds=O'Brien");
	});

	it('substitutes graph and threshold identifiers', function (): void {
		$result = replace_tags_substitute('<GRAPHID>/<THOLD_ID>', replace_tags_threshold(['id' => 5]), replace_tags_device(), false);

		expect($result)->toBe('7/5');
	});

	it('substitutes static threshold bounds', function (): void {
		$result = replace_tags_substitute('<HI>/<LOW>/<TRIGGER>', replace_tags_threshold(), replace_tags_device(), false);

		expect($result)->toBe('90/10/3');
	});

	/*
	 * A time-based threshold reports its own bounds and a duration rather than
	 * the static ones.
	 */
	it('substitutes time bounds for a time-based threshold', function (): void {
		$result = replace_tags_substitute('[<HI>][<LOW>][<TRIGGER>]', replace_tags_threshold(['thold_type' => 2]), replace_tags_device(), false);

		expect($result)->toBe('[80][20][2]');
	});

	/*
	 * A baseline threshold has neither static nor time bounds, so the tags
	 * resolve to empty rather than being left in the output.
	 */
	it('clears the bound tags for a baseline threshold', function (): void {
		$result = replace_tags_substitute('[<HI>][<LOW>][<TRIGGER>][<DURATION>]', replace_tags_threshold(['thold_type' => 1]), replace_tags_device(), false);

		expect($result)->toBe('[][][][]');
	});

	it('has no duration for a static threshold', function (): void {
		$result = replace_tags_substitute('[<DURATION>]', replace_tags_threshold(), replace_tags_device(), false);

		expect($result)->toBe('[]');
	});

	it('renders a link to the graph for the URL tag', function (): void {
		CactiStubs::$configOptions['base_url'] = 'http://cacti.example.org';

		$result = replace_tags_substitute('<URL>', replace_tags_threshold(), replace_tags_device(), false);

		expect($result)->toContain('graph.php?local_graph_id=7');
	});

	/*
	 * The rendered <a href='...'>...</a> markup contains literal single
	 * quotes, so in $shell mode the whole substituted value must be quoted
	 * as one token or those quotes would terminate the command early.
	 */
	it('quotes the URL tag in shell mode', function (): void {
		CactiStubs::$configOptions['base_url'] = 'http://cacti.example.org';

		$result = replace_tags_substitute('/usr/bin/alert <URL>', replace_tags_threshold(), replace_tags_device(), true);

		expect($result)->toContain(
			escapeshellarg("<a href='http://cacti.example.org/graph.php?local_graph_id=7'>" . __('Link to Graph in Cacti', 'thold') . '</a>')
		)->not->toContain("alert <a href='");
	});

	it('substitutes the threshold type name', function (): void {
		$result = replace_tags_substitute('<THOLDTYPE>', replace_tags_threshold(), replace_tags_device(), false);

		expect($result)->toBe('High / Low');
	});

	it('leaves the tag in place for an unknown threshold type', function (): void {
		$result = replace_tags_substitute('<THOLDTYPE>', replace_tags_threshold(['thold_type' => 99]), replace_tags_device(), false);

		expect($result)->toBe('<THOLDTYPE>');
	});

	it('returns text without tags unchanged', function (): void {
		$result = replace_tags_substitute('nothing to replace', replace_tags_threshold(), replace_tags_device(), true);

		expect($result)->toBe('nothing to replace');
	});

	/*
	 * An HTML email body must not let a device or threshold value inject
	 * markup.
	 */
	it('escapes every device-derived tag in HTML mode', function (string $tag, string $column, string $source): void {
		$payload = '<script>alert(1)</script>';
		$thold   = replace_tags_threshold($source === 'threshold' ? [$column => $payload] : []);
		$device  = replace_tags_device($source === 'device' ? [$column => $payload] : []);

		$result = thold_replace_threshold_tags("<b>$tag</b>", $thold, $device, 42, 7, 'traffic_in', html: true);

		expect($result)->toBe('<b>&lt;script&gt;alert(1)&lt;/script&gt;</b>');
	})->with($device_derived_tags);

	it('escapes the site, data source, and current value in HTML mode', function (): void {
		CactiStubs::willReturn('db_fetch_cell_prepared', '<i>site</i>');

		$thold  = replace_tags_threshold();
		$device = replace_tags_device();

		$result = thold_replace_threshold_tags('<SITE>|<DSNAME>|<CURRENTVALUE>', $thold, $device, '<u>', 7, '<s>', html: true);

		expect($result)->toBe('&lt;i&gt;site&lt;/i&gt;|&lt;s&gt;|&lt;u&gt;');
	});

	/*
	 * The <URL> tag is the plugin's own link markup, so it stays a link.
	 */
	it('keeps the URL tag as a link in HTML mode', function (): void {
		CactiStubs::$configOptions['base_url'] = 'http://cacti.example.org';

		$thold  = replace_tags_threshold();
		$device = replace_tags_device();

		$result = thold_replace_threshold_tags('<URL>', $thold, $device, 42, 7, 'traffic_in', html: true);

		expect($result)->toStartWith("<a href='http://cacti.example.org/graph.php?local_graph_id=7'>");
	});

	/*
	 * Plain text, syslog and SNMP callers keep the raw value.
	 */
	it('leaves markup in values alone in text mode', function (): void {
		$result = replace_tags_substitute('<DESCRIPTION>', replace_tags_threshold(), replace_tags_device(['description' => '<b>router</b>']), false);

		expect($result)->toBe('<b>router</b>');
	});
});
