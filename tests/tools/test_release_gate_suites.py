"""Exercise the checks the thold release gate runs on the plugin tree itself."""

from __future__ import annotations

import contextlib
import io
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
SUITES = ROOT / "tests/harness/suites"

sys.dont_write_bytecode = True
sys.path.insert(0, str(SUITES))

import bdd_live  # noqa: E402
import i18n  # noqa: E402
import live  # noqa: E402
import package  # noqa: E402


def write(base: Path, name: str, text: str) -> None:
    path = base / name
    path.parent.mkdir(parents=True, exist_ok=True)
    path.write_text(text, encoding="utf-8")


class VersionTest(unittest.TestCase):
    def tree(self, info: str, changelog: str) -> Path:
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        base = Path(tmp.name)
        write(base, "INFO", f"[info]\nname = thold\nversion = {info}\n")
        write(base, "CHANGELOG.md", changelog)
        return base

    def test_the_release_top_entry_must_equal_the_info_version(self) -> None:
        tree = self.tree("1.8.3", "## ChangeLog\n\n--- 1.8.3 ---\n* issue#1: a\n\n--- 1.8.2 ---\n* b\n")

        self.assertEqual([], package.version_problems(tree, unreleased_ok=False))

    def test_a_changelog_still_headed_develop_is_not_a_release(self) -> None:
        tree = self.tree("1.8.3", "## ChangeLog\n\n--- develop ---\n* issue#1: a\n\n--- 1.8.2 ---\n* b\n")

        problems = package.version_problems(tree, unreleased_ok=False)

        self.assertEqual(1, len(problems))
        self.assertIn("develop", problems[0])
        self.assertIn("1.8.3", problems[0])

    def test_an_empty_develop_section_is_skipped_when_finding_the_top_entry(self) -> None:
        tree = self.tree("1.8.2", "## ChangeLog\n\n--- develop ---\n\n\n--- 1.8.2 ---\n\n* b\n")

        self.assertEqual("1.8.2", package.changelog_top(tree))
        self.assertEqual([], package.version_problems(tree, unreleased_ok=False))

    def test_development_accepts_develop_or_the_version_but_nothing_else(self) -> None:
        develop = self.tree("1.8.3", "--- develop ---\n* a\n--- 1.8.2 ---\n* b\n")
        stale = self.tree("1.8.3", "--- 1.8.2 ---\n* b\n")

        self.assertEqual([], package.version_problems(develop, unreleased_ok=True))
        self.assertEqual(1, len(package.version_problems(stale, unreleased_ok=True)))

    def test_a_missing_version_is_reported_not_raised(self) -> None:
        tree = self.tree("1.8.3", "no headings here\n")
        (tree / "INFO").write_text("[info]\nname = thold\n", encoding="utf-8")

        self.assertIn("INFO", package.version_problems(tree, unreleased_ok=False)[0])


