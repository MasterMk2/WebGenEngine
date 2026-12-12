#!/bin/sh
# The migration plugin's zip through WGE's 「WordPress からインポート」, as a person would (wp-plugin-data.md
# §6, classic-theme-import.md §3.8, §3.9): a throwaway standalone WGE site with pages and a blog, in Docker,
# the working copy's packages copied in (tar: a mount may show an older tree on this machine), the
# container's files checked against the working copy's (sha256sum), its first admin made here (a password
# made for the run, on standard input), and wge-import.py (Playwright on Windows, a temporary profile) run
# on it. The container is removed at the end, also when a timeout stops this. Local only, never in CI.
# Run in WSL holding one of the shared Docker slots:
#
#   wsl -d Ubuntu -- bash -lc "wge-docker-slot timeout 600 sh '<WSL path>/packages/wp-exporter/tests/wge-import.sh' '<zip>' '<out>' [port] [originals]"
#
# <zip>: the plugin's export (a WSL path). <out>: a folder outside Git for the steps, the screenshots and
# the results (made new). [port]: 8794 unless given (must be free). [originals]: a folder of the WordPress
# pages' screenshots (e2e.py's out/originals) to set beside the converted ones (classic §5.1).
# WGE_TEST_CHROMIUM (from Windows, with WSLENV) names another Chromium build for Playwright, as for e2e.py.
# WGE_TEST_NO_SITE_URL=1: the site without its address (no WGE_SITE_URL), its forms off: the screen must
# say why the rules and the recipients are not made (classic-theme-import.md §3.12 の 5).

set -eu
HERE=$(cd "$(dirname "$0")" && pwd)
ROOT=$(cd "$HERE/../../.." && pwd)
ZIP=$1
OUT=$2
PORT=${3:-8794}
ORIGINALS=${4:-}
NAME="wge-wpx-import-$PORT"
URL="http://127.0.0.1:$PORT"
stop() { docker rm -f "$NAME" >/dev/null 2>&1 || true; }
trap stop EXIT
trap 'exit 143' TERM INT HUP

[ -f "$ZIP" ] || { echo "no zip: $ZIP"; exit 2; }
if docker ps -a --format '{{.Names}}' | grep -qx "$NAME" || ss -ltn | grep -qE ":$PORT[[:space:]]"; then
	echo "port $PORT or the container $NAME is taken"
	exit 1
fi
rm -rf "$OUT"
mkdir -p "$OUT"

echo "== a standalone WGE site (pages and a blog) at $URL"
# The site's address (a documentation domain, never asked for): the contact forms, their notices and
# their rules need one (standalone-entry.php; without it /api/rules and /api/inquiries answer 404, and
# say why: no-site-url).
SITE_URL=https://www.example.com/
NO_SITE_URL=
if [ "${WGE_TEST_NO_SITE_URL:-}" = 1 ]; then
	SITE_URL=
	NO_SITE_URL=--no-site-url
	echo "   (without the site's address)"
fi
docker run -d --rm --pull never --name "$NAME" -p "127.0.0.1:$PORT:8080" \
	-e WGE_ORIGIN="$URL,http://localhost:$PORT" -e WGE_DATA=/app/data \
	-e WGE_BLOG_TITLE="お知らせ" -e WGE_SITE_NAME="合成の商店" -e WGE_SECOND_FACTOR=optional \
	${SITE_URL:+-e WGE_SITE_URL=$SITE_URL} \
	-w /app php:8.3-apache sleep 3000 >/dev/null
docker exec "$NAME" mkdir -p /app/data
(cd "$ROOT" && tar --exclude=packages/server/data -cf - packages) | docker exec -i "$NAME" tar -xf - -C /app

# What the container runs, against the working copy.
FILES="packages/server/WpImport.php packages/server/WpData.php packages/server/WpContent.php packages/server/Wxr.php packages/server/WpThemeParts.php packages/server/Api.php packages/server/Standalone.php packages/server/SiteAdmin.php packages/server/standalone-entry.php packages/editor/import.mjs packages/editor/cf7-import.mjs packages/editor/cf7-import-core.mjs packages/editor/acf-import.mjs packages/editor/acf-core.mjs packages/editor/classic-import.mjs packages/editor/classic-theme-core.mjs packages/editor/wp-export-core.mjs"
inside=$(docker exec -w /app "$NAME" sha256sum $FILES)
outside=$(cd "$ROOT" && sha256sum $FILES)
if [ "$inside" = "$outside" ]; then
	echo "ok   the container's files are the working copy's ($(echo "$FILES" | wc -w) files, sha256)"
else
	echo "FAIL the container's files differ from the working copy's"
	exit 1
fi

docker exec -d -w /app "$NAME" php -d sendmail_path="php /app/packages/server/catch-mail.php /app/data/mail" -S 0.0.0.0:8080 packages/server/standalone-entry.php
i=0
until [ "$(curl -s -o /dev/null -w '%{http_code}' "$URL/editor/login.html" || true)" = "200" ]; do
	i=$((i + 1))
	[ "$i" -gt 60 ] && { echo "WGE did not answer"; exit 1; }
	sleep 1
done
PW=$(head -c 48 /dev/urandom | base64 | tr -dc 'A-Za-z0-9' | head -c 24)
printf '%s\n' "$PW" | docker exec -i -w /app "$NAME" php packages/server/standalone-entry.php --add-admin tester >/dev/null
printf '{"user":"tester","password":"%s"}\n' "$PW" > "$OUT/secrets.json"
chmod 600 "$OUT/secrets.json"

echo "== the zip through 「WordPress からインポート」 (Playwright on Windows)"
set -- --base "$URL" --zip "$(wslpath -w "$ZIP")" --secrets "$(wslpath -w "$OUT/secrets.json")" --out "$(wslpath -w "$OUT")" --container "$NAME"
[ -z "$ORIGINALS" ] || set -- "$@" --originals "$(wslpath -w "$ORIGINALS")"
[ -z "$NO_SITE_URL" ] || set -- "$@" "$NO_SITE_URL"
if python.exe -B -P "$(wslpath -w "$HERE/wge-import.py")" "$@"; then
	echo "ok   the import (see $OUT/results.json)"
else
	echo "FAIL the import (see $OUT/results.json)"
	exit 1
fi
