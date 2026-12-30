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
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/**
 * Puts the values of replacement tags into a trigger command as data.
 *
 * On Unix a value never becomes part of the command text. It goes to the
 * command as an environment variable, and the tag becomes a reference to that
 * variable, written for the place where the tag stands: inside double quotes,
 * inside single quotes, in a command substitution, in a here-document or in a
 * plain argument. The shell does not read the result of such a reference as
 * shell syntax again.
 *
 * cmd.exe replaces %NAME% before it reads the quotes, so a reference does not
 * help on Windows. There the value stands in the command text, inside double
 * quotes, and each character outside a short list of safe ones becomes a "_". cmd.exe
 * and the program each read the quotes with rules of their own, so a command in
 * which the two disagree is refused.
 *
 * The shell can read a variable as an expression or as code later. So a variable
 * that the command gives a value counts as a tag wherever it is used, and so do
 * the arguments of a shell that gets a value. What cannot be followed this way,
 * such as the word function or an indirect expansion, is refused in a command with
 * a value. The lists here name what is followed, not what is refused.
 *
 * A command in which a tag stands where neither is possible has a problem()
 * and must not be run. That includes text that a second program reads as code,
 * which TholdCommandPolicy decides. It knows the usual programs by name; it
 * cannot know what a script does with its arguments, or what a variable that the
 * administrator uses as the name of a program holds.
 *
 * @phpstan-type Word array{text: string, tag: bool, variable: bool, expands: bool, vanishes: bool, brace: bool, raw: bool, leads: array<int, int>, split: bool, named: bool, place: int}
 */
class TholdCommand {
	/** Pattern of what a plugin can use as a replacement tag: <NAME> or |name|. */
	public const PLUGIN_TAG = '/<[^<>|&;\s\x01][^<>|&;\n\x01]*>|\|[A-Za-z0-9_.:-]+\|/';

	/** Stands behind a number that Thold wrote into the command, so that "5>file" stays the argument 5. */
	public const NUMBER_END = "\x02";

	/** The THOLD_ variables that hold text from a device or a user. */
	private const TEXT_VARIABLES = 'THOLD_(?:DESCRIPTION|HOSTNAME|THRESHOLDNAME|DSNAME|NOTES|DEVICENOTE|EXTERNAL_ID|HOST_LAST_ERROR|VALUE_\d+)';

	/**
	 * An expansion in braces that is followed: a variable, its length, a part at a place given in numbers,
	 * or a default, a replacement or a cut, in which nothing is expanded but other variables of this kind.
	 */
	private const EXPANSION = '/^\{(?:[@*?#!$-]|#?\w+(?:\[(?:\d+|[@*])\])?|(?:\w+|[@*])(?:\[(?:\d+|[@*])\])?(?::\s*-?\d+(?::\s*-?\d+)?|@[QULu]|(?::?[-+?=]|%%?|##?|\/|\^\^?|,,?)(?:[^$`{}\'"\\\\]|\\\\.|"[^$`{}"\\\\]*"|\$(?:\w+|\{(?:\w+|[@*?#$-])\}))*))\}$/s';

	/** Variables of bash, zsh and ksh with the text of the command, its arguments or its functions. */
	private const SHELL_TEXTS = '/(?<![A-Za-z0-9_])(?:BASH_(?!VERSION\b|VERSINFO\b|SUBSHELL\b|ENV\b)\w+|FUNCNAME|DIRSTACK|COMP_\w+|READLINE_\w+|COPROC|KSH_\w+|func(?:stack|trace|filetrace|sourcetrace)|history(?:words)?(?=\[)|\.sh\.)|\$\{?argv\b/';

	/** Programs that print the environment, in which the values stand. */
	private const SPILLS = '/\bprintenv\b|\benviron\b|\b(?:export|declare|typeset) -\w*p|\b(?:env|set|export|declare|typeset)\s*(?:[|)`;&>\n]|$)/';

	private string $command;

	private bool $windows;

	/** @var array<string, string|null> Mark in the command => value of the tag, null while only checking. */
	private array $values;

	/** @var array<int, string> NAME=value pairs the command needs. */
	private array $environment = [];

	private string $problem = '';

	private string $text;

	/** @var array<int, int|null> For each tag in the order of the command, its place in the environment, null when it has no text. */
	private array $order = [];

	/** @var array<int, int> The tags, by their place in $order, whose value must not look like an option. See withSpace(). */
	private array $spaces = [];

	/** @var array<int, true> The tags, by their place in $order, that stand in an address. */
	private array $addresses = [];

	/** @var array<string, bool> The names of the shell variables that the command sets, true while only to numbers. */
	private array $numbers = [];

	/** Number of tags placed so far. */
	private int $placed = 0;

	/** True when a tag stands anywhere but in a plain argument. */
	private bool $quoted = false;

	private int $ticks = 0;

	/** True when a value stands anywhere in the command, or can reach it. */
	private bool $tagged;

	/** True when the command has a tag, or a THOLD_ variable that holds text. */
	private bool $follows;

	/** True when the arguments of the shell ($1, $@) hold values, as in the code behind sh -c. */
	private bool $arguments = false;

	/**
	 * @var array<string, bool> The names of the shell variables that hold a value, true when its start is not known.
	 *                          bash keeps the last argument in $_.
	 */
	private array $names = ['_' => true];

	/** @var array<string, bool> The names of the shell variables that hold the output of a program. */
	private array $outputs = [];

	/** True when a program reads its input as code. */
	private bool $reads_input = false;

	/** True when the whole command has no pipe and no input of its own, so that no program can read a value. */
	private bool $silent;

	/**
	 * @param string               $command The command, with a mark in place of each tag.
	 * @param array<string, mixed> $values  Mark => value of the tag, null to only check the command.
	 * @param bool                 $windows Whether cmd.exe runs the command.
	 */
	public function __construct(string $command, array $values, bool $windows = false) {
		$this->command = $command;
		$this->windows = $windows;
		$this->values  = [];

		foreach ($values as $mark => $value) {
			// Neither the environment nor an argument can hold a NUL, and a line break ends a command or a record
			$this->values[$mark] = $value === null ? null : str_replace(["\0", "\r", "\n"], '', (string) $value);
		}

		$this->tagged  = $this->hasTag($command);
		$this->follows = $this->tagged || preg_match('/' . self::TEXT_VARIABLES . '\b/', $command);

		$this->silent  = !preg_match('/[|<]|>\(/', $command);

		if (!$this->tagged && !str_contains($command, 'THOLD_') && !str_contains($command, self::NUMBER_END)) {
			$this->text = $command;

			return;
		}

		// A form sends CRLF, and the shell would take the CR for a part of the last word
		$command = str_replace("\r\n", "\n", $command);

		if ($windows) {
			$this->text = $this->scanWindows($command);
		} else {
			$this->text = $this->scanAll($command);
		}

		$this->text = str_replace(self::NUMBER_END, '', $this->placed === 0 && !str_contains($command, self::NUMBER_END) ? $this->command : $this->text);
	}

	/** @return string Why the command cannot be run, one of thold_command_problem_text()'s keys, or ''. */
	public function problem(): string {
		return $this->problem;
	}

	/** @return string The command to run. */
	public function text(): string {
		return $this->text;
	}

	/** @return array<int, string> The NAME=value pairs to put in the command's environment. */
	public function environment(): array {
		return $this->environment;
	}

	/** @return bool True when every tag is a plain argument, outside quotes, backticks and here-documents. */
	public function isPlain(): bool {
		return !$this->quoted && !($this->windows && $this->placed > 0);
	}

