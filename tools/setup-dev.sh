#!/bin/sh
# Prepares a fresh clone for development: PHP compiled to WebAssembly (php-wasm, through Node),
# the WordPress cores and the WordPress PHPUnit library that the tests run against, Composer and
# Strauss, the coding-standard and PHPUnit packages, the bundled PDF parser inside the plugin
# folder, and the generated PDF fixtures.
#
# Every download comes from the project's own site or registry at a pinned version. Files are
# checked against a pinned SHA-256 and, where the source publishes a checksum, against that too.
# A second run skips the finished steps; --force redoes them.
#
# Usage: sh tools/setup-dev.sh [--force] [--skip-fixtures] [--bulk N]
#   --bulk N         bulk PDFs to generate (default 500; CommentScanTest reads the first 500)
#   --skip-fixtures  leave dev/fixtures/ as it is
#
# Needs git, curl, Node.js 24.18 or later with npm, and Python 3.10 or later. No PHP and no
# database: PHP runs in dev/phpwasm/php.mjs and the tests use SQLite.
set -eu

WP_CORES="7.1.5 6.5.7"
WP_7_1_5_SHA256=cd44160a3fcce179fe170331132fcfc05e84e2f9284e2aad38df2aea6edaeab1
WP_6_5_7_SHA256=f1bc09ebd004722692f602f3ca07be064ea9ab3987fa8e9f11704d5f50c146a7
SQLITE_VERSION=3.1.3
WPDEV_TAG=7.1.3
WPDEV_COMMIT=ab1bc858a3f02a99c175d9e93c019254a4d5692c
COMPOSER_VERSION=2.10.3
COMPOSER_SHA256=7a2d379d5b8ffdaa028580ef26494c36d2feef4b178d3dd1473a4dbc5e17c8d6
STRAUSS_VERSION=0.31.1
STRAUSS_SHA256=17dc2baf27b9a3f52834e3db729c8365d8915a80e37a087d253cf705387aa887
STRAUSS_ASC_SHA256=0e5597c15fc66110a4edb31802621342696cc679efe8911357ad35a1dff0c3d8
SLUG=foliosift-pdf-accessibility-scanner

force=0
fixtures=1
bulk=500
while [ $# -gt 0 ]; do
	case "$1" in
		--force) force=1; shift ;;
		--skip-fixtures) fixtures=0; shift ;;
		--bulk) bulk=$2; shift 2 ;;
		*) echo "setup-dev: unknown argument $1" >&2; exit 2 ;;
	esac
done
case "$bulk" in '' | *[!0-9]*) echo "setup-dev: --bulk needs a number" >&2; exit 2 ;; esac

# Windows-style paths (G:/...) under Git Bash, so Node and Python get paths they understand.
root=$(cd "$(dirname "$0")/.." && { pwd -W 2>/dev/null || pwd; })
# Git Bash would rewrite the /work/... arguments given to php-wasm into Windows paths.
export MSYS_NO_PATHCONV=1
# Composer's download cache lives in the clone, so a second run does not download again.
export COMPOSER_CACHE_DIR=/work/dev/phpwasm/composer-cache
started=$(date +%s)

step() { printf '\n== %s\n' "$1"; }
die() { echo "setup-dev: $1" >&2; exit 1; }
wasm_php() { node "$root/dev/phpwasm/php.mjs" "$@"; }
# Composer stops at the first failed download, and GitHub's download API sometimes answers with a
# gateway error. Up to three attempts; the packages already downloaded stay in the cache.
composer_install() { # working folder in php-wasm, then composer install arguments
	cwd=$1
	shift
	attempt=1
	until wasm_php --wasm-net --wasm-cwd="$cwd" /work/tools/bin/composer.phar install "$@"; do
		[ $attempt -lt 3 ] || return 1
		attempt=$((attempt + 1))
		echo "setup-dev: composer install failed; attempt $attempt of 3 in 20 s"
		sleep 20
	done
}

