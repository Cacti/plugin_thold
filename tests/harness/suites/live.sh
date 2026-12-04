#!/usr/bin/env bash
# Suites that need a running Cacti 1.2.x and MariaDB, started and removed by stack.sh.
#
#   live.sh install   install and enable the plugin from the tree; the tables, hooks and
#                     realms its source registers exist; its own database checks pass;
#                     cacti.log holds no error
#   live.sh upgrade   upgrade a database installed from the latest earlier release tag to
#                     the tree; the plugin schema equals a fresh install's; no log error
#   live.sh pages     crawl every plugin page and tab and the Cacti pages it hooks into,
#                     and draw a graph with a percentage threshold's HRULE colour
#   live.sh bdd       the behaviour scenarios in bdd_live.py: install, upgrade, forms posted
#                     with their CSRF token, poller runs, acknowledgment and restricted users
#
# THOLD_GATE_PHP picks the interpreter for the web container (default 8.2, the
# oldest the plugin's CI tests); THOLD_GATE_FROM names the tag to upgrade from.
set -euo pipefail
source "$(dirname "$0")/lib.sh"
source "$(dirname "$0")/stack.sh"

live() { python3 "$GATE_DIR/suites/live.py" "$@"; }
admin_file() { printf '%s\n' "$STACK_WORK/secrets/admin"; }

# Cacti installed, plugin files in place and the plugin installed and enabled.
bring_up() {
	local database=$1 tag=${2:-}
	stack_database "$database"
	stack_install_cacti "$database"
	stack_plugin "$TREE" "$tag"
	stack_exec php cli/plugin_manage.php --plugin=thold --install --enable
}

# Fail when the part of cacti.log written since the mark holds an error.
check_log() {
	stack_log_since "$STACK_WORK/out/new.log"
	if ! live log-problems "$STACK_WORK/out/new.log" >"$STACK_WORK/out/problems.log"; then
		say "cacti.log reported problems:"
		cat "$STACK_WORK/out/problems.log" >&2
		return 1
	fi
	say "cacti.log holds no error since the mark"
}

# Schema of the plugin's own tables, one sorted line per column, index and table.
schema() {
	local tables
	tables="$(live tables)"
	stack_sql "$1" "
		SELECT CONCAT_WS('|', 'column', table_name, column_name, column_type, is_nullable, IFNULL(column_default, 'NULL'), extra)
			FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name IN ($tables)
		UNION ALL
		SELECT CONCAT_WS('|', 'index', table_name, index_name, GROUP_CONCAT(column_name ORDER BY seq_in_index), non_unique, index_type)
			FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name IN ($tables)
			GROUP BY table_name, index_name, non_unique, index_type
		UNION ALL
		SELECT CONCAT_WS('|', 'table', table_name, engine, table_collation, row_format)
			FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ($tables)" | sort
}

check_registration() {
	local database=$1
	stack_sql "$database" "SHOW TABLES" >"$STACK_WORK/out/tables.tsv"
	stack_sql "$database" "SELECT hook, function, file FROM plugin_hooks WHERE name = 'thold' AND status = 1" >"$STACK_WORK/out/hooks.tsv"
	stack_sql "$database" "SELECT file FROM plugin_realms WHERE plugin = 'thold'" >"$STACK_WORK/out/realms.tsv"
	live registration --tables "$STACK_WORK/out/tables.tsv" --hooks "$STACK_WORK/out/hooks.tsv" --realms "$STACK_WORK/out/realms.tsv"
}

check_enabled() {
	local expected status
	expected="$(sed -n 's/^version *= *//p' "$TREE/INFO" | head -n 1)"
	status="$(stack_sql "$1" "SELECT CONCAT(status, '/', version) FROM plugin_config WHERE directory = 'thold'")"
	say "plugin_config says $status; INFO says $expected"
	[[ "$status" = "1/$expected" ]] || { say "expected 1/$expected"; return 1; }
}

mode=${1:-}
php="${THOLD_GATE_PHP:-8.2}"

