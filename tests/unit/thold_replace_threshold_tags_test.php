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
 * Tag substitution in thold_replace_threshold_tags().
 *
 * The threshold trigger commands are admin-configured templates, but the
 * values substituted into them come from the device table and from user-edited
 * notes. In $shell mode every such value must be quoted so it cannot terminate
 * the command and start another. Email and HTML callers must be unaffected.
 */

function thold_test_thold_replace_threshold_tags_threshold(array $overrides = []) {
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

function thold_test_thold_replace_threshold_tags_device(array $overrides = []) {
		return $overrides + [
			'description' => 'router1',
			'hostname'    => '10.0.0.1',
			'location'    => 'rack 4',
			'site_id'     => 1,
		];

}

function thold_test_thold_replace_threshold_tags_substitute($text, array $thold, array $device, $shell, $currentval = 42, $dataSourceName = 'traffic_in') {
		return thold_replace_threshold_tags($text, $thold, $device, $currentval, 7, $dataSourceName, $shell);

}

beforeAll(function () {
		thold_load_source('includes/functions.php');

		// Defines $thold_types, which the <THOLDTYPE> substitution reads.
		thold_load_source_always('includes/arrays.php');
	
});

it('shell mode quotes every device derived tag', function ($tag, $column, $source) {
		$payload = '; touch /tmp/pwned';
		$thold   = thold_test_thold_replace_threshold_tags_threshold($source === 'threshold' ? [$column => $payload] : []);
		$device  = thold_test_thold_replace_threshold_tags_device($source === 'device' ? [$column => $payload] : []);

		$result = thold_test_thold_replace_threshold_tags_substitute("/usr/bin/alert $tag", $thold, $device, true);

		expect($result)->toContain(escapeshellarg($payload));
		expect($result)->not->toContain('alert ; touch');
	
})->with(function () {
		return [
			'description' => ['<DESCRIPTION>', 'description', 'device'],
			'hostname'    => ['<HOSTNAME>', 'hostname', 'device'],
			'location'    => ['<LOCATION>', 'location', 'device'],
			'notes'       => ['<NOTES>', 'notes', 'threshold'],
			'device note' => ['<DEVICENOTE>', 'dnotes', 'threshold'],
			'external id' => ['<EXTERNALID>', 'external_id', 'threshold'],
			'name'        => ['<THRESHOLDNAME>', 'name_cache', 'threshold'],
		];
	
});

it('shell mode does not re substitute a tag literal inside another value', function () {
		$thold  = thold_test_thold_replace_threshold_tags_threshold();
		$device = thold_test_thold_replace_threshold_tags_device([
			'description' => '<HOSTNAME>',
			'hostname'    => '; touch /tmp/pwned',
		]);

		$result = thold_test_thold_replace_threshold_tags_substitute('/usr/bin/alert <DESCRIPTION> <HOSTNAME>', $thold, $device, true);

		expect($result)->toContain(escapeshellarg('<HOSTNAME>'));
		expect($result)->toContain(escapeshellarg('; touch /tmp/pwned'));
		expect($result)->not->toContain("''; touch");
	
});

it('email mode leaves device derived tags unquoted', function ($tag, $column, $source) {
		$thold  = thold_test_thold_replace_threshold_tags_threshold($source === 'threshold' ? [$column => "O'Brien"] : []);
		$device = thold_test_thold_replace_threshold_tags_device($source === 'device' ? [$column => "O'Brien"] : []);

		$result = thold_test_thold_replace_threshold_tags_substitute("Alert on $tag", $thold, $device, false);

		expect($result)->toContain("O'Brien");
		expect($result)->not->toContain("'O'\\''Brien'");
	
})->with(function () {
		return [
			'description' => ['<DESCRIPTION>', 'description', 'device'],
			'hostname'    => ['<HOSTNAME>', 'hostname', 'device'],
			'location'    => ['<LOCATION>', 'location', 'device'],
			'notes'       => ['<NOTES>', 'notes', 'threshold'],
			'device note' => ['<DEVICENOTE>', 'dnotes', 'threshold'],
			'external id' => ['<EXTERNALID>', 'external_id', 'threshold'],
			'name'        => ['<THRESHOLDNAME>', 'name_cache', 'threshold'],
		];
	
});

it('shell mode quotes the site name', function () {
		CactiStubs::willReturn('db_fetch_cell_prepared', '$(id)');

		$result = thold_test_thold_replace_threshold_tags_substitute('/usr/bin/alert <SITE>', thold_test_thold_replace_threshold_tags_threshold(), thold_test_thold_replace_threshold_tags_device(), true);

		expect($result)->toContain(escapeshellarg('$(id)'));
	
});

it('site falls back to default when the device has no site', function () {
		CactiStubs::willReturn('db_fetch_cell_prepared', '');

		$result = thold_test_thold_replace_threshold_tags_substitute('site=<SITE>', thold_test_thold_replace_threshold_tags_threshold(), thold_test_thold_replace_threshold_tags_device(), false);

		expect($result)->toBe('site=Default');
	
});

it('shell mode quotes the current value', function () {
		$result = thold_test_thold_replace_threshold_tags_substitute('/usr/bin/alert <CURRENTVALUE>', thold_test_thold_replace_threshold_tags_threshold(), thold_test_thold_replace_threshold_tags_device(), true, '; id');

		expect($result)->toContain(escapeshellarg('; id'));
		expect($result)->not->toContain('alert ; id');
	
});

it('email mode leaves the current value unquoted', function () {
		$result = thold_test_thold_replace_threshold_tags_substitute('value=<CURRENTVALUE>', thold_test_thold_replace_threshold_tags_threshold(), thold_test_thold_replace_threshold_tags_device(), false, 42);

		expect($result)->toBe('value=42');
	
});

it('shell mode quotes the data source name', function () {
		$result = thold_test_thold_replace_threshold_tags_substitute('/usr/bin/alert <DSNAME>', thold_test_thold_replace_threshold_tags_threshold(), thold_test_thold_replace_threshold_tags_device(), true, 42, '; touch /tmp/pwned');

		expect($result)->toContain(escapeshellarg('; touch /tmp/pwned'));
		expect($result)->not->toContain('alert ; touch');
	
});

it('email mode leaves the data source name unquoted', function () {
		$result = thold_test_thold_replace_threshold_tags_substitute('ds=<DSNAME>', thold_test_thold_replace_threshold_tags_threshold(), thold_test_thold_replace_threshold_tags_device(), false, 42, "O'Brien");

		expect($result)->toBe("ds=O'Brien");
	
});

it('graph and threshold identifiers are substituted', function () {
		$result = thold_test_thold_replace_threshold_tags_substitute('<GRAPHID>/<THOLD_ID>', thold_test_thold_replace_threshold_tags_threshold(['id' => 5]), thold_test_thold_replace_threshold_tags_device(), false);

		expect($result)->toBe('7/5');
	
});

it('static threshold bounds are substituted', function () {
		$result = thold_test_thold_replace_threshold_tags_substitute('<HI>/<LOW>/<TRIGGER>', thold_test_thold_replace_threshold_tags_threshold(), thold_test_thold_replace_threshold_tags_device(), false);

		expect($result)->toBe('90/10/3');
	
});

it('time based threshold substitutes the time bounds', function () {
		$result = thold_test_thold_replace_threshold_tags_substitute('[<HI>][<LOW>][<TRIGGER>]', thold_test_thold_replace_threshold_tags_threshold(['thold_type' => 2]), thold_test_thold_replace_threshold_tags_device(), false);

		expect($result)->toBe('[80][20][2]');
	
});

it('baseline threshold clears the bound tags', function () {
		$result = thold_test_thold_replace_threshold_tags_substitute('[<HI>][<LOW>][<TRIGGER>][<DURATION>]', thold_test_thold_replace_threshold_tags_threshold(['thold_type' => 1]), thold_test_thold_replace_threshold_tags_device(), false);

		expect($result)->toBe('[][][][]');
	
});

it('static threshold has no duration', function () {
		$result = thold_test_thold_replace_threshold_tags_substitute('[<DURATION>]', thold_test_thold_replace_threshold_tags_threshold(), thold_test_thold_replace_threshold_tags_device(), false);

		expect($result)->toBe('[]');
	
});

it('url tag renders a link to the graph', function () {
		CactiStubs::$configOptions['base_url'] = 'http://cacti.example.org';

		$result = thold_test_thold_replace_threshold_tags_substitute('<URL>', thold_test_thold_replace_threshold_tags_threshold(), thold_test_thold_replace_threshold_tags_device(), false);

		expect($result)->toContain('graph.php?local_graph_id=7');
	
});

it('shell mode quotes the url tag', function () {
		CactiStubs::$configOptions['base_url'] = 'http://cacti.example.org';

		$result = thold_test_thold_replace_threshold_tags_substitute('/usr/bin/alert <URL>', thold_test_thold_replace_threshold_tags_threshold(), thold_test_thold_replace_threshold_tags_device(), true);

		expect($result)->toContain(escapeshellarg("<a href='http://cacti.example.org/graph.php?local_graph_id=7'>" . __('Link to Graph in Cacti', 'thold') . '</a>'));
		expect($result)->not->toContain("alert <a href='");
	
});

it('threshold type name is substituted', function () {
		$result = thold_test_thold_replace_threshold_tags_substitute('<THOLDTYPE>', thold_test_thold_replace_threshold_tags_threshold(), thold_test_thold_replace_threshold_tags_device(), false);

		expect($result)->toBe('High / Low');
	
});

it('unknown threshold type leaves the tag in place', function () {
		$result = thold_test_thold_replace_threshold_tags_substitute('<THOLDTYPE>', thold_test_thold_replace_threshold_tags_threshold(['thold_type' => 99]), thold_test_thold_replace_threshold_tags_device(), false);

		expect($result)->toBe('<THOLDTYPE>');
	
});

it('text without tags is returned unchanged', function () {
		$result = thold_test_thold_replace_threshold_tags_substitute('nothing to replace', thold_test_thold_replace_threshold_tags_threshold(), thold_test_thold_replace_threshold_tags_device(), true);

		expect($result)->toBe('nothing to replace');
	
});

it('html mode escapes every device derived tag', function ($tag, $column, $source) {
		$payload = '<script>alert(1)</script>';
		$thold   = thold_test_thold_replace_threshold_tags_threshold($source === 'threshold' ? [$column => $payload] : []);
		$device  = thold_test_thold_replace_threshold_tags_device($source === 'device' ? [$column => $payload] : []);

		$result = thold_replace_threshold_tags("<b>$tag</b>", $thold, $device, 42, 7, 'traffic_in', html: true);

		expect($result)->toBe('<b>&lt;script&gt;alert(1)&lt;/script&gt;</b>');
	
})->with(function () {
		return [
			'description' => ['<DESCRIPTION>', 'description', 'device'],
			'hostname'    => ['<HOSTNAME>', 'hostname', 'device'],
			'location'    => ['<LOCATION>', 'location', 'device'],
			'notes'       => ['<NOTES>', 'notes', 'threshold'],
			'device note' => ['<DEVICENOTE>', 'dnotes', 'threshold'],
			'external id' => ['<EXTERNALID>', 'external_id', 'threshold'],
			'name'        => ['<THRESHOLDNAME>', 'name_cache', 'threshold'],
		];
	
});

it('html mode escapes the site data source and current value', function () {
		CactiStubs::willReturn('db_fetch_cell_prepared', '<i>site</i>');

		$thold  = thold_test_thold_replace_threshold_tags_threshold();
		$device = thold_test_thold_replace_threshold_tags_device();

		$result = thold_replace_threshold_tags('<SITE>|<DSNAME>|<CURRENTVALUE>', $thold, $device, '<u>', 7, '<s>', html: true);

		expect($result)->toBe('&lt;i&gt;site&lt;/i&gt;|&lt;s&gt;|&lt;u&gt;');
	
});

it('html mode keeps the url tag as a link', function () {
		CactiStubs::$configOptions['base_url'] = 'http://cacti.example.org';

		$thold  = thold_test_thold_replace_threshold_tags_threshold();
		$device = thold_test_thold_replace_threshold_tags_device();

		$result = thold_replace_threshold_tags('<URL>', $thold, $device, 42, 7, 'traffic_in', html: true);

		expect($result)->toStartWith("<a href='http://cacti.example.org/graph.php?local_graph_id=7'>");
	
});

it('text mode leaves markup in values alone', function () {
		$result = thold_test_thold_replace_threshold_tags_substitute('<DESCRIPTION>', thold_test_thold_replace_threshold_tags_threshold(), thold_test_thold_replace_threshold_tags_device(['description' => '<b>router</b>']), false);

		expect($result)->toBe('<b>router</b>');
	
});
