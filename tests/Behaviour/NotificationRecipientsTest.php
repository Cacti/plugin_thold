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

/*
 * Feature: a notification reaches the people the threshold names.
 *
 * Recipients come from three places: the notification lists, the legacy
 * per-threshold contacts and extra addresses, and (when the operator turns it
 * on) the warning list as a second audience for alerts. These scenarios read
 * the resolved addresses directly and then follow them into the mail a poll
 * sends.
 */

uses(TestCase::class);

// At file scope so the ST_* and STAT_* constants exist when the datasets are built.
thold_test_load(dirname(__DIR__, 2) . '/includes/functions.php');

beforeAll(function () {
	thold_test_load_always(dirname(__DIR__, 2) . '/includes/arrays.php');
	require_once dirname(__DIR__, 2) . '/includes/settings.php';
	thold_config_insert();
});

/**
 * A threshold row with just the columns the recipient lookups read.
 *
 * @param array<string, mixed> $overrides
 *
 * @return array<string, mixed>
 */
function bdd_recipients_thold(array $overrides = []) {
	return $overrides + [
		'id'                   => 1,
		'notify_alert'         => 0,
		'notify_warning'       => 0,
		'notify_extra'         => '',
		'notify_warning_extra' => '',
	];
}

/**
 * The threshold columns thold_evaluation_context() reads.
 *
 * @param array<string, mixed> $overrides
 *
 * @return array<string, mixed>
 */
function bdd_recipients_context_row(array $overrides = []) {
	return bdd_recipients_thold($overrides + [
		'local_graph_id'             => 7,
		'local_data_id'              => 4,
		'name_cache'                 => 'CPU',
		'lastread'                   => 50,
		'thold_alert'                => 0,
		'thold_fail_trigger'         => 1,
		'thold_warning_fail_trigger' => 1,
		'syslog_enabled'             => '',
		'syslog_priority'            => 5,
		'syslog_facility'            => 1,
	]);
}

/**
 * Program the notification lists. Each list is [to addresses, bcc addresses].
 * The enabled flags stay out of it: thold remembers them for the whole
 * request, so the cases that need a disabled list run in a fresh process.
 *
 * @param array<int, array{0: string, 1: string}> $lists
 *
 * @return void
 */
function bdd_recipients_lists(array $lists) {
	$answer = static function ($column) use ($lists) {
		return static function () use ($lists, $column) {
			$calls = CactiStubs::$calls;
			$call  = end($calls);
			$id    = (int) $call['params'][0];

			return isset($lists[$id]) ? $lists[$id][$column] : false;
		};
	};

	CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT emails FROM plugin_notification_lists', $answer(0));
	CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT bcc_emails FROM plugin_notification_lists', $answer(1));
}

/**
 * Give the threshold legacy contacts.
 *
 * @param array<int, string> $addresses
 *
 * @return void
 */
function bdd_recipients_contacts(array $addresses) {
	CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'FROM plugin_thold_contacts', array_map(static function ($address) {
		return ['data' => $address];
	}, $addresses));
}

/**
 * A comma separated list as the individual addresses it names.
 *
 * @param string $list
 *
 * @return array<int, string>
 */
function bdd_recipients_split($list) {
	return array_values(array_filter(array_map('trim', explode(',', (string) $list)), 'strlen'));
}

/**
 * Run PHP in a fresh process with the plugin loaded.
 *
 * thold_notification_list_enabled() keeps every list's enabled flag for the
 * rest of the request, so a disabled list can only be observed from a process
 * nobody has asked about lists yet. Stdout is expected to end with one JSON
 * document after the marker.
 *
 * @param string $body
 *
 * @return array<string, mixed>
 */
