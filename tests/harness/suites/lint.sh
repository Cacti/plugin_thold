#!/usr/bin/env bash
# php -l every PHP file in the plugin on the oldest and newest PHP its CI tests.
set -euo pipefail
source "$(dirname "$0")/lib.sh"

status=0
for php in $(php_min) $(php_max); do
	say "php -l on PHP $php"
	# The stock interpreter image is enough: linting loads no extension.
	if ! docker run --rm --name "tholdgate-lint-$$-${php//./}" --volume "$TREE:/src:ro" --workdir /src "php:$php-cli" \
		sh -c 'find . \( -path ./.git -o -path ./vendor \) -prune -o -type f -name "*.php" -print0 | xargs -0 -n1 php -d display_errors=1 -l >/tmp/lint.out 2>&1; code=$?; grep -v "^No syntax errors" /tmp/lint.out || true; exit $code'; then
		say "syntax errors on PHP $php"
		status=1
	fi
done
exit "$status"
