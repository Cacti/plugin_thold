#!/usr/bin/env python3
"""Behaviour scenarios against the disposable Cacti stack started by stack.sh.

  bdd_live.py --url URL --stack NAME --secrets DIR [--out report.json] [--only TEXT]

Each scenario names one behaviour of the plugin as a plain sentence and drives
it the way an operator or the poller does: CLI commands, HTTP requests with the
form's CSRF token, and poller runs. The database is read to check the outcome.
The stack's containers are NAME-db and NAME-web; DIR holds the generated
passwords for the administrator and the restricted operator.

These scenarios correspond to the behaviour suite of Cacti core's release gate.
Only the standard library is used.
"""

from __future__ import annotations

import argparse
import base64
import html
import json
import re
import subprocess
import sys
import time
import traceback
import urllib.error
import urllib.parse
from html.parser import HTMLParser
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

import live  # noqa: E402

WWW = "/var/www/cacti"
# Plugin realm ids in user_auth_realm are plugin_realms.id + 100.
REALM_OFFSET = 100
# ST_* statuses written to plugin_thold_log (includes/constants.php).
ST_NOTIFYRA, ST_NOTIFYWA, ST_NOTIFYAL, ST_NOTIFYRS, ACKNOWLEDGED = 2, 3, 4, 5, 99
# The restricted operator may view graph 2 (Load Average) and not graph 1 (Processes).
OPERATOR_ID, ALLOWED_GRAPH, DENIED_GRAPH = 10, 2, 1

SCENARIOS: list[tuple[str, str, object]] = []
# Scenario title -> why it is skipped. A reason starts with an issue URL or with
# "defect:" and the file and line; the scenario is written for the correct behaviour.
SKIPPED: dict[str, str] = {}


def scenario(feature: str, title: str, skip: str | None = None):
    def register(function):
        SCENARIOS.append((feature, title, function))
        if skip:
            SKIPPED[title] = skip
        return function

    return register


class ScenarioFailed(AssertionError):
    pass


class Forms(HTMLParser):
    """Every form on a page, with the fields a browser would submit, in document order."""

    def __init__(self) -> None:
        super().__init__(convert_charrefs=True)
        self.forms: list[dict] = []
        self.current: dict | None = None
        self.select: str | None = None
        self.multiple = False
        self.options: list[tuple[str, bool]] = []
        self.textarea: str | None = None
        self.text = ""

    def handle_starttag(self, tag: str, attrs: list[tuple[str, str | None]]) -> None:
        a = {k: (v or "") for k, v in attrs}
        if tag == "form":
            self.current = {"id": a.get("id", ""), "action": a.get("action", ""), "fields": []}
            self.forms.append(self.current)
            return
        if self.current is None or "disabled" in a:
            return
        fields = self.current["fields"]
        name = a.get("name", "")
        if tag == "input" and name:
            kind = a.get("type", "text").lower()
            if kind in ("submit", "button", "image", "reset", "file"):
                return
            if kind in ("checkbox", "radio") and "checked" not in a:
                return
            fields.append((name, a.get("value", "on" if kind == "checkbox" else "")))
        elif tag == "select" and name:
            self.select, self.options, self.multiple = name, [], "multiple" in a
        elif tag == "option" and self.select is not None:
            self.options.append((a.get("value", ""), "selected" in a))
        elif tag == "textarea" and name:
            self.textarea, self.text = name, ""

    def handle_data(self, data: str) -> None:
        if self.textarea is not None:
            self.text += data

    def handle_endtag(self, tag: str) -> None:
        if tag == "form":
            self.current = None
        elif self.current is None:
            return
        elif tag == "select" and self.select is not None:
            chosen = [value for value, selected in self.options if selected]
            # A single select with nothing marked submits its first option; a multiple one submits nothing.
            if not chosen and not self.multiple:
                chosen = [v for v, _ in self.options[:1]]
            self.current["fields"].extend((self.select, value) for value in chosen)
            self.select = None
        elif tag == "textarea" and self.textarea is not None:
            self.current["fields"].append((self.textarea, self.text))
            self.textarea = None


def find_form(page: str, holding: str) -> dict | None:
    """The first form on the page that has a field named holding."""
    parser = Forms()
    parser.feed(page)
    return next((f for f in parser.forms if any(name == holding for name, _ in f["fields"])), None)


def form_values(page: str, holding: str) -> dict[str, str]:
    form = find_form(page, holding)
    return dict(form["fields"]) if form else {}


