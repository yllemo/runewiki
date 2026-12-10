<?php
/** Markdown table extraction; cell splitting is shared with the article renderer. */
class MarkdownTable
{
    public static function cells(string $line): array
    {
        // Protect pipes in inline code, wiki labels and escaped literal pipes.
        $protected = [];
        $line = preg_replace_callback('/`+[^`]*`+|\[\[.*?\]\]|\{\{.*?\}\}|\\\\\|/', function ($m) use (&$protected) {
            $key = "\x04" . count($protected) . "\x04";
            $protected[$key] = $m[0] === '\\|' ? '|' : $m[0];
            return $key;
        }, trim($line));
        if (str_starts_with($line, '|')) $line = substr($line, 1);
        if (str_ends_with($line, '|')) $line = substr($line, 0, -1);
        return array_map(fn ($cell) => strtr(trim($cell), $protected), explode('|', $line));
    }

    public static function alignment(string $line): ?array
    {
        $align = [];
        foreach (self::cells($line) as $cell) {
            if (!preg_match('/^:?-{3,}:?$/', $cell)) return null;
            $align[] = str_ends_with($cell, ':') ? (str_starts_with($cell, ':') ? 'center' : 'right') : 'left';
        }
        return $align ?: null;
    }


    public static function extract(string $markdown): array
    {
        [, $markdown] = FrontMatter::parse($markdown);
        $markdown = str_replace(["\r\n", "\r"], "\n", $markdown);
        $markdown = preg_replace('/<!--.*?(?:-->|\z)/s', '', $markdown);
        $lines = explode("\n", $markdown); $tables = []; $names = []; $fence = null; $name = null; $namedCount = 0;
        for ($i = 0; $i < count($lines); $i++) {
            $line = $lines[$i];
            if (preg_match('/^ {0,3}(`{3,}|~{3,})/', $line, $m)) {
                if ($fence === null) $fence = $m[1];
                elseif ($m[1][0] === $fence[0] && strlen($m[1]) >= strlen($fence)) $fence = null;
                continue;
            }
            if ($fence !== null) continue;
            if (preg_match('/^ {0,3}:::table(?:[ \t]+(.*))?[ \t]*$/', $line, $m)) {
                $candidate = trim($m[1] ?? '');
                if ($name !== null || !preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,63}$/D', $candidate) || isset($names[$candidate]))
                    throw new InvalidArgumentException('Tabellnamn måste vara unika och börja med bokstav (A–Z), följt av bokstäver, siffror, bindestreck eller understreck.');
                $name = $candidate; $names[$name] = true; $namedCount = 0; continue;
            }
            if ($name !== null && preg_match('/^ {0,3}:::[ \t]*$/', $line)) {
                if ($namedCount !== 1) throw new InvalidArgumentException('Ett namngivet tabellblock ska innehålla exakt en tabell.');
                $name = null; continue;
            }
            $align = isset($lines[$i + 1]) ? self::alignment($lines[$i + 1]) : null;
            if (str_contains($line, '|') && $align !== null && count(self::cells($line)) === count($align)) {
                $columns = self::cells($line); $rows = []; $i += 2;
                while ($i < count($lines)) {
                    if ($name !== null && trim($lines[$i]) === '') {
                        $next = $i;
                        while ($next < count($lines) && trim($lines[$next]) === '') $next++;
                        if ($next < count($lines) && str_contains($lines[$next], '|')
                            && !(isset($lines[$next + 1]) && self::alignment($lines[$next + 1]) !== null)) $i = $next;
                    }
                    if (trim($lines[$i]) === '' || !str_contains($lines[$i], '|')) break;
                    $rows[] = array_slice(array_pad(self::cells($lines[$i++]), count($columns), ''), 0, count($columns));
                    if (count($rows) > 10000) throw new InvalidArgumentException('Tabellen är för stor (max 10000 rader).');
                }
                $i--;
                $tables[] = ['index' => count($tables) + 1, 'name' => $name, 'columns' => $columns, 'rows' => $rows];
                if ($name !== null) $namedCount++;
            } elseif ($name !== null && trim($line) !== '') throw new InvalidArgumentException('Endast en Markdown-tabell får finnas i :::table.');
        }
        if ($name !== null) throw new InvalidArgumentException('Tabellblocket saknar avslutande :::.');
        return $tables;
    }

    public static function listing(array $page): array
    {
        return ['schemaVersion' => 1, 'pageId' => $page['id'], 'title' => $page['title'], 'tables' => array_map(
            fn($t) => ['index' => $t['index'], 'name' => $t['name'], 'columns' => $t['columns'], 'rowCount' => count($t['rows'])], self::extract($page['markdown']))];
    }

    public static function document(array $page, string $selector = '1'): ?array
    {
        foreach (self::extract($page['markdown']) as $table) {
            if ((ctype_digit($selector) && (int)$selector === $table['index']) || $selector === $table['name'])
                return ['schemaVersion' => 1, 'pageId' => $page['id'], 'title' => $page['title'], 'table' => $table];
        }
        return null;
    }

    public static function csv(array $document): string
    {
        return CsvExport::encode(array_merge([$document['table']['columns']], $document['table']['rows']));
    }
}
