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
 * Decides whether the programs of a trigger command read a replacement value as code.
 *
 * It knows the options of the usual shells, interpreters and of commands such as sudo that start
 * another program. An option it does not know counts as a problem, because the program or the code
 * could then stand somewhere else.
 *
 * A word is an array: text, the word without its quotes and with "\x01" for a value; tag, whether a
 * value stands in it; variable, whether it uses a THOLD_ variable that holds text; expands, whether
 * the shell expands something in it; vanishes, whether it is no word at all when what it expands is
 * empty; brace, whether a list in braces makes more words of it; leads, the values that can stand at
 * its start, or behind the = of NAME=; raw, whether text can stand there whose start is not known;
 * split, whether the shell splits a THOLD_ variable in it into words; named, whether it has the name
 * of a variable that holds a value; place, the number of values in front of it in the command.
 *
 * @phpstan-type Word array{text: string, tag: bool, variable: bool, expands: bool, vanishes: bool, brace: bool, raw: bool, leads: array<int, int>, split: bool, named: bool, place: int}
 */
class TholdCommandPolicy {
	private const RESERVED_WORDS = ['if', 'then', 'elif', 'else', 'fi', 'do', 'done', 'while', 'until', 'esac', '!', '{', '}', 'time'];

	/** Variables that change which code runs, or that the shell calculates with. */
	private const CODE_VARIABLES = '/^(?:PATH|CDPATH|HOME|PWD|OLDPWD|ENV|IFS|PS4|SHELL|SHELLOPTS|RANDOM|SECONDS|LINENO|OPTIND|HISTCMD|SRANDOM|EPOCH\w+|PROMPT_COMMAND|BASH\w*|LD_\w+|DYLD_\w+|PERL\w+|PYTHON\w+|RUBY\w+|GEM_\w+|NODE_\w+|LUA_\w+|R_(?:PROFILE|ENVIRON|HOME|LIBS|DEFAULT)\w*|PHPRC|PHP_INI_SCAN_DIR|JAVA_(?:TOOL_OPTIONS|OPTS|HOME)|_JAVA_\w+|JDK_\w+|GIT_(?:SSH|EDITOR|SEQUENCE|PAGER|ASKPASS|EXTERNAL|PROXY|CONFIG|EXEC|DIR|WORK|TEMPLATE|COMMON)\w*|SSH_ASKPASS\w*|TAR_OPTIONS|RSYNC_\w+|COLUMNS|LINES|TMOUT|P?PID|E?[UG]ID|KSH\w+|USER_ID|PGRP|JOBMAX|FUNCNEST|HISTSIZE|SAVEHIST|KEYTIMEOUT|LISTMAX|MAILCHECK|SHLVL|ERRNO|TTYIDLE|TRY_BLOCK_\w+|LESS\w*|PAGER|MANPAGER|EDITOR|VISUAL|BROWSER|AWK\w+|GREP_\w+|MAILRC|MAILX\w*)\+?=/';

	/** Shell commands that store text, start a function or run something later. */
	private const STORING_COMMANDS = [
		'read', 'mapfile', 'readarray', 'getopts', ...self::UNFOLLOWED_COMMANDS
	];

	/** The ones among them that Thold does not follow with any value, among them words of zsh and ksh. */
	private const UNFOLLOWED_COMMANDS = [
		'function', 'coproc', 'select', 'alias', 'let', 'compgen', 'complete', 'bind', 'enable', 'jobs', 'fc', 'hash',
		'foreach', 'repeat', 'nocorrect', 'noglob', 'emulate', 'functions', 'autoload', 'vared', 'sched', 'zle', 'zmodload', 'zparseopts', 'zformat', 'zstyle', 'zpty', 'enum', 'namespace'
	];

	/** Commands that start a program somewhere else, often a shell that they find in their arguments. */
	private const LAUNCHERS = ['docker', 'podman', 'nerdctl', 'kubectl', 'oc', 'lxc', 'lxc-attach', 'machinectl', 'ip', 'docker-compose', 'podman-compose', ...self::DIRECT_LAUNCHERS];

	/** The ones among them that take the program as their first argument. */
	private const DIRECT_LAUNCHERS = ['systemd-run', 'strace', 'ltrace', 'unbuffer', 'sshpass', 'caffeinate', 'firejail', 'proot', 'fakeroot'];

	/** Options of these commands without a value, and with one in the next word. */
	private const LAUNCHER_FLAGS  = '/^(?:-[ditqPTfS]+|--[\w-]+=.*|--(?:rm|detach|interactive|stdin|tty|privileged|init|read-only|quiet|no-healthcheck|no-deps|scope|collect|pty|pipe|wait|no-block))$/s';
	private const LAUNCHER_VALUES = '/^(?:-[dit]*[euwvpnhmlaco]|--(?:env|user|workdir|volume|publish|name|network|namespace|entrypoint|env-file|hostname|memory|cpus|label|restart|platform|mount|device|add-host|dns|net|gpus|shm-size|tmpfs|ulimit|cap-add|cap-drop|security-opt|log-driver|log-opt|pull|container|context|image|unit|property|uid|gid|file))$/';

	/** Modules of Python that take code as an argument. */
	private const CODE_MODULES = ['timeit', 'pdb', 'trace', 'cProfile', 'profile', 'code', 'IPython'];

	/**
	 * Programs with an option that is followed by a command or the name of a file with settings: code.
	 * They also look for options behind their other arguments, so a value must not stand at the start
	 * of one, except behind an option in values, which takes any text, or behind -- when dashes is set.
	 */
	private const COMMAND_OPTIONS = [
		'rsync'    => ['code' => '/^(?:-\w*e|--rsh|--rsync-path)/', 'values' => '--(?:exclude|include)', 'dashes' => true],
		'scp'      => ['code' => '/^-[oSF]/', 'dashes' => true],
		'sftp'     => ['code' => '/^-[oSFbD]/', 'dashes' => true],
		'git'      => ['code' => '/^(?:-c|-O|--(?:config-env|exec|upload-pack|receive-pack|open-files-in-pager))/', 'values' => '-[aqsSnv]*m|-[bB]|--(?:message|grep|author|date|since|until)', 'dashes' => true],
		'mutt'     => ['code' => '/^-\w*[eF]/', 'values' => '-[sbc]', 'dashes' => true],
		'zip'      => ['code' => '/^(?:-TT|--unzip-command)/', 'dashes' => true],
		'nc'       => ['code' => '/^-\w*[ce]/', 'dashes' => true],
		'ncat'     => ['code' => '/^(?:-\w*[ce]|--(?:exec|sh-exec|lua-exec))/', 'dashes' => true],
		'tar'      => ['code' => '/^(?:-\w*[IF]|--(?:checkpoint-action|use-compress-program|to-command|rsh-command|rmt-command|info-script|new-volume-script))/', 'values' => '-C|--(?:exclude|directory)', 'dashes' => true],
		'wget'     => ['code' => '/^(?:-\w*e|--execute|--config|--use-askpass)/', 'values' => '-[cnqvSN]*U|--(?:user-agent|post-data|header|referer)', 'dashes' => true],
		'mail'     => ['values' => '-[Evni]*[sbc]'],
		'mailx'    => ['values' => '-[Evni]*[sbc]'],
		'sendmail' => ['values' => '-[fF]']
	];