class Context:
    def __init__(self, args: argparse.Namespace) -> None:
        self.url = args.url
        self.db = f"{args.stack}-db"
        self.web = f"{args.stack}-web"
        self.secrets = Path(args.secrets)
        self.steps: list[str] = []

    # Steps are printed with the scenario so a failure shows how far it got.
    def given(self, text: str) -> None:
        self.steps.append("Given " + text)

    def when(self, text: str) -> None:
        self.steps.append("When " + text)

    def then(self, text: str) -> None:
        self.steps.append("Then " + text)

    def check(self, condition: bool, message: str) -> None:
        if not condition:
            raise ScenarioFailed(message)

    def sql(self, query: str) -> list[list[str]]:
        done = subprocess.run(
            ["docker", "exec", "-i", self.db, "sh", "-c",
             'mariadb -uroot -p"$(cat /run/secrets/db_root)" --batch --raw --skip-column-names cacti'],
            input=query, capture_output=True, text=True, check=False,
        )
        if done.returncode != 0:
            raise ScenarioFailed(f"SQL failed: {done.stderr.strip()}")
        return [line.split("\t") for line in done.stdout.splitlines()]

    def value(self, query: str) -> str | None:
        rows = self.sql(query)
        return rows[0][0] if rows else None

    def run(self, *command: str) -> subprocess.CompletedProcess:
        return subprocess.run(["docker", "exec", "-i", "--workdir", WWW, self.web, *command],
                              capture_output=True, text=True, check=False)

    def poll(self) -> None:
        done = self.run("php", "poller.php", "--force")
        self.check(done.returncode == 0, f"poller.php exited {done.returncode}: {done.stderr.strip()[-300:]}")
        # The poller hands work to background processes; wait until they finish. Name the scripts,
        # as stack.sh does, so a long-running thold_daemon.php cannot stall every poll.
        for _ in range(60):
            if self.run("pgrep", "-f", r"poller\.php|cmd\.php|poller_thold\.php").returncode != 0:
                return
            time.sleep(1)
        raise ScenarioFailed("the poller did not finish")

    def mailed_during(self, action) -> str:
        """The MAILER lines cacti.log gained while the action ran."""
        mark = int(self.run("sh", "-c", "touch log/cacti.log; wc -c < log/cacti.log").stdout.strip() or 0)
        action()
        log = self.run("sh", "-c", f"tail -c +{mark + 1} log/cacti.log").stdout
        return "\n".join(line for line in log.splitlines() if "MAILER" in line)

    def password(self, name: str) -> str:
        return (self.secrets / name).read_text(encoding="utf-8").strip()

    def admin(self) -> live.Session:
        session = live.Session(self.url)
        session.login("admin", self.password("admin"))
        return session

    def operator(self) -> live.Session:
        session = live.Session(self.url)
        session.login("operator", self.password("operator"))
        return session

    def page(self, session: live.Session, path: str, denied_ok: bool = False) -> str:
        """A page that must load cleanly; denied_ok lets a scenario expect a permission denial."""
        status, headers, body = session.get(path)
        problems = [p for p in live.judge(status, headers, body) if not (denied_ok and p == "permission denied")]
        self.check(not problems, f"{path}: {'; '.join(problems)}")
        return body.decode(errors="replace")

    def submit(self, session: live.Session, path: str, holding: str, changes: dict[str, str] | None = None,
               drop: tuple[str, ...] = ()) -> tuple[int, str]:
        """Open a page, fill in the form that has the field holding as a browser would, and post it."""
        form = find_form(self.page(session, path), holding)
        self.check(form is not None, f"{path} has no form with a {holding!r} field")
        fields = [(k, v) for k, v in form["fields"] if k not in (changes or {}) and k not in drop]
        fields += list((changes or {}).items())
        page_url = f"{session.base}/{path}"
        return self.post(session, urllib.parse.urljoin(page_url, form["action"] or page_url.split("?")[0]), fields)

    def post(self, session: live.Session, path: str, fields: list[tuple[str, str]]) -> tuple[int, str]:
        """Post fields to a path under the Cacti URL, or to an absolute URL a form named."""
        url = path if path.startswith("http") else f"{session.base}/{path.lstrip('/')}"
        data = urllib.parse.urlencode(fields).encode()
        try:
            with session.opener.open(url, data=data, timeout=60) as response:
                return response.status, response.read().decode(errors="replace")
        except urllib.error.HTTPError as error:
            return error.code, error.read().decode(errors="replace")

    def csrf(self, session: live.Session, path: str) -> str:
        token = live.CSRF.search(self.page(session, path))
        self.check(token is not None, f"{path} carries no CSRF token")
        return html.unescape(token.group(1))

    def threshold(self, tid: int, graph: int, data_id: int, rrd_id: int, ds: str, **columns: object) -> None:
        """A Hi / Low threshold on one of the installer's data sources, replacing any earlier row with the id."""
        values = {
            "thold_hi": "", "thold_low": "", "thold_warning_hi": "", "thold_warning_low": "",
            "thold_fail_trigger": 1, "thold_warning_fail_trigger": 1, "thold_alert": 0, "thold_fail_count": 0,
            "thold_warning_fail_count": 0, "thold_per_enabled": "on", "thold_enabled": "on", "persist_ack": "",
            "reset_ack": "", "acknowledgment": "", "notify_alert": 0, "notify_warning": 0, "lastread": "",
        }
        values.update(columns)
        assignments = ", ".join(f"{k} = {sql_literal(v)}" for k, v in values.items())
        self.sql(f"""
            DELETE FROM thold_data WHERE id = {tid};
            DELETE FROM plugin_thold_log WHERE threshold_id = {tid};
            INSERT INTO thold_data (id, name, name_cache, local_data_id, data_template_rrd_id, local_graph_id,
                graph_template_id, data_template_id, data_source_name, host_id, thold_type, data_type)
            SELECT {tid}, 'BDD {tid}', 'BDD threshold {tid} [{ds}]', {data_id}, {rrd_id}, {graph},
                gl.graph_template_id, d.data_template_id, '{ds}', 1, 0, 0
            FROM graph_local AS gl JOIN data_template_data AS d ON d.local_data_id = {data_id}
            WHERE gl.id = {graph};
            UPDATE thold_data SET {assignments} WHERE id = {tid};""")

    def processes(self, tid: int = 2, **columns: object) -> None:
        """A threshold on the process count of the installer's device, which is always above zero."""
        rrd = self.value("SELECT id FROM data_template_rrd WHERE local_data_id = 1 AND data_source_name = 'proc'")
        self.threshold(tid, DENIED_GRAPH, 1, int(rrd), "proc", **columns)

    def load(self, tid: int = 3, **columns: object) -> None:
        """A threshold on the load average graph, the one the operator may view."""
        rrd = self.value("SELECT id FROM data_template_rrd WHERE local_data_id = 2 AND data_source_name = 'load_1min'")
        self.threshold(tid, ALLOWED_GRAPH, 2, int(rrd), "load_1min", **columns)

    def plugin_config(self) -> list[str]:
        rows = self.sql("SELECT status, version FROM plugin_config WHERE directory = 'thold'")
        return rows[0] if rows else []

    def row(self, tid: int, *columns: str) -> list[str]:
        rows = self.sql(f"SELECT {', '.join(columns)} FROM thold_data WHERE id = {tid}")
        return rows[0] if rows else []

    def logged(self, tid: int) -> list[list[str]]:
        return self.sql(f"SELECT status, description FROM plugin_thold_log WHERE threshold_id = {tid} ORDER BY id")


def sql_literal(value: object) -> str:
    if isinstance(value, (int, float)):
        return str(value)
    return "'" + str(value).replace("\\", "\\\\").replace("'", "''") + "'"


# ---------------------------------------------------------------- install and upgrade


@scenario("Feature: the plugin installs, enables and upgrades",
          "the plugin installed from the command line is enabled at the version in INFO")
def installed_and_enabled(ctx: Context) -> None:
    ctx.given("the stack installed and enabled the plugin with cli/plugin_manage.php")
    expected = re.search(r"^version\s*=\s*(\S+)", (live.tree() / "INFO").read_text(encoding="utf-8"), re.M).group(1)
    ctx.then(f"plugin_config records it as enabled at {expected}")
    ctx.check(ctx.plugin_config() == ["1", expected], f"plugin_config is {ctx.plugin_config()}")


@scenario("Feature: the plugin installs, enables and upgrades",
          "disabling and enabling the plugin keeps its thresholds")
def disable_enable_keeps_data(ctx: Context) -> None:
    ctx.given("a threshold on the process count")
    ctx.processes(thold_hi=100000)
    ctx.when("the plugin is disabled and enabled again from the command line")
    ctx.run("php", "cli/plugin_manage.php", "--plugin=thold", "--disable")
    disabled = ctx.plugin_config()[0]
    ctx.run("php", "cli/plugin_manage.php", "--plugin=thold", "--enable")
    ctx.then("it was disabled in between, is enabled again and the threshold is still there")
    # plugin_manage.php records a disabled plugin as 4 (installed, disabled); anything but 1 means not running.
    ctx.check(disabled == "4", f"status while disabled was {disabled}")
    ctx.check(ctx.plugin_config()[0] == "1", "the plugin is not enabled again")
    ctx.check(ctx.row(2, "thold_hi") == ["100000"], "the threshold was lost")


@scenario("Feature: the plugin installs, enables and upgrades",
          "an older recorded version is upgraded when an administrator opens a plugin page")
def upgrade_on_page(ctx: Context) -> None:
    current = ctx.plugin_config()[1]
    ctx.given("plugin_config records the earlier release 1.8.2")
    ctx.sql("UPDATE plugin_config SET version = '1.8.2' WHERE directory = 'thold'")
    ctx.when("an administrator opens the threshold status page")
    ctx.page(ctx.admin(), "plugins/thold/thold_graph.php")
    ctx.then(f"the recorded version is {current} again")
    ctx.check(ctx.plugin_config()[1] == current, f"version is {ctx.plugin_config()[1]}")


@scenario("Feature: the plugin installs, enables and upgrades",
          "an install older than the upgrade baseline is left alone and the administrator is told why")
