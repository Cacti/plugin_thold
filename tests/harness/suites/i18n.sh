#!/usr/bin/env bash
# Translation checks.
#
#   i18n.sh pot      the committed template holds exactly the strings in the source
#   i18n.sh parity   every translation keeps the specifiers of its source string
#   i18n.sh sprintf  every format string in the template and the catalogs runs through
#                    sprintf() on the oldest and newest supported PHP
set -euo pipefail
source "$(dirname "$0")/lib.sh"

work="$(mktemp -d "${TMPDIR:-/tmp}/tholdgate-i18n.XXXXXX")"
trap 'rm -rf "$work"' EXIT

case "${1:-}" in
pot)
	# The same command locales/build_gettext.sh runs, on a copy of the tree.
	tag="$(image unit "$(php_min)")"
	docker run --rm --name "tholdgate-pot-$$" --volume "$TREE:/src:ro" --volume "$work:/out" --workdir /out "$tag" sh -c '
		set -eu
		mkdir tree
		tar -C /src --exclude=.git -cf - . | tar -C tree -xf -
		cd tree
		xgettext --add-location=file --from-code=UTF-8 --no-wrap -F \
			-k__gettext -k__ -k__n:1,2 -k__x:1c,2 -k__xn:1c,2,3 -k__esc -k__esc_n:1,2 -k__esc_x:1c,2 -k__esc_xn:1c,2,3 -k__date \
			-o /out/regenerated.pot $(find . -maxdepth 2 -name "*.php" | sort)'
	python3 "$GATE_DIR/suites/i18n.py" compare-pot "$work/regenerated.pot" "$TREE/locales/po/cacti.pot"
	;;
parity)
	python3 "$GATE_DIR/suites/i18n.py" parity
	;;
sprintf)
	python3 "$GATE_DIR/suites/i18n.py" formats "$work/formats.json"
	status=0
	for php in $(php_min) $(php_max); do
		docker run --rm --name "tholdgate-sprintf-$$-${php//./}" \
			--volume "$GATE_DIR/suites/sprintf-formats.php:/check.php:ro" --volume "$work:/data:ro" "php:$php-cli" \
			php /check.php /data/formats.json || status=1
	done
	exit "$status"
	;;
*)
	die "usage: i18n.sh pot|parity|sprintf"
	;;
esac
