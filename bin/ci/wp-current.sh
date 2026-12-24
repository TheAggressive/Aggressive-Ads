#!/usr/bin/env bash
#
# Run the WordPress suites against the newest WordPress release.
#
# Every other lane runs the floor, which is pinned and moves only on purpose.
# This one asks wordpress.org which release is current at the moment it runs,
# so it never names a version and never goes stale: the week a new WordPress
# ships, this is what finds out whether the plugin still works on it. The
# release job requires it, so nothing ships untested against the WordPress
# sites are actually running.
#
# CI runs it in the Compose stack (MySQL 8.4, the same as every lane), on the
# official image for the current series, pinned to the digest it resolves to
# now. Without Docker it runs natively, on core downloaded and checksum-verified
# by WP-CLI, the same as `pnpm test:php:native`.
#
# The Core test library comes from the matching wp-phpunit release. If that or
# the image is not published yet — they trail a WordPress release by hours —
# this fails and says so rather than quietly testing an older WordPress.

set -euo pipefail

cd "$(dirname "$0")/../.."

read -r series version library < <(node bin/ci/wordpress-versions.mjs current)

echo "=== Current WordPress: ${version} (series ${series}); test library ${library} ==="

lib=".cache/ci/wp-phpunit-${library}"

if [ ! -f "${lib}/includes/functions.php" ]; then
	rm -rf "${lib}.partial"
	bash bin/ci/retry.sh 3 composer create-project --no-install --no-interaction \
		--no-plugins --no-scripts --quiet \
		wp-phpunit/wp-phpunit "${lib}.partial" "${library}"
	mv "${lib}.partial" "${lib}"
fi

runner="${AGGR_WP_CURRENT_RUNNER:-}"
if [ -z "${runner}" ]; then
	if docker info >/dev/null 2>&1; then runner=docker; else runner=native; fi
fi

case "${runner}" in
	docker)
		php_tag="$(grep -oE 'wordpress:[0-9.]+-php[0-9.]+-apache@' compose.yml \
			| head -n 1 | sed -E 's/.*-(php[0-9.]+)-apache@/\1/')"
		tag="wordpress:${series}-${php_tag}-apache"
		digest="$(node bin/ci/wordpress-versions.mjs digest "${tag}")"
		echo "Image: ${tag}@${digest}"

		export AGGR_WORDPRESS_IMAGE="${tag}@${digest}"
		export AGGR_WP_PHPUNIT_DIR="/var/www/html/wp-content/plugins/aggressive-ads/${lib}"
		export AGGR_COMPOSE_PROJECT=aggressive-ads-wp-current
		export AGGR_WP_PORT=9940

		cleanup() {
			bash bin/ci/environment.sh stop >/dev/null 2>&1 || true
		}
		trap cleanup EXIT

		bash bin/ci/environment.sh start
		echo "WordPress in the container: $(bash bin/ci/environment.sh exec \
			php -r 'include "/var/www/html/wp-includes/version.php"; echo $wp_version;')"

		pnpm test:php:integration
		pnpm test:php:multisite
		;;
	native)
		# Its own database, started empty every time. The everyday native runner
		# keeps its datadir between runs, and schema left there by an older
		# checkout (an index dbDelta never drops) reads as a WordPress regression.
		export AGGR_TESTS_MYSQL_DIR=".cache/ci/mysql-wp-current"
		export AGGR_TESTS_DB_PORT=13307
		bash bin/local/mysql.sh stop >/dev/null 2>&1 || true
		rm -rf "${AGGR_TESTS_MYSQL_DIR}"
		trap 'bash bin/local/mysql.sh stop >/dev/null 2>&1 || true' EXIT

		export AGGR_TESTS_WP_VERSION="${version}"
		export AGGR_TESTS_WP_DIR=".cache/ci/wordpress-current"
		export AGGR_TESTS_WP_CURRENT=1
		WP_PHPUNIT__DIR="$(pwd -P)/${lib}"
		export WP_PHPUNIT__DIR

		bash bin/local/wp-tests.sh
		;;
	*)
		echo "wp-current: unknown runner '${runner}' (docker or native)." >&2
		exit 2
		;;
esac

echo "WordPress ${version} passed the integration and multisite suites."
