<?php
/** Local overrides for installed SKILL.md files. Never write into a package directory. */
final class ServerSkill
{
    public static function read(string $root, string $slug): ?array
    {
        if (!preg_match('/^[a-zA-Z0-9_-]+$/D', $slug)) return null;
        $dir = $root.'/skills/'.$slug;
        $path = $dir.'/SKILL.md';
        if (!is_file($path) || is_link($dir) || is_link($path)) return null;
        $override = $root.'/data/skill-overrides/'.$slug.'.json';
        $settings = is_file($override) ? json_decode(file_get_contents($override),true) : [];
        if (!is_array($settings)) return null;
        $raw = $settings['raw'] ?? file_get_contents($path);
        [$meta,$body] = FrontMatter::parse($raw);
        $enabled = $settings['enabled'] ?? true;
        return compact('slug','raw','meta','body','enabled') + ['revision'=>hash('sha256', (int)$enabled.$raw)];
    }

    public static function save(string $root, array $fields): void
    {
        $dir = $root.'/data/skill-overrides';
        if (!is_dir($dir) && !mkdir($dir,0700,true) && !is_dir($dir)) throw new RuntimeException('Kunde inte skapa inställningsmappen.');
        $lock = fopen($dir.'/write.lock','c');
        if (!$lock || !flock($lock,LOCK_EX)) throw new RuntimeException('Kunde inte låsa inställningarna.');
        try {
            $slug = $fields['slug'] ?? '';
            $item = is_string($slug) ? self::read($root,$slug) : null;
            if (!$item || ($fields['revision'] ?? '') !== $item['revision']) throw new RuntimeException('Skillen har ändrats. Ladda om sidan.');
            $path = $dir.'/'.$slug.'.json';
            $settings = is_file($path) ? json_decode(file_get_contents($path),true) : [];
            if (isset($fields['raw'])) {
                $raw = $fields['raw'];
                if (!is_string($raw) || strlen($raw)>524288) throw new RuntimeException('Ogiltigt innehåll eller större än 512 kB.');
                [$meta,$body] = FrontMatter::parse($raw,true);
                if (trim($body)==='' || !is_string($meta['name'] ?? '') || trim($meta['name'] ?? '')==='') {
                    throw new RuntimeException('Ange name i YAML och instruktioner i Markdown.');
                }
                foreach (['description','icon'] as $key) {
                    if (isset($meta[$key]) && !is_string($meta[$key])) throw new RuntimeException('Ange '.$key.' som text.');
                }
                $settings['raw'] = $raw;
            } else {
                $settings['enabled'] = !$item['enabled'];
            }
            $json = json_encode($settings,JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            if (file_put_contents($path.'.tmp',$json)!==strlen($json) || !rename($path.'.tmp',$path)) throw new RuntimeException('Kunde inte spara skillen.');
        } finally {
            fclose($lock);
        }
    }
}