	/**
	 * Keeps the first problem that is found.
	 *
	 * @param string $problem A key of thold_command_problem_text().
	 *
	 * @return void
	 */
	private function fail(string $problem): void {
		if ($this->problem === '') {
			$this->problem = $problem;
		}
	}

	/**
	 * Records syntax this class does not follow. It matters only when the command has a value.
	 *
	 * @param string $problem A key of thold_command_problem_text().
	 *
	 * @return void
	 */
	private function failWithValues(string $problem): void {
		if ($this->follows) {
			$this->fail($problem);
		}
	}

	/**
	 * Reports whether a text holds a tag.
	 *
	 * @param string $text The text.
	 *
	 * @return bool True when it does.
	 */
	private function hasTag(string $text): bool {
		return $this->nextTag($text, 0) !== null;
	}

	/** @return array{0: int, 1: string}|null The offset and the mark of the first tag at or after $offset. */
	private function nextTag(string $text, int $offset): ?array {
		while (($offset = strpos($text, "\x01", $offset)) !== false) {
			$mark = $this->tagAt($text, $offset);

			if ($mark !== '') {
				return [$offset, $mark];
			}

			$offset++;
		}

		return null;
	}

	/**
	 * Reads the mark of a tag.
	 *
	 * @param string $text   The text.
	 * @param int    $offset The offset of the first character of the mark.
	 *
	 * @return string The mark, or '' when there is none.
	 */
	private function tagAt(string $text, int $offset): string {
		if (preg_match('/\G\x01[A-Z0-9_]+\x01/', $text, $match, 0, $offset) && array_key_exists($match[0], $this->values)) {
			return $match[0];
		}

		return '';
	}

	/** @return string The shell text that stands for a tag's value. */
	private function reference(string $mark, string $before, string $after): string {
		$this->placed++;

		if ($before !== '"' || $this->ticks > 0) {
			$this->quoted = true;
		}

		$value = $this->values[$mark];

		if ($value === null || $value === '') {
			$this->order[] = null;

			return '';
		}

		$this->order[] = cacti_sizeof($this->environment);

		$name = 'THOLD_VALUE_' . (cacti_sizeof($this->environment) + 1);

		$this->environment[] = $name . '=' . $value;

		return $before . '${' . $name . '}' . $after;
	}

	/**
	 * Reads a whole command. A variable can be used in front of the place where it gets its value, as in
	 * a loop, so this starts again until it knows the names of all of them.
	 *
	 * @param string $s The command.
	 *
	 * @return string The command with its tags replaced.
	 */
	private function scanAll(string $s): string {
		do {
			$known = [$this->names, $this->arguments, $this->outputs, $this->numbers];

			$this->environment = [];
			$this->order       = [];
			$this->spaces      = [];
			$this->addresses   = [];
			$this->problem     = '';
			$this->placed      = 0;
			$this->quoted      = false;
			$this->reads_input = false;

			$position = 0;
			$text     = $this->scanCommand($s, $position, '');
		} while ($known !== [$this->names, $this->arguments, $this->outputs, $this->numbers]);

		if (preg_match(self::SHELL_TEXTS, $s)) {
			$this->failWithValues('position');
		}

		foreach ($this->spaces as $place => $mode) {
			$place = $this->order[$place] ?? null;

			if ($place !== null) {
				[$name, $value] = explode('=', $this->environment[$place], 2);

				$this->environment[$place] = $name . '=' . $this->withSpace($value, $mode);
			}
		}

		foreach (array_keys($this->addresses) as $place) {
			$place = $this->order[$place] ?? null;

			if ($place !== null) {
				// Characters that no address can hold, among them the ones that curl reads as a list
				[$name, $value] = explode('=', $this->environment[$place], 2);

				$this->environment[$place] = $name . '=' . preg_replace_callback('/[^A-Za-z0-9._~:\/?#@!$&\'()*+,;=%-]/', static fn (array $match): string => rawurlencode($match[0]), $value);
			}
		}

		return $text;
	}

