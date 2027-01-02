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
 * thold_command_execution() runs the operator's trigger command for a breach.
 *
 * The command is assembled from an admin-configured template, so the point of
 * these tests is which template is chosen for which breach direction, and that
 * the text a tag stands for reaches the program unchanged.
 */

function thold_test_thold_command_execution_threshold(array $overrides = []) {
		return $overrides + [
			'id'                 => 3,
			'local_data_id'      => 4,
			'local_graph_id'     => 7,
			'name'               => 'CPU',
			'name_cache'         => 'CPU',
			'data_source_name'   => 'traffic_in',
			'lastread'           => 95,
			'notes'              => '',
			'dnotes'             => '',
			'external_id'        => '',
			'thold_type'         => 0,
			'thold_hi'           => 90,
			'thold_low'          => 10,
			'thold_fail_trigger' => 3,
			'thold_template_id'  => 0,
			'trigger_cmd_high'   => '',
			'trigger_cmd_low'    => '',
			'trigger_cmd_norm'   => '',
		];

}

function thold_test_thold_command_execution_device(array $overrides = []) {
		return $overrides + [
			'id'                => 2,
			'description'       => 'router1',
			'hostname'          => '10.0.0.1',
			'location'          => 'rack 4',
			'site_id'           => 1,
			'status'            => 3,
			'status_fail_date'  => '2026-01-01 00:00:00',
			'status_rec_date'   => '2026-01-02 00:00:00',
			'status_last_error' => '',
		];

}

function thold_test_thold_command_execution_queuedEvent(): array {
		foreach (CactiStubs::callsTo('db_execute_prepared') as $call) {
			foreach ($call['params'] as $param) {
				if (is_string($param) && strpos($param, '"command"') !== false) {
					return json_decode($param, true);
				}
			}
		}

		return [];

}

function thold_test_thold_command_execution_queuedEnvironment(): array {
		return thold_test_thold_command_execution_queuedEvent()['environment'] ?? [];

}

function thold_test_thold_command_execution_queuedCommand() {
		foreach (CactiStubs::callsTo('db_execute_prepared') as $call) {
			foreach ($call['params'] as $param) {
				if (is_string($param) && strpos($param, '"command"') !== false) {
					$decoded = json_decode($param, true);
	
					return isset($decoded['command']) ? $decoded['command'] : null;
				}
			}
		}
	
		return null;

}

beforeAll(function () {
		thold_load_source('includes/functions.php');
	
});

beforeEach(function () {
		CactiStubs::$configOptions['thold_enable_scripts']      = 'on';
		CactiStubs::$configOptions['thold_notification_queue']  = 'on';
		CactiStubs::$configOptions['base_url']                  = 'http://cacti.example.org';
	
});

it('each breach direction runs its own command', function ($column, array $breaches) {
		$thold  = thold_test_thold_command_execution_threshold([$column => '/usr/bin/alert <HOSTNAME>']);
		$device = thold_test_thold_command_execution_device();

		thold_command_execution($thold, $device, $breaches[0], $breaches[1], $breaches[2]);

		expect(thold_test_thold_command_execution_queuedCommand())->toBe('/usr/bin/alert "${THOLD_VALUE_1}"');
		expect(thold_test_thold_command_execution_queuedEnvironment())->toContain('THOLD_VALUE_1=10.0.0.1');
	
})->with(function () {
		return [
			'high'    => ['trigger_cmd_high', [true, false, false]],
			'low'     => ['trigger_cmd_low', [false, true, false]],
			'restore' => ['trigger_cmd_norm', [false, false, true]],
		];
	
});

it('text from a device goes into the environment, not into the command', function ($column, array $breaches) {
		$thold  = thold_test_thold_command_execution_threshold([$column => '/usr/bin/alert <DESCRIPTION>']);
		$device = thold_test_thold_command_execution_device(['description' => 'rack 4; row 2']);

		thold_command_execution($thold, $device, $breaches[0], $breaches[1], $breaches[2]);

		expect(thold_test_thold_command_execution_queuedCommand())->toBe('/usr/bin/alert "${THOLD_VALUE_1}"');
		expect(thold_test_thold_command_execution_queuedEnvironment())->toContain('THOLD_VALUE_1=rack 4; row 2');
	
})->with(function () {
		return [
			'high'    => ['trigger_cmd_high', [true, false, false]],
			'low'     => ['trigger_cmd_low', [false, true, false]],
			'restore' => ['trigger_cmd_norm', [false, false, true]],
		];
	
});

it('a device value containing a pipe token is not re expanded as a host token', function () {
		$thold     = thold_test_thold_command_execution_threshold(['trigger_cmd_high' => '/usr/bin/alert <DESCRIPTION>']);
		$device    = thold_test_thold_command_execution_device(['description' => '|host_hostname|', 'hostname' => 'other']);

		thold_command_execution($thold, $device, true, false, false);

		expect(thold_test_thold_command_execution_queuedCommand())->toBe('/usr/bin/alert "${THOLD_VALUE_1}"');
		expect(thold_test_thold_command_execution_queuedEnvironment())->toContain('THOLD_VALUE_1=|host_hostname|');
	
});

it('nothing runs when scripts are disabled', function () {
		CactiStubs::$configOptions['thold_enable_scripts'] = '';

		$thold  = thold_test_thold_command_execution_threshold(['trigger_cmd_high' => '/usr/bin/alert']);
		$device = thold_test_thold_command_execution_device();

		thold_command_execution($thold, $device, true, false, false);

		expect(thold_test_thold_command_execution_queuedCommand())->toBeNull();
	
});

it('nothing runs when the direction has no command configured', function () {
		$thold  = thold_test_thold_command_execution_threshold();
		$device = thold_test_thold_command_execution_device();

		thold_command_execution($thold, $device, true, false, false);

		expect(thold_test_thold_command_execution_queuedCommand())->toBeNull();
	
});

it('high breach takes precedence over low', function () {
		$thold = thold_test_thold_command_execution_threshold([
			'trigger_cmd_high' => '/usr/bin/high',
			'trigger_cmd_low'  => '/usr/bin/low',
		]);
		$device = thold_test_thold_command_execution_device();

		thold_command_execution($thold, $device, true, true, false);

		expect(thold_test_thold_command_execution_queuedCommand())->toBe('/usr/bin/high');
	
});

it('inline execution logs the command output', function ($column, array $breaches) {
		CactiStubs::$configOptions['thold_notification_queue'] = '';

		$thold  = thold_test_thold_command_execution_threshold([$column => '/bin/echo breach']);
		$device = thold_test_thold_command_execution_device();

		thold_command_execution($thold, $device, $breaches[0], $breaches[1], $breaches[2]);

		expect(thold_test_thold_command_execution_queuedCommand())->toBeNull();
		expect(CactiStubs::$log)->not->toBeEmpty();
	
})->with(function () {
		return [
			'high'    => ['trigger_cmd_high', [true, false, false]],
			'low'     => ['trigger_cmd_low', [false, true, false]],
			'restore' => ['trigger_cmd_norm', [false, false, true]],
		];
	
});

it('inline execution logs the exit status', function ($command, $level) {
		CactiStubs::$configOptions['thold_notification_queue'] = '';

		$thold  = thold_test_thold_command_execution_threshold(['trigger_cmd_high' => $command]);
		$device = thold_test_thold_command_execution_device();

		thold_command_execution($thold, $device, true, false, false);

		expect(CactiStubs::$log[0])->toStartWith($level);
	
})->with(function () {
		// macOS keeps true and false in /usr/bin only, and Alpine in /bin only
		$bin = is_executable('/bin/true') ? '/bin' : '/usr/bin';
	
		return [
			'success without output' => [$bin . '/true', 'NOTE'],
			'success with output'    => ['/bin/echo ok', 'NOTE'],
			'failure without output' => [$bin . '/false', 'WARNING'],
			'failure with output'    => ["/bin/sh -c 'echo oops; exit 1'", 'WARNING'],
		];
	
});

/*
 * The text below holds characters that a shell treats specially. A program that
 * prints the text must print exactly this.
 */
const THOLD_TEST_COMMAND_TEXT = 'It\'s 5" & <b>$(printf no)</b> `printf no` ${HOME} $HOME \\ \\\\ * ; #1 |x| !! %PATH% \' "';

function thold_test_thold_command_execution_run(string $command, array $device = [], string $queue = '', array $threshold = []): string {
		CactiStubs::$configOptions['thold_notification_queue'] = $queue;

		$file   = tempnam(sys_get_temp_dir(), 'thold-command-');
		$thold  = thold_test_thold_command_execution_threshold(['trigger_cmd_high' => str_replace('FILE', $file, $command)] + $threshold);
		$device = thold_test_thold_command_execution_device($device + ['description' => THOLD_TEST_COMMAND_TEXT]);

		thold_command_execution($thold, $device, true, false, false);

		if ($queue == 'on') {
			$event = thold_test_thold_command_execution_queuedEvent();

			if ($event !== []) {
				thold_notification_run_command(['id' => 9, 'event_data' => json_encode($event)], 1, 'thold_cmd', microtime(true));
			}
		}

		$text = (string) file_get_contents($file);

		unlink($file);
		thold_clear_environ();

		return $text;

}

dataset('places of a tag', [
		'argument'                              => ['printf %s <DESCRIPTION> > FILE', '%s'],
		'part of an argument'                   => ['printf %s name=<DESCRIPTION>, > FILE', 'name=%s,'],
		'double quotes'                         => ['printf %s "Device <DESCRIPTION> is \\"down\\"" > FILE', 'Device %s is "down"'],
		'single quotes'                         => ["printf %s 'Device <DESCRIPTION> is \"down\"' > FILE", 'Device %s is "down"'],
		'twice, in different quotes'            => ["printf %s \"a <DESCRIPTION>\"' b <DESCRIPTION>' > FILE", 'a %s b %s'],
		'command substitution'                  => ['printf %s "$(printf %s <DESCRIPTION>)" > FILE', '%s'],
		'quotes in a command substitution'      => ['printf %s "$(printf %s "<DESCRIPTION>")" > FILE', '%s'],
		'backticks'                             => ['x=`printf %s <DESCRIPTION>`; printf %s "$x" > FILE', '%s'],
		'quotes in backticks'                   => ["x=`printf %s 'a <DESCRIPTION>'`; printf %s \"\$x\" > FILE", 'a %s'],
		'backticks in double quotes'            => ['printf %s "`printf %s <DESCRIPTION>`" > FILE', '%s'],
		'escaped quotes in quoted backticks'    => ['printf %s "`printf %s \\"a <DESCRIPTION>\\"`" > FILE', 'a %s'],
		'here-document'                         => ["cat > FILE <<EOT\nDevice \"<DESCRIPTION>\"\nEOT\n", "Device \"%s\"\n"],
		'here-document with tabs'               => ["cat <<-EOT > FILE\n\tDevice <DESCRIPTION>\n\tEOT\ntrue", "Device %s\n"],
		'command substitution in here-document' => ["cat > FILE <<EOT\n\$(printf %s <DESCRIPTION>)\nEOT", "%s\n"],
		'variable'                              => ['X=<DESCRIPTION> Y="b <DESCRIPTION>"; printf %s "$X$Y" > FILE', '%sb %s'],
		'subshell and list'                     => ['true && (false || printf %s <DESCRIPTION>) > FILE', '%s'],
		'if'                                    => ['if [ -n "<DESCRIPTION>" ]; then printf %s <DESCRIPTION> > FILE; fi', '%s'],
		'case'                                  => ["case <DESCRIPTION> in It*) printf %s '<DESCRIPTION>' > FILE;; esac", '%s'],
		'loop'                                  => ['for i in <DESCRIPTION>; do printf %s "$i" > FILE; done', '%s'],
		'pipe'                                  => ['printf %s "<DESCRIPTION>" | cat 2>&1 > FILE', '%s'],
		'script given to sh as a file'          => ["cat > FILE.s <<'EOT'\nprintf %s \"\$1\"\nEOT\nsh -u FILE.s <DESCRIPTION> > FILE; rm FILE.s", '%s'],
		'argument behind sh -c'                 => ["sh -c 'printf %s \"\$1\"' sh <DESCRIPTION> > FILE", '%s'],
		'behind another program'                => ['env A=1 timeout -k 5 9 nice -n 5 printf %s <DESCRIPTION> > FILE', '%s'],
		'behind find -exec'                     => ['find /dev/null -exec printf %s "<DESCRIPTION>" \\; > FILE', '%s'],
		'read by a command of sh -c'            => ["printf %s '<DESCRIPTION>' | sh -c 'cat' > FILE", '%s'],
		'awk variable'                          => ["awk -v 'a=x' 'END { printf \"%s\", ARGV[1] }' /dev/null > FILE; printf %s <DESCRIPTION> >> FILE", '/dev/null%s'],
		'value of awk -v'                       => ["awk -F , -v 'a=b' -v b=\"\" 'BEGIN { printf \"%s\", a }' <DESCRIPTION> > FILE; printf %s <DESCRIPTION> >> FILE", 'b%s'],
		'file behind sed -e'                    => ["printf x > FILE; sed -n -e 's/x/y/' -- <DESCRIPTION> 2> /dev/null; printf %s <DESCRIPTION> >> FILE", 'x%s'],
		'beside other expansions'               => ["Y=1; printf '\x01%s%s%s' <DESCRIPTION> `printf 2` \"\${X:-a (b)}\" > FILE", "\x01%s2a (b)"],
		'line breaks from a form'               => ["cat > FILE <<EOT\r\nDevice <DESCRIPTION>\r\nEOT\r\nprintf %s <DESCRIPTION> \\\r\n >> FILE", "Device %s\n%s"],
		'group and its output'                  => ['{ printf %s "<DESCRIPTION>"; (printf b); } > FILE', '%sb'],
		'variable copied to another'            => ['X=<DESCRIPTION>; Y=$X; printf %s "$Y" > FILE', '%s'],
		'variable with its end cut off'         => ['X=box.example; printf "%s %s" "${X%%.*}" <DESCRIPTION> > FILE', 'box %s'],
		'time limit with a default'             => ['timeout ${LIMIT:-5} printf %s <DESCRIPTION> > FILE', '%s'],
		'calculation with own variable'         => ['N=1; printf "%s %s" $((N+1)) <DESCRIPTION> > FILE', '2 %s'],
		'arguments passed on'                   => ['sh -c \'printf %s "$@"\' sh <DESCRIPTION> > FILE', '%s'],
		'escape character in backticks'         => ['X=`printf "a b" | awk \'{print \$2}\'`; printf "%s %s" "$X" <DESCRIPTION> > FILE', 'b %s'],
		'variable in backticks'                 => ['X=<DESCRIPTION>; printf %s "`printf %s "$X"`" > FILE', '%s'],
		'text kept in a variable'               => ['M="Device <DESCRIPTION>"; printf %s "$M" > FILE', 'Device %s'],
		'variable of one command'               => ['X=<DESCRIPTION> sh -c \'printf %s "$X"\' > FILE', '%s'],
		'arguments of the shell'                => ['set -- <DESCRIPTION>; printf %s "$1" > FILE', '%s'],
		'calculation with numbers'              => ['printf "%s%s" $((1 + 2)) "<DESCRIPTION>" > FILE', '3%s'],
		'words that are also names of programs' => ['timeout 10 printf %s%s%s at . "<DESCRIPTION>" > FILE', 'at.%s'],
		'name that find looks for'              => ['find /dev/null -name "<DESCRIPTION>.log" -delete; printf %s <DESCRIPTION> > FILE', '%s'],
		'env with a dash'                       => ['env - printf %s <DESCRIPTION> > FILE', '%s'],
		'printf without arguments'              => ['printf 2>/dev/null; printf %s <DESCRIPTION> > FILE', '%s'],
		'where a program is'                    => ['command -v <DESCRIPTION>; printf %s <DESCRIPTION> > FILE', '%s'],
		'code of sh -c that has no tag'         => ['if [ -n "<DESCRIPTION>" ]; then sh -c "printf a"; printf %s <DESCRIPTION>; fi > FILE', 'a%s'],
		'options of other programs'             => ['env -i -u X stdbuf -oL nice -5 setsid -w flock -x FILE.l printf %s <DESCRIPTION> > FILE; rm FILE.l', '%s'],
		'comment behind the command'            => ['printf %s <DESCRIPTION> > FILE # not for "<DESCRIPTION>', '%s'],
]);

