<?php
/** The reader returns only Markdown visible to the caller, including ifAuth filtering. */
final class WikiSkill
{
    public function __construct(private PageLoader $pages, private Closure $read) {}

    public static function config(array $meta): ?array
    {
        $config = $meta['skill'] ?? null;
        if (is_bool($config)) return ['enabled'=>$config];
        return is_array($config) ? $config : null;
    }

    private function describe(string $id): ?array
    {
        $raw = ($this->read)($id);
        if ($raw === null) return null;
        [$meta, $body] = FrontMatter::parse($raw);
        $config = self::config($meta);

        if (!is_array($config) || ($config['enabled'] ?? true) !== true) return null;
        $name = PageLoader::headingTitle($body);
        if (!$name) return null;
        return ['id' => $id, 'name' => $name,
            'description' => is_string($config['description'] ?? null) ? $config['description'] : '',
            'instructions' => trim($body), 'include' => (array)($config['include'] ?? [])];
    }

    public function listing(?string $namespace = null, int $offset = 0, int $limit = 50): array
    {
        $items = [];
        $matches = 0;
        foreach ($this->pages->listAll() as $id) {
            if ($namespace !== null && (new PageId($id))->namespace() !== $namespace) continue;
            $item = $this->describe($id);
            if (!$item || $matches++ < $offset) continue;
            if (count($items) === $limit) return ['skills' => $items, 'nextOffset' => $offset + $limit];
            unset($item['instructions'], $item['include']);
            $items[] = $item;
        }
        return ['skills' => $items, 'nextOffset' => null];
    }

    public function get(string $id): ?array
    {
        $item = $this->describe($id);
        if (!$item) return null;
        $references = [];
        foreach ($item['include'] as $target) {
            if (!is_string($target) || $target === $id || isset($references[$target])) continue;
            $raw = ($this->read)($target);
            if ($raw !== null) $references[$target] = ['id' => $target, 'markdown' => $raw];
        }
        unset($item['include']);
        return $item + ['references' => array_values($references)];
    }
}
