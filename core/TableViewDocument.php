<?php
/** Persist presentation settings without deleting or rewriting table data. */
class TableViewDocument
{
    public static function key(string $source): string { return hash('sha256', trim(str_replace(["\r\n", "\r"], "\n", $source))); }
    public static function validate(array $view, int $count): array
    {
        $order = $view['order'] ?? range(0, $count - 1); $hidden = $view['hidden'] ?? [];
        if (!is_array($order) || !array_is_list($order) || count($order) !== $count || !is_array($hidden) || !array_is_list($hidden)) throw new InvalidArgumentException('Ogiltiga kolumnval.');
        $valid = fn($i) => is_int($i) && $i >= 0 && $i < $count;
        foreach (array_merge($order, $hidden) as $i) if (!$valid($i)) throw new InvalidArgumentException('Ogiltig kolumn.');
        if (count(array_unique($order)) !== $count || count(array_unique($hidden)) >= $count) throw new InvalidArgumentException('Minst en kolumn måste visas.');
        $sort = $view['sort'] ?? null; $group = $view['group'] ?? null;
        foreach ([$sort, $group] as $i) if ($i !== null && !$valid($i)) throw new InvalidArgumentException('Ogiltig sortering eller gruppering.');
        $direction = $view['direction'] ?? 'asc';
        if (!in_array($direction, ['asc', 'desc'], true)) throw new InvalidArgumentException('Ogiltig sorteringsriktning.');
        $filters = $view['filters'] ?? [];
        if (!is_array($filters) || count($filters) > $count) throw new InvalidArgumentException('Ogiltiga filter.');
        foreach ($filters as $i => $value) if (!$valid($i) || !is_string($value) || strlen($value) > 500) throw new InvalidArgumentException('Ogiltigt kolumnfilter.');
        return ['filters' => $filters, 'order' => $order, 'hidden' => array_values(array_unique($hidden)), 'sort' => $sort, 'direction' => $direction, 'group' => $group];
    }
    public static function replace(string $raw, mixed $original, mixed $view): string
    {
        if (!is_string($original) || strlen($original) > 524288 || trim($original) === '' || !is_array($view)) throw new InvalidArgumentException('Tabell eller vyinställningar saknas.');
        $tables = MarkdownTable::extract($original);
        if (count($tables) !== 1) throw new InvalidArgumentException('Välj en tabell.');
        $view = self::validate($view, count($tables[0]['columns']));
        $newline = str_contains($raw, "\r\n") ? "\r\n" : "\n";
        $source = str_replace("\n", $newline, trim(str_replace(["\r\n", "\r"], "\n", $original)));
        if (substr_count($raw, $source) !== 1) throw new InvalidArgumentException('Tabellen kunde inte identifieras entydigt. Använd artikelredigeraren för identiska tabeller eller tabeller med skyddade rader.');
        $position = strpos($raw, $source);
        if (($position > 0 && $raw[$position - 1] !== "\n") || !in_array(substr($raw, $position + strlen($source), 1), ['', "\r", "\n"], true)) throw new InvalidArgumentException('Tabellen måste vara ett eget block.');
        $key = self::key($original);
        // Replace the previous settings for this exact source, preserving all other content.
        $raw = preg_replace_callback('/<!--runewiki-table-view (.*?)-->[\r\n]*/s', function ($m) use ($key) {
            $saved = json_decode($m[1], true); return is_array($saved) && ($saved['table'] ?? '') === $key ? '' : $m[0];
        }, $raw);
        $position = strpos($raw, $source);
        $comment = '<!--runewiki-table-view ' . json_encode(['table' => $key, 'view' => $view], JSON_THROW_ON_ERROR) . '-->' . $newline;
        $result = substr_replace($raw, $comment, $position, 0);
        if (strlen($result) > 524288) throw new InvalidArgumentException('Sidan blir för stor.');
        return $result;
    }
    public static function replaceData(string $raw, mixed $original, mixed $data, mixed $view): string
    {
        if (!is_array($data) || !is_array($data['columns'] ?? null) || !is_array($data['rows'] ?? null)
            || !array_is_list($data['columns']) || !array_is_list($data['rows']) || count($data['columns']) < 1
            || count($data['columns']) > 100 || count($data['rows']) > 10000) throw new InvalidArgumentException('Högst 100 kolumner och 10000 rader stöds.');
        $cell = static function ($value): string {
            if (!is_string($value) || strlen($value) > 32768 || preg_match('/[\x00-\x1f]/', $value)) throw new InvalidArgumentException('Ogiltigt cellvärde. Celler ska vara en rad text.');
            // Preserve pipes inside inline code and wiki links, escape other delimiters.
            return preg_replace_callback('/`+[^`]*`+|\[\[.*?\]\]|\{\{.*?\}\}|\|/', fn($m) => $m[0] === '|' ? '\\|' : $m[0], $value);
        };
        $row = fn($values) => '| ' . implode(' | ', array_map($cell, $values)) . ' |';
        $source = $row($data['columns']) . "\n" . $row(array_fill(0, count($data['columns']), '---'));
        foreach ($data['rows'] as $values) {
            if (!is_array($values) || !array_is_list($values) || count($values) !== count($data['columns'])) throw new InvalidArgumentException('Raderna måste ha samma antal kolumner.');
            $source .= "\n" . $row($values);
        }
        // Reuse identity checks before replacing any bytes; ambiguous/filtered tables are rejected.
        $checked = self::replace($raw, $original, []);
        $newline = str_contains($checked, "\r\n") ? "\r\n" : "\n";
        $old = str_replace("\n", $newline, trim(str_replace(["\r\n", "\r"], "\n", $original)));
        $tail = substr($checked, strpos($checked, $old) + strlen($old));
        if (preg_match('/^\s*<ifAuth>/i', $tail)) throw new InvalidArgumentException('Tabellen har skyddade rader. Redigera den i artikelredigeraren så att de bevaras.');
        $oldKey = self::key($original);
        $checked = preg_replace_callback('/<!--runewiki-table-view (.*?)-->[\r\n]*/s', function ($m) use ($oldKey) {
            $saved = json_decode($m[1], true); return is_array($saved) && ($saved['table'] ?? '') === $oldKey ? '' : $m[0];
        }, $checked);
        $position = strpos($checked, $old);
        $settings = self::validate(is_array($view) ? $view : [], count($data['columns']));
        $comment = '<!--runewiki-table-view ' . json_encode(['table' => self::key($source), 'view' => $settings], JSON_THROW_ON_ERROR) . '-->' . $newline;
        $result = substr_replace($checked, $comment . str_replace("\n", $newline, $source), $position, strlen($old));
        if (strlen($result) > 524288) throw new InvalidArgumentException('Sidan blir för stor.');
        return $result;
    }

}