it('the text of a tag arrives unchanged wherever the tag stands', function (string $command, string $expected) {
		$expected = str_replace('%s', THOLD_TEST_COMMAND_TEXT, $expected);

		expect(thold_test_thold_command_execution_run($command))->toBe($expected);
		expect(thold_test_thold_command_execution_run($command, [], 'on'))->toBe($expected);

})->with('places of a tag');

it('a number in front of a redirection stays an argument', function () {
		expect(thold_test_thold_command_execution_run('printf %s <CURRENTVALUE>>FILE'))->toBe('95');
		expect(thold_test_thold_command_execution_run('printf %s "<b><CURRENTVALUE></b>" $((<CURRENTVALUE> + 1)) > FILE'))->toBe('<b>95</b>96');

});

it('a command of another program can have a tag as data', function (string $command) {
		expect(thold_check_command($command)->problem())->toBe('');

})->with([
	'variable of a container' => ['docker exec -e X=<DESCRIPTION> box /x.sh'],
	'program in a container'  => ['docker exec -u nobody box /x.sh <DESCRIPTION>'],
	'file name behind --'     => ['tar -cf /x.tar -- <DESCRIPTION>'],
	'message of git'          => ['git commit -m "<DESCRIPTION>"'],
	'option of a script'      => ['/x.sh --type mysql -m "<DESCRIPTION>"'],
	'name of an author'       => ['GIT_AUTHOR_NAME=<DESCRIPTION> /x.sh'],
	'path of git behind --'   => ['git log --grep="<DESCRIPTION>" -- <DESCRIPTION>'],
	'address behind --'       => ['curl -s -A "<DESCRIPTION>" -- "<DESCRIPTION>"'],
	'data of curl'            => ['curl -s -d "text=<DESCRIPTION>" --data-raw "<DESCRIPTION>" https://example.com/'],
	'subject of a mail'       => ['echo "<DESCRIPTION>" | mail -s "<DESCRIPTION>" noc@example.com'],
	'subject of mutt'         => ['echo x | mutt -s "<DESCRIPTION>" -- noc@example.com'],
	'host behind --'          => ['nc -z -- <HOSTNAME> 80'],
	'pattern of rsync'        => ['rsync -a --exclude="<DESCRIPTION>" -- <DESCRIPTION> /x'],
	'data of wget'            => ['wget -q --post-data "<DESCRIPTION>" https://example.com/'],
]);

it('a tag cannot stand where the program could read its text as an option', function (string $command) {
		expect(thold_check_command($command)->problem())->toBe('option');

})->with([
	'git'                     => ['git log <DESCRIPTION>'],
	'git with a pattern'      => ['git grep "<DESCRIPTION>" x'],
	'nc'                      => ['nc -z <HOSTNAME> 80'],
	'ncat'                    => ['ncat "<HOSTNAME>" 80'],
	'mutt'                    => ['mutt -s x "<DESCRIPTION>"'],
	'rsync'                   => ['rsync -a <DESCRIPTION> /x'],
	'scp'                     => ['scp -q <DESCRIPTION> box:/x'],
	'tar'                     => ['tar -v <DESCRIPTION>'],
	'zip'                     => ['zip -q <DESCRIPTION> x'],
	'curl'                    => ['curl -s "<DESCRIPTION>"'],
	'variable'                => ['X=<DESCRIPTION>; curl -s "$X"'],
	'data that can be a file' => ['curl -d "<DESCRIPTION>" https://example.com/'],
	'joined to its option'    => ['curl -d"<DESCRIPTION>" https://example.com/'],
	'form that can be a file' => ['curl -F "text=<DESCRIPTION>" https://example.com/'],
	'joined to a long option' => ['curl --form="text=<DESCRIPTION>" https://example.com/'],
	'wget'                    => ['wget -q <DESCRIPTION>'],
	'mail'                    => ['mail <DESCRIPTION>'],
	'mail behind --'          => ['mail -s x noc@example.com -- <DESCRIPTION>'],
	'sendmail'                => ['sendmail <DESCRIPTION>'],
]);

/** Runs a command with a value for each tag and returns what it wrote to FILE. */
function thold_test_thold_command_execution_option(string $command, array $values, string $shell = 'sh'): string {
		$file  = tempnam(sys_get_temp_dir(), 'thold-command-');
		$marks = [];

		foreach ($values as $tag => $value) {
			$command = str_replace("<$tag>", "\x01$tag\x01", $command);

			$marks["\x01$tag\x01"] = $value;
		}

		$bound = new TholdCommand(str_replace(['FILE', 'ARGS'], [$file, "sh -c 'printf [%s] \"\$@\"' sh"], $command), $marks);

		expect($bound->problem())->toBe('');

		$environment = ['PATH' => getenv('PATH')];

		foreach ($bound->environment() as $pair) {
			[$name, $value] = explode('=', $pair, 2);

			$environment[$name] = $value;
		}

		$process = proc_open([$shell, '-c', $bound->text()], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, $environment);
		proc_close($process);

		$text = (string) file_get_contents($file);
		unlink($file);

		return $text;
}

it('a value that starts with a dash is not read as an option', function (string $command, array $values, string $expected) {
		foreach (['/bin/sh', '/bin/bash'] as $shell) {
			expect(thold_test_thold_command_execution_option($command, $values, $shell))->toBe($expected, $shell);
		}

})->with([
	'argument'                    => ['ARGS <A> > FILE', ['A' => '-f'], '[ -f]'],
	'argument in quotes'          => ['ARGS "<A> down" > FILE', ['A' => '--file=x'], '[ --file=x down]'],
	'argument in single quotes'   => ["ARGS '<A>' > FILE", ['A' => '-f'], '[ -f]'],
	'dash alone'                  => ['ARGS <A> > FILE', ['A' => '-'], '[ -]'],
	'other text'                  => ['ARGS <A> "x <A>" -t<B> > FILE', ['A' => 'core-1', 'B' => '-f'], '[core-1][x core-1][-t-f]'],
	'negative number'             => ['ARGS <A> "<B>%" > FILE', ['A' => '-5', 'B' => '-12.5'], '[-5][-12.5%]'],
	'number and more text'        => ['ARGS <A> > FILE', ['A' => '-5f'], '[ -5f]'],
	'split over two tags'         => ['ARGS <A><B> > FILE', ['A' => '-', 'B' => 'f'], '[ -f]'],
	'number split off'            => ['ARGS <A><B> > FILE', ['A' => '-5', 'B' => 'f'], '[ -5f]'],
	'behind an empty tag'         => ['ARGS "<A><B>" > FILE', ['A' => '', 'B' => '-f'], '[ -f]'],
	'behind a line break'         => ['ARGS <A> > FILE', ['A' => "\n-f"], '[ -f]'],
	'behind an empty variable'    => ['ARGS "$NONE<A>" > FILE', ['A' => '-f'], '[ -f]'],
	'behind a substitution'       => ['ARGS "$(true)<A>" "$(echo x) <A>" > FILE', ['A' => '-f'], '[ -f][x -f]'],
	'behind a number'             => ["ARGS \"-5\x02<A>\" > FILE", ['A' => 'f'], '[-5 f]'],
	'behind a number, in quotes'  => ["ARGS '-5\x02<A>' > FILE", ['A' => 'f'], '[-5 f]'],
	'number of its own'           => ["ARGS -5\x02 \"-5\x02 on <A>\" > FILE", ['A' => 'f'], '[-5][-5 on f]'],
	'in a variable'               => ['X=<A>; ARGS "$X" > FILE', ['A' => '-f'], '[ -f]'],
	'in the environment'          => ['X=<A> sh -c \'printf %s "$X"\' > FILE', ['A' => '-f'], ' -f'],
	'exported'                    => ['export X=<A>; ARGS "$X" > FILE', ['A' => '-f'], '[ -f]'],
	'in a variable of env'        => ['env X=<A> sh -c \'printf %s "$X"\' > FILE', ['A' => '-f'], ' -f'],
	'in a loop'                   => ['for i in <A>; do ARGS "$i"; done > FILE', ['A' => '-f'], '[ -f]'],
	'as an argument of the shell' => ['set -- <A>; ARGS "$1" > FILE', ['A' => '-f'], '[ -f]'],
	'behind another program'      => ['timeout 5 ARGS <A> > FILE', ['A' => '-f'], '[ -f]'],
	'in backticks'                => ['ARGS "x`ARGS <A>`" > FILE', ['A' => '-f'], '[x[ -f]]'],
	'echo and printf'             => ['echo "<A>" > FILE; printf "%s" <A> >> FILE', ['A' => '-f'], "-f\n-f"],
	'comparison'                  => ['[ <A> = "-f" ] && echo same > FILE', ['A' => '-f'], "same\n"],
	'subject'                     => ['mail -s "<A>" a@b; printf x > FILE', ['A' => '-f'], 'x'],
	'behind -- and a program'     => ['env -- ARGS <A> > FILE', ['A' => '-f'], '[ -f]'],
	'behind --'                   => ['printf "a -f\\nb" | grep -- <A> > FILE', ['A' => '-f'], "a -f\n"],
	'pattern of grep'             => ['printf "a -f\\nb" | grep -e <A> > FILE', ['A' => '-f'], "a -f\n"],
	'grep without --'             => ['printf "a -v\\nb" | grep <A> > FILE', ['A' => '-v'], "a -v\n"],
]);

it('every source of text is kept from being an option', function (string $tag, array $device, array $threshold) {
		expect(thold_test_thold_command_execution_run('sh -c \'printf %s "$1"\' sh "' . $tag . '" > FILE', $device, '', $threshold))->toBe(' -f/x');

})->with([
	'device'    => ['<DESCRIPTION>', ['description' => '-f/x'], []],
	'host name' => ['<HOSTNAME>', ['hostname' => '-f/x'], []],
	'location'  => ['<LOCATION>', ['location' => '-f/x'], []],
	'notes'     => ['<DNOTES>', [], ['dnotes' => '-f/x']],
	'name'      => ['<THRESHOLDNAME>', [], ['name_cache' => '-f/x', 'name' => '-f/x']],
	'external'  => ['<EXTERNALID>', [], ['external_id' => '-f/x']],
	'threshold' => ['<NOTES>', [], ['notes' => '-f/x']],
]);

it('the -- of a program that starts another one does not count', function () {
		$bound = new TholdCommand("kubectl exec p -- /x.sh \x01A\x01; docker run img x -- \x01A\x01; foo -- x.sh \x01A\x01", ["\x01A\x01" => '-f']);

		expect($bound->problem())->toBe('');
		expect($bound->environment())->toBe(['THOLD_VALUE_1= -f', 'THOLD_VALUE_2= -f', 'THOLD_VALUE_3= -f']);

});

it('text whose start is not known cannot stand where an option can', function (string $command) {
		expect(thold_check_command($command)->problem())->toBe('option');

})->with([
	'substitution'                 => ['logger "$(echo <DESCRIPTION> | cut -c2-)"'],
	'backticks'                    => ['logger "`echo <DESCRIPTION> | cut -c2-`"'],
	'variable from a substitution' => ['X="$(echo <DESCRIPTION> | cut -c2-)"; logger "$X"'],
	'copy of such a variable'      => ['X="$(echo <DESCRIPTION>)"; Y="$X"; logger "$Y"'],
	'two variables'                => ['X=<DESCRIPTION>; Y=<HOSTNAME>; logger "$X$Y"'],
	'variable and a tag'           => ['X=<DESCRIPTION>; logger "$X<HOSTNAME>"'],
	'names of files'               => ['touch <DESCRIPTION>; for f in *; do logger "$f"; done'],
	'file with the text'           => ['echo <DESCRIPTION> > /tmp/x; logger "$(cat /tmp/x)"'],
	'variable from a file'         => ['F=/tmp/x; echo <DESCRIPTION> > $F; M="$(cat $F)"; logger "$M"'],
	'empty text of bash'           => ['logger $""<DESCRIPTION>'],
	'start cut off'                => ['X=<DESCRIPTION>; logger "${X#?}"'],
	'last argument'                => ['echo <DESCRIPTION>; logger "$_"'],
	'argument of a script'         => ['/x.sh "$(basename "<DESCRIPTION>")"'],
]);

it('text behind words of the command can come from anywhere', function (string $command) {
		expect(thold_check_command($command)->problem())->toBe('');

})->with([
	'substitution' => ['logger "Port $(echo <DESCRIPTION> | tr a-z A-Z)"'],
	'variable'     => ['X="$(echo <DESCRIPTION>)"; logger "Port $X"'],
	'behind --'    => ['logger -- "$(echo <DESCRIPTION>)"'],
	'printf'       => ['printf "%s" "$(echo <DESCRIPTION>)"'],
	'trap'         => ['snmptrap -v2c -c public h "" .1.3.6.1 .1.3.6.1.1 s "<DESCRIPTION>" i <CURRENTVALUE>'],
]);

