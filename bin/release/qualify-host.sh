#!/usr/bin/env bash
#
# Records the target-host evidence a release needs (issue #388): runtime
# versions, every Aggressive Ads Site Health result, cron, concurrent atomic
# cache counters, the portal, and outbound egress denial when canaries are
# given. Prints Markdown to paste into the release issue.
#
# Run it on the server, from the WordPress root, as the account the site runs
# under:
#
#   bash qualify-host.sh > qualification.md
#
# It changes nothing it does not put back: the private-storage check writes a
# probe file and removes it (as Site Health does daily), and the counter check
# uses a cache key of its own and deletes it. No secret is printed.
#
# WP overrides the WP-CLI command, for example WP="wp --path=/srv/site".
# AGGR_PUBLIC_CANARY and AGGR_BLOCKED_CANARIES run the egress check; see the
# runbook's "Outbound policy qualification".
#
# Exits 1 when any check failed, so a clean run is also a clean exit.

# The PHP passed to `wp eval` is single-quoted so the shell leaves its $ alone.
# shellcheck disable=SC2016

set -uo pipefail

WP=${WP:-wp}
read -r -a wp <<<"$WP"
failed=0

fail() {
	failed=1
}

wpe() {
	"${wp[@]}" eval "$1" 2>/dev/null
}

if ! "${wp[@]}" core is-installed >/dev/null 2>&1; then
	echo "WP-CLI cannot load WordPress here. Run from the WordPress root, or set WP." >&2
	exit 2
fi

if ! "${wp[@]}" plugin is-active aggressive-ads >/dev/null 2>&1; then
	echo "Aggressive Ads is not active on this site." >&2
	exit 2
fi

echo "## Target-host qualification — $(date -u '+%Y-%m-%d %H:%M UTC')"
echo
echo "### Runtime"
echo
echo "| Component | Version |"
echo "|---|---|"
wpe '
global $wpdb, $wp_version;
$os = php_uname( "s" ) . " " . php_uname( "r" );
if ( is_readable( "/etc/os-release" ) && preg_match( "/^PRETTY_NAME=\"?([^\"\n]*)/m", (string) file_get_contents( "/etc/os-release" ), $m ) ) {
	$os = $m[1] . " (" . $os . ")";
}
$head   = wp_remote_head( home_url( "/" ), array( "redirection" => 0, "timeout" => 10 ) );
$server = is_wp_error( $head ) ? "unreachable: " . $head->get_error_code() : ( wp_remote_retrieve_header( $head, "server" ) ?: "not disclosed" );
$cache  = wp_using_ext_object_cache() ? "persistent (" . implode( ", ", array_keys( array_intersect_key( get_dropins(), array( "object-cache.php" => true ) ) ) ) . ")" : "none";
$plugin = get_plugin_data( WP_PLUGIN_DIR . "/aggressive-ads/aggressive-ads.php", false, false );
printf( "| Operating system | %s |\n", $os );
printf( "| Web server | %s |\n", $server );
printf( "| PHP (WP-CLI) | %s |\n", PHP_VERSION );
printf( "| Database | %s |\n", $wpdb->db_server_info() );
printf( "| WordPress | %s |\n", $wp_version );
printf( "| Aggressive Ads | %s, schema %s |\n", $plugin["Version"], get_option( "aggr_db_version" ) );
printf( "| Object cache | %s |\n", $cache );
printf( "| Permalinks | %s |\n", get_option( "permalink_structure" ) ?: "plain (the portal needs pretty permalinks)" );
' || fail
echo
echo "The web server's PHP can differ from WP-CLI's: confirm it under Tools → Site Health → Info → Server."
echo