function bdd_recipients_fresh_process($body) {
	$root = dirname(__DIR__, 2);
	// The child loads PHPUnit from wherever this run found it: Cacti's own vendor tree may not carry it.
	$autoload = dirname((new ReflectionClass(PHPUnit\Framework\TestCase::class))->getFileName(), 5) . '/autoload.php';
	$code     = "<?php\nrequire_once " . var_export($autoload, true) . ";\nrequire " . var_export($root . '/tests/bootstrap-unit.php', true) . ";\n"
		. 'thold_test_load(' . var_export($root . '/includes/functions.php', true) . ");\n"
		. $body;

	// A script read from standard input has no STDERR constant, so the code runs from a file.
	$script = tempnam(sys_get_temp_dir(), 'bdd-child-');
	file_put_contents($script, $code);

	try {
		$process = proc_open([PHP_BINARY, '-d', 'error_reporting=-1', '-d', 'display_errors=stderr', $script], [
			0 => ['pipe', 'r'],
			1 => ['pipe', 'w'],
			2 => ['pipe', 'w'],
		], $pipes);

		fclose($pipes[0]);

		$stdout = stream_get_contents($pipes[1]);
		$stderr = stream_get_contents($pipes[2]);

		fclose($pipes[1]);
		fclose($pipes[2]);
		proc_close($process);
	} finally {
		unlink($script);
	}

	$parts = explode('@@JSON@@', (string) $stdout);

	return json_decode((string) end($parts), true) ?? ['error' => $stdout . $stderr];
}

/**
 * What a process that has never asked about lists makes of a few of them.
 * Computed once: every scenario below reads one field of it.
 *
 * @return array<string, mixed>
 */
function bdd_recipients_list_states() {
	static $states = null;

	if ($states !== null) {
		return $states;
	}

	$states = bdd_recipients_fresh_process(<<<'PHP'
$lists = [
	['id' => '9101', 'enabled' => 'on'],
	['id' => '9102', 'enabled' => ''],
	['id' => '9103', 'enabled' => 'on'],
	['id' => '9104', 'enabled' => 'off'],
];
$emails = ['9101' => ['ops@example.org', 'audit@example.org'], '9102' => ['muted@example.org', 'mutedbcc@example.org'], '9103' => ['warn@example.org', ''], '9104' => ['off@example.org', '']];

CactiStubs::willReturnFor('db_fetch_assoc', 'FROM plugin_notification_lists', function () use (&$lists) {
	return $lists;
});

$answer = function ($column) use ($emails) {
	return function () use ($emails, $column) {
		$calls = CactiStubs::$calls;
		$call  = end($calls);

		return isset($emails[$call['params'][0]]) ? $emails[$call['params'][0]][$column] : false;
	};
};
CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT emails FROM plugin_notification_lists', $answer(0));
CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT bcc_emails FROM plugin_notification_lists', $answer(1));

$thold = ['id' => 1, 'notify_alert' => 9102, 'notify_warning' => 9102, 'notify_extra' => 'extra@example.org', 'notify_warning_extra' => 'wextra@example.org'];

$out = [];
$out['on']          = thold_notification_list_enabled(9101);
$out['blank']       = thold_notification_list_enabled(9102);
$out['off']         = thold_notification_list_enabled(9104);
$out['unknown']     = thold_notification_list_enabled(9999);
$out['to_enabled']  = get_thold_notification_emails(9101, 'to');
$out['bcc_enabled'] = get_thold_notification_emails(9101, 'bcc');

$before = count(CactiStubs::callsTo('db_fetch_cell_prepared'));
$out['to_disabled']  = get_thold_notification_emails(9102, 'to');
$out['bcc_disabled'] = get_thold_notification_emails(9102, 'bcc');
$out['disabled_queries'] = count(CactiStubs::callsTo('db_fetch_cell_prepared')) - $before;

$out['alert_to']   = get_thold_emails($thold, 'alert', 'to');
$out['alert_bcc']  = get_thold_emails($thold, 'alert', 'bcc');
$out['warn_to']    = get_thold_emails($thold, 'warning', 'to');
$out['warn_bcc']   = get_thold_emails($thold, 'warning', 'bcc');

// The operator re-enables the muted list after the first lookup.
$lists[1]['enabled'] = 'on';
$out['after_change'] = thold_notification_list_enabled(9102);

// The same daemon process starts a new batch after the operator disables a different list.
$lists[0]['enabled'] = '';
thold_notification_list_enabled(0, true);
$out['before_lookup'] = count(CactiStubs::callsTo('db_fetch_assoc'));
$out['unmuted']       = get_thold_notification_emails(9102);
$out['muted']         = get_thold_notification_emails(9101);
$out['after_lookup']  = count(CactiStubs::callsTo('db_fetch_assoc'));

echo '@@JSON@@' . json_encode($out);
PHP);

	return $states;
}