def legacy_left_alone(ctx: Context) -> None:
    current = ctx.plugin_config()[1]
    ctx.given("plugin_config records the legacy version 1.4")
    ctx.sql("UPDATE plugin_config SET version = '1.4' WHERE directory = 'thold'")
    try:
        ctx.when("an administrator opens the threshold status page")
        session = ctx.admin()
        # The refusal is raised as a session message, which Cacti shows on the next page.
        session.get("plugins/thold/thold_graph.php")
        text = ctx.page(session, "plugins/thold/thold_graph.php")
        ctx.then("the version is not changed and the page names the legacy upgrade command")
        ctx.check(ctx.plugin_config()[1] == "1.4", f"version became {ctx.plugin_config()[1]}")
        ctx.check("upgrade_legacy.php" in text, "the page does not mention cli/upgrade_legacy.php")
    finally:
        ctx.sql(f"UPDATE plugin_config SET version = '{current}' WHERE directory = 'thold'")


# ---------------------------------------------------------------- poller


@scenario("Feature: the poller drives a threshold through breach and restoral",
          "a poll with a reading above the high limit puts the threshold in alert and logs it")
def poll_breach(ctx: Context) -> None:
    ctx.given("a threshold on the process count with a high limit of 1")
    ctx.processes(thold_hi=1)
    ctx.when("the poller runs")
    ctx.poll()
    ctx.then("the threshold is in the high alert state with a numeric reading and an alert row in the log")
    alert, count, lastread = ctx.row(2, "thold_alert", "thold_fail_count", "lastread")
    ctx.check(alert == "2" and count == "1", f"thold_alert {alert}, fail count {count}")
    ctx.check(re.fullmatch(r"[0-9.]+", lastread) is not None and float(lastread) > 1, f"lastread {lastread!r}")
    logged = ctx.logged(2)
    ctx.check([r[0] for r in logged] == [str(ST_NOTIFYAL)], f"log statuses {logged}")
    ctx.check(logged[0][1].startswith("ALERT: BDD threshold 2 [proc] went above Threshold of 1"), logged[0][1])


@scenario("Feature: the poller drives a threshold through breach and restoral",
          "a poll with the reading back inside the limits restores the threshold and logs the restoral")
def poll_restoral(ctx: Context) -> None:
    ctx.given("a threshold in alert after a poll above its high limit")
    ctx.processes(thold_hi=1)
    ctx.poll()
    ctx.when("the high limit is raised above the reading and the poller runs again")
    ctx.sql("UPDATE thold_data SET thold_hi = '100000' WHERE id = 2")
    ctx.poll()
    ctx.then("the threshold is normal again and the log holds the alert followed by the restoral")
    ctx.check(ctx.row(2, "thold_alert", "thold_fail_count") == ["0", "0"], f"state {ctx.row(2, 'thold_alert', 'thold_fail_count')}")
    statuses = [r[0] for r in ctx.logged(2)]
    ctx.check(statuses == [str(ST_NOTIFYAL), str(ST_NOTIFYRS)], f"log statuses {statuses}")


@scenario("Feature: the poller drives a threshold through breach and restoral",
          "a reading between the warning and alert limits is logged as a warning")
def poll_warning(ctx: Context) -> None:
    ctx.given("a threshold on the process count with a warning limit of 1 and an alert limit far above")
    ctx.processes(thold_hi=100000, thold_warning_hi=1)
    ctx.when("the poller runs")
    ctx.poll()
    ctx.then("a warning is logged and the alert counter is untouched")
    statuses = [r[0] for r in ctx.logged(2)]
    ctx.check(statuses == [str(ST_NOTIFYWA)], f"log statuses {statuses}")
    ctx.check(ctx.row(2, "thold_warning_fail_count", "thold_fail_count") == ["1", "0"], "counters")


@scenario("Feature: the poller drives a threshold through breach and restoral",
          "a threshold with a fail trigger of two stays quiet on the first breach and alerts on the second")
def poll_trigger(ctx: Context) -> None:
    ctx.given("a threshold on the process count with a high limit of 1 and a fail trigger of 2")
    ctx.processes(thold_hi=1, thold_fail_trigger=2)
    ctx.when("the poller runs once")
    ctx.poll()
    first = ctx.logged(2)
    ctx.when("the poller runs a second time")
    ctx.poll()
    ctx.then("nothing is logged after the first poll and the alert is logged after the second")
    ctx.check(first == [], f"first poll logged {first}")
    ctx.check([r[0] for r in ctx.logged(2)] == [str(ST_NOTIFYAL)], f"second poll logged {ctx.logged(2)}")
    ctx.check(ctx.row(2, "thold_fail_count") == ["2"], "the fail count is not 2")


@scenario("Feature: the poller drives a threshold through breach and restoral",
          "a disabled threshold is not evaluated by the poller")
def poll_disabled(ctx: Context) -> None:
    ctx.given("two thresholds breaching the same reading, one of them disabled")
    ctx.processes(thold_hi=1, thold_per_enabled="")
    ctx.processes(tid=4, thold_hi=1)
    ctx.when("the poller runs")
    ctx.poll()
    ctx.then("the enabled one is in alert and the disabled one is not and logged nothing")
    ctx.check(ctx.row(4, "thold_alert") == ["2"], "the enabled control threshold was not evaluated")
    ctx.check(ctx.row(2, "thold_alert") == ["0"] and ctx.logged(2) == [], "the disabled threshold was evaluated")


@scenario("Feature: the poller drives a threshold through breach and restoral",
          "turning all thresholds off globally stops the poller evaluating them")
def poll_global_disable(ctx: Context) -> None:
    ctx.given("a breaching threshold and the All Thresholds Disabled setting on")
    ctx.processes(thold_hi=1)
    ctx.sql("REPLACE INTO settings (name, value) VALUES ('thold_disable_all', 'on')")
    try:
        ctx.when("the poller runs")
        ctx.poll()
        ctx.then("the reading is still stored but nothing is logged for the threshold")
        ctx.check(re.fullmatch(r"[0-9.]+", ctx.row(2, "lastread")[0]) is not None, "the poller stored no reading")
        ctx.check(ctx.logged(2) == [] and ctx.row(2, "thold_alert") == ["0"], f"logged {ctx.logged(2)}")
    finally:
        ctx.sql("DELETE FROM settings WHERE name = 'thold_disable_all'")


@scenario("Feature: the poller drives a threshold through breach and restoral",
          "an alert is handed to the mailer for the notification list's address")
def poll_mail(ctx: Context) -> None:
    ctx.given("a breaching threshold notifying the seeded list and a mark in cacti.log")
    ctx.processes(thold_hi=1, notify_alert=1)
    mark = int(ctx.run("sh", "-c", "touch log/cacti.log; wc -c < log/cacti.log").stdout.strip() or 0)
    ctx.when("the poller runs")
    ctx.poll()
    log = ctx.run("sh", "-c", f"tail -c +{mark + 1} log/cacti.log").stdout
    ctx.then("Cacti's mailer was asked to send the alert to the list's address")
    ctx.check(re.search(r"to 'gate@example\.invalid'.*Subject 'ALERT: BDD threshold 2 \[proc\]", log) is not None,
              "no mail to the list's address in cacti.log")


# ---------------------------------------------------------------- acknowledgment


