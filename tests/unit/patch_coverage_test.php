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
 * tests/bin/patch-coverage.php maps each file of a Clover report to the tracked
 * file it ends with. A plugin has both notify_queue.php and
 * includes/notify_queue.php, so the report path of one must not be claimed by
 * the other.
 *
 * Each test builds a throw-away repository with a base and a change commit,
 * and runs the script against a hand-written Clover report.
 */

uses(TestCase::class);

function patch_coverage_removeTree($path) : void {
	if (is_dir($path) && !is_link($path)) {
		foreach (scandir($path) ?: [] as $entry) {
			if ($entry !== '.' && $entry !== '..') {
				patch_coverage_removeTree($path . '/' . $entry);
			}
		}

		rmdir($path);
	} elseif (file_exists($path)) {
		unlink($path);
	}
}

function patch_coverage_git(string $repo, array $arguments) : string {
	$command = 'git -C ' . escapeshellarg($repo)
		. ' -c user.name=Tester -c user.email=tester@example.invalid -c commit.gpgsign=false -c core.hooksPath=/dev/null '
		. implode(' ', array_map('escapeshellarg', $arguments)) . ' 2>&1';

	exec($command, $output, $status);

	expect($status)->toBe(0, $command . "\n" . implode("\n", $output));

	return implode("\n", $output);
}

function patch_coverage_commitBaseAndChange(string $repo, array $files, array $untouched = []) : void {
	patch_coverage_git($repo, ['init', '-q', '-b', 'main']);

	foreach (array_merge($files, $untouched) as $file) {
		if (!is_dir(dirname($repo . '/' . $file))) {
			mkdir(dirname($repo . '/' . $file), 0700, true);
		}

		file_put_contents($repo . '/' . $file, "<?php\n\$a = 1;\n\$b = 1;\n");
	}

	patch_coverage_git($repo, array_merge(['add', '--'], $files, $untouched));
	patch_coverage_git($repo, ['commit', '-q', '-m', 'base']);
	patch_coverage_git($repo, ['branch', 'base']);

	foreach ($files as $file) {
		file_put_contents($repo . '/' . $file, "<?php\n\$a = 2;\n\$b = 1;\n");
	}

	patch_coverage_git($repo, array_merge(['add', '--'], $files));
	patch_coverage_git($repo, ['commit', '-q', '-m', 'change']);
}

function patch_coverage_writeClover(string $repo, array $files) : string {
	$xml = '<?xml version="1.0"?><coverage><project>';

	foreach ($files as $path => $count) {
		$xml .= '<file name="' . $path . '"><line num="2" type="stmt" count="' . $count . '"/></file>';
	}

	$xml .= '</project></coverage>';

	file_put_contents($repo . '/clover.xml', $xml);

	return $repo . '/clover.xml';
}

function patch_coverage_runScript(string $repo, $clover, $minimum = '100') : array {
	$command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/bin/patch-coverage.php')
		. ' ' . escapeshellarg($clover) . ' base ' . escapeshellarg($minimum);

	$process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $repo);

	expect($process)->toBeResource();

	$output = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);

	fclose($pipes[1]);
	fclose($pipes[2]);

	return [proc_close($process), $output];
}

function patch_coverage_sameNamedFilesProvider() : array {
	return [
		'longer path sorts first'  => ['notify_queue.php', 'includes/notify_queue.php'],
		'shorter path sorts first' => ['notify_lists.php', 'vendor/notify_lists.php'],
	];
}

beforeEach(function (): void {
	$this->repo = sys_get_temp_dir() . '/thold-patch-coverage-' . bin2hex(random_bytes(6));

	mkdir($this->repo, 0700, true);
});

afterEach(function (): void {
	patch_coverage_removeTree($this->repo);

});

test('report for the nested file is not attributed to the top level file', function ($top, $nested): void {
	patch_coverage_commitBaseAndChange($this->repo, [$top, $nested]);

	[$status, $output] = patch_coverage_runScript($this->repo, patch_coverage_writeClover($this->repo, ['/srv/plugins/thold/' . $nested => 0]));

	expect($status)->toBe(1, $output);
	expect($output)->toContain('Patch coverage: 0.00% (0/1 lines)');
	expect($output)->toContain($nested . ':2');
	expect($output)->not->toContain("\n  " . $top . ':2');
	expect($output)->toContain("absent from Clover:\n  " . $top . "\n");
})->with(patch_coverage_sameNamedFilesProvider());

