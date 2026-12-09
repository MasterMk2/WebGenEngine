#!/bin/sh
# The installer (docs/design/installer.md) under Apache, used as a browser would: a public folder with
# the installer alone in it, through to the editor and a published page, and what must be refused.
#   E  the editor on an origin of its own (localhost:8091), the site on another (localhost:8092, its
#      public_html beside the editor's folder); the folder above them may be written, so
#      WebGenEngine's folder goes outside both
#   F  one origin (localhost:8093): the site at its root, the editor in /cms/; nothing above it may be
#      written, so WebGenEngine's folder goes inside the editor's
#   G  a copy with one packed character changed, and a file of another program beside it (localhost:8094)
#   H  a copy with every line end turned to CRLF, as an FTP program sending it as text does
#      (localhost:8095, its site localhost:8096)
#   I  E's editor folder again where .htaccess is not read (AllowOverride None, localhost:8097)
# Nothing is published outside the container: the ports are its own.
# Usage: sh packages/server/test-installer.sh            in WSL: in php:8.3-apache (--pull never), and the
#            page for an old PHP in php:7.0-cli-alpine when that image is there
#        sh packages/server/test-installer.sh --here     inside a php:*-apache container (CI)
#        sh packages/server/test-installer.sh --old-php  inside php:7.0-cli-alpine (CI)
set -eu
cd "$(dirname "$0")/../.."
image=${WGE_APACHE_IMAGE:-php:8.3-apache}
case "${1:-}" in
  --here) ;;
  --old-php)
    # PHP 7.0 reads the installer, and answers only that PHP must be switched (§4).
    php -l tools/installer.php >/dev/null
    php -S 127.0.0.1:8099 tools/installer.php >/dev/null 2>&1 &
    server=$!
    sleep 1
    status=0
    php -r '
      $body = (string) @file_get_contents("http://127.0.0.1:8099/wge-install.php");
      $head = implode("\n", $http_response_header ?? []);
      $ok = strpos($body, "PHP 8.3") !== false && strpos($body, "WGE_") === false && stripos($head, "Cache-Control: no-store, private") !== false;
      echo "installer (php " . PHP_VERSION . "): " . ($ok ? "1 passed, 0 failed" : "0 passed, 1 failed") . "\n";
      exit($ok ? 0 : 1);' || status=1
    kill "$server"
    exit $status ;;
  *)
    status=0
    if docker image inspect php:7.0-cli-alpine >/dev/null 2>&1; then
      docker run --rm --pull never -v "$PWD":/w:ro -w /w php:7.0-cli-alpine sh packages/server/test-installer.sh --old-php || status=1
    fi
    docker run --rm --pull never -v "$PWD":/w:ro -w /w "$image" sh packages/server/test-installer.sh --here || status=1
    exit $status ;;
esac

rm -rf /tmp/wge-install.php /tmp/kit
php tools/build-installer.php /tmp/wge-install.php >/dev/null
# The kit as build-rental makes it, to compare what the installer put in place with.
php tools/build-rental.php /tmp/kit --home=wge-installer-home >/dev/null

rm -rf /var/www/e /var/www/f /var/www/g /var/www/h
mkdir -p /var/www/e/cms /var/www/e/public_html /var/www/e/ro /var/www/f/cms /var/www/g/cms /var/www/h/cms /var/www/h/site
# E: what a server puts in a new public folder by itself (a default page, a line of its own in
# .htaccess); a link to the site's folder, and a folder PHP may not write to.
cp /tmp/wge-install.php /var/www/e/cms/wge-install.php
printf '<p>the server default page</p>\n' > /var/www/e/cms/index.html
printf '# a line the server put here\n' > /var/www/e/cms/.htaccess
printf '<p>the site before</p>\n' > /var/www/e/public_html/index.html
ln -s /var/www/e/public_html /var/www/e/linked
# F: the site's public folder with the editor's in it.
cp /tmp/wge-install.php /var/www/f/cms/wge-install.php
printf '<p>the site before</p>\n' > /var/www/f/index.html
# G: one character of the packed files changed (still base64), near the end: inside a packed file,
# where only the SHA-256 of the whole tells at once; and another program's file beside it.
WGE_FROM=/tmp/wge-install.php WGE_TO=/var/www/g/cms/wge-install.php php -r '
$t = (string) file_get_contents(getenv("WGE_FROM"));
$at = strlen($t) - 2000;
$at -= $t[$at] === "\n" ? 1 : 0;
$t[$at] = $t[$at] === "A" ? "B" : "A";
file_put_contents(getenv("WGE_TO"), $t);'
printf '<?php // another program\n' > /var/www/g/cms/old-site.php
# H: CRLF everywhere.
sed 's/$/\r/' /tmp/wge-install.php > /var/www/h/cms/wge-install.php
chown -R www-data:www-data /var/www/e /var/www/f /var/www/g /var/www/h
chown root:root /var/www /var/www/e/ro
chmod 755 /var/www /var/www/e/ro

cat > /etc/apache2/sites-enabled/wge-installer.conf <<'EOF'
Listen 8091
Listen 8092
Listen 8093
Listen 8094
Listen 8095
Listen 8096
Listen 8097
<VirtualHost *:8091>
    DocumentRoot /var/www/e/cms
</VirtualHost>
<VirtualHost *:8092>
    DocumentRoot /var/www/e/public_html
</VirtualHost>
<VirtualHost *:8093>
    DocumentRoot /var/www/f
</VirtualHost>
<VirtualHost *:8094>
    DocumentRoot /var/www/g/cms
</VirtualHost>
<VirtualHost *:8095>
    DocumentRoot /var/www/h/cms
</VirtualHost>
<VirtualHost *:8096>
    DocumentRoot /var/www/h/site
</VirtualHost>
<VirtualHost *:8097>
    DocumentRoot /var/www/e/cms
    <Directory /var/www/e/cms>
        AllowOverride None
    </Directory>
</VirtualHost>
EOF
echo 'ServerName localhost' > /etc/apache2/conf-enabled/wge-test-name.conf
a2enmod rewrite >/dev/null
apache2ctl start
for i in $(seq 1 30); do
  if curl -s -o /dev/null http://localhost:8091/ && curl -s -o /dev/null http://localhost:8097/; then
    break
  fi
  sleep 1
done

status=0
php -d error_reporting=-1 -d display_errors=1 packages/server/test-installer.php || status=1
apache2ctl stop
exit $status