@scenario("Feature: an operator acknowledges an alerting threshold",
          "a breach on a threshold that persists acknowledgment waits for the operator")
def ack_required(ctx: Context) -> None:
    ctx.given("a breaching threshold with persistent acknowledgment")
    ctx.processes(thold_hi=1, persist_ack="on")
    ctx.when("the poller runs")
    ctx.poll()
    ctx.then("the threshold is flagged as waiting for acknowledgment")
    ctx.check(ctx.row(2, "acknowledgment") == ["on"], f"acknowledgment {ctx.row(2, 'acknowledgment')}")


@scenario("Feature: an operator acknowledges an alerting threshold",
          "an administrator acknowledges an alerting threshold through the confirmation form")
def ack_confirm(ctx: Context) -> None:
    ctx.given("a threshold waiting for acknowledgment")
    ctx.processes(thold_hi=1, persist_ack="on")
    ctx.poll()
    ctx.when("an administrator confirms the acknowledgment with a comment")
    status, _ = ctx.submit(ctx.admin(), "plugins/thold/thold_graph.php?action=ack&threshold_id=2", "message",
                           {"message": "fan replaced"})
    ctx.then("the flag is cleared and the log records the acknowledgment with the comment")
    ctx.check(status == 200, f"HTTP {status}")
    ctx.check(ctx.row(2, "acknowledgment") == [""], f"acknowledgment {ctx.row(2, 'acknowledgment')}")
    acks = [r for r in ctx.logged(2) if r[0] == str(ACKNOWLEDGED)]
    ctx.check(len(acks) == 1 and 'Additional Comments: "fan replaced"' in acks[0][1], f"log {ctx.logged(2)}")


@scenario("Feature: an operator acknowledges an alerting threshold",
          "a re-alert is held back after acknowledgment when the threshold resets acknowledgment")
def ack_suspends_realert(ctx: Context) -> None:
    ctx.given("an alerting threshold that resets acknowledgment and repeats every poll")
    ctx.processes(thold_hi=1, reset_ack="on", repeat_alert=1, notify_alert=1)
    first = ctx.mailed_during(ctx.poll)
    ctx.given("an operator acknowledged it")
    ctx.sql("UPDATE thold_data SET acknowledgment = '' WHERE id = 2")
    ctx.when("the poller runs again while the reading is still above the limit")
    second = ctx.mailed_during(ctx.poll)
    ctx.then("the first alert was mailed, and the re-alert is logged but not mailed")
    ctx.check("BDD threshold 2 [proc]" in first, "the first alert was not handed to the mailer")
    ctx.check([r[0] for r in ctx.logged(2)][-1:] == [str(ST_NOTIFYRA)], f"log {ctx.logged(2)}")
    ctx.check("BDD threshold 2 [proc]" not in second, "the re-alert was mailed")


# ---------------------------------------------------------------- forms


@scenario("Feature: an administrator manages thresholds through the forms",
          "an administrator sees a threshold in the threshold management list")
def list_shows(ctx: Context) -> None:
    ctx.given("a threshold on the load average")
    ctx.load(thold_hi=432)
    ctx.when("an administrator opens the threshold management list")
    text = ctx.page(ctx.admin(), "plugins/thold/thold.php?rfilter=&rows=-1")
    ctx.then("its name is listed")
    ctx.check("BDD threshold 3 [load_1min]" in text, "the threshold is not listed")


@scenario("Feature: an administrator manages thresholds through the forms",
          "the edit form shows the threshold's stored limits")
def edit_form_values(ctx: Context) -> None:
    ctx.given("a threshold with a high limit of 432 and a low limit of 12")
    ctx.load(thold_hi=432, thold_low=12)
    ctx.when("an administrator opens its edit form")
    fields = form_values(ctx.page(ctx.admin(), "plugins/thold/thold.php?action=edit&id=3"), "thold_hi")
    ctx.then("the limit fields hold those values")
    ctx.check(fields.get("thold_hi") == "432" and fields.get("thold_low") == "12", f"fields {fields.get('thold_hi')}, {fields.get('thold_low')}")


@scenario("Feature: an administrator manages thresholds through the forms",
          "an administrator changes a threshold's limits through the edit form")
def edit_form_save(ctx: Context) -> None:
    ctx.given("a threshold with a high limit of 432")
    ctx.load(thold_hi=432, thold_low=12)
    ctx.when("an administrator saves the edit form with a high limit of 77 and a fail trigger of 3")
    status, _ = ctx.submit(ctx.admin(), "plugins/thold/thold.php?action=edit&id=3", "thold_hi",
                           {"thold_hi": "77", "thold_fail_trigger": "3"})
    ctx.then("the new values are stored")
    ctx.check(status == 200, f"HTTP {status}")
    ctx.check(ctx.row(3, "thold_hi", "thold_low", "thold_fail_trigger") == ["77", "12", "3"], f"row {ctx.row(3, 'thold_hi', 'thold_low', 'thold_fail_trigger')}")


@scenario("Feature: an administrator manages thresholds through the forms",
          "a form posted without the CSRF token changes nothing")
def csrf_refused(ctx: Context) -> None:
    ctx.given("a threshold with a high limit of 432")
    ctx.load(thold_hi=432)
    session = ctx.admin()
    ctx.when("the edit form is posted without its CSRF token, then with it")
    ctx.submit(session, "plugins/thold/thold.php?action=edit&id=3", "thold_hi", {"thold_hi": "1"}, drop=("__csrf_magic",))
    without = ctx.row(3, "thold_hi")
    ctx.submit(session, "plugins/thold/thold.php?action=edit&id=3", "thold_hi", {"thold_hi": "2"})
    ctx.then("only the post with the token changed the limit")
    ctx.check(without == ["432"], f"thold_hi after the post without a token is {without}")
    ctx.check(ctx.row(3, "thold_hi") == ["2"], "the post with the token did not save either")


@scenario("Feature: an administrator manages thresholds through the forms",
          "a save that leaves every limit empty is refused")
def save_requires_limit(ctx: Context) -> None:
    ctx.given("a threshold with a high limit of 432")
    ctx.load(thold_hi=432, thold_low=12)
    session = ctx.admin()
    ctx.when("an administrator saves the form with every limit empty, then with a high limit of 300")
    ctx.submit(session, "plugins/thold/thold.php?action=edit&id=3", "thold_hi",
               {"thold_hi": "", "thold_low": "", "thold_warning_hi": "", "thold_warning_low": ""})
    refused = ctx.row(3, "thold_hi", "thold_low")
    ctx.submit(session, "plugins/thold/thold.php?action=edit&id=3", "thold_hi", {"thold_hi": "300"})
    ctx.then("the empty save changed nothing and the valid one was stored")
    ctx.check(refused == ["432", "12"], f"row after the empty save {refused}")
    ctx.check(ctx.row(3, "thold_hi") == ["300"], "the valid save was not stored")


@scenario("Feature: an administrator manages thresholds through the forms",
          "an administrator disables and re-enables a threshold from the list actions")
