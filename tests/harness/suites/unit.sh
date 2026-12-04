#!/usr/bin/env bash
# Run the plugin's Pest suite on every PHP version in its CI matrix.
#
#   unit.sh [TESTSUITE]   one testsuite of phpunit.xml (Unit or Behaviour), or all of them
#
# Core and the plugin are mounted read-only. The plugin is copied under a
# tmpfs plugins/ directory, as Cacti would lay it out, so the run writes
# nothing into either tree and a tag can be tested without a clean checkout.
# It runs as an ordinary user: the plugin's file permission tests skip themselves as root.
set -euo pipefail
source "$(dirname "$0")/lib.sh"

[[ -f "$TREE/phpunit.xml" ]] || die "this tree has no phpunit.xml, so there is no unit suite to run"

suite=${1:-}
# An older tag has no Behaviour testsuite; naming one it lacks would run nothing and pass.
if [[ -n "$suite" ]] && ! grep -q "<testsuite name=\"$suite\">" "$TREE/phpunit.xml"; then
	die "phpunit.xml in this tree has no $suite testsuite"
fi

cacti="$(cacti_tree)"
pest="$(pest_tree)"
status=0

for php in $(php_matrix); do
	tag="$(image unit "$php")"
	say "Pest on PHP $php (Cacti $(cat "$cacti/include/cacti_version"))"
	if ! docker run --rm --name "tholdgate-unit-$$-${php//./}" \
		--user 1000:1000 --env HOME=/tmp --env "PEST_SUITE=$suite" \
		--volume "$cacti:/work:ro" --volume "$pest:/pest:ro" --volume "$TREE:/src:ro" \
		--tmpfs /work/plugins:exec,mode=1777 \
		--workdir /work "$tag" \
		sh -c 'set -eu
			mkdir plugins/thold
			tar -C /src --exclude=.git -cf - . | tar -C plugins/thold -xf -
			# The bootstrap accepts any actual version when told the CI tracks a branch.
			printf %s 1.2.x > plugins/thold/tests/.cacti-version
			php /pest/vendor/bin/pest --configuration=plugins/thold/phpunit.xml ${PEST_SUITE:+--testsuite="$PEST_SUITE"}'; then
		say "Pest failed on PHP $php"
		status=1
	fi
done

exit "$status"