/**
 * A Hi / Low threshold that alerts above 90 and warns above 80, with an
 * alert list (5) and a warning list (6), each with a bcc.
 *
 * @param array<string, mixed> $overrides
 * @param bool                 $copyAlerts
 *
 * @return ThresholdScenario
 */
function bdd_recipients_poll(array $overrides = [], $copyAlerts = true) {
	CactiStubs::$configOptions['thold_notify_alerts_to_warning_recipients'] = $copyAlerts ? 'on' : '';

	bdd_recipients_lists([
		5 => ['ops@example.org', 'audit@example.org'],
		6 => ['warn@example.org', 'wa@example.org'],
	]);

	return ThresholdScenario::threshold($overrides + [
		'thold_hi'          => 90,
		'thold_low'         => 10,
		'thold_warning_hi'  => 80,
		'thold_warning_low' => 20,
		'notify_alert'      => 5,
		'notify_warning'    => 6,
	]);
}


/**
 * Mail queued instead of sent, so the body is readable.
 *
 * @return array<int, array<string, mixed>>
 */
function bdd_recipients_queued_mail() {
	$mail = [];

	foreach (CactiStubs::callsTo('db_execute_prepared') as $call) {
		if (strpos($call['sql'], 'INSERT INTO notification_queue') !== false) {
			$mail[] = json_decode($call['params'][7], true);
		}
	}

	return $mail;
}

describe('Feature: a notification list supplies its addresses', function () {
	test('a threshold with no list id has no list recipients and asks the database nothing', function ($id) {
		// Given a threshold whose list column is empty, null or zero
		// When its list addresses are resolved
		$to = get_thold_notification_emails($id, 'to');

		// Then nobody is named and no list was read
		expect($to)->toBe('')
			->and(CactiStubs::callsTo('db_fetch_cell_prepared'))->toBe([]);
	})->with([
		'an empty id'  => [''],
		'a null id'    => [null],
		'a zero id'    => [0],
		'a "0" string' => ['0'],
	]);

	test('an enabled list supplies its to or bcc column, trimmed', function ($recipient, $expected) {
		// Given a list with padded to and bcc addresses
		bdd_recipients_lists([5 => ['  ops@example.org, noc@example.org  ', ' audit@example.org ']]);

		// When the addresses are resolved for one recipient type
		$addresses = get_thold_notification_emails(5, $recipient);

		// Then the matching column comes back without surrounding whitespace
		expect($addresses)->toBe($expected);
	})->with([
		'the to addresses'  => ['to', 'ops@example.org, noc@example.org'],
		'the bcc addresses' => ['bcc', 'audit@example.org'],
	]);

	test('an unknown recipient type is read as the bcc column', function () {
		// Given a list with both columns
		bdd_recipients_lists([5 => ['ops@example.org', 'audit@example.org']]);

		// When anything other than "to" is asked for
		// Then the bcc column is returned
		expect(get_thold_notification_emails(5, 'cc'))->toBe('audit@example.org');
	});

	test('a list without addresses supplies none', function () {
		// Given an enabled list whose address columns are blank
		bdd_recipients_lists([5 => ['', '']]);

		// When it is resolved
		// Then the result is empty
		expect(get_thold_notification_emails(5, 'to'))->toBe('')
			->and(get_thold_notification_emails(5, 'bcc'))->toBe('');
	});

	test('a list that is not in the lists table is treated as enabled', function () {
		// Given a list id the lists table does not mention
		bdd_recipients_lists([8888 => ['ghost@example.org', '']]);

		// When asked whether it is enabled and for its addresses
		// Then it is enabled, so a stale reference still notifies
		expect(thold_notification_list_enabled(8888, true))->toBeTrue()
			->and(get_thold_notification_emails(8888, 'to'))->toBe('ghost@example.org');
	});
});

