#!/bin/sh
# Puts the files for a rental server (tools/build-rental.php) under Apache, laid out as servers
# would have them, and fetches what must and must not be served (docs/design/standalone.md §8.6):
#   A  the editor on an origin of its own (localhost:8081), the site on another (localhost:8082),
#      the WebGenEngine folder outside both public folders; the site has a PHP form of its own
#   B  one origin (localhost:8083): the site at its root, the editor in /cms/, the WebGenEngine
#      folder inside the editor's public folder (servers where nothing can be put outside it)
#   C  the editor's origin (localhost:8085) has its public folder inside the site's (localhost:8084),
#      as servers make a subdomain's, and the WebGenEngine folder beside it, so inside the site's
#   D  the editor (localhost:8086) with the WebGenEngine folder inside its public folder, the site on
#      another origin (localhost:8087); settings.php says only where things are (editorUrl, siteUrl,
#      siteDir): the kind of site, its name, theme and types are chosen on the screen (site-settings.md)
#   E  an edition's folder served as a host of its own (localhost:8101), the site's top on another
#      (localhost:8102), their .htaccess as WebGenEngine writes them (standalone-editions.md §0.7)
# mod_rewrite and mod_headers on first. Then with mod_headers off: everything is served as before,
# without Apache's nosniff (never a 500). Then with mod_rewrite off too: the editor stops, and
# nothing of WebGenEngine is given out.
# Usage: sh packages/server/test-apache.sh          in WSL: runs it in php:8.3-apache (--pull never)
#        sh packages/server/test-apache.sh --here   inside a php:*-apache container (CI)
#        sh packages/server/test-apache.sh --serve  lays it out and leaves Apache running in the
#            foreground, on 127.0.0.1:8081-8087 and 8101-8102 only, to try in a browser (container
#            wge-rental-dev; the passphrases are in the data folders, first-admin.txt)
set -eu
cd "$(dirname "$0")/../.."
image=${WGE_APACHE_IMAGE:-php:8.3-apache}
case "${1:-}" in
  --here | --serve-here) ;;
  --serve)
    docker rm -f wge-rental-dev >/dev/null 2>&1 || true
    exec docker run --rm --pull never --name wge-rental-dev -p 127.0.0.1:8081-8087:8081-8087 -p 127.0.0.1:8101-8102:8101-8102 -v "$PWD":/w:ro -w /w "$image" sh packages/server/test-apache.sh --serve-here ;;
  *) exec docker run --rm --pull never -v "$PWD":/w:ro -w /w "$image" sh packages/server/test-apache.sh --here ;;
esac

# A release key of the tests' own (its secret key is thrown away): these kits find no update.
keys=--update-keys=packages/server/fixtures/update-keys-tests.txt
php tools/build-rental.php /tmp/build-a "$keys" >/dev/null
php tools/build-rental.php /tmp/build-b --inside "$keys" >/dev/null
php tools/build-rental.php /tmp/build-c "$keys" >/dev/null
php tools/build-rental.php /tmp/build-d --inside "$keys" >/dev/null
rm -rf /var/www/a /var/www/b /var/www/c /var/www/d
mkdir -p /var/www/a/site /var/www/b /var/www/c /var/www/d/site

# A: <public folder of the editor>/ and <WebGenEngine folder>/ side by side, the site's folder apart.
mv /tmp/build-a/public /var/www/a/cms
home_a=$(basename /tmp/build-a/wge-*)
mv "/tmp/build-a/$home_a" "/var/www/a/$home_a"
# B: the editor's public folder is /cms in the site's, with the WebGenEngine folder in it.
mv /tmp/build-b/public /var/www/b/cms
home_b=$(basename /var/www/b/cms/wge-*)
# C: as A's files, but the editor's public folder is cms/ in the site's, so "one up" is the site's.
mv /tmp/build-c/public /var/www/c/cms
home_c=$(basename /tmp/build-c/wge-*)
mv "/tmp/build-c/$home_c" "/var/www/c/$home_c"
# D: the editor's public folder with the WebGenEngine folder in it, the site's folder apart.
mv /tmp/build-d/public /var/www/d/cms
home_d=$(basename /var/www/d/cms/wge-*)

