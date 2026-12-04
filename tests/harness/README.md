# Release gate

`gate.py` runs the suites listed in `manifest.json` and gives one verdict for
one commit of the plugin. It exists so that "is this commit ready to release?"
has a single answer with the evidence attached, instead of a reading of
several separate checks. It follows the runner that Cacti core uses
(`tests/harness/gate.py` in Cacti/cacti), with the same manifest fields,
verdicts, exit codes and report files.

```
python3 tests/harness/gate.py list --profile nightly
python3 tests/harness/gate.py run --profile nightly
python3 tests/harness/gate.py run --profile nightly --only i18n-sprintf pest-unit
python3 tests/harness/gate.py run --profile release
python3 tests/harness/gate.py run --profile nightly --tree /path/to/worktree-of-a-tag
```

Only Python 3, Docker and `git` are needed on the machine running the gate.
PHP, MariaDB, Composer and gettext run in containers named `tholdgate-*`, and a
suite removes only what it created. Passwords for the disposable database and
the administrator are generated into files at run time and never appear on a
command line or in the repository. Nothing is installed on the host.

## Verdicts

| Verdict | Exit | Meaning |
| --- | --- | --- |
| `pass` | 0 | Every suite in the profile ran and no blocking suite failed. |
| `fail` | 1 | A blocking suite failed, timed out or could not start. |
| `incomplete` | 3 | Nothing blocking failed, but the run does not cover the profile. |

A suite that did not run is never counted as passing, and a run narrowed with
`--only` ends `incomplete` whatever it names. A failing advisory suite is
reported and does not change the verdict. Exit 2 means the gate refused to
run (bad arguments, an invalid manifest, an unknown suite or tree) and wrote
no report.

The `release` profile also refuses a tree with uncommitted changes, because the
verdict names a commit, and stays `incomplete` while any tier has no blocking
suite.

`--tree` points the gate at another checkout of the plugin, such as a worktree
of a release tag, so one harness judges any version. Suites read the plugin
from `THOLD_GATE_TREE`, which the runner sets.

## Tiers and suites