it('on Windows a value is not read as an option', function (string $command, string $value, string $expected) {
		$bound = new TholdCommand(str_replace('<X>', "\x01X\x01", $command), ["\x01X\x01" => $value], true);

		expect($bound->problem())->toBe('');
		expect($bound->text())->toBe($expected);

})->with([
	'dash'             => ['b.exe <X> "<X> c" "a <X>"', '-f', 'b.exe " -f" " -f c" "a -f"'],
	'slash'            => ['b.exe <X>', '/f', 'b.exe " /f"'],
	'removed quote'    => ['b.exe <X>', '"-f', 'b.exe "_-f"'],
	'number'           => ['b.exe <X>', '-5.5', 'b.exe "-5.5"'],
	'joined'           => ['b.exe -t<X>', '-f', 'b.exe -t"-f"'],
	'echo'             => ['echo <X>', '-f', 'echo "-f"'],
	'behind a program' => ['c.exe | b.exe x <X>', '-f', 'c.exe | b.exe x " -f"'],
]);

it('text that comes back by way of a program is not split into more arguments', function (string $command) {
		expect(thold_check_command($command)->problem())->toBe('position');

})->with([
	'file'               => ['echo <DESCRIPTION> > /tmp/x; ls $(cat /tmp/x)'],
	'file in backticks'  => ['echo <DESCRIPTION> > /tmp/x; ls `cat /tmp/x`'],
	'variable'           => ['echo <DESCRIPTION> > /tmp/x; N=$(cat /tmp/x); ls $N'],
	'open file'          => ['ls $(cat /proc/self/environ) <DESCRIPTION>'],
	'copied file'        => ['echo <DESCRIPTION> | tee /tmp/x; ls $(cat /tmp/x)'],
	'environment'        => ['export V=<DESCRIPTION>; ls -d $(printenv V)'],
	'test'               => ['echo <DESCRIPTION> > /tmp/x; [ $(cat /tmp/x) = x ]'],
	'element'            => ['V=<DESCRIPTION>; declare "x[V]=1"'],
	'element of unset'   => ['V=<DESCRIPTION>; unset "x[V]"'],
	'element in a test'  => ['V=<DESCRIPTION>; [ $O "x[V]" ]'],
	'names of files'     => ['touch <DESCRIPTION>; for f in *; do echo $((f)); done'],
	'name of a variable' => ['V=<DESCRIPTION>; y=V; echo $((y))'],
]);

it('a command that starts a shell when no program follows does not get a tag as input', function (string $command) {
		expect(thold_check_command('echo <DESCRIPTION> | ' . $command)->problem())->toBe('code');
		expect(thold_check_command($command . ' echo <DESCRIPTION>')->problem())->toBe('');

})->with(['linux64', 'linux32', 'x86_64', 'i386', 'setarch x86_64', 'fakeroot', 'firejail', 'proot', 'systemd-run --pty']);

it('a command does not replace the variables that Thold sets', function () {
		expect(thold_check_command('THOLD_HOSTNAME=x; logger "<DESCRIPTION>"')->problem())->toBe('stored');

});

it('a variable with the name of a value cannot be calculated with', function () {
		expect(thold_check_command('y=THOLD_VALUE_1; echo <DESCRIPTION> $((y))')->problem())->toBe('stored');

});

it('a command keeps its own lists, dates and counters beside a tag', function (string $command) {
		expect(thold_check_command($command)->problem())->toBe('');

})->with([
	'date'               => ['logger $(date +%F) "<DESCRIPTION>"'],
	'date in a variable' => ['D=`date +%s`; /x.sh $D "<DESCRIPTION>"'],
	'number of a process' => ['kill -9 $(cat /tmp/p) > /dev/null 2>&1; /y.sh <DESCRIPTION>'],
	'directory'          => ['cd $(dirname /opt/x.sh); /y.sh <DESCRIPTION>'],
	'count in a test'    => ['[ `pgrep -c x` -eq 0 ] && /x.sh <DESCRIPTION>'],
	'temporary file'     => ['F=$(mktemp); echo <DESCRIPTION> > "$F"; rm $F'],
	'number and a log'   => ['kill -HUP $(cat /run/x.pid) && echo "<DESCRIPTION>" >> /tmp/log'],
	'docker network'     => ['docker run --net host --gpus all img /x.sh <DESCRIPTION>'],
	'file of its own'    => ['/x.sh "$(cat /etc/token)" "<DESCRIPTION>" >> /tmp/log'],
	'quoted output'      => ['/x.sh "$(cat /etc/hostname)" "<DESCRIPTION>"'],
	'list in braces'     => ['cp /x/{a,b} /y; logger "<DESCRIPTION>"'],
	'files of a directory' => ['for f in /etc/x/*; do /x.sh "$f" "<DESCRIPTION>"; done'],
	'counter'            => ['M=<DESCRIPTION>; i=1; i=$((i+1)); logger "$M"'],
	'docker exec'        => ['docker exec -it -u root web /x.sh <DESCRIPTION>'],
	'docker run'         => ['docker run --rm -m 1g -h h img /x.sh <DESCRIPTION>'],
	'kubectl'            => ['kubectl exec -n a pod -c b -- /x.sh <DESCRIPTION>'],
	'strace'             => ['strace -f /x.sh <DESCRIPTION>'],
	'form text'          => ['curl --form-string "text=<DESCRIPTION>" https://example.com/'],
	'commit'             => ['git commit -qm "<DESCRIPTION>"'],
	'exclude'            => ['tar -C /x --exclude=<DESCRIPTION> -cf /y.tar .'],
	'own text'           => ['curl -d "*<DESCRIPTION>* is down" https://example.com/'],
]);

it('a program that starts another one does not take it from a tag', function (string $command, string $problem) {
		expect(thold_check_command($command)->problem())->toBe($problem);

})->with([
	'docker run'     => ['docker run -h h img <DESCRIPTION>', 'program'],
	'memory'         => ['docker run -m 1g img <DESCRIPTION>', 'program'],
	'docker-compose' => ['docker-compose exec s <DESCRIPTION>', 'program'],
	'systemd-run'    => ['systemd-run <DESCRIPTION>', 'program'],
	'strace'         => ['strace <DESCRIPTION>', 'program'],
	'fakeroot'       => ['fakeroot <DESCRIPTION>', 'program'],
	'sshpass'        => ['sshpass -p x <DESCRIPTION>', 'program'],
	'unknown option' => ['docker run --unknown x img <DESCRIPTION>', 'unknown'],
	'list in braces' => ['bash {-c,} <DESCRIPTION>', 'unknown'],
	'form'           => ['curl -F "text=Down <DESCRIPTION>" https://example.com/', 'option'],
]);

it('on Windows cmd.exe is found by each of its names', function (string $command) {
		$bound = new TholdCommand(str_replace('<X>', "\x01X\x01", $command), ["\x01X\x01" => 'x'], true);

		expect($bound->problem())->not->toBe('');

})->with([
	'behind a redirection' => ['2>nul cmd /c <X>'],
	'variable'             => ['%COMSPEC% /c <X>'],
	'variable in a pipe'   => ['echo <X> | %COMSPEC%'],
	'semicolon'            => ['cmd;/c <X>'],
	'condition'            => ['if a==b cmd /c <X>'],
	'space behind =='      => ['if a== b cmd /c <X>'],
	'space in front of ==' => ['if /i not a ==b cmd /c <X>'],
	'spaces around =='     => ['if a == b cmd /c <X>'],
	'empty text'           => ['if a=="" cmd /c <X>'],
]);

it('on Windows a script can take a tag as its argument', function (string $command) {
		$bound = new TholdCommand(str_replace('<X>', "\x01X\x01", $command), ["\x01X\x01" => 'x'], true);

		expect($bound->problem())->toBe('');

})->with([
	'PowerShell' => ['powershell -NoProfile -ExecutionPolicy Bypass -File x.ps1 <X>'],
	'Python'     => ['py -3 x.py <X>'],
	'directory'  => ['"%PROGRAMFILES%\\x\\x.exe" <X>'],
	'condition'  => ['if a== b x.exe <X>'],
]);

it('time is read as a word of the shell or as a program', function () {
		expect(thold_check_command('time -p printf %s <DESCRIPTION>')->problem())->toBe('');
		expect(thold_check_command('time -p <DESCRIPTION>')->problem())->toBe('program');

});

it('every shell that can be /bin/sh reads the command the same way', function (string $command, string $expected) {
		$ran = 0;

		foreach (['/bin/dash', '/bin/bash', '/bin/zsh', '/bin/ksh', '/bin/busybox'] as $shell) {
			if (!is_executable($shell)) {
				continue;
			}

			$file  = tempnam(sys_get_temp_dir(), 'thold-command-');
			$bound = new TholdCommand(str_replace(['FILE', '<DESCRIPTION>'], [$file, "\x01TAG\x01"], $command), ["\x01TAG\x01" => THOLD_TEST_COMMAND_TEXT]);
			$env   = ['PATH' => getenv('PATH')];

			foreach ($bound->environment() as $pair) {
				[$name, $value] = explode('=', $pair, 2);
				$env[$name]     = $value;
			}

			$arguments = basename($shell) == 'busybox' ? [$shell, 'sh', '-c', $bound->text()] : [$shell, '-c', $bound->text()];
			$process   = proc_open($arguments, [], $pipes, null, $env);

			proc_close($process);

			expect($bound->problem())->toBe('');
			expect(file_get_contents($file))->toBe(str_replace('%s', THOLD_TEST_COMMAND_TEXT, $expected), $shell);

			unlink($file);
			$ran++;
		}

		expect($ran)->toBeGreaterThan(0);

})->with('places of a tag');

