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
#   J  as Lolipop's (localhost:8098): the folder above the editor's is web/, which may be written but
#      may be a public folder, so WebGenEngine's folder goes inside, where the browser can try it
#   K  the folder above the editor's is root's, written by anyone (sticky), with another's public_html
#      in it (localhost:8089): neither taken, since they are not the installer's owner's
#   M  E's layout again (localhost:8088, its site localhost:8080), for requests that waited for the state file while
#      "start again" or the switch ended it (the test holds the lock to put them in that order)
#   E's editor folder is also served where PHP's errors are shown (localhost:8090), as some servers do
#   N  as K, run alone afterwards with fileowner among disable_functions (localhost:8079): whose a
#      folder is cannot be told, so WebGenEngine's folder goes inside and the checks say so
# Nothing is published outside the container: the ports are its own.
# Usage: sh packages/server/test-installer.sh            in WSL: in php:8.3-apache (--pull never), and the
#            page for an old PHP in php:7.0-cli-alpine when that image is there
#        sh packages/server/test-installer.sh --here     inside a php:*-apache container (CI)
#        sh packages/server/test-installer.sh --old-php < <the installer PHP 8.3 built>
#                                                        inside php:7.0-cli-alpine (CI)
set -eu
cd "$(dirname "$0")/../.."
image=${WGE_APACHE_IMAGE:-php:8.3-apache}
case "${1:-}" in
  --here) ;;
  --old-php)
    # PHP 7.0 reads the installer, and answers only that PHP must be switched (§4). The server
    # diagnosis is written for PHP 7.0 too (its check of MySQL among it): read here as well. Then the
    # one file as PHP 8.3 built it (tools/build-installer.php, diagnose.php's text put in), given on
    # the standard input since this PHP cannot build it: read, and answering that page alone, the
    # template's very bytes, to a request for the check too (nothing of the code shown).
    php -l tools/installer.php >/dev/null
    php -l tools/diagnose.php >/dev/null
    rm -rf /tmp/wge-old-php
    mkdir /tmp/wge-old-php
    cat > /tmp/wge-old-php/wge-install.php
    if ! grep -q "^define('WGE_DIAGNOSE', true);\$" /tmp/wge-old-php/wge-install.php; then
      echo "test-installer.sh --old-php: give the installer a PHP 8.3 built (php tools/build-installer.php) on the standard input" >&2
      exit 1
    fi
    php -l /tmp/wge-old-php/wge-install.php >/tmp/wge-old-php.lint 2>&1 || { cat /tmp/wge-old-php.lint; exit 1; }
    php -S 127.0.0.1:8099 tools/installer.php >/dev/null 2>&1 &
    server=$!
    php -S 127.0.0.1:8098 -t /tmp/wge-old-php >/dev/null 2>&1 &
    built=$!
    sleep 1
    status=0
    php -r '
      $ask = function ($url, $post, $lang = "") {
        $http = array("ignore_errors" => true, "header" => $lang === "" ? "" : "Accept-Language: " . $lang);
        if ($post !== null) {
          $http = array("method" => "POST", "header" => "Content-Type: application/json\r\nX-WGE-Request: 1", "content" => $post) + $http;
        }
        $body = (string) @file_get_contents($url, false, stream_context_create(array("http" => $http)));
        return array($body, implode("\n", isset($http_response_header) ? $http_response_header : array()));
      };
      list($body, $head) = $ask("http://127.0.0.1:8099/wge-install.php", null);
      list($built, $builtHead) = $ask("http://127.0.0.1:8098/wge-install.php", null);
      list($check, $checkHead) = $ask("http://127.0.0.1:8098/wge-install.php", "{\"do\":\"diagnose\"}");
      list($english) = $ask("http://127.0.0.1:8099/wge-install.php", null, "en-US,en;q=0.9,ja;q=0.5");
      list($englishBuilt) = $ask("http://127.0.0.1:8098/wge-install.php", null, "en-US,en;q=0.9,ja;q=0.5");
      $checks = array(
        "in Japanese where nothing says a language, in English where the browser does" => strpos($body, "<html lang=\"ja\">") !== false && strpos($body, "PHP のバージョンを切り替えてください") !== false
          && strpos($english, "<html lang=\"en\">") !== false && strpos($english, "needs PHP 8.3 or later.") !== false && preg_match("/[\x{3040}-\x{30ff}\x{3400}-\x{9fff}]/u", $english) === 0 && $englishBuilt === $english,
        "the template: the page asking for PHP 8.3" => strpos($body, "PHP 8.3") !== false && strpos($body, "WGE_") === false && stripos($head, "Cache-Control: no-store, private") !== false,
        "as built: the same page, nothing of the code" => $built === $body && preg_match("/<\\?php|\\bwg[ei]_|WGE_|__halt_compiler/i", $built) === 0 && strpos($builtHead, " 200 ") !== false && stripos($builtHead, "Cache-Control: no-store, private") !== false,
        "as built: the same page for the check" => $check === $body && strpos($checkHead, " 200 ") !== false,
      );
      $failed = array_keys(array_filter($checks, function ($ok) { return !$ok; }));
      echo "installer (php " . PHP_VERSION . "): " . (count($checks) - count($failed)) . " passed, " . count($failed) . " failed\n";
      foreach ($failed as $what) {
        echo "  FAIL: " . $what . "\n";
      }
      exit($failed === array() ? 0 : 1);' || status=1
    kill "$server" "$built"
    exit $status ;;
  *)
    status=0
    if docker image inspect php:7.0-cli-alpine >/dev/null 2>&1; then
      # The installer built in $image, handed to PHP 7.0 on the standard input.
      docker run --rm --pull never -v "$PWD":/w:ro -w /w "$image" sh -c 'php tools/build-installer.php /tmp/wge-install.php --update-keys=packages/server/fixtures/update-keys-tests.txt >/dev/null && cat /tmp/wge-install.php' \
        | docker run --rm -i --pull never -v "$PWD":/w:ro -w /w php:7.0-cli-alpine sh packages/server/test-installer.sh --old-php || status=1
    fi
    docker run --rm --pull never -v "$PWD":/w:ro -w /w "$image" sh packages/server/test-installer.sh --here || status=1
    exit $status ;;
