<?php
declare(strict_types=1);

final class GitSync
{
    private string $repo;
    private array $prefixes;

    public function __construct(private string $root, string $media, private array $extensions)
    {
        if (!preg_match('~^[\w-]+(?:/[\w-]+)*$~D', $media) || preg_match('~^(content|config|data|core|admin|bin|plugins|templates)(/|$)~', $media)) {
            throw new RuntimeException('Ogiltig mediamapp.');
        }
        $this->prefixes = ['content/', "$media/"];
    }

    // File descriptors avoid pipe deadlocks on Windows and with large binary blobs.
    private function git(array $args, string $input = '', bool $building = false, bool $stream = false): mixed
    {
        $in = tmpfile();
        $out = tmpfile();
        $err = tmpfile();
        if (fwrite($in, $input) !== strlen($input)) throw new RuntimeException('Fel vid skrivning till temporär fil.');
        rewind($in);
        $env = [];
        $env['GIT_TERMINAL_PROMPT'] = '0';
        $env['GCM_INTERACTIVE'] = 'never';
        $cmd = ['git', ...$args];
        if ($args[0] === 'ls-remote') {
            $cmd = ['git', '-c', 'http.lowSpeedLimit=1', '-c', 'http.lowSpeedTime=20', ...$args];
        } elseif ($args[0] !== 'init') {
            $env['GIT_INDEX_FILE'] = $this->repo . ($building ? '/publish' : '/snapshot');
            $cmd = ['git', '--git-dir=data/git/' . basename($this->repo), '--work-tree=' . $this->root,
                '-c', 'core.autocrlf=false', '-c', 'user.name=RuneWiki', '-c', 'user.email=wiki@localhost', ...$args];
        }
        $previous = [];
        try {
            foreach ($env as $key => $value) {
                $previous[$key] = getenv($key);
                putenv("$key=$value");
            }
            $proc = proc_open($cmd, [$in, $out, $err], $pipes, $this->root, null, ['bypass_shell' => true]);
        } finally {
            foreach ($previous as $key => $value) putenv($value === false ? $key : "$key=$value");
        }
        if (!$proc || proc_close($proc) !== 0) {
            // Never expose raw Git output, which may contain credentials.
            rewind($err);
            $detail = fread($err, 8192);
            $hint = match (true) {
                (bool) preg_match('/authentication failed|permission denied|could not read username/i', $detail) => 'Kontrollera Git-nyckel eller inloggning för kontot som kör jobbet.',
                (bool) preg_match('/could not resolve|timed out|failed to connect/i', $detail) => 'Kontrollera servernamn och nätverksanslutning.',
                str_contains($detail, 'Host key verification failed') => 'Kontrollera SSH-serverns värdnyckel.',
                $args[0] === 'push' => 'Kontrollera skrivrätt och grenskydd. Kör igen om grenen nyligen ändrats.',
                default => 'Kontrollera adress, åtkomst, gren och diskutrymme.',
            };
            throw new RuntimeException("Git $args[0] misslyckades. $hint");
        }
        rewind($out);
        return $stream ? $out : stream_get_contents($out);
    }

