#!/usr/bin/env bash
#
# A disposable, loopback-only load-test stack: nginx, PHP-FPM with OPcache,
# Redis through the Redis Object Cache drop-in, and MySQL. No Docker, no sudo.
#
# It reproduces the reference qualification's shape on one host, so a load
# result can be re-measured after a change. It is not production: run the
# qualification again on the real topology before relying on its capacity.
# See docs/load-and-soak-testing.md.
#
# Usage:
#   stack.sh start      build (first run) and start every service
#   stack.sh qualify    seed, snapshot, run the gate, snapshot, evaluate
#   stack.sh wp …       wp-cli against the stack's site
#   stack.sh stop       stop every service, keep the data
#   stack.sh destroy    stop and delete the stack
#
# Requires nginx, php-fpm (8.4+), mysqld, redis-server, wp-cli and Node.
set -euo pipefail

cd "$(dirname "$0")/../.."

REPO="$(pwd -P)"
ROOT="${REPO}/.cache/load/stack"
WP_DIR="${ROOT}/wordpress"
HTTP_PORT="${AGGR_LOAD_HTTP_PORT:-9961}"
FPM_PORT="${AGGR_LOAD_FPM_PORT:-19061}"
REDIS_PORT="${AGGR_LOAD_REDIS_PORT:-16379}"
DB_PORT="${AGGR_LOAD_DB_PORT:-13307}"
FPM_CHILDREN="${AGGR_LOAD_FPM_CHILDREN:-32}"
NGINX_WORKERS="${AGGR_LOAD_NGINX_WORKERS:-8}"
PHP_FPM="${AGGR_LOAD_PHP_FPM:-$(command -v php-fpm || true)}"
URL="http://127.0.0.1:${HTTP_PORT}"

PHP_BIN="${AGGR_LOAD_PHP:-$(command -v php)}"
WP_BIN="$(readlink -f "$(command -v wp)")"

# wp-cli with PHP notices on stderr: the snapshots are JSON on stdout, and a
# newer PHP's deprecation notices from inside the wp-cli phar would corrupt them.
wp_cli() {
	"${PHP_BIN}" -d display_errors=stderr "${WP_BIN}" "$@"
}

mysql_sh() {
	AGGR_TESTS_MYSQL_DIR=.cache/load/stack/mysql \
		AGGR_TESTS_DB_PORT="${DB_PORT}" \
		AGGR_TESTS_DB_NAME=aggr_load \
		bash bin/local/mysql.sh "$@"
}

wp_stack() {
	wp_cli --path="${WP_DIR}" --url="${URL}" "$@"
}

require() {
	local tool
	for tool in nginx redis-server redis-cli wp node; do
		command -v "${tool}" >/dev/null || { echo "load-stack: ${tool} not found" >&2; exit 1; }
	done
	[ -x "${PHP_FPM}" ] || { echo "load-stack: php-fpm not found (set AGGR_LOAD_PHP_FPM)" >&2; exit 1; }
}

write_nginx_conf() {
	mkdir -p "${ROOT}/nginx/tmp"
	cat > "${ROOT}/nginx/nginx.conf" <<EOF
worker_processes ${NGINX_WORKERS};
pid ${ROOT}/nginx/nginx.pid;
error_log ${ROOT}/nginx/error.log warn;

events { worker_connections 4096; }

http {
	include /etc/nginx/mime.types;
	access_log off;
	keepalive_requests 100000;
	client_body_temp_path ${ROOT}/nginx/tmp/body;
	fastcgi_temp_path ${ROOT}/nginx/tmp/fastcgi;
	proxy_temp_path ${ROOT}/nginx/tmp/proxy;
	uwsgi_temp_path ${ROOT}/nginx/tmp/uwsgi;
	scgi_temp_path ${ROOT}/nginx/tmp/scgi;

	# The harness simulates many clients from one host and names each in
	# X-Aggr-Load-IP, so per-address beacon limits apply per simulated client.
	# Trusted only because this server listens on loopback. Never copy this to
	# a public listener: any client can forge the header.
	map \$http_x_aggr_load_ip \$aggr_client {
		""      \$remote_addr;
		default \$http_x_aggr_load_ip;
	}

	# No FastCGI keepalive: each kept connection pins one PHP-FPM child, so
	# more kept connections than children leaves requests waiting on idle ones.
	upstream php {
		server 127.0.0.1:${FPM_PORT};
	}

	server {
		listen 127.0.0.1:${HTTP_PORT};
		root ${WP_DIR};
		index index.php;

		location / {
			try_files \$uri \$uri/ /index.php?\$args;
		}

		location ~ \.php$ {
			include /etc/nginx/fastcgi_params;
			fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name;
			fastcgi_param REMOTE_ADDR \$aggr_client;
			fastcgi_pass php;
		}
	}
}
EOF
}

write_fpm_conf() {
	mkdir -p "${ROOT}/fpm"
	cat > "${ROOT}/fpm/php-fpm.conf" <<EOF
[global]
pid = ${ROOT}/fpm/php-fpm.pid
error_log = ${ROOT}/fpm/error.log
daemonize = yes

[load]
listen = 127.0.0.1:${FPM_PORT}
pm = dynamic
pm.max_children = ${FPM_CHILDREN}
pm.start_servers = 8
pm.min_spare_servers = 4
pm.max_spare_servers = 16
pm.max_requests = 10000
php_admin_value[opcache.enable] = 1
php_admin_value[opcache.memory_consumption] = 256
php_admin_value[opcache.max_accelerated_files] = 20000
php_admin_value[memory_limit] = 256M
EOF
}