esac

rm -rf /tmp/wge-install.php /tmp/kit
# A release key of the tests' own (its secret key is thrown away): what is put in place finds no update.
keys=--update-keys=packages/server/fixtures/update-keys-tests.txt
php tools/build-installer.php /tmp/wge-install.php "$keys" >/dev/null
# The kit as build-rental makes it, to compare what the installer put in place with.
php tools/build-rental.php /tmp/kit --home=wge-installer-home "$keys" >/dev/null

# Under /srv/wge, not /var/www: a path with a public folder's name on it is never taken for outside
# the public folders (installer.md §7.2), and "www" would be one.
rm -rf /srv/wge
mkdir -p /srv/wge/e/cms /srv/wge/e/public_html /srv/wge/e/ro /srv/wge/f/cms /srv/wge/g/cms /srv/wge/h/cms /srv/wge/h/site /srv/wge/j/web/cms \
  /srv/wge/k/cms /srv/wge/k/public_html /srv/wge/k/other/public_html /srv/wge/m/cms /srv/wge/m/public_html \
  /srv/wge/n/cms /srv/wge/n/public_html
# E: what a server puts in a new public folder by itself (a default page, a line of its own in
# .htaccess); a link to the site's folder, and a folder PHP may not write to.
cp /tmp/wge-install.php /srv/wge/e/cms/wge-install.php
printf '<p>the server default page</p>\n' > /srv/wge/e/cms/index.html
printf '# a line the server put here\n' > /srv/wge/e/cms/.htaccess
printf '<p>the site before</p>\n' > /srv/wge/e/public_html/index.html
ln -s /srv/wge/e/public_html /srv/wge/e/linked
# F: the site's public folder with the editor's in it.
cp /tmp/wge-install.php /srv/wge/f/cms/wge-install.php
printf '<p>the site before</p>\n' > /srv/wge/f/index.html
# G: one character of the packed files changed (still base64), near the end: inside a packed file,
# where only the SHA-256 of the whole tells at once; and another program's file beside it.
WGE_FROM=/tmp/wge-install.php WGE_TO=/srv/wge/g/cms/wge-install.php php -r '
$t = (string) file_get_contents(getenv("WGE_FROM"));
$at = strlen($t) - 2000;
$at -= $t[$at] === "\n" ? 1 : 0;
$t[$at] = $t[$at] === "A" ? "B" : "A";
file_put_contents(getenv("WGE_TO"), $t);'
printf '<?php // another program\n' > /srv/wge/g/cms/old-site.php
# H: CRLF everywhere.
sed 's/$/\r/' /tmp/wge-install.php > /srv/wge/h/cms/wge-install.php
# J: as Lolipop's: the folder above the editor's is named web/ and may be written (the first domain's
# public folder), the one above that may not.
cp /tmp/wge-install.php /srv/wge/j/web/cms/wge-install.php
# K: the installer's own folders in a folder of root's that anyone may write, beside another's.
cp /tmp/wge-install.php /srv/wge/k/cms/wge-install.php
# M: as E.
cp /tmp/wge-install.php /srv/wge/m/cms/wge-install.php
# N: as K (the folder above is root's, anyone may write it), for the part run with fileowner disabled.
cp /tmp/wge-install.php /srv/wge/n/cms/wge-install.php
chown -R www-data:www-data /srv/wge/e /srv/wge/f /srv/wge/g /srv/wge/h /srv/wge/j/web /srv/wge/k/cms /srv/wge/k/public_html /srv/wge/m /srv/wge/n/cms /srv/wge/n/public_html
chown root:root /srv/wge /srv/wge/e/ro /srv/wge/j /srv/wge/k /srv/wge/k/other /srv/wge/k/other/public_html
chmod 755 /srv/wge /srv/wge/e/ro /srv/wge/j /srv/wge/k/other
chmod 1777 /srv/wge/k /srv/wge/n
chmod 777 /srv/wge/k/other/public_html