it('a command that cannot pass the text of a tag is not run, and the log says why', function (string $command, string $problem) {
		foreach (['', 'on'] as $queue) {
			CactiStubs::$log = [];

			expect(thold_test_thold_command_execution_run($command, [], $queue))->toBe('');
			expect(thold_test_thold_command_execution_queuedCommand())->toBeNull();
			expect(CactiStubs::$log)->toHaveCount(1);
			expect(CactiStubs::$log[0])->toContain('The High Trigger Command of TH[3] was not run: ');
			expect(CactiStubs::$log[0])->toContain(thold_command_problem_text($problem));
		}

		expect(thold_check_command($command)->problem())->toBe($problem);

})->with([
		'program'                          => ['<DESCRIPTION> > FILE', 'program'],
		'program in quotes'                => ['"/opt/<DESCRIPTION>" > FILE', 'program'],
		'program behind a variable'        => ['A=1 <DESCRIPTION> > FILE', 'program'],
		'program behind a list'            => ['true; if true; then <DESCRIPTION> > FILE; fi', 'program'],
		'program behind another program'   => ['nice -n 5 env A=1 <DESCRIPTION> > FILE', 'program'],
		'program behind timeout'           => ['timeout 5 <DESCRIPTION> > FILE', 'program'],
		'program behind find -exec'        => ['find /dev/null -exec <DESCRIPTION> \\; > FILE', 'program'],
		'program from a substitution'      => ['$(printf %s <DESCRIPTION>) > FILE', 'position'],
		'sh -c in single quotes'           => ["sh -c 'printf %s \"<DESCRIPTION>\"' > FILE", 'code'],
		'sh -c in double quotes'           => ['/bin/bash -o pipefail -ec "printf %s <DESCRIPTION>" > FILE', 'code'],
		'sh -c with a substitution'        => ['sh -c "$(printf %s <DESCRIPTION>)" > FILE', 'code'],
		'sh -c behind sudo'                => ['sudo -u nobody sh -c "printf %s <DESCRIPTION>" > FILE', 'code'],
		'sh -c with a later option'        => ['bash -c -u "printf %s <DESCRIPTION>" > FILE', 'code'],
		'sh -c with a variable'            => ['sh -c "printf %s $THOLD_DESCRIPTION" > FILE', 'code'],
		'script name'                      => ['sh <DESCRIPTION> > FILE', 'code'],
		'process substitution'             => ['bash <(printf %s <DESCRIPTION>) > FILE', 'code'],
		'eval'                             => ['eval printf %s "<DESCRIPTION>" > FILE', 'code'],
		'ssh'                              => ['ssh host "logger <DESCRIPTION>" > FILE', 'code'],
		'su'                               => ['su - nobody -c "printf %s <DESCRIPTION>" > FILE', 'code'],
		'perl'                             => ["perl -we'print \"<DESCRIPTION>\"' > FILE", 'code'],
		'mysql'                            => ["mysql -u x db -e \"insert into t values ('<DESCRIPTION>')\" > FILE", 'code'],
		'awk program'                      => ["awk -F: 'BEGIN { print \"<DESCRIPTION>\" }' > FILE", 'code'],
		'sed expression'                   => ['sed -n -e "s/x/<DESCRIPTION>/" /dev/null > FILE', 'code'],
		'variable name'                    => ['unset <DESCRIPTION>; true > FILE', 'code'],
		'test -v'                          => ['[ -v <DESCRIPTION> ]; true > FILE', 'position'],
		'second code of perl'              => ["perl -e 'print 1;' -e 'print \"<DESCRIPTION>\"' > FILE", 'code'],
		'code of php behind other options' => ["php -d memory_limit=1G -c /etc -r 'echo \"<DESCRIPTION>\";' > FILE", 'code'],
		'code of php without a space'      => ["php8.4 -r'echo \"<DESCRIPTION>\";' > FILE", 'code'],
		'argument of php that is an option' => ["php -r 'echo 1;' <DESCRIPTION> > FILE", 'code'],
		'option of perl'                   => ['perl -M<DESCRIPTION> /x.pl > FILE', 'code'],
		'long option of an interpreter'    => ['node --eval="<DESCRIPTION>" > FILE', 'code'],
		'long option and its value'        => ['ruby --eval "<DESCRIPTION>" > FILE', 'code'],
		'later code of sh'                 => ['bash --norc -o pipefail +e -c "printf %s <DESCRIPTION>" > FILE', 'code'],
		'python with a version'            => ['python3.11 -W ignore -c "print(\'<DESCRIPTION>\')" > FILE', 'code'],
		'unknown option of sudo'           => ['sudo --made-up x printf %s <DESCRIPTION> > FILE', 'unknown'],
		'unknown option of env'            => ['env -S "printf <DESCRIPTION>" > FILE', 'unknown'],
		'variable as the program'          => ['$X printf %s <DESCRIPTION> > FILE', 'unknown'],
		'program behind long options'      => ['timeout --signal KILL 5 <DESCRIPTION> > FILE', 'program'],
		'time limit'                       => ['timeout <DESCRIPTION> 5 true > FILE', 'program'],
		'flock with code'                  => ['flock -w 5 FILE.l -c "printf %s <DESCRIPTION>" > FILE', 'code'],
		'code in another program'          => ['docker exec box sh -c "printf %s <DESCRIPTION>" > FILE', 'code'],
		'ssh in another program'           => ['sshpass -e ssh host "logger <DESCRIPTION>" > FILE', 'code'],
		'ssh without a command'            => ['printf %s <DESCRIPTION> | ssh -o BatchMode=yes host > FILE', 'code'],
		'runuser'                          => ['runuser nobody --command="printf <DESCRIPTION>" > FILE', 'code'],
		'user name of su'                  => ['su <DESCRIPTION> -c true > FILE', 'code'],
		'input of su'                      => ['printf %s <DESCRIPTION> | su nobody > FILE', 'code'],
		'input of mysql'                   => ['printf %s <DESCRIPTION> | mysql -u x db > FILE', 'code'],
		'statement behind --execute'       => ['mysql --execute "select 1" -D <DESCRIPTION> > FILE', 'code'],
		'program from awk -f'              => ['awk -f <DESCRIPTION> /dev/null > FILE', 'code'],
		'file of awk -f'                   => ['awk -f /x.awk <DESCRIPTION> > FILE', 'code'],
		'sed file that can be an option'   => ['sed --expression="s/x/y/" --file=/x.sed /dev/null <DESCRIPTION> > FILE', 'code'],
		'script from standard input'       => ['printf %s <DESCRIPTION> | sh -- /dev/stdin > FILE', 'code'],
		'script made by a command'         => ['. "$(printf %s <DESCRIPTION>)" > FILE', 'code'],
		'script named by a variable'       => ['X=<DESCRIPTION>; . "$X" > FILE', 'code'],
		'sourced file'                     => ['. <DESCRIPTION> > FILE', 'code'],
		'format of printf that is a value' => ['printf <DESCRIPTION> > FILE', 'format'],
		'printf -v'                        => ['printf -v <DESCRIPTION> x; true > FILE', 'stored'],
		'integer variable'                 => ['declare -i x=<DESCRIPTION>; true > FILE', 'stored'],
		'PATH'                             => ['PATH=<DESCRIPTION> true > FILE', 'program'],
		'exported PATH'                    => ['export PATH=<DESCRIPTION>; true > FILE', 'program'],
		'variable in sh -c'                => ['X="<DESCRIPTION>"; sh -c "printf %s $X" > FILE', 'code'],
		'variable in eval'                 => ['for i in "<DESCRIPTION>"; do eval "$i"; done > FILE', 'code'],
		'argument used as code in sh -c'   => ["sh -c 'eval \"\$1\"' sh <DESCRIPTION> > FILE", 'code'],
		'argument used in a calculation'   => ["sh -c 'echo \$((\$1 / 2))' sh <DESCRIPTION> > FILE", 'position'],
		'variable in a calculation'        => ['X=<DESCRIPTION>; printf %s $((X / 2)) > FILE', 'position'],
		'variable in a conditional'        => ['X=<DESCRIPTION>; [[ -n a && 1 -eq $X ]]; true > FILE', 'position'],
		'variable in a loop head'          => ['X=<DESCRIPTION>; for ((i = X; i < 1; i++)); do true; done > FILE', 'position'],
		'function'                         => ['f() { printf %s "$1"; }; f <DESCRIPTION> > FILE', 'stored'],
		'function with its keyword'        => ['function f { printf %s "$1"; }; f <DESCRIPTION> > FILE', 'stored'],
		'loop over the arguments'          => ["sh -c 'for i do printf %s \"\$i\"; done' sh <DESCRIPTION> > FILE", 'stored'],
		'loop with a special name'         => ['for RANDOM in <DESCRIPTION>; do true; done > FILE', 'code'],
		'variable read before it is set'   => ['for i in 1 2; do $X; X=<DESCRIPTION>; done > FILE', 'position'],
		'argument as the program'          => ["sh -c '\$1' sh <DESCRIPTION> > FILE", 'position'],
		'variable in $[ ]'                 => ['X=<DESCRIPTION>; printf %s $[X] > FILE', 'position'],
		'variable as an offset'            => ['X=<DESCRIPTION>; printf %s "${HOME:0+X}" > FILE', 'position'],
		'variable named by a variable'     => ['X=<DESCRIPTION>; printf %s "${!X}" > FILE', 'position'],
		'last argument'                    => ['printf %s <DESCRIPTION>; $_ > FILE', 'position'],
		'case pattern'                     => ['case a in <DESCRIPTION>) true;; esac > FILE; case a in b) true;; <DESCRIPTION>) true;; esac', 'position'],
		'directory of a program'           => ['cd <DESCRIPTION> && ./x > FILE', 'program'],
		'program name from a pattern'      => ['/bin/s[h] -c "printf <DESCRIPTION>" > FILE', 'unknown'],
		'option value that can be empty'   => ['env -u <DESCRIPTION> true > FILE', 'code'],
		'time limit from a variable'       => ['timeout $LIMIT true <DESCRIPTION> > FILE', 'unknown'],
		'files read by perl -n'            => ["perl -ne 'print' <DESCRIPTION> > FILE", 'code'],
		'module of python'                 => ['python3 -m timeit <DESCRIPTION> > FILE', 'code'],
		'path of find'                     => ['find <DESCRIPTION> -name x > FILE', 'code'],
		'value on both sides of a test'    => ['[ <DESCRIPTION> <LOCATION> ]; true > FILE', 'position'],
		'option of git with a command'     => ['git -c core.pager=<DESCRIPTION> log > FILE', 'code'],
		'program in a container'           => ['docker exec <DESCRIPTION> true > FILE', 'program'],
		'THOLD_ variable in $(( ))'        => ['printf %s $((THOLD_HOSTNAME)) > FILE', 'position'],
		'THOLD_ variable in $[ ]'          => ['printf %s $[THOLD_HOSTNAME] > FILE', 'position'],
		'bracket behind a backslash'       => ['printf %s "${X:-a\}b}" <DESCRIPTION> > FILE', 'position'],
		'option value from a variable'     => ['env -u $NAME true <DESCRIPTION> > FILE', 'unknown'],
		'value joined to a long option'    => ['env --unset=<DESCRIPTION> true > FILE', 'code'],
		'value joined to an option'        => ['env -u<DESCRIPTION> true > FILE', 'code'],
		'file descriptor in a variable'    => ['printf %s {fd}</dev/null <DESCRIPTION> > FILE', 'position'],
		'shell of chroot'                  => ["chroot / > FILE <<EOT\n<DESCRIPTION>\nEOT", 'code'],
		'awk in a container'               => ['docker exec box awk "<DESCRIPTION>" > FILE', 'code'],
		'variable in a container'          => ['docker exec box $SHELL -c "<DESCRIPTION>" > FILE', 'unknown'],
		'sftp commands'                    => ['printf %s <DESCRIPTION> | sftp host > FILE', 'code'],
		'variable without quotes'          => ['X=<DESCRIPTION>; printf %s $X > FILE', 'position'],
		'substitution without quotes'      => ['printf %s $(printf %s <DESCRIPTION>) > FILE', 'position'],
		'argument without quotes'          => ["sh -c 'printf %s \$1' sh <DESCRIPTION> > FILE", 'position'],
		'exported without quotes'          => ['X=<DESCRIPTION>; export Y=$X; true > FILE', 'position'],
		'case in a nested loop'            => ['printf %s "$(for i in a; do case $i in a) printf <DESCRIPTION>;; esac; done)" > FILE', 'position'],
		'name of a variable in a variable' => ['X=<DESCRIPTION>; Y=X; printf %s $((Y)) > FILE', 'position'],
		'conditional with such a name'     => ['X=<DESCRIPTION>; Y=X; [[ $Y -gt 1 ]]; true > FILE', 'position'],
		'last argument in a calculation'   => ['true <DESCRIPTION>; printf %s $((_)) > FILE', 'position'],
		'element named in a test'          => ['X=<DESCRIPTION>; [ -v "a[X]" ]; true > FILE', 'position'],
		'loop without a list'              => ["sh -c 'for i; do printf %s \"\$i\"; done' sh <DESCRIPTION> > FILE", 'stored'],
		'declared array'                   => ['declare -a X="<DESCRIPTION>"; true > FILE', 'stored'],
		'format that starts with a tag'    => ['printf "<DESCRIPTION> [x]" > FILE', 'format'],
		'two opening brackets'             => ['((true); true); printf %s <DESCRIPTION> > FILE', 'position'],
		'calculation with a subshell'      => ['printf %s $((true) ; true) <DESCRIPTION> > FILE', 'position'],
		'list in braces'                   => ['printf {%s,%s} <DESCRIPTION> > FILE', 'unknown'],
		'function with a line break'       => ["f(\\\n) { true; }; f <DESCRIPTION> > FILE", 'stored'],
		'earlier directory'                => ['OLDPWD=<DESCRIPTION>; cd - > FILE', 'program'],
		'option that can have no value'    => ['sh -c \'env -u "$@" printf %s\' sh <DESCRIPTION> > FILE', 'code'],
		'file name that can be an option'  => ['tar -cf FILE /etc/hostname <DESCRIPTION>', 'option'],
		'program behind --'                => ['kubectl exec box -- <DESCRIPTION> > FILE', 'program'],
		'name of a container'              => ['docker exec <DESCRIPTION> true > FILE', 'program'],
		'wrapper with an unknown option'   => ['prlimit --nofile=99 printf %s <DESCRIPTION> > FILE', 'unknown'],
		'variable in backticks'            => ['X=<DESCRIPTION>; printf %s "`eval "$X"`" > FILE', 'code'],
		'set from backticks'               => ['X=<DESCRIPTION>; Y=`eval "$X"`; true > FILE', 'code'],
		'argument in backticks'            => ["sh -c 'printf %s \"`eval \"\$1\"`\"' sh <DESCRIPTION> > FILE", 'code'],
		'backticks in a document'          => ["X=<DESCRIPTION>; cat > FILE <<EOT\n`eval \"\$X\"`\nEOT", 'code'],
		'backticks in backticks'           => ['X=<DESCRIPTION>; Y=`printf %s \\`eval "$X"\\``; true > FILE', 'position'],
		'backticks in a substitution'      => ['X=<DESCRIPTION>; printf %s "$(printf %s "`eval "$X"`")" > FILE', 'code'],
		'substitution in backticks'        => ['X=<DESCRIPTION>; printf %s "`printf %s $(eval "$X")`" > FILE', 'code'],
		'input of a shell in backticks'    => ['printf %s <DESCRIPTION> | printf %s "`sh`" > FILE', 'code'],
		'conditional with brackets'         => ['[[ -n a && ( a == <DESCRIPTION> ) ]]; true > FILE', 'position'],
		'array'                            => ['X=(<DESCRIPTION>); true > FILE', 'stored'],
		'quotes in a parameter expansion'  => ['printf %s ${X:-"}"} "<DESCRIPTION>" > FILE', 'position'],
		'behind &>'                        => ['printf %s &>/dev/null <DESCRIPTION> > FILE', 'program'],
		'document that does not end'       => ["cat > FILE <<EOT\n<DESCRIPTION>\n", 'syntax'],
		'here-document of a group'         => ["{ sh; } > FILE <<EOT\nprintf %s <DESCRIPTION>\nEOT", 'code'],
		'lines read as code'               => ["while read l; do eval \"\$l\"; done > FILE <<EOT\n<DESCRIPTION>\nEOT", 'stored'],
		'variable in the input of a shell' => ["sh > FILE <<EOT\nprintf %s \$THOLD_DESCRIPTION\nEOT", 'code'],
		'process substitution as input'    => ['bash < <(printf %s <DESCRIPTION>) > FILE', 'code'],
		'piped to a shell'                 => ['printf %s "<DESCRIPTION>" | sh > FILE', 'code'],
		'piped to a shell on the next line' => ["printf %s \"<DESCRIPTION>\" |\n sh -s > FILE", 'code'],
		'piped to a group'                 => ['printf %s "<DESCRIPTION>" | { true; sh; } > FILE', 'code'],
		'piped to a subshell'              => ['printf %s "<DESCRIPTION>" |& (sh) > FILE', 'code'],
		'piped to a shell in sh -c'        => ["printf %s '<DESCRIPTION>' | sh -c 'true; sh' > FILE", 'code'],
		'piped to xargs sh'                => ['printf %s "<DESCRIPTION>" | xargs -I{} sh -c "echo {}" > FILE', 'code'],
		'here-document of a shell'         => ["sh > FILE <<EOT\nprintf %s <DESCRIPTION>\nEOT", 'code'],
		'here-document piped to a shell'   => ["cat <<EOT | sh > FILE\nprintf %s <DESCRIPTION>\nEOT", 'code'],
		'here-string of a shell'           => ['bash > FILE <<< "printf %s <DESCRIPTION>"', 'code'],
		'quoted here-document'             => ["cat > FILE <<'EOT'\n<DESCRIPTION>\nEOT", 'document'],
		'arithmetic'                       => ['printf %s $((<DESCRIPTION> + 1)) > FILE', 'position'],
		'arithmetic command'               => ['((x = <DESCRIPTION>)); true > FILE', 'position'],
		'parameter expansion'              => ['printf %s "${X:-<DESCRIPTION>}" > FILE', 'position'],
		'conditional expression'           => ['[[ <DESCRIPTION> -gt 1 ]]; true > FILE', 'position'],
		'behind a backslash'               => ['printf %s \\<DESCRIPTION> > FILE', 'position'],
		'behind a backslash in quotes'     => ['printf %s "\\<DESCRIPTION>" > FILE', 'position'],
		'$ in front of single quotes'      => ["printf %s \$'<DESCRIPTION>' > FILE", 'position'],
		'nested backticks'                 => ['printf %s `printf %s \\`printf %s <DESCRIPTION>\\`` > FILE', 'position'],
		'escaped quote in a document'      => ["cat > FILE <<EOT\n`printf %s \\\"<DESCRIPTION>\\\"`\nEOT", 'position'],
		'case in a substitution'           => ['printf %s $(case <DESCRIPTION> in a) true;; esac) > FILE', 'position'],
		'here-document named by a tag'     => ["cat > FILE <<x<DESCRIPTION>\nx\n", 'position'],
		'open double quote'                => ['printf %s "<DESCRIPTION> > FILE', 'syntax'],
		'open single quote'                => ["printf %s <DESCRIPTION> ' > FILE", 'syntax'],
		'open substitution'                => ['printf %s $(printf %s <DESCRIPTION> > FILE', 'syntax'],
		'open backtick'                    => ['printf %s <DESCRIPTION> ` > FILE', 'syntax'],
		'open bracket'                     => ['printf %s <DESCRIPTION> ${X > FILE', 'syntax'],
		'open document'                    => ['printf %s $(cat <<EOT <DESCRIPTION>) > FILE', 'syntax'],
]);