def list_actions(ctx: Context) -> None:
    ctx.given("an enabled threshold")
    ctx.load(thold_hi=432)
    session = ctx.admin()
    token = ctx.csrf(session, "plugins/thold/thold.php")
    selected = 'a:1:{i:0;s:1:"3";}'
    ctx.when("an administrator applies the Disable action to it")
    ctx.post(session, "plugins/thold/thold.php", [("__csrf_magic", token), ("drp_action", "3"), ("selected_items", selected), ("action", "actions")])
    disabled = ctx.row(3, "thold_per_enabled")
    ctx.when("then applies the Enable action")
    token = ctx.csrf(session, "plugins/thold/thold.php")
    ctx.post(session, "plugins/thold/thold.php", [("__csrf_magic", token), ("drp_action", "2"), ("selected_items", selected), ("action", "actions")])
    ctx.then("it was disabled and is enabled again")
    ctx.check(disabled == [""], f"after Disable thold_per_enabled is {disabled}")
    ctx.check(ctx.row(3, "thold_per_enabled") == ["on"], f"after Enable thold_per_enabled is {ctx.row(3, 'thold_per_enabled')}")


@scenario("Feature: an administrator manages thresholds through the forms",
          "disabling a threshold from its row link clears its alert state")
def row_disable(ctx: Context) -> None:
    ctx.given("a threshold in alert")
    ctx.load(thold_hi=432, thold_alert=2, thold_fail_count=3)
    ctx.when("an administrator follows its Disable link")
    ctx.admin().get("plugins/thold/thold.php?action=disable&id=3")
    ctx.then("it is disabled with its alert state and counters reset")
    ctx.check(ctx.row(3, "thold_per_enabled", "thold_alert", "thold_fail_count") == ["", "0", "0"], f"row {ctx.row(3, 'thold_per_enabled', 'thold_alert', 'thold_fail_count')}")


@scenario("Feature: an administrator manages thresholds through the forms",
          "an administrator deletes a threshold and its log from the list actions")
def list_delete(ctx: Context) -> None:
    ctx.given("a threshold with a log row")
    ctx.load(tid=4, thold_hi=432)
    ctx.sql("INSERT INTO plugin_thold_log (time, host_id, local_graph_id, threshold_id, threshold_value, current, status, type, description) VALUES (UNIX_TIMESTAMP(), 1, 2, 4, '1', '2', 4, 0, 'BDD')")
    session = ctx.admin()
    token = ctx.csrf(session, "plugins/thold/thold.php")
    ctx.when("an administrator applies the Delete action to it")
    ctx.post(session, "plugins/thold/thold.php", [("__csrf_magic", token), ("drp_action", "1"), ("selected_items", 'a:1:{i:0;s:1:"4";}'), ("action", "actions")])
    ctx.then("the threshold and its log rows are gone")
    ctx.check(ctx.row(4, "id") == [] and ctx.logged(4) == [], "the threshold or its log survived")


@scenario("Feature: an administrator manages thresholds through the forms",
          "an administrator creates a notification list through its form")
def notify_list_create(ctx: Context) -> None:
    ctx.given("no list named BDD on-call")
    ctx.sql("DELETE FROM plugin_notification_lists WHERE name = 'BDD on-call'")
    ctx.when("an administrator saves the new-list form")
    ctx.submit(ctx.admin(), "plugins/thold/notify_lists.php?action=edit", "emails",
               {"name": "BDD on-call", "description": "Night shift", "emails": "oncall@example.invalid"})
    ctx.then("the list is stored with its address")
    rows = ctx.sql("SELECT emails, description FROM plugin_notification_lists WHERE name = 'BDD on-call'")
    ctx.check(rows == [["oncall@example.invalid", "Night shift"]], f"rows {rows}")


@scenario("Feature: an administrator manages thresholds through the forms",
          "thresholds are created on a device from the templates assigned to it")
def autocreate_from_template(ctx: Context) -> None:
    ctx.given("the seeded threshold template assigned to the device and no threshold made from it")
    ctx.sql("""UPDATE thold_template SET thold_hi = '80' WHERE id = 1;
        DELETE FROM thold_data WHERE thold_template_id = 1;
        DELETE FROM plugin_thold_host WHERE thold_template_id = 1;
        INSERT INTO plugin_thold_host (host_id, thold_template_id) VALUES (1, 1);""")
    ctx.when("an administrator asks for thresholds to be created for the device")
    ctx.admin().get("plugins/thold/thold.php?action=autocreate&host_id=1")
    ctx.then("a threshold linked to the template exists on the device's load average data source")
    rows = ctx.sql("SELECT host_id, data_source_name, thold_hi FROM thold_data WHERE thold_template_id = 1")
    ctx.check(rows == [["1", "load_1min", "80"]], f"rows {rows}")


@scenario("Feature: an administrator manages thresholds through the forms",
          "the command line creates thresholds from templates for a device")
def cli_autocreate(ctx: Context) -> None:
    ctx.given("the seeded template assigned to the device and no threshold made from it")
    ctx.sql("""UPDATE thold_template SET thold_hi = '80' WHERE id = 1;
        DELETE FROM thold_data WHERE thold_template_id = 1;
        DELETE FROM plugin_thold_host WHERE thold_template_id = 1;
        INSERT INTO plugin_thold_host (host_id, thold_template_id) VALUES (1, 1);""")
    ctx.when("cli/thresholds.php --auto-create=1 runs")
    done = ctx.run("php", "plugins/thold/cli/thresholds.php", "--auto-create=1")
    ctx.then("the threshold is created")
    ctx.check(ctx.value("SELECT COUNT(*) FROM thold_data WHERE thold_template_id = 1 AND host_id = 1") == "1",
              f"no threshold created: {done.stdout.strip()} {done.stderr.strip()}")


@scenario("Feature: an administrator manages thresholds through the forms",
          "a template change propagates to thresholds that use the template")
def template_propagation(ctx: Context) -> None:
    ctx.given("a threshold created from the seeded template with template use on")
    ctx.sql("""UPDATE thold_template SET thold_hi = '80' WHERE id = 1;
        DELETE FROM thold_data WHERE thold_template_id = 1;
        DELETE FROM plugin_thold_host WHERE thold_template_id = 1;
        INSERT INTO plugin_thold_host (host_id, thold_template_id) VALUES (1, 1);""")
    ctx.run("php", "plugins/thold/cli/thresholds.php", "--auto-create=1")
    ctx.when("an administrator saves the template with a high limit of 95")
    ctx.submit(ctx.admin(), "plugins/thold/thold_templates.php?action=edit&id=1", "thold_hi", {"thold_hi": "95"})
    ctx.then("the template and its threshold carry the new limit")
    ctx.check(ctx.value("SELECT thold_hi FROM thold_template WHERE id = 1") == "95", "the template was not saved")
    ctx.check(ctx.value("SELECT thold_hi FROM thold_data WHERE thold_template_id = 1 AND template_enabled = 'on'") == "95",
              "the change did not reach the threshold")


@scenario("Feature: an administrator manages thresholds through the forms",
          "saving a threshold that uses its template keeps the template's limits")