	/**
	 * The options of curl that take text: any text, text that names a file when it starts with @, and
	 * text that names a file when it has no =. The others name a file, or are not known.
	 */
	private const CURL_TEXTS = [
		'any'    => ['A', 'e', 'm', 'r', 'u', 'U', 'X', 'user-agent', 'referer', 'max-time', 'connect-timeout', 'retry', 'range', 'user', 'proxy-user', 'oauth2-bearer', 'request', 'data-raw', 'form-string', 'mail-from', 'mail-rcpt', 'resolve', 'connect-to'],
		'data'   => ['d', 'H', 'data', 'data-ascii', 'data-binary', 'json', 'header', 'proxy-header'],
		'equals' => ['b', 'cookie', 'data-urlencode', 'url-query', 'variable']
	];

	/** The letters of curl with a value, and the usual long options without one. */
	private const CURL_VALUES = 'AbcCdDeEFhHKmoPQrtTuUwxXyYz';
	private const CURL_FLAGS  = ['anyauth', 'basic', 'compressed', 'digest', 'fail', 'fail-with-body', 'get', 'globoff', 'head', 'include', 'insecure', 'ipv4', 'ipv6', 'location', 'negotiate', 'no-buffer', 'no-keepalive', 'no-progress-meter', 'ntlm', 'path-as-is', 'retry-all-errors', 'retry-connrefused', 'show-error', 'silent', 'ssl', 'ssl-reqd', 'tlsv1.2', 'tlsv1.3', 'http1.1', 'http2', 'verbose'];

	/** Commands that only print, send or compare their arguments. */
	private const PLAIN_COMMANDS = [
		'echo', 'logger', 'cat', 'tee', 'touch', 'true', 'false', 'grep', 'snmptrap', 'for', 'case', 'select', 'set', 'cd'
	];

	/** Commands that read every argument as code. */
	private const CODE_COMMANDS = [
		'eval', 'trap', 'rsh', 'remsh', 'watch', 'parallel', 'sqlite', 'script', 'sg', 'newgrp', 'tmux', 'screen', 'socat', 'plink', 'pdsh',
		'cmd', 'wsl', 'forfiles', 'mshta', 'wmic', 'cscript', 'wscript', 'clush', 'pssh', 'dsh', 'mosh', 'autossh', 'salt', 'ansible', 'start-stop-daemon', 'xterm', 'deno', 'bun', 'julia', 'groovy', 'ts-node', 'emacs', 'sqlplus', 'sqlcmd', 'cqlsh', 'mysqlsh', 'gnuplot', 'mongo', 'mongosh', 'telnet', 'ftp', 'lftp', 'dc', 'bc', 'ed', 'ex', 'vi', 'vim', 'gdb', 'expect', 'tclsh', 'osascript', 'make', 'm4',
		'ansible-playbook', 'ansible-console', 'influx', 'isql', 'octave', 'winexe'
	];

	/** The ones among them, and others, that read their input as code. */
	private const INPUT_COMMANDS = ['cmd', 'wsl', 'redis-cli', 'sqlplus', 'sqlcmd', 'cqlsh', 'mysqlsh', 'nsenter', 'unshare', 'crontab', 'ftp', 'lftp', 'sftp', 'gnuplot', 'mongo', 'mongosh', 'parallel', 'sqlite', 'at', 'batch', 'xargs', 'newgrp', 'sg', 'dc', 'bc', 'ed', 'ex', 'vi', 'vim', 'gdb', 'expect', 'tclsh', 'm4', 'influx', 'isql', 'nsupdate', 'octave', 'vtysh'];

	/** Shell commands that read a variable name, which can hold an expression, from an argument. */
	private const NAME_COMMANDS = ['declare', 'typeset', 'local', 'export', 'readonly', 'unset', 'wait'];

	/** Shell commands that calculate with their arguments in some shells. */
	private const NUMBER_COMMANDS = ['exit', 'bye', 'logout', 'return', 'break', 'continue', 'shift', 'repeat', 'limit', 'ulimit', 'integer', 'float', 'nameref'];

	private const SHELL_OPTIONS = [
		'flags' => 'abefhiklmnprtuvxBCDEHPT', 'values' => 'oO', 'code' => 'c', 'input' => 's', 'signs' => '-+',
		'long'  => ['login', 'noprofile', 'norc', 'posix', 'restricted', 'verbose'], 'last' => true
	];

	/**
	 * Interpreters. flags are the options without a value, values the ones with a value, code the ones
	 * followed by code, file the ones followed by a script, input the ones that make the program read
	 * code from its input. With last, nothing behind the code is an option.
	 */
	private const INTERPRETERS = [
		'sh'      => self::SHELL_OPTIONS, 'bash' => self::SHELL_OPTIONS, 'rbash' => self::SHELL_OPTIONS,
		'dash'    => self::SHELL_OPTIONS, 'ash' => self::SHELL_OPTIONS, 'ksh' => self::SHELL_OPTIONS,
		'mksh'    => self::SHELL_OPTIONS, 'zsh' => self::SHELL_OPTIONS, 'csh' => self::SHELL_OPTIONS,
		'tcsh'    => self::SHELL_OPTIONS, 'fish' => self::SHELL_OPTIONS, 'lksh' => self::SHELL_OPTIONS,
		'yash'    => self::SHELL_OPTIONS, 'posh' => self::SHELL_OPTIONS, 'bash-static' => self::SHELL_OPTIONS,
		'php'     => ['flags' => 'CHnqe', 'values' => 'cd', 'code' => 'rBRE', 'file' => 'fF'],
		'python'  => ['flags' => 'bBdEIOqsSuvx23', 'values' => 'WX', 'code' => 'c', 'file' => 'm', 'last' => true],
		'perl'    => ['flags' => 'acglnpsStTuUwWX0123456789', 'values' => 'I', 'attached' => 'MmFi', 'code' => 'eE'],
		'ruby'    => ['flags' => 'alnpsSwW0123456789', 'values' => 'Ir', 'attached' => 'FKi', 'code' => 'e'],
		'lua'     => ['flags' => 'E', 'values' => 'l', 'code' => 'e'],
		'luajit'  => ['flags' => 'E', 'values' => 'ljO', 'code' => 'e'],
		'node'    => ['flags' => '', 'values' => 'r', 'code' => 'ep', 'long' => ['no-warnings', 'no-deprecation']],
		'nodejs'  => ['flags' => '', 'values' => 'r', 'code' => 'ep', 'long' => ['no-warnings', 'no-deprecation']],
		'Rscript' => ['flags' => '', 'code' => 'e', 'long' => ['vanilla', 'no-save', 'no-restore', 'no-init-file', 'slave', 'verbose']]
	];

	private const SHELLS = ['sh', 'bash', 'rbash', 'dash', 'ash', 'ksh', 'mksh', 'zsh', 'csh', 'tcsh', 'fish', 'lksh', 'yash', 'posh', 'bash-static'];