it('a command without a tag is run as it is', function (string $command) {
		$bound = new TholdCommand($command, []);

		expect($bound->text())->toBe($command);
		expect($bound->problem())->toBe('');
		expect($bound->environment())->toBe([]);

})->with([
		'quotes'           => ["/bin/sh -c 'echo \"oops\"; exit 1'"],
		'open quote'       => ["echo it's"],
		'ansi quotes'      => ["printf \$'\\'' \$THOLD_ID `a \\` b`"],
		'variable in sh'   => ["sh -c 'echo \"\$THOLD_NOTES\"'"],
		'other backticks'  => ['echo "`date \"+%H\"` $THOLD_NOTES"'],
		'number in sh'     => ['sh -c "echo $THOLD_ID ${THOLD_HI}"'],
		'arithmetic'       => ['echo $(($THOLD_ID + 1)) "${THOLD_NOTES:-none}" $THOLD_NOTES'],
		'document'         => ["sh <<'EOT'\necho \"\$THOLD_NOTES\"\nEOT\necho \"`echo \$THOLD_NOTES`\""],
]);

it('numbers and labels of Thold go into the command as they are', function () {
		$command = 'printf %s "$((<THOLD_ID> + <HI>)) <CURRENTVALUE> <THOLDTYPE>" > FILE';

		$GLOBALS['thold_types'] = [0 => 'High / Low'];

		expect(thold_test_thold_command_execution_run($command))->toBe('93 95 High / Low');

		// Anything else in the same place is text
		expect(thold_test_thold_command_execution_run('printf %s "<CURRENTVALUE>" > FILE', [], '', ['lastread' => THOLD_TEST_COMMAND_TEXT]))->toBe(THOLD_TEST_COMMAND_TEXT);
		expect(thold_test_thold_command_execution_run($command, [], '', ['lastread' => 'x', 'thold_hi' => 'x']))->toBe('');

});

it('line breaks and NUL bytes are left out, other bytes arrive as they are', function () {
		$text = "caf\xc3\xa9 \xff\xfe \t end";

		expect(thold_test_thold_command_execution_run('printf %s "<DESCRIPTION>" > FILE', ['description' => $text]))->toBe($text);
		expect(thold_test_thold_command_execution_run("printf %s '<DESCRIPTION>' > FILE", ['description' => "a\r\nb\0c"]))->toBe('abc');
		expect(thold_test_thold_command_execution_run('printf %s "$THOLD_DESCRIPTION" > FILE', ['description' => "a\nb\0c"]))->toBe("a\nbc");

});

it('a queued command with bytes that JSON or the environment cannot hold is still run', function (string $command, string $text, string $expected) {
		expect(thold_test_thold_command_execution_run($command, ['description' => $text], 'on'))->toBe($expected);

})->with([
		'not UTF-8' => ['printf %s "<DESCRIPTION>" > FILE', "up \xff", "up \u{FFFD}"],
		'NUL'       => ['printf %s "$THOLD_DESCRIPTION" > FILE', "a\nb\0c", "a\nbc"],
]);

it('an empty value leaves out an argument of its own', function () {
		expect(thold_test_thold_command_execution_run('printf "[%s]" a <NOTES> "<NOTES>" b > FILE'))->toBe('[a][][b]');

});

it('a value of one command does not reach the next one', function () {
		CactiStubs::$configOptions['thold_notification_queue'] = '';

		$device = thold_test_thold_command_execution_device();
		$first  = thold_test_thold_command_execution_threshold(['trigger_cmd_high' => 'true <DESCRIPTION>']);
		$second = thold_test_thold_command_execution_threshold(['trigger_cmd_high' => 'true']);

		thold_command_execution($first, $device, true, false, false);
		expect(getenv('THOLD_VALUE_1'))->toBe('router1');

		thold_command_execution($second, $device, true, false, false);
		expect(getenv('THOLD_VALUE_1'))->toBeFalse();

		thold_clear_environ();

});

it('a value that a plugin puts in place of its own tag is text too', function () {
		CactiStubs::$hooks['thold_replacement_text'] = function (array $data): array {
			$data['text'] = str_replace('<RACK NAME>', THOLD_TEST_COMMAND_TEXT, $data['text']);

			return $data;
		};

		expect(thold_test_thold_command_execution_run('printf %s "in <RACK NAME>" > FILE'))->toBe('in ' . THOLD_TEST_COMMAND_TEXT);

});

it('a command queued by an earlier version runs only when its tags are plain arguments', function (array $commands, bool $runs) {
		$file  = tempnam(sys_get_temp_dir(), 'thold-command-');
		$event = [
			'command'     => "printf %s 'router1' > " . $file,
			'data'        => $commands + ['id' => 3],
			'environment' => ['THOLD_ID=3']
		];

		thold_notification_run_command(['id' => 9, 'event_data' => json_encode($event)], 1, 'thold_cmd', microtime(true));

		expect(file_get_contents($file))->toBe($runs ? 'router1' : '');
		unlink($file);

		$updates = CactiStubs::callsTo('db_execute_prepared');

		expect($updates[0]['params'][0])->toBe($runs ? 0 : 1);

		if (!$runs) {
			expect(CactiStubs::$log[0])->toContain('Trigger Command of TH[3] was not run: ');
		}

})->with([
		'no tag'              => [['trigger_cmd_high' => 'printf "%s"'], true],
		'plain argument'      => [['trigger_cmd_high' => 'printf %s <DESCRIPTION>', 'trigger_cmd_low' => ''], true],
		'in double quotes'    => [['trigger_cmd_high' => 'printf %s "<DESCRIPTION>"'], false],
		'in single quotes'    => [['trigger_cmd_low' => "printf %s '|query_ifAlias|'"], false],
		'in backticks'        => [['trigger_cmd_norm' => 'printf %s `printf %s |custom_a b|`'], false],
		'in sh -c'            => [['trigger_cmd_norm' => 'sh -c <DESCRIPTION>'], false],
		'plugin tag'          => [['trigger_cmd_high' => 'printf %s <RACK>'], true],
		'quoted plugin tag'   => [['trigger_cmd_high' => 'printf %s "<RACK>"'], false],
		'no command'          => [['trigger_cmd_high' => ''], false],
]);

it('a value cannot stand where the shell reads its text a second time', function (string $command, string $problem = 'position') {
		expect(thold_check_command($command)->problem())->toBe($problem);

})->with([
		'output and errors'            => ['true >& <DESCRIPTION>'],
		'copied output'                => ['true 1>&"<DESCRIPTION>"'],
		'copied input'                 => ["true <& '<DESCRIPTION>'"],
		'output of a group'            => ['{ true; } >& "x<DESCRIPTION>"'],
		'output'                       => ['true > "/tmp/<DESCRIPTION>"'],
		'end of a file'                => ['true >> "/tmp/<DESCRIPTION>"'],
		'output over a file'           => ['true >| <DESCRIPTION>'],
		'both outputs'                 => ['true &> <DESCRIPTION>'],
		'both outputs, end of a file'  => ['true &>> <DESCRIPTION>'],
		'input'                        => ['cat < <DESCRIPTION>'],
		'input and output'             => ['cat <> <DESCRIPTION>'],
		'variable as a target'         => ['X=<DESCRIPTION>; true >& "$X"'],
		'output of a command'          => ['true >& "$(echo <DESCRIPTION>)"'],
		'THOLD_ variable as a target'  => ['true >& "$THOLD_NOTES"'],
		'copied THOLD_ variable'       => ['X="$THOLD_NOTES"; true >& "$X"'],
		'THOLD_ variable as a file'    => ['true > "/tmp/$THOLD_NOTES"'],
		'start-up file'                => ['BASH_ENV="$THOLD_NOTES" bash -c true', 'program'],
		'prompt'                       => ['PS4="$THOLD_NOTES"; set -x; true', 'program'],
		'number of the shell'          => ['RANDOM=$THOLD_NOTES', 'program'],
		'width of the screen'          => ['COLUMNS=<DESCRIPTION>; true', 'program'],
		'exported number'              => ['export SECONDS="$THOLD_NOTES"', 'program'],
		'test without quotes'          => ['[ $THOLD_NOTES ]'],
		'test for a terminal'          => ['test -t <DESCRIPTION>'],
		'name in a test'               => ['[ THOLD_NOTES -eq 1 ]'],
		'number in a conditional'      => ['[[ "$THOLD_NOTES" -eq 1 ]]'],
		'name in a conditional'        => ['X=$THOLD_NOTES; [[ X -gt 1 ]]'],
		'variable of a conditional'    => ['[[ -v $THOLD_NOTES ]]'],
		'terminal of a conditional'    => ['[[ -t "$THOLD_NOTES" ]]'],
		'let'                          => ['let "x=$THOLD_NOTES"', 'stored'],
		'read'                         => ['read "$THOLD_NOTES"', 'stored'],
		'compgen'                      => ['compgen -W "$THOLD_NOTES"', 'stored'],
		'getopts'                      => ['getopts x "$THOLD_NOTES"', 'stored'],
		'name for printf'              => ['printf -v "$THOLD_NOTES" x', 'stored'],
		'integer'                      => ['declare -i x="$THOLD_NOTES"', 'stored'],
		'other integer'                => ['integer x=<DESCRIPTION>'],
		'floating point number'        => ['float x=<DESCRIPTION>'],
		'exit code'                    => ['exit <DESCRIPTION>'],
		'return code'                  => ['return "$THOLD_NOTES"'],
		'number of loops'              => ['break <DESCRIPTION>'],
		'number of arguments'          => ['shift <DESCRIPTION>'],
		'limit'                        => ['ulimit -n <DESCRIPTION>'],
		'number for printf'            => ['printf "%s %d" a <DESCRIPTION>'],
		'number behind an empty value' => ['printf "%s %d %s" <DESCRIPTION> 5 <HOSTNAME>'],
		'width for printf'             => ['printf "%*s" <DESCRIPTION> a'],
		'date for printf'              => ['printf "%(%F)T" <DESCRIPTION>'],
		'print to a variable'          => ['print -v <DESCRIPTION> x'],
		'print that starts with it'    => ['print "$THOLD_NOTES"', 'option'],
		'index'                        => ['echo "${x[$THOLD_NOTES]}"'],
		'index by name'                => ['X=$THOLD_NOTES; echo "${a[X]}"'],
		'offset'                       => ['X=$THOLD_NOTES; echo "${HOME:X}"'],
		'variable named by a value'    => ['X=$THOLD_NOTES; echo "${!X}"'],
		'prompt made of a value'       => ['echo "${THOLD_NOTES@P}"'],
		'element that is set'          => ['x[$THOLD_NOTES]=1'],
		'element set by name'          => ['X=$THOLD_NOTES; a[X]=1'],
		'calculation with a copy'      => ['X=$THOLD_NOTES; echo $((X))'],
		'calculation in a loop'        => ['for i in "$THOLD_NOTES"; do echo $((i)); done'],
		'(( )) with a copy'            => ['X=$THOLD_NOTES; ((X))'],
		'$[ ] with a copy'             => ['X=$THOLD_NOTES; echo $[X]'],
		'text that read stored'        => ['echo "$THOLD_NOTES" | while read x; do echo $((x)); done'],
		'name of a copy'               => ['X=$THOLD_NOTES; let X', 'stored'],
		'name in a variable'           => ['X=THOLD_NOTES; echo $((X))'],
		'number of the shell by name'  => ['X=$THOLD_NOTES; RANDOM=X', 'program'],
		'integer by name'              => ['declare -i x=THOLD_NOTES', 'stored'],
		'array'                        => ['a=(1 "$THOLD_NOTES"); eval "${a[1]}"', 'code'],
		'text of printf -v'            => ['printf -v m "%s" "$THOLD_NOTES"; eval "$m"', 'code'],
		'argument of a function'       => ['f() { eval "$1"; }; f "$THOLD_NOTES"', 'code'],
		'function with a space'        => ['f () { eval "$1"; }; f "$THOLD_NOTES"', 'code'],
		'function with its keyword'    => ['function f { eval "$1"; }; f "$THOLD_NOTES"', 'stored'],
		'exit code by name'            => ['X=$THOLD_NOTES; exit X'],
		'number for printf by name'    => ['X=$THOLD_NOTES; printf %d X'],
		'name in a loop'               => ['X=$THOLD_NOTES; for i in X; do echo $((i)); done'],
		'name in a loop with let'      => ['X=$THOLD_NOTES; for i in X; do let i; done', 'stored'],
		'prompt in a default'          => ['echo "${N:-${THOLD_NOTES@P}}"'],
		'copy in eval'                 => ['X=$THOLD_NOTES; eval "$X"', 'code'],
		'argument of the shell'        => ['set -- "$THOLD_NOTES"; eval "$1"', 'code'],
		'argument behind sh -c'        => ['sh -c \'eval "$1"\' sh "$THOLD_NOTES"', 'code'],
		'eval behind sh -c'            => ['sh -c \'eval "$THOLD_NOTES"\'', 'code'],
		'calculation in backticks'     => ['X=$THOLD_NOTES; echo "`echo $((X))`"'],
		'escaped variable'             => ['echo "`eval \"\$THOLD_NOTES\"`"'],
]);

it('a THOLD_ variable can stand where the shell reads its text once', function (string $command) {
		expect(thold_check_command($command)->problem())->toBe('');

})->with([
		'here-string'         => ['cat <<< "<DESCRIPTION>"'],
		'here-document'       => ["cat <<EOT\n<DESCRIPTION> \$THOLD_NOTES\nEOT"],
		'process as input'    => ['cat < <(echo <DESCRIPTION>)'],
		'number and errors'   => ['logger <CURRENTVALUE> >/dev/null 2>&1'],
		'number as a file'    => ['logger <DESCRIPTION> > /tmp/<THOLD_ID>.log'],
		'variable as a file'  => ['L=/tmp/log; logger <DESCRIPTION> >> "$L" 2>&1'],
		'conditional'         => ['[[ "$THOLD_NOTES" == *x* && -n $THOLD_HOSTNAME ]] && logger x'],
		'test'                => ['[ "$THOLD_NOTES" = x ] && logger x'],
		'part of the text'    => ['logger "${THOLD_NOTES:0:50}"'],
		'copy'                => ['X="$THOLD_NOTES"; logger -- "$X"'],
		'read by a loop'      => ['echo "$THOLD_NOTES" | while read -r x; do logger -- "$x"; done'],
		'function'            => ['f() { logger -- "$1"; }; f "$THOLD_NOTES"'],
		'text into printf -v' => ['printf -v m "%s" "$THOLD_NOTES"; logger -- "$m"'],
		'number and text'     => ['printf "%s is at %.2f%%\n" "<DESCRIPTION>" <CURRENTVALUE>'],
		'width in the format' => ['printf "%-20s|%5.5s" <DESCRIPTION> <HOSTNAME>'],
		'print'               => ['print -r -- "$THOLD_NOTES"'],
		'exit with a number'  => ['logger <DESCRIPTION>; exit 1'],
		'code with eval'      => ['sh -c \'eval "$1"\' sh "echo x"'],
]);

