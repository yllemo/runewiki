<?php

/** Serverinstallerade tillägg och inställningar som får ändras via admin. */
final class AdminSettings
{
    public const IMAGE_FORMATS = ['png', 'jpg', 'jpeg', 'gif', 'svg', 'webp'];
    public function __construct(private string $root) {}

    public function installed(string $directory, string $entry): array
    {
        $names = [];
        foreach (glob($this->root . "/$directory/*/$entry") ?: [] as $file) {
            $name = basename(dirname($file));
            if (is_file($file) && preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_-]*$/D', $name)) {
                $names[] = $name;
            }
        }
        return $names;
    }

    public function themes(): array
    {
        $templates = new TemplateEngine($this->root . '/templates', 'default');
        $metadata = $templates->listThemes();
        $themes = [];
        foreach ($this->installed('templates', 'layout.php') as $dir) {
            if (is_file($this->root . "/templates/$dir/page.php")) {
                $themes[$dir] = is_string($metadata[$dir]['name'] ?? null) ? $metadata[$dir]['name'] : $dir;
            }
        }
        return $themes;
    }

    public function save(string $section, array $post): void
    {
        $file = 'config';
        switch ($section) {
            case 'tema':
                $theme = $post['theme'] ?? null;
                if (!is_string($theme) || !isset($this->themes()[$theme])) {
                    throw new InvalidArgumentException('Välj ett installerat tema.');
                }
                $changes = ['theme' => $theme];
                break;
            case 'plugins':
                $file = 'plugins';
                $available = $this->installed('plugins', 'plugin.php');
                $selected = $post['plugins'] ?? [];
                if (!is_array($selected)) throw new InvalidArgumentException('Ogiltigt pluginval.');
                foreach ($selected as $name) {
                    if (!in_array($name, $available, true)) throw new InvalidArgumentException('Okänt plugin.');
                }
                $changes = [];
                foreach ($available as $name) {
                    $changes[$name] = ['enabled' => in_array($name, $selected, true)];
                }
                break;
            case 'bilder':
                $file = 'media';
                $formats = $post['allowed_extensions'] ?? [];
                if (!is_array($formats) || !$formats) throw new InvalidArgumentException('Välj minst ett bildformat.');
                foreach ($formats as $format) {
                    if (!in_array($format, self::IMAGE_FORMATS, true)) throw new InvalidArgumentException('Ogiltigt bildformat.');
                }
                $current = Helpers::loadConfig($this->root . '/config/media.php');
                $custom = array_diff($current['allowed_extensions'] ?? [], self::IMAGE_FORMATS);
                $changes = [
                    'max_upload_size_mb' => self::positive($post['max_upload_size_mb'] ?? null),
                    'require_auth_to_upload' => isset($post['require_auth_to_upload']),
                    'allowed_extensions' => array_values(array_unique(array_merge($formats, $custom))),
                ];
                break;
            case 'grund':
                $lang = $post['language'] ?? '';
                $zone = $post['timezone'] ?? '';
                $start = $post['start_page'] ?? '';
                if (!is_string($lang) || !preg_match('/^[a-z]{2,3}(-[a-z0-9]{2,8})*$/iD', $lang)) {
                    throw new InvalidArgumentException('Ange en språkkod, till exempel sv eller en-GB.');
                }
                if (!in_array($zone, DateTimeZone::listIdentifiers(), true)) {
                    throw new InvalidArgumentException('Välj en giltig tidszon.');
                }
                if (!is_string($start) || $start === '' || ($id = new PageId($start))->id() !== $start
                    || str_starts_with(implode('.', $id->nameParts()), '_')
                    || !is_file($id->toFilePath($this->root . '/content'))) {
                    throw new InvalidArgumentException('Ange sid-ID för en befintlig startsida, till exempel start.');
                }
                $changes = [
                    'language' => $lang, 'timezone' => $zone, 'start_page' => $start,
                    'cache_enabled' => isset($post['cache_enabled']),
                    'search_enabled' => isset($post['search_enabled']),
                    'history_max_versions' => self::positive($post['history_max_versions'] ?? null),
                ];
                break;
            default:
                throw new InvalidArgumentException('Okänd inställning.');
        }
        self::update($this->root . "/config/$file.php", $changes);
        if ($file !== 'media') (new Cache($this->root . '/data/cache', false))->clear();
    }

    private static function positive(mixed $value): int
    {
        $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$number) throw new InvalidArgumentException('Ange ett positivt heltal.');
        return $number;
    }

    /** Ändra enbart berörda värden. Behåll kommentarer, pluginordning och options. */
    public static function update(string $path, array $changes): void
    {
        $source = is_file($path) ? @file_get_contents($path) : "<?php\nreturn [];\n";
        if ($source === false) throw new RuntimeException('Kunde inte läsa konfigurationen.');
        $tokens = array_values(array_filter(PhpToken::tokenize($source), fn($t) => !$t->isIgnorable()));
        $edits = [];
        $index = 1;
        if (($tokens[0]->id ?? null) !== T_RETURN) throw new RuntimeException('Förväntade en konfigurationsarray.');
        self::patchArray($tokens, $index, $changes, $edits);
        krsort($edits);
        foreach ($edits as $offset => [$length, $replacement]) {
            $source = substr_replace($source, $replacement, $offset, $length);
        }
        try {
            PhpToken::tokenize($source, TOKEN_PARSE);
        } catch (ParseError) {
            throw new RuntimeException('Kunde inte uppdatera konfigurationen säkert.');
        }
        $tmp = @tempnam(dirname($path), 'wiki-');
        if (!$tmp || file_put_contents($tmp, $source) !== strlen($source)
            || (is_file($path) && !chmod($tmp, fileperms($path) & 0777)) || !@rename($tmp, $path)) {
            if ($tmp) @unlink($tmp);
            throw new RuntimeException('Kunde inte spara ' . basename($path) . '. Kontrollera skrivrättigheterna.');
        }
        if (function_exists('opcache_invalidate')) opcache_invalidate($path, true);
    }

    private static function patchArray(array $tokens, int &$i, array $changes, array &$edits): void
    {
        $error = 'Admin kan bara ändra enkla inställningar i en PHP-array.';
        if (($tokens[$i]->id ?? null) === T_ARRAY) $i++;
        if (!in_array($tokens[$i]->text ?? '', ['[', '('], true)) throw new RuntimeException($error);
        $i++;
        $comma = false;
        while (!in_array($tokens[$i]->text ?? '', [']', ')'], true)) {
            if (($tokens[$i]->id ?? null) !== T_CONSTANT_ENCAPSED_STRING
                || ($tokens[$i+1]->id ?? null) !== T_DOUBLE_ARROW) throw new RuntimeException($error);
            $key = substr($tokens[$i]->text, 1, -1);
            $i += 2;
            if (array_key_exists($key, $changes)) {
                $value = $changes[$key];
                if (is_array($value) && array_is_list($value)) {
                    $start = $tokens[$i]->pos;
                    if ($tokens[$i]->id === T_ARRAY) $i++;
                    if (!in_array($tokens[$i]->text, ['[', '('], true)) throw new RuntimeException($error);
                    $i++;
                    while (in_array($tokens[$i]->id ?? null, [T_LNUMBER, T_CONSTANT_ENCAPSED_STRING], true)) {
                        if ($tokens[$i]->id === T_LNUMBER && ($tokens[$i+1]->id ?? null) === T_DOUBLE_ARROW) $i += 2;
                        if (($tokens[$i]->id ?? null) !== T_CONSTANT_ENCAPSED_STRING) throw new RuntimeException($error);
                        $i++;
                        if (($tokens[$i]->text ?? '') === ',') $i++;
                    }
                    if (!in_array($tokens[$i]->text ?? '', [']', ')'], true)) throw new RuntimeException($error);
                    $edits[$start] = [$tokens[$i]->pos + 1 - $start, var_export($value, true)];
                    $i++;
                } elseif (is_array($value)) {
                    self::patchArray($tokens, $i, $value, $edits);
                } else {
                    if (!in_array($tokens[$i]->id, [T_CONSTANT_ENCAPSED_STRING, T_LNUMBER, T_STRING], true)) {
                        throw new RuntimeException($error);
                    }
                    $edits[$tokens[$i]->pos] = [strlen($tokens[$i]->text), var_export($value, true)];
                    $i++;
                }
                unset($changes[$key]);
            } else {
                // Hoppa över bland annat nästlade plugininställningar.
                $depth = 0;
                while (isset($tokens[$i])) {
                    $text = $tokens[$i]->text;
                    if (!$depth && in_array($text, [',', ']', ')'], true)) break;
                    if (in_array($text, ['[', '('], true)) $depth++;
                    if (in_array($text, [']', ')'], true)) $depth--;
                    $i++;
                }
            }
            $comma = ($tokens[$i]->text ?? '') !== ',';
            if (!$comma) $i++;
            elseif (!in_array($tokens[$i]->text ?? '', [']', ')'], true)) throw new RuntimeException($error);
        }
        if ($changes) {
            $add = $comma ? ',' : '';
            foreach ($changes as $key => $value) {
                $add .= "\n    " . var_export((string)$key, true) . ' => ' . var_export($value, true) . ',';
            }
            $edits[$tokens[$i]->pos] = [0, $add . "\n"];
        }
        $i++;
    }
}