describe('Feature: a disabled notification list is silent', function () {
	test('the enabled flag decides whether a list is in use', function ($id, $enabled) {
		// Given lists flagged on, blank and off, and one that does not exist
		// When a fresh request asks about each
		$states = bdd_recipients_list_states();

		// Then only the lists flagged on are enabled; an unknown one fails open
		expect($states)->not->toHaveKey('error')
			->and($states[$id])->toBe($enabled);
	})->with([
		'a list flagged on'        => ['on', true],
		'a list with a blank flag' => ['blank', false],
		'a list flagged off'       => ['off', false],
		'a list that is unknown'   => ['unknown', true],
	]);

	test('an enabled list still supplies both columns when others are disabled', function () {
		// Given the lists of a fresh request
		$states = bdd_recipients_list_states();

		// Then the enabled list is unaffected
		expect($states['to_enabled'])->toBe('ops@example.org')
			->and($states['bcc_enabled'])->toBe('audit@example.org');
	});

	test('a disabled list supplies no addresses and is never read', function () {
		// Given a disabled list that holds addresses
		$states = bdd_recipients_list_states();

		// When its to and bcc columns are asked for
		// Then both are empty and the database was not asked for them
		expect($states['to_disabled'])->toBe('')
			->and($states['bcc_disabled'])->toBe('')
			->and($states['disabled_queries'])->toBe(0);
	});

	test('a disabled alert list leaves only the legacy extra addresses', function () {
		// Given an alert whose list is disabled but which has an extra address
		$states = bdd_recipients_list_states();

		// Then the extra address still gets the alert and the bcc has nobody
		expect(bdd_recipients_split($states['alert_to']))->toBe(['extra@example.org'])
			->and($states['alert_bcc'])->toBe('');
	});

	test('a disabled warning list leaves only the legacy extra warning addresses', function () {
		// Given a warning whose list is disabled but which has an extra address
		$states = bdd_recipients_list_states();

		// Then the extra address still gets the warning and the bcc has nobody
		expect(bdd_recipients_split($states['warn_to']))->toBe(['wextra@example.org'])
			->and($states['warn_bcc'])->toBe('');
	});

	test('the next daemon batch reloads all list flags once, on first use', function () {
		$states = bdd_recipients_list_states();

		expect($states['before_lookup'])->toBe(1)
			->and($states['unmuted'])->toBe('muted@example.org')
			->and($states['muted'])->toBe('')
			->and($states['after_lookup'])->toBe(2);
	});

	test('enabling a list mid-request does not change what the request already learned', function () {
		// Given a list that was disabled at the first lookup and enabled afterwards
		$states = bdd_recipients_list_states();

		// When it is asked about again in the same request
		// Then the first answer stands, because the flags are read once
		expect($states['after_change'])->toBeFalse();
	});
});

