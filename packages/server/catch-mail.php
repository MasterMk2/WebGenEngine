<?php
// For the tests and the development server only: never on a server (tools/build-rental.php leaves
// it out). With PHP's sendmail_path pointed here, each message mail() hands over is kept as a file
// instead of being sent (docs/design/mail.md §6):
//   php -d sendmail_path="php packages/server/catch-mail.php <folder>" ...
// A message is <folder>/<time>-<random>.eml, as mail() wrote it, and the arguments PHP added to the
// command (such as -f<address>) are beside it in .args, as JSON.

declare(strict_types=1);

if (PHP_SAPI !== 'cli' || !isset($argv[1]) || $argv[1] === '') {
    fwrite(STDERR, "usage: php catch-mail.php <folder>   (as PHP's sendmail_path)\n");
    exit(64);
}
$dir = $argv[1];
if (!is_dir($dir) && !@mkdir($dir, 0777, true) && !is_dir($dir)) {
    exit(73);
}
$name = $dir . '/' . sprintf('%.6f', microtime(true)) . '-' . bin2hex(random_bytes(4));
$message = (string) stream_get_contents(STDIN);
file_put_contents($name . '.args', json_encode(array_slice($argv, 2), JSON_UNESCAPED_SLASHES));
// Whole or not at all: a reader never sees half a message.
file_put_contents($name . '.tmp', $message);
rename($name . '.tmp', $name . '.eml');
exit(0);
