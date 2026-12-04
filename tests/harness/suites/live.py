#!/usr/bin/env python3
"""HTTP checks against the disposable Cacti stack started by stack.sh.

  live.py pages --url URL --admin-file FILE --realms a.php,b.php [--ids thold.php=1,...]
                [--log-file FILE] [--out report.json]
  live.py registration --tables F --hooks F --realms F
                                    the database holds the tables, hooks and realms the source registers
  live.py log-problems FILE         print the cacti.log lines that are errors

The tree under test is THOLD_GATE_TREE, or the repository holding this script.
Only the standard library is used.
"""

from __future__ import annotations

import argparse
import html
import http.cookiejar
import json
import os
import re
import subprocess
import sys
import urllib.error
import urllib.parse
import urllib.request
from pathlib import Path

# PHP prints these when display_errors is on; the log check covers the rest.
PHP_OUTPUT = re.compile(
    r"(<b>(Fatal error|Parse error|Warning|Notice|Deprecated)</b>:|\b(Fatal error|Parse error|Warning|Notice|Deprecated): .{0,200} on line \d+"
    r"|Uncaught \w*(Error|Exception)).{0,300}",
    re.S,
)
# A cacti.log line that reports a failure rather than progress.
LOG_PROBLEM = re.compile(
    r"\b(ERROR|FATAL|CRITICAL)\b|\bWARNING\b|\bSQL Error\b|PHP (Notice|Warning|Deprecated|Fatal|Parse|Error)|Uncaught |\bDEPRECATED\b",
    re.I,
)
# Actions that change data, or need a request body, are not pages a browser opens.
NOT_GET = {"save", "actions", "autocreate"}
NAV = re.compile(r"\$nav\[['\"]([A-Za-z0-9_]+\.php):([A-Za-z0-9_]*)['\"]\]")
CSRF = re.compile(r"name=['\"]__csrf_magic['\"]\s+value=['\"]([^'\"]+)['\"]")
# Pages outside the plugin on which it hooks in: a tab, a button, a form section.
HOOKED_PAGES = [
    "plugins.php", "settings.php?tab=thold", "host.php?action=edit&id=1", "graph.php?local_graph_id=2&rra_id=all",
    "graphs.php?action=graph_edit&id=2", "data_sources.php?action=ds_edit&id=2", "host_templates.php", "graph_view.php",
    "clog.php", "user_admin.php?action=user_edit&id=1",
]
# The realm names a file under several; an edit page also needs the id of a seeded row.
EDIT_IDS = {"thold.php": 1, "thold_templates.php": 1, "notify_lists.php": 1}


def tree() -> Path:
    return Path(os.environ.get("THOLD_GATE_TREE") or Path(__file__).resolve().parents[3])


def log_problems(text: str) -> list[str]:
    return [line for line in text.splitlines() if LOG_PROBLEM.search(line)]


def nav_actions(root: Path) -> dict[str, set[str]]:
    """The file:action pairs the plugin registers for Cacti's navigation, which name its tabs and views."""
    found: dict[str, set[str]] = {}
    for path in [*root.glob("*.php"), *(root / "includes").glob("*.php")]:
        for page, action in NAV.findall(path.read_text(encoding="utf-8", errors="replace")):
            found.setdefault(page, set()).add(action)
    return found


def page_urls(realm_files: list[str], root: Path) -> tuple[list[str], list[str]]:
    """The URLs to crawl and the registered realm files the tree does not have."""
    actions = nav_actions(root)
    urls, missing = [], []
    for name in sorted(set(realm_files)):
        if not (root / name).is_file():
            missing.append(name)
            continue
        for action in sorted(actions.get(name, set()) | {""}):
            if action in NOT_GET:
                continue
            query = []
            if action:
                query.append(f"action={action}")
            if action == "edit" and name in EDIT_IDS:
                query.append(f"id={EDIT_IDS[name]}")
            if action == "edit" and name not in EDIT_IDS:
                continue
            urls.append(f"plugins/thold/{name}" + ("?" + "&".join(query) if query else ""))
    return urls, missing


TABLE = re.compile(r"api_plugin_db_table_create\(\s*'thold'\s*,\s*'(\w+)'")
HOOK = re.compile(r"api_plugin_register_hook\(\s*(?:\$plugin|'thold')\s*,\s*'(\w+)'\s*,\s*'(\w+)'\s*,\s*'([\w./-]+)'")
REALM = re.compile(r"api_plugin_register_realm\(\s*(?:\$plugin|'thold')\s*,\s*'([^']+)'")


def expected_registration(root: Path) -> dict[str, set]:
    """What the plugin's own source says it creates and registers when installed."""
    sources = [*root.glob("*.php"), *(root / "includes").glob("*.php")]
    text = "\n".join(p.read_text(encoding="utf-8", errors="replace") for p in sources)
    realms: set[str] = set()
    for entry in REALM.findall(text):
        realms |= {name for name in entry.split(",") if name}
    return {"tables": set(TABLE.findall(text)), "hooks": set(HOOK.findall(text)), "realms": realms}


