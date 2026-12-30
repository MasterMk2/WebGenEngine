#!/bin/sh
# Runs test.php, test-standalone.php, test-operations.php, test-forms.php, test-design.php, test-editions.php, test-switch.php, test-editions-admin.php, test-edition-visibility.php, test-edition-folders.php, test-edition-hosts.php, test-edition-rename.php, test-edition-rename-folder.php, test-edition-words.php, test-notfound.php, test-analytics.php, test-tag-manager.php, test-taxonomy.php, test-media.php, test-security.php, test-mail.php, test-mail-words.php, test-wp-import.php, test-php-serialized.php, test-theme-parts.php, test-zip.php, test-site-source.php, test-passkeys.php, test-mcp.php, test-external-login.php, test-redirects.php, test-update.php, test-sql-portable.php, test-db.php, test-db-rows.php, test-installer-db.php, test-installer-diagnose.php, test-installer-words.php and test-diagnose.php (without a MySQL server) in Docker for each supported PHP version (D7).
# Usage: sh server/test-docker.sh [image ...]   (default: php:8.3-apache php:8.5-cli-alpine)
set -eu
cd "$(dirname "$0")/.."
status=0
[ $# -gt 0 ] || set -- php:8.3-apache php:8.5-cli-alpine
# --pull never: a missing image is an error here, never a download.
# tools/ beside packages/: the update tests build kits and releases with tools/build-rental.php and build-update.php,
# the installer's with tools/build-installer.php.
tests="test.php test-standalone.php test-operations.php test-forms.php test-design.php test-editions.php test-switch.php test-editions-admin.php test-edition-visibility.php test-edition-folders.php test-edition-hosts.php test-edition-rename.php test-edition-rename-folder.php test-edition-words.php test-notfound.php test-analytics.php test-tag-manager.php test-taxonomy.php test-media.php test-security.php test-mail.php test-mail-words.php test-wp-import.php test-php-serialized.php test-theme-parts.php test-zip.php test-site-source.php test-passkeys.php test-mcp.php test-external-login.php test-redirects.php test-update.php test-sql-portable.php test-db.php test-db-rows.php test-installer-db.php test-installer-diagnose.php test-installer-words.php test-diagnose.php"
# One container per image, JOBS tests at a time inside it (default: one per core). JOBS=1 runs them one by one.
# --tmpfs /tmp: every test writes its SQLite files under /tmp, and most of the time went to their fsyncs.
# test-php-serialized.php measures times of 0.05 s, so it runs alone, before the others. The slowest ones start first.
# The ":" after each test: xargs stops at an exit status of 255, which is what PHP gives after a fatal error.
first=test-php-serialized.php
slow="test-update.php test-edition-rename-folder.php test-security.php test-wp-import.php test-edition-words.php test-mail.php"
rest=$slow
for test in $tests; do
  case " $first $slow " in *" $test "*) ;; *) rest="$rest $test" ;; esac
done
for image in "$@"; do
  docker run --rm --pull never --tmpfs /tmp -v "$PWD":/w/packages:ro -v "$PWD/../tools":/w/tools:ro -w /w \
    -e JOBS="${JOBS:-}" -e TESTS="$tests" -e FIRST="$first" -e REST="$rest" "$image" sh -c '
      out=$(mktemp -d)
      export out
      one() { printf "%s\n" "$@" | xargs -P "$jobs" -n 1 sh -c "php -d error_reporting=-1 -d display_errors=1 packages/server/\$0 > \$out/\$0 2>&1 && : > \$out/\$0.ok; :"; }
      jobs=1; one $FIRST
      jobs=${JOBS:-$(nproc)}; one $REST
      status=0
      for test in $TESTS; do
        cat "$out/$test" || status=1
        [ -e "$out/$test.ok" ] || { echo "FAILED: $test"; status=1; }
      done
      exit $status' || status=1
done
exit $status