it('an argument of the shell is followed like a variable with a value', function (string $body, string $problem = 'position') {
		foreach (['set -- "$THOLD_NOTES"; @', 'f() { @; }; f "$THOLD_NOTES"', 'function f { @; }; f "$THOLD_NOTES"', 'sh -c \'@\' x "$THOLD_NOTES"', 'bash -c \'@\' x "$THOLD_NOTES"'] as $way) {
			$command = str_replace('@', $body, $way);

			// A program on the same line as the word function is refused as part of the function
			expect(thold_check_command($command)->problem())->toBeIn([$problem, 'stored'], $command);
		}

})->with([
		'offset'                      => ['echo "${HOME:$1}"'],
		'length'                      => ['echo "${HOME:0:${1}}"'],
		'index'                       => ['echo "${x[$1]}"'],
		'prompt'                      => ['echo "${1@P}"'],
		'prompt of all arguments'     => ['echo "${@@P}"'],
		'variable named by it'        => ['echo "${!1}"'],
		'place in the arguments'      => ['echo "${@:$1}"'],
		'place by name'               => ['echo "${@:THOLD_NOTES}"'],
		'$[ ]'                        => ['echo $[$1]'],
		'$[ ] with braces'            => ['echo $[${10}]'],
		'$(( ))'                      => ['echo $(($1))'],
		'$(( )) with braces'          => ['echo $((${1} + 1))'],
		'$(( )) with all arguments'   => ['echo $(($*))'],
		'element that is set'         => ['x[$1]=1'],
		'all arguments in eval'       => ['eval $*', 'code'],
		'list of arguments in eval'   => ['eval $@', 'code'],
		'all arguments as a target'   => ['true >& $*'],
		'command in a default'        => ['echo "${x:-$(echo $1)}"'],
		'loop without a list'         => ['for i; do echo "${HOME:i}"; done'],
		'loop with do'                => ['for i do eval "$i"; done', 'code'],
		'option with a value'         => ['while getopts a: o; do eval "$OPTARG"; done', 'code'],
		'option in a calculation'     => ['while getopts a: o; do echo "${HOME:OPTARG}"; done'],
]);

it('an argument of the shell can stand where its text is read once', function (string $body) {
		foreach (['set -- "$THOLD_NOTES"; @', 'f() { @; }; f "$THOLD_NOTES"', 'sh -c \'@\' x "$THOLD_NOTES"', 'sh -c \'@\' x <DESCRIPTION>'] as $way) {
			$command = str_replace('@', $body, $way);

			expect([$command, thold_check_command($command)->problem()])->toBe([$command, '']);
		}

})->with([
		'argument'              => ['logger -- "$1"'],
		'all arguments'         => ['logger -- "$@"'],
		'text of printf'        => ['printf "%s\n" "$1"'],
		'default'               => ['logger -- "${1:-none}"'],
		'number of arguments'   => ['[ $# -gt 1 ] || logger -- "$1"'],
		'calculation'           => ['echo $((60 * 5)); logger -- "$1"'],
		'loop over them'        => ['for i in "$@"; do logger -- "$i"; done'],
		'numbered loop'         => ['for i in 1 2; do logger -- "$1"; done'],
]);

it('a part of an argument can be used in a command without a tag', function () {
		expect(thold_check_command('sh -c \'logger -- "${1:0:20}" "${HOME:1:2}"; shift; for i; do logger -- "$i"; done\' x "$THOLD_NOTES"')->problem())->toBe('');
});

it('a form that is seldom used is refused as well', function (string $command, string $problem) {
		expect(thold_check_command($command)->problem())->toBe($problem);

})->with([
		'name with a backslash'       => ['s\h -c "<DESCRIPTION>"', 'code'],
		'arguments that can be empty' => ['timeout "$@" /x.sh "<DESCRIPTION>"', 'unknown'],
		'time that can be empty'      => ['timeout -- <DESCRIPTION> /x.sh', 'unknown'],
		'format behind a target'      => ['printf 2>/dev/null "<DESCRIPTION>"', 'format'],
		'format in a variable'        => ['printf $X "<DESCRIPTION>"', 'code'],
		'brace behind a backslash'    => ['echo "${x#\{}" "<DESCRIPTION>"', 'position'],
		'variable in a document'      => ["sh <<'E'\neval \"\$THOLD_NOTES\"\nE", 'code'],
		'output of a program'         => ['X=$(curl http://h/); logger $X "<DESCRIPTION>"', 'position'],
		'files of perl'               => ['perl -n /x.pl "<DESCRIPTION>"', 'code'],
		'shell that reads its input'  => ['sh -s a "<DESCRIPTION>"', 'code'],
		'place of an option of php'   => ['php -r "echo 1;" "<DESCRIPTION>"', 'code'],
		'env with a dash'             => ['env - "<DESCRIPTION>"', 'program'],
		'second program of find'      => ['find / -exec logger x \; -exec sh \; "<DESCRIPTION>"', 'code'],
		'host of ssh'                 => ['ssh "<HOSTNAME>" uptime', 'code'],
		'program behind &>'           => ['/x.sh &> /y logger "<DESCRIPTION>"', 'position'],
		'open backtick in backticks'  => ['echo "`echo \`date`" "<DESCRIPTION>"', 'syntax'],
		'time in a variable'          => ['timeout "$THOLD_NOTES" /x.sh "<DESCRIPTION>"', 'code'],
		'joined statement'            => ['mysql --execute="$THOLD_NOTES"', 'code'],
		'short joined statement'      => ['mysql -e"$THOLD_NOTES"', 'code'],
		'variable in a test'          => ['[ -v "$X" ] && logger "<DESCRIPTION>"', 'position'],
]);

it('a form that is seldom used can stand beside a tag', function (string $command) {
		expect(thold_check_command($command)->problem())->toBe('');

})->with([
		'test with &&'             => ['[[ -n x && x == y ]] && logger "<DESCRIPTION>"'],
		'calculation and set'      => ['set -- a; echo $((1+x)) "<DESCRIPTION>"'],
		'calculation and printf'   => ['printf %s a; echo $((x)) "<DESCRIPTION>"'],
		'printf without arguments' => ['printf; logger "<DESCRIPTION>"'],
		'document that ends in sh' => ["cat <<sh\n<DESCRIPTION>\nsh\nlogger \"<DESCRIPTION>\""],
		'code of python'           => ['python3 -c "print(1)" "<DESCRIPTION>"'],
		'module of python'         => ['python3 -m mymod "<DESCRIPTION>"'],
		'files of awk'             => ['awk -f /x.awk /y "<DESCRIPTION>"'],
		'su with a command'        => ['su -c /x.sh u; logger "<DESCRIPTION>"'],
		'data for curl'            => ['curl -dx=<DESCRIPTION> http://h/'],
]);

it('a space is put in front of a dash only where an option can stand', function (string $command, array $environment) {
		$bound = new TholdCommand(str_replace(['<A>', '<B>', '<N>'], ["\x01A\x01", "\x01B\x01", TholdCommand::NUMBER_END], $command), ["\x01A\x01" => '-x', "\x01B\x01" => '-y'], false);

		expect($bound->problem())->toBe('');
		expect($bound->environment())->toBe($environment);

})->with([
		'two tags'            => ['logger <A><B>', ['THOLD_VALUE_1= -x', 'THOLD_VALUE_2=-y']],
		'behind a number'     => ['logger -5<N><A>', ['THOLD_VALUE_1= -x']],
		'behind a test'       => ['[[ 1 -eq 1 ]]&&logger "<A>"', ['THOLD_VALUE_1=-x']],
		'behind -exec with ;' => ['find / -exec logger x \; -name "<A>"', ['THOLD_VALUE_1=-x']],
		'behind -exec with +' => ['find / -exec logger x {} + -name "<A>"', ['THOLD_VALUE_1=-x']],
]);

it('a number in front of a target is kept apart from it', function () {
		$bound = new TholdCommand('logger 5' . TholdCommand::NUMBER_END . ">FILE \"\x01A\x01\"", ["\x01A\x01" => 'a'], false);

		expect($bound->text())->toBe('logger 5 >FILE "${THOLD_VALUE_1}"');
});

/**
 * The constructs of the bash and dash manuals that can read text again, or that Thold does not follow. V stands for
 * a value: a tag, a THOLD_ variable, a copy of it or an argument of the shell.
 *
 * @return array<string, array{0: string}>
 */
function thold_test_thold_command_execution_constructs(): array {
		$forms = [
			// Parameter expansion
			'${!X}', '${!X*}', '${!X@}', '${!X[@]}', '${!X[*]}', '${!#}', '${!1}', '${!@}', '${!*}', '${!?}', '${!-}', '${!X:-a}', '${!#:-a}', '${!X:0:1}', '${!X@P}',
			'${X@P}', '${X@E}', '${X@A}', '${X@a}', '${X@K}', '${X@k}', '${@@P}', '${1@P}', '${X[@]@P}',
			'${X:Y}', '${X:Y:1}', '${X:0:Y}', '${X: -Y}', '${X:$#:Y}', '${@:Y}', '${@:1:Y}', '${*:Y}', '${X[Y]}', '${#X[Y]}', '${X[Y]:-a}', '${X[$Y]}', '${X[${!Y}]}',
			'${X:-${!Y}}', '${X:=${!#}}', '${X:+${Y@P}}', '${X#${!Y}}', '${X/a/${!Y}}', '${X:-$(eval "$Y")}', '${X:-`eval "$Y"`}', '${X:-$((Y[0]))}', '${X:-$[Y]}',
			'${(e)X}', '${(P)X}', '${=X}', '${~X}', '${^X}', '${${X}}', '${ echo a; }', '${|REPLY=a; }', '${.sh.command}', '$X[Y[0]]',
			// Calculation
			'$((${!#}))', '$((${!X}))', '$((${!X[0]}))', '$((X[0]))', '$((X[Y]))', '$((${X[0]}))', '$((${X:-a}))', '$((${X:0:1}))', '$(($(printenv X)))', '$((`printenv X`))', '$((X=Y[0]))', "$(('a'))", '$(("X"))', '$((${#X[@]}))',
			'$[${!#}]', '$[X[0]]', '$[$(printenv X)]',
			// Arrays of the shell that hold a command or its arguments
			'$BASH_ARGV', '${BASH_ARGV}', '${BASH_ARGV[0]}', '${BASH_ARGV[@]}', '${BASH_ARGC[0]}', '$BASH_COMMAND', '$BASH_EXECUTION_STRING', '${BASH_SOURCE[0]}', '${BASH_LINENO[0]}', '${BASH_ALIASES[a]}', '${BASH_CMDS[a]}', '${BASH_REMATCH[1]}', '${BASH_ARGV0}', '$FUNCNAME', '${FUNCNAME[0]}', '${DIRSTACK[0]}', '$COMP_LINE', '${COMP_WORDS[0]}', '$READLINE_LINE', '${COPROC[0]}', '$argv', '${argv[1]}', '$funcstack',
			// Quotes that shells do not end in the same place
			"\$'\\''",
		];

		$commands = [
			'function f { true; }', 'function f() { true; }', 'function f (( 1 ))', 'function f [[ a ]]', 'function f case a in a) true;; esac', 'function f if true; then true; fi', 'function f while false; do true; done', 'function f for i in a; do true; done', 'function f ( true )', "function f\n{ true; }",
			'for X do true; done', 'for X do [[ a ]]; done', 'for X do [[ X[0] -eq 1 ]]; done', 'for X do case a in a) true;; esac; done', 'for X do (( 1 )); done', 'for X do if true; then true; fi; done', 'for X do { true; }; done', 'for X do for i in a; do true; done; done',
			'select X in a; do true; done', 'coproc true', 'coproc [[ a ]]', 'coproc X { true; }', 'time coproc true', '! function f { true; }', '{ function f { true; }; }', '( function f { true; } )', 'if true; then function f { true; }; fi',
			'let 1', 'let X=1', 'builtin let 1', 'command let 1', 'alias a=true', 'compgen -W a', 'complete -W a b', 'bind a', 'enable -n a', 'hash a', 'fc -l', 'jobs -x true',
			'declare -i X', 'declare -n X=Y', 'local -i X', 'typeset -i X', 'export -n X',
			'((X[0]))', '((${!#}))', '(( $(printenv X) ))', 'for ((i = X[0]; i < 1; i++)); do true; done', 'for ((i = ${!#}; i < 1; i++)); do true; done',
			'X[Y[0]]=1', 'X[${!#}]=1', 'X[$(printenv Y)]=1', '[[ X[0] -eq 1 ]]', '[[ ${!#} -eq 1 ]]', '[[ -v X[0] ]]', '[[ -v ${!#} ]]', 'echo a [[ b', 'true @(a|b)', 'true {X}> /dev/null',
			'eval "$(printenv X)"', 'sh -c "$(printenv X)"', '{eval,"$X"}', '$(printenv X) a', '`printenv X` a', '${X[0]} a', '${!X} a', 'foreach X (a) true; end', 'repeat 1 true', 'nocorrect true', 'noglob true', 'emulate sh -c true',
			"echo 'a", 'echo "a', 'echo `a', 'echo $(a', 'echo ${a', 'echo $((1',
		];

		foreach ($forms as $form) {
			$commands[] = 'echo ' . $form;

			if (!str_contains($form, "'")) {
				$commands[] = 'echo "' . $form . '"';
				$commands[] = 'cat <<E' . "\n" . $form . "\nE";
				$commands[] = 'sh -c \'echo "' . $form . '"\' x a';
			}
		}

		return array_map(static fn (string $command): array => [$command], array_combine($commands, $commands));
}

it('what Thold does not follow in a shell is refused beside a value', function (string $command) {
		$shown = [];

		foreach (['logger "<DESCRIPTION>"', 'logger "$THOLD_NOTES"', 'X="$THOLD_NOTES"', 'set -- "$THOLD_NOTES"'] as $value) {
			if (thold_check_command($value . "\n" . $command)->problem() === '') {
				$shown[] = $value;
			}
		}

		expect($shown)->toBe([]);
		expect(thold_check_command($command)->problem())->toBe('');
		expect(thold_check_command($command . "\nlogger \"\$THOLD_ID\"")->problem())->toBe('');

})->with(thold_test_thold_command_execution_constructs());