	/**
	 * Reads command text up to $end, or to the end of the text.
	 *
	 * @param string $s   The text.
	 * @param int    $i   The offset to start at; on return, the offset behind $end.
	 * @param string $end ')' in a subshell or a command substitution, otherwise ''.
	 *
	 * @return string The text with its tags replaced, without $end.
	 */
	private function scanCommand(string $s, int &$i, string $end): string {
		$out         = '';
		$length      = strlen($s);
		$words       = [];
		$word        = null;
		$target      = '';    // the redirection whose target is the next word
		$conditional = false; // between [[ and ]]
		$split       = false; // behind &>, where some shells start a new command
		$splits      = false; // a value stands in the current word where the shell splits it into words
		$brace       = false; // behind a { in the current word, where a list becomes more words
		$number      = 0;     // the length of a number that Thold wrote at the start of the current word
		$from        = 0;     // the first tag of the current word
		$documents   = [];
		$input       = '';    // the redirection that the current command reads from
		$piped       = null;  // for a command behind |, whether only fixed text comes from there

		// Adds text to the current word
		$add = function (string $text, bool $tag = false, bool $expands = false) use (&$word): void {
			$word ??= ['text' => '', 'tag' => false, 'variable' => false, 'expands' => false, 'vanishes' => true, 'brace' => false, 'raw' => false, 'leads' => [], 'split' => false, 'named' => false, 'place' => 0];

			$word['text'] .= $text;
			$word['tag']      = $word['tag'] || $tag;
			$word['variable'] = $word['variable'] || ($expands && $this->hasVariable($text));
			$word['expands']  = $word['expands'] || ($expands && $this->expands($text));
			$word['vanishes'] = $word['vanishes'] && $expands && !preg_match('/^\$\{\w+:-[^}]+\}$/', $text);
		};

		$end_word = function () use (&$words, &$word, &$target, &$conditional, &$splits, &$brace, &$number, &$from, &$input): void {
			if ($word === null) {
				return;
			}

			$before = array_filter(array_column($words, 'text'), fn (string $text): bool => !TholdCommandPolicy::isAssignment($text));

			if ($splits && !$conditional && $before !== ['case'] && ($before !== [] || !TholdCommandPolicy::isAssignment($word['text']))) {
				$this->fail('position');
			}

			[$word['leads'], $word['raw']] = $this->readStart($word['text'], $from, $number);

			$word['place'] = $from;
			$word['named'] = $this->follows && preg_match('/' . $this->valuePattern() . '/', $word['text']);

			$splits = false;
			$brace  = false;
			$number = 0;

			if ($target !== '') {
				$this->reads_input = $this->reads_input || ($target === '<' && str_contains($word['text'], '<(') && $word['tag']);

				$this->checkTarget($target, $word);

				if (str_starts_with($target, '<')) {
					$input = $target === '<' && $this->isFixedFile($word) ? 'file' : $target;
				}

				$target = '';
			} else {
				if ($word['text'] === '[[' && !$conditional && !$this->startsCommand($words)) {
					$this->failWithValues('position');
				}

				$conditional = $conditional || ($word['text'] === '[[' && $this->startsCommand($words));

				if ($conditional) {
					$this->checkConditional($word, $words[array_key_last($words) ?? -1] ?? null);
				}

				$conditional = $conditional && $word['text'] !== ']]';
				$words[]     = $word;
			}

			$word = null;
		};

		$end_command = function (string $end = '') use (&$words, &$target, &$split, &$input, &$piped, $end_word): void {
			$end_word();

			if ($words !== []) {
				$this->checkWords($words, !$this->tagged && ($this->silent || in_array($input, ['<<', 'file'], true) || ($input === '' && $piped === true)));

				if ($split) {
					$this->failWithValues('position');
				}
			}

			// Only echo and printf are sure to write what stands in the command
			$prints = in_array($words[0]['text'] ?? '', ['echo', 'printf'], true);
			$values = array_filter($words, fn (array $word): bool => $word['tag'] || $word['variable'] || $word['named'] || $this->expands($this->withoutPlainOutput($word['text'])));
			$fixed  = $prints && $values === [] && $input === '';

			$piped  = str_starts_with($end, '|') && $end !== '||' ? $fixed && $piped === null : null;
			$words  = [];
			$target = '';
			$split  = false;
			$input  = '';
		};

		while ($i < $length) {
			$c    = $s[$i];
			$mark = $c === "\x01" ? $this->tagAt($s, $i) : '';

			if ($word === null) {
				$from = cacti_sizeof($this->order);
			}

			if ($mark !== '') {
				$out .= $this->reference($mark, '"', '"');
				$add("\x01", true, true);
				$i += strlen($mark);
			} elseif ($c === self::NUMBER_END) {
				if (preg_match('/[<>]/', substr($s, $i + 1, 1))) {
					$end_word();
					$out .= ' ';
				} elseif ($number === 0 && preg_match('/^-[\d.]+$/', $word['text'] ?? '')) {
					$number = strlen($word['text']);
				}

				$i++;
			} elseif ($end !== '' && $c === $end) {
				$end_command();

				if ($documents !== []) {
					$this->failWithValues('syntax');
				}

				$i++;

				return $out;
			} elseif ($c === '\\') {
				$this->checkEscape($s, $i);

				$out .= substr($s, $i, 2);

				if (substr($s, $i + 1, 1) !== "\n") {
					$add(substr($s, $i + 1, 1));
				}

				$i += 2;
			} elseif ($c === "'") {
				$close = strpos($s, "'", $i + 1);

				if ($close === false) {
					$this->failWithValues('syntax');
					$close = $length;
				}

				$literal = substr($s, $i + 1, $close - $i - 1);
				$i       = $close + 1;

				if ($number === 0 && $word === null && preg_match('/^(-[\d.]+)' . self::NUMBER_END . '/', $literal, $match)) {
					$number = strlen($match[1]);
				}

				$out .= "'" . $this->replaceTags($literal, '\'"', '"\'') . "'";
				$add($this->plainMarks(str_replace(self::NUMBER_END, '', $literal)), $this->hasTag($literal));
			} elseif ($c === '"') {
				$i++;
				$start = $i;
				$out .= '"' . $this->scanText($s, $i, '"') . '"';
				$text  = substr($s, $start, $i - $start - 1);

				if ($number === 0 && $word === null && preg_match('/^(-[\d.]+)' . self::NUMBER_END . '/', $text, $match)) {
					$number = strlen($match[1]);
				}

				$text = str_replace(self::NUMBER_END, '', $text);

				$add($this->plainMarks((string) preg_replace('/\\\\([\\\\"`$])/', '$1', $text)), $this->hasTag($text) || $this->hasArgument($text));

				$word['variable'] = $word['variable'] || $this->hasVariable($text);
				$word['expands']  = $word['expands'] || $this->expands($text);

				if ($text !== '' && preg_match('/^(?:\$(?:@|\{@\}))+$/', $text)) {
					// Without arguments this is no word, although it has quotes
					$word['vanishes'] = strlen($word['text']) === strlen($text);
				}
			} elseif ($c === '`' || $c === '$') {
				$start = $i;
				$out .= $c === '`' ? $this->scanBackticks($s, $i, '') : $this->scanDollar($s, $i, true);

				if ($i === $start + 1 && preg_match('/\G(?:\w+|[@*])/', $s, $match, 0, $i)) {
					$out .= $match[0];
					$i   += strlen($match[0]);
				}

				$text = substr($s, $start, $i - $start);

				$holds  = $this->hasTag($text) || $this->hasArgument($text);
				$splits = $splits || $holds || ($this->tagged && $this->isOutput($text));

				$add($this->plainMarks($text), $holds, true);

				$word['split'] = $word['split'] || $this->hasVariable($text);
			} elseif ($c === '#' && $word === null) {
				$stop = strpos($s, "\n", $i);
				$stop = $stop === false ? $length : $stop;
				$text = substr($s, $i, $stop - $i);
				$out .= strtr($text, array_fill_keys(array_keys($this->values), ''));

				$this->order = array_pad($this->order, cacti_sizeof($this->order) + substr_count($this->plainMarks($text), "\x01"), null);

				$i    = $stop;
			} elseif (preg_match('/\G[<>]\(/', $s, $match, 0, $i)) {
				$start = $i;
				$i    += 2;
				$out .= $match[0] . $this->scanCommand($s, $i, ')') . ')';
				$text  = substr($s, $start, $i - $start);

				$add($this->plainMarks($text), $this->hasTag($text));
			} elseif (preg_match('/\G<<(-?)[ \t]*((?:[^ \t\n;&|<>()\'"\\\\]|\'[^\']*\'|"[^"]*"|\\\\.)+)/', $s, $match, 0, $i)) {
				$delimiter = preg_replace('/[\'"\\\\]/', '', $match[2]);

				if ($this->hasTag($match[2])) {
					$this->fail('position');
				}

				// In front of it a number names another file than the input
				$input = $word === null ? '<<' : '<';

				$out .= $match[0];
				$i          += strlen($match[0]);
				$documents[] = [
					'delimiter' => $delimiter,
					'quoted'    => $delimiter !== $match[2],
					'tabs'      => $match[1] !== ''
				];
			} elseif (preg_match('/\G(?:<<<|<>|>>|>\||&>>?|[<>]&|[<>])/', $s, $match, 0, $i)) {
				// A number in front of it is the file descriptor, not an argument
				if ($word !== null && ctype_digit($word['text'])) {
					$word = null;
				}

				if (preg_match('/^\{\w+\}$/', $word['text'] ?? '')) {
					// bash puts the file descriptor into a variable, and other shells pass an argument
					$this->failWithValues('position');
				}

				if ($c === '&') {
					$end_word();

					$started = $words !== [];

					$end_command();

					$split = $started;
				} else {
					$end_word();
				}

				$target = $match[0];
				$out .= $match[0];
				$i     += strlen($match[0]);
			} elseif (preg_match('/\G\(\(/', $s, $match, 0, $i) && $word === null && ($this->startsCommand($words) || $words[0]['text'] === 'for')) {
				// Some shells calculate here, and others start two subshells
				if ($this->tagged) {
					$this->fail('position');
				}

				$out .= $this->copyGroup($s, $i, '(', ')');
			} elseif ($c === '(' && !$conditional) {
				$array    = $word !== null && TholdCommandPolicy::isAssignment($word['text']);
				$function = preg_match('/\G\(\s*\)/', $s, $match, 0, $i) && cacti_sizeof($words) + (int) ($word !== null) === 1;

				if (($word !== null || (!$this->startsCommand($words) && $words[array_key_last($words)]['text'] !== 'in')) && ($this->tagged || (!$array && !$function))) {
					$this->failWithValues('stored');
				}

				if ($array || $function) {

					if ($word !== null && str_contains($word['text'], '=')) {
						$this->names[(string) preg_replace('/\W.*/s', '', $word['text'])] = true;
					} else {
						$this->arguments = $this->follows;
					}
				}

				$i++;
				$end_word();
				$words = [];
				$out .= '(' . $this->scanCommand($s, $i, ')') . ')';
			} elseif ($conditional && preg_match('/\G(?:\|\||&&|[()])/', $s, $match, 0, $i)) {
				$end_word();
				$out .= $match[0];
				$i   += strlen($match[0]);
			} elseif ($c === ')') {
				// The end of a pattern of case, which is no command
				$end_word();

				if (($words[0]['text'] ?? '') !== 'case' && array_filter(array_column($words, 'tag')) !== []) {
					$this->fail('position');
				}

				$case = array_search('case', array_column($words, 'text'), true);

				if (cacti_sizeof($words) > 1 && ($case === false || !$this->startsCommand(array_slice($words, 0, $case)))) {
					// Something else in front of it, which is not checked as a command
					$this->failWithValues('position');
				}

				$words = [];
				$out .= $c;
				$i++;
			} elseif (preg_match('/\G(?:\|\||\|&|[|\n;&])/', $s, $match, 0, $i)) {
				$end_command($match[0]);

				$out .= $match[0];
				$i   += strlen($match[0]);

				if ($c === "\n") {
					foreach ($documents as $document) {
						$out .= $this->scanDocument($s, $i, $document);
					}

					$documents = [];
				}
			} elseif ($c === ' ' || $c === "\t") {
				$end_word();
				$out .= $c;
				$i++;

				if ($end !== '' && $words !== [] && $words[array_key_last($words)]['text'] === 'case' && $this->startsCommand(array_slice($words, 0, -1))) {
					// The ) of a pattern looks like the end of the substitution
					$this->failWithValues('position');
				}
			} else {
				$add($c);

				$word['brace'] = $word['brace'] || ($brace && preg_match('/\G(?:,|\.\.)/', $s, $match, 0, $i));

				$brace = $brace || $c === '{';

				$out .= $c;
				$i++;
			}
		}

		$end_command();

		if ($end !== '' || $documents !== []) {
			$this->failWithValues('syntax');
		}

		return $out;
	}

