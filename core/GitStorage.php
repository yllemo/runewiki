<?php
declare(strict_types=1);

/** Admin actions and the CLI worker share settings, locks and sync status. */
final class GitStorage
{
    private string $dir;

    public function __construct(private string $root)
    {
        $this->dir = $root . '/data/git';
    }

    public function read(string $name = 'settings'): array
    {
        $path = "$this->dir/$name.json";
        return is_file($path) ? json_decode(file_get_contents($path), true, 16, JSON_THROW_ON_ERROR) : [];
    }

    private function write(string $name, array $value): void
    {
        $path = "$this->dir/$name.json";
        if (file_put_contents("$path.tmp", json_encode($value, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)) === false
            || !rename("$path.tmp", $path)) throw new RuntimeException('Kunde inte spara Git-status.');
    }

    private function lock()
    {
        if (!is_dir($this->dir) && !mkdir($this->dir, 0700, true)) throw new RuntimeException('Kontrollera skrivrättigheter till data/git.');
        $handle = fopen("$this->dir/worker.lock", 'c');
        if (!$handle || !flock($handle, LOCK_EX | LOCK_NB)) throw new RuntimeException('Git-synk pågår. Försök igen senare.');
        return $handle;
    }

    public function configure(bool $enabled, string $url, string $branch): void
    {
        $lock = $this->lock();
        if ($enabled) $this->validate($url, $branch);
        $settings = $enabled ? compact('url', 'branch') : [];
        if ($settings !== $this->read()) {
            $this->write('status', []);
            $this->write('settings', $settings);
        }
    }

    private function validate(string $url, string $branch): void
    {
        $config = require "$this->root/config/config.php";
        $hosts = ['github.com', 'gitlab.com', $config['gitlab_host'] ?? null];
        if (!preg_match('~\A(?:https://|git@)([a-z0-9][a-z0-9.-]*)([:/])(?:[a-zA-Z0-9_-][a-zA-Z0-9_.-]*/)+[a-zA-Z0-9_-][a-zA-Z0-9_.-]*\.git\z~', $url, $m)
            || !in_array($m[1], $hosts, true)
            || $m[2] !== (str_starts_with($url, 'git@') ? ':' : '/')
            || str_contains($url, '..')) throw new RuntimeException('Ange en SSH- eller HTTPS-adress till GitHub.com eller en tillåten GitLab-server som slutar på .git.');
        if (!preg_match('~\A[a-zA-Z0-9_][a-zA-Z0-9_./-]*\z~', $branch)
            || preg_match('~\.\.|//|/\.|[./]$|\.lock(/|$)|^HEAD$~', $branch)) throw new RuntimeException('Ogiltigt grennamn.');
    }

    // Shared for editing requests, exclusive only during local reconciliation.
    public static function writer(string $root): void
    {
        static $handle;
        if (!$handle && is_file("$root/data/git/settings.json") && (new self($root))->read()) {
            $handle = fopen("$root/data/git/files.lock", 'c');
            if (!$handle || !flock($handle, LOCK_SH)) throw new RuntimeException('Kunde inte låsa wikifilerna.');
        }
    }

    private function client(array $settings): GitSync
    {
        $this->validate($settings['url'], $settings['branch']);
        if (!function_exists('proc_open')) throw new RuntimeException('Git kräver att PHP tillåter proc_open.');
        $config = require "$this->root/config/config.php";
        $media = require "$this->root/config/media.php";
        return new GitSync($this->root, $config['media_dir'] ?? 'images', $media['allowed_extensions']);
    }

    public function testConnection(): string
    {
        $lock = $this->lock();
        $settings = $this->read();
        if (!$settings) throw new RuntimeException('Spara Git-inställningarna först.');
        $head = $this->client($settings)->remoteHead($settings['url'], $settings['branch']);
        return $head
            ? 'Anslutningen fungerar. Grenen ' . $settings['branch'] . ' är läsbar (' . substr($head, 0, 12) . ').'
            : 'Repot är läsbart men grenen ' . $settings['branch'] . ' saknas. Kontrollera grennamnet före synk.';
    }

    public function status(): array
    {
        $status = $this->read('status');
        if (!empty($status['running'])) {
            $handle = fopen("$this->dir/worker.lock", 'r');
            if ($handle && flock($handle, LOCK_SH | LOCK_NB)) {
                $status = $this->read('status');
                if (!empty($status['running'])) {
                    $status['running'] = false;
                    $status['error'] = 'Synken avbröts innan den kunde rapportera resultatet.';
                }
            }
        }
        return $status;
    }

    public function run(bool $manual = false): string
    {
        if (!$manual && !is_file("$this->dir/settings.json")) return 'Mapplagring';
        $lock = $this->lock();
        $settings = $this->read();
        if (!$settings && $manual) throw new RuntimeException('Spara Git-inställningarna först.');
        if (!$settings) return 'Mapplagring';
        $status = $this->read('status');
        $status['attempt'] = time();
        $status['manual'] = $manual;
        $status['running'] = true;
        $status['error'] = '';
        $this->write('status', $status);
        try {
            $sync = $this->client($settings);
            $status['commit'] = $sync->sync($settings['url'], $settings['branch']);
            $status['success'] = time();
            return 'Synk klar ' . $status['commit'];
        } catch (Throwable $e) {
            $status['error'] = $e instanceof RuntimeException ? $e->getMessage() : 'Oväntat fel. Kontrollera PHP-loggen.';
            throw $e;
        } finally {
            $status['running'] = false;
            $this->write('status', $status);
        }
    }
}