describe('Feature: an alert goes to the alert contacts, extra addresses and list', function () {
	test('the alert recipients are the contacts, then the extra addresses, then the list', function ($contacts, $extra, $list, array $expected) {
		// Given a threshold with these recipient sources
		bdd_recipients_contacts($contacts);
		bdd_recipients_lists([5 => [$list, '']]);

		// When its alert recipients are resolved
		$to = get_thold_emails(bdd_recipients_thold(['notify_extra' => $extra, 'notify_alert' => $list === '' ? 0 : 5]), 'alert', 'to');

		// Then every source contributes, in that order
		expect(bdd_recipients_split($to))->toBe($expected);
	})->with([
		'contacts only'                       => [['a@example.org', 'b@example.org'], '', '', ['a@example.org', 'b@example.org']],
		'extra addresses only'                => [[], 'e1@example.org,e2@example.org', '', ['e1@example.org', 'e2@example.org']],
		'a list only'                         => [[], '', 'l@example.org', ['l@example.org']],
		'contacts and extra addresses'        => [['a@example.org'], 'e@example.org', '', ['a@example.org', 'e@example.org']],
		'contacts and a list'                 => [['a@example.org'], '', 'l@example.org', ['a@example.org', 'l@example.org']],
		'extra addresses and a list'          => [[], 'e@example.org', 'l@example.org', ['e@example.org', 'l@example.org']],
		'all three sources'                   => [['a@example.org'], 'e@example.org', 'l@example.org', ['a@example.org', 'e@example.org', 'l@example.org']],
		'no source at all'                    => [[], '', '', []],
	]);

	test('the alert bcc is only the list bcc, never the contacts or the extra addresses', function () {
		// Given contacts, extra addresses and a list with a bcc
		bdd_recipients_contacts(['a@example.org']);
		bdd_recipients_lists([5 => ['l@example.org', 'audit@example.org']]);
		$thold = bdd_recipients_thold(['notify_extra' => 'e@example.org', 'notify_alert' => 5]);

		// When the bcc recipients are resolved
		// Then only the list's bcc is named
		expect(get_thold_emails($thold, 'alert', 'bcc'))->toBe('audit@example.org');
	});

	test('switching the legacy recipients off leaves only the list', function ($class, $recipient, $expected) {
		// Given legacy contacts and extra addresses, a list, and legacy recipients disabled
		CactiStubs::$configOptions['thold_disable_legacy'] = 'on';
		bdd_recipients_contacts(['a@example.org']);
		bdd_recipients_lists([5 => ['l@example.org', 'audit@example.org']]);
		$thold = bdd_recipients_thold([
			'notify_extra'         => 'e@example.org',
			'notify_warning_extra' => 'we@example.org',
			'notify_alert'         => 5,
			'notify_warning'       => 5,
		]);

		// When the recipients are resolved
		// Then neither the contacts nor the extra addresses are used
		expect(get_thold_emails($thold, $class, $recipient))->toBe($expected);
	})->with([
		'alert to'    => ['alert', 'to', 'l@example.org'],
		'warning to'  => ['warning', 'to', 'l@example.org'],
		'alert bcc'   => ['alert', 'bcc', 'audit@example.org'],
		'warning bcc' => ['warning', 'bcc', 'audit@example.org'],
	]);

	test('switching the legacy recipients off with no list leaves nobody', function () {
		// Given extra addresses but legacy recipients disabled and no list
		CactiStubs::$configOptions['thold_disable_legacy'] = 'on';
		bdd_recipients_contacts(['a@example.org']);
		$thold = bdd_recipients_thold(['notify_extra' => 'e@example.org']);

		// When the alert recipients are resolved
		// Then the result is empty
		expect(get_thold_emails($thold, 'alert', 'to'))->toBe('');
	});

	test('the legacy contacts are looked up by threshold', function () {
		// Given a threshold with id 41
		get_thold_emails(bdd_recipients_thold(['id' => 41]), 'alert', 'to');

		// When the contacts were asked for
		$calls = CactiStubs::callsTo('db_fetch_assoc_prepared');

		// Then the query was bound to that threshold only
		expect($calls)->toHaveCount(1)
			->and($calls[0]['params'])->toBe([41]);
	});

	test('a bcc lookup does not read the legacy contacts at all', function () {
		// Given a threshold with legacy contacts
		bdd_recipients_contacts(['a@example.org']);

		// When only the bcc recipients are resolved
		get_thold_emails(bdd_recipients_thold(), 'alert', 'bcc');

		// Then the contacts table was not queried
		expect(CactiStubs::callsTo('db_fetch_assoc_prepared'))->toBe([]);
	});
});