case "$mode" in
install)
	stack_up "$php"
	stack_database cacti
	stack_install_cacti cacti
	stack_log_mark
	stack_plugin "$TREE"
	stack_exec php cli/plugin_manage.php --plugin=thold --install --enable
	status=0
	check_enabled cacti || status=1
	check_registration cacti || status=1
	# The plugin's own checks against a real database, as its CI runs them
	# straight after the install. A tree without them (an older tag) has none.
	for script in daemon-queue-db-check daemon-worker-check log-key-upgrade-check daemon-graph-alert-check; do
		if stack_exec test -f "plugins/thold/tests/bin/$script.php"; then
			say "plugins/thold/tests/bin/$script.php"
			docker exec -i --env THOLD_DAEMON_DB_CHECK=1 --workdir "$WWW" "$STACK-web" php "plugins/thold/tests/bin/$script.php" || status=1
		fi
	done
	check_log || status=1
	exit "$status"
	;;
upgrade)
	from="$(live from-tag)"
	say "upgrading from $from to the tree"
	stack_up "$php"
	status=0

	# What a fresh install of the tree leaves in the database.
	bring_up cacti_fresh
	schema cacti_fresh >"$STACK_WORK/out/fresh.schema"

	# What an install of the earlier release leaves, with data in it.
	bring_up cacti_upgraded "$from"
	stack_sql cacti_upgraded <"$GATE_DIR/suites/seed.sql"
	stack_exec php poller.php --force >/dev/null 2>&1 || true
	stack_quiesce
	stack_log_mark
	stack_plugin "$TREE"
	stack_serve
	# The plugin upgrades itself when an administrator opens one of its pages.
	live fetch --url "$STACK_URL" --admin-file "$(admin_file)" plugins/thold/thold_graph.php || status=1

	check_enabled cacti_upgraded || status=1
	schema cacti_upgraded >"$STACK_WORK/out/upgraded.schema"
	if ! diff -u "$STACK_WORK/out/fresh.schema" "$STACK_WORK/out/upgraded.schema" >"$STACK_WORK/out/schema.diff"; then
		say "the upgraded schema differs from a fresh install (- fresh, + upgraded):"
		cat "$STACK_WORK/out/schema.diff" >&2
		status=1
	fi
	kept="$(stack_sql cacti_upgraded "SELECT COUNT(*) FROM thold_data")"
	[[ "$kept" = 1 ]] || { say "the seeded threshold did not survive the upgrade (thold_data has $kept rows)"; status=1; }
	check_registration cacti_upgraded || status=1
	check_log || status=1
	exit "$status"
	;;
pages)
	stack_up "$php"
	bring_up cacti
	stack_sql cacti <"$GATE_DIR/suites/seed.sql"
	# Two polls give every data source an RRD file with a value to draw.
	stack_exec php poller.php --force >/dev/null 2>&1 || true
	sleep 2
	stack_exec php poller.php --force >/dev/null 2>&1 || true
	stack_log_mark
	stack_serve
	realms="$(stack_sql cacti "SELECT file FROM plugin_realms WHERE plugin = 'thold'" | paste -sd, -)"
	status=0
	live pages --url "$STACK_URL" --admin-file "$(admin_file)" --realms "$realms" --out "$STACK_WORK/out/pages.json" || status=1
	live graph --url "$STACK_URL" --admin-file "$(admin_file)" || status=1
	check_log || status=1
	exit "$status"
	;;
bdd)
	stack_up "$php"
	# The restricted operator's password, generated like the others.
	stack_secret "$STACK_WORK/secrets/operator"
	bring_up cacti
	stack_sql cacti <"$GATE_DIR/suites/seed.sql"
	stack_exec php poller.php --force >/dev/null 2>&1 || true
	stack_quiesce
	stack_serve
	python3 "$GATE_DIR/suites/bdd_live.py" --url "$STACK_URL" --stack "$STACK" --secrets "$STACK_WORK/secrets" \
		--out "${THOLD_GATE_RESULTS:-$STACK_WORK/out}/bdd-live.json"
	;;
*)
	die "usage: live.sh install|upgrade|pages|bdd"
	;;
esac