	/**
	 * Commands that start the command in their arguments. skip is the number of arguments in front of it.
	 */
	private const WRAPPERS = [
		'sudo'     => [
			'flags'       => 'AbEHknPS', 'values' => 'aCcDghpRrtTUu',
			'long'        => ['non-interactive', 'set-home', 'stdin', 'background', 'preserve-env', 'reset-timestamp'],
			'long_values' => ['user', 'group', 'host', 'prompt', 'chdir', 'chroot', 'role', 'type', 'close-from', 'command-timeout']
		],
		'doas'     => ['flags' => 'nL', 'values' => 'uCa'],
		'env'      => ['flags' => 'i0v', 'values' => 'uC', 'long' => ['ignore-environment', 'null', 'debug'], 'long_values' => ['unset', 'chdir']],
		'pkexec'   => ['long' => ['disable-internal-agent'], 'long_values' => ['user']],
		'gosu'     => ['skip' => 1],
		'su-exec'  => ['skip' => 1],
		'nohup'    => [],
		'nice'     => ['flags' => '0123456789', 'values' => 'n', 'long_values' => ['adjustment']],
		'ionice'   => ['flags' => 't', 'values' => 'cn', 'long' => ['ignore'], 'long_values' => ['class', 'classdata']],
		'time'     => ['flags' => 'pvaq', 'values' => 'fo', 'long' => ['portability', 'verbose', 'append', 'quiet'], 'long_values' => ['format', 'output']],
		'timeout'  => ['flags' => 'fpv', 'values' => 'ks', 'long' => ['foreground', 'preserve-status', 'verbose'], 'long_values' => ['kill-after', 'signal'], 'skip' => 1],
		'setsid'   => ['flags' => 'cfw', 'long' => ['ctty', 'fork', 'wait']],
		'exec'     => ['flags' => 'cl', 'values' => 'a'],
		'command'  => ['flags' => 'p'],
		'builtin'  => [],
		'busybox'  => [],
		'stdbuf'   => ['values' => 'ioe', 'long_values' => ['input', 'output', 'error']],
		'chroot'   => ['long' => ['skip-chdir'], 'long_values' => ['userspec', 'groups'], 'skip' => 1],
		'flock'    => [
			'flags'       => 'sxenoFuv', 'values' => 'wE', 'skip' => 1,
			'long'        => ['shared', 'exclusive', 'nonblock', 'nb', 'no-fork', 'close', 'verbose', 'unlock'],
			'long_values' => ['timeout', 'wait', 'conflict-exit-code']
		],
		'taskset'  => ['flags' => 'ac', 'long' => ['all-tasks', 'cpu-list'], 'skip' => 1],
		'chrt'     => ['flags' => 'abfior', 'long' => ['all-tasks', 'batch', 'fifo', 'idle', 'other', 'rr'], 'skip' => 1],
		'setpriv'  => ['long' => ['no-new-privs', 'clear-groups', 'init-groups', 'keep-groups', 'reset-env']],
		'setarch'  => ['skip' => 1],
		'linux32'  => [],
		'linux64'  => [],
		'i386'     => [],
		'x86_64'   => [],
		'prlimit'  => [],
		'choom'    => ['values' => 'n'],
		'logsave'  => ['flags' => 'asv', 'skip' => 1],
		'xvfb-run' => ['flags' => 'a'],
		'chpst'    => ['flags' => 'v012P', 'values' => 'ubedonlLmpfcrt'],
		'cpulimit' => ['flags' => 'zfv', 'values' => 'l'],
		'runuser'  => ['values' => 'ugG', 'long_values' => ['user', 'group', 'supp-group']]
	];

	private const SSH_OPTIONS = ['flags' => '46AaCfgKkMnqTtVvXxYy', 'values' => 'BbcDEeFIiJLlmOoPpRSWw', 'skip' => 1];

	private const FILTERS = [
		'awk' => ['flags' => '', 'values' => 'vF', 'text_values' => true, 'code' => 'e', 'file' => 'f', 'long_values' => ['assign', 'field-separator']],
		'sed' => ['flags' => 'nErsuz', 'values' => 'l', 'attached' => 'i', 'code' => 'e', 'file' => 'f', 'long' => ['quiet', 'silent', 'regexp-extended', 'null-data', 'in-place']]
	];

	private const DATABASES = ['mysql' => '/^(?:-[ABNrstvfnqEH]*e|--execute)/', 'mariadb' => '/^(?:-[ABNrstvfnqEH]*e|--execute)/', 'psql' => '/^(?:-[AtXqxae]*c|--command)/',
		'smbclient'                       => '/^(?:-\w*[cM]|--(?:command|message))/', 'clickhouse-client' => '/^(?:-n?q|--query)/', 'clickhouse' => '/^(?:-n?q|--query)/'];

	private const CODE_LONG_OPTIONS = ['command', 'eval', 'execute', 'expression', 'print', 'run', 'source'];

	/** Commands that only print or compare text, so that nothing is lost when a value looks like an option. */
	private const TEXT_COMMANDS = ['echo', 'case', 'true', 'false'];

	private string $problem = '';

	/** @var array<int, int> See spaces(). */
	private array $spaces = [];

	/** @var array<int, true> See addresses(). */
	private array $addresses = [];

	private bool $reads_input = false;

	/**
	 * @param bool    $tagged  Whether a tag stands anywhere in the whole command.
	 * @param Closure $scan    Checks shell code that a program is given: takes the code, returns its problem or ''.
	 * @param bool    $windows Whether cmd.exe runs the command.
	 * @param bool    $follows Whether the whole command has a value or a THOLD_ variable that holds text.
	 * @param bool    $known   Whether the input of this command is a here-document or text without a value.
	 */
	public function __construct(private bool $tagged, private Closure $scan, private bool $windows = false, private bool $follows = true, private bool $known = false) {
	}

	/** @return string The first problem, one of thold_command_problem_text()'s keys, or ''. */
	public function problem(): string {
		return $this->problem;
	}

	/** @return array<int, int> The leads of the words where a program looks for options. */
	public function spaces(): array {
		return $this->spaces;
	}

	/** @return array<int, true> The places of the values in an address where brackets are a list. */
	public function addresses(): array {
		return $this->addresses;
	}

	/** @return bool True when a program of the command reads its input as code. */
	public function readsInput(): bool {
		return $this->reads_input;
	}

	/**
	 * Reports whether a word sets a variable.
	 *
	 * @param string $word The word.
	 *
	 * @return bool True for NAME=value.
	 */
	public static function isAssignment(string $word): bool {
		return (bool) preg_match('/^[A-Za-z_][A-Za-z0-9_]*\+?=/', $word);
	}