describe('Feature: a warning goes to the warning extra addresses and list', function () {
	test('the warning recipients are the extra warning addresses, then the warning list', function ($extra, $list, array $expected) {
		// Given a threshold with these warning recipient sources
		bdd_recipients_lists([6 => [$list, '']]);

		// When its warning recipients are resolved
		$to = get_thold_emails(bdd_recipients_thold(['notify_warning_extra' => $extra, 'notify_warning' => $list === '' ? 0 : 6]), 'warning', 'to');

		// Then every source contributes, in that order
		expect(bdd_recipients_split($to))->toBe($expected);
	})->with([
		'extra warning addresses only' => ['w1@example.org,w2@example.org', '', ['w1@example.org', 'w2@example.org']],
		'a warning list only'          => ['', 'wl@example.org', ['wl@example.org']],
		'both sources'                 => ['w@example.org', 'wl@example.org', ['w@example.org', 'wl@example.org']],
		'neither source'               => ['', '', []],
	]);

	test('a warning is not sent to the alert contacts, extra addresses or list', function () {
		// Given alert recipients and no warning recipients
		bdd_recipients_contacts(['a@example.org']);
		bdd_recipients_lists([5 => ['l@example.org', 'audit@example.org']]);
		$thold = bdd_recipients_thold(['notify_extra' => 'e@example.org', 'notify_alert' => 5]);

		// When the warning recipients are resolved
		// Then none of the alert recipients are named
		expect(get_thold_emails($thold, 'warning', 'to'))->toBe('')
			->and(get_thold_emails($thold, 'warning', 'bcc'))->toBe('')
			->and(CactiStubs::callsTo('db_fetch_assoc_prepared'))->toBe([]);
	});

	test('an alert is not sent to the warning extra addresses or list', function () {
		// Given warning recipients and no alert recipients
		bdd_recipients_lists([6 => ['wl@example.org', 'waudit@example.org']]);
		$thold = bdd_recipients_thold(['notify_warning_extra' => 'w@example.org', 'notify_warning' => 6]);

		// When the alert recipients are resolved
		// Then none of the warning recipients are named
		expect(get_thold_emails($thold, 'alert', 'to'))->toBe('')
			->and(get_thold_emails($thold, 'alert', 'bcc'))->toBe('');
	});

	test('the warning bcc is the warning list bcc', function () {
		// Given a warning list with a bcc
		bdd_recipients_lists([6 => ['wl@example.org', 'waudit@example.org']]);
		$thold = bdd_recipients_thold(['notify_warning' => 6, 'notify_warning_extra' => 'w@example.org']);

		// When the bcc recipients are resolved
		// Then only the list bcc is named
		expect(get_thold_emails($thold, 'warning', 'bcc'))->toBe('waudit@example.org');
	});

	test('any class other than alert is resolved as a warning', function () {
		// Given warning recipients
		bdd_recipients_lists([6 => ['wl@example.org', '']]);
		$thold = bdd_recipients_thold(['notify_warning' => 6]);

		// When a restoral class is asked for
		// Then the warning recipients answer
		expect(get_thold_emails($thold, 'restoral', 'to'))->toBe('wl@example.org');
	});
});

describe('Feature: the evaluation context carries each audience separately', function () {
	test('alert and warning recipients and bcc are resolved from their own lists', function () {
		// Given distinct alert and warning lists
		bdd_recipients_lists([
			5 => ['ops@example.org', 'audit@example.org'],
			6 => ['warn@example.org', 'wa@example.org'],
		]);
		// When the context is built
		$context = thold_evaluation_context(bdd_recipients_context_row(['notify_alert' => 5, 'notify_warning' => 6]));

		// Then each audience has its own to and bcc
		expect($context['alert_emails'])->toBe('ops@example.org')
			->and($context['alert_bcc_emails'])->toBe('audit@example.org')
			->and($context['warning_emails'])->toBe('warn@example.org')
			->and($context['warning_bcc_emails'])->toBe('wa@example.org');
	});

	test('alerts are copied to the warning list when only the warning list is set', function ($warning, $alert, $copied) {
		// Given the option to copy alerts to warning recipients
		CactiStubs::$configOptions['thold_notify_alerts_to_warning_recipients'] = 'on';

		// When a threshold has these lists
		$context = thold_evaluation_context(bdd_recipients_context_row(['notify_alert' => $alert, 'notify_warning' => $warning]));

		// Then the copy happens only for a real warning list that differs from the alert list
		expect($context['notify_different'])->toBe($copied);
	})->with([
		'a warning list and no alert list'     => [6, 0, true],
		'a warning list that is null'          => [null, 5, false],
		'a warning list that is an empty string' => ['', 5, false],
		'a warning list of "0"'                => ['0', 5, false],
		'the same list in both places as text' => ['5', 5, false],
	]);
});