def template_overrides_save(ctx: Context) -> None:
    ctx.given("a threshold created from the seeded template with template use on")
    ctx.sql("""UPDATE thold_template SET thold_hi = '80' WHERE id = 1;
        DELETE FROM thold_data WHERE thold_template_id = 1;
        DELETE FROM plugin_thold_host WHERE thold_template_id = 1;
        INSERT INTO plugin_thold_host (host_id, thold_template_id) VALUES (1, 1);""")
    ctx.run("php", "plugins/thold/cli/thresholds.php", "--auto-create=1")
    tid = ctx.value("SELECT id FROM thold_data WHERE thold_template_id = 1 AND template_enabled = 'on'")
    ctx.check(tid is not None, "no threshold was created from the template")
    # Another threshold on the same data source would receive the update instead (see the skipped scenario below).
    ctx.sql(f"DELETE FROM thold_data WHERE local_data_id = 2 AND id <> {tid}")
    ctx.given("its stored high limit has drifted to 5")
    ctx.sql(f"UPDATE thold_data SET thold_hi = '5' WHERE id = {tid}")
    ctx.when("an administrator saves its edit form with a high limit of 1")
    ctx.submit(ctx.admin(), f"plugins/thold/thold.php?action=edit&id={tid}", "thold_hi", {"thold_hi": "1"})
    ctx.then("the threshold carries the template's high limit of 80 again")
    ctx.check(ctx.value(f"SELECT thold_hi FROM thold_data WHERE id = {tid}") == "80",
              f"thold_hi {ctx.value(f'SELECT thold_hi FROM thold_data WHERE id = {tid}')}")


@scenario("Feature: an administrator manages thresholds through the forms",
          "saving a template-linked threshold updates that threshold when another one watches the same data source",
          skip="https://github.com/Cacti/plugin_thold/issues/945 includes/threshold_api.php:420 the template-enabled save looks the threshold up by data source "
               "alone and updates whichever row matches, not the threshold being edited")
def template_save_with_sibling(ctx: Context) -> None:
    ctx.given("a threshold created from the seeded template and a manual threshold on the same data source")
    ctx.sql("""UPDATE thold_template SET thold_hi = '80' WHERE id = 1;
        DELETE FROM thold_data WHERE local_data_id = 2;
        DELETE FROM plugin_thold_host WHERE thold_template_id = 1;
        INSERT INTO plugin_thold_host (host_id, thold_template_id) VALUES (1, 1);""")
    ctx.load(thold_hi=432)
    ctx.run("php", "plugins/thold/cli/thresholds.php", "--auto-create=1")
    tid = ctx.value("SELECT id FROM thold_data WHERE thold_template_id = 1 AND template_enabled = 'on'")
    ctx.sql(f"UPDATE thold_data SET thold_hi = '5' WHERE id = {tid}")
    ctx.when("an administrator saves the template-linked threshold's edit form")
    ctx.submit(ctx.admin(), f"plugins/thold/thold.php?action=edit&id={tid}", "thold_hi", {})
    ctx.then("that threshold carries the template's limit and the manual one is untouched")
    ctx.check(ctx.value(f"SELECT thold_hi FROM thold_data WHERE id = {tid}") == "80", "the edited threshold was not updated")
    ctx.check(ctx.row(3, "thold_hi") == ["432"], "the manual threshold was changed")


# ---------------------------------------------------------------- restricted operator (#940)


def make_operator(ctx: Context) -> None:
    # The password is generated into a file by live.sh and hashed inside the container.
    digest = ctx.run("php", "-r", 'echo password_hash(trim(file_get_contents("/run/secrets/operator")), PASSWORD_DEFAULT);').stdout
    realms = ctx.sql("SELECT id FROM plugin_realms WHERE plugin = 'thold' AND (file LIKE 'thold.php%' OR file LIKE 'thold_graph.php%')")
    values = ", ".join(f"({int(r[0]) + REALM_OFFSET}, {OPERATOR_ID})" for r in realms)
    ctx.sql(f"""
        DELETE FROM user_auth WHERE id = {OPERATOR_ID};
        DELETE FROM user_auth_perms WHERE user_id = {OPERATOR_ID};
        DELETE FROM user_auth_realm WHERE user_id = {OPERATOR_ID};
        INSERT INTO user_auth (id, username, password, realm, full_name, must_change_password, password_change, enabled,
            policy_graphs, policy_trees, policy_hosts, policy_graph_templates)
        VALUES ({OPERATOR_ID}, 'operator', {sql_literal(digest)}, 0, 'Operator', '', '', 'on', 2, 2, 2, 2);
        INSERT INTO user_auth_perms (user_id, item_id, type) VALUES ({OPERATOR_ID}, {ALLOWED_GRAPH}, 1);
        INSERT INTO user_auth_realm (realm_id, user_id) VALUES (7, {OPERATOR_ID}), (8, {OPERATOR_ID}), {values};""")
    # Core realms 7 (View Graphs) and 8 (Console Access) let the operator reach graph and console pages at all.


def operator_with_thresholds(ctx: Context) -> live.Session:
    ctx.given("an operator who may view the load average graph and not the processes graph")
    make_operator(ctx)
    ctx.given("a threshold on each graph, both in alert")
    ctx.processes(thold_hi=432, thold_alert=2, thold_fail_count=1, acknowledgment="on", reset_ack="on")
    ctx.load(thold_hi=432, thold_alert=2, thold_fail_count=1, acknowledgment="on", reset_ack="on")
    return ctx.operator()


@scenario("Feature: a restricted operator only reaches thresholds on graphs they may view",
          "the operator's status list shows the threshold on the allowed graph only")
def operator_status_list(ctx: Context) -> None:
    session = operator_with_thresholds(ctx)
    ctx.when("the operator opens the threshold status list with all states")
    text = ctx.page(session, "plugins/thold/thold_graph.php?action=thold&state=-1&rows=-1&rfilter=")
    ctx.then("the load average threshold is listed and the processes threshold is not")
    ctx.check("BDD threshold 3 [load_1min]" in text, "the allowed threshold is missing")
    ctx.check("BDD threshold 2 [proc]" not in text, "the denied threshold is listed")


@scenario("Feature: a restricted operator only reaches thresholds on graphs they may view",
          "the operator's threshold log shows only entries of allowed graphs")
def operator_log(ctx: Context) -> None:
    session = operator_with_thresholds(ctx)
    ctx.sql("""INSERT INTO plugin_thold_log (time, host_id, local_graph_id, threshold_id, threshold_value, current, status, type, description) VALUES
        (UNIX_TIMESTAMP(), 1, 1, 2, '1', '2', 4, 0, 'BDD denied entry'), (UNIX_TIMESTAMP(), 1, 2, 3, '1', '2', 4, 0, 'BDD allowed entry')""")
    ctx.when("the operator opens the threshold log")
    text = ctx.page(session, "plugins/thold/thold_graph.php?action=log&rows=-1&rfilter=&status=-1")
    ctx.then("only the entry for the allowed graph is shown")
    ctx.check("BDD allowed entry" in text and "BDD denied entry" not in text, "the log is not filtered by graph permission")


@scenario("Feature: a restricted operator only reaches thresholds on graphs they may view",
          "the operator can open the edit form of a threshold on an allowed graph")
def operator_edit_allowed(ctx: Context) -> None:
    session = operator_with_thresholds(ctx)
    ctx.when("the operator opens the edit form of the load average threshold")
    fields = form_values(ctx.page(session, "plugins/thold/thold.php?action=edit&id=3"), "thold_hi")
    ctx.then("the form is shown with the threshold's limit")
    ctx.check(fields.get("thold_hi") == "432", "the edit form is not shown")


@scenario("Feature: a restricted operator only reaches thresholds on graphs they may view",
          "the operator cannot open the edit form of a threshold on a denied graph")