step "1. Tools on this machine"
for tool in git curl node npm; do
	command -v "$tool" >/dev/null 2>&1 || die "$tool is not on PATH"
done
node -e 'const [a, b] = process.versions.node.split(".").map(Number); process.exit(a > 24 || (a === 24 && b >= 18) ? 0 : 1)' ||
	die "Node.js 24.18 or later is needed (found $(node --version))"
py=
for candidate in python3 python; do
	if command -v "$candidate" >/dev/null 2>&1 && "$candidate" -c 'import sys; sys.exit(0 if sys.version_info >= (3, 10) else 1)' >/dev/null 2>&1; then
		py=$candidate
		break
	fi
done
[ -n "$py" ] || die "Python 3.10 or later is needed (python3 or python on PATH)"
echo "ok      node $(node --version), npm $(npm --version), $("$py" --version 2>&1), $(git --version)"

hash_of() { # algorithm file
	"$py" -c 'import hashlib, sys
h = hashlib.new(sys.argv[1])
with open(sys.argv[2], "rb") as f:
    for chunk in iter(lambda: f.read(1 << 20), b""):
        h.update(chunk)
print(h.hexdigest())' "$1" "$2"
}

fetch() { # url file sha256
	if [ -f "$2" ] && [ "$(hash_of sha256 "$2")" = "$3" ]; then
		echo "ok      $(basename "$2") (already downloaded, SHA-256 matches)"
		return
	fi
	mkdir -p "$(dirname "$2")"
	curl -fsSL --retry 3 --proto '=https' -o "$2.part" "$1" || die "download failed: $1"
	got=$(hash_of sha256 "$2.part")
	[ "$got" = "$3" ] || { rm -f "$2.part"; die "SHA-256 of $1 is $got, expected $3"; }
	mv "$2.part" "$2"
	echo "ok      $(basename "$2")  SHA-256 $3"
}

step "2. php-wasm (npm ci in dev/phpwasm)"
if [ $force = 0 ] && [ -f "$root/dev/phpwasm/node_modules/@php-wasm/node/package.json" ]; then
	echo "ok      dev/phpwasm/node_modules (already installed)"
else
	(cd "$root/dev/phpwasm" && npm ci --no-audit --no-fund)
fi

step "3. SQLite Database Integration $SQLITE_VERSION (downloads.wordpress.org)"
sqlite_dir="$root/dev/phpwasm/wp/sqlite"
sqlite_src="$sqlite_dir/sqlite-database-integration"
if [ $force = 0 ] && [ -f "$sqlite_dir/setup.done" ]; then
	echo "ok      dev/phpwasm/wp/sqlite (already checked)"
else
	rm -rf "$sqlite_dir"
	mkdir -p "$sqlite_dir"
	curl -fsSL --retry 3 --proto '=https' -o "$sqlite_dir/plugin.zip" "https://downloads.wordpress.org/plugin/sqlite-database-integration.$SQLITE_VERSION.zip" ||
		die "download failed: sqlite-database-integration $SQLITE_VERSION"
	curl -fsSL --retry 3 --proto '=https' -o "$sqlite_dir/checksums.json" "https://downloads.wordpress.org/plugin-checksums/sqlite-database-integration/$SQLITE_VERSION.json" ||
		die "download failed: the published checksums of sqlite-database-integration $SQLITE_VERSION"
	"$py" -m zipfile -e "$sqlite_dir/plugin.zip" "$sqlite_dir"
	# Every file must match the SHA-256 that WordPress.org publishes for this version, and the
	# file list must be exactly the published one.
	"$py" - "$sqlite_dir/checksums.json" "$sqlite_src" "$SQLITE_VERSION" <<'PY'
import hashlib, json, os, sys
data = json.load(open(sys.argv[1], encoding="utf-8"))
if data.get("version") != sys.argv[3]:
    sys.exit("checksums are for version {}".format(data.get("version")))