it('a value that comes back as the output of a program stays a value', function (string $set) {
		foreach (['eval "$Y"', 'sh -c "$Y"', 'echo $((Y))', 'echo "${HOME:Y}"', 'echo "$HOME[$Y]"', '[[ Y -eq 1 ]]', '[ "$Y" -eq 1 ]', 'true >& "$Y"', 'read "$Y"', 'printf -v "$Y" x', 'print -v "$Y"', 'printf "$Y"', 'echo "$Y" | sh', 'sh <<< "$Y"', 'echo "$Y" > >(sh)', 'exit "$Y"', 'export "$Y"'] as $use) {
			expect([$use, thold_check_command($set . '; ' . $use)->problem()])->not->toBe([$use, '']);
			expect([$use, thold_check_command(substr($set, 0, (int) strrpos($set, 'Y=')) . str_replace(['"$Y"', '(Y)', ':Y', '[$Y]', '[[ Y'], ['"' . substr($set, (int) strrpos($set, 'Y=') + 2) . '"', '(' . substr($set, (int) strrpos($set, 'Y=') + 2) . ')', ':$THOLD_NOTES', '[$THOLD_NOTES]', '[[ THOLD_NOTES'], $use))->problem()])->not->toBe([$use, '']);
		}

		expect(thold_check_command($set . '; logger -- "$Y"')->problem())->toBe('');
		expect(thold_check_command($set . '; logger -- "<DESCRIPTION>"; echo $((Y))')->problem())->toBe('position');

})->with([
		'printenv'           => ['logger "$THOLD_NOTES"; Y=$(printenv THOLD_NOTES)'],
		'printenv, no name'  => ['logger "$THOLD_NOTES"; Y=$(printenv | tail -1)'],
		'env'                => ['logger "$THOLD_NOTES"; Y=$(env | tail -1)'],
		'env in backticks'   => ['logger "$THOLD_NOTES"; Y=`env`'],
		'/proc'              => ['logger "$THOLD_NOTES"; Y=$(cat /proc/self/environ)'],
		'export -p'          => ['logger "$THOLD_NOTES"; Y=$(export -p)'],
		'set'                => ['logger "$THOLD_NOTES"; Y=$(set)'],
		'file it wrote'      => ['echo "$THOLD_NOTES" > /tmp/f; Y=$(cat /tmp/f)'],
		'file in a variable' => ['echo "$THOLD_NOTES" > "$F"; Y=$(cat "$F")'],
		'file by tee'        => ['echo "$THOLD_NOTES" | tee /tmp/f; Y=$(head -1 /tmp/f)'],
]);

it('a program that reads its input as code does not get a value as its input', function (string $program) {
		foreach (['<DESCRIPTION>', '$THOLD_NOTES', '$X', '$1'] as $value) {
			foreach (['echo "@" | %', 'printf "%s\n" "@" | %', '% <<< "@"', '{ echo a; echo "@"; } | %', '(echo "@") | %', 'echo "@" | cat | %', 'echo "@" | { %; }', 'echo a | tee "x@" | %', "% <<E\n@\nE", 'for i in "@"; do echo "$i"; done | %', '% < <(echo "@")', 'echo "@" > >(%)', 'printenv THOLD_NOTES | %', 'env | %; logger "@"', '% <<< "$(printenv THOLD_NOTES)"'] as $way) {
				$command = 'set -- "$THOLD_NOTES"; X="$THOLD_NOTES"; ' . str_replace(['%s', '%', "\2", '@'], ["\2", $program, '%s', $value], $way);

				expect([$command, thold_check_command($command)->problem()])->not->toBe([$command, '']);
			}
		}

})->with(['sh', 'bash -s', 'dash', 'sh -', 'sh /dev/stdin', 'mysql db', 'psql', 'python3 -', 'python3', 'php', 'perl', 'ruby', 'node', 'ssh h', 'su u', 'sudo sh', 'env bash', 'at now', 'crontab -', 'bc', 'xargs sh -c', 'xargs -I{} sh -c "{}"', 'xargs -n 1 eval', 'xargs -I % sh -c %', 'sh -c "mysql db"', 'sh -c sh', 'awk -f -', '. /dev/stdin', 'sqlite3 a.db', 'parallel']);

it('a THOLD_ variable can stand beside what Thold follows', function (string $command) {
		expect(thold_check_command($command)->problem())->toBe('');

})->with([
		'calculation'               => ['logger "$THOLD_NOTES $((THOLD_ID * 8)) $(( $THOLD_ID + 1 ))"'],
		'counter in a file'         => ['C=$(cat /tmp/c); C=$((C + 1)); echo $C > /tmp/c; logger "$THOLD_NOTES"'],
		'calculation with the time' => ['logger "$(( $(date +%s) - 60 )) $THOLD_NOTES"'],
		'number with a base'        => ['H=$(date +%H); [ $((10#$H)) -gt 8 ] && logger "$THOLD_NOTES"'],
		'number of arguments'       => ['logger "$THOLD_NOTES" $(($# + $?))'],
		'numbered loop'             => ['for ((i = 0; i < 3; i++)); do logger "$THOLD_NOTES"; done'],
		'part of the text'          => ['logger "${THOLD_NOTES:0:50} ${THOLD_HOSTNAME%%.*} ${THOLD_NOTES//a/b} ${#THOLD_NOTES} ${THOLD_NOTES:-none} ${THOLD_NOTES^^}"'],
		'default in quotes'         => ['logger "${THOLD_NOTES:-"no notes"}"'],
		'line break'                => ["printf '%s' \"\$THOLD_NOTES\"\$'\\n'"],
		'element of an array'       => ['a=(1 "$THOLD_NOTES"); logger -- "${a[1]}" "${a[@]}"'],
		'exit code of a pipe'       => ['logger "$THOLD_NOTES" | cat; exit ${PIPESTATUS[0]}'],
		'text in brackets'          => ['logger "$THOLD_HOSTNAME [$THOLD_NOTES]"'],
		'number in brackets'        => ['logger "$THOLD_HOSTNAME[$THOLD_ID]"'],
		'case'                      => ['case "$THOLD_NOTES" in *a*) logger x;; esac'],
		'numbers for bc'            => ['X=$(echo "$THOLD_ID * 8" | bc); logger "$THOLD_NOTES $X"'],
		'document for a shell'      => ["sh <<'E'\nlogger -- \"\$THOLD_NOTES\"\nE"],
		'xargs'                     => ['echo "$THOLD_HOSTNAME" | xargs -r -n 1 /opt/x.sh'],
		'program in a variable'     => ['S=/opt/x.sh; $S "$THOLD_NOTES"; "${S}" "$THOLD_NOTES"'],
		'quotes for a value'        => ['logger "${THOLD_NOTES@Q}"'],
		'default in a calculation'  => ['C=$(cat /tmp/c); C=$((${C:-0} + 1)); echo $C > /tmp/c; logger "$THOLD_NOTES"'],
		'age of a file'             => ['N=$(( $(date +%s) - $(stat -c %Y /tmp/f) )); [ $N -gt 60 ] && logger "$THOLD_NOTES"'],
		'xargs with a place'        => ['echo "$THOLD_HOSTNAME" | xargs -I{} /opt/x.sh {}'],
		'file for a database'       => ['mysql db < /opt/x.sql; logger "$THOLD_NOTES"'],
		'date for a database'       => ['echo "insert into t values ($THOLD_ID, \'$(date)\')" | mysql db; logger "$THOLD_NOTES"'],
		'list of cron'              => ['crontab -l | grep x; logger "$THOLD_NOTES"'],
		'program found by which'    => ['$(which logger) "$THOLD_NOTES"'],
		'other variable in sh -c'   => ['sh -c "/opt/x.sh $HOME"; logger "$THOLD_NOTES"'],
		'array with names'          => ['declare -A m; m[a]=b; logger "$THOLD_NOTES"'],
		'no input at all'           => ['vtysh -c "show x"; logger "$THOLD_NOTES"'],
		'read'                      => ['echo "$THOLD_NOTES" | while IFS= read -r l; do logger -- "$l"; done'],
		'document for mail'         => ["cat <<E | sendmail -t\nSubject: \$THOLD_HOSTNAME\n\n\$THOLD_NOTES\nE"],
]);

it('the log shows how to write the format of printf', function () {
		expect(thold_command_problem_text('format'))->toContain('Write %s there,');
});

it('a value cannot stand in the format of printf', function (string $command, string $problem = 'format') {
		expect(thold_check_command($command)->problem())->toBe($problem);

})->with([
		'at the start'             => ['printf "<DESCRIPTION>"'],
		'behind text'              => ['printf "Device <DESCRIPTION> is down\n"'],
		'in single quotes'         => ["printf 'Device <DESCRIPTION>'"],
		'behind --'                => ['printf -- "Device <DESCRIPTION>"'],
		'behind the name'          => ['printf -v m "Device $THOLD_NOTES"'],
		'behind the name and --'   => ['printf -vm -- "Device $THOLD_NOTES"'],
		'THOLD_ variable'          => ['printf "Device $THOLD_NOTES"'],
		'variable'                 => ['X="a <DESCRIPTION>"; printf "Device $X"'],
		'behind a name, with tags' => ['printf -v m -- "Device <DESCRIPTION>"', 'stored'],
]);

it('a value in the arguments of printf arrives unchanged', function (string $command, string $expected) {
		expect(thold_test_thold_command_execution_run($command, ['description' => '100%n %d \n']))->toBe($expected);

})->with([
		'behind the format'      => ['printf "Device %s is down" <DESCRIPTION> > FILE', 'Device 100%n %d \n is down'],
		'behind --'              => ['printf -- "%s" "<DESCRIPTION>" > FILE', '100%n %d \n'],
		'with an escaped sign'   => ['printf "%d%% %s" 5 "<DESCRIPTION>" > FILE', '5% 100%n %d \n'],
]);

it('curl does not read a value as the name of a file', function (string $command, string $problem = 'option') {
		expect(thold_check_command($command)->problem())->toBe($problem);

})->with([
		'encoded data without ='     => ['curl --data-urlencode "Device <DESCRIPTION> is down" https://example.com/'],
		'encoded data, = behind it'  => ['curl --data-urlencode "a<DESCRIPTION>=b" https://example.com/'],
		'query without ='            => ['curl --url-query "a <DESCRIPTION>" https://example.com/'],
		'cookie without ='           => ['curl -b "sid<DESCRIPTION>" https://example.com/'],
		'cookie file'                => ['curl -b "@a=<DESCRIPTION>" https://example.com/'],
		'joined cookie'              => ['curl -sb"sid<DESCRIPTION>" https://example.com/'],
		'data file'                  => ['curl -d "@/tmp/<DESCRIPTION>" https://example.com/'],
		'binary data'                => ['curl --data-binary "<DESCRIPTION>" https://example.com/'],
		'JSON'                       => ['curl --json "<DESCRIPTION>" https://example.com/'],
		'header'                     => ['curl -H "<DESCRIPTION>" https://example.com/'],
		'header file'                => ['curl -H "@/tmp/<DESCRIPTION>" https://example.com/'],
		'format of the output'       => ['curl -w "x <DESCRIPTION>" https://example.com/'],
		'output'                     => ['curl -o "/tmp/<DESCRIPTION>" https://example.com/'],
		'joined output'              => ['curl -so"/tmp/<DESCRIPTION>" https://example.com/'],
		'upload'                     => ['curl -T "/tmp/<DESCRIPTION>" https://example.com/'],
		'certificate'                => ['curl --cacert "/tmp/<DESCRIPTION>" https://example.com/'],
		'option that is not known'   => ['curl --new-option "a<DESCRIPTION>" https://example.com/'],
		'THOLD_ variable'            => ['curl --data-urlencode "a $THOLD_NOTES" https://example.com/'],
		'long option with ='         => ['curl --data="a=<DESCRIPTION>" https://example.com/'],
		'letter without a value'     => ['curl "-s<DESCRIPTION>" https://example.com/'],
		'address'                    => ['curl --url "<DESCRIPTION>"'],
		'settings'                   => ['curl -K "/tmp/<DESCRIPTION>"', 'code'],
		'settings from the input'    => ['echo "url=<DESCRIPTION>" | curl -K -', 'code'],
		'copy in the address'        => ['X=<DESCRIPTION>; curl "https://example.com/$X"', 'brackets'],
		'variable in the address'    => ['curl -- "https://example.com/?t=$THOLD_NOTES"', 'brackets'],
		'output in the address'      => ['curl "https://example.com/$(echo <DESCRIPTION>)"', 'brackets'],
]);

it('curl can take a value as text', function (string $command) {
		expect(thold_check_command($command)->problem())->toBe('');

})->with([
		'encoded data'       => ['curl -s --data-urlencode "text=Device <DESCRIPTION>" https://example.com/'],
		'encoded query'      => ['curl --url-query "text=<DESCRIPTION>" https://example.com/'],
		'cookie'             => ['curl -b "sid=<DESCRIPTION>" https://example.com/'],
		'header'             => ['curl -sH "X-Title: <DESCRIPTION>" -XPOST -d"text=<DESCRIPTION>" https://example.com/'],
		'JSON'               => ["curl -fsS --json '{\"text\":\"<DESCRIPTION>\"}' https://example.com/"],
		'user and agent'     => ['curl -u "<HOSTNAME>:x" -A "<DESCRIPTION>" -m 5 https://example.com/'],
		'proxy, then text'   => ['curl --proxy h:80 --compressed "https://example.com/?h=<HOSTNAME>"'],
		'host'               => ['curl --max-time 5 -o /dev/null "http://<HOSTNAME>/"'],
		'mail'               => ['curl --mail-from a@b --mail-rcpt c@d -T - "smtp://example.com/<HOSTNAME>"'],
		'variable of sender' => ['curl "https://$SERVER/?h=<HOSTNAME>"'],
		'without lists'      => ['X=<DESCRIPTION>; curl -sg "https://example.com/$X" --url "https://example.com/$THOLD_NOTES"'],
		'long form of it'    => ['curl --globoff "https://example.com/$THOLD_NOTES"'],
]);

it('a value in an address for curl keeps its brackets out of the lists of curl', function (string $command, array $expected) {
		$bound = new TholdCommand(str_replace(['<A>', '<B>'], ["\x01A\x01", "\x01B\x01"], $command), ["\x01A\x01" => 'x [1-9] {a,b}/ü%', "\x01B\x01" => '']);

		expect($bound->problem())->toBe('');
		expect($bound->environment())->toBe($expected);

})->with([
		'address'       => ['curl "https://example.com/<A>"', ['THOLD_VALUE_1=x%20%5B1-9%5D%20%7Ba,b%7D/%C3%BC%']],
		'with -g'       => ['curl -g "https://example.com/<A>"', ['THOLD_VALUE_1=x [1-9] {a,b}/ü%']],
		'and as data'   => ['curl -d "t=<A>" "https://example.com/<B><A>" -A "<A>"', ['THOLD_VALUE_1=x [1-9] {a,b}/ü%', 'THOLD_VALUE_2=x%20%5B1-9%5D%20%7Ba,b%7D/%C3%BC%', 'THOLD_VALUE_3=x [1-9] {a,b}/ü%']],
		'other program' => ['wget "https://example.com/<A>"', ['THOLD_VALUE_1=x [1-9] {a,b}/ü%']],
]);

