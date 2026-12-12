<?php
// Makes the smallest plugin to start from (docs/design/nocode-plugins.md §4.2): a folder <id>/ with
// plugin.json and one part's definition (共通パーツ) with one slot, two files of about 15 lines.
// Change the part (the same source as a page, with slot="…" on what each page may change), seeing it on a
// site of this machine as it is saved (php tools/plugin-dev.php <folder>; §4.8), check the folder as the
// server reads it (php tools/check-plugin.php <folder>; §4.8), then either put the folder
// in the data folder's plugins/ (the server's operator), or zip the folder and add it from the screen:
// プラグイン → プラグインをインポート (admins; a plugin without scripts only).
//
//   php tools/new-plugin.php <id> [<folder to make it in>]   (default: the current folder)
//
// <id> is the plugin's: lower-case letters, digits and "-", starting with a letter, 32 at most.

declare(strict_types=1);

require __DIR__ . '/../packages/server/Site.php';
require __DIR__ . '/../packages/server/Plugins.php';

use WebGenEngine\Server\Plugins;

$args = array_slice($argv, 1);
if (count($args) < 1 || count($args) > 2 || preg_match('/^' . Plugins::ID . '$/D', $args[0]) !== 1 || isset(Plugins::BUNDLED[$args[0]])) {
    fwrite(STDERR, "usage: php tools/new-plugin.php <id> [<folder>]   (id: lower-case letters, digits and \"-\", starting with a letter, 32 at most; not one of WebGenEngine's own)\n");
    exit(1);
}
[$id, $in] = [$args[0], $args[1] ?? getcwd()];
$folder = rtrim((string) $in, '/\\') . '/' . $id;
if (file_exists($folder)) {
    fwrite(STDERR, "new-plugin: {$folder} is there already; nothing was written\n");
    exit(1);
}
if (!@mkdir($folder, 0775, true)) {
    fwrite(STDERR, "new-plugin: cannot make {$folder}\n");
    exit(1);
}
foreach (Plugins::starter($id) as $name => $bytes) {
    file_put_contents($folder . '/' . $name, $bytes);
    fwrite(STDOUT, "new-plugin: wrote {$folder}/{$name}\n");
}
fwrite(STDOUT, "new-plugin: change the part, seeing it as you save it (php tools/plugin-dev.php {$folder}, then open http://127.0.0.1:8790/), check it (php tools/check-plugin.php {$folder}), then put {$id}/ in the data folder's plugins/, or zip the folder and add it on the screen (プラグイン → プラグインをインポート)\n");