expected = data["files"]
found = {}
for base, _dirs, names in os.walk(sys.argv[2]):
    for name in names:
        path = os.path.join(base, name)
        rel = os.path.relpath(path, sys.argv[2]).replace(os.sep, "/")
        with open(path, "rb") as handle:
            found[rel] = hashlib.sha256(handle.read()).hexdigest()
problems = sorted(set(expected) ^ set(found))
for rel, digest in found.items():
    want = expected.get(rel, {}).get("sha256")
    if want is not None and digest not in (want if isinstance(want, list) else [want]):
        problems.append(rel)
if problems:
    sys.exit("files that do not match the published checksums: " + ", ".join(problems[:20]))
print("ok      {} files match the SHA-256 published by WordPress.org".format(len(found)))
PY
	[ -f "$sqlite_src/db.copy" ] || die "sqlite-database-integration has no db.copy"
	echo "$SQLITE_VERSION" > "$sqlite_dir/setup.done"
fi

step "4. WordPress cores for the tests (wordpress.org)"
for v in $WP_CORES; do
	dir="$root/dev/phpwasm/wp/$v"
	if [ $force = 0 ] && [ -f "$dir/setup.done" ]; then
		echo "ok      WordPress $v (already set up)"
		continue
	fi
	case "$v" in
		7.1.5) sha=$WP_7_1_5_SHA256 ;;
		6.5.7) sha=$WP_6_5_7_SHA256 ;;
		*) die "no pinned checksum for WordPress $v" ;;
	esac
	zip="$root/dev/phpwasm/wp/wordpress-$v.zip"
	fetch "https://wordpress.org/wordpress-$v.zip" "$zip" "$sha"
	published=$(curl -fsSL --retry 3 --proto '=https' "https://wordpress.org/wordpress-$v.zip.sha1") || die "download failed: wordpress-$v.zip.sha1"
	[ "$(hash_of sha1 "$zip")" = "$published" ] || die "wordpress-$v.zip does not match the SHA-1 that wordpress.org publishes"
	echo "ok      wordpress-$v.zip matches the published SHA-1 $published"
	rm -rf "$dir"
	mkdir -p "$dir"
	"$py" -m zipfile -e "$zip" "$dir"
	[ -f "$dir/wordpress/wp-settings.php" ] || die "wordpress-$v.zip did not extract to $dir/wordpress"
	# The SQLite drop-in, set up the way the plugin's own installer does, with the folder where
	# php-wasm mounts this core (/usr/src/wordpress).
	cp -R "$sqlite_src" "$dir/wordpress/wp-content/plugins/sqlite-database-integration"
	sed 's#{SQLITE_IMPLEMENTATION_FOLDER_PATH}#/usr/src/wordpress/wp-content/plugins/sqlite-database-integration#' \
		"$sqlite_src/db.copy" > "$dir/wordpress/wp-content/db.php"
	grep -q "'/usr/src/wordpress/wp-content/plugins/sqlite-database-integration'" "$dir/wordpress/wp-content/db.php" ||
		die "could not set the implementation folder in db.php"
	# The WordPress 7.1.3 test library's mock mailer extends WP_PHPMailer, which WordPress 6.8
	# added. Older cores get a test-only class with that name.
	if [ ! -f "$dir/wordpress/wp-includes/class-wp-phpmailer.php" ]; then
		cat > "$dir/wordpress/wp-includes/class-wp-phpmailer.php" <<'PHP'
<?php
/**
 * Test-only stand-in written by tools/setup-dev.sh into a local core older than WordPress 6.8:
 * the WordPress 7.1.3 test library's mock mailer extends WP_PHPMailer.
 */
if ( ! class_exists( 'WP_PHPMailer', false ) ) {
	class WP_PHPMailer extends PHPMailer\PHPMailer\PHPMailer {
	}
}
PHP
		echo "ok      WordPress $v: added the test-only WP_PHPMailer class"
	fi
	echo "$v" > "$dir/setup.done"
	echo "ok      dev/phpwasm/wp/$v/wordpress with the SQLite drop-in"