def operator_edit_denied(ctx: Context) -> None:
    session = operator_with_thresholds(ctx)
    ctx.when("the operator opens the edit forms of the processes and the load average thresholds")
    denied = ctx.page(session, "plugins/thold/thold.php?action=edit&id=2", denied_ok=True)
    allowed = form_values(ctx.page(session, "plugins/thold/thold.php?action=edit&id=3"), "thold_hi")
    ctx.then("the form is shown for the allowed graph only")
    ctx.check(allowed.get("thold_hi") == "432", "the allowed edit form is not shown either")
    ctx.check(find_form(denied, "thold_hi") is None, "the edit form of a denied threshold was shown")


@scenario("Feature: a restricted operator only reaches thresholds on graphs they may view",
          "a threshold with no graph of its own is judged by the graph of its data source")
def operator_no_graph(ctx: Context) -> None:
    session = operator_with_thresholds(ctx)
    ctx.given("both thresholds lose their stored graph id")
    ctx.sql("UPDATE thold_data SET local_graph_id = 0 WHERE id IN (2, 3)")
    ctx.when("the operator opens both edit forms and follows both Disable links")
    allowed = form_values(session.get("plugins/thold/thold.php?action=edit&id=3")[2].decode(errors="replace"), "thold_hi")
    denied = form_values(session.get("plugins/thold/thold.php?action=edit&id=2")[2].decode(errors="replace"), "thold_hi")
    session.get("plugins/thold/thold.php?action=disable&id=2")
    session.get("plugins/thold/thold.php?action=disable&id=3")
    ctx.then("the threshold whose data source is on the allowed graph opens and disables; the other does neither")
    ctx.check(allowed.get("thold_hi") == "432" and "thold_hi" not in denied, f"edit forms {allowed.get('thold_hi')!r} / {denied.get('thold_hi')!r}")
    ctx.check(ctx.row(3, "thold_per_enabled") == [""] and ctx.row(2, "thold_per_enabled") == ["on"], "Disable ignored the data source's graph")


@scenario("Feature: a restricted operator only reaches thresholds on graphs they may view",
          "the operator cannot disable a threshold on a denied graph from its row link")
def operator_disable_denied(ctx: Context) -> None:
    session = operator_with_thresholds(ctx)
    ctx.when("the operator follows the Disable links of both thresholds on both pages that offer them")
    for page in ("thold.php", "thold_graph.php"):
        for tid in (2, 3):
            session.get(f"plugins/thold/{page}?action=disable&id={tid}")
    ctx.then("the denied threshold stays enabled and in alert while the allowed one is disabled")
    ctx.check(ctx.row(3, "thold_per_enabled") == [""], "the allowed threshold was not disabled either")
    ctx.check(ctx.row(2, "thold_per_enabled", "thold_alert") == ["on", "2"], f"row {ctx.row(2, 'thold_per_enabled', 'thold_alert')}")


@scenario("Feature: a restricted operator only reaches thresholds on graphs they may view",
          "the operator can disable a threshold on an allowed graph from its row link")
def operator_disable_allowed(ctx: Context) -> None:
    session = operator_with_thresholds(ctx)
    ctx.when("the operator follows the Disable link of the load average threshold")
    session.get("plugins/thold/thold_graph.php?action=disable&id=3")
    ctx.then("the threshold is disabled")
    ctx.check(ctx.row(3, "thold_per_enabled") == [""], f"row {ctx.row(3, 'thold_per_enabled')}")


@scenario("Feature: a restricted operator only reaches thresholds on graphs they may view",
          "the operator's list actions skip thresholds on denied graphs")
def operator_actions(ctx: Context) -> None:
    session = operator_with_thresholds(ctx)
    token = ctx.csrf(session, "plugins/thold/thold.php")
    ctx.when("the operator applies Disable to both thresholds")
    ctx.post(session, "plugins/thold/thold.php", [("__csrf_magic", token), ("drp_action", "3"),
             ("selected_items", 'a:2:{i:0;s:1:"2";i:1;s:1:"3";}'), ("action", "actions")])
    ctx.then("only the threshold on the allowed graph is disabled")
    ctx.check(ctx.row(2, "thold_per_enabled") == ["on"], "the denied threshold was disabled")
    ctx.check(ctx.row(3, "thold_per_enabled") == [""], "the allowed threshold was not disabled")


@scenario("Feature: a restricted operator only reaches thresholds on graphs they may view",
          "the operator cannot acknowledge a threshold on a denied graph")
def operator_ack_denied(ctx: Context) -> None:
    session = operator_with_thresholds(ctx)
    token = ctx.csrf(session, "plugins/thold/thold.php")
    ctx.when("the operator posts the acknowledgment of both thresholds")
    for tid in (2, 3):
        ctx.post(session, "plugins/thold/thold_graph.php", [("__csrf_magic", token), ("action", "ack_confirm"), ("threshold_id", str(tid)), ("message", "x")])
    ctx.then("only the allowed threshold is acknowledged")
    ctx.check(ctx.row(2, "acknowledgment") == ["on"], "the denied threshold was acknowledged")
    ctx.check(ctx.row(3, "acknowledgment") == [""], "the allowed threshold was not acknowledged")


@scenario("Feature: a restricted operator only reaches thresholds on graphs they may view",
          "the operator cannot suspend notifications of a threshold on a denied graph")
def operator_suspend_denied(ctx: Context) -> None:
    session = operator_with_thresholds(ctx)
    ctx.when("the operator follows the suspend link of both thresholds")
    session.get("plugins/thold/thold_graph.php?action=reset_ack&threshold_id=2")
    session.get("plugins/thold/thold_graph.php?action=reset_ack&threshold_id=3")
    ctx.then("only the allowed threshold is suspended")
    ctx.check(ctx.row(2, "acknowledgment") == ["on"] and ctx.row(3, "acknowledgment") == [""],
              f"acknowledgment {ctx.row(2, 'acknowledgment')} / {ctx.row(3, 'acknowledgment')}")


@scenario("Feature: a restricted operator only reaches thresholds on graphs they may view",
          "the operator cannot save changes to a threshold on a denied graph")
def operator_save_denied(ctx: Context) -> None:
    session = operator_with_thresholds(ctx)
    ctx.given("an administrator's copy of the processes threshold's edit form")
    form = find_form(ctx.page(ctx.admin(), "plugins/thold/thold.php?action=edit&id=2"), "thold_hi")
    ctx.check(form is not None, "the administrator's edit form is missing")
    token = ctx.csrf(session, "plugins/thold/thold.php?action=edit&id=3")
    fields = [(k, v) for k, v in form["fields"] if k not in ("__csrf_magic", "thold_hi")] + [("__csrf_magic", token), ("thold_hi", "1")]
    ctx.when("the operator posts that form with a new high limit, and their own form for the allowed threshold")
    ctx.post(session, "plugins/thold/thold.php", fields)
    ctx.submit(session, "plugins/thold/thold.php?action=edit&id=3", "thold_hi", {"thold_hi": "7"})
    ctx.then("the denied threshold keeps its limit and the allowed one takes the new one")
    ctx.check(ctx.row(3, "thold_hi") == ["7"], "the operator could not save the allowed threshold either")
    ctx.check(ctx.row(2, "thold_hi") == ["432"], f"thold_hi {ctx.row(2, 'thold_hi')}")