def registration_problems(wanted: dict[str, set], tables: set, hooks: set, realms: set) -> list[str]:
    problems = [f"table {name} is not in the database" for name in sorted(wanted["tables"] - tables)]
    problems += [f"hook {h[0]} -> {h[1]} ({h[2]}) is not registered" for h in sorted(wanted["hooks"] - hooks)]
    problems += [f"realm file {name} is not registered" for name in sorted(wanted["realms"] - realms)]
    problems += [f"hook {h[0]} -> {h[1]} ({h[2]}) is registered but the source does not register it" for h in sorted(hooks - wanted["hooks"])]
    return problems


def hrule_problems(command: str, alert_colour: str, warning_colour: str) -> list[str]:
    """A percentage threshold draws its rule through a CDEF scaled from the plotted series."""
    problems = []
    for kind, prefix, colour in (("alert", "a", alert_colour), ("warning", "w", warning_colour)):
        if not re.search(rf"CDEF:th\d+{prefix}(hi|low)=", command):
            problems.append(f"no CDEF for the {kind} rule in the RRDtool command")
        if not re.search(rf"LINE1:th\d+{prefix}(hi|low)#{colour}:", command, re.I):
            problems.append(f"no LINE1 for the {kind} rule in colour #{colour} in the RRDtool command")
    return problems


def choose_from_tag(tags: list[str], head_tags: list[str]) -> str | None:
    """The newest release tag that is not the tree itself, so a release is upgraded from its predecessor.

    The caller passes only tags merged into the tree, so judging an older release never picks a newer one.
    """
    def key(tag: str) -> tuple[int, ...]:
        return tuple(int(n) for n in tag[1:].split("."))

    releases = [t for t in tags if re.fullmatch(r"v\d+(\.\d+)*", t) and t not in head_tags]
    return max(releases, key=key) if releases else None


class Session:
    def __init__(self, base: str) -> None:
        self.base = base.rstrip("/")
        self.opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))

    def get(self, path: str) -> tuple[int, dict, bytes]:
        try:
            with self.opener.open(f"{self.base}/{path.lstrip('/')}", timeout=60) as response:
                return response.status, dict(response.headers), response.read()
        except urllib.error.HTTPError as error:
            return error.code, dict(error.headers), error.read()

    def post(self, path: str, fields: dict[str, str]) -> tuple[int, bytes]:
        data = urllib.parse.urlencode(fields).encode()
        try:
            with self.opener.open(f"{self.base}/{path.lstrip('/')}", data=data, timeout=60) as response:
                return response.status, response.read()
        except urllib.error.HTTPError as error:
            return error.code, error.read()

    def login(self, username: str, password: str) -> None:
        status, _, body = self.get("index.php")
        token = CSRF.search(body.decode(errors="replace"))
        fields = {"action": "login", "login_username": username, "login_password": password}
        if token:
            fields["__csrf_magic"] = html.unescape(token.group(1))
        status, body = self.post("index.php", fields)
        if status != 200 or b"login_username" in body:
            raise SystemExit(f"login as {username} failed (HTTP {status})")


def judge(status: int, headers: dict, body: bytes) -> list[str]:
    problems = []
    if status != 200:
        problems.append(f"HTTP {status}")
    text = body.decode(errors="replace")
    found = PHP_OUTPUT.search(text)
    if found:
        problems.append("PHP error in output: " + " ".join(found.group(0).split())[:240])
    if "login_username" in text:
        problems.append("showed the login form")
    if re.search(r"Access Denied|Permission Denied|permission_denied", text) and "<title>" in text:
        title = re.search(r"<title>(.*?)</title>", text, re.S)
        if title and re.search(r"denied", title.group(1), re.I):
            problems.append("permission denied")
    if not text.strip():
        problems.append("empty page")
    return problems


def crawl(args: argparse.Namespace) -> int:
    root = tree()
    realm_files = [f for f in args.realms.split(",") if f]
    urls, missing = page_urls(realm_files, root)
    urls += HOOKED_PAGES

    session = Session(args.url)
    session.login("admin", Path(args.admin_file).read_text(encoding="utf-8").strip())

    results = []
    for url in urls:
        status, headers, body = session.get(url)
        results.append({"url": url, "status": status, "problems": judge(status, headers, body)})

    report = {"pages": results, "registered_but_missing": missing}
    if args.out:
        Path(args.out).write_text(json.dumps(report, indent=2), encoding="utf-8")

    failed = [r for r in results if r["problems"]]
    for r in results:
        print(f"{'FAIL' if r['problems'] else 'ok  '} {r['status']} {r['url']}")
        for problem in r["problems"]:
            print(f"       {problem}", file=sys.stderr)
    for name in missing:
        print(f"note: realm file {name} is registered but is not in the tree", file=sys.stderr)
    print(f"{len(results)} pages crawled, {len(failed)} with problems.")
    return 1 if failed else 0