done
for v in 8.3 7.4 8.4; do
	got=$(wasm_php --wasm-php=$v -r 'echo PHP_VERSION;') || die "php-wasm PHP $v does not start"
	echo "ok      php-wasm PHP $got"
done

step "5. WordPress PHPUnit library $WPDEV_TAG (github.com/WordPress/wordpress-develop)"
wpdev="$root/dev/wpdev-src"
if [ $force = 0 ] && [ -f "$wpdev/tests/phpunit/includes/functions.php" ] && [ "$(git -C "$wpdev" rev-parse HEAD 2>/dev/null)" = "$WPDEV_COMMIT" ]; then
	echo "ok      dev/wpdev-src at $WPDEV_COMMIT (already cloned)"
else
	rm -rf "$wpdev"
	git -c advice.detachedHead=false clone --quiet --depth 1 --branch "$WPDEV_TAG" --filter=blob:none --sparse https://github.com/WordPress/wordpress-develop.git "$wpdev"
	git -C "$wpdev" sparse-checkout set tests/phpunit/includes tests/phpunit/data/images tests/phpunit/data/plugins
	head=$(git -C "$wpdev" rev-parse HEAD)
	[ "$head" = "$WPDEV_COMMIT" ] || die "tag $WPDEV_TAG is commit $head, expected $WPDEV_COMMIT"
	echo "ok      dev/wpdev-src: tag $WPDEV_TAG, commit $head, tests/phpunit/includes and data/images, data/plugins"
fi

step "6. Composer $COMPOSER_VERSION and Strauss $STRAUSS_VERSION (tools/bin)"
fetch "https://getcomposer.org/download/$COMPOSER_VERSION/composer.phar" "$root/tools/bin/composer.phar" "$COMPOSER_SHA256"
published=$(curl -fsSL --retry 3 --proto '=https' "https://getcomposer.org/download/$COMPOSER_VERSION/composer.phar.sha256sum" | cut -d' ' -f1) ||
	die "download failed: composer.phar.sha256sum"
[ "$published" = "$COMPOSER_SHA256" ] || die "getcomposer.org publishes $published for $COMPOSER_VERSION, expected $COMPOSER_SHA256"
echo "ok      composer.phar matches the SHA-256 that getcomposer.org publishes"
fetch "https://github.com/BrianHenryIE/strauss/releases/download/$STRAUSS_VERSION/strauss.phar" "$root/tools/bin/strauss.phar" "$STRAUSS_SHA256"
fetch "https://github.com/BrianHenryIE/strauss/releases/download/$STRAUSS_VERSION/strauss.phar.asc" "$root/tools/bin/strauss.phar.asc" "$STRAUSS_ASC_SHA256"

lock_hash() { hash_of sha256 "$1"; }

step "7. Development packages (tools/composer.lock: PHPUnit, PHPCS, WPCS, PHPCompatibilityWP)"
marker="$root/tools/vendor/.setup-dev"
if [ $force = 0 ] && [ -f "$marker" ] && [ "$(cat "$marker")" = "$(lock_hash "$root/tools/composer.lock")" ]; then
	echo "ok      tools/vendor (already installed from this composer.lock)"
else
	rm -rf "$root/tools/vendor"
	composer_install /work/tools --no-interaction --no-progress --no-ansi || die "composer install failed in tools/"
	lock_hash "$root/tools/composer.lock" > "$marker"
fi
standards=$(wasm_php /work/tools/vendor/bin/phpcs -i 2>&1)
case "$standards" in
	*WordPress*PHPCompatibilityWP* | *PHPCompatibilityWP*WordPress*) ;;
	*)
		wasm_php /work/tools/vendor/bin/phpcs --config-set installed_paths \
			../../phpcompatibility/php-compatibility,../../phpcompatibility/phpcompatibility-paragonie,../../phpcompatibility/phpcompatibility-wp,../../phpcsstandards/phpcsextra,../../phpcsstandards/phpcsutils,../../wp-coding-standards/wpcs >/dev/null
		standards=$(wasm_php /work/tools/vendor/bin/phpcs -i 2>&1)
		;;