	/**
	 * Reads text in which only $, ` and \ are special: a double quoted string, or a here-document.
	 *
	 * @param string $s   The text.
	 * @param int    $i   The offset to start at; on return, the offset behind $end.
	 * @param string $end '"', or '' for a here-document.
	 *
	 * @return string The text with its tags replaced, without $end.
	 */
	private function scanText(string $s, int &$i, string $end): string {
		$out    = '';
		$length = strlen($s);

		while ($i < $length) {
			$c    = $s[$i];
			$mark = $c === "\x01" ? $this->tagAt($s, $i) : '';

			if ($mark !== '') {
				$out .= $this->reference($mark, '', '');
				$i   += strlen($mark);
			} elseif ($end !== '' && $c === $end) {
				$i++;

				return $out;
			} elseif ($c === '\\') {
				$this->checkEscape($s, $i);

				$out .= substr($s, $i, 2);
				$i   += 2;
			} elseif ($c === '`') {
				$out .= $this->scanBackticks($s, $i, $end === '' ? 'document' : 'string');
			} elseif ($c === '$') {
				$out .= $this->scanDollar($s, $i, false);
			} else {
				$out .= $c;
				$i++;
			}
		}

		if ($end !== '') {
			$this->failWithValues('syntax');
		}

		return $out;
	}

	/**
	 * Reads what starts with a $: $(...), $((...)), ${...}, $'...' or a variable.
	 *
	 * @param string $s        The text.
	 * @param int    $i        The offset of the $; on return, the offset behind the expansion.
	 * @param bool   $unquoted Whether it stands outside double quotes, where $'...' is special.
	 *
	 * @return string The text with its tags replaced.
	 */
	private function scanDollar(string $s, int &$i, bool $unquoted): string {
		$next = substr($s, $i + 1, 1);

		if ($next === '(' && substr($s, $i + 2, 1) === '(') {
			$i++;

			return '$' . $this->copyGroup($s, $i, '(', ')');
		}

		if ($next === '(') {
			$i += 2;

			return '$(' . $this->scanCommand($s, $i, ')') . ')';
		}

		if ($next === '[') {
			// Another way to write $(( )), which some shells do not know
			if ($this->tagged || !preg_match('/\G\$\[([^\]\[]*)\]/', $s, $match, 0, $i) || $this->calculates($match[1])) {
				$this->failWithValues('position');
			}
		}

		if (preg_match('/\G\$(?:\w+\[(?!\s)([^\]]*)\]?|[~=^+]\w)/', $s, $match, 0, $i) && (!isset($match[1]) || !preg_match('/^[^$`\w]*$/', $this->withoutNumbers($match[1])))) {
			// zsh reads an index without braces as well
			if (!preg_match('/^\d+$/', $match[1] ?? '')) {
				$this->failWithValues('position');
			}
		}

		if ($next === '{') {
			$i++;

			return '$' . $this->copyGroup($s, $i, '{', '}');
		}

		if ($next === "'" && $unquoted) {
			// With \' in it, shells do not agree on where this ends
			if ($this->tagged || !preg_match('/\G\$\'(?:[^\'\\\\]|\\\\[^\'])*\'/', $s, $match, 0, $i)) {
				$this->failWithValues('position');
			}
		}

		$i++;

		return '$';
	}

	/**
	 * Copies a bracketed expression that is evaluated as a whole, in which a tag cannot be text.
	 *
	 * @param string $s     The text.
	 * @param int    $i     The offset of the opening bracket; on return, the offset behind the closing one.
	 * @param string $open  The opening bracket.
	 * @param string $close The closing bracket.
	 *
	 * @return string The expression.
	 */
	private function copyGroup(string $s, int &$i, string $open, string $close): string {
		$start  = $i;
		$depth  = 0;
		$length = strlen($s);

		for (; $i < $length; $i++) {
			if ($s[$i] === '\\') {
				$i++;
			} elseif ($s[$i] === $open) {
				$depth++;
			} elseif ($s[$i] === $close && --$depth === 0) {
				break;
			}
		}

		if ($depth > 0) {
			$this->failWithValues('syntax');
		}

		$i    = min($i + 1, $length);
		$text = substr($s, $start, $i - $start);

		if ($this->hasTag($text)) {
			$this->fail('position');
		} elseif ($open === '{') {
			// Only a name, with a plain default. Shells do not agree on the rest, and some of it calculates or expands the value again.
			if (!preg_match($this->tagged ? '/^\{(?:#?\w+|[@*?#!-]|\w+(?::?[-+?=]|%%?|##?)[^$`\'"\\\\{}\[]*)\}$/' : self::EXPANSION, $text)) {
				$this->failWithValues('position');
			}

			$this->checkExpansion($text);
		} elseif ($this->calculates($text)) {
			$this->failWithValues('position');
		} elseif (!str_ends_with($text, '))')) {
			$this->failWithValues('position');
		}

		return $text;
	}