build() {
	# Marked only once every step has succeeded, so a failed build resumes.
	[ -f "${ROOT}/.built" ] && return 0

	echo "load-stack: building ${ROOT}"
	mkdir -p "${WP_DIR}"
	[ -f "${WP_DIR}/wp-load.php" ] || wp_cli core download --path="${WP_DIR}" --skip-content --quiet
	mkdir -p "${WP_DIR}/wp-content/plugins"
	ln -sfn "${REPO}" "${WP_DIR}/wp-content/plugins/aggressive-ads"

	[ -f "${WP_DIR}/wp-config.php" ] || wp_cli config create --path="${WP_DIR}" --dbname=aggr_load --dbuser=wordpress \
		--dbpass=wordpress --dbhost="127.0.0.1:${DB_PORT}" --skip-check --quiet \
		--extra-php <<EOF
define( 'WP_ENVIRONMENT_TYPE', 'local' );
define( 'WP_REDIS_HOST', '127.0.0.1' );
define( 'WP_REDIS_PORT', ${REDIS_PORT} );
define( 'WP_REDIS_CLIENT', 'predis' );
// Production shape: a system cron, not cron spawned by traffic.
define( 'DISABLE_WP_CRON', true );
EOF

	wp_stack core is-installed 2>/dev/null || wp_stack core install --title='Aggressive Ads load stack' --admin_user=admin \
		--admin_password=password --admin_email=admin@example.test --skip-email --quiet
	wp_stack plugin activate aggressive-ads --quiet
	wp_stack plugin is-installed redis-cache || wp_stack plugin install redis-cache --quiet
	wp_stack plugin activate redis-cache --quiet
	wp_stack redis enable --force
	touch "${ROOT}/.built"
}

# Whether the process a pid file names is alive.
running() {
	[ -f "$1" ] && kill -0 "$(cat "$1")" 2>/dev/null
}

start() {
	require
	mysql_sh start
	mkdir -p "${ROOT}/redis"

	if ! redis-cli -p "${REDIS_PORT}" ping >/dev/null 2>&1; then
		# The C locale: Redis refuses to start under one the host lacks.
		LC_ALL=C redis-server --port "${REDIS_PORT}" --bind 127.0.0.1 --daemonize yes \
			--pidfile "${ROOT}/redis/redis.pid" --logfile "${ROOT}/redis/redis.log" \
			--dir "${ROOT}/redis" --save '' --appendonly no

		local waited=0
		until redis-cli -p "${REDIS_PORT}" ping >/dev/null 2>&1; do
			[ "${waited}" -ge 20 ] && { echo "load-stack: redis did not start; see ${ROOT}/redis/redis.log" >&2; exit 1; }
			sleep 0.5
			waited=$(( waited + 1 ))
		done
	fi

	write_fpm_conf
	write_nginx_conf
	if ! running "${ROOT}/fpm/php-fpm.pid"; then
		"${PHP_FPM}" --fpm-config "${ROOT}/fpm/php-fpm.conf"
	fi

	if ! running "${ROOT}/nginx/nginx.pid"; then
		nginx -p "${ROOT}/nginx" -c "${ROOT}/nginx/nginx.conf" -e "${ROOT}/nginx/error.log"
	fi

	build
	echo "load-stack: up at ${URL}"
}

stop() {
	[ -f "${ROOT}/nginx/nginx.pid" ] && nginx -p "${ROOT}/nginx" -c "${ROOT}/nginx/nginx.conf" -e "${ROOT}/nginx/error.log" -s quit 2>/dev/null || true
	[ -f "${ROOT}/fpm/php-fpm.pid" ] && kill "$(cat "${ROOT}/fpm/php-fpm.pid")" 2>/dev/null || true
	rm -f "${ROOT}/fpm/php-fpm.pid"
	redis-cli -p "${REDIS_PORT}" shutdown nosave >/dev/null 2>&1 || true
	mysql_sh stop
	echo "load-stack: stopped"
}

qualify() {
	local out="${REPO}/.cache/load"
	mkdir -p "${out}"

	wp_stack eval-file bin/load/seed.php
	# Due maintenance runs first, as a system cron would have run it.
	wp_stack cron event run --due-now --quiet
	wp_stack eval-file bin/load/snapshot.php > "${out}/before.json"
	AGGR_LOAD_BASE_URL="${URL}" node bin/load/run.mjs
	wp_stack eval-file bin/load/snapshot.php > "${out}/after.json"
	node bin/load/evaluate.mjs "${out}/before.json" "${out}/after.json" "${out}/result.json"
}

action="${1:?usage: stack.sh start|qualify|wp|stop|destroy}"
shift

case "${action}" in
	start) start ;;
	qualify) qualify ;;
	wp) wp_stack "$@" ;;
	stop) stop ;;
	destroy)
		stop
		mysql_sh destroy
		rm -rf "${ROOT}"
		echo "load-stack: removed ${ROOT}"
		;;
	*)
		echo "usage: stack.sh start|qualify|wp|stop|destroy" >&2
		exit 2
		;;
esac