esac
echo "ok      $standards"

step "8. Bundled library in the plugin folder (composer install --no-dev, Strauss)"
marker="$root/$SLUG/vendor/.setup-dev"
if [ $force = 0 ] && [ -f "$marker" ] && [ -f "$root/$SLUG/vendor-prefixed/autoload.php" ] && [ "$(cat "$marker")" = "$(lock_hash "$root/$SLUG/composer.lock")" ]; then
	echo "ok      $SLUG/vendor-prefixed (already built from this composer.lock)"
else
	rm -rf "$root/$SLUG/vendor" "$root/$SLUG/vendor-prefixed"
	COMPOSER_ROOT_VERSION=$(sed -n 's/^ \* Version: *\([0-9.]*\).*/\1/p' "$root/$SLUG/$SLUG.php" | head -n 1)
	export COMPOSER_ROOT_VERSION
	composer_install "/work/$SLUG" --no-dev --prefer-dist --no-interaction --no-progress --no-scripts --optimize-autoloader --no-ansi ||
		die "composer install failed in $SLUG/"
	wasm_php --wasm-cwd=/work/$SLUG /work/tools/bin/strauss.phar
	wasm_php --wasm-cwd=/work/$SLUG /work/tools/add-strauss-notices.php . /work/tools/bin/strauss.phar
	[ -f "$root/$SLUG/vendor-prefixed/autoload.php" ] || die "Strauss did not write $SLUG/vendor-prefixed/autoload.php"
	lock_hash "$root/$SLUG/composer.lock" > "$marker"
	echo "ok      $SLUG/vendor-prefixed"
fi

step "9. PDF fixtures (tools/fixtures, Python packages in tools/.venv)"
if [ $fixtures = 0 ]; then
	echo "skipped (--skip-fixtures)"
else
	venv="$root/tools/.venv"
	vpy="$venv/Scripts/python.exe"
	[ -f "$vpy" ] || vpy="$venv/bin/python"
	if [ $force = 1 ] || [ ! -f "$vpy" ] || ! "$vpy" -c 'import sys' >/dev/null 2>&1; then
		rm -rf "$venv"
		"$py" -m venv "$venv"
		vpy="$venv/Scripts/python.exe"
		[ -f "$vpy" ] || vpy="$venv/bin/python"
	fi
	"$vpy" -m pip install --quiet --disable-pip-version-check --only-binary=:all: -r "$root/tools/fixtures/requirements.txt"
	"$vpy" -m pip check
	echo "ok      $("$vpy" -m pip list --disable-pip-version-check --format=freeze 2>/dev/null | grep -v '^pip==' | tr '\n' ' ')"
	pdf="$root/dev/fixtures/pdf"
	have_bulk=0
	[ -d "$pdf/bulk" ] && have_bulk=$(find "$pdf/bulk" -name '*.pdf' | wc -l | tr -d ' ')
	if [ $force = 0 ] && [ -f "$root/dev/fixtures/MANIFEST.csv" ] && [ -f "$pdf/smoke.pdf" ] && [ -f "$pdf/large/large-60mb.pdf" ] && [ "$have_bulk" -ge "$bulk" ]; then
		echo "ok      dev/fixtures (already generated, $have_bulk bulk files)"
	else
		rm -rf "$root/dev/fixtures"
		"$vpy" -I "$root/tools/fixtures/make-fixtures.py" --set all --bulk "$bulk"
		"$vpy" -I "$root/tools/fixtures/make-smoke.py"
	fi
	report=$("$vpy" -I "$root/tools/fixtures/verify-fixtures.py") || { echo "$report"; die "tools/fixtures/verify-fixtures.py found fixtures that differ from the manifest"; }
	echo "$report" | tail -n 2
fi

step "Done in $(( $(date +%s) - started )) s"
echo "Run the tests: sh tools/run-tests-wasm.sh --php 8.3"
