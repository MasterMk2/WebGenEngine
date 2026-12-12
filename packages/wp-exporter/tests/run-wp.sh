#!/bin/sh
# The migration plugin's tests in a WordPress of its own (docs/design/classic-theme-import.md §5.1, §7).
# Local only, never in CI. Runs in WSL with Docker, holding one of the slots all the agents share
# (wge-docker-slot), one run of this script at a time (its containers' names and ports are fixed: see that
# 8792 and 8793 are free before it starts):
#
#   wsl -d Ubuntu -- bash -lc "wge-docker-slot timeout 600 sh '<WSL path>/packages/wp-exporter/tests/run-wp.sh' latest"
#   wsl -d Ubuntu -- bash -lc "wge-docker-slot timeout 600 sh '<WSL path>/packages/wp-exporter/tests/run-wp.sh' min"
#
# latest: the official wordpress:php8.3-apache (WordPress 7.2) with Yoast SEO, Contact Form 7 and ACF,
#         PHP without a usable system temporary folder (WordPress then keeps its temporary files in
#         wp-content/), and the same site on 127.0.0.1:8793 as a server that does not read .htaccess.
# min:    WordPress 6.0 on php:7.4 (PHP's built-in server; the temporary folder is /tmp), and php -l of
#         every PHP file of the plugin with PHP 7.4.
# A third argument adds that many more posts (the large site's test); the WXR files are then split at the
# plugin's own size, else at 4 posts so that the small site is split too.
#
# WGE_TEST_PLUGIN (a folder, outside Git) tests that copy of the plugin instead of packages/wp-exporter,
# with these tests (the tests' folder is laid over its own): how the tests ran on the code before a fix.
#   wsl -d Ubuntu -- bash -lc "WGE_TEST_PLUGIN='<WSL path>' wge-docker-slot timeout 600 sh '<...>/run-wp.sh' latest"
#
# WGE_TEST_MIN_PLUGINS (a folder, outside Git and outside the working copy) gives min the three plugins in
# versions that run on WordPress 6.0 and PHP 7.4, unpacked as <name>/x/<name>/ (wordpress-seo,
# contact-form-7, advanced-custom-fields): they are activated as latest's are, the seed and the export's
# checks of the plugins' data are latest's, and the run's data is in wp-exporter-test/min-plugins…/
# (classic-theme-import.md §3.12, B17).
#   wsl -d Ubuntu -- bash -lc "WGE_TEST_MIN_PLUGINS='<WSL path>' wge-docker-slot timeout 600 sh '<...>/run-wp.sh' min"
# With them, its export and clean-up parts end in 600 s only with WGE_TEST_OPCACHE=1 (PHP's opcode cache
# on for min's server); WGE_TEST_PORT puts min on another port than 8793.
#
# WGE_TEST_PART runs one part after the install, so that a run fits in a time limit (timeout 600): export
# (the export through the screen, WGE's checks, the temporary files) or cleanup (the clean-up phase). Unset,
# both. A part's data is in wp-exporter-test/<mode>-<part>/. Stopped by a signal (timeout), it still removes
# its containers. wge: only the export WGE's import is tried with (e2e.py --phase wge, then wge-import.sh
# on its out/export.zip), with the requests' times and memory (the large site's, with more posts).
#
# WGE_TEST_BASES=1: the seed sets the categories' and the tags' bases (/topics/, /label/) as WordPress's
# permalink screen does; links.json then says them, and WGE's import keeps the terms' old addresses there
# (wge-import.sh checks it: docs/design/redirects.md §2.2).
#
# What it needs, fetched beforehand (never into Git): the Docker images wordpress:php8.3-apache,
# wordpress:cli (only its WP-CLI is used), php:7.4, mariadb:11, php:8.3-apache; and, unpacked under
# packages/server/data/wp-exporter-downloads/<name>/x/: WordPress 6.0 and the three plugins from
# WordPress.org. Its WordPress listens on 127.0.0.1 only (8792 or 8793), cannot reach the network through
# WordPress (WP_HTTP_BLOCK_EXTERNAL), and is removed at the end. The passwords are made for the run and
# kept in packages/server/data/wp-exporter-test/<mode>/secrets.json (outside Git).
#
# Steps: test-job.php (the temporary folder without WordPress); install WordPress, the synthetic theme
# (theme/) and content (seed.php); the visitor's HTML of four pages before and after the plugin is
# activated (must be the same); the export through the screen (e2e.py, Playwright on Windows), WGE's check
# of the zip and of each WXR file (check-export.mjs, wxr-preflight.php); the clean-up after a failure, a
# closed tab and when WP-Cron did not run (e2e.py --phase cleanup); the temporary files after the
# download, an hour later (the scheduled clean-up), after deactivation (another site's jobs kept) and
# after deletion.

