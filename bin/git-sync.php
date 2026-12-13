<?php
if (PHP_SAPI !== 'cli') exit;
$root = dirname(__DIR__);
require "$root/core/GitStorage.php";
require "$root/core/GitSync.php";
require "$root/core/Cache.php";
try {
    echo (new GitStorage($root))->run(), PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . PHP_EOL);
    exit(1);
}
