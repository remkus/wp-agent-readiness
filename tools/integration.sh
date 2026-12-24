#!/usr/bin/env bash
# Exercise one prebuilt release ZIP in a fresh WordPress installation.
# Usage: bash tools/integration.sh standard  |  bash tools/integration.sh mu
# WP_CORE_ARCHIVE and WP_TEST_SQLITE_ZIP select trusted local archives.
# WP_TEST_MULTISITE=1 adds a subdirectory network after the HTTP checks.

set -euo pipefail
umask 077

fail() {
	printf '%s\n' "$1" >&2
	exit 1
}

[[ $# == 1 ]] || fail 'Run bash tools/integration.sh standard or bash tools/integration.sh mu.'
mode=$1
case "$mode" in
	standard) suffix=''; plugins='plugins' ;;
	mu) suffix='-mu'; plugins='mu-plugins' ;;
	*) fail 'Choose standard or mu.' ;;
esac
case "${WP_TEST_MULTISITE:-0}" in
	0|1) ;;
	*) fail 'WP_TEST_MULTISITE accepts 0 or 1.' ;;
esac

project=$(cd "$(dirname "$0")/.." && pwd -P)
version=$(python3 "$project/tools/build.py" --version)
package="$project/dist/wp-agent-readiness-$version$suffix.zip"
[[ -f "$package" ]] || fail 'Build both release ZIPs first with python3 tools/build.py.'
command -v wp >/dev/null || fail 'Put WP-CLI on PATH as wp.'
if [[ -z "${WP_TEST_SQLITE_ZIP:-}" ]]; then
	[[ -n "${MYSQL_ROOT_PASSWORD:-}" ]] || fail 'Supply MYSQL_ROOT_PASSWORD for a disposable MySQL service or set WP_TEST_SQLITE_ZIP.'
else
	[[ -f "$WP_TEST_SQLITE_ZIP" ]] || fail 'Cannot read the SQLite Database Integration ZIP.'
fi

tmp=$(cd "${TMPDIR:-/tmp}" && pwd -P)
sandbox=$(mktemp -d "$tmp/wp-agent-readiness.XXXXXXXX")
cleanup() {
	# Only the private directory made above is disposable. MySQL belongs to the CI service.
	if [[ "$sandbox" == "$tmp"/wp-agent-readiness.???????? && -d "$sandbox" ]]; then
		rm -rf -- "$sandbox"
	fi
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

site="$sandbox/wordpress"
home='https://archive.example.test'
export WP_CLI_CONFIG_PATH="$sandbox/wp-cli.yml"
touch "$WP_CLI_CONFIG_PATH"

fixture_wp() (
	cd "$sandbox"
	wp --path="$site" --url="$home" --skip-packages "$@"
)

printf 'Testing %s %s\n' "$mode" "$version"
case "${WP_CORE_ARCHIVE:-}" in
	'') mkdir "$site"; fixture_wp core download --version="${WP_VERSION:-latest}" --skip-content ;;
	*.tar.gz|*.tgz) tar -xzf "$WP_CORE_ARCHIVE" -C "$sandbox" wordpress ;;
	*.zip) unzip -q "$WP_CORE_ARCHIVE" 'wordpress/*' -d "$sandbox" ;;
	*) fail 'Use an official WordPress .tar.gz or .zip containing wordpress/.' ;;
esac
[[ -f "$site/wp-load.php" && ! -f "$site/wp-config.php" && ! -L "$site" ]] || fail 'Expected a fresh WordPress distribution.'
touch "$site/.wp-agent-readiness-test"
content="$site/wp-content"
mkdir -p "$content/plugins" "$content/mu-plugins" "$content/themes/fixture"