	/**
	 * Reads a command substitution in backticks.
	 *
	 * @param string $s     The text.
	 * @param int    $i     The offset of the first backtick; on return, the offset behind the second.
	 * @param string $where '' in command text, 'string' in double quotes, 'document' in a here-document.
	 *
	 * @return string The substitution with its tags replaced.
	 */
	private function scanBackticks(string $s, int &$i, string $where): string {
		if (!preg_match('/\G`((?:[^`\\\\]|\\\\.)*)`/s', $s, $match, 0, $i)) {
			$this->failWithValues('syntax');

			$text = substr($s, $i);
			$i    = strlen($s);

			return $text;
		}

		$i   += strlen($match[0]);
		$body = $match[1];

		if (!$this->follows) {
			return $match[0];
		}

		// The shell removes these backslashes before it reads the command
		$escaped = preg_match('/\\\\[\\\\`$]/', $body) === 1;

		if (($escaped && ($this->hasTag($body) || $this->hasVariable($body))) || ($where === 'document' && str_contains($body, '\\"'))) {
			$this->fail('position');

			return $match[0];
		}

		if ($escaped) {
			$body = (string) preg_replace('/\\\\([\\\\`$])/', '$1', $body);
		}

		if ($where === 'string') {
			$body = str_replace('\\"', '"', $body);
		}

		$position = 0;

		$this->ticks++;

		$text = $this->scanCommand($body, $position, '');

		$this->ticks--;

		// Without a tag in it there is nothing to replace, and the text above has lost its backslashes
		return $escaped ? (string) preg_replace('/' . self::NUMBER_END . '(?=[<>])/', ' ', $match[0]) : '`' . $text . '`';
	}

	/**
	 * Reads the body of a here-document.
	 *
	 * @param string                                             $s        The text.
	 * @param int                                                $i        The offset of the first line; on return, the offset behind the last.
	 * @param array{delimiter: string, quoted: bool, tabs: bool} $document The here-document.
	 *
	 * @return string The body and its delimiter, with its tags replaced.
	 */
	private function scanDocument(string $s, int &$i, array $document): string {
		$pattern = '/^' . ($document['tabs'] ? '\t*' : '') . preg_quote($document['delimiter'], '/') . '$/m';
		$end     = strlen($s);

		if (preg_match($pattern, $s, $match, PREG_OFFSET_CAPTURE, $i)) {
			$end = $match[0][1];
		} else {
			$this->failWithValues('syntax');
		}

		$body = substr($s, $i, $end - $i);
		$i    = $end;

		$has_tag = $this->hasTag($body);

		if ($document['quoted']) {
			if ($has_tag) {
				$this->fail('document');
			}

			if ($this->reads_input && $this->follows) {
				$this->fail($this->codeProblem($body));
			}
		} else {
			if ($this->reads_input && $this->hasVariable($body)) {
				$this->fail('code');
			}

			$position = 0;
			$body     = $this->scanText($body, $position, '');
		}

		// The delimiter line is read as command text, where it would be the name of a program
		if (preg_match('/\G.+/', $s, $match, 0, $i)) {
			$body .= $match[0];
			$i    += strlen($match[0]);
		}

		return $body;
	}

	/**
	 * Replaces the tags of a single quoted string.
	 *
	 * @param string $text   The string, without its quotes.
	 * @param string $before The text in front of each reference.
	 * @param string $after  The text behind each reference.
	 *
	 * @return string The string with its tags replaced.
	 */
	private function replaceTags(string $text, string $before, string $after): string {
		$out    = '';
		$offset = 0;

		while (($tag = $this->nextTag($text, $offset)) !== null) {
			$out .= substr($text, $offset, $tag[0] - $offset) . $this->reference($tag[1], $before, $after);
			$offset = $tag[0] + strlen($tag[1]);
		}

		return $out . substr($text, $offset);
	}

	/**
	 * Reports whether a text uses a THOLD_ variable that holds text from a device or a user, or a
	 * variable or an argument of the shell that got its value from one.
	 *
	 * @param string $text The text.
	 *
	 * @return bool True when it does.
	 */
	private function hasVariable(string $text): bool {
		return $this->follows && (preg_match('/\$\{?[!#]?(?:' . self::TEXT_VARIABLES . '|' . $this->namePattern() . ')\b/', $text) || $this->spills($text) ||
			($this->arguments && preg_match('/\$\{?[0-9@*]/', $text)));
	}

	/**
	 * Reports whether a substitution can print a value: from the environment, or from a file that the
	 * command writes one to.
	 *
	 * @param string $text The text.
	 *
	 * @return bool True when it can.
	 */
	private function spills(string $text): bool {
		if (!preg_match('/\$\(|`/', $text)) {
			return false;
		}

		if (preg_match(self::SPILLS, $text) || preg_match('/' . self::TEXT_VARIABLES . '\b/', $text)) {
			return true;
		}

		foreach (preg_split('/&&|\|\||[;\n]/', $this->command) as $part) {
			if (preg_match('/>|\btee\b/', $part) && !str_contains($part, $text) && preg_match('/' . $this->valuePattern() . '/', $part)) {
				foreach (preg_split('/[\s"\'()`|<>]+/', $text, -1, PREG_SPLIT_NO_EMPTY) as $file) {
					if (preg_match('/[\/$.]/', $file) && $file !== '$' && str_contains($part, basename($file))) {
						return true;
					}
				}
			}
		}

		return false;
	}

	/**
	 * @return string A pattern that matches the name of a variable that holds a value, with or without a $, and
	 *                an argument of the shell that does. An argument without a $ is a number, but not in ${1} or ${!1}.
	 */
	private function valuePattern(): string {
		$names = '(?<![A-Za-z0-9_])(?:' . self::TEXT_VARIABLES . '|' . $this->namePattern() . ')\b';

		return $this->arguments ? '(?:' . $names . '|\$\{?[!#]?[\d@*]|(?<=^\{|^\{!)(?:\d+|[@*]))' : $names;
	}

	/** @return string A pattern that matches the names of the shell variables that hold a value. */
	private function namePattern(): string {
		return '(?:' . implode('|', array_keys($this->names)) . ')';
	}

	/**
	 * Reports whether a text uses a variable or an argument of the shell that holds a value.
	 *
	 * @param string $text The text.
	 *
	 * @return bool True when it does.
	 */
	private function hasArgument(string $text): bool {
		return $this->tagged && (preg_match('/\$\{?' . $this->namePattern() . '\b/', $text) ||
			($this->arguments && preg_match('/\$\{?[0-9@*]/', $text)));
	}

	/**
	 * Reports whether a calculation can read a value, or has anything but numbers, signs and variables.
	 * A variable in it can name another one, so once a variable holds a value, only numbers are sure.
	 *
	 * @param string $text The calculation.
	 *
	 * @return bool True when it can.
	 */
	private function calculates(string $text): bool {
		$numbers = array_map('strval', array_keys(array_filter($this->numbers)));

		// What prints a date, a name or a number, and what is a number in each shell
		$text = $this->withoutNumbers($this->withoutPlainOutput($text));
		$text = (string) preg_replace('/\$[?#$!]|\$\{[?#$!]\}|\b\d+#(?=[\w$])/', '1', $text);

		if (preg_match('/' . $this->valuePattern() . '/', $text) || !preg_match('/^(?:[\w\s()+*\/%<>=!&|^~?:,;.-]|\$(?:\w+|\{\w+(?::?-\d*)?\}|[@*]))*$/', $text)) {
			return true;
		}

		if ($numbers !== []) {
			$text = (string) preg_replace('/\$?\b(?:' . implode('|', $numbers) . ')\b/', '', $text);
		}

		return ($this->arguments || cacti_sizeof($this->names) > 1 || preg_match('/\b_\b/', $text)) && preg_match('/[A-Za-z_]|\$\{?[!#]?[\d@*]/', $text);
	}