| Tier | Suite | What it checks |
| --- | --- | --- |
| `static` | `php-lint` | `php -l` on every PHP file on the oldest and newest PHP in `.github/workflows/plugin-ci-workflow.yml`. |
| `unit` | `pest-unit` | The `Unit` testsuite of `phpunit.xml` on every PHP in that matrix, with the locked Pest harness and Cacti 1.2.x the plugin's CI uses, as an ordinary user so the permission tests run. |
| `unit` | `tools-python` | The runner and the checks below. |
| `bdd` | `bdd-scenarios` | The `Behaviour` testsuite, `tests/Behaviour/`, run like `pest-unit`: one file per feature, each scenario a sentence describing a behaviour of the plugin's real functions. |
| `bdd` | `bdd-live` | The scenarios in `suites/bdd_live.py` on a live Cacti 1.2.x and MariaDB: install and upgrade from the command line and a page, forms posted with their CSRF token, poller runs that drive a breach and a restoral, acknowledgment, and a restricted user who may view only some graphs. |
| `i18n` | `i18n-pot` | `locales/po/cacti.pot` holds exactly the strings `xgettext` extracts from the source, using the command in `locales/build_gettext.sh`. |
| `i18n` | `i18n-parity` | Every translation in every catalog keeps the format specifiers of its source string. |
| `i18n` | `i18n-sprintf` | Every format string in the template and the catalogs runs through `sprintf()` on PHP 8 with the arguments it names. A string such as `100%%%` throws there. |
| `integration` | `install-plugin` | On a live Cacti 1.2.x and MariaDB, the plugin installs and enables from the tree; the tables, hooks and realms its source registers exist; the plugin's own `tests/bin/*-check.php` database checks pass; `cacti.log` holds no error. |
| `upgrade` | `upgrade-from-release` | A database installed from the latest earlier release tag, with a threshold in it, is upgraded to the tree by opening a plugin page. The plugin's tables must equal a fresh install's and `cacti.log` must hold no error. |
| `ui` | `pages-crawl` | Every file the plugin registers a realm for, each of its navigation actions, and the Cacti pages it hooks into answer 200 as an administrator with no PHP error in the page or the log; a graph with a percentage threshold draws its alert and warning HRULE through the RRDtool command and renders. |
| `package` | `package-version` | `INFO` version equals the first non-empty `CHANGELOG.md` heading (release profile). |
| `package` | `package-version-develop` | The same, but a `develop` heading is accepted (nightly profile). |
| `package` | `package-manifest` | `manifest.json` lists exactly the top-level files (the plugin's `tests/bin/validate-manifest.php`). |
| `package` | `package-archive` | `git archive HEAD`, which is what a tag's source archive holds, has no development files. Advisory until `.gitattributes` excludes them. |

The two `bdd` suites correspond to the `behaviour` suite of Cacti core's gate.
Their scenarios are titled as plain sentences ("an operator acknowledges an
alerting threshold") and mark their Given, When and Then steps: comments in the
Pest files, and step lines that `bdd_live.py` prints with a failing scenario and
writes to `bdd-live.json` in the results directory. A scenario that shows a
known defect is skipped with a reason that starts with the issue URL, or with
`defect:` and the file and line, and is written for the correct behaviour, so
fixing the defect means removing the skip. It is never an expected failure.
`bdd-live` leaves out the `cacti.log` check described below: its mail scenarios
hand alerts to Cacti's mailer on a stack with no mail server, which logs a
mailer warning by design.

Two choices in the live suites are deliberate:

- The `cacti.log` check fails on any error or warning written during the suite, from any component, not only lines that name thold. The stack runs nothing but Cacti and the plugin, so a warning from core or the poller there is still worth a look before a release.
- A file that the plugin registers for a realm but that is missing from the tree is reported as a note by `pages-crawl`, not a failure (see #935).

## Left out, and why

Core's `mutation`, `load`, `scale`, `bdd` and `configuration` tiers, its
`droplet` host option, its Docker smoke test, Composer, vendor, sink and
hotspot ratchets, SQL interpolation audit and JavaScript tests have no
counterpart in this repository, which has no `composer.json`, no committed
dependencies and no JavaScript tests. The plugin configures neither
php-cs-fixer nor PHPStan (its CI runs them only against Cacti `develop`, with
core's configuration), so there is no static-analysis suite here.

The page crawl uses HTTP requests, not a browser, so JavaScript errors and
layout are not covered. The web container uses PHP's built-in server.

## Results

Each run writes to `tests/harness/results/` (or `--results DIR`):

- `report.json`: profile, commit, verdict, uncovered tiers and one record per suite.
- `report.html`: the same as a table with links to the logs.
- `<suite id>.log`: the suite's combined output.

Downloads (a Cacti checkout, the Pest harness) and built images are kept in
`tests/harness/cache/` and in Docker; both can be deleted at any time.

## Settings

| Variable | Default | Use |
| --- | --- | --- |
| `THOLD_GATE_PHP` | the CI matrix | Space-separated PHP minors, to narrow `php-lint`, `pest-unit`, `bdd-scenarios` and the PHP runs of `i18n-sprintf`; for the live suites, the one PHP of the web container (default 8.2). |
| `THOLD_GATE_CACTI` | a clone of Cacti `1.2.x` | A Cacti 1.2.x directory to use instead. |
| `THOLD_GATE_FROM` | newest release tag that is not the tree | The tag `upgrade-from-release` starts from. |
| `THOLD_GATE_CACHE` | `tests/harness/cache` | Where downloads are kept. |

## Adding a suite

Add an object to `manifest.json`:

| Field | Value |
| --- | --- |
| `id` | Lower-case letters, digits and hyphens. Names the log file. |
| `tier` | One of the tiers above. |
| `title` | What a pass shows, in a few words. |
| `command` | Argument list run from the repository root. No shell is involved. |
| `profiles` | `nightly`, `release` or both. |
| `blocking` | `true` if a failure must fail the gate. |
| `timeout_minutes` | After this long the suite and the processes it started are asked to stop, then killed a minute later. |

The command must exit non-zero when its check fails and read the plugin from
`THOLD_GATE_TREE`. `tests/tools/test_release_gate_manifest.py` checks that the
manifest is valid and that the scripts it names exist.
