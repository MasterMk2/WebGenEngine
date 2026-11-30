#!/bin/sh
# Starts the editor with the PHP save API at http://127.0.0.1:8766/editor/ in Docker (WSL).
# The port is published on 127.0.0.1 only: the API has no accounts yet (router.php).
# Usage: sh server/run-dev.sh [image] [port] [blog title] [site name] [languages]
#   (default: php:8.3-apache 8766, no blog, no site; "-" as the blog title is no blog, since an
#   empty argument can be lost on its way through wsl)
# Data (SQLite and the published site) goes to server/data/, which Git ignores. With a blog
# title the site is a blog (blog.md) and its data goes to server/data/blog/ instead; with a
# site name (and no blog title) it is a site of pages (site.md), in server/data/pages/; with both,
# a site with its blog under blog/ (site.md §9), in server/data/site-blog/:
#   sh server/run-dev.sh php:8.3-apache 8768 - 合成の祭
# With languages too (WGE_SITE_LANGS, i18n.md), a site of pages in two languages, its data with
# "-langs" after the folder's name (server/data/pages-langs/):
#   sh server/run-dev.sh php:8.3-apache 8772 - 合成の祭 ja,en
# WGE_SITE_URL, WGE_SITE_ICON, WGE_SITE_IMAGE and WGE_SITE_PAGE_TYPE are passed on when set (site.md
# §3.1, §10), so the canonical address, the sitemap, the plugins' scripts' source and the site's icon
# can be tried here, and WGE_SITE_NAME_EN and WGE_SITE_NAME_JA (i18n.md §1); through wsl, give them
# with env:
#   wsl -d Ubuntu -- env WGE_SITE_URL=http://127.0.0.1:8768/site/ sh server/run-dev.sh php:8.3-apache 8768 - 合成の祭
set -eu
cd "$(dirname "$0")/.."
image=${1:-php:8.3-apache}
port=${2:-8766}
blog=${3:-}
[ "$blog" != "-" ] || blog=
site=${4:-}
langs=${5:-}
data=server/data
[ -z "$site" ] || data=server/data/pages
[ -z "$blog" ] || data=server/data/blog
[ -z "$site" ] || [ -z "$blog" ] || data=server/data/site-blog
[ -z "$site" ] || [ -z "$langs" ] || data="$data-langs"
mkdir -p "$data"
# A container left over from a previous run would hold the port.
docker rm -f "wge-dev-$port" >/dev/null 2>&1 || true
exec docker run --rm --pull never --name "wge-dev-$port" -p "127.0.0.1:$port:8080" -e WGE_PORT="$port" \
  -e WGE_DATA="/app/packages/$data" -e WGE_BLOG_TITLE="$blog" -e WGE_SITE_NAME="$site" -e WGE_SITE_LANGS="$langs" \
  -e WGE_SITE_URL="${WGE_SITE_URL:-}" -e WGE_SITE_ICON="${WGE_SITE_ICON:-}" -e WGE_SITE_IMAGE="${WGE_SITE_IMAGE:-}" -e WGE_SITE_PAGE_TYPE="${WGE_SITE_PAGE_TYPE:-}" \
  -e WGE_SITE_NAME_EN="${WGE_SITE_NAME_EN:-}" -e WGE_SITE_NAME_JA="${WGE_SITE_NAME_JA:-}" \
  -v "$PWD":/app/packages -w /app "$image" \
  php -S 0.0.0.0:8080 -t packages packages/server/router.php
