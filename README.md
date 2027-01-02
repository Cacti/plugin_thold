# thold

The Cacti thold plugin is designed to be a fault management system driven by
Cacti's Graph information.  It provides the facility to inspect data in a Cacti
Graph and the underlying RRDfile, and generate alerts for management and
operations personnel.  It provides Email, Syslog, and SNMP Trap or Inform
escalations.  In addition, it also can notify personnel of Cacti Device status
changes through Email, Syslog, and either SNMP Trap or Inform.

This source branch requires Cacti 1.2.29 or later and PHP 8.1 or later. Published
packages have their own compatibility requirements, shown below.

## Versions and compatibility

This README describes the `develop` source branch.

| Code | Plugin version | Minimum Cacti declared in `INFO` |
| --- | --- | --- |
| [Source branch](https://github.com/Cacti/plugin_thold/blob/develop/INFO) | 2.1 | 1.2.29 |
| [Published v2.1](https://github.com/Cacti/plugin_thold/releases/tag/v2.1) | 2.1 | 1.2.29 |
| [Published v2.0.1](https://github.com/Cacti/plugin_thold/releases/tag/v2.0.1) | 2.0.1 | 1.2.29 |
| [Published v2.0](https://github.com/Cacti/plugin_thold/releases/tag/v2.0) | 2.0 | 1.2.29 |
| [Published v1.8.2](https://github.com/Cacti/plugin_thold/releases/tag/v1.8.2) | 1.8.2 | 1.2.25 |

Use the published release’s assets and tagged documentation when installing that
package. Branch code can include later changes, even when its version number
matches the release. Cacti’s own PHP and database requirements also apply.

### PHP requirement

The source branch declares `php = 8.1` in `INFO`. Its code uses native union
and `mixed` types and the `never` return type, so it does not run on PHP 8.0 or
earlier, and a file that fails to parse is a fatal error on every Cacti page
because Cacti loads `setup.php` for each enabled plugin. Cacti 1.2.29 through 1.2.31
accept PHP 7.4, so upgrade PHP before upgrading Thold on such a server. On PHP
8.0 the plugin refuses to install or enable and logs why; on PHP 7.4 nothing in
the plugin can run, so the refusal is not possible and the page fails to load.
The continuous integration matrix tests PHP 8.2 and later.

Install this plugin in **`<cacti-root>/plugins/thold`**, using the directory
name `thold` rather than `plugin_thold`.

See [CHANGELOG.md](https://github.com/Cacti/plugin_thold/blob/develop/CHANGELOG.md) for the version history.

## Cacti compatibility

If you are running a version of Cacti below 1.2.31, please add the function
below to the `applySkin()` function in `include/layout.js` to enable the Cancel
buttons on forms to work:

```js
$(document).off('click.cactiReturnTo', '.cactiReturnTo')
    .on('click.cactiReturnTo', '.cactiReturnTo', function(event) {
        event.preventDefault();
        cactiReturnTo($(this).attr('data-url'));
    });
```

## Installation

To install the plugin, simply copy the plugin_thold directory to Cacti's plugins
directory and rename it to simply 'thold'.  Once this is complete, go to Cacti's
Plugin Management section, and Install and Enable the plugin.  Once this is
complete, you can grant users permission to view and create Thresholds.  The
plugin registers four realms: **Configure Thresholds**, **Configure Threshold
Templates**, **Manage Notification** and **View Thresholds**.

Once you have installed thold, you should verify that Email support is
functioning in Cacti by going to Cacti's Console and under Configuration select
Settings, and from there the 'Mail/Reporting/DNS'.  From there, you can test
your mail settings to validate that users will receive notifications via email.

After you have completed that, you should go to the 'Thresholds' Settings tab,
and become familiar with its settings.  From there, you can provide overall
control of thold, and set defaults for things like Email bodies, weekend
exemptions, alert log retention, logging, etc.

When the notification queue is enabled, transient email failures are retried
up to five times with exponential backoff from one to eight minutes. The
Notification Queue page shows the attempt count and next eligible retry time.
After the fifth failed attempt the row becomes a terminal error so a permanent
SMTP or address failure cannot retry forever.

Notification workers claim queue rows with their process ID and drain only
that claim. Unfinished rows are released when a worker stops or notifications
are suspended, while claims left by a hard-killed worker are recovered after
its process registration disappears. A worker lease, held in Cacti's process
registry or as a database advisory lock (see
[Locks and high availability](#locks-and-high-availability)), prevents a second
worker from taking the same slot. Because a database reconnect can drop an
advisory lock while PHP is still running, a stale process row
is reclaimed immediately when an operating-system probe confirms that the old
PID is gone. Unknown liveness waits for one expired worker timeout before
recovery. A live PID is compared with the process registration time before a
stale worker is trusted, preventing a recycled operating-system PID from
blocking notification processing indefinitely.

The legacy `thold_notify.php --thread=N` option remains accepted for operator
compatibility but is deprecated and ignored; queue ownership and worker
serialization are automatic.

Counter, derive, and absolute rate thresholds preserve the previous value and
timestamp together when a poll has no numeric sample, preventing the next rate
from using mismatched interval data. A gap of more than two effective sampling
intervals (the greater of the RRD step and poller interval), or the configured
RRD heartbeat when available, is treated as unknown while the current sample
starts a fresh baseline instead of producing a stale rate. Thresholds with an
unknown rate remain eligible for the next poll, but that poll preserves the
existing alert state and writes a warning instead of treating the missing
sample as a restoral. Warnings are emitted only when the threshold enters the
unavailable state. A backward sample clock is re-anchored without calculating a
rate for that cycle, so later samples can recover normally. Expression
thresholds require a numeric sibling value in the current poll and use its
cached DSStats rate, with an RRD fallback, even when the sibling has no
threshold row. This preserves COUNTER and DERIVE rate units without adding an
rrdtool process per expression during normal operation. They fail closed when
the current sibling value is unavailable. Gauge readings remain valid across
such a gap.

As with much of Cacti, settings should be documented in line with the actual
setting.  If you find that any of these settings are ambiguous, please create a
pull request with your proposed changes.

### Locks and high availability

Thold keeps the work that must not run twice at once (the notification worker's
lease on its queue slot) in Cacti's process registry rather than in `GET_LOCK()`
when the Cacti release is host-aware.  A named lock lives on one database
server, so it is neither shared by the nodes of a Galera cluster or a proxy
that spreads connections over them, nor kept across a failover.  The registry
is a table in the Cacti database, shared by every node, but it is only safe for
this when poller maintenance prunes just its own host's entries
(Cacti/cacti#9360).

| Cacti version | Lock used by Thold | HA-safe |
| --- | --- | --- |
| 1.3.0 and later (host-aware process registry) | Process registry | Yes |
| 1.2.x (all releases) | `GET_LOCK()` | Only with a single database server |

Thold detects a host-aware registry (the `processes` table is InnoDB, has the
unique `task` key and a `hostname` column, and Cacti provides
`cacti_process_registry_hostname()`), and otherwise keeps its named locks.
Converting the `processes` table by hand on Cacti 1.2.x no longer enables the
registry, because 1.2.x poller maintenance would still remove a live holder
registered by another host.

The worker renews its registry lease at each heartbeat, and a lease left by a
worker that stopped heartbeating for ten minutes is retired so the next worker
can start.  A held lease is also released by a shutdown function, so a worker
that exits without reaching its own release does not hold the slot until the
lease expires.  The worker renews and releases its lease by the registry row it
was given, not by its pid, so a worker on another host with the same pid can
not take it over.

## Usage

The Cacti 1.0 version of thold is designed to work with Device Templates.
Therefore, when you configure a Device Template, you can add default Threshold
Templates to that Device Template and when a Device in Cacti is created with
that Device Template, all the required Thresholds will be created automatically.
Of course, creating stand-alone Thresholds is still supported.

Also new in thold version 1.0 is the ability to create multiple Thresholds per
Data Source.  So, you can have a Baseline Threshold say measuring the rate of
change of a file system, while at the same having a Hi/Low and Time Based
thresholds to notify you of free space low type of events.

Most standalone Thresholds are created from the Graph Management interface in
Cacti.  This process starts with first creating a Threshold Template for the
specific Graph Template in question, and then from Graph Management selecting
the Graphs that you wish to apply this Template to.  Then, from the Cacti
Actions drop down, select 'Create Threshold from Template' and simply select
your desired Threshold Template.  Though this method continues to work today, we
believe that with the support of associating Threshold Templates with Device
Templates, that this method will become less popular over time.

When creating your first Threshold using thold, you need to be first understand
the Threshold Type.  They include: High / Low, Time Based, and Baseline
Deviation.  The High / Low are the easiest to understand.  If the measured value
falls either above or below the High / Low values, for the Min Trigger Duration
specified in the High / Low section, it will trigger an alert.  In the Time
Based Threshold type, the measured value must go above or below the High / Low
values so many times in the measurement window, or the 'Time Period Length'.
Lastly, the Baseline Deviation provides a floating window in the 'Time reference
in the past' to measure change.  If the change in the measured value either goes
up or down by a certain value in that time period, an alert will be triggered.

The Re-Alert Cycle is how often you wish to re-inform either via Email, Syslog,
or SNMP Trap or Inform if the Threshold has not resolved itself before then.

Thold has multiple Data Manipulation types, including: Exact Value, CDEF,
Percentage, and RPN Expression.  The simplest form is the Exact Value data
manipulation where thold simply takes the raw value collected from Cacti's Data
Collector, and applies rules to it.  In the case of COUNTER type data, thold
will convert that to a relative value automatically.  The CDEF data manipulation
allows you to use some, but not all Cacti CDEF's and apply them to Graph Data.
The CDEF's that work, have to leverage one or more of the special types included
in Cacti's CDEF implementation like 'CURRENT_DATASOURCE' to be relative.  The
Percentage Data Manipulation requires you to select the 'primary' Data Source as
the Numerator, and then when selecting 'Percentage', you will be able to select
the Denominator of the percentage calculation.  The most involved Data
Manipulation is the RPN Expression type.  This Data Manipulation type allows you
to use RPN Expressions to determine the value to be evaluated.  It can include
other Data Sources in the Cacti graph in addition to the selected Data Source.
It follows closely RRDtool's RPN logic, and most RRDtool RPN functions are
supported.

### Trigger commands

When 'Enable Command Execution' is on, a Threshold can run a command when it
breaches and when it returns to normal.  The command can use replacement tags
such as `<DESCRIPTION>` or `|query_ifAlias|`.  Thold passes the value of a tag to
the program as text: the shell does not read it as code, and it does not matter
whether the tag stands in double quotes, in single quotes or without quotes:

```
/opt/scripts/alert.sh <HOSTNAME> "Port |query_ifAlias| is at <CURRENTVALUE>"
```

Without quotes, the value of a tag is one argument, except for dates,
durations and `<THOLDTYPE>`, which can have spaces.  An empty value then leaves the argument out; put the
tag in double quotes to keep it.  Line breaks are removed
from the value.  The program itself can still change the text: `echo` of `dash`, for
example, turns `\n` in a value into a line break.  Use `printf '%s\n' <NOTES>` where
that matters.  A value can hold a `/`, so do not use a tag as a file name unless you
control the value.

If a value starts with a `-` and is not a plain number, Thold puts one space in
front of it, so that the program does not read it as an option.  It does this where
the tag stands at the start of an argument or of a shell variable, but not directly
behind `--`, and not in `echo`, `printf`, `test` and `case`.  On Windows it does the same for a
value that starts with a `/`, also behind `--`.  The output of a command that
gets the value, such as `"$(echo <HOSTNAME> | cut -c2-)"`, or that prints a file the
command names twice, cannot stand at the start of an argument; put `--` or some
text in front of it.  Do not use `*` where a file can have the name of a value.

Most of this information is also in the environment of the command, in variables
that start with `THOLD_`, for example `THOLD_HOSTNAME`.  This is the best way to
pass longer text, and the only way for the 'Status Change Command' of a Device,
which takes no arguments.

A tag cannot stand in these places, because its value would not stay text there:

- as the name of the program or script, or as the directory in `cd`;
- in text that another program reads as code, for example the text behind
  `sh -c`, `eval`, `ssh` or `mysql -e`, or a program for `awk` or `sed`;
- in the format of `printf`.  Write `printf 'Device %s is down\n' <HOSTNAME>`;
- in the name of a file behind `>`, `>>`, `<` or `>&`.  Use a tag for a number, as in
  `> /tmp/<THOLD_ID>.log`, or let a script make the name;
- where the shell expects a number, as in `exit`, `shift`, `test -t` or `%d` of
  `printf`, or in a variable that the shell uses itself, such as `COLUMNS`;
- in `${ }`, `$(( ))`, `[[ ]]`, `(( ))`, a pattern of `case` or an array, directly behind a
  backslash, or in a here-document with a quoted delimiter.  Tags for numbers, such
  as `<CURRENTVALUE>`, can stand in `$(( ))`;
- at the start of an argument of `curl`, `wget`, `git`, `mail`, `sendmail`, `mutt`,
  `nc`, `rsync`, `scp`, `tar` or `zip`, where the program could read it as an
  option or as the name of a file.  Put `--` in front of it, as in
  `nc -z -- <HOSTNAME> 80`, or your own text, as in `curl -d "text=<HOSTNAME>"`.
  Text that starts with `-`, `@`, `+` or `<` does not count.  `mail` and `sendmail` do
  not know `--`.  A tag can stand directly behind the usual options for text, such
  as `mail -s`, `git commit -m` or `tar --exclude=`;
- in an option of `curl` that can name a file.  Use `--form-string` instead of `-F`,
  and put the name of the field in front of the tag, as in
  `curl --data-urlencode "text=<HOSTNAME>"` or `-b "id=<HOSTNAME>"`.  In an address
  for `curl`, Thold writes characters such as a space, `[` and `{` in the value as
  `%20`, `%5B` and `%7B`, unless you use `-g`.  A variable that holds a value needs
  `-g` there;
- in the program of `jq`.  Use `jq -n --arg t <HOSTNAME> '{text: $t}'`;
- in a list in braces, such as `{a,b}`.

You can keep the value in a shell variable, as in `M="Down: <HOSTNAME>"; logger
"$M"`.  The variable then follows the same rules as the tag, and it needs double
quotes: the shell splits `$M` or `$(command)` without them at its spaces.  Put
double quotes around a `THOLD_` variable as well, and `--` or some text in front
of it: Thold does not change the value of these variables, so it can start with a
`-`.  A `THOLD_` variable that holds text, and a variable that gets its value from
one, cannot stand in the places above where the shell or `printf` would read the
text again.  In a command with a tag, `$(command)` without double quotes can only run
one simple program such as `date`, `hostname`, `dirname`, `pgrep` or `cat`, without a
variable or a pipe in it.

A command with a tag also cannot do the following, because Thold could not tell
whether the value stays text:

- start a shell, a database client or another program that reads code from its
  input;
- calculate with `(( ))` or `for (( ))`;
- define a function, or use `read`, `let`, `alias` and similar shell commands;
- use another variable in the text behind `sh -c` or `eval`, or as the name of the
  program;
- use `sudo`, `env`, `timeout` and similar commands with an option that Thold does
  not know or whose value can be empty, or `${ }` with more than a name and a plain default.

A command with a `THOLD_` variable that holds text can do more, but only what Thold
can follow.  It can use `${THOLD_NOTES:0:50}`, `%%`, `##`, `/` and `:-` in `${ }`, an array,
`read`, a function written as `name() { }`, and `$(( ))` with numbers, signs and
variables that hold no value.  Thold refuses, also when the command would be harmless:

- `${!NAME}` and any other `${ }`, `BASH_ARGV`, `FUNCNAME` and similar lists of the
  shell, and `$(( ))` with an element of an array or the output of a program other
  than `date`, `cat`, `stat -c %Y` and similar;
- the words `function`, `select`, `coproc`, `let` and `alias`, and `for NAME do` on one
  line.  Write `name() { ...; }` in place of `function name() { ...; }`,
  `N=$((N + 1))` in place of `let N=N+1`, and `for NAME in "$@"; do`;
- a shell, a database client or another program that reads code from its input,
  unless its input is a here-document, a file that the command only names there, or the text of
  `echo` or `printf` without a value.  In place of
  `/opt/gen.sh "$THOLD_HOSTNAME" | mysql db`, put the whole pipe into a script and
  call that with the variable as an argument: `/opt/load.sh "$THOLD_HOSTNAME"`.

The form does not save such a command.  A tag that another plugin adds is checked
when the command runs.  Thold does not run a command that was saved by an earlier
version either; the Cacti log then has a line with the Threshold's number and the
reason.  After an upgrade the poller also logs once which Thresholds and Threshold
Templates have such a command.  Put the code in a script and give it the tag as an
argument, or read the `THOLD_` variable in the script:
```
sh -c 'logger "Device $1 is down"' sh <HOSTNAME>
sh -c 'logger "Device $THOLD_HOSTNAME is down"'
```

This protects the shell command itself.  Thold knows the usual programs that read
code by name, but not all of them, and it cannot check your own scripts or a script
that the command writes and then runs.  If a script passes an argument on to a
program that reads code, the script must quote it.

On Windows the value stands in double quotes, and each character of it that is not a
letter, a digit, a space or one of `. _ : / @ + - # ,` becomes a `_`.  The `THOLD_`
variables keep the full text.  A command with a tag must not have `\"`, `^"` or `""`
inside an argument, and no `\` directly in front of a closing quote or a tag: cmd.exe
and the program do not agree on where such an argument ends.  Use a tag instead of `%THOLD_HOSTNAME%` on the command line
there; in a script, use the variable.

### Threshold Daemon and command line scripts

If you plan on using the Threshold Daemon to increase the scalability of your
thresholds, note that you must modify and install the thold_daemon.service file
into your systemd configuration, and then start and test the service.  If you
fail to perform these steps, thold will appear to not work as expected.

Command line scripts that are not part of polling live in the plugin's `cli/`
directory; run them from the Cacti directory, for example
`php plugins/thold/cli/thresholds.php --auto-create=N`.  Use
`cli/thresholds.php --auto-create=N` (or select Devices, Graph Templates,
Threshold Templates or Graphs with `--host-ids`, `--graph-template`,
`--thold-template` and `--graph-ids`) to create Thresholds from Threshold
Templates, `cli/import.php --filename=N` to import a Threshold Template
exported from the plugin, `cli/apply_realms.php` to grant the Thold realms,
`cli/upgrade.php` to force a database upgrade, `cli/upgrade_legacy.php`
to upgrade an install older than 1.5 (see below), and
`cli/replay_threshold.php` to see what a Hi / Low Threshold would do with past
readings (see [Replaying readings](docs/REPLAY.md)).  These scripts were
previously `cli_thresholds.php`, `cli_import.php` and `extras/`; an upgrade
removes the old copies.

When upgrading the plugin while the Threshold Daemon is running, restart the
`thold_daemon` service (for example `systemctl restart thold_daemon`) after
the upgrade so the long-lived process picks up the new code. On upgrade the
plugin also prunes its own bundled development-only files (for example the
`tests/` directory) from the installed tree.

The plugin upgrades automatically from Thold 1.5 or later. An install older
than 1.5 is left untouched and an error is written to the Cacti log until
you run the legacy upgrade from the Cacti directory:

```
php plugins/thold/cli/upgrade_legacy.php --dry-run   # show what would run
php plugins/thold/cli/upgrade_legacy.php
```

It applies the 1.0.1 to 1.2.4 migrations, records 1.5, and then runs the
normal upgrade to the current release. Installs older than 1.0 are not
supported; uninstall Thold and install the current release instead.

Lastly, please note that several forks of the thold plugin are available from
different sources.  These forks of thold are not necessarily compatible with the
current version of Cacti's thold plugin.  Please be aware of this when
installing thold for the first time.

## Threshold Dashboard

The Thold page opens on its Dashboard tab (`thold_graph.php?action=dashboard`),
a dashboard of cards built on Cacti's shared Card API; the threshold list is
the Thresholds tab (`thold_graph.php?action=thold`).  It needs the View
Thresholds realm, and every card shows only the thresholds the user may see
under Cacti's graph permissions.

- **Site**: a multi-select filter (All Sites, No Site and each Site holding
  thresholds) that scopes every card.  It is remembered per user.  No Site also
  covers devices whose Site was deleted.
- **Timespan**: Cacti's graph timespan, a preset or a custom From/To range.  It
  drives the cards built from the Threshold Log; a card says when the timespan
  reaches back further than the log is kept (Log Retention).
- **Cards**: each card says what it measures and whether it shows the current
  state ("now") or the timespan.

| Card | Shows |
|---|---|
| Threshold Health | Thresholds per state (Alert, Baseline Alert, Warning, Breaching, Ack Required, OK, Disabled) and the share of enabled thresholds within limits |
| Breach Events | New alerts and warnings in the timespan, the change from the previous period, a column per interval and the split by event type |
| Breached Thresholds | Thresholds past their limits now, alerts first, with the current value and how long they have been in that state |
| Breaches by Template | Breaches per threshold template, with the thresholds and those breached now per template |
| Alerts and Restorals | Alerts, warnings and restorals per interval |
| Threshold Types | Thresholds per type (High / Low, Baseline Deviation, Time Based) and those breached now |
| Top Devices | Devices with the most breached thresholds and breaches, linked to their thresholds |
| Noisiest Thresholds | Thresholds that breached most often in the timespan |
| Awaiting Acknowledgment | Thresholds that require an acknowledgment, oldest first |
| Device Status | Up, down and recovering devices among those holding thresholds |
| Run Statistics | The latest threshold check against the polling interval, per data collector with the Threshold Daemon, and the daemon's heartbeat and queue (Configure Thresholds realm) |
| Notification Queue | Notifications pending and retrying now, sent and failed in the timespan (Manage Notification realm) |
| Recent Events | The latest Threshold Log entries |

Cards can be reordered, removed, added back, expanded, opened in a dialog and
refreshed one at a time or together, with an optional auto-refresh.  The layout
and refresh interval are saved per user.  The Card API stylesheets and script
(`css/cards.css`, `css/card-widgets.css`, `js/cards.js`) are copies of Cacti
core's and load only on Cacti releases that do not ship them.

### Caching

The threshold cards are worked out from `thold_data` and the Threshold Log,
which takes a while on a large install.  At the end of each thold run, the main
data collector builds a snapshot of them for every Site over the last day and
keeps it as JSON in `plugin_thold_dashboard_cache`.  It does not do this while
nobody has opened the dashboard for a day.

The dashboard reads the snapshot only when it is exactly what a live read would
show: the timespan is Last Day, and the viewer sees every graph (no
authentication, or graph permissions without exceptions).  The card hints then
say when it was taken ("as of 14:05").  A card's refresh button and Refresh all
read live, and a refresh by such a viewer also rebuilds the snapshot.  Users
with restricted graph permissions, other timespans and the Intropage panels are
always read live.  Device Status, Run Statistics, Notification Queue and Recent
Events are always read live.

### Intropage panels

When the Intropage plugin is installed, every card is also registered as an
Intropage panel (`thold_dash_<card>`): on install, again from the poller when
the definitions change, and withdrawn on uninstall.  The panels are rendered
for each user with that user's permissions, cover the last day, size their
tables to the panel's rows and link to the dashboard for the rest.  They
declare Intropage's `site` filter, so Intropage's Site filter scopes them
exactly as the dashboard's own does.

## Design documents

Proposals that are under discussion live in [docs/](docs/):

- [Notification Delivery Design](docs/notification-delivery-design.md): Notification
  Lists with chat, SMS and incident-tool delivery, graph images and escalation
  through the Alarm Manager and Credentials plugins, and their path into Cacti
  core (1.3).

## Authors

The thold plugin has been in development for well over a decade with increasing
functionality and stability over that time.  There have been several
contributors to thold over the years.  Chief among them are Jimmy Conner, Larry
Adams, and Andreas Braun.  We hope that version 1.0 and beyond are the most
stable and robust versions of thold ever published.  We are always looking for
new ideas.  So, this won't be the last release of thold, you can rest assured of
that.

-----------------------------------------------
Copyright (c) 2004-2026 - The Cacti Group, Inc.

## Optional MCP tool

With Cacti MCP enabled, expose `thold-get-graph-threshold-status` in **Management > MCP > Abilities**. Count thresholds by status for a visible graph on an up device. The tool uses the token owner's existing Cacti permissions.