    private function managed(string $path): bool
    {
        return str_starts_with($path, 'content/') ? str_ends_with($path, '.md')
            : str_starts_with($path, $this->prefixes[1]) && in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), $this->extensions, true);
    }

    private function checkPath(string $path): void
    {
        $full = $this->root;
        foreach (explode('/', $path) as $part) {
            $full .= '/' . $part;
            if ($part === '' || $part[0] === '.' || preg_match('~[\x00-\x1f:*?"<>|\\\\]|[. ]$~', $part)
                || is_link($full) || ($full !== "$this->root/$path" && is_file($full))) {
                throw new RuntimeException("Otillåten filsökväg: $path");
            }
        }
    }

    private function files(string $listing): array
    {
        $files = [];
        foreach (explode("\0", $listing) as $line) {
            if ($line === '') continue;
            [$meta, $path] = explode("\t", $line, 2);
            if (!$this->managed($path)) continue;
            if (!preg_match('/^100(?:644|755) (?:blob )?([0-9a-f]{40})(?: 0)?$/D', $meta, $match)) {
                throw new RuntimeException("Ogiltig filtyp: $path");
            }
            $this->checkPath($path);
            $files[$path] = $match[1];
        }
        return $files;
    }

    private function snapshot(): array
    {
        $paths = [];
        foreach ($this->prefixes as $prefix) {
            $folder = $this->root . '/' . rtrim($prefix, '/');
            if (!is_dir($folder) || is_link($folder)) throw new RuntimeException("Mappen $prefix saknas eller är en länk.");
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                $path = $prefix . str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($folder) + 1));
                if (!$this->managed($path)) continue;
                $this->checkPath($path);
                $paths[$path] = true;
            }
        }
        // Include previously indexed paths so deletions are recorded. Git reuses unchanged blobs.
        foreach (explode("\0", $this->git(['ls-files', '-z'])) as $path) {
            if ($path !== '') {
                $this->checkPath($path);
                $paths[$path] = true;
            }
        }
        if ($paths) $this->git(['update-index', '--add', '--remove', '-z', '--stdin'], implode("\0", array_keys($paths)) . "\0");
        return $this->files($this->git(['ls-files', '-s', '-z']));
    }

    private function apply(string $path, ?string $hash, $blobs): void
    {
        $target = "$this->root/$path";
        if (!$hash) {
            if (!unlink($target)) throw new RuntimeException("Kunde inte ta bort $path");
            return;
        }
        $folder = dirname($target);
        if (!is_dir($folder) && !mkdir($folder, 0775, true)) throw new RuntimeException("Kunde inte skapa $folder");
        $tmp = $target . '.' . bin2hex(random_bytes(6)) . '.tmp';
        try {
            if (!preg_match("/^$hash blob ([0-9]+)$/", (string) fgets($blobs), $m)) {
                throw new RuntimeException("Felaktig Git-data för $path");
            }
            $size = (int) $m[1];
            $file = fopen($tmp, 'xb');
            if (!$file || stream_copy_to_stream($blobs, $file, $size) !== $size || !fclose($file)
                || fgetc($blobs) !== "\n" || !rename($tmp, $target)) {
                throw new RuntimeException("Kunde inte spara $path");
            }
        } finally {
            if (is_file($tmp)) unlink($tmp);
        }
    }

    public function remoteHead(string $url, string $branch): string
    {
        $ref = "refs/heads/$branch";
        $output = $this->git(['ls-remote', '--heads', $url, $ref]);
        foreach (explode("\n", trim($output)) as $line) {
            if (str_ends_with($line, "\t$ref")) return explode("\t", $line, 2)[0];
        }
        return '';
    }

    public function sync(string $url, string $branch): string
    {
        $this->repo = $this->root . '/data/git/' . hash('sha256', "$url\0$branch\0" . $this->prefixes[1]);
        if (!is_dir($this->repo) && !mkdir($this->repo, 0700, true)) throw new RuntimeException('Kunde inte skapa Git-mappen.');
        if (!is_file("$this->repo/HEAD")) $this->git(['init', '--bare', $this->repo]);
        $ref = "refs/heads/$branch";
        $base = trim($this->git(['for-each-ref', '--format=%(objectname)', 'refs/wiki/base']));
        $head = $this->remoteHead($url, $branch);
        if (!$head && $base) throw new RuntimeException('Fjärrgrenen saknas. Återställ den före synk.');
        if ($head && $head !== $base) {
            $this->git(['fetch', '--no-tags', $url, "+$ref:refs/wiki/incoming"]);
            $head = trim($this->git(['rev-parse', 'refs/wiki/incoming']));
            if ($base) $this->git(['merge-base', '--is-ancestor', $base, $head]);
        }
        $before = $base ? $this->files($this->git(['ls-tree', '-rz', $base])) : [];
        $remote = $head === $base ? $before : $this->files($this->git(['ls-tree', '-rz', $head]));
        $lock = fopen("$this->root/data/git/files.lock", 'c');
        if (!$lock || !flock($lock, LOCK_EX)) throw new RuntimeException('Kunde inte låsa wikifilerna.');
        try {
            clearstatcache();
            $local = $this->snapshot();
            $incoming = $names = [];
            $changes = '';
            foreach ($local + $remote + $before as $path => $_) {
                $key = strtolower($path);
                if (isset($names[$key])) throw new RuntimeException("Filnamn skiljer bara i versaler: $path");
                $names[$key] = true;
                $a = $before[$path] ?? null;
                $b = $local[$path] ?? null;
                $c = $remote[$path] ?? null;
                if ($b === $c) continue;
                if ($a === $b) $incoming[$path] = $c;
                elseif ($a === $c) $changes .= ($b ? "100644 $b" : '0 ' . str_repeat('0', 40)) . "\t$path\0";
                else throw new RuntimeException("Konflikt i $path. Sammanfoga filerna och gör båda versionerna identiska.");
            }
            if ($incoming) {
                try {
                    $hashes = array_filter($incoming);
                    $blobs = $hashes ? $this->git(['cat-file', '--batch'], implode("\n", $hashes) . "\n", stream: true) : null;
                    foreach ($incoming as $path => $hash) $this->apply($path, $hash, $blobs);
                } finally {
                    (new Cache("$this->root/data/cache"))->clear();
                }
            }
        } finally {
            fclose($lock);
        }
        if ($head && $head !== $base) $this->git(['update-ref', 'refs/wiki/base', $head]);
        if (!$changes) return $head;
        // Start from the fetched tree to preserve README and other unmanaged remote files.
        $this->git(['read-tree', $head ?: '--empty'], '', true);
        $this->git(['update-index', '-z', '--index-info'], $changes, true);
        $tree = trim($this->git(['write-tree'], '', true));
        $commit = trim($this->git(['commit-tree', $tree, ...($head ? ['-p', $head] : []), '-m', 'RuneWiki sync']));
        $this->git(['push', $url, "$commit:$ref"]);
        $this->git(['update-ref', 'refs/wiki/base', $commit]);
        return $commit;
    }
}