class ArchiveTest(unittest.TestCase):
    def test_development_files_are_found_by_what_they_are(self) -> None:
        names = [
            "INFO", "setup.php", "includes/functions.php", "locales/po/cacti.pot",
            ".github/workflows/x.yml", "tests/Unit/A.php", "phpunit.xml", ".gitignore", "composer.json",
            "coverage/clover.xml", "tests/harness/gate.py",
        ]

        self.assertEqual(
            [".github/workflows/x.yml", "tests/Unit/A.php", "phpunit.xml", ".gitignore", "composer.json",
             "coverage/clover.xml", "tests/harness/gate.py"],
            package.development_files(names),
        )

    def test_the_files_in_a_release_archive_are_the_committed_ones_minus_export_ignore(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            base = Path(tmp)
            write(base, "setup.php", "<?php\n")
            write(base, "tests/a.php", "<?php\n")
            write(base, ".gitattributes", "tests export-ignore\n.gitattributes export-ignore\n")
            git = ["git", "-C", str(base), "-c", "user.name=g", "-c", "user.email=g@example.invalid", "-c", "commit.gpgsign=false"]
            subprocess.run([*git, "init", "--quiet"], check=True)
            subprocess.run([*git, "add", "setup.php", "tests/a.php", ".gitattributes"], check=True)
            subprocess.run([*git, "commit", "--quiet", "-m", "a"], check=True)
            # An untracked file is not in a tag's archive, whatever is on disk.
            write(base, "scratch.php", "<?php\n")

            files = package.archive_files(base)

        self.assertEqual(["setup.php"], files)


PO = '''msgid ""
msgstr ""
"Plural-Forms: nplurals=2; plural=n != 1;\\n"

#: a.php
#, php-format
msgid "%d Month"
msgid_plural "%d Months"
msgstr[0] "%d Monat"
msgstr[1] "Monate"

#: b.php
msgid "Hello "
"world"
msgstr "Hallo "
"Welt"

#: c.php
#, fuzzy, php-format
msgid "%s of %s"
msgstr "%s"

msgctxt "ctx"
msgid "%d%% done"
msgstr "%d%%%"
'''


class PoTest(unittest.TestCase):
    def entries(self, text: str = PO) -> list[i18n.Entry]:
        return i18n.parse_po(text)

    def test_the_parser_joins_continuation_lines_and_keeps_plurals_and_context(self) -> None:
        entries = self.entries()

        self.assertEqual(["", "%d Month", "Hello world", "%s of %s", "%d%% done"], [e.msgid for e in entries])
        self.assertEqual({0: "%d Monat", 1: "Monate"}, entries[1].msgstr)
        self.assertEqual("Hallo Welt", entries[2].msgstr[0])
        self.assertEqual("ctx", entries[4].msgctxt)
        self.assertTrue(entries[3].fuzzy)

    def test_escapes_in_a_string_are_decoded(self) -> None:
        entries = self.entries('msgid "a\\"b\\\\c\\n"\nmsgstr "x"\n')

        self.assertEqual('a"b\\c\n', entries[0].msgid)

    def test_a_double_percent_is_a_literal_and_is_not_a_specifier(self) -> None:
        self.assertEqual([], i18n.specifiers("100%% done"))
        self.assertEqual(["s", "d"], i18n.specifiers("%s of %d"))
        self.assertEqual(["1$s", "2$d"], i18n.specifiers("%1$s %2$d"))
        self.assertEqual(["5.2f"], i18n.specifiers("%5.2f"))

    def test_a_translation_that_drops_a_specifier_is_reported_with_its_line(self) -> None:
        text = '#, php-format\nmsgid "%s of %s"\nmsgstr "%s"\n'

        problems = i18n.parity_problems(self.entries(text))

        self.assertEqual(1, len(problems))
        self.assertIn("%s of %s", problems[0])

    def test_reordering_with_positional_specifiers_is_allowed(self) -> None:
        text = '#, php-format\nmsgid "%s of %s"\nmsgstr "%2$s von %1$s"\n'

        self.assertEqual([], i18n.parity_problems(self.entries(text)))

    def test_fuzzy_and_untranslated_entries_are_not_used_at_runtime_so_not_compared(self) -> None:
        text = '#, fuzzy, php-format\nmsgid "%s of %s"\nmsgstr "%s"\n\nmsgid "%d x"\nmsgstr ""\n'

        self.assertEqual([], i18n.parity_problems(self.entries(text)))

    def test_plural_forms_are_checked_against_the_singular_or_the_plural_id(self) -> None:
        good = '#, php-format\nmsgid "%d Month"\nmsgid_plural "%d Months"\nmsgstr[0] "%d Monat"\nmsgstr[1] "%d Monate"\n'
        bad = good.replace('msgstr[1] "%d Monate"', 'msgstr[1] "Monate"')

        self.assertEqual([], i18n.parity_problems(self.entries(good)))
        self.assertEqual(1, len(i18n.parity_problems(self.entries(bad))))

    def test_formats_to_execute_cover_the_id_and_every_translation_once(self) -> None:
        formats = i18n.formats_to_execute("de.po", self.entries())

        self.assertIn("%d%%%", [f["text"] for f in formats])
        self.assertIn("%d Monat", [f["text"] for f in formats])
        # Fuzzy entries are not loaded by gettext, so their strings never reach sprintf.
        self.assertNotIn("%s", [f["text"] for f in formats])
        self.assertEqual(len(formats), len({(f["text"], f["line"]) for f in formats}))

    def test_pot_comparison_ignores_locations_and_header_but_not_ids(self) -> None:
        old = self.entries('#: a.php\nmsgid "One"\nmsgstr ""\n\n#: a.php\nmsgid "Two"\nmsgstr ""\n')
        moved = self.entries('#: b.php\nmsgid "Two"\nmsgstr ""\n\n#: b.php\nmsgid "One"\nmsgstr ""\n')
        changed = self.entries('msgid "One"\nmsgstr ""\n\nmsgid "Three"\nmsgstr ""\n')

        self.assertEqual(([], []), i18n.pot_difference(old, moved))
        self.assertEqual((["Three"], ["Two"]), i18n.pot_difference(old, changed))


class LiveChecksTest(unittest.TestCase):
    def test_php_output_and_a_login_form_make_a_page_fail_even_with_status_200(self) -> None:
        php = b"<html><b>Warning</b>:  Undefined variable $x in <b>/var/www/cacti/a.php</b> on line <b>3</b>"
        text_php = b"Deprecated: Implicit conversion in /var/www/cacti/a.php on line 9"
        login = b"<form><input name='login_username'></form>"

        self.assertIn("PHP error", live.judge(200, {}, php)[0])
        self.assertIn("PHP error", live.judge(200, {}, text_php)[0])
        self.assertEqual(["showed the login form"], live.judge(200, {}, login))
        self.assertEqual(["HTTP 500"], live.judge(500, {}, b"ok"))
        self.assertEqual([], live.judge(200, {}, b"<html><title>Thresholds</title>Warning: this is prose</html>"))

    def test_a_denied_page_is_noticed_by_its_title(self) -> None:
        self.assertEqual(
            ["permission denied"], live.judge(200, {}, b"<html><title>Cacti - Permission Denied</title></html>")
        )

    def test_only_failure_lines_of_the_cacti_log_count(self) -> None:
        log = (
            "12/04/2026 09:34:06 - SYSTEM STATS: Time:0.2350 Method:cmd.php\n"
            "12/04/2026 09:34:07 - ERROR: SQL Failed in plugin\n"
            "12/04/2026 09:34:08 - WARNING: Poller is late\n"
            "12/04/2026 09:34:09 - PHP Deprecated: x in a.php on line 1\n"
            "12/04/2026 09:34:10 - THOLD NOTE: Threshold restored\n"
        )

        self.assertEqual(3, len(live.log_problems(log)))

    def test_pages_come_from_the_registered_realms_that_exist_and_their_navigation_actions(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            base = Path(tmp)
            write(base, "thold.php", "<?php\n")
            write(base, "setup.php", "<?php\n")
            write(
                base,
                "includes/settings.php",
                "<?php\n$nav['thold.php:'] = [];\n$nav['thold.php:edit'] = [];\n$nav['thold.php:save'] = [];\n"
                "$nav['thold.php:actions'] = [];\n$nav['gone.php:log'] = [];\n",
            )

            urls, missing = live.page_urls(["thold.php", "legacy.php"], base)

        self.assertEqual(["plugins/thold/thold.php", "plugins/thold/thold.php?action=edit&id=1"], urls)
        self.assertEqual(["legacy.php"], missing)

    def test_what_the_source_registers_is_what_the_database_must_hold(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            base = Path(tmp)
            write(
                base,
                "setup.php",
                "<?php\napi_plugin_register_hook($plugin, 'page_head', 'thold_page_head', 'setup.php');\n"
                "api_plugin_register_hook('thold', 'settings_bottom', 'thold_settings_bottom', 'setup.php', true);\n"
                "api_plugin_register_realm($plugin, 'thold.php,notify_lists.php', 'Configure', 1);\n",
            )
            write(base, "includes/database.php", "<?php\napi_plugin_db_table_create('thold', 'thold_data', $data);\n")

            wanted = live.expected_registration(base)

            self.assertEqual({"thold_data"}, wanted["tables"])
            self.assertEqual({("page_head", "thold_page_head", "setup.php"), ("settings_bottom", "thold_settings_bottom", "setup.php")}, wanted["hooks"])
            self.assertEqual({"thold.php", "notify_lists.php"}, wanted["realms"])
            self.assertEqual([], live.registration_problems(
                wanted, {"thold_data", "other"}, wanted["hooks"], {"thold.php", "notify_lists.php"}))
            problems = live.registration_problems(wanted, set(), set(), {"thold.php"})
            self.assertEqual(4, len(problems))


class GraphAndTagTest(unittest.TestCase):
    COMMAND = (
        "CDEF:th0ahi=e,80,100,/,* \\\n"
        "CDEF:th1whi=e,60,100,/,* \\\n"
        "LINE1:th0ahi#0000FF:'Alert Hi for Local Linux Machine - Load Average [load_1min] (80 %)' \\\n"
        "LINE1:th1whi#000080:'Warning Hi for Local Linux Machine - Load Average [load_1min] (60 %)' \\\n"
    )

    def test_a_percentage_rule_must_reach_the_rrdtool_command_in_its_colour(self) -> None:
        self.assertEqual([], live.hrule_problems(self.COMMAND, "0000FF", "000080"))

    def test_a_missing_rule_or_a_wrong_colour_is_reported(self) -> None:
        self.assertEqual(4, len(live.hrule_problems("LINE1:a#000000:'x'", "0000FF", "000080")))
        no_cdef = self.COMMAND.replace("CDEF:th0ahi=e,80,100,/,* \\\n", "")
        self.assertIn("CDEF", live.hrule_problems(no_cdef, "0000FF", "000080")[0])

    def test_the_tag_to_upgrade_from_is_the_newest_release_the_tree_is_not(self) -> None:
        tags = ["v1.5.2", "v1.8", "v1.8.1", "v1.8.2", "nightly"]

        self.assertEqual("v1.8.2", live.choose_from_tag(tags, head_tags=[]))
        self.assertEqual("v1.8.1", live.choose_from_tag(tags, head_tags=["v1.8.2"]))
        self.assertEqual("v1.8", live.choose_from_tag(["v1.8", "v1.10", "v1.9"][:1] + ["v1.2"], head_tags=[]))
        self.assertEqual("v1.10", live.choose_from_tag(["v1.9", "v1.10"], head_tags=[]))
        self.assertIsNone(live.choose_from_tag(["v1.8.2"], head_tags=["v1.8.2"]))


class BehaviourLiveTest(unittest.TestCase):
    PAGE = """
        <form id='filter' action='thold.php'><input name='rfilter' value='x'></form>
        <form id='form1' action='/cacti/plugins/thold/thold.php' method='post'>
            <input type='hidden' name='__csrf_magic' value='sid:abc'>
            <input type='text' name='thold_hi' value='432'>
            <input type='checkbox' name='exempt'>
            <input type='checkbox' name='thold_enabled' value='on' checked>
            <input type='text' name='locked' value='1' disabled>
            <input type='submit' name='save' value='Save'>
            <select name='thold_type'><option value='0'>Hi</option><option value='2' selected>Time</option></select>
            <select name='cdef'><option value='0'>None</option><option value='5'>Bits</option></select>
            <select name='notify_accounts[]' multiple><option value='1'>ops</option><option value='2'>noc</option></select>
            <select name='lists[]' multiple><option value='3' selected>a</option><option value='4' selected>b</option></select>
            <textarea name='notes'>check &amp; fix</textarea>
        </form>"""

    def test_a_form_submits_what_a_browser_would(self) -> None:
        form = bdd_live.find_form(self.PAGE, "thold_hi")

        self.assertEqual("/cacti/plugins/thold/thold.php", form["action"])
        self.assertEqual([
            ("__csrf_magic", "sid:abc"), ("thold_hi", "432"), ("thold_enabled", "on"),
            ("thold_type", "2"), ("cdef", "0"), ("lists[]", "3"), ("lists[]", "4"), ("notes", "check & fix"),
        ], form["fields"])

    def test_a_form_is_found_by_a_field_it_holds(self) -> None:
        self.assertEqual("filter", bdd_live.find_form(self.PAGE, "rfilter")["id"])
        self.assertIsNone(bdd_live.find_form(self.PAGE, "missing"))
        self.assertEqual({}, bdd_live.form_values(self.PAGE, "missing"))

    def test_sql_literals_are_quoted_and_escaped(self) -> None:
        self.assertEqual("3", bdd_live.sql_literal(3))
        self.assertEqual("'it''s'", bdd_live.sql_literal("it's"))
        self.assertEqual("'a\\\\b'", bdd_live.sql_literal("a\\b"))

    def test_every_live_scenario_has_a_feature_and_a_unique_sentence(self) -> None:
        titles = [title for _, title, _ in bdd_live.SCENARIOS]

        self.assertEqual(len(titles), len(set(titles)))
        self.assertTrue(30 <= len(titles) <= 50, len(titles))
        for feature, title, _ in bdd_live.SCENARIOS:
            self.assertTrue(feature.startswith("Feature: "), feature)
            self.assertNotIn("Scenario", title)
            self.assertEqual(title, title.strip())

    def test_a_failing_scenario_reports_its_steps_and_fails_the_run(self) -> None:
        def broken(ctx) -> None:
            ctx.given("a step that runs")
            ctx.check(False, "the outcome was wrong")

        saved = list(bdd_live.SCENARIOS)
        self.addCleanup(lambda: bdd_live.SCENARIOS.__setitem__(slice(None), saved))
        bdd_live.SCENARIOS[:] = [("Feature: f", "a scenario that fails", broken)]

        with tempfile.TemporaryDirectory() as tmp:
            out = Path(tmp) / "report.json"
            with contextlib.redirect_stdout(io.StringIO()) as printed:
                status = bdd_live.main(["--url", "http://127.0.0.1:9", "--stack", "none", "--secrets", tmp, "--out", str(out)])
            report = out.read_text(encoding="utf-8")

        self.assertEqual(1, status)
        self.assertIn('"Given a step that runs"', report)
        self.assertIn("the outcome was wrong", report)
        self.assertIn("1 scenarios, 0 passed, 0 skipped, 1 failed.", printed.getvalue())

    def test_a_skipped_scenario_names_its_defect_and_does_not_run(self) -> None:
        ran = []
        saved, saved_skips = list(bdd_live.SCENARIOS), dict(bdd_live.SKIPPED)
        self.addCleanup(lambda: bdd_live.SCENARIOS.__setitem__(slice(None), saved))
        self.addCleanup(lambda: (bdd_live.SKIPPED.clear(), bdd_live.SKIPPED.update(saved_skips)))
        bdd_live.SCENARIOS[:] = [("Feature: f", "a known defect", ran.append), ("Feature: f", "a passing one", lambda ctx: None)]
        bdd_live.SKIPPED.clear()
        bdd_live.SKIPPED["a known defect"] = "defect: includes/x.php:1 wrong"

        with tempfile.TemporaryDirectory() as tmp, contextlib.redirect_stdout(io.StringIO()) as printed:
            status = bdd_live.main(["--url", "http://127.0.0.1:9", "--stack", "none", "--secrets", tmp])

        self.assertEqual(0, status)
        self.assertEqual([], ran)
        self.assertIn("defect: includes/x.php:1 wrong", printed.getvalue())
        self.assertIn("2 scenarios, 1 passed, 1 skipped, 0 failed.", printed.getvalue())

    def test_every_skip_reason_names_an_issue_or_a_defect_location(self) -> None:
        for title, reason in bdd_live.SKIPPED.items():
            self.assertRegex(reason, r"^(https://github\.com/\S+|defect: \S+:\d+)", title)


if __name__ == "__main__":
    unittest.main()