@scenario("Feature: a restricted operator only reaches thresholds on graphs they may view",
          "an operator without the Configure Thresholds realm cannot open the threshold management page")
def operator_realm(ctx: Context) -> None:
    make_operator(ctx)
    ctx.load(thold_hi=432)
    ctx.given("the operator sees the management list while holding the Configure Thresholds realm")
    shown = ctx.page(ctx.operator(), "plugins/thold/thold.php?rfilter=&rows=-1")
    realm = int(ctx.value("SELECT id FROM plugin_realms WHERE plugin = 'thold' AND file LIKE 'thold.php%'")) + REALM_OFFSET
    ctx.when("the realm is removed and the operator opens the list again")
    ctx.sql(f"DELETE FROM user_auth_realm WHERE user_id = {OPERATOR_ID} AND realm_id = {realm}")
    body = ctx.page(ctx.operator(), "plugins/thold/thold.php?rfilter=&rows=-1", denied_ok=True)
    ctx.then("the list is no longer shown")
    ctx.check("BDD threshold 3" in shown, "the list was not shown even with the realm")
    ctx.check("BDD threshold 3" not in body, "the management list was shown without the realm")


# ---------------------------------------------------------------- status and log views


@scenario("Feature: the status and log views reflect what the poller decided",
          "the status list filtered to breached shows the alerting threshold and not the normal one")
def status_breached(ctx: Context) -> None:
    ctx.given("one threshold in alert and one normal")
    ctx.processes(thold_hi=432, thold_alert=2, thold_fail_count=1)
    ctx.load(thold_hi=432)
    ctx.when("an administrator filters the status list to Breached")
    text = ctx.page(ctx.admin(), "plugins/thold/thold_graph.php?action=thold&state=1&rows=-1&rfilter=")
    ctx.then("only the alerting threshold is listed")
    ctx.check("BDD threshold 2 [proc]" in text and "BDD threshold 3 [load_1min]" not in text, "the Breached filter is wrong")


@scenario("Feature: the status and log views reflect what the poller decided",
          "the status list filtered to acknowledgment required shows only thresholds waiting for an operator")
def status_ack_required(ctx: Context) -> None:
    ctx.given("one alerting threshold waiting for acknowledgment and one that is not")
    ctx.processes(thold_hi=432, thold_alert=2, thold_fail_count=1, acknowledgment="on")
    ctx.load(thold_hi=432, thold_alert=2, thold_fail_count=1)
    ctx.when("an administrator filters the status list to Acknowledgment Required")
    text = ctx.page(ctx.admin(), "plugins/thold/thold_graph.php?action=thold&state=4&rows=-1&rfilter=")
    ctx.then("only the threshold waiting for acknowledgment is listed")
    ctx.check("BDD threshold 2 [proc]" in text and "BDD threshold 3 [load_1min]" not in text, "the Ack Required filter is wrong")


@scenario("Feature: the status and log views reflect what the poller decided",
          "the threshold log lists the alert the poller wrote")
def log_lists_alert(ctx: Context) -> None:
    ctx.given("a poll that put a threshold in alert")
    ctx.processes(thold_hi=1)
    ctx.poll()
    ctx.when("an administrator opens the threshold log")
    text = html.unescape(ctx.page(ctx.admin(), "plugins/thold/thold_graph.php?action=log&rows=-1&rfilter=&status=-1"))
    ctx.then("the alert's description is shown")
    ctx.check("ALERT: BDD threshold 2 [proc] went above Threshold of 1" in text, "the alert is not in the log view")


@scenario("Feature: the status and log views reflect what the poller decided",
          "the search box narrows the status list by threshold name")
def status_search(ctx: Context) -> None:
    ctx.given("two thresholds with different names")
    ctx.processes(thold_hi=432)
    ctx.load(thold_hi=432)
    ctx.when("an administrator searches for proc")
    # The page base64-encodes the search box, and highlights matches inside the names.
    query = urllib.parse.quote(base64.b64encode(b"proc").decode())
    text = re.sub(r"<[^>]+>", "", ctx.page(ctx.admin(), f"plugins/thold/thold_graph.php?action=thold&state=-1&rows=-1&rfilter={query}"))
    ctx.then("only the matching threshold is listed")
    ctx.check("BDD threshold 2 [proc]" in text and "BDD threshold 3 [load_1min]" not in text, "the search did not filter")


@scenario("Feature: the status and log views reflect what the poller decided",
          "the device status tab lists the installer's device")
def device_tab(ctx: Context) -> None:
    ctx.given("the installer's device")
    ctx.when("an administrator opens the device status tab")
    text = ctx.page(ctx.admin(), "plugins/thold/thold_graph.php?action=hoststat&rows=-1&rfilter=&host_status=-2")
    ctx.then("the device is listed")
    ctx.check("Local Linux Machine" in text, "the device is not listed")


def main(argv: list[str]) -> int:
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("--url", required=True)
    parser.add_argument("--stack", required=True)
    parser.add_argument("--secrets", required=True)
    parser.add_argument("--out")
    parser.add_argument("--only", help="Run only scenarios whose title contains this text.")
    parser.add_argument("--list", action="store_true", help="Print the scenarios and exit.")
    parser.add_argument("--run-skipped", action="store_true", help="Also run scenarios skipped as known defects.")
    args = parser.parse_args(argv)

    if args.list:
        for feature, title, _ in SCENARIOS:
            print(f"{feature}: {title}")
        return 0

    results = []
    for feature, title, function in SCENARIOS:
        if args.only and args.only not in title:
            continue
        if title in SKIPPED and not args.run_skipped:
            results.append({"feature": feature, "scenario": title, "status": "skipped", "steps": [],
                            "detail": SKIPPED[title], "seconds": 0})
            print(f"skip {feature} -> {title}\n       {SKIPPED[title]}")
            continue
        ctx = Context(args)
        started = time.monotonic()
        try:
            function(ctx)
            outcome, detail = "passed", ""
        except ScenarioFailed as failure:
            outcome, detail = "failed", str(failure)
        # live.Session.login() raises SystemExit; one failed login must not end the run unreported.
        except (Exception, SystemExit):  # noqa: BLE001 - a broken scenario is reported, not fatal to the others
            outcome, detail = "error", traceback.format_exc(limit=3)
        results.append({"feature": feature, "scenario": title, "status": outcome, "steps": ctx.steps,
                        "detail": detail, "seconds": round(time.monotonic() - started, 1)})
        print(f"{'ok  ' if outcome == 'passed' else 'FAIL'} {feature} -> {title}")
        if outcome != "passed":
            for step in ctx.steps:
                print(f"       {step}")
            print(f"       {detail}".rstrip())

    failed = [r for r in results if r["status"] not in ("passed", "skipped")]
    skipped = [r for r in results if r["status"] == "skipped"]
    if args.out:
        Path(args.out).write_text(json.dumps({"scenarios": results}, indent=2), encoding="utf-8")
    print(f"{len(results)} scenarios, {len(results) - len(failed) - len(skipped)} passed, "
          f"{len(skipped)} skipped, {len(failed)} failed.")
    return 1 if failed or len(skipped) == len(results) else 0


if __name__ == "__main__":
    raise SystemExit(main(sys.argv[1:]))