it('more programs that read code are known', function (string $command, string $problem = 'code') {
		expect(thold_check_command($command)->problem())->toBe($problem);

})->with([
		'variables of ansible'     => ['ansible-playbook site.yml -e "target=<DESCRIPTION>"'],
		'smbclient'                => ['smbclient //h/s -c "put /tmp/x <DESCRIPTION>"'],
		'input of smbclient'       => ['echo <DESCRIPTION> | smbclient //h/s'],
		'filter of jq'             => ['jq -n "{text: \"<DESCRIPTION>\"}"'],
		'filter behind --arg'      => ['jq -n --arg t x "<DESCRIPTION>"'],
		'joined options of jq'     => ['jq -nr ".<DESCRIPTION>"'],
		'name for jq'              => ['jq -n --arg "<DESCRIPTION>" x "$t"'],
		'isql'                     => ['echo "insert <DESCRIPTION>" | isql DSN'],
		'clickhouse-client'        => ['clickhouse-client -q "insert <DESCRIPTION>"'],
		'input of clickhouse'      => ['echo "insert <DESCRIPTION>" | clickhouse-client'],
		'nsupdate'                 => ['echo "<DESCRIPTION>" | nsupdate'],
		'rrdtool'                  => ['echo "x <DESCRIPTION>" | rrdtool -'],
		'luajit'                   => ['luajit -e "print(\'<DESCRIPTION>\')"'],
		'octave'                   => ['octave --eval "<DESCRIPTION>"'],
		'influx'                   => ['influx -execute "x <DESCRIPTION>"'],
		'winexe'                   => ['winexe //h "cmd /c x <DESCRIPTION>"'],
		'pkexec'                   => ['pkexec <DESCRIPTION>', 'program'],
		'gosu'                     => ['gosu u <DESCRIPTION>', 'program'],
		'commands of mail'         => ['echo "<DESCRIPTION>" | mail -~ -s x a@b'],
]);

it('jq can take a value as an argument', function (string $command) {
		expect(thold_check_command($command)->problem())->toBe('');

})->with([
		'argument'     => ["jq -n --arg t \"<DESCRIPTION>\" '{text:\$t}'"],
		'two of them'  => ["jq -cn --arg t \"<DESCRIPTION>\" --arg h '<HOSTNAME>' '{text:\$t,host:\$h}' | curl -d @- https://example.com/"],
		'message'      => ['echo "<DESCRIPTION>" | smbclient -M PC'],
		'plain jq'     => ["echo \"<DESCRIPTION>\" | jq -R '{text:.}'"],
		'list of text' => ["jq -n '\$ARGS' --args \"<DESCRIPTION>\""],
]);

it('a value behind a number stays a value', function () {
		expect(thold_check_command('N=$((1))"<DESCRIPTION>"$((1)); echo $((N))')->problem())->toBe('position');
		expect(thold_check_command('N=$((1))$((1)); logger <DESCRIPTION> $((N))')->problem())->toBe('');
});

it('a THOLD_ variable cannot name the program', function (string $command) {
		expect(thold_check_command($command)->problem())->toBe('program');

})->with([
		'whole name' => ['"$THOLD_NOTES" x'],
		'directory'  => ['/opt/$THOLD_HOSTNAME x'],
		'behind if'  => ['if "/opt/$THOLD_HOSTNAME"; then true; fi'],
]);

it('the log names once what has a command that will not run', function () {
		$row = ['trigger_cmd_high' => '', 'trigger_cmd_low' => '', 'trigger_cmd_norm' => ''];

		CactiStubs::willReturnFor('db_fetch_assoc', 'FROM thold_data', [
			['id' => 3, 'trigger_cmd_high' => 'sh -c "x <DESCRIPTION>"'] + $row,
			['id' => 4, 'trigger_cmd_low' => 'logger <DESCRIPTION>', 'trigger_cmd_norm' => 'eval "$THOLD_NOTES"'] + $row,
			['id' => 5, 'trigger_cmd_high' => 'logger "<DESCRIPTION>"'] + $row,
			['id' => 6, 'trigger_cmd_high' => 'logger secret-word > "/tmp/<DESCRIPTION>"'] + $row
		]);
		CactiStubs::willReturnFor('db_fetch_assoc', 'FROM thold_template', [
			['id' => 2, 'trigger_cmd_high' => 'sh -c "x <DESCRIPTION>"', 'trigger_cmd_low' => 'eval <NOTES>'] + $row
		]);

		thold_report_refused_commands();

		expect(CactiStubs::$log)->toBe([
			'WARNING: A trigger command of the Thresholds TH[3, 4] will not be run: ' . thold_command_problem_text('code'),
			'WARNING: A trigger command of the Thresholds TH[6] will not be run: ' . thold_command_problem_text('position'),
			'WARNING: A trigger command of the Threshold Templates TT[2] will not be run: ' . thold_command_problem_text('code'),
		]);
		expect(read_config_option('thold_commands_checked'))->toBe('on');

		thold_report_refused_commands();

		expect(CactiStubs::$log)->toHaveCount(3);
		expect(CactiStubs::callsTo('db_fetch_assoc'))->toHaveCount(2);
});

it('the commands are checked again when they could not be read', function () {
		CactiStubs::willReturnFor('db_fetch_assoc', 'FROM thold_data', false);

		thold_report_refused_commands();

		expect(CactiStubs::$log)->toBe([]);
		expect((string) read_config_option('thold_commands_checked'))->toBe('');
});

it('a long list of thresholds is split over lines', function () {
		$rows = array_map(static fn (int $id): array => ['id' => $id, 'trigger_cmd_high' => 'eval <NOTES>', 'trigger_cmd_low' => '', 'trigger_cmd_norm' => ''], range(1, 250));

		CactiStubs::willReturnFor('db_fetch_assoc', 'FROM thold_data', $rows);

		thold_report_refused_commands();

		expect(CactiStubs::$log)->toHaveCount(3);
		expect(CactiStubs::$log[2])->toContain('TH[201, 202,');
});

it('the poller reports refused commands before it checks thresholds', function () {
		$source = (string) file_get_contents(dirname(__DIR__, 2) . '/poller_thold.php');
		$report = strpos($source, 'thold_report_refused_commands();');

		expect($report)->toBeInt();
		expect($report)->toBeLessThan((int) strpos($source, 'thold_check_all_thresholds();'));
		expect($report)->toBeGreaterThan((int) strpos($source, 'thold_upgrade_blocked_by_legacy($installed)'));
});

it('a command with only a number keeps its backticks', function () {
		expect(thold_test_thold_command_execution_run('printf "%s %s" `printf a` <CURRENTVALUE> > FILE'))->toBe('a 95');
});

it('on Windows the text goes into double quotes with only safe characters', function (string $command, string $value, string $expected) {
		$bound = new TholdCommand(str_replace('<X>', "\x01X\x01", $command), ["\x01X\x01" => $value], true);

		expect($bound->problem())->toBe('');
		expect($bound->text())->toBe($expected);
		expect($bound->environment())->toBe([]);

})->with([
		'argument'            => ['C:\a\b.exe <X> z', 'a & "b" | %PATH% > c', 'C:\a\b.exe "a _ _b_ _ _PATH_ _ c" z'],
		'double quotes'       => ['"C:\Program Files\b.exe" "Port <X> down"', 'a" & b%', '"C:\Program Files\b.exe" "Port a_ _ b_ down"'],
		'single quotes'       => ["b.exe 'Port <X>'", 'a & b', "b.exe 'Port \"a _ b\"'"],
		'backslash at end'    => ['b.exe <X> "<X>" "<X> c"', 'a\\', 'b.exe "a_" "a_" "a_ c"'],
		'empty'               => ['b.exe <X> "<X>"', '', 'b.exe  ""'],
		'usual text'          => ['b.exe "<X>"', 'user@host-1.example:80/a_b #2, +5', 'b.exe "user@host-1.example:80/a_b #2, +5"'],
		'letters'             => ['b.exe "<X>"', "B\u{FC}ro \u{6771}\u{4EAC}", "b.exe \"B\u{FC}ro \u{6771}\u{4EAC}\""],
		'other signs'         => ['b.exe "<X>"', "a\u{FF02}b\u{2BA}c\u{A5}", 'b.exe "a_b_c_"'],
		'not UTF-8'           => ['b.exe "<X>"', "a\xFFb", 'b.exe "a_b"'],
		'empty quotes'        => ['b.exe "" "<X>"', 'a', 'b.exe "" "a"'],
		'two backslashes'     => ['b.exe "C:\d\\\\" <X>', 'a b', 'b.exe "C:\d\\\\" "a b"'],
		'second command'      => ['a.exe & b.exe <X>', "a\r\nb", 'a.exe & b.exe "ab"'],
		'script of php'       => ['"C:\php\php.exe" C:\s.php <X>', 'a & b', '"C:\php\php.exe" C:\s.php "a _ b"'],
		'script of a shell'   => ['powershell -File s.ps1 "<X>"', 'a & b', 'powershell -File s.ps1 "a _ b"'],
]);

it('on Windows a command that cannot pass the text is refused', function (string $command, string $problem) {
		$GLOBALS['config']['cacti_server_os'] = 'win32';

		try {
			expect(thold_check_command($command)->problem())->toBe($problem);
			expect(thold_check_command('b.exe <DESCRIPTION>')->isPlain())->toBeFalse();
		} finally {
			$GLOBALS['config']['cacti_server_os'] = 'unix';
		}

})->with([
		'program'        => ['<DESCRIPTION> a', 'program'],
		'second program' => ['a.exe b && <DESCRIPTION>', 'program'],
		'cmd'            => ['C:\Windows\cmd.exe /c "echo <DESCRIPTION>"', 'code'],
		'powershell'     => ['"C:\x y\PowerShell.exe" -Command "<DESCRIPTION>"', 'code'],
		'behind if'      => ['if 1==1 powershell -Command "<DESCRIPTION>"', 'code'],
		'input'          => ['echo <DESCRIPTION> | powershell -Command -', 'code'],
		'input of php'   => ['echo <DESCRIPTION> | php', 'code'],
		'cmd with /c'    => ['cmd.exe/c "echo <DESCRIPTION>"', 'code'],
		'call'           => ['@call x.bat "<DESCRIPTION>"', 'code'],
		'behind ^'       => ['b.exe ^<DESCRIPTION>', 'position'],
		'escaped quotes'        => ['b.exe "a \\"<DESCRIPTION>\\" b"', 'quotes'],
		'quotes in JSON'        => ['b.exe -d "{\\"text\\":\\"<DESCRIPTION>\\"}"', 'quotes'],
		'directory in quotes'   => ['b.exe "C:\d\\" <DESCRIPTION>', 'quotes'],
		'quote behind ^'        => ['b.exe ^"<DESCRIPTION>', 'quotes'],
		'two quotes'            => ['b.exe "a""<DESCRIPTION>"', 'quotes'],
		'joined to quotes'      => ['b.exe "a"<DESCRIPTION>', 'quotes'],
		'in front of quotes'    => ['b.exe <DESCRIPTION>"a"', 'quotes'],
		'two tags'              => ['b.exe <DESCRIPTION><HOSTNAME>', 'quotes'],
		'behind a backslash'    => ['b.exe C:\\<DESCRIPTION>', 'quotes'],
		'backslash behind ^'    => ['b.exe ^\\<DESCRIPTION>', 'quotes'],
		'open quote'            => ['b.exe "<DESCRIPTION>', 'quotes'],
		'variable'       => ['b.exe "%THOLD_DESCRIPTION%"', 'variable'],
		'database'       => ['C:\db\MySQL.exe -e "<DESCRIPTION>"', 'code'],
		'input of psql'  => ['echo <DESCRIPTION> | psql.exe', 'code'],
		'sqlite'         => ['sqlite3.exe a.db "<DESCRIPTION>"', 'code'],
		'plink'          => ['plink.exe h "<DESCRIPTION>"', 'code'],
		'awk'            => ['gawk.exe "<DESCRIPTION>" f', 'code'],
		'git'            => ['git.exe -c a.b=<DESCRIPTION> log', 'code'],
		'container'      => ['docker.exe exec box perl -e "<DESCRIPTION>"', 'code'],
		'with a version' => ['lua54.exe -e "<DESCRIPTION>"', 'code'],
		'.cmd'           => ['Node.CMD -e "<DESCRIPTION>"', 'code'],
		'.bat'           => ['perl.bat -e "<DESCRIPTION>"', 'code'],
		'wrapper'        => ['env.exe perl.exe -e "<DESCRIPTION>"', 'code'],
		'py'             => ['py -c "<DESCRIPTION>"', 'code'],
		'if not'         => ['if not exist a.txt tclsh.exe "<DESCRIPTION>"', 'code'],
		'option'         => ['curl.exe "<DESCRIPTION>"', 'option'],
		'file behind the name'        => ['b.exe<<DESCRIPTION>', 'program'],
		'file behind the second name' => ['a.exe & b.exe<<DESCRIPTION>', 'program'],
		'quotes behind ^'             => ['b.exe ^"<DESCRIPTION>"', 'quotes'],
		'redirection'    => ['>>c:\x.log perl -e "<DESCRIPTION>"', 'code'],
		'quoted |'       => ['b.exe "a | b" & perl -e "<DESCRIPTION>"', 'code'],
]);

it('every program that reads code is known on Windows as well', function () {
		$policy = new ReflectionClass(TholdCommandPolicy::class);
		$names  = array_merge($policy->getConstant('CODE_COMMANDS'), array_keys($policy->getConstant('DATABASES')));

		foreach ($names as $name) {
			$bound = new TholdCommand('C:\\x\\' . strtoupper($name) . ".EXE -e \"\x01X\x01\"", ["\x01X\x01" => null], true);

			expect($bound->problem())->toBe('code', $name);
		}
});

it('every program in the lists is found by its name', function () {
		$policy = new ReflectionClass(TholdCommandPolicy::class);

		foreach (array_merge($policy->getConstant('CODE_COMMANDS'), array_keys($policy->getConstant('DATABASES'))) as $name) {
			expect(thold_check_command('/usr/bin/' . $name . ' -e "<DESCRIPTION>"')->problem())->toBe('code', $name);
		}

		foreach ($policy->getConstant('WRAPPERS') as $name => $known) {
			$command = $name . str_repeat(' 1', $known['skip'] ?? 0) . ($name === 'runuser' ? ' -u nobody' : '');

			expect(thold_check_command($command . ' <DESCRIPTION>')->problem())->toBe('program', $name);
			expect(thold_check_command($command . ' printf %s <DESCRIPTION>')->problem())->toBe('', $name);
		}

		foreach (array_keys($policy->getConstant('COMMAND_OPTIONS')) as $name) {
			expect(thold_check_command($name . ' <DESCRIPTION>')->problem())->toBe('option', $name);
		}
});