	/**
	 * Reads how an argument starts: which tags can stand at its start, and whether text whose start is
	 * not known can. What is in front of them may be empty when the command runs.
	 *
	 * @param string $text   The word, with "\x01" for each tag. The name of a variable that it sets does not count.
	 * @param int    $place  The place of its first tag in $order.
	 * @param int    $number The length of a number that Thold wrote at its start.
	 *
	 * @return array{0: array<int, int>, 1: bool} For the place of each of those tags in $order the mode of withSpace(), and the answer.
	 */
	private function readStart(string $text, int $place, int $number): array {
		$leads  = [];
		$holds  = false; // a variable with a value stands in front, which can be a number
		$length = strlen($text);
		$start  = preg_match('/^\w+\+?=/', $text, $match) ? strlen($match[0]) : $number;

		for ($i = $start; $i < $length;) {
			if ($text[$i] === "\x01") {
				if ($holds) {
					return [$leads, true];
				}

				$leads[$place++] = $number > 0 ? 2 : (int) !preg_match($this->windows ? '/[\x01%]/' : '/[\x01$`]/', substr($text, $i + 1));

				if (isset($this->order[$place - 1])) {
					break;
				}

				$i++;

				continue;
			}

			if ($this->windows ? !preg_match('/\G%[^%]+%/', $text, $match, 0, $i) :
				!preg_match('/\G(?:`[^`]*`|\$(\((?:[^()]|(?1))*\))|\$\{[^}]*\}|\$(?:\w+|[@*?#!$-]))/', $text, $match, 0, $i)) {
				if (substr($text, $i, 2) === "$\x01") {
					// $"" or $'' of bash, or a $ of its own
					return [$leads, true];
				}

				break;
			}

			$part   = $match[0];
			$place += substr_count($part, "\x01");
			$i     += strlen($part);

			if (preg_match('/^(?:`|\$\()/', $part) ? ($this->readsWrittenFile($part) || $this->hasArgument($part) || str_contains($part, "\x01")) : ($this->hasArgument($part) &&
				((preg_match('/^\$\{?(\w+)/', $part, $match) && ($this->names[$match[1]] ?? false)) || preg_match('/^\$\{\w+#/', $part)))) {
				return [$leads, true];
			}

			if ($this->hasArgument($part)) {
				if ($holds || str_contains($part, "\x01")) {
					return [$leads, true];
				}

				$holds = true;
			}
		}

		return [$leads, false];
	}

	/**
	 * Puts a space in front of a value that a program could read as an option.
	 *
	 * @param string $value The value.
	 * @param int    $mode  0 for a value with a dash, 1 for the same but no negative number, because no
	 *                      other value follows, 2 for each value, because it stands behind a negative number.
	 *
	 * @return string The value.
	 */
	private function withSpace(string $value, int $mode): string {
		if ($mode !== 2 && (!preg_match($this->windows ? '/^[-\/]/' : '/^-/', $value) || ($mode === 1 && preg_match('/^-\d+(?:\.\d+)?$/D', $value)))) {
			return $value;
		}

		return ' ' . $value;
	}

