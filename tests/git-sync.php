<?php
require __DIR__ . '/../core/GitSync.php';
require __DIR__ . '/../core/GitStorage.php';
require __DIR__ . '/../core/Cache.php';

function check(bool $ok): void {
    if (!$ok) throw new RuntimeException('Test failed');
}

$dir = sys_get_temp_dir() . '/runewiki-' . bin2hex(random_bytes(6));
mkdir($dir);
try {
    foreach (['a', 'b'] as $name) {
        mkdir("$dir/$name/content", 0700, true);
        mkdir("$dir/$name/images", 0700, true);
        $$name = new GitSync("$dir/$name", 'images', ['png']);
    }
    $remote = "$dir/remote.git";
    $p = proc_open(['git', 'init', '--bare', '-q', $remote], [], $pipes);
    check(proc_close($p) === 0);
    $sync = fn($worker) => $worker->sync($remote, 'main');
    file_put_contents("$dir/a/content/start.md", 'one');
    file_put_contents("$dir/a/images/a.png", "a\0b");
    mkdir("$dir/a/content/test");
    file_put_contents("$dir/a/content/test/å ä.md", '');
    file_put_contents("$dir/a/images/private.txt", 'private');
    $id = $sync($a);
    check($id !== '' && $sync($a) === $id && $sync($b) === $id);
    check(file_get_contents("$dir/b/content/test/å ä.md") === '');
    check(file_get_contents("$dir/b/images/a.png") === "a\0b" && !file_exists("$dir/b/images/private.txt"));
    unlink("$dir/b/images/a.png");
    file_put_contents("$dir/a/content/start.md", 'two');
    $sync($a);
    $sync($b);
    $sync($a);
    check(!file_exists("$dir/a/images/a.png") && file_get_contents("$dir/b/content/start.md") === 'two');
    file_put_contents("$dir/a/content/start.md", 'three');
    file_put_contents("$dir/b/content/start.md", 'four');
    $sync($a);
    try {
        $sync($b);
        check(false);
    } catch (RuntimeException $e) {
        check(str_contains($e->getMessage(), 'Konflikt'));
    }
    check(file_get_contents("$dir/b/content/start.md") === 'four');
    echo "OK\n";
} finally {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $item) {
        if ($item->isDir()) rmdir($item);
        else { chmod($item, 0600); unlink($item); }
    }
    rmdir($dir);
}