def main(argv: list[str]) -> int:
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    commands = parser.add_subparsers(dest="command", required=True)
    pages = commands.add_parser("pages")
    pages.add_argument("--url", required=True)
    pages.add_argument("--admin-file", required=True)
    pages.add_argument("--realms", required=True)
    pages.add_argument("--out")
    graph = commands.add_parser("graph")
    graph.add_argument("--url", required=True)
    graph.add_argument("--admin-file", required=True)
    fetch = commands.add_parser("fetch")
    fetch.add_argument("--url", required=True)
    fetch.add_argument("--admin-file", required=True)
    fetch.add_argument("paths", nargs="+")
    commands.add_parser("from-tag")
    commands.add_parser("tables")
    registration = commands.add_parser("registration")
    for name in ("tables", "hooks", "realms"):
        registration.add_argument(f"--{name}", required=True)
    problems = commands.add_parser("log-problems")
    problems.add_argument("file")
    args = parser.parse_args(argv)

    if args.command == "pages":
        return crawl(args)

    if args.command == "tables":
        print(",".join(f"'{name}'" for name in sorted(expected_registration(tree())["tables"])))
        return 0

    if args.command == "from-tag":
        git = ["git", "-C", str(tree())]
        tags = subprocess.run([*git, "tag", "--merged", "HEAD", "--list", "v*"], capture_output=True, text=True, check=False).stdout.split()
        head = subprocess.run([*git, "tag", "--points-at", "HEAD"], capture_output=True, text=True, check=False).stdout.split()
        chosen = os.environ.get("THOLD_GATE_FROM") or choose_from_tag(tags, head)
        if not chosen:
            print("no earlier release tag to upgrade from", file=sys.stderr)
            return 1
        print(chosen)
        return 0

    if args.command in ("graph", "fetch"):
        session = Session(args.url)
        session.login("admin", Path(args.admin_file).read_text(encoding="utf-8").strip())

        if args.command == "fetch":
            failed = 0
            for path in args.paths:
                status, headers, body = session.get(path)
                found = judge(status, headers, body)
                failed += bool(found)
                print(f"{'FAIL' if found else 'ok  '} {status} {path}")
                for problem in found:
                    print(f"       {problem}", file=sys.stderr)
            return 1 if failed else 0

        problems = []
        # Colours 21 and 140 in the colors table, as set by seed.sql.
        status, _, body = session.get("graph.php?action=properties&local_graph_id=2&rra_id=0")
        command = html.unescape(body.decode(errors="replace"))
        problems += [f"graph properties: HTTP {status}"] if status != 200 else hrule_problems(command, "0000FF", "000080")
        for path in (
            "graph_image.php?local_graph_id=2&rra_id=0&graph_start=-3600&graph_end=0",
            "graph_json.php?local_graph_id=2&rra_id=0&graph_start=-3600&graph_end=0&graph_height=120&graph_width=400",
        ):
            status, headers, body = session.get(path)
            kind = headers.get("Content-type") or headers.get("Content-Type") or ""
            if status != 200 or len(body) < 2000 or not re.match(r"image/|application/json", kind):
                problems.append(f"{path}: HTTP {status}, {kind or 'no content type'}, {len(body)} bytes")
            elif b"ERROR" in body[:400] or b"rrdtool" in body[:400].lower():
                problems.append(f"{path}: RRDtool reported an error")
        for problem in problems:
            print(problem, file=sys.stderr)
        print(f"graph with a percentage threshold rendered, {len(problems)} problems.")
        return 1 if problems else 0

    if args.command == "registration":
        def rows(path: str) -> list[list[str]]:
            return [line.split("\t") for line in Path(path).read_text(encoding="utf-8").splitlines() if line.strip()]

        realms = {name for row in rows(args.realms) for name in row[0].split(",") if name}
        found = [
            *registration_problems(
                expected_registration(tree()), {r[0] for r in rows(args.tables)}, {tuple(r) for r in rows(args.hooks)}, realms
            ),
        ]
        for problem in found:
            print(problem, file=sys.stderr)
        wanted = expected_registration(tree())
        print(
            f"{len(wanted['tables'])} tables, {len(wanted['hooks'])} hooks and {len(wanted['realms'])} realm files "
            f"expected from the source; {len(found)} differences from the database."
        )
        return 1 if found else 0

    lines = log_problems(Path(args.file).read_text(encoding="utf-8", errors="replace"))
    for line in lines:
        print(line)
    return 1 if lines else 0


if __name__ == "__main__":
    raise SystemExit(main(sys.argv[1:]))
