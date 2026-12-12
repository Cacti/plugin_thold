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
final class PatchCoverageTest extends TestCase {
	/**
	 * @var string
	 */
	private $repo = '';

	/**
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->repo = sys_get_temp_dir() . '/thold-patch-coverage-' . bin2hex(random_bytes(6));

		mkdir($this->repo, 0700, true);
	}

	/**
	 * @return void
	 */
	protected function tearDown(): void {
		$this->removeTree($this->repo);

		parent::tearDown();
	}

	/**
	 * @param string $path
	 *
	 * @return void
	 */
	private function removeTree($path): void {
		if (is_dir($path) && !is_link($path)) {
			foreach (scandir($path) ?: [] as $entry) {
				if ($entry !== '.' && $entry !== '..') {
					$this->removeTree($path . '/' . $entry);
				}
			}

			rmdir($path);
		} elseif (file_exists($path)) {
			unlink($path);
		}
	}

	/**
	 * @param array<int, string> $arguments
	 *
	 * @return string The combined output.
	 */
	private function git(array $arguments): string {
		$command = 'git -C ' . escapeshellarg($this->repo)
			. ' -c user.name=Tester -c user.email=tester@example.invalid -c commit.gpgsign=false -c core.hooksPath=/dev/null '
			. implode(' ', array_map('escapeshellarg', $arguments)) . ' 2>&1';

		exec($command, $output, $status);

		$this->assertSame(0, $status, $command . "\n" . implode("\n", $output));

		return implode("\n", $output);
	}

	/**
	 * Commit every given file with two statements, then change the first
	 * statement of each one.
	 *
	 * @param array<int, string> $files
	 * @param array<int, string> $untouched Files committed with the base and never changed.
	 *
	 * @return void
	 */
	private function commitBaseAndChange(array $files, array $untouched = []): void {
		$this->git(['init', '-q', '-b', 'main']);

		foreach (array_merge($files, $untouched) as $file) {
			if (!is_dir(dirname($this->repo . '/' . $file))) {
				mkdir(dirname($this->repo . '/' . $file), 0700, true);
			}

			file_put_contents($this->repo . '/' . $file, "<?php\n\$a = 1;\n\$b = 1;\n");
		}

		$this->git(array_merge(['add', '--'], $files, $untouched));
		$this->git(['commit', '-q', '-m', 'base']);
		$this->git(['branch', 'base']);

		foreach ($files as $file) {
			file_put_contents($this->repo . '/' . $file, "<?php\n\$a = 2;\n\$b = 1;\n");
		}

		$this->git(array_merge(['add', '--'], $files));
		$this->git(['commit', '-q', '-m', 'change']);
	}

	/**
	 * @param array<string, int> $files Report path => hit count of statement line 2.
	 *
	 * @return string The report path.
	 */
	private function writeClover(array $files): string {
		$xml = '<?xml version="1.0"?><coverage><project>';

		foreach ($files as $path => $count) {
			$xml .= '<file name="' . $path . '"><line num="2" type="stmt" count="' . $count . '"/></file>';
		}

		$xml .= '</project></coverage>';

		file_put_contents($this->repo . '/clover.xml', $xml);

		return $this->repo . '/clover.xml';
	}

	/**
	 * @param string $clover
	 * @param string $minimum
	 *
	 * @return array{0: int, 1: string}
	 */
	private function runScript($clover, $minimum = '100'): array {
		$command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/bin/patch-coverage.php')
			. ' ' . escapeshellarg($clover) . ' base ' . escapeshellarg($minimum);

		$process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->repo);

		$this->assertIsResource($process);

