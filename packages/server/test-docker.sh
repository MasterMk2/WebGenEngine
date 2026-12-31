#!/bin/sh
# Runs test.php, test-standalone.php, test-operations.php, test-forms.php, test-design.php, test-editions.php, test-switch.php, test-editions-admin.php, test-edition-visibility.php, test-edition-folders.php, test-edition-hosts.php, test-edition-rename.php, test-edition-rename-folder.php, test-edition-words.php, test-notfound.php, test-analytics.php, test-tag-manager.php, test-taxonomy.php, test-media.php, test-security.php, test-mail.php, test-mail-words.php, test-wp-import.php, test-php-serialized.php, test-theme-parts.php, test-zip.php, test-site-source.php, test-passkeys.php, test-mcp.php, test-external-login.php, test-redirects.php, test-ml-dsa.php, test-update.php, test-sql-portable.php, test-db.php, test-db-rows.php, test-installer-db.php, test-installer-diagnose.php, test-installer-words.php and test-diagnose.php (without a MySQL server) in Docker for each supported PHP version (D7).
# Usage: sh server/test-docker.sh [image ...]   (default: php:8.3-apache php:8.5-cli-alpine)
set -eu
cd "$(dirname "$0")/.."
status=0
[ $# -gt 0 ] || set -- php:8.3-apache php:8.5-cli-alpine
# --pull never: a missing image is an error here, never a download.
# tools/ beside packages/: the update tests build kits and releases with tools/build-rental.php and build-update.php,
# the installer's with tools/build-installer.php.
for image in "$@"; do
  for test in test.php test-standalone.php test-operations.php test-forms.php test-design.php test-editions.php test-switch.php test-editions-admin.php test-edition-visibility.php test-edition-folders.php test-edition-hosts.php test-edition-rename.php test-edition-rename-folder.php test-edition-words.php test-notfound.php test-analytics.php test-tag-manager.php test-taxonomy.php test-media.php test-security.php test-mail.php test-mail-words.php test-wp-import.php test-php-serialized.php test-theme-parts.php test-zip.php test-site-source.php test-passkeys.php test-mcp.php test-external-login.php test-redirects.php test-ml-dsa.php test-update.php test-sql-portable.php test-db.php test-db-rows.php test-installer-db.php test-installer-diagnose.php test-installer-words.php test-diagnose.php; do
    docker run --rm --pull never -v "$PWD":/w/packages:ro -v "$PWD/../tools":/w/tools:ro -w /w "$image" \
      php -d error_reporting=-1 -d display_errors=1 "packages/server/$test" || status=1
  done
done
exit $status