	/**
	 * Checks one simple command.
	 *
	 * @param array<int, Word> $words Its words, without redirections.
	 *
	 * @return void
	 */
	public function check(array $words): void {
		while ($words !== [] && !$words[0]['tag'] && in_array($words[0]['text'], self::RESERVED_WORDS, true)) {
			$last = array_shift($words)['text'];
		}

		$words = $this->windows ? $this->skipConditions($words, $last ?? '') : $this->skipAssignments($words);

		if ($words === []) {
			return;
		}

		if (($last ?? '') === 'time' && preg_match('/^-/', $words[0]['text'])) {
			// The program of that name, or the option -p of the shell
			$this->checkWrapper('time', $words);

			return;
		}

		$program = array_shift($words);

		if ($program['tag'] || $program['variable']) {
			$this->fail('program');

			return;
		}

		$name = $this->name($program['text']);

		foreach ($words as $word) {
			// A list in braces can turn into options, and into no word at all
			if ($word['brace'] && ($word['tag'] || $word['variable'] || $this->isListed($name))) {
				$this->failUnknown();
			}
		}

		if (!$this->tagged && $words === [] && preg_match('/^\w+\[\w+\]\+?=/', $program['text'])) {
			// It sets an element of an array
			return;
		}

		if ($this->follows && ($program['brace'] || ($name === '' && !preg_match('/^(?:\$(?:\w+|\{\w+\})|(?:\$\(|`)(?:which|command -v) [\w.\/-]+[)`])$/', $program['text'])))) {
			$this->fail('unknown');
		}

		if ($name === '') {
			// The program is known only when the command runs, and an empty variable makes the next word the program
			$this->failUnknown();
		} elseif (in_array($name, self::STORING_COMMANDS, true)) {
			if ($this->tagged || $this->hasValue($words) || ($this->follows && in_array($name, self::UNFOLLOWED_COMMANDS, true))) {
				$this->fail('stored');
			}
		} elseif ($this->windows && in_array($name, ['for', 'start', 'call'], true)) {
			// cmd.exe reads the rest a second time
			$this->checkCode($words);
		} elseif ($name === 'powershell' || $name === 'pwsh') {
			$this->checkPowerShell($words);
		} elseif ($name === 'for') {
			if (preg_match(self::CODE_VARIABLES, ($words[0]['text'] ?? '') . '=')) {
				$this->checkCode($words);
			}

			if ($this->tagged && ($words[1]['text'] ?? '') !== 'in') {
				$this->fail('stored');
			}

			foreach (array_slice($words, 2) as $word) {
				// The text is used later, as an argument of another command
				$this->spaces += $word['leads'];
			}
		} elseif (in_array($name, ['cd', 'chdir', 'pushd'], true)) {
			foreach ($words as $word) {
				if ($word['tag'] || $word['variable']) {
					$this->fail('program');
				}
			}
		} elseif ($name === 'command' && preg_match('/^-[vV]/', $words[0]['text'] ?? '')) {
			// It only prints where the program is
			return;
		} elseif ($name === 'runuser' && !preg_grep('/^(?:-u|--user)/', array_column($words, 'text'))) {
			$this->checkSwitchUser($words);
		} elseif (isset(self::WRAPPERS[$name])) {
			$this->checkWrapper($name, $words);
		} elseif ($name === 'find') {
			$this->checkFind($words);
		} elseif ($name === 'ssh' || $name === 'slogin') {
			$this->checkSsh($words);
		} elseif ($name === 'su') {
			$this->checkSwitchUser($words);
		} elseif (isset(self::INTERPRETERS[$name])) {
			$this->checkInterpreter($name, self::INTERPRETERS[$name], $words);
		} elseif (isset(self::FILTERS[$name])) {
			$this->checkFilter($name, $words);
		} elseif (isset(self::DATABASES[$name])) {
			$this->checkDatabase(self::DATABASES[$name], $words);
		} elseif (isset(self::COMMAND_OPTIONS[$name])) {
			$this->checkCommandOptions(self::COMMAND_OPTIONS[$name], $words);

			if ($name === 'sftp' || (in_array($name, ['mail', 'mailx'], true) && preg_grep('/^-\w*~/', array_column($words, 'text')))) {
				$this->readInput();
			}
		} elseif ($name === 'curl') {
			$this->checkCurl($words);
		} elseif ($name === 'jq') {
			$this->checkJq($words);
		} elseif ($name === '.' || $name === 'source') {
			$this->checkScript($words[0] ?? null);
			$this->keepArguments($words, false);
		} elseif (in_array($name, self::NAME_COMMANDS, true)) {
			$this->checkNames($words);
		} elseif (in_array($name, ['test', '['], true)) {
			$this->checkTest($words);
		} elseif ($name === 'printf') {
			$this->checkPrintf($words);
		} elseif ($name === 'print') {
			$this->checkPrint($words);
		} elseif (in_array($name, self::NUMBER_COMMANDS, true)) {
			if ($this->hasValue($words) || $this->hasName($words)) {
				$this->fail('position');
			}
		} else {
			if ($name === 'xargs') {
				$this->checkXargs($words);
			} elseif ((in_array($name, self::INPUT_COMMANDS, true) && ($name !== 'crontab' || ($words[0]['text'] ?? '') !== '-l')) || ($name === 'rrdtool' && ($words[0]['text'] ?? '') === '-')) {
				$this->readInput();
			}

			if (in_array($name, self::CODE_COMMANDS, true)) {
				$this->checkCode($words, true);
			} elseif (!in_array($name, self::PLAIN_COMMANDS, true)) {
				$this->checkUnknown($name, $words);
			}

			if (!in_array($name, self::TEXT_COMMANDS, true)) {
				$this->keepArguments($words, $name !== 'set' && !$this->windows && !in_array($name, self::LAUNCHERS, true), $name === 'grep' ? '/^-\w*e$/' : '/(?!)/', $name === 'set');
			}
		}
	}

	/**
	 * Reports whether the place of a word matters for a program, or the text that its options take.
	 *
	 * @param string $name The program.
	 *
	 * @return bool True when it does.
	 */
	private function isListed(string $name): bool {
		return isset(self::WRAPPERS[$name]) || isset(self::INTERPRETERS[$name]) || isset(self::FILTERS[$name]) || isset(self::DATABASES[$name]) || isset(self::COMMAND_OPTIONS[$name]) || in_array($name, ['curl', 'jq'], true) ||
			in_array($name, [...self::LAUNCHERS, ...self::CODE_COMMANDS, ...self::NAME_COMMANDS, 'find', 'ssh', 'slogin', 'su', 'runuser', 'printf', 'test', '[', '.', 'source', 'set', 'powershell', 'pwsh'], true);
	}

	/**
	 * Notes the arguments of a program that could be read as options.
	 *
	 * @param array<int, Word> $words  The arguments.
	 * @param bool             $dashes Whether the program reads no options behind --.
	 * @param string           $texts  Pattern of the options that take any text.
	 * @param bool             $names  Whether text behind NAME= counts as the start of an argument.
	 *
	 * @return void
	 */
	private function keepArguments(array $words, bool $dashes, string $texts = '/(?!)/', bool $names = false): void {
		$before = '';
		$closed = false; // directly behind --, where a word cannot be another program with its own options

		foreach ($words as $word) {
			$closed = $dashes && ($word['text'] === '--' || ($closed && ($word['leads'] !== [] || $word['raw'])));

			if (!$closed && !preg_match($texts, $before) && ($names || !self::isAssignment($word['text']))) {
				$this->spaces += $word['leads'];

				if ($word['raw']) {
					$this->fail('option');
				}
			}

			$before = $word['text'];
		}
	}

	/**
	 * Checks a shell command that takes names of variables. A name can hold an expression, and the
	 * options -i, -n, -a and -A make the shell read the value as one, as another name or as a list.
	 *
	 * @param array<int, Word> $words Its arguments.
	 *
	 * @return void
	 */
	private function checkNames(array $words): void {
		$options = $this->tagged || $this->hasValue($words) || $this->hasName($words) ? 'aAin' : 'in';

		if ($this->follows && preg_grep('/^-[A-Za-z]*[' . $options . ']/', array_column($words, 'text'))) {
			$this->fail('stored');
		}

		foreach ($words as $word) {
			$this->spaces += self::isAssignment($word['text']) ? $word['leads'] : [];

			if (!self::isAssignment($word['text'])) {
				$this->checkCode([$word]);

				if ($this->follows && str_contains($word['text'], '[')) {
					// The name of an element holds a calculation
					$this->fail('position');
				}
			} elseif (($word['tag'] || $word['variable'] || $word['named']) && preg_match(self::CODE_VARIABLES, $word['text'])) {
				$this->fail('program');
			}
		}
	}

	/**
	 * @param array<int, Word> $words Words of a command.
	 *
	 * @return bool True when a value stands in one of them.
	 */
	private function hasValue(array $words): bool {
		return array_filter($words, static fn (array $word): bool => $word['tag'] || $word['variable']) !== [];
	}