		$output = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);

		fclose($pipes[1]);
		fclose($pipes[2]);

		return [proc_close($process), $output];
	}

	/**
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function sameNamedFilesProvider(): array {
		return [
			'longer path sorts first'  => ['notify_queue.php', 'includes/notify_queue.php'],
			'shorter path sorts first' => ['notify_lists.php', 'vendor/notify_lists.php'],
		];
	}

	/**
	 * @dataProvider sameNamedFilesProvider
	 *
	 * @param string $top
	 * @param string $nested
	 *
	 * @return void
	 */
	public function testReportForTheNestedFileIsNotAttributedToTheTopLevelFile($top, $nested): void {
		$this->commitBaseAndChange([$top, $nested]);

		[$status, $output] = $this->runScript($this->writeClover(['/srv/plugins/thold/' . $nested => 0]));

		$this->assertSame(1, $status, $output);
		$this->assertStringContainsString('Patch coverage: 0.00% (0/1 lines)', $output);
		$this->assertStringContainsString($nested . ':2', $output);
		$this->assertStringNotContainsString("\n  " . $top . ':2', $output);
		$this->assertStringContainsString("absent from Clover:\n  " . $top . "\n", $output);
	}

	/**
	 * @return void
	 */
	public function testReportForAnUnchangedNestedFileDoesNotCountForTheChangedTopLevelFile(): void {
		$this->commitBaseAndChange(['notify_queue.php'], ['includes/notify_queue.php']);

		[$status, $output] = $this->runScript($this->writeClover(['/srv/plugins/thold/includes/notify_queue.php' => 0]));

		$this->assertSame(0, $status, $output);
		$this->assertStringContainsString('no measured lines changed', $output);
		$this->assertStringContainsString('NOTICE: patch coverage was not measured: all 1 changed line(s) are in allowlisted files', $output);
		$this->assertStringContainsString("absent from Clover:\n  notify_queue.php\n", $output);
	}

	/**
	 * The allowlist is the coverage_unmeasured block of the workflow, read to
	 * its last entry and no further: a changed file it lists passes unmeasured,
	 * one it does not list fails, as does a later key's value.
	 *
	 * @return void
	 */
	public function testTheWorkflowListDecidesWhichUnmeasuredFilesPass(): void {
		$workflow = $this->repo . '-workflow.yml';

		file_put_contents($workflow, "jobs:\n  test:\n    with:\n      coverage_unmeasured: |\n        listed.php\n\n        last.php\n      plugin_checks: |\n        after.php\n");

		$this->commitBaseAndChange(['listed.php', 'last.php', 'after.php', 'unlisted.php']);

		putenv('PATCH_COVERAGE_WORKFLOW=' . $workflow);

		try {
			[$status, $output] = $this->runScript($this->writeClover([]));
		} finally {
			putenv('PATCH_COVERAGE_WORKFLOW');
			unlink($workflow);
		}

		$this->assertSame(1, $status, $output);
		$this->assertSame("not measured or allowlisted:\n  after.php\n  unlisted.php\n", substr($output, (int) strpos($output, 'not measured or allowlisted:')));
	}

	/**
	 * A patch whose changed lines hold no statement passes, but says that
	 * nothing was measured (#980).
	 *
	 * @return void
	 */
	public function testAPatchWithNoChangedStatementSaysNothingWasMeasured(): void {
		$this->commitBaseAndChange(['includes/changed.php']);

		file_put_contents($this->repo . '/clover.xml', '<?xml version="1.0"?><coverage><project><file name="includes/changed.php">'
			. '<line num="3" type="stmt" count="1"/></file></project></coverage>');

		[$status, $output] = $this->runScript($this->repo . '/clover.xml');

		$this->assertSame(0, $status, $output);
		$this->assertStringContainsString('NOTICE: patch coverage was not measured: the patch changes no executable PHP statement.', $output);
	}

	/**
	 * @return void
	 */
	public function testAReportPathEqualToTheTrackedPathIsMeasured(): void {
		$this->commitBaseAndChange(['includes/notify_queue.php']);

		[$status, $output] = $this->runScript($this->writeClover(['includes/notify_queue.php' => 3]));

		$this->assertSame(0, $status, $output);
		$this->assertStringContainsString('Patch coverage: 100.00% (1/1 lines)', $output);
	}

	/**
	 * @return void
	 */
	public function testAReportPathThatMerelyEndsWithTheFileNameIsNotTheFile(): void {
		$this->commitBaseAndChange(['notify_queue.php']);

		[$status, $output] = $this->runScript($this->writeClover(['/srv/plugins/thold/old_notify_queue.php' => 0]));

		$this->assertSame(0, $status, $output);
		$this->assertStringContainsString('no measured lines changed', $output);
		$this->assertStringContainsString("absent from Clover:\n  notify_queue.php\n", $output);
	}

	/**
	 * @return void
	 */
	public function testAFileTheBranchDidNotChangeIsIgnored(): void {
		$this->commitBaseAndChange(['includes/changed.php'], ['includes/untouched.php']);

		[$status, $output] = $this->runScript($this->writeClover([
			'/srv/plugins/thold/includes/untouched.php' => 0,
			'/srv/plugins/thold/includes/changed.php'   => 1,
		]));

		$this->assertSame(0, $status, $output);
		$this->assertStringContainsString('Patch coverage: 100.00% (1/1 lines)', $output);
	}

	/**
	 * A re-indented line is not new code, so it needs no coverage; a real change on the next
	 * line still does.
	 *
	 * @return void
	 */
	public function testALineWhoseOnlyChangeIsIndentationIsNotCounted(): void {
		$this->git(['init', '-q', '-b', 'main']);
		file_put_contents($this->repo . '/a.php', "<?php\nif (true) {\n\t\$a = 1;\n\t\$b = 1;\n}\n");
		$this->git(['add', '--', 'a.php']);
		$this->git(['commit', '-q', '-m', 'base']);
		$this->git(['branch', 'base']);
		file_put_contents($this->repo . '/a.php', "<?php\nif (true) {\n\t\t\$a = 1;\n\t\t\$b = 2;\n}\n");
		$this->git(['add', '--', 'a.php']);
		$this->git(['commit', '-q', '-m', 'change']);

		file_put_contents($this->repo . '/clover.xml', '<?xml version="1.0"?><coverage><project><file name="a.php">'
			. '<line num="3" type="stmt" count="0"/><line num="4" type="stmt" count="1"/></file></project></coverage>');

		[$status, $output] = $this->runScript($this->repo . '/clover.xml');

		$this->assertSame(0, $status, $output);
		$this->assertStringContainsString('Patch coverage: 100.00% (1/1 lines)', $output);
	}
}
