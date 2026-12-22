# The editor and the save API behind a trusted front (docs/design/server.md §6).
# Build:  docker build -t webgenengine .
# Run:    docker run -v <data>:/data -v <site>:/site -v <key file>:/run/wge-key:ro \
#           -e WGE_SVC_KEY_FILE=/run/wge-key -e WGE_SVC_CLIENT=<client ID> -e WGE_SITE_URL=<https://…> webgenengine
# Without the key and the client ID it serves nothing. Never publish its port: only the front calls it.
ARG PHP_IMAGE=php:8.3-cli-alpine
FROM ${PHP_IMAGE}

WORKDIR /app
COPY packages/source/schema.json packages/source/theme.default.json packages/source/
COPY packages/source/render packages/source/render
COPY packages/source/js packages/source/js
COPY packages/source/php packages/source/php
# The words of what a source breaks, read by both (docs/design/admin-english.md §36).
COPY packages/source/words packages/source/words
COPY packages/editor packages/editor
COPY packages/server/Api.php packages/server/Blog.php packages/server/Data.php packages/server/Front.php packages/server/PageStore.php packages/server/Plugins.php packages/server/Site.php packages/server/StaticFiles.php packages/server/SvcAuth.php packages/server/trusted-front.php packages/server/
# Publishing at a set time, cron and the backups (docs/design/operations.md): php packages/server/trusted-front.php --cron
COPY packages/server/Schedules.php packages/server/Cron.php packages/server/Backups.php packages/server/
# The site's design: the fonts admins choose on the screen (docs/design/design.md).
COPY packages/source/fonts.json packages/source/
COPY packages/server/Design.php packages/server/
# Editions: several whole sites in one server, and switching them (docs/design/editions.md).
COPY packages/server/Editions.php packages/server/EditionSwitch.php packages/server/EditionAdmin.php packages/server/EditionCopy.php packages/server/MovedPages.php packages/server/
# An edition's theme and data types as the screen changes them, shared with the site on its own (docs/design/site-settings.md).
COPY packages/server/SiteFiles.php packages/server/
# How each edition is shown (public, noindex, private) and the way of viewing a private one (editions.md §5.1, server.md §6.5).
COPY packages/server/EditionVisibility.php packages/server/StoppedPages.php packages/server/PrivateView.php packages/server/
# Each edition in its own folder: the page put at the site's top (editions.md §14).
COPY packages/server/TopPage.php packages/server/
# The server's words in each language, and their tables (docs/design/admin-english.md).
COPY packages/server/Words.php packages/server/
COPY packages/server/words packages/server/words
# The uploaded files listed to be chosen again (docs/design/media.md).
COPY packages/server/Media.php packages/server/
# A blog's categories and tags (docs/design/taxonomy.md).
COPY packages/server/Taxonomy.php packages/server/
# A published page's old address sent on to where it is now (docs/design/redirects.md).
COPY packages/server/Redirects.php packages/server/

# The built-in server, with a few workers so that one slow request does not hold the others. Four is
# the default; -e PHP_CLI_SERVER_WORKERS=8 on docker run gives more (each worker is a process: mind
# --memory and --pids-limit; docs/design/server.md §6.6).
ENV WGE_DATA=/data WGE_SITE_DIR=/site PHP_CLI_SERVER_WORKERS=4
# OPcache must be on in the built-in server, as the official images have it (docker-php-ext-opcache.ini;
# part of PHP itself from 8.5): without it every request compiles the PHP files again, some 60 ms
# (#387, server.md §6.6). The build stops when it is not, asked of php -S with CMD's JIT settings.
RUN set -e; \
    printf '%s\n' '<?php $s = function_exists("opcache_get_status") ? opcache_get_status(false) : false;' \
      'echo is_array($s) && $s["opcache_enabled"] && empty($s["jit"]["on"]) ? "on" : "off";' > /tmp/wge-opcache.php; \
    php -d opcache.jit=disable -d opcache.jit_buffer_size=0 -S 127.0.0.1:8099 /tmp/wge-opcache.php >/dev/null 2>&1 & pid=$!; \
    got=''; for i in $(seq 30); do sleep 1; got="$(php -r 'echo @file_get_contents("http://127.0.0.1:8099/");')"; [ -n "$got" ] && break; done; \
    kill "$pid"; rm /tmp/wge-opcache.php; \
    [ "$got" = on ] || { echo "OPcache is not on in php -S, or its JIT is (got: ${got:-no answer}): docs/design/server.md 6.6" >&2; exit 1; }
RUN mkdir -p /data /site && chown www-data:www-data /data /site
USER www-data
EXPOSE 8080
# OPcache's JIT off, said here rather than left to PHP's default: with it, PHP 8.3's built-in server
# died of SIGSEGV now and then in the middle of a switch of editions (docs/design/server.md §6.1).
# Errors go to the log, never into an answer, and without the values of the arguments: the way of
# viewing a private edition answers requests from outside (server.md §6.5).
CMD ["php", "-d", "opcache.jit=disable", "-d", "opcache.jit_buffer_size=0", "-d", "display_errors=0", "-d", "log_errors=1", "-d", "zend.exception_ignore_args=1", "-S", "0.0.0.0:8080", "packages/server/trusted-front.php"]
