<?php
/** A bounded, portable taxonomy format shared by rendering and exports. */
class Taxonomy
{
    public static function settings(string $heading): array
    {
        $parts = explode('|', $heading); $title = trim(array_shift($parts)) ?: 'Taxonomi'; $view = 'tree';
        foreach ($parts as $option) {
            if (!preg_match('/^view=(tree|collapsible|horizontal|cards|table|radial|treemap|icicle)$/', trim($option), $match))
                throw new InvalidArgumentException('Välj view=tree, collapsible, horizontal, cards, table, radial, treemap eller icicle.');
            $view = $match[1];
        }
        return ['title' => $title, 'view' => $view];
    }

    private static function term(string $text): array
    {
        $result = ['label' => $text, 'id' => null, 'synonyms' => [], 'description' => ''];
        if (!preg_match('/^(.*?)\s+\{#([A-Za-z0-9][A-Za-z0-9_.:-]{0,127})(.*)\}$/u', $text, $match)) return $result;
        $result['label'] = trim($match[1]); $result['id'] = $match[2];
        $attributes = $match[3]; $offset = 0; $seen = [];
        while ($offset < strlen($attributes)) {
            if (trim(substr($attributes, $offset)) === '') break;
            if (!preg_match('/\G\s+(synonyms|description)=("(?:\\\\.|[^"\\\\])*")/u', $attributes, $attr, 0, $offset))
                throw new InvalidArgumentException('Använd synonyms="ord;annat ord" och description="Beskrivning" efter ID.');
            if (isset($seen[$attr[1]])) throw new InvalidArgumentException('Ett metadatafält får endast anges en gång.');
            $seen[$attr[1]] = true; $offset += strlen($attr[0]);
            try { $value = json_decode($attr[2], true, 16, JSON_THROW_ON_ERROR); }
            catch (JsonException) { throw new InvalidArgumentException('Ogiltig citerad text i begreppets metadata.'); }
            if ($attr[1] === 'synonyms') $result['synonyms'] = array_values(array_unique(array_filter(array_map('trim', explode(';', $value)), fn($v) => $v !== '')));
            else $result['description'] = $value;
        }
        return $result;
    }

    private static function markdownTerm(array $node): string
    {
        $metadata = '#' . $node['id'];
        foreach (['synonyms' => implode(';', $node['synonyms']), 'description' => $node['description']] as $key => $value)
            if ($value !== '') $metadata .= ' ' . $key . '=' . json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        return str_repeat('  ', $node['depth']) . '- ' . $node['label'] . ' {' . $metadata . '}';
    }

    public static function blocks(string $markdown): array
    {
        $markdown = str_replace(["\r\n", "\r"], "\n", $markdown);
        $markdown = preg_replace('/<!--.*?(?:-->|\z)/s', '', $markdown);
        $lines = explode("\n", $markdown); $blocks = []; $fence = null; $body = null; $title = '';
        foreach ($lines as $line) {
            if (preg_match('/^ {0,3}(`{3,}|~{3,})/', $line, $m)) {
                if ($fence === null) $fence = $m[1];
                elseif ($m[1][0] === $fence[0] && strlen($m[1]) >= strlen($fence)) $fence = null;
                continue;
            }
            if ($fence !== null) continue;
            if ($body === null && preg_match('/^ {0,3}:::(?:taxonomi|taxonomy)(?:[ \t]+(.*))?[ \t]*$/', $line, $m)) {
                $body = []; $title = trim($m[1] ?? '') ?: 'Taxonomi';
            } elseif ($body !== null && preg_match('/^ {0,3}:::[ \t]*$/', $line)) {
                $blocks[] = self::settings($title) + ['body' => implode("\n", $body)]; $body = null;
            } elseif ($body !== null) $body[] = $line;
        }
        if ($body !== null) throw new InvalidArgumentException('Taxonomiblocket saknar avslutande :::.');
        return $blocks;
    }