echo "### Site Health"
echo
echo "| Test | Result |"
echo "|---|---|"
health=$(wpe '
require_once ABSPATH . "wp-admin/includes/admin.php";
require_once ABSPATH . "wp-admin/includes/class-wp-site-health.php";
foreach ( WP_Site_Health::get_tests()["direct"] as $key => $test ) {
	if ( 0 !== strpos( $key, "aggr_" ) ) {
		continue;
	}
	$result = call_user_func( $test["test"] );
	printf( "| %s | %s: %s |\n", $key, $result["status"], wp_strip_all_tags( $result["label"] ) );
}
')
if [ -z "$health" ]; then
	echo "| (none) | The tests could not be run |"
	fail
else
	echo "$health"
	grep -q '| critical:' <<<"$health" && fail
	# The launch gate (runbook step 4): anything but good proves nothing.
	grep -q '^| aggr_private_storage | good:' <<<"$health" || fail
fi
echo
echo "\`recommended\` is not a pass: read the test under Tools → Site Health. Private storage must be \`good\`."
echo

echo "### Cron"
echo
wpe '
$disabled = defined( "DISABLE_WP_CRON" ) && DISABLE_WP_CRON;
printf( "- DISABLE_WP_CRON: %s\n", $disabled ? "true (a system cron must run it)" : "false (runs on page views only)" );
$late = 0;
foreach ( _get_cron_array() as $when => $hooks ) {
	foreach ( array_keys( $hooks ) as $hook ) {
		if ( 0 !== strpos( $hook, "aggr_" ) ) {
			continue;
		}
		$overdue = $when < time() - 15 * MINUTE_IN_SECONDS;
		$late   += $overdue ? 1 : 0;
		printf( "- `%s`: next %s UTC%s\n", $hook, gmdate( "Y-m-d H:i", $when ), $overdue ? " — **overdue**" : "" );
	}
}
exit( $late > 0 ? 1 : 0 );
' || fail
schedule=$(crontab -l 2>/dev/null || true)
if grep -E -q 'cron event run|wp-cron\.php' <<<"$schedule"; then
	echo "- System cron for this account: found"
else
	echo "- System cron for this account: **not found** (it may run under another account or in the host's panel; record where)"
fi
echo

echo "### Atomic cache counters"
echo
if [ "$(wpe 'echo wp_using_ext_object_cache() ? 1 : 0;')" = "1" ]; then
	key="aggr_qualify_$$_$RANDOM"
	wpe "wp_cache_delete( '$key', 'aggr_qualify' ); exit( wp_cache_add( '$key', 0, 'aggr_qualify', 600 ) ? 0 : 1 );" || fail
	for _ in $(seq 1 10); do
		wpe "for ( \$i = 0; \$i < 100; \$i++ ) { wp_cache_incr( '$key', 1, 'aggr_qualify' ); }" &
	done
	wait
	total=$(wpe "echo (int) wp_cache_get( '$key', 'aggr_qualify' ); wp_cache_delete( '$key', 'aggr_qualify' );")
	if [ "$total" = "1000" ]; then
		echo "- 10 processes × 100 increments: 1000. Increments are atomic."
	else
		echo "- 10 processes × 100 increments: **${total:-nothing}**, expected 1000. Increments are not atomic."
		fail
	fi
else
	echo "- No persistent object cache: rate limits and frequency caps use the database fallback. Delivery health above says whether that is acceptable for this site's volume."
fi
echo

echo "### Portal"
echo
wpe '
$url  = home_url( "/advertiser/" );
$head = wp_remote_head( $url, array( "redirection" => 0, "timeout" => 10 ) );
$code = is_wp_error( $head ) ? 0 : (int) wp_remote_retrieve_response_code( $head );
printf( "- %s: %s\n", $url, 0 === $code ? "unreachable" : "HTTP " . $code );
exit( 200 === $code || ( $code >= 300 && $code < 400 ) ? 0 : 1 );
' || fail
echo

echo "### Outbound egress"
echo
if [ -n "${AGGR_PUBLIC_CANARY:-}" ] && [ -n "${AGGR_BLOCKED_CANARIES:-}" ]; then
	if curl --noproxy '*' --fail --silent --output /dev/null --max-time 5 "$AGGR_PUBLIC_CANARY"; then
		echo "- Public canary reachable"
	else
		echo "- **Public canary unreachable**: the egress results below prove nothing"
		fail
	fi
	for target in $AGGR_BLOCKED_CANARIES; do
		result=0
		curl --noproxy '*' --silent --output /dev/null --connect-timeout 3 --max-time 5 "$target" || result=$?
		case "$result" in
			7 | 28) echo "- Denied: $target" ;;
			*)
				echo "- **Not denied**: $target (curl $result)"
				fail
				;;
		esac
	done
else
	echo "- Not run: set AGGR_PUBLIC_CANARY and AGGR_BLOCKED_CANARIES (runbook: Outbound policy qualification)."
fi
echo

if [ "$failed" -ne 0 ]; then
	echo "**Result: a check failed.** Fix it before release."
	exit 1
fi

echo "**Result: no check failed.** Record anything marked recommended or not run."