	/**
	 * Reports whether an expansion prints a file that the command names in another place too, or by a
	 * variable. The command can have written the value to that file.
	 *
	 * @param string $text The expansion.
	 *
	 * @return bool True when it does.
	 */
	private function readsWrittenFile(string $text): bool {
		if (!preg_match('/^(?:`|\$\()\s*(?:(?:\/usr)?\/bin\/)?(?:cat|head|tail)\s(.*)[`)]$/s', $text, $match)) {
			return false;
		}

		foreach (preg_split('/[\s"\']+/', $match[1], -1, PREG_SPLIT_NO_EMPTY) as $file) {
			if (str_contains($file, '$') || (!str_starts_with($file, '-') && preg_match_all('/(?<![\w.-])' . preg_quote(basename($file), '/') . '(?![\w.-])/', $this->command) > 1)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Reports whether an expansion gives the output of a program, which can lead to a value by way of a
	 * file or the environment. The usual programs that print a date, a name or a number cannot.
	 *
	 * @param string $text The expansion.
	 *
	 * @return bool True when it does.
	 */
	private function isOutput(string $text): bool {
		if (preg_match('/^(?:`|\$\((?!\())/', $text)) {
			$names = 'date|echo|printf|hostname|uname|id|whoami|pwd|nproc|seq|dirname|basename|pgrep|pidof|which|mktemp';

			if (!$this->readsWrittenFile($text)) {
				$names .= '|cat|head|tail';
			}

			return !preg_match('/^(?:`|\$\()\s*(?:(?:\/usr)?\/bin\/)?(?:' . $names . ')(?:\s(?!.*\/(?:proc|dev)\/)[^$`;|&<>()*?\[]*)?[`)]$/', $text);
		}

		return preg_match('/^\$\{?(\w+)/', $text, $match) && isset($this->outputs[$match[1]]);
	}

	/**
	 * Replaces the substitutions whose output cannot be a value by a number.
	 *
	 * @param string $text The text.
	 *
	 * @return string The text without them.
	 */
	private function withoutPlainOutput(string $text): string {
		return (string) preg_replace_callback('/\$\([^()]*\)|`[^`]*`/', function (array $match): string {
			$number = preg_match('/^(?:`|\$\()\s*(?:stat -c [\'"]?%[sWXYZ][\'"]?|wc -[clmw] <?)\s*[\w.\/-]+\s*[`)]$/', $match[0]);

			return preg_match('/' . $this->valuePattern() . '/', $match[0]) || (!$number && $this->isOutput($match[0])) ? $match[0] : '1';
		}, $text);
	}

	/**
	 * Reports whether the target of < is a file of the administrator, which the command does not write itself.
	 *
	 * @param Word $word The target.
	 *
	 * @return bool True when it is.
	 */
	private function isFixedFile(array $word): bool {
		return preg_match('/^\/(?!(?:dev|proc)\/(?!null$))(?!.*\.\.)[\w.\/-]+$/D', $word['text']) && substr_count($this->command, basename($word['text'])) === 1;
	}

	/**
	 * Refuses a tag right behind an escape character, which would apply to the reference.
	 *
	 * @param string $s The text.
	 * @param int    $i The offset of the escape character.
	 *
	 * @return void
	 */
	private function checkEscape(string $s, int $i): void {
		if (substr($s, $i + 1, 1) === "\x01" && $this->tagAt($s, $i + 1) !== '') {
			$this->fail('position');
		}
	}

	/**
	 * Leaves out the THOLD_ variables that hold a number or a word of Thold itself.
	 *
	 * @param string $text The text.
	 *
	 * @return string The text without them.
	 */
	private function withoutNumbers(string $text): string {
		return (string) preg_replace('/\$(?:(?!' . self::TEXT_VARIABLES . '\b)THOLD_\w+|\{(?!' . self::TEXT_VARIABLES . '\b)THOLD_\w+\})/', '', $text);
	}

	/**
	 * Reports whether the shell expands something in a text.
	 *
	 * @param string $text The text, as it stands outside single quotes.
	 *
	 * @return bool True when the result can hold text that is not in the command.
	 */
	private function expands(string $text): bool {
		$text = $this->withoutNumbers((string) preg_replace('/\\\\./s', '', $text));

		if (!$this->tagged && $this->follows) {
			// A variable that the command does not set comes from the administrator, and one that it sets is followed
			$text = (string) preg_replace_callback('/\$(?:([A-Za-z_]\w*)(?!\w|\[)|\{([A-Za-z_]\w*)\})/', fn (array $match): string => isset($this->names[$match[1] . ($match[2] ?? '')]) || isset($this->outputs[$match[1] . ($match[2] ?? '')]) || preg_match('/^' . self::TEXT_VARIABLES . '$/', $match[1] . ($match[2] ?? '')) ? $match[0] : '', $text);
		}

		return (bool) preg_match('/[$`]/', $text);
	}

	/**
	 * Shortens each mark to the one character that TholdCommandPolicy looks for.
	 *
	 * @param string $text The text.
	 *
	 * @return string The text with "\x01" in place of each mark.
	 */
	private function plainMarks(string $text): string {
		return strtr($text, array_fill_keys(array_keys($this->values), "\x01"));
	}

	/**
	 * @param array<int, Word> $words The words of a command so far.
	 *
	 * @return bool True when only words such as if and ! stand in front of the next word.
	 */
	private function startsCommand(array $words): bool {
		return array_diff(array_column($words, 'text'), ['if', 'then', 'elif', 'else', 'do', 'while', 'until', '!', '{', 'time', '-p', '--']) === [];
	}

	/**
	 * Checks the target of a redirection. A value can hold a path, and bash expands the word behind
	 * >& a second time. Text behind <<< is only text.
	 *
	 * @param string $target The redirection.
	 * @param Word   $word   The word behind it.
	 *
	 * @return void
	 */
	private function checkTarget(string $target, array $word): void {
		$copies = str_contains($target, '&');

		if ($target === '<<<' || (!$copies && preg_match('/^[<>]\(/', $word['text']))) {
			return;
		}

		if ($word['tag'] || $word['variable'] || ($copies && $this->follows && ($word['raw'] || $this->isOutput($word['text'])))) {
			$this->fail('position');
		}
	}

	/**
	 * Checks an expansion in braces, where an index and an offset are calculated, and where some
	 * operators expand the value again.
	 *
	 * @param string $text The expansion, from its opening bracket on.
	 *
	 * @return void
	 */
	private function checkExpansion(string $text): void {
		$value = $this->valuePattern();

		if ($this->follows && preg_match('/^\{(?:!' . $value . '|\(.*' . $value . '|' . $value . '@P|[!#]?(?:\w*|[@*])(?:\[|:(?![-=?+])).*' . $value . '|(?=.*' . $value . ').*(?:`|\$[(\[]|\$\{\w*[^\w}]))/s', $text)) {
			$this->fail('position');
		}
	}

	/**
	 * Checks a word of a [[ ]] expression, where some operators calculate and others match patterns.
	 *
	 * @param Word      $word The word.
	 * @param Word|null $last The word in front of it.
	 *
	 * @return void
	 */
	private function checkConditional(array $word, ?array $last): void {
		$numbers = '/^-(?:eq|ne|lt|le|gt|ge|v|R|t)$/';

		if (($last !== null && preg_match($numbers, $word['text']) && ($last['variable'] || $last['named'])) ||
			(preg_match($numbers, $last['text'] ?? '') && ($word['variable'] || $word['named']))) {
			$this->fail('position');
		}

		// Without quotes around it, the index of an array is calculated
		if (($last !== null && preg_match($numbers, $word['text']) && str_contains($last['text'], '[')) || (preg_match($numbers, $last['text'] ?? '') && str_contains($word['text'], '['))) {
			$this->failWithValues('position');
		}

		if ($word['tag'] || ($this->tagged && ($word['variable'] || isset($this->names[$word['text']])))) {
			$this->fail('position');
		} elseif (preg_match('/^-(?:eq|ne|lt|le|gt|ge|v|R)$/', $word['text']) && $this->calculates('x')) {
			$this->failWithValues('position');
		}
	}

	/**
	 * Checks a simple command.
	 *
	 * @param array<int, Word> $words Its words.
	 * @param bool             $known Whether its input is followed: a here-document, or text without a value.
	 *
	 * @return void
	 */
	private function checkWords(array $words, bool $known): void {
		if ($words[0]['text'] === '[[') {
			return;
		}

		foreach ($words as $key => $word) {
			if (preg_match('/^(\w+)\+?=(.*)$/s', $word['text'], $match)) {
				$this->noteVariable($match[1], $match[2], $word);

				if ($this->tagged && preg_match('/^(?:THOLD_|\w+\+?=THOLD_)/', $word['text'])) {
					$this->fail('stored');
				}
			}

			if (preg_match('/^\w+\[(.*?)\]*\+?=/s', $word['text'], $match) && $this->calculates($match[1])) {
				$this->failWithValues('position');
			}

			if ($this->follows && in_array($word['text'], ['read', 'mapfile', 'readarray', 'getopts', 'printf'], true)) {
				$this->noteInput($word['text'], array_slice($words, $key + 1));
			}

			if (in_array($word['text'], ['for', 'select'], true) && ($words[$key + 2]['text'] ?? '') !== 'in') {
				if ($this->arguments && preg_match('/^\w+$/', $words[$key + 1]['text'] ?? '')) {
					// Without a list the loop takes the arguments of the shell
					$this->names[$words[$key + 1]['text']] ??= false;
				}

				if (($words[$key + 2]['text'] ?? '') === 'do') {
					$this->failWithValues('stored');
				}
			}

			$list = $key > 2 && preg_grep('/^for$/', array_column(array_slice($words, 0, $key - 2), 'text')) !== [];

			if ($list && preg_match('/[*?\[]/', $word['text'])) {
				// The name of a file can be a value as well
				$word['tag'] = true;
				$word['raw'] = (bool) preg_match('/^[*?\[]/', $word['text']);
			}

			if (!$word['tag'] && !$word['variable'] && ($this->tagged || !$word['named'])) {
				continue;
			}

			for ($start = 0; $start < $key; $start++) {
				if ($words[$start]['text'] === 'for' && preg_match('/^\w+$/', $words[$start + 1]['text'])) {
					$this->noteVariable($words[$start + 1]['text'], $word['text'], $word);
				} elseif ($words[$start]['text'] === 'set') {
					$this->arguments = true;
				}
			}
		}

		$policy = new TholdCommandPolicy($this->tagged, $this->codeProblem(...), false, $this->follows, $known);

		$policy->check($words);

		if ($policy->problem() !== '') {
			$this->fail($policy->problem());
		}

		$this->spaces    += $policy->spaces();
		$this->addresses += $policy->addresses();

		$this->reads_input = $this->reads_input || $policy->readsInput();
	}

	/**
	 * Checks code that another shell of the command runs, with values in its arguments.
	 *
	 * @param string $code The code.
	 *
	 * @return string Its problem, or ''.
	 */
	private function codeProblem(string $code): string {
		$inner            = clone $this;
		$inner->arguments = $this->follows;

		$inner->scanAll($code);

		return $inner->problem;
	}

	/**
	 * Notes the variables that read, getopts or printf -v fills with text that can hold a value.
	 *
	 * @param string           $name  The command.
	 * @param array<int, Word> $words Its arguments.
	 *
	 * @return void
	 */
	private function noteInput(string $name, array $words): void {
		$names = ['REPLY', 'MAPFILE', ...array_column($words, 'text')];

		if ($name === 'getopts') {
			$names = $this->arguments ? ['OPTARG'] : [];
		} elseif ($name === 'printf') {
			$names = preg_match('/^-v(.*)$/', $words[0]['text'] ?? '', $match) ? [$match[1] !== '' ? $match[1] : ($words[1]['text'] ?? '')] : [];
		}

		foreach ($names as $variable) {
			if (preg_match('/^[A-Za-z_]\w*$/', $variable)) {
				$this->names[$variable] = true;
			}
		}
	}

	/**
	 * Notes what a variable of the shell holds.
	 *
	 * @param string $name  Its name.
	 * @param string $value The text that the command gives it.
	 * @param Word   $word  The word with that text.
	 *
	 * @return void
	 */
	private function noteVariable(string $name, string $value, array $word): void {
		// The name of such a variable is enough where the shell calculates
		if ($word['tag'] || $word['variable'] || ($this->tagged ? $word['raw'] : $this->follows && preg_match('/' . $this->valuePattern() . '/', $value))) {
			$this->names[$name] = ($this->names[$name] ?? false) || $word['raw'];
		}

		if ($this->isOutput($value)) {
			$this->outputs[$name] = true;
		}

		$this->numbers[$name] = ($this->numbers[$name] ?? true) && !$word['tag'] && preg_match('/^(?:-?\d+|\$\(\(.*\)\))$/', $value) === 1;
	}

	/**
	 * Replaces the tags of a command that cmd.exe runs.
	 *
	 * @param string $s The command.
	 *
	 * @return string The command with its tags replaced.
	 */
	private function scanWindows(string $s): string {
		// cmd.exe inserts the text of a variable before it reads the command
		if (preg_match('/%' . self::TEXT_VARIABLES . '[%:]/i', $s)) {
			$this->fail('variable');
		}

		$s = (string) preg_replace('/' . self::NUMBER_END . '(?=[<>])/', ' ', $s);

		if ($this->tagged) {
			$this->checkWindowsPrograms($s);
			$this->checkWindowsQuotes(str_replace(self::NUMBER_END, '', $s));
		}

		$place  = 0;

		$out    = '';
		$quoted = false;
		$name   = '';
		$named  = false;
		$length = strlen($s);

		for ($i = 0; $i < $length;) {
			$c    = $s[$i];
			$mark = $c === "\x01" ? $this->tagAt($s, $i) : '';

			if ($mark !== '') {
				$i += strlen($mark);

				if (!$named) {
					$this->fail('program');
				}

				$out .= $this->windowsValue($mark, $this->spaces[$place++] ?? null, $quoted);

				continue;
			}

			if ($c === '"') {
				$quoted = !$quoted;
			} elseif ($c === '^' && !$quoted) {
				$this->checkEscape($s, $i);

				$out .= $c;
				$c    = substr($s, ++$i, 1);
			} elseif (!$quoted && strpos("&|(\r\n", $c) !== false) {
				$name  = '';
				$named = false;
			} elseif (!$quoted && ($c === ' ' || $c === "\t")) {
				$named = $named || $name !== '';
			} elseif (!$named && $c !== '@') {
				$name .= $c;
			}

			$out .= $c;
			$i++;
		}

		return $out;
	}

	/**
	 * Refuses a command that names a program which reads its command line, or its input, as code.
	 *
	 * @param string $s The command, with at least one tag.
	 *
	 * @return void
	 */
	private function checkWindowsPrograms(string $s): void {
		preg_match_all('/\d(?=[<>])|((?:"[^"]*(?:"|$)|\^.|[^\s"^|&()<>])+?(?=\d?[<>]|[\s|&()]|$))|([|&()\r\n])|[<>]/s', $s, $match, PREG_SET_ORDER);

		$commands = [[]];
		$target   = false; // the next word is the file of a redirection
		$place    = 0;

		foreach ($this->values as $mark => $value) {
			$texts[$mark] = $this->windowsText($mark);
		}

		// The marks in the order in which they stand in the command
		preg_match_all('/\x01[A-Z0-9_]+\x01/', $s, $marks);

		foreach ($marks[0] as $mark) {
			$this->order[] = ($texts[$mark] ?? '') === '' ? null : 0;
		}

		foreach ($match as $token) {
			$text = $token[1] ?? '';

			if ($text === '' || $target) {
				$target = $text === '' && !isset($token[2]);

				if (isset($token[2])) {
					$commands[] = [];
				}

				continue;
			}

			$word = str_replace(['"', self::NUMBER_END], '', $this->plainMarks((string) preg_replace('/\^(.)/', '$1', $text)));

			[$leads, $raw] = $this->readStart($word, $place, preg_match('/^"?(-[\d.]+)' . self::NUMBER_END . '/', $text, $match) ? strlen($match[1]) : 0);

			$place += substr_count($word, "\x01");

			$commands[array_key_last($commands)][] = [
				'text'     => $word,
				'tag'      => str_contains($word, "\x01"),
				'variable' => false,
				'expands'  => (bool) preg_match('/%[^%]+%/', $word),
				'vanishes' => (bool) preg_match('/^(?:%[^%]+%|\x01)$/', $text),
				'brace'    => false,
				'raw'      => $raw,
				'leads'    => $leads,
				'split'    => false,
				'named'    => false,
				'place'    => 0
			];
		}

		foreach ($commands as $words) {
			$policy = new TholdCommandPolicy(true, fn (string $code): string => 'code', true);

			$policy->check($words);

			if ($policy->problem() !== '') {
				$this->fail($policy->problem());
			}

			$this->spaces += $policy->spaces();
		}
	}

	/**
	 * Refuses quotes that cmd.exe and the C library of a program read in different ways. cmd.exe
	 * knows ^" outside quotes, and a program knows \" and "" inside them.
	 *
	 * @param string $s The command, with at least one tag.
	 *
	 * @return void
	 */
	private function checkWindowsQuotes(string $s): void {
		$quoted = false;
		$length = strlen($s);

		// Whether a quote stands at an offset, or a tag that gets quotes around its value
		$is_quote = function (int $offset) use ($s, &$quoted): bool {
			return substr($s, $offset, 1) === '"' || (!$quoted && $this->tagAt($s, $offset) !== '');
		};

		for ($i = 0; $i < $length; $i++) {
			$mark = $s[$i] === "\x01" ? $this->tagAt($s, $i) : '';

			if ($mark !== '') {
				$i += strlen($mark) - 1;

				$joined = !$quoted && $is_quote($i + 1);
			} elseif ($s[$i] === '\\') {
				$count = strspn($s, '\\', $i);
				$i += $count - 1;

				$joined = $count % 2 === 1 && $is_quote($i + 1);
			} elseif ($s[$i] === '^' && !$quoted) {
				// The backslash behind it still counts for the program
				$joined = substr($s, $i + 1, 1) === '"';
				$i += (int) (substr($s, $i + 1, 1) !== '\\');
			} elseif ($s[$i] === '"') {
				$closes = $quoted;
				$quoted = !$quoted;
				$joined = $closes && $is_quote($i + 1);
			} else {
				$joined = false;
			}

			if ($joined) {
				$this->fail('quotes');
			}
		}

		if ($quoted) {
			$this->fail('quotes');
		}
	}

	/**
	 * @param string $mark The mark of a tag.
	 *
	 * @return string Its value with a "_" for each character that is not known to be safe. Some programs
	 *                turn other signs, such as a wide quote, into a plain one.
	 */
	private function windowsText(string $mark): string {
		$value = (string) $this->values[$mark];

		return (string) (preg_replace('/[^\p{Lu}\p{Ll}\p{Lo}\p{Mn}\p{Mc}\p{Nd} ._:\/@+#,-]/u', '_', $value) ?? preg_replace('/[^A-Za-z0-9 ._:\/@+#,-]/', '_', $value));
	}

	/**
	 * @param string   $mark   The mark of a tag.
	 * @param int|null $option See withSpace(), null when the value cannot be an option.
	 * @param bool     $quoted Whether the tag stands inside double quotes.
	 *
	 * @return string The value as cmd.exe text.
	 */
	private function windowsValue(string $mark, ?int $option, bool $quoted): string {
		$this->placed++;

		$value = $this->windowsText($mark);

		if ($value === '') {
			return '';
		}

		$value = $option === null ? $value : $this->withSpace($value, $option);

		return $quoted ? $value : '"' . $value . '"';
	}
}