set -eu
MODE="${1:-latest}"
MORE="${2:-0}"
BASES=
[ "${WGE_TEST_BASES:-}" != 1 ] || BASES=bases
HERE=$(cd "$(dirname "$0")" && pwd)
ROOT=$(cd "$HERE/../../.." && pwd)
DL="$ROOT/packages/server/data/wp-exporter-downloads"
PART="${WGE_TEST_PART:-}"
case "$PART" in
	'' | export | cleanup | wge) ;;
	*) echo "WGE_TEST_PART: export, cleanup or wge"; exit 2 ;;
esac
PLUGIN="${WGE_TEST_PLUGIN:-$ROOT/packages/wp-exporter}"
case "$MODE" in
	latest) PORT=8792; ALT_PORT=8793 ;;
	# (WGE_TEST_PORT: min on another port, where 8793 is someone else's.)
	min) PORT=${WGE_TEST_PORT:-8793}; ALT_PORT= ;;
	*) echo "usage: run-wp.sh latest|min [more posts]"; exit 2 ;;
esac
# The plugins' folders (latest: the downloads'; min: WGE_TEST_MIN_PLUGINS's, when given).
PLUGINS=
OPC=
TAG=$MODE
if [ "$MODE" = latest ]; then
	PLUGINS=$DL
elif [ -n "${WGE_TEST_MIN_PLUGINS:-}" ]; then
	PLUGINS=$WGE_TEST_MIN_PLUGINS
	TAG=min-plugins
	for p in wordpress-seo contact-form-7 advanced-custom-fields; do
		[ -f "$PLUGINS/$p/x/$p/readme.txt" ] || { echo "WGE_TEST_MIN_PLUGINS: no $p/x/$p/ in $PLUGINS"; exit 2; }
	done