# Provide the same minimal theme even when core ships without bundled themes.
printf '/*\nTheme Name: Fixture\n*/\n' > "$content/themes/fixture/style.css"
printf '<?php wp_head(); wp_footer();\n' > "$content/themes/fixture/index.php"
cat > "$content/mu-plugins/000-fixture.php" <<'PHP'
<?php
// Suppress even loopback probes during installation and network conversion.
add_filter( 'pre_http_request', static fn() => new WP_Error( 'offline_fixture' ) );
add_filter( 'pre_wp_mail', '__return_true' );
// An offline test install has no upstream updates to check after installation.
add_action( 'upgrader_process_complete', static function () {
	remove_action( 'upgrader_process_complete', 'wp_version_check' );
	remove_action( 'upgrader_process_complete', 'wp_update_plugins' );
	remove_action( 'upgrader_process_complete', 'wp_update_themes' );
}, 1 );
PHP

db_user=root
db_host=127.0.0.1:3306
if [[ -n "${WP_TEST_SQLITE_ZIP:-}" ]]; then
	unzip -q "$WP_TEST_SQLITE_ZIP" 'sqlite-database-integration/*' -d "$content/plugins"
	cp "$content/plugins/sqlite-database-integration/db.copy" "$content/db.php"
	# A missing drop-in must never fall back to the MySQL test service.
	db_user=sqlite
	db_host=127.0.0.1:1
fi

prefix="wpar_test_$(php -r 'echo bin2hex(random_bytes(6));')_"
fixture_wp config create --dbname=wp_agent_test --dbuser="$db_user" --dbhost="$db_host" \
	--dbprefix="$prefix" --skip-salts --skip-check --extra-php <<'PHP'
define( 'WP_ENVIRONMENT_TYPE', 'local' );
define( 'WP_DEFAULT_THEME', 'fixture' );
define( 'WP_HTTP_BLOCK_EXTERNAL', true );
define( 'WP_DEBUG', true );
define( 'WP_DEBUG_LOG', true );
define( 'WP_DEBUG_DISPLAY', false );
define( 'DISABLE_WP_CRON', true );
define( 'AUTOMATIC_UPDATER_DISABLED', true );
PHP
if [[ -z "${WP_TEST_SQLITE_ZIP:-}" ]]; then
	# Keep the password out of process arguments, files and command output.
	fixture_wp config set DB_PASSWORD "getenv( 'MYSQL_ROOT_PASSWORD' )" --raw
fi

fixture_wp core install --title='Archive' --admin_user=localtest \
	--admin_email='localtest@archive.example.test' --skip-email --quiet
fixture_wp option update blog_public 1
fixture_wp rewrite structure '/%postname%/'
if [[ "$mode" == standard ]]; then
	fixture_wp plugin install "$package" --activate
	fixture_wp plugin is-active wp-agent-readiness
else
	unzip -q "$package" -d "$content/$plugins"
fi

loaded=$(fixture_wp eval 'echo WP_AGENT_READINESS_VERSION . " " . WP_AGENT_READINESS_FILE;')
[[ "$loaded" == "$version $content/$plugins/wp-agent-readiness/wp-agent-readiness.php" ]] || fail 'The expected runtime did not load from the selected ZIP.'
for suite in settings documents site search setup; do
	fixture_wp eval-file "$project/tests/$suite.php" --user=localtest
done
WP_TEST_PATH="$site" TEST_MODE="$mode" python3 "$project/tests/test_http.py"

if [[ "${WP_TEST_MULTISITE:-0}" == 1 ]]; then
	fixture_wp core multisite-convert --title='Archive network'
	fixture_wp core is-installed --network
	if [[ "$mode" == standard ]]; then
		fixture_wp plugin activate wp-agent-readiness --network
		fixture_wp plugin is-active wp-agent-readiness --network
	fi
	fixture_wp eval-file "$project/tests/multisite.php" --user=localtest
fi

if [[ -s "$content/debug.log" ]] && grep -E 'wp-content/(mu-)?plugins/wp-agent-readiness|PHP (Fatal|Parse) error' "$content/debug.log" >&2; then
	fail 'The WordPress debug log contains a runtime error or a plugin diagnostic.'
fi
printf 'Passed %s package integration checks.\n' "$mode"