    public static function parse(string $body): array
    {
        $flat = []; $stack = []; $seen = [];
        foreach (explode("\n", $body) as $line) {
            if (trim($line) === '') continue;
            if (!preg_match('/^( *)(?:[-+*]) +(.+)$/u', $line, $m) || strlen($m[1]) % 2 !== 0)
                throw new InvalidArgumentException('Taxonomi kräver punktlistor med två blanksteg per nivå.');
            $depth = intdiv(strlen($m[1]), 2);
            if ($depth > count($stack) || $depth > 32 || count($flat) >= 5000) throw new InvalidArgumentException('Ogiltigt indrag eller för stor taxonomi (max 32 nivåer, 5000 begrepp).');
            $stack = array_slice($stack, 0, $depth);
            $term = self::term(trim($m[2])); $label = $term['label']; $id = $term['id'];
            if ($label === '') throw new InvalidArgumentException('Ett begrepp måste ha en etikett.');
            $parentId = $depth ? $flat[$stack[$depth - 1]]['id'] : null;
            $id ??= 'term-' . substr(hash('sha256', ($parentId ?? '') . "\n" . $label), 0, 20);
            if (isset($seen[$id])) throw new InvalidArgumentException('Begrepps-ID måste vara unika i blocket. Ange {#eget-id} för upprepade etiketter.');
            $seen[$id] = true;
            $path = $depth ? $flat[$stack[$depth - 1]]['path'] : [];
            $path[] = $label;
            $flat[] = ['id' => $id, 'label' => $label, 'parentId' => $parentId, 'depth' => $depth, 'path' => $path, 'synonyms' => $term['synonyms'], 'description' => $term['description']];
            $stack[] = count($flat) - 1;
        }
        return $flat;
    }

    public static function tree(array $flat): array
    {
        $children = [];
        foreach ($flat as $node) $children[$node['parentId'] ?? ''][] = $node;
        $build = function ($parent) use (&$build, $children) {
            $out = [];
            foreach ($children[$parent] ?? [] as $node) { $node['children'] = $build($node['id']); $out[] = $node; }
            return $out;
        };
        return $build('');
    }

    public static function document(array $page, string $format = 'tree'): ?array
    {
        if (!in_array($format, ['tree', 'list', 'markdown'], true)) throw new InvalidArgumentException('Format must be tree, list or markdown');
        [$meta, $body] = FrontMatter::parse($page['markdown']);
        $blocks = self::blocks($body);
        if (!$blocks && ($meta['taxonomy'] ?? false) !== true) return null;
        $result = ['schemaVersion' => 1, 'pageId' => $page['id'], 'title' => $page['title'], 'format' => $format, 'taxonomies' => []];
        foreach ($blocks as $index => $block) {
            $flat = self::parse($block['body']);
            $entry = ['block' => $index + 1, 'title' => $block['title'], 'count' => count($flat), 'view' => $block['view']];
            if ($format === 'markdown') $entry['markdown'] = implode("\n", array_map(fn($n) => self::markdownTerm($n), $flat));
            else $entry['nodes'] = $format === 'list' ? $flat : self::tree($flat);
            $result['taxonomies'][] = $entry;
        }
        return $result;
    }
    /** UTF-8 BOM, semicolon delimiter and CRLF for spreadsheet import. */
    public static function csv(array $document): string
    {
        $rows = [['pageId', 'block', 'taxonomy', 'id', 'label', 'parentId', 'depth', 'path', 'synonyms', 'description']];
        foreach ($document['taxonomies'] as $block) foreach ($block['nodes'] as $node)
            $rows[] = [$document['pageId'], $block['block'], $block['title'], $node['id'], $node['label'], $node['parentId'], $node['depth'], implode(' > ', $node['path']), json_encode($node['synonyms'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $node['description']];
        return CsvExport::encode($rows);
    }

}