test('report for an unchanged nested file does not count for the changed top level file', function (): void {
	patch_coverage_commitBaseAndChange($this->repo, ['notify_queue.php'], ['includes/notify_queue.php']);

	[$status, $output] = patch_coverage_runScript($this->repo, patch_coverage_writeClover($this->repo, ['/srv/plugins/thold/includes/notify_queue.php' => 0]));

	expect($status)->toBe(0, $output);
	expect($output)->toContain('no measured lines changed');
	expect($output)->toContain('NOTICE: patch coverage was not measured: all 1 changed line(s) are in allowlisted files');
	expect($output)->toContain("absent from Clover:\n  notify_queue.php\n");
});

test('the workflow list decides which unmeasured files pass', function (): void {
	$workflow = $this->repo . '-workflow.yml';

	file_put_contents($workflow, "jobs:\n  test:\n    with:\n      coverage_unmeasured: |\n        listed.php\n\n        last.php\n      plugin_checks: |\n        after.php\n");

	patch_coverage_commitBaseAndChange($this->repo, ['listed.php', 'last.php', 'after.php', 'unlisted.php']);

	putenv('PATCH_COVERAGE_WORKFLOW=' . $workflow);

	try {
		[$status, $output] = patch_coverage_runScript($this->repo, patch_coverage_writeClover($this->repo, []));
	} finally {
		putenv('PATCH_COVERAGE_WORKFLOW');
		unlink($workflow);
	}

	expect($status)->toBe(1, $output);
	expect(substr($output, (int) strpos($output, 'not measured or allowlisted:')))->toBe("not measured or allowlisted:\n  after.php\n  unlisted.php\n");
});

test('apatch with no changed statement says nothing was measured', function (): void {
	patch_coverage_commitBaseAndChange($this->repo, ['includes/changed.php']);

	file_put_contents($this->repo . '/clover.xml', '<?xml version="1.0"?><coverage><project><file name="includes/changed.php">'
		. '<line num="3" type="stmt" count="1"/></file></project></coverage>');

	[$status, $output] = patch_coverage_runScript($this->repo, $this->repo . '/clover.xml');

	expect($status)->toBe(0, $output);
	expect($output)->toContain('NOTICE: patch coverage was not measured: the patch changes no executable PHP statement.');
});

test('areport path equal to the tracked path is measured', function (): void {
	patch_coverage_commitBaseAndChange($this->repo, ['includes/notify_queue.php']);

	[$status, $output] = patch_coverage_runScript($this->repo, patch_coverage_writeClover($this->repo, ['includes/notify_queue.php' => 3]));

	expect($status)->toBe(0, $output);
	expect($output)->toContain('Patch coverage: 100.00% (1/1 lines)');
});

test('areport path that merely ends with the file name is not the file', function (): void {
	patch_coverage_commitBaseAndChange($this->repo, ['notify_queue.php']);

	[$status, $output] = patch_coverage_runScript($this->repo, patch_coverage_writeClover($this->repo, ['/srv/plugins/thold/old_notify_queue.php' => 0]));

	expect($status)->toBe(0, $output);
	expect($output)->toContain('no measured lines changed');
	expect($output)->toContain("absent from Clover:\n  notify_queue.php\n");
});

test('afile the branch did not change is ignored', function (): void {
	patch_coverage_commitBaseAndChange($this->repo, ['includes/changed.php'], ['includes/untouched.php']);

	[$status, $output] = patch_coverage_runScript($this->repo, patch_coverage_writeClover($this->repo, [
		'/srv/plugins/thold/includes/untouched.php' => 0,
		'/srv/plugins/thold/includes/changed.php'   => 1,
	]));

	expect($status)->toBe(0, $output);
	expect($output)->toContain('Patch coverage: 100.00% (1/1 lines)');
});

test('aline whose only change is indentation is not counted', function (): void {
	patch_coverage_git($this->repo, ['init', '-q', '-b', 'main']);
	file_put_contents($this->repo . '/a.php', "<?php\nif (true) {\n\t\$a = 1;\n\t\$b = 1;\n}\n");
	patch_coverage_git($this->repo, ['add', '--', 'a.php']);
	patch_coverage_git($this->repo, ['commit', '-q', '-m', 'base']);
	patch_coverage_git($this->repo, ['branch', 'base']);
	file_put_contents($this->repo . '/a.php', "<?php\nif (true) {\n\t\t\$a = 1;\n\t\t\$b = 2;\n}\n");
	patch_coverage_git($this->repo, ['add', '--', 'a.php']);
	patch_coverage_git($this->repo, ['commit', '-q', '-m', 'change']);

	file_put_contents($this->repo . '/clover.xml', '<?xml version="1.0"?><coverage><project><file name="a.php">'
		. '<line num="3" type="stmt" count="0"/><line num="4" type="stmt" count="1"/></file></project></coverage>');

	[$status, $output] = patch_coverage_runScript($this->repo, $this->repo . '/clover.xml');

	expect($status)->toBe(0, $output);
	expect($output)->toContain('Patch coverage: 100.00% (1/1 lines)');
});
