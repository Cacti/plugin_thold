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
| [Source branch](https://github.com/Cacti/plugin_thold/blob/develop/INFO) | 1.8.3 | 1.2.29 |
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
lease on its queue slot) in Cacti's process registry rather than in `GET_LOCK()`.
A named lock lives on one database server, so it is neither shared by the nodes
of a Galera cluster or a proxy that spreads connections over them, nor kept
across a failover.  The registry is a table in the Cacti database, so it is
shared by every node once it is InnoDB with a unique key on the task.  Until
then Thold keeps its named locks, which are only safe when every Cacti
connection goes to one database server.  The worker renews its registry lease at
each heartbeat, and a lease left by a worker that stopped heartbeating for the
worker timeout (an hour) is retired so the next worker can start.  The worker
renews and releases its lease by the registry row it was given, not by its pid,
so a worker on another host with the same pid can not take it over.  With more
than one Cacti host sharing the database, use a Cacti release whose poller
maintenance only prunes its own host's registry entries (Cacti/cacti#9353).

#### The process registry must be InnoDB in an HA setup

| Cacti version | `processes` table | Action |
| --- | --- | --- |
| 1.2.32 and later 1.2.x | Converted to InnoDB with the unique `task` key by Cacti itself | None |
| 1.3.0 and later | Converted to InnoDB with the unique `task` key by the 1.3.0 upgrade | None |
| 1.2.29 to 1.2.31 | Created as `MEMORY`, keyed on the pid | Convert it by hand, as below, before relying on Thold's locks in an HA setup |

On Cacti 1.2.29, 1.2.30 or 1.2.31 only, run the same change that 1.2.32 makes,
once, against the Cacti database, on one node and while the poller is stopped
(between poller cycles).  The table is converted to InnoDB first because Galera
does not replicate changes to the rows of a `MEMORY` table, so the `DELETE`
only reaches every node once the table is InnoDB.  The `DELETE` keeps the
newest row of any task registered twice, as the unique key can not be added
while duplicates exist:

```sql
ALTER TABLE processes ENGINE=InnoDB;

DELETE older
	FROM processes AS older
	INNER JOIN processes AS newer
	ON older.tasktype = newer.tasktype
	AND older.taskname = newer.taskname
	AND older.taskid = newer.taskid
	AND older.id < newer.id;

ALTER TABLE processes ADD UNIQUE KEY `task` (`tasktype`, `taskname`, `taskid`);
```

Each node converts its own `MEMORY` rows, and the `DELETE` replicates the rows
it removed rather than its condition, so nodes that held different
registrations still differ afterwards.  On a Galera cluster, stop the poller on
every Cacti host and run `TRUNCATE TABLE processes;` in place of the `DELETE`,
which empties the registry on every node before the key is added.  The
registry only holds short-lived entries, so nothing is lost.

Check the result with:

```sql
SELECT t.ENGINE,
	(SELECT COUNT(*)
		FROM information_schema.STATISTICS AS s
		WHERE s.TABLE_SCHEMA = t.TABLE_SCHEMA
		AND s.TABLE_NAME = t.TABLE_NAME
		AND s.INDEX_NAME = 'task'
		AND s.NON_UNIQUE = 0) AS task_key
	FROM information_schema.TABLES AS t
	WHERE t.TABLE_SCHEMA = SCHEMA()
	AND t.TABLE_NAME = 'processes';
```

which should report `InnoDB` and a `task_key` of 3.  Thold detects the converted
table and uses the registry from then on.  Each process checks the table once, so
after converting it stop a notification worker that is still running
(`thold_notify.php`) and let the poller start a new one, so that every worker
switches to the registry together.  Do not run it on other Cacti versions:
later ones convert the table themselves.  A single database server without
failover does not need the change.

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
`cli/upgrade.php` to force a database upgrade, and `cli/upgrade_legacy.php`
to upgrade an install older than 1.5 (see below).  These scripts were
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
