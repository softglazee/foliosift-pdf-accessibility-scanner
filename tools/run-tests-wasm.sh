#!/bin/sh
# Runs the Foliosift PHPUnit suite in php-wasm (Node) against SQLite. No local PHP or database
# server is needed.
#
# The database is dev/phpwasm/data/softglaze_pdft_tests.sqlite; it is deleted and reinstalled on
# every run (the WordPress test installer drops every table anyway). Core: dev/phpwasm/wp/<wp>.
# MySQL-specific behaviour is not covered by these runs.
#
# Usage: sh tools/run-tests-wasm.sh [--php 8.3|8.4|7.4] [--wp 7.1.5|6.5.7] [--filter "<regex>"] [--multisite] [--testdox]
# Exit code: PHPUnit's (0 pass, 1 failure, 2 error), or 3 when a precondition fails.
set -eu
root=$(cd "$(dirname "$0")/.." && { pwd -W 2>/dev/null || pwd; })
php_version=8.3
wp_version=7.1.5
filter=
multisite=0
testdox=0
while [ $# -gt 0 ]; do
	case "$1" in
		--php) php_version=$2; shift 2 ;;
		--wp) wp_version=$2; shift 2 ;;
		--filter) filter=$2; shift 2 ;;
		--multisite) multisite=1; shift ;;
		--testdox) testdox=1; shift ;;
		*) echo "run-tests-wasm: unknown argument $1" >&2; exit 3 ;;
	esac
done
case "$php_version" in 7.4|8.0|8.1|8.2|8.3|8.4|8.5) ;; *) echo "run-tests-wasm: unsupported PHP $php_version" >&2; exit 3 ;; esac
[ -f "$root/dev/phpwasm/wp/$wp_version/wordpress/wp-settings.php" ] || { echo "run-tests-wasm: no core at dev/phpwasm/wp/$wp_version" >&2; exit 3; }

# Git Bash would rewrite /work/... arguments into Windows paths.
export MSYS_NO_PATHCONV=1
export SOFTGLAZE_PDFT_TESTS_SQLITE=1
export WP_TESTS_MULTISITE=$multisite
case "$wp_version" in 6.*) export SOFTGLAZE_PDFT_TESTS_THEME=twentytwentyfour ;; esac
mkdir -p "$root/dev/phpwasm/data"
rm -f "$root/dev/phpwasm/data/softglaze_pdft_tests.sqlite" "$root/dev/phpwasm/data/softglaze_pdft_tests.sqlite-journal" "$root/dev/phpwasm/data/softglaze_pdft_tests.sqlite-wal" "$root/dev/phpwasm/data/softglaze_pdft_tests.sqlite-shm"

run() { node "$root/dev/phpwasm/php.mjs" --wasm-php="$php_version" --wasm-wp="$wp_version" "$@"; }
echo "run-tests-wasm: PHP $php_version (php-wasm), WordPress $wp_version, SQLite, multisite $multisite, filter ${filter:-(none)}"
ms_arg=
[ "$multisite" = 1 ] && ms_arg=run_ms_tests
run /work/dev/wpdev-src/tests/phpunit/includes/install.php /work/dev/wp-tests-config.php $ms_arg || { echo "run-tests-wasm: install failed" >&2; exit 3; }

set -- --configuration /work/phpunit.xml
[ "$testdox" = 1 ] && set -- "$@" --testdox
[ -n "$filter" ] && set -- "$@" --filter "$filter"
set +e
WP_TESTS_SKIP_INSTALL=1 run /work/tools/vendor/phpunit/phpunit/phpunit "$@"
code=$?
echo "run-tests-wasm: exit code $code"
exit $code