cat > /etc/apache2/sites-enabled/wge-installer.conf <<'EOF'
Listen 8091
Listen 8092
Listen 8093
Listen 8094
Listen 8095
Listen 8096
Listen 8097
Listen 8098
Listen 8080
Listen 8079
Listen 8088
Listen 8089
Listen 8090
# As Debian's /var/www: .htaccess read, folders listed (the installer assumes a listing may be seen).
<Directory /srv/wge>
    Options Indexes FollowSymLinks
    AllowOverride All
    Require all granted
</Directory>
<VirtualHost *:8088>
    DocumentRoot /srv/wge/m/cms
</VirtualHost>
<VirtualHost *:8079>
    DocumentRoot /srv/wge/n/cms
</VirtualHost>
<VirtualHost *:8080>
    DocumentRoot /srv/wge/m/public_html
</VirtualHost>
<VirtualHost *:8089>
    DocumentRoot /srv/wge/k/cms
</VirtualHost>
<VirtualHost *:8090>
    DocumentRoot /srv/wge/e/cms
    php_admin_flag display_errors on
</VirtualHost>
<VirtualHost *:8098>
    DocumentRoot /srv/wge/j/web/cms
</VirtualHost>
<VirtualHost *:8091>
    DocumentRoot /srv/wge/e/cms
</VirtualHost>
<VirtualHost *:8092>
    DocumentRoot /srv/wge/e/public_html
</VirtualHost>
<VirtualHost *:8093>
    DocumentRoot /srv/wge/f
</VirtualHost>
<VirtualHost *:8094>
    DocumentRoot /srv/wge/g/cms
</VirtualHost>
<VirtualHost *:8095>
    DocumentRoot /srv/wge/h/cms
</VirtualHost>
<VirtualHost *:8096>
    DocumentRoot /srv/wge/h/site
</VirtualHost>
<VirtualHost *:8097>
    DocumentRoot /srv/wge/e/cms
    <Directory /srv/wge/e/cms>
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

# N alone, once more, with fileowner among disable_functions (as a rental server may have it).
printf 'disable_functions = fileowner\n' > /usr/local/etc/php/conf.d/wge-test-no-fileowner.ini
apache2ctl restart
for i in $(seq 1 30); do
  if curl -s -o /dev/null http://localhost:8079/; then
    break
  fi
  sleep 1
done
php -d error_reporting=-1 -d display_errors=1 packages/server/test-installer.php --no-fileowner || status=1
rm -f /usr/local/etc/php/conf.d/wge-test-no-fileowner.ini
apache2ctl stop
exit $status