describe('Feature: a poll mails the audiences the threshold names', function () {
	test('an alert goes to the alert list and, when copying is on, also to the warning list', function () {
		// Given distinct lists and copying switched on
		// When the threshold alerts
		$outcome = bdd_recipients_poll(['lastread' => 95])->poll();

		// Then both audiences are mailed the same subject, each with its own bcc
		expect($outcome->recipients())->toBe(['ops@example.org', 'warn@example.org'])
			->and(array_column(CactiStubs::$mail, 'bcc'))->toBe(['audit@example.org', 'wa@example.org'])
			->and(array_unique($outcome->subjects()))->toHaveCount(1);
	});

	test('an alert goes only to the alert list when copying is off', function () {
		// Given distinct lists and copying switched off
		// When the threshold alerts
		$outcome = bdd_recipients_poll(['lastread' => 95], false)->poll();

		// Then only the alert audience is mailed
		expect($outcome->recipients())->toBe(['ops@example.org']);
	});

	test('an alert is mailed once when both lists are the same', function () {
		// Given one list used for alerts and warnings
		// When the threshold alerts with copying on
		$outcome = bdd_recipients_poll(['lastread' => 95, 'notify_warning' => 5])->poll();

		// Then the shared audience is not mailed twice
		expect($outcome->recipients())->toBe(['ops@example.org']);
	});

	test('a reading in the warning band reaches only the warning list', function ($copy) {
		// Given distinct lists, with copying on and off
		// When the reading is between the warning and alert limits
		$outcome = bdd_recipients_poll(['lastread' => 85], $copy)->poll();

		// Then only the warning audience is mailed
		expect($outcome->recipients())->toBe(['warn@example.org'])
			->and(array_column(CactiStubs::$mail, 'bcc'))->toBe(['wa@example.org']);
	})->with([
		'copying on'  => [true],
		'copying off' => [false],
	]);

	test('an alert that eases to a warning is announced to the alert list and the copied warning list', function () {
		// Given an alerting threshold whose reading falls into the warning band
		// When it is polled again
		$outcome = bdd_recipients_poll([
			'lastread'                 => 85,
			'thold_alert'              => STAT_HI,
			'thold_fail_count'         => 5,
			'thold_warning_fail_count' => 5,
		])->poll();

		// Then both audiences hear that it eased
		expect($outcome->recipients())->toBe(['ops@example.org', 'warn@example.org'])
			->and($outcome->subjects()[0])->toStartWith('ALERT > WARNING:');
	});

	test('a restoral from an alert reaches the alert list and the copied warning list', function () {
		// Given an alerting threshold that returns to normal
		// When it is polled
		$outcome = bdd_recipients_poll(['lastread' => 50, 'thold_alert' => STAT_HI, 'thold_fail_count' => 3])->poll();

		// Then both audiences are told it restored
		expect($outcome->recipients())->toBe(['ops@example.org', 'warn@example.org'])
			->and($outcome->subjects()[0])->toStartWith('NORMAL:');
	});

	test('a restoral from a warning reaches only the warning list', function () {
		// Given a threshold that had only warned and returns to normal
		// When it is polled
		$outcome = bdd_recipients_poll(['lastread' => 50, 'thold_alert' => STAT_HI, 'thold_warning_fail_count' => 2])->poll();

		// Then only the warning audience is told
		expect($outcome->recipients())->toBe(['warn@example.org']);
	});

	test('legacy contacts and the list are one comma separated recipient field', function () {
		// Given a legacy contact and an extra address as well as the alert list
		bdd_recipients_contacts(['legacy@example.org']);

		// When the threshold alerts
		$outcome = bdd_recipients_poll(['lastread' => 95, 'notify_extra' => 'extra@example.org'], false)->poll();

		// Then one mail goes to all of them
		expect($outcome->mailCount())->toBe(1)
			->and(bdd_recipients_split($outcome->recipients()[0]))->toBe(['legacy@example.org', 'extra@example.org', 'ops@example.org']);
	});

	test('a threshold with no recipients sends no mail even when copying is on', function () {
		// Given no lists, contacts or extra addresses
		CactiStubs::$configOptions['thold_notify_alerts_to_warning_recipients'] = 'on';

		// When the threshold alerts
		$outcome = ThresholdScenario::threshold(['thold_hi' => 90, 'lastread' => 95])->poll();

		// Then nothing is mailed
		expect($outcome->mailCount())->toBe(0);
	});
});