settings() {
  # $1 folder, $2 editorUrl, $3 siteUrl, $4 siteDir
  cat > "$1/settings.php" <<EOF
<?php
return [
    'editorUrl' => '$2',
    'siteUrl' => '$3',
    'siteDir' => '$4',
    'siteName' => '合成の祭',
    'blogTitle' => '',
    'sameOriginScripts' => false,
    'mailFrom' => 'noreply@example.com',
    'autoUpdate' => 'off',
];
EOF
}
settings "/var/www/a/$home_a" http://localhost:8081/ http://localhost:8082/ /var/www/a/site
settings "/var/www/b/cms/$home_b" http://localhost:8083/cms/ http://localhost:8083/ /var/www/b
settings "/var/www/c/$home_c" http://localhost:8085/ http://localhost:8084/ /var/www/c
# D's: where things are, and autoUpdate off so the test's cron never fetches from GitHub.
WGE_D_SETTINGS="/var/www/d/cms/$home_d/settings.php" php -r '
$f = getenv("WGE_D_SETTINGS");
$t = (string) file_get_contents($f);
foreach (["editorUrl" => "http://localhost:8086/", "siteUrl" => "http://localhost:8087/", "siteDir" => "/var/www/d/site"] as $k => $v) {
    $t = str_replace("\x27" . $k . "\x27 => \x27\x27,", "\x27" . $k . "\x27 => \x27" . $v . "\x27,", $t);
}
$t = str_replace("\x27autoUpdate\x27 => \x27patch\x27,", "\x27autoUpdate\x27 => \x27off\x27,", $t);
file_put_contents($f, $t);'

# The operator's passphrases, made here and never kept (B's as Notepad writes: a BOM and CRLF);
# a copy of a plugin that comes with WebGenEngine (the same bytes), and in B another's plugin with a
# script (plugins.md §9).
pass_a=$(php -r 'echo bin2hex(random_bytes(16));')
pass_b=$(php -r 'echo bin2hex(random_bytes(16));')
pass_c=$(php -r 'echo bin2hex(random_bytes(16));')
pass_d=$(php -r 'echo bin2hex(random_bytes(16));')
printf '%s\n' "$pass_a" > "/var/www/a/$home_a/data/first-admin.txt"
printf '\357\273\277%s\r\n' "$pass_b" > "/var/www/b/cms/$home_b/data/first-admin.txt"
printf '%s\n' "$pass_c" > "/var/www/c/$home_c/data/first-admin.txt"
printf '%s\n' "$pass_d" > "/var/www/d/cms/$home_d/data/first-admin.txt"
for home in "/var/www/a/$home_a" "/var/www/b/cms/$home_b" "/var/www/c/$home_c"; do
  mkdir -p "$home/data/plugins"
  cp -r "$home/packages/plugins/collection-filter" "$home/data/plugins/"
done
mkdir -p "/var/www/b/cms/$home_b/data/plugins/ticker"
printf '{"version": 1, "id": "ticker", "name": "合成の流れる文字", "permissions": ["viewer-script"], "scripts": [{"file": "ticker.js", "on": "nav"}]}\n' > "/var/www/b/cms/$home_b/data/plugins/ticker/plugin.json"
printf '// synthetic: another plugin of the operator'"'"'s\n' > "/var/www/b/cms/$home_b/data/plugins/ticker/ticker.js"

# Files that print a mark when run: none of them may run, in the editor's folder, nor in the
# WebGenEngine folder (an index.php there is granted by the editor's .htaccess unless its own
# refuses). Those in B's site come after its first admin (test-apache.php): scripts put there later.
for f in /var/www/b/cms/evil.php /var/www/b/cms/evil.PHP \
  "/var/www/b/cms/$home_b/index.php" "/var/www/b/cms/$home_b/data/plugins/index.php" "/var/www/c/$home_c/index.php"; do
  printf '<?php echo "RAN-" . "SCRIPT";\n' > "$f"
done
# A's site has a script of its own (a form): it keeps running until the operator says otherwise.
printf '<?php echo "FORM-" . "RAN";\n' > /var/www/a/site/contact.php
# E: an edition's folder served as a host of its own (standalone-editions.md §0.7): localhost:8101 is the
# folder 2027 of E's site, localhost:8102 the site's top; their blocks as WebGenEngine writes them.
# (Not 8080 nor 8088-8098: test-installer.sh, run next in the same container, listens there.)
rm -rf /var/www/e
mkdir -p /var/www/e/site/2027
printf '<!doctype html><title>2027</title>\n' > /var/www/e/site/2027/index.html
printf '<?php echo "RAN-" . "SCRIPT";\n' > /var/www/e/site/2027/evil.php
php -r 'require "packages/server/Htaccess.php"; file_put_contents("/var/www/e/site/.htaccess", WebGenEngine\Server\Htaccess::site()); file_put_contents("/var/www/e/site/2027/.htaccess", WebGenEngine\Server\Htaccess::site(null, [["/old/", "/new/"], ["/old.php", "/new/"]]));'
chown -R www-data:www-data /var/www/a /var/www/b /var/www/c /var/www/d /var/www/e

printf '<?php // before every script\n' > /tmp/wge-prepended.php
cat > /etc/apache2/sites-enabled/wge-test.conf <<'EOF'
Listen 8081
Listen 8082
Listen 8083
Listen 8084
Listen 8085
Listen 8086
Listen 8087
Listen 8101
Listen 8102
<VirtualHost *:8081>
    DocumentRoot /var/www/a/cms
