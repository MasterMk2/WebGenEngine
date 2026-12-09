#!/bin/sh
# Starts the editor on its own, with its sign-in and roles (standalone-entry.php,
# docs/design/standalone.md), at http://127.0.0.1:8770/editor/ in Docker (WSL). The port is
# published on 127.0.0.1 only.
# Usage: sh server/run-dev-standalone.sh [image] [port] [blog title] [site name]
#   (default: php:8.3-apache 8770; "-" as the blog title is no blog, as with run-dev.sh)
# Data goes to server/data/standalone/ (Git ignores server/data/), or standalone-blog/,
# standalone-pages/ or standalone-site-blog/ with a blog, a site, or both. The published pages are
# written to its site/ but not served (standalone.md §7).
# The first admin, with the password typed where it is not shown (never as an argument):
#   wsl -d Ubuntu -- docker exec -it wge-standalone-8770 php packages/server/standalone-entry.php --add-admin <name>
# The second step of signing in (standalone.md §10) is optional here, so a test signs in with a
# password alone; WGE_SECOND_FACTOR=required in the environment makes it as on a server:
#   wsl -d Ubuntu -- env WGE_SECOND_FACTOR=required sh packages/server/run-dev-standalone.sh
# E-mail is never sent from here: what mail() hands over is kept in the data folder's mail/
# (catch-mail.php, docs/design/mail.md §6). The contact forms and their notices need the site's
# address, which may be given as WGE_SITE_URL (and the sender as WGE_MAIL_FROM) in the environment.
# WGE_SMTP_FILE (a path inside the container, such as /app/packages/server/data/smtp.php) sends
# through SMTP instead (docs/design/mail.md §16).
set -eu
cd "$(dirname "$0")/.."
second=${WGE_SECOND_FACTOR:-optional}
image=${1:-php:8.3-apache}
port=${2:-8770}
blog=${3:-}
[ "$blog" != "-" ] || blog=
site=${4:-}
data=server/data/standalone
[ -z "$site" ] || data=server/data/standalone-pages
[ -z "$blog" ] || data=server/data/standalone-blog
[ -z "$site" ] || [ -z "$blog" ] || data=server/data/standalone-site-blog
mkdir -p "$data"
# A container left over from a previous run would hold the port.
docker rm -f "wge-standalone-$port" >/dev/null 2>&1 || true
exec docker run --rm --pull never --name "wge-standalone-$port" -p "127.0.0.1:$port:8080" \
  -e WGE_ORIGIN="http://127.0.0.1:$port,http://localhost:$port" \
  -e WGE_DATA="/app/packages/$data" -e WGE_BLOG_TITLE="$blog" -e WGE_SITE_NAME="$site" -e WGE_SECOND_FACTOR="$second" \
  -e WGE_SITE_URL="${WGE_SITE_URL:-}" -e WGE_MAIL_FROM="${WGE_MAIL_FROM:-}" -e WGE_SMTP_FILE="${WGE_SMTP_FILE:-}" \
  -v "$PWD":/app/packages -w /app "$image" \
  php -d sendmail_path="php /app/packages/server/catch-mail.php /app/packages/$data/mail" -S 0.0.0.0:8080 packages/server/standalone-entry.php