fi
DATA="$ROOT/packages/server/data/wp-exporter-test/$TAG${PART:+-$PART}"
ALT=${ALT_PORT:+http://127.0.0.1:$ALT_PORT}
NET="wge-wpx-$MODE"
DB="wge-wpx-db-$MODE"
WP="wge-wpx-wp-$MODE"
URL="http://127.0.0.1:$PORT"
FAILED=0
fail() { echo "FAIL $*"; FAILED=$((FAILED + 1)); }
ok() { echo "ok   $*"; }
stop() {
	# What WordPress and PHP said, kept for after the run (outside Git).
	if [ -d "$DATA" ]; then
		docker exec "$WP" sh -c 'cat /var/www/html/wp-content/debug.log 2>/dev/null' > "$DATA/debug.log" 2>/dev/null || true
		docker logs "$WP" > "$DATA/server.log" 2>&1 || true
	fi
	docker rm -f "$WP" "$DB" >/dev/null 2>&1 || true
	docker network rm "$NET" >/dev/null 2>&1 || true
}
trap stop EXIT
trap 'exit 143' TERM INT HUP
stop
rm -rf "$DATA"
mkdir -p "$DATA/out"
secret() { head -c 48 /dev/urandom | base64 | tr -dc 'A-Za-z0-9' | head -c 24; }
PW=$(secret)
DBPW=$(secret)
EPW=$(secret)
XPW=$(secret)
printf '{"user":"admin","password":"%s","editorPassword":"%s","exporterPassword":"%s"}\n' "$PW" "$EPW" "$XPW" > "$DATA/secrets.json"
chmod 600 "$DATA/secrets.json"

[ "$PLUGIN" = "$ROOT/packages/wp-exporter" ] || echo "== the plugin tested: $PLUGIN (with the tests of $HERE)"
IMG=php:8.3-apache
[ "$MODE" = min ] && IMG=php:7.4
# (Not in the part wge: only its export is wanted there.)
if [ "$PART" != wge ]; then
	echo "== $MODE: the temporary folder without WordPress (test-job.php)"
	if docker run --rm --pull never -v "$PLUGIN:/p:ro" -v "$HERE:/p/tests:ro" "$IMG" php -d error_reporting=-1 -d display_errors=1 /p/tests/test-job.php; then
		ok "test-job.php with $IMG"
	else
		fail "test-job.php with $IMG"
	fi
	if [ "$MODE" = latest ]; then
		# Again without PHP's sodium functions (WordPress's sodium_compat instead) and without zlib's deflate
		# (the zip stored).
		if docker run --rm --pull never -v "$PLUGIN:/p:ro" -v "$HERE:/p/tests:ro" -v "$DL/wordpress-6.0/x/wordpress/wp-includes/sodium_compat:/sc:ro" \
			-e WGE_TEST_SODIUM_COMPAT=/sc/autoload.php "$IMG" php -d error_reporting=-1 -d display_errors=1 \
			-d disable_functions=sodium_crypto_aead_xchacha20poly1305_ietf_encrypt,sodium_crypto_aead_xchacha20poly1305_ietf_decrypt,deflate_init /p/tests/test-job.php; then
			ok "test-job.php with $IMG, sodium_compat and no deflate"
		else
			fail "test-job.php with $IMG, sodium_compat and no deflate"
		fi
	fi
fi

echo "== $MODE: starting WordPress at $URL"
docker network create "$NET" >/dev/null
docker run -d --name "$DB" --network "$NET" --pull never -e MARIADB_ROOT_PASSWORD="$DBPW" -e MARIADB_DATABASE=wp -e MARIADB_USER=wp -e MARIADB_PASSWORD="$DBPW" mariadb:11 >/dev/null
docker run --rm --pull never --entrypoint cat wordpress:cli /usr/local/bin/wp > "$DATA/wp-cli.phar"
i=0
until docker exec "$DB" healthcheck.sh --connect >/dev/null 2>&1; do
	i=$((i + 1))
	[ "$i" -gt 90 ] && { echo "the database did not start"; exit 1; }
	sleep 1
done

CONFIG="define('WP_HTTP_BLOCK_EXTERNAL', true); define('AUTOMATIC_UPDATER_DISABLED', true); define('WP_AUTO_UPDATE_CORE', false); define('DISABLE_WP_CRON', true); define('WP_MAX_MEMORY_LIMIT', '128M'); define('WP_DEBUG_DISPLAY', false); define('WP_DEBUG_LOG', true);"
set -- -v "$PLUGIN:/var/www/html/wp-content/plugins/wge-exporter:ro" \
	-v "$HERE/theme/wge-sample-classic:/var/www/html/wp-content/themes/wge-sample-classic:ro" \
	-v "$HERE/mu-plugin:/var/www/html/wp-content/mu-plugins:ro" \
	-v "$DATA/wp-cli.phar:/opt/wp-cli.phar:ro" \
	-v "$HERE:/opt/tests:ro"
if [ -n "$PLUGINS" ]; then
	for p in wordpress-seo contact-form-7 advanced-custom-fields; do
		set -- "$@" -v "$PLUGINS/$p/x/$p:/var/www/html/wp-content/plugins/$p:ro"
	done
fi
if [ "$MODE" = latest ]; then
	# No usable system temporary folder, so the jobs are in wp-content/; and the same site on 8793 as a
	# server that does not read .htaccess there would serve it (tests/server/).
	docker run -d --name "$WP" --network "$NET" -p "127.0.0.1:$PORT:80" -p "127.0.0.1:$ALT_PORT:8082" --pull never \
		-e WORDPRESS_DB_HOST="$DB" -e WORDPRESS_DB_USER=wp -e WORDPRESS_DB_PASSWORD="$DBPW" -e WORDPRESS_DB_NAME=wp \
		-e WORDPRESS_DEBUG=1 -e WORDPRESS_CONFIG_EXTRA="$CONFIG" \
		-v "$HERE/server/no-temp.ini:/usr/local/etc/php/conf.d/zz-wge-test.ini:ro" \
		-v "$HERE/server/no-htaccess.conf:/etc/apache2/sites-enabled/zz-wge-test.conf:ro" \
		"$@" wordpress:php8.3-apache >/dev/null
	wpc() { docker exec -u 33:33 "$WP" php -d memory_limit=512M /opt/wp-cli.phar --path=/var/www/html "$@"; }
else
	# PHP 7.4's own check of the plugin's syntax (Yoast's, CF7's and ACF's code paths do not run here).
	lint=$(docker run --rm --pull never -v "$PLUGIN:/p:ro" php:7.4 sh -c 'n=0; bad=0; for f in $(find /p -name "*.php" -not -path "/p/tests/*"); do n=$((n + 1)); php -l "$f" >/dev/null 2>&1 || bad=$((bad + 1)); done; echo "$n $bad"')
	[ "${lint#* }" = 0 ] && ok "php -l of PHP 7.4: ${lint% *} files, no error" || fail "php -l of PHP 7.4: ${lint#* } of ${lint% *} files"
	# WGE_TEST_OPCACHE=1: PHP's opcode cache on for the server (as most hosts have it), in an image of its
	# own. Without it, a request with the three plugins' older versions took 1.5 to 2 s, and the export and
	# clean-up parts of min with the plugins did not end in their 600 s (B17).
	IMG74=wge-wpx-php74
	if [ "${WGE_TEST_OPCACHE:-}" = 1 ]; then
		IMG74=wge-wpx-php74-opcache
		printf 'FROM php:7.4\nRUN docker-php-ext-install mysqli opcache >/dev/null\n' | docker build -q --pull=false -t "$IMG74" - >/dev/null
		OPC='-d opcache.enable=1 -d opcache.memory_consumption=128 -d opcache.max_accelerated_files=20000'
	else
		printf 'FROM php:7.4\nRUN docker-php-ext-install mysqli >/dev/null\n' | docker build -q --pull=false -t "$IMG74" - >/dev/null
	fi
	docker run -d --name "$WP" --network "$NET" -p "127.0.0.1:$PORT:80" --pull never -e PHP_CLI_SERVER_WORKERS=4 -e WGE_OPC="$OPC" \
		-v "$DL/wordpress-6.0/x/wordpress:/src:ro" "$@" "$IMG74" \
		sh -c 'mkdir -p /var/www/html && cp -r /src/. /var/www/html/ && touch /var/tmp/wge-wordpress-copied && exec php -d memory_limit=128M -d max_execution_time=30 $WGE_OPC -S 0.0.0.0:80 -t /var/www/html /opt/tests/router.php' >/dev/null
	wpc() { docker exec "$WP" php -d memory_limit=512M /opt/wp-cli.phar --allow-root --path=/var/www/html "$@"; }
	# (The copy from Windows' disk took 54 s once with the Docker shared by others: up to 3 minutes.) Its end
	# is the mark made after it, outside the site's folder: wp-settings.php alone may be there before the
	# rest of WordPress is (the copy's order is the disk's), and WP-CLI then stops (B13's run).
	i=0
	until docker exec "$WP" test -e /var/tmp/wge-wordpress-copied; do
		i=$((i + 1))
		[ "$i" -gt 180 ] && { echo "WordPress 6.0 was not copied"; exit 1; }
		sleep 1
	done
	echo "WordPress 6.0 copied (waited about $i s)"
	docker exec -i "$WP" php /opt/wp-cli.phar --allow-root --path=/var/www/html config create --dbname=wp --dbuser=wp --dbpass="$DBPW" --dbhost="$DB" --skip-check --extra-php >/dev/null <<EOF
$CONFIG
EOF
	wpc config set WP_DEBUG true --raw >/dev/null
fi
i=0
until [ "$(curl -s -o /dev/null -w '%{http_code}' "$URL/wp-login.php" || true)" != "000" ]; do
	i=$((i + 1))
	[ "$i" -gt 90 ] && { echo "WordPress did not answer"; exit 1; }
	sleep 1
done

echo "== installing the synthetic site"
wpc core install --url="$URL" --title="合成の商店" --admin_user=admin --admin_password="$PW" --admin_email=admin@example.com --skip-email >/dev/null
echo "WordPress $(wpc core version), PHP $(docker exec "$WP" php -r 'echo PHP_VERSION;'), ZipArchive: $(docker exec "$WP" php -r 'echo class_exists("ZipArchive") ? "yes" : "no";')${OPC:+, the opcode cache on for the server}"
wpc theme activate wge-sample-classic >/dev/null
if [ -n "$PLUGINS" ]; then
	wpc plugin activate wordpress-seo contact-form-7 advanced-custom-fields >/dev/null
	echo "plugins: $(wpc plugin list --status=active --fields=name,version --format=csv | grep -v '^name,' | tr '\n' ' ')"
fi
wpc eval-file /opt/tests/seed.php "$EPW" "$XPW" "$MORE" $BASES > "$DATA/seed.json"
# (Bases set in the seed's request are WordPress's from the next one: its rules made again there.)
[ -z "$BASES" ] || wpc rewrite flush >/dev/null
[ "$MORE" -eq 0 ] && wpc option update wge_test_chunk_items 4 >/dev/null
echo "seeded: $(cat "$DATA/seed.json")"
BASE=$(wpc eval 'echo untrailingslashit( get_temp_dir() );')
echo "WordPress's temporary folder: $BASE"
jobs_left() { docker exec "$WP" sh -c "ls -d '$BASE'/wge-export-* 2>/dev/null | wc -l"; }
NEWJOB='$j = WGE_Exporter_Job::create( array( "pages" => array() ) ); if ( is_wp_error( $j ) ) { exit( 1 ); } echo $j->dir;'

# A visitor's HTML of four pages, before and after the plugin is activated: the same, byte for byte.
wpc eval 'echo home_url( "/" ), "\n", get_permalink( get_page_by_path( "company" ) ), "\n", get_category_link( get_category_by_slug( "news" )->term_id ), "\n"; $p = get_posts( array( "numberposts" => 1, "orderby" => "date", "order" => "ASC" ) ); echo get_permalink( $p[0] ), "\n";' > "$DATA/urls.txt"
# Each page asked once first (kept as first-N.html), then another plugin activated and deactivated (Hello
# Dolly, which comes with WordPress), then "before": what happens whenever a plugin is activated is then
# not counted as the exporter's. On WordPress 6.0 with the plugins' older versions the category's page was
# "not found" before the exporter's activation and found after it, the first answer and the next alike
# (B17). Said when "before" differs from the first answer.
n=0
while read -r u; do
	n=$((n + 1))
	curl -s "$u" > "$DATA/first-$n.html"
done < "$DATA/urls.txt"
if wpc plugin is-installed hello; then
	wpc plugin activate hello >/dev/null && wpc plugin deactivate hello >/dev/null
fi
n=0
while read -r u; do
	n=$((n + 1))
	curl -s "$u" > "$DATA/before-$n.html"
	cmp -s "$DATA/first-$n.html" "$DATA/before-$n.html" || echo "note: $u changed when another plugin was activated and deactivated (first-$n.html, before-$n.html)"
done < "$DATA/urls.txt"
wpc plugin activate wge-exporter >/dev/null
n=0
same=0
while read -r u; do
	n=$((n + 1))
	curl -s "$u" > "$DATA/after-$n.html"
	if cmp -s "$DATA/before-$n.html" "$DATA/after-$n.html" && [ -s "$DATA/after-$n.html" ]; then same=$((same + 1)); else fail "a visitor's HTML changed: $u"; fi
	grep -q '<!-- wge:' "$DATA/after-$n.html" && fail "a visitor's page has marks: $u"
done < "$DATA/urls.txt"
ok "a visitor's HTML the same before and after the plugin: $same of $n pages"
wpc cron event list --fields=hook --format=csv | grep -q '^wge_exporter_cleanup$' && ok "the clean-up is scheduled" || fail "the clean-up is not scheduled"

WIN_OUT=$(wslpath -w "$DATA/out")
E2E=$(wslpath -w "$HERE/e2e.py")
SECRETS=$(wslpath -w "$DATA/secrets.json")
if [ "$PART" = wge ]; then
	echo "== the export WGE's import is tried with (e2e.py --phase wge)"
	if python.exe -B -P "$E2E" --base "$URL" --secrets "$SECRETS" --out "$WIN_OUT" --mode "$TAG" --phase wge --seed "$(wslpath -w "$DATA/seed.json")"; then
		ok "the export of the quiet site (out/export.zip), its requests' times and memory, the originals drawn"
	else
		fail "e2e.py --phase wge (see $DATA/out/results-wge.json)"
	fi
fi
if [ "$PART" = "" ] || [ "$PART" = export ]; then
	echo "== the export through the screen (Playwright on Windows)"
	if python.exe -B -P "$E2E" --base "$URL" ${ALT:+--alt "$ALT"} --secrets "$SECRETS" --out "$WIN_OUT" --mode "$TAG"; then
		ok "the export, WGE's check of the zip, the marks, who may not, what a server without .htaccess gives"
	else
		fail "e2e.py (see $DATA/out/results.json)"
	fi
	left=$(jobs_left)
	[ "$left" -eq 0 ] && ok "no temporary files after the download" || fail "$left job folders left after the download"

	if ls "$DATA/out/extracted/content/"wxr-*.xml >/dev/null 2>&1; then
		echo "== WGE's import check of each WXR file (php:8.3-apache)"
		if docker run --rm --pull never -v "$ROOT/packages:/w/packages:ro" -v "$DATA/out:/out:ro" -w /w php:8.3-apache \
			sh -c 'php -d error_reporting=-1 -d display_errors=1 packages/wp-exporter/tests/wxr-preflight.php /w/packages /out/extracted/content/wxr-*.xml'; then
			ok "every WXR file passes WGE's import check"
		else
			fail "a WXR file is refused by WGE's import check"
		fi
	fi
fi

if [ "$PART" = "" ] || [ "$PART" = cleanup ]; then
	echo "== the clean-up without WP-Cron, after a failure and after the tab is closed (e2e.py --phase cleanup)"
	wpc cron event delete wge_exporter_cleanup >/dev/null 2>&1 || true
	aged=$(wpc eval --user=editor "$NEWJOB")
	wpc eval '$jobs = get_option( "wge_exporter_jobs" ); foreach ( $jobs as $id => $j ) { $jobs[ $id ]["created"] -= 2 * HOUR_IN_SECONDS; } update_option( "wge_exporter_jobs", $jobs, false );' >/dev/null
	docker exec "$WP" touch -d '2 hours ago' "$aged"
	if python.exe -B -P "$E2E" --base "$URL" --secrets "$SECRETS" --out "$WIN_OUT" --mode "$TAG" --phase cleanup; then
		ok "a failed export and a closed tab leave no job folder"
	else
		fail "e2e.py --phase cleanup (see $DATA/out/results-cleanup.json)"
	fi
	wpc cron event list --fields=hook --format=csv | grep -q '^wge_exporter_cleanup$' && ok "opening the screen schedules the clean-up again" || fail "the clean-up is not scheduled again"
	docker exec "$WP" test -d "$aged" && fail "a job of two hours ago is left after the screen was opened" || ok "opening the screen removes a job of two hours ago"
fi

if [ "$PART" = "" ] || [ "$PART" = export ]; then
	echo "== the temporary files"
	dir=$(wpc eval --user=admin "$NEWJOB")
	mode=$(docker exec "$WP" stat -c %a "$dir")
	[ "$mode" = 700 ] && ok "a job's folder is 700 ($dir)" || fail "a job's folder is $mode"
	wpc eval 'WGE_Exporter_Job::cleanup();' >/dev/null
	docker exec "$WP" test -d "$dir" && ok "a new job is kept by the clean-up" || fail "a new job was removed by the clean-up"
	wpc eval '$jobs = get_option( "wge_exporter_jobs" ); foreach ( $jobs as $id => $j ) { $jobs[ $id ]["created"] -= 2 * HOUR_IN_SECONDS; } update_option( "wge_exporter_jobs", $jobs, false );' >/dev/null
	wpc cron event run wge_exporter_cleanup >/dev/null || fail "the scheduled clean-up is not there to run"
	docker exec "$WP" test -d "$dir" && fail "a job of two hours ago is left after the scheduled clean-up" || ok "the scheduled clean-up removes a job of two hours ago"
	dir=$(wpc eval --user=admin "$NEWJOB")
	# Fresh job folders of other sites sharing the temporary folder: one of the older version's name, one of
	# this version's with another site's mark.
	OTHERS="$BASE/wge-export-0ther0site0job0abcdefghijklmnopq $BASE/wge-export-0123456789ab-0ther0site0job0abcdefghijklm"
	for o in $OTHERS; do wpc eval "wp_mkdir_p( '$o' ); file_put_contents( '$o/export.zip.php', 'x' );" >/dev/null; done
	wpc plugin deactivate wge-exporter >/dev/null
	docker exec "$WP" test -d "$dir" && fail "a job is left after deactivation" || ok "deactivation removes the jobs"
	for o in $OTHERS; do docker exec "$WP" test -d "$o" && ok "deactivation keeps another site's fresh job ($(basename "$o"))" || fail "deactivation removed another site's fresh job ($(basename "$o"))"; done
	docker exec "$WP" rm -rf $OTHERS
	wpc cron event list --fields=hook --format=csv | grep -q '^wge_exporter_cleanup$' && fail "the clean-up is still scheduled after deactivation" || ok "deactivation unschedules the clean-up"
	dir=$(wpc eval --user=admin 'require_once WP_PLUGIN_DIR . "/wge-exporter/includes/class-wge-exporter-job.php"; '"$NEWJOB")
	wpc plugin uninstall wge-exporter --skip-delete >/dev/null
	docker exec "$WP" test -d "$dir" && fail "a job's folder is left after deletion" || ok "deletion (uninstall.php) removes the jobs' folders"
	[ -z "$(wpc option get wge_exporter_jobs 2>/dev/null || true)" ] && ok "deletion removes the option" || fail "the option is left after deletion"
fi

echo "== PHP's notices of the plugin (WP_DEBUG_LOG and the server's log)"
{ docker exec "$WP" sh -c 'cat /var/www/html/wp-content/debug.log 2>/dev/null' || true; docker logs "$WP" 2>&1 || true; } | grep -E 'PHP (Warning|Notice|Deprecated|Fatal error|Parse error)' | grep 'plugins/wge-exporter/' > "$DATA/php-notices.txt" || true
[ -s "$DATA/php-notices.txt" ] && fail "PHP said something of the plugin (see php-notices.txt)" || ok "PHP said nothing of the plugin"

echo "== $MODE: $FAILED failed"
[ "$FAILED" -eq 0 ]