describe('Feature: the warning audience hears an alert even when the alert list is empty', function () {
	test('an alert with no alert recipients still gives the warning recipients a message', function () {
		// Given only a warning list, and alerts copied to warning recipients
		CactiStubs::$configOptions['thold_notification_queue']                  = 'on';
		CactiStubs::$configOptions['thold_notify_alerts_to_warning_recipients'] = 'on';
		bdd_recipients_lists([6 => ['warn@example.org', '']]);

		// When the threshold alerts
		ThresholdScenario::threshold(['thold_hi' => 90, 'lastread' => 95, 'notify_warning' => 6])->poll();

		// Then the warning recipients get the alert text, not an empty body
		$mail = bdd_recipients_queued_mail();

		expect($mail)->toHaveCount(1)
			->and($mail[0]['to'])->toBe('warn@example.org')
			->and($mail[0]['body_text'])->toContain('An alert has been issued');
	});

	test('a restoral from an alert with no alert recipients still gives the warning recipients a message', function () {
		// Given only a warning list, alerts copied to warning recipients, and an alerting threshold
		CactiStubs::$configOptions['thold_notification_queue']                  = 'on';
		CactiStubs::$configOptions['thold_notify_alerts_to_warning_recipients'] = 'on';
		bdd_recipients_lists([6 => ['warn@example.org', '']]);

		// When it returns to normal
		ThresholdScenario::threshold(['thold_hi' => 90, 'lastread' => 50, 'thold_alert' => STAT_HI, 'thold_fail_count' => 3, 'notify_warning' => 6])->poll();

		// Then the warning recipients get the restoral text, not an empty body
		$mail = bdd_recipients_queued_mail();

		expect($mail)->toHaveCount(1)
			->and($mail[0]['to'])->toBe('warn@example.org')
			->and($mail[0]['body_text'])->toContain('returned to normal');
	});

	test('a time based restoral from an alert with no alert recipients still gives the warning recipients a message', function () {
		// Given only a warning list, alerts copied to warning recipients, and an alerting time based threshold
		CactiStubs::$configOptions['thold_notification_queue']                  = 'on';
		CactiStubs::$configOptions['thold_notify_alerts_to_warning_recipients'] = 'on';
		bdd_recipients_lists([6 => ['warn@example.org', '']]);

		// When it returns to normal
		ThresholdScenario::threshold([
			'thold_type'                => 2,
			'time_hi'                   => 90,
			'time_warning_hi'           => 80,
			'lastread'                  => 50,
			'thold_alert'               => STAT_HI,
			'time_fail_trigger'         => 0,
			'time_warning_fail_trigger' => 5,
			'notify_warning'            => 6,
		])->poll();

		// Then the warning recipients get the restoral text, not an empty body
		$mail = bdd_recipients_queued_mail();

		expect($mail)->toHaveCount(1)
			->and($mail[0]['to'])->toBe('warn@example.org')
			->and($mail[0]['body_text'])->toContain('returned to normal');
	});
});