</VirtualHost>
<VirtualHost *:8082>
    DocumentRoot /var/www/a/site
</VirtualHost>
<VirtualHost *:8083>
    DocumentRoot /var/www/b
</VirtualHost>
<VirtualHost *:8084>
    DocumentRoot /var/www/c
</VirtualHost>
<VirtualHost *:8085>
    DocumentRoot /var/www/c/cms
</VirtualHost>
<VirtualHost *:8086>
    DocumentRoot /var/www/d/cms
    # A file PHP runs before every script, as some servers have it: index.php is not the first file then.
    php_admin_value auto_prepend_file /tmp/wge-prepended.php
    # Brotli for the browsers that ask for it, as some servers have it: the answers ended before the
    # notices are sent must not be compressed on the way (docs/design/mail.md §22.3).
    <IfModule mod_brotli.c>
        AddOutputFilterByType BROTLI_COMPRESS application/json text/html
    </IfModule>
</VirtualHost>
<VirtualHost *:8087>
    DocumentRoot /var/www/d/site
</VirtualHost>
<VirtualHost *:8101>
    DocumentRoot /var/www/e/site/2027
</VirtualHost>
<VirtualHost *:8102>
    DocumentRoot /var/www/e/site
</VirtualHost>
EOF
echo 'ServerName localhost' > /etc/apache2/conf-enabled/wge-test-name.conf
# E-mail never leaves: mail() hands each message to catch-mail.php, which keeps it in /tmp/wge-mail
# (docs/design/mail.md §6).
mkdir -p /tmp/wge-mail
chown www-data:www-data /tmp/wge-mail
printf 'sendmail_path = "%s %s/packages/server/catch-mail.php /tmp/wge-mail"\n' "$(command -v php)" "$PWD" > /usr/local/etc/php/conf.d/wge-test-mail.ini
# SMTP goes to a fake server test-apache.php starts (fixtures/fake-smtp.php), its certificate made here
# and trusted through PHP's own openssl.cafile only (docs/design/mail.md §16).
php packages/server/fixtures/fake-smtp.php --certificates /tmp/wge-smtp
chmod -R a+rX /tmp/wge-smtp
printf 'openssl.cafile = "/tmp/wge-smtp/ca.pem"\n' > /usr/local/etc/php/conf.d/wge-test-smtp.ini
# mod_headers is not on in php:*-apache: the site's block says nosniff only where it is (standalone.md §8.2).
# mod_brotli, for D's editor (above).
a2enmod rewrite headers brotli >/dev/null
if [ "$1" = "--serve-here" ]; then
  exec apache2ctl -D FOREGROUND
fi
# OPcache (on in php:*-apache) looks at a PHP file again every 2 seconds (opcache.revalidate_freq):
# for the tests, at every request, so a settings.php changed or a file taken away is seen at once.
# Not for --serve-here (above), which stays as servers have it; taken away at the end, before the
# installer's test (test-installer.sh), which runs next in the same container in CI.
printf 'opcache.revalidate_freq = 0\n' > /usr/local/etc/php/conf.d/wge-test-opcache.ini

# Until every port answers (a CI container may be slow to start).
ready() {
  for i in $(seq 1 30); do
    if curl -s -o /dev/null http://localhost:8081/ && curl -s -o /dev/null http://localhost:8085/ && curl -s -o /dev/null http://localhost:8087/; then
      return 0
    fi
    sleep 1
  done
  echo 'apache did not answer' >&2
  return 1
}
apache2ctl start
ready

status=0
WGE_HOME_A="$home_a" WGE_HOME_B="$home_b" WGE_HOME_C="$home_c" WGE_HOME_D="$home_d" WGE_PASS_A="$pass_a" WGE_PASS_B="$pass_b" WGE_PASS_C="$pass_c" WGE_PASS_D="$pass_d" \
  php -d error_reporting=-1 -d display_errors=1 packages/server/test-apache.php || status=1

a2dismod headers >/dev/null
apache2ctl graceful
sleep 2
ready
WGE_HOME_A="$home_a" WGE_HOME_B="$home_b" WGE_HOME_C="$home_c" WGE_HOME_D="$home_d" \
  php -d error_reporting=-1 -d display_errors=1 packages/server/test-apache.php --no-headers || status=1

a2dismod rewrite >/dev/null
apache2ctl graceful
sleep 2
ready
WGE_HOME_A="$home_a" WGE_HOME_B="$home_b" WGE_HOME_C="$home_c" WGE_HOME_D="$home_d" \
  php -d error_reporting=-1 -d display_errors=1 packages/server/test-apache.php --no-rewrite || status=1

apache2ctl stop
rm -f /usr/local/etc/php/conf.d/wge-test-opcache.ini
exit $status