	/**
	 * @param array<int, Word> $words Words of a command.
	 *
	 * @return bool True when one of them has the name of a variable that holds a value.
	 */
	private function hasName(array $words): bool {
		return in_array(true, array_column($words, 'named'), true);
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
	 * Notes that a program reads its input as code. With a value anywhere in the command, the value
	 * could reach that input.
	 *
	 * @return void
	 */
	private function readInput(): void {
		$this->reads_input = true;

		if ($this->follows && !$this->known) {
			$this->fail('code');
		}
	}

	/**
	 * Checks xargs, which makes arguments of its input. That is safe only for a program that takes no code.
	 *
	 * @param array<int, Word> $words Its arguments.
	 *
	 * @return void
	 */
	private function checkXargs(array $words): void {
		while (preg_match('/^-(?:[0rtx]+|[nLPsdI])$|^-[nLPs]\d+$|^-I[{}%@]+$/', $words[0]['text'] ?? '')) {
			$option = array_shift($words)['text'];

			if (preg_match('/^-[nLPsdI]$/', $option)) {
				array_shift($words);
			}
		}

		$name = $this->name($words[0]['text'] ?? 'echo');

		if ($this->tagged || $name === '' || str_starts_with($name, '-') || $this->isListed($name) || in_array($name, [...self::STORING_COMMANDS, ...self::INPUT_COMMANDS], true)) {
			$this->readInput();
		}
	}

	/**
	 * Refuses a command whose program is not clear, when there is a value in the command.
	 *
	 * @return void
	 */
	private function failUnknown(): void {
		if ($this->tagged) {
			$this->fail('unknown');
		}
	}

	/**
	 * @param string $word The program as the command names it.
	 *
	 * @return string Its name without directory and version, or '' when the shell expands the name.
	 */
	private function name(string $word): string {
		if ($word === '.' || $word === '[') {
			return $word;
		}

		if ($this->windows) {
			// cmd.exe takes an option without a space in front of it, as in cmd.exe/c
			$word = str_replace('\\', '/', strtolower(ltrim($word, '@')));
			$word = (string) preg_replace('/((?:^|\/)cmd|\.(?:exe|com|cmd|bat))[\/;,=].*$/', '$1', $word);
		}

		$name = basename($word);
		$name = (string) preg_replace('/\.(?:exe|com|cmd|bat)$/i', '', $name);

		if ($this->windows && str_contains($name, '%')) {
			return '';
		}

		// The shell makes the name from the rest: a variable, a pattern, a list in braces or an element of an array
		if (preg_match('/[$`\x01*?\[{(]/', $name)) {
			return '';
		}

		if (in_array($name, self::CODE_COMMANDS, true) || isset(self::WRAPPERS[$name])) {
			// Such as m4 and linux64, where the number is no version
			return $name;
		}

		$name = (string) preg_replace('/(?<=[a-z])[-.]?\d+(?:\.\d+)*$/', '', $name);

		$name = (string) preg_replace('/\d*-(?:dbg|cli|cgi)$/', '', $name);

		return ['py' => 'python', 'rscript' => 'Rscript', 'pypy' => 'python', 'ipython' => 'python', 'gawk' => 'awk', 'mawk' => 'awk', 'nawk' => 'awk', 'gsed' => 'sed'][$name] ?? $name;
	}

	/**
	 * @param array<int, Word> $words The words of a command.
	 *
	 * @return array<int, Word> The words from the program on.
	 */
	private function skipAssignments(array $words): array {
		while ($words !== [] && self::isAssignment($words[0]['text'])) {
			$this->spaces += $words[0]['leads'];

			if (($words[0]['tag'] || $words[0]['variable'] || $words[0]['named']) && preg_match(self::CODE_VARIABLES, $words[0]['text'])) {
				$this->fail('program');
			}

			array_shift($words);
		}

		return $words;
	}

	/**
	 * Checks words that are read as code.
	 *
	 * @param array<int, Word> $words The words.
	 * @param bool             $shell Whether a shell reads them.
	 *
	 * @return void
	 */
	private function checkCode(array $words, bool $shell = false): void {
		foreach ($words as $word) {
			if ($word['tag'] || $word['variable'] || ($this->follows && $word['expands'])) {
				$this->fail('code');
			}
		}

		if ($shell && $this->problem === '') {
			$problem = ($this->scan)(implode(' ', array_column($words, 'text')));

			if ($problem !== '') {
				$this->fail($problem);
			}
		}
	}

	/**
	 * Checks the name of a script. A name that is made when the command runs, or that stands for the
	 * input or an open file, can lead to a value.
	 *
	 * @param Word|null $word The name.
	 *
	 * @return void
	 */
	private function checkScript(?array $word): void {
		if ($word === null) {
			return;
		}

		if ($word['tag'] || $word['variable']) {
			$this->fail('code');
		} elseif (preg_match('/^(?:-$|\/dev\/|\/proc\/)|\.\.\/|(?:^|\/)stdin$|[<>]\(|\$\(|`/', $word['text']) || ($word['expands'] && !str_contains($word['text'], '/'))) {
			$this->readInput();
		}
	}

	/**
	 * Reads the options of a program.
	 *
	 * @param array<string, mixed> $known The options it has, see INTERPRETERS and WRAPPERS.
	 * @param array<int, Word>     $words Its arguments.
	 *
	 * @return array{code: array<int, Word>, file: Word|null, input: bool, rest: array<int, Word>, closed: bool, flags: string} The code and the script given with an option, whether an option names the input,
	 *                                                                                                                          the arguments behind the options, whether -- closed them, and the letters of the options without a value.
	 */
	private function readOptions(array $known, array $words): array {
		$found = ['code' => [], 'file' => null, 'input' => false, 'rest' => [], 'closed' => false, 'flags' => ''];
		$wait  = false; // code follows, behind the options

		// Takes the value of an option. An empty value leaves the word out, and the next one takes its place.
		$take = function () use (&$words, $known): void {
			$value = array_shift($words);

			if ($value !== null && ($value['tag'] || $value['variable']) && !($known['text_values'] ?? false)) {
				$this->fail('code');
			} elseif ($value !== null && $value['vanishes']) {
				$this->failUnknown();
			}
		};

		while ($words !== []) {
			$word = $words[0];
			$text = $word['text'];

			if ($word['vanishes']) {
				if ($word['tag']) {
					$this->fail(isset($known['code']) ? 'code' : 'program');
				}

				$this->failUnknown();
			}

			if ($text === '' || !str_contains($known['signs'] ?? '-', $text[0]) || $text === '-') {
				break;
			}

			array_shift($words);

			if ($text === '--') {
				$found['closed'] = true;

				break;
			}

			if (str_starts_with($text, '--')) {
				[$option, $value] = explode('=', substr($text, 2), 2) + [1 => null];

				if (in_array($option, self::CODE_LONG_OPTIONS, true) && isset($known['code'])) {
					$code = $value === null ? array_shift($words) : ['text' => $value] + $word;

					if ($code !== null) {
						$found['code'][] = $code;
					}
				} elseif ($option === 'file' && isset($known['file'])) {
					$found['file'] = $value === null ? array_shift($words) : ['text' => $value] + $word;
				} elseif (in_array($option, $known['long_values'] ?? [], true)) {
					if ($value === null) {
						$take();
					} elseif (($word['tag'] || $word['variable']) && !($known['text_values'] ?? false)) {
						$this->fail('code');
					}
				} elseif (!in_array($option, $known['long'] ?? [], true)) {
					$this->failUnknown();
				}

				continue;
			}

			for ($i = 1; $i < strlen($text); $i++) {
				$letter = $text[$i];
				$value  = substr($text, $i + 1);

				if (str_contains($known['flags'] ?? '', $letter)) {
					$found['flags'] .= $letter;

					continue;
				}

				if (str_contains($known['input'] ?? '', $letter)) {
					$found['input'] = true;
				} elseif ($letter === ($known['code'] ?? '') && ($known['signs'] ?? '') !== '') {
					// A shell reads the rest as further options, and the code behind all of them
					$wait = true;
				} elseif (str_contains($known['code'] ?? '', $letter) || str_contains($known['file'] ?? '', $letter)) {
					$next = $value !== '' ? ['text' => $value] + $word : array_shift($words);

					if ($next !== null && str_contains($known['code'] ?? '', $letter)) {
						$found['code'][] = $next;

						if ($known['last'] ?? false) {
							$found['closed'] = true;

							break 2;
						}
					} elseif ($next !== null) {
						$found['file'] = $next;

						if ($known['last'] ?? false) {
							$found['closed'] = true;

							break 2;
						}
					}

					break;
				} elseif (str_contains($known['values'] ?? '', $letter)) {
					if ($value === '' || ($known['signs'] ?? '') !== '') {
						$take();
					} elseif (($word['tag'] || $word['variable']) && !($known['text_values'] ?? false)) {
						$this->fail('code');
					}

					if (($known['signs'] ?? '') === '') {
						break;
					}
				} elseif (str_contains($known['attached'] ?? '', $letter)) {
					if ($word['tag'] || ($this->follows && $word['expands'])) {
						$this->fail('code');
					}

					break;
				} else {
					$this->failUnknown();

					break;
				}
			}
		}

		if ($wait && $words !== []) {
			$found['code'][] = array_shift($words);
			$found['closed'] = true;
		}

		$found['rest'] = $words;

		return $found;
	}

	/**
	 * Checks a shell or an interpreter.
	 *
	 * @param string               $name  Its name.
	 * @param array<string, mixed> $known Its options.
	 * @param array<int, Word>     $words Its arguments.
	 *
	 * @return void
	 */
	private function checkInterpreter(string $name, array $known, array $words): void {
		$found = $this->readOptions($known, $words);
		$shell = in_array($name, self::SHELLS, true);

		// The code of a shell can use its arguments anywhere
		$this->keepArguments($found['rest'], false);

		if ($found['file'] !== null && in_array($found['file']['text'], self::CODE_MODULES, true) && $name === 'python') {
			$this->checkCode($found['rest']);
		}

		if ($name === 'perl' && ($found['code'] !== [] || strpbrk($found['flags'], 'np') !== false)) {
			// Perl runs a file name that ends in | as a command when it reads the files itself
			$this->checkCode($found['rest']);
		}

		foreach ($found['code'] as $code) {
			$this->checkCode([$code], $shell);
		}

		$this->checkScript($found['file']);

		if ($found['input']) {
			$this->readInput();
		} elseif ($found['code'] === [] && $found['file'] === null) {
			if ($found['rest'] === []) {
				$this->readInput();
			} else {
				$this->checkScript($found['rest'][0]);
			}
		} elseif (!$found['closed']) {
			$this->checkOptionPlace($found['rest'][0] ?? null);
		}
	}

	/**
	 * Refuses a value that the program would read as an option if it starts with a dash, where an
	 * option can hold code.
	 *
	 * @param Word|null $word The argument.
	 *
	 * @return void
	 */
	private function checkOptionPlace(?array $word): void {
		// A variable that the command does not set comes from the administrator
		if ($word !== null && !$word['tag'] && !$word['variable'] && preg_match('/^\$(?:[A-Za-z]\w*|\{[A-Za-z]\w*(?::?-[^}]*)?\})$/', $word['text'])) {
			return;
		}

		if ($word !== null && ($word['tag'] || ($this->follows && $word['expands'])) && preg_match('/^[\x01$`]/', $word['text'])) {
			$this->fail('code');
		}
	}

	/**
	 * Checks awk and sed, whose first argument is a program when no option gives one.
	 *
	 * @param string           $name  awk or sed.
	 * @param array<int, Word> $words Its arguments.
	 *
	 * @return void
	 */
	private function checkFilter(string $name, array $words): void {
		$found = $this->readOptions(self::FILTERS[$name], $words);
		$rest  = $found['rest'];

		$this->checkCode($found['code']);
		$this->checkScript($found['file']);

		if ($found['code'] === [] && $found['file'] === null) {
			$this->checkCode(array_slice($rest, 0, 1));

			$rest = $name === 'sed' ? array_slice($rest, 1) : [];
		} elseif ($name === 'awk') {
			$rest = array_slice($rest, 0, 1);
		}

		// sed looks for options behind its files as well
		if (!$found['closed']) {
			foreach ($rest as $word) {
				$this->checkOptionPlace($word);
			}
		}
	}

	/**
	 * Checks a database client. It reads statements from its input unless an option gives one.
	 *
	 * @param string           $option Pattern of that option.
	 * @param array<int, Word> $words  Its arguments.
	 *
	 * @return void
	 */
	private function checkDatabase(string $option, array $words): void {
		$statement = false;

		foreach ($words as $word) {
			if ($word['tag'] || $statement) {
				$this->checkCode([$word]);
			}

			$statement = (bool) preg_match($option, $word['text']);

			if ($statement) {
				$this->checkCode([$word]);
			}
		}

		if (!preg_grep($option, array_column($words, 'text'))) {
			$this->readInput();
		}
	}

	/**
	 * Checks a command that starts another one.
	 *
	 * @param string           $name  Its name.
	 * @param array<int, Word> $words Its arguments.
	 *
	 * @return void
	 */
	private function checkWrapper(string $name, array $words): void {
		$found = $this->readOptions(self::WRAPPERS[$name], $words);
		$rest  = $found['rest'];

		for ($i = 0; $i < (self::WRAPPERS[$name]['skip'] ?? 0); $i++) {
			$skipped = array_shift($rest);

			if ($skipped !== null && $skipped['vanishes']) {
				$this->failUnknown();
			}

			// Without --, a value that starts with a dash is an option and moves the program
			if (!$found['closed']) {
				$this->checkOptionPlace($skipped);
			}
		}

		if ($name === 'env' && ($rest[0]['text'] ?? '') === '-') {
			array_shift($rest);
		}

		if ($name === 'flock' && preg_match('/^(?:-c|--command)$/', $rest[0]['text'] ?? '')) {
			$this->checkCode(array_slice($rest, 1), true);

			return;
		}

		if (in_array($name, ['chroot', 'setarch', 'linux32', 'linux64', 'i386', 'x86_64'], true) && $rest === []) {
			// It starts a shell
			$this->readInput();
		}

		$this->check($rest);
	}

	/**
	 * Checks the commands that find starts.
	 *
	 * @param array<int, Word> $words Its arguments.
	 *
	 * @return void
	 */
	private function checkFind(array $words): void {
		$command = null;
		$option  = '';

		foreach ($words as $word) {
			if ($command === null) {
				if (!str_starts_with($option, '-')) {
					// A path that starts with a dash is an action, such as -delete
					$this->checkOptionPlace($word);
				}

				$option  = $word['text'];
				$command = preg_match('/^-(?:exec|ok)(?:dir)?$/', $word['text']) ? [] : null;
			} elseif ($word['text'] === ';' || $word['text'] === '+') {
				$this->check($command);

				$command = null;
			} else {
				$command[] = $word;
			}
		}

		$this->check($command ?? []);
	}

	/**
	 * Checks ssh, which gives its arguments to a shell on the other side.
	 *
	 * @param array<int, Word> $words Its arguments.
	 *
	 * @return void
	 */
	private function checkSsh(array $words): void {
		$found = $this->readOptions(self::SSH_OPTIONS, $words);
		$code  = array_slice($found['rest'], 1);

		// An option and the name of the host can hold a command as well
		foreach ($words as $word) {
			if ($word['tag'] || $word['variable']) {
				$this->fail('code');
			}
		}

		if ($code === []) {
			$this->readInput();
		} else {
			$this->checkCode($code, true);
		}
	}

	/**
	 * Checks su and runuser, which give their arguments to a shell.
	 *
	 * @param array<int, Word> $words Their arguments.
	 *
	 * @return void
	 */
	private function checkSwitchUser(array $words): void {
		$code = null;

		foreach ($words as $key => $word) {
			if (preg_match('/^(?:-[flmpP]*c|--command)(?:=(.*))?$/s', $word['text'], $match)) {
				$code = isset($match[1]) ? ['text' => $match[1]] + $word : ($words[$key + 1] ?? null);
			} elseif ($word['tag'] || $word['variable']) {
				$this->fail('code');
			}
		}

		if ($code === null) {
			$this->readInput();
		} else {
			$this->checkCode([$code], true);
		}
	}

	/**
	 * Checks test and [. Some shells calculate with the numbers, and -v reads the name of a variable.
	 *
	 * @param array<int, Word> $words Its arguments.
	 *
	 * @return void
	 */
	private function checkTest(array $words): void {
		foreach ($words as $key => $word) {
			$next = $words[$key + 1] ?? null;

			if ($word['tag'] && $next !== null && $next['tag']) {
				// The first one could be -v
				$this->fail('position');
			}

			if ($this->follows && $word['expands'] && $next !== null && preg_match('/^\w+\[/', $next['text'])) {
				$this->fail('position');
			}

			if ($this->follows && $word['text'] === '-v' && $next !== null && ($next['expands'] || str_contains($next['text'], '['))) {
				// The name of an element holds a calculation
				$this->fail('position');
			}

			if ($word['split']) {
				// More words can hold an operator
				$this->fail('position');
			}

			if (preg_match('/^-(?:eq|ne|lt|le|gt|ge|v|R|t)$/', $word['text'])) {
				foreach ([$words[$key - 1] ?? null, $next] as $number) {
					if ($number !== null && ($number['tag'] || $number['variable'] || $number['named'])) {
						$this->fail('position');
					}
				}
			}
		}
	}

	/**
	 * Checks a program that looks for options in all of its arguments.
	 *
	 * @param array<string, mixed> $known See COMMAND_OPTIONS.
	 * @param array<int, Word>     $words Its arguments.
	 *
	 * @return void
	 */
	private function checkCommandOptions(array $known, array $words): void {
		$values = '(?:' . ($known['values'] ?? '(?!)') . ')';
		$before = '';
		$closed = false;

		foreach ($words as $key => $word) {
			$text = $word['text'];

			// A tag or an expansion at the start, or behind a character that means a file or an option
			$start = preg_match('/^[-@<+]*[\x01$`]/', $text);

			if (!$closed && isset($known['code']) && preg_match($known['code'], $text)) {
				$this->checkCode(array_slice($words, $key, 2));
			}

			if ($closed || (!$word['tag'] && !$word['variable'])) {
				$closed = $closed || ($text === '--' && ($known['dashes'] ?? false));
			} elseif ($start ? !preg_match('/^' . $values . '$/', $before) :
				(preg_match('/^(-\w+|--[\w-]+=)[\x01$`]/', $text, $match) && !preg_match('/^' . $values . '=?$/', $match[1]))) {
				$this->fail('option');
			}

			$before = $text;
		}
	}

	/**
	 * Checks curl, which reads or writes a file for many of its options.
	 *
	 * @param array<int, Word> $words Its arguments.
	 *
	 * @return void
	 */
	private function checkCurl(array $words): void {
		$texts  = array_column($words, 'text');
		$lists  = !preg_grep('/^(?:-[^-' . self::CURL_VALUES . ']*g|--globoff$)/', $texts);
		$option = '';    // the option that takes the next word
		$closed = false; // behind --

		foreach ($words as $word) {
			$text = $word['text'];

			if ($option !== '' && (strlen($option) === 1 || !str_starts_with($text, '-'))) {
				$this->checkCurlText($option, $text, $word, $lists);

				$option = '';
			} elseif ($closed || !str_starts_with($text, '-')) {
				$this->checkCurlText($closed ? '--' : 'url', $text, $word, $lists);
			} elseif ($text === '--') {
				$closed = true;
			} elseif (str_starts_with($text, '--')) {
				$option = in_array(substr($text, 2), self::CURL_FLAGS, true) ? '' : substr($text, 2);

				if ($this->hasValue([$word])) {
					$this->fail('option');
				}
			} else {
				$flags  = strcspn($text, self::CURL_VALUES, 1) + 1;
				$option = substr($text, $flags, 1);
				$rest   = substr($text, $flags + 1);

				if ($rest !== '') {
					$this->checkCurlText($option, $rest, $word, $lists);

					$option = '';
				} elseif ($this->hasValue([$word])) {
					$this->fail('option');
				}
			}
		}
	}

	/**
	 * Checks the text of an option of curl, or an address.
	 *
	 * @param string $option The option without its dashes, url for an address, -- for one behind --.
	 * @param string $text   The text.
	 * @param Word   $word   The word in which it stands.
	 * @param bool   $lists  Whether brackets in an address are a list.
	 *
	 * @return void
	 */
	private function checkCurlText(string $option, string $text, array $word, bool $lists): void {
		if ($option === 'K' || $option === 'config') {
			$this->checkCode([$word]);

			if (preg_match('/^(?:-$|\/dev\/|\/proc\/)/', $text)) {
				$this->readInput();
			}
		}

		if (!$this->hasValue([$word])) {
			return;
		}

		$start = substr($text, 0, strcspn($text, "\x01$`"));

		// Behind an option that is not known, only an address is sure
		$address = $option === '--' || ($option === 'url' ? $start !== '' && $start[0] !== '@' : preg_match('/^[a-z][a-z0-9+.-]*:\/\//i', $start) && strlen($option) > 1);

		if (in_array($option, self::CURL_TEXTS['any'], true)) {
			return;
		}

		if (in_array($option, self::CURL_TEXTS['data'], true)) {
			$known = $start !== '' && $start[0] !== '@';
		} elseif (in_array($option, self::CURL_TEXTS['equals'], true)) {
			$known = str_contains($start, '=') && $start[0] !== '@';
		} else {
			$known = $address;

			if ($known && $lists && !$this->windows) {
				if ($word['variable'] || preg_match("/(?:\\$\\(|`)[^)`]*\x01/", $text)) {
					$this->fail('brackets');
				}

				for ($i = 0; $i < substr_count($word['text'], "\x01"); $i++) {
					$this->addresses[$word['place'] + $i] = true;
				}
			}
		}

		if (!$known) {
			$this->fail('option');
		}
	}

	/**
	 * Checks jq, whose first argument is a program. A value can stand behind --arg and --args.
	 *
	 * @param array<int, Word> $words Its arguments.
	 *
	 * @return void
	 */
	private function checkJq(array $words): void {
		$program = false; // whether the program was given
		$values  = false; // behind --args
		$count   = cacti_sizeof($words);

		for ($i = 0; $i < $count; $i++) {
			$text = $words[$i]['text'];

			if ($text === '--arg' || $text === '--argjson') {
				if ($this->hasValue(array_slice($words, $i + 1, 1))) {
					$this->fail('code');
				}

				$i += 2;
			} elseif ($text === '--args' || $text === '--jsonargs') {
				$values = true;
			} elseif ($program && $values) {
				$this->keepArguments([$words[$i]], false);
			} elseif ($this->hasValue([$words[$i]])) {
				$this->fail('code');
			} elseif (preg_match('/^(?:-\w*f|--from-file)$/', $text) || !str_starts_with($text, '-')) {
				$program = true;
			}
		}
	}

	/**
	 * Checks PowerShell. Only a script takes the rest of the command line as arguments.
	 *
	 * @param array<int, Word> $words Its arguments.
	 *
	 * @return void
	 */
	private function checkPowerShell(array $words): void {
		while ($words !== [] && preg_match('/^-(?:noprofile|noninteractive|nologo|(executionpolicy|ep|ex))$/i', $words[0]['text'], $match)) {
			$words = array_slice($words, isset($match[1]) && !($words[1]['tag'] ?? true) && !$words[1]['expands'] ? 2 : 1);
		}

		if ($words !== [] && preg_match('/^-file$/i', $words[0]['text'])) {
			array_shift($words);
		}

		if ($words === [] || $words[0]['tag'] || $words[0]['expands'] || !preg_match('/^[^-\/].*\.ps1$/i', $words[0]['text'])) {
			$this->checkCode($words);
			$this->readInput();
		} else {
			$this->keepArguments($words, false);
		}
	}

	/**
	 * Leaves out the condition of if on Windows.
	 *
	 * @param array<int, Word> $words The words behind if.
	 * @param string           $last  The word in front of them.
	 *
	 * @return array<int, Word> The words from the program on.
	 */
	private function skipConditions(array $words, string $last): array {
		if ($last === 'if') {
			while ($words !== [] && preg_match('/^(?:\/i|not)$/i', $words[0]['text'])) {
				array_shift($words);
			}

			$first = strtolower($words[0]['text'] ?? '');
			$next  = $words[1]['text'] ?? '';

			if (str_ends_with($first, '==')) {
				// The text to compare with is empty, or it is the next word
				$this->check(array_slice($words, 1));
			}

			if (str_contains($first, '==') && !str_ends_with($first, '==')) {
				$words = array_slice($words, 1);
			} elseif (str_contains($first, '==') || in_array($first, ['exist', 'defined', 'errorlevel'], true) || preg_match('/^==./', $next)) {
				$words = array_slice($words, 2);
			} else {
				$words = array_slice($words, 3);
			}
		}

		return $words;
	}

	/**
	 * Checks printf. It reads its first argument as a format, some shells calculate the numbers, and
	 * the option -v takes the name of a variable.
	 *
	 * @param array<int, Word> $words Its arguments.
	 *
	 * @return void
	 */
	private function checkPrintf(array $words): void {
		if (str_starts_with($words[0]['text'] ?? '', '-v')) {
			$names = array_splice($words, 0, $words[0]['text'] === '-v' ? 2 : 1);

			if ($this->tagged || $this->hasValue($names)) {
				$this->fail('stored');
			}
		}

		if (($words[0]['text'] ?? '') === '--') {
			array_shift($words);
		}

		$format = array_shift($words);

		if ($format === null) {
			return;
		}

		if ($format['tag'] || $format['variable']) {
			$this->fail('format');
		} elseif (preg_match('/^[$`]/', $format['text'])) {
			// The value could be -v with a name
			$this->checkCode([$format]);
		}

		preg_match_all('/%([^%A-Za-z(]*)(?:\([^)]*\))?([A-Za-z])/', str_replace('%%', '', $format['text']), $match);

		$numbers = array_map(static fn (string $width, string $type): bool => str_contains($width, '*') || !str_contains('sbqQc', $type), $match[1], $match[2]);
		$any     = in_array(true, $numbers, true);
		$moves   = str_contains(implode('', $match[1]), '*'); // whether it is not known which argument a value is

		foreach ($words as $key => $word) {
			$moves = $moves || $word['split'];

			if ($any && ($word['tag'] || $word['variable'] || $word['named']) && ($moves || $numbers[$key % cacti_sizeof($numbers)])) {
				$this->fail('position');
			}

			$moves = $moves || $word['vanishes'];
		}
	}

	/**
	 * Checks print of ksh and zsh, which has options that store or expand the text.
	 *
	 * @param array<int, Word> $words Its arguments.
	 *
	 * @return void
	 */
	private function checkPrint(array $words): void {
		foreach ($words as $word) {
			if ($word['text'] === '--') {
				break;
			}

			if (!str_starts_with($word['text'], '-')) {
				if ($word['variable'] && preg_match('/^[$`]/', $word['text'])) {
					$this->fail('option');
				}

				break;
			}

			if ($this->hasValue($words) && !preg_match('/^-[nrsl]+$/', $word['text'])) {
				$this->fail('position');
			}
		}

		$this->keepArguments($words, true);
	}

	/**
	 * Checks a program that is not known. It may start a shell or an interpreter from its arguments, as
	 * docker exec does.
	 *
	 * @param string           $program Its name.
	 * @param array<int, Word> $words   Its arguments.
	 *
	 * @return void
	 */
	private function checkUnknown(string $program, array $words): void {
		$launcher = in_array($program, self::LAUNCHERS, true);

		if ($launcher) {
			$this->checkLaunched($words, in_array($program, self::DIRECT_LAUNCHERS, true));
		}

		foreach ($words as $key => $word) {
			$name = $word['tag'] || $word['expands'] ? '' : $this->name($word['text']);
			$rest = array_slice($words, $key + 1);
			$next = $rest[0]['text'] ?? '-';

			// Such a word can also be plain text, so it counts only with an option behind it, or where a command is expected
			$starts = (isset(self::INTERPRETERS[$name]) || isset(self::DATABASES[$name]) || isset(self::FILTERS[$name]) || $name === 'su') &&
				preg_match('/^[-+]/', $next);

			if ($starts && !$launcher && $key > 0 && str_starts_with($words[$key - 1]['text'], '-')) {
				// The value of an option, as in --type mysql, unless code follows
				$starts = preg_grep('/^(?:-\w*[ceErBR]|--(?:' . implode('|', self::CODE_LONG_OPTIONS) . '))/', array_column($rest, 'text')) !== [];
			}

			$starts = $starts || ($launcher && (isset(self::DATABASES[$name]) || isset(self::FILTERS[$name]) || (isset(self::WRAPPERS[$name]) && $name !== 'exec') ||
				in_array($name, self::CODE_COMMANDS, true)));

			if ($starts || ($name === 'ssh' && cacti_sizeof($rest) > 1)) {
				$this->check(array_slice($words, $key));
			}

			if ($launcher && $word['expands'] && !$word['tag'] && preg_match('/^[-+]/', $next)) {
				$this->failUnknown();
			}
		}
	}

	/**
	 * Refuses a value in the place of the program that docker exec, kubectl exec and the like start:
	 * behind --, or the second word behind exec or run that is no option.
	 *
	 * @param array<int, Word> $words  The arguments.
	 * @param bool             $direct Whether the program is the first argument that is no option.
	 *
	 * @return void
	 */
	private function checkLaunched(array $words, bool $direct): void {
		$place = $direct ? 1 : null;

		for ($key = 0; $key < cacti_sizeof($words); $key++) {
			$text = $words[$key]['text'];

			if ($text === '--') {
				$place = 1;
			} elseif ($place === null) {
				$place = in_array($text, ['exec', 'run'], true) ? 2 : null;
			} elseif (preg_match(self::LAUNCHER_VALUES, $text)) {
				$key++;
			} elseif (str_starts_with($text, '-')) {
				if (!preg_match(self::LAUNCHER_FLAGS, $text)) {
					// Its value, if it has one, would count as the program
					$this->failUnknown();
				}
			} else {
				// Even the name of a container can move the program when it starts with a dash
				if ($words[$key]['tag'] || $words[$key]['variable']) {
					$this->fail('program');
				}

				if (--$place === 0) {
					return;
				}
			}
		}

		if ($direct) {
			// Without a program most of them start a shell
			$this->readInput();
		}
	}
}
