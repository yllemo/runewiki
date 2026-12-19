<?php
/** Read-only wiki access. Apply ACL and ifAuth before metadata, search or output. */
class McpContent
{
    public const MAX_PAGE_BYTES = 1048576;

    public function __construct(private string $contentDir, private Auth $auth,
        private NamespaceResolver $namespaces, private Acl $acl) {}

    private function canRead(PageId $id, array $identity): bool
    {
        if (!$this->auth->userExists($identity['user'])) return false;
        if ($this->namespaces->requiresLogin($id->namespace()) && ($identity['ifAuth'] ?? false) !== true) return false;
        // MCP always enforces namespace rules, even when browser auth is disabled.
        $mode = $this->namespaces->settingsFor($id->namespace())['acl'] ?? 'public';
        return match ($mode) {
            'public', 'login' => true,
            'private' => $this->acl->can($this->auth->groupsFor($identity['user']), $id->namespace(), 'read'),
            default => false,
        };
    }

    public function read(string $rawId, array $identity): ?array
    {
        if ($rawId === '' || strlen($rawId) > 256) return null;
        $id = new PageId($rawId);
        if ($id->id() !== $rawId || !$this->canRead($id, $identity)
            || str_starts_with(implode('.', $id->nameParts()), '_')) return null;
        $path = $id->toFilePath($this->contentDir);
        $root = realpath($this->contentDir);
        $real = realpath($path);
        // No aliases into another namespace, symlinked pages, or external files.
        if (!$root || !$real || !is_file($real) || is_link($path) || is_link(dirname($path))
            || str_replace('\\', '/', $real) !== str_replace('\\', '/', $root . substr($path, strlen(rtrim($this->contentDir, '/'))))) return null;
        $stream = fopen($real, 'rb');
        if (!$stream) return null;
        try { $raw = stream_get_contents($stream, self::MAX_PAGE_BYTES + 1); }
        finally { fclose($stream); }
        if ($raw === false || strlen($raw) > self::MAX_PAGE_BYTES) return null;
        if (!PageAccess::canReadRaw($raw, ($identity['ifAuth'] ?? false) === true)) return null;
        $raw = MarkdownVisibility::filter($raw, ($identity['ifAuth'] ?? false) === true);
        [$meta, $body] = FrontMatter::parse($raw);
        return ['id' => $id->id(), 'title' => PageLoader::displayTitle($id, $meta, $body), 'markdown' => $raw];
    }

    public function listing(array $identity, string $query = '', ?string $namespace = null, int $offset = 0, int $limit = 50): array
    {
        $items = [];
        $matches = 0;
        $hasMore = false;
        foreach ((new PageLoader($this->contentDir))->listAll() as $id) {
            if ($namespace !== null && (new PageId($id))->namespace() !== $namespace) continue;
            $page = $this->read($id, $identity);
            if (!$page) continue;
            if ($query !== '' && mb_stripos($page['title'] . "\n" . $page['markdown'], $query, 0, 'UTF-8') === false) continue;
            if ($matches++ < $offset) continue;
            if (count($items) === $limit) { $hasMore = true; break; }
            $item = ['id' => $page['id'], 'title' => $page['title']];
            if ($query !== '') {
                $position = mb_stripos($page['markdown'], $query, 0, 'UTF-8');
                $item['excerpt'] = mb_substr($page['markdown'], max(0, ($position === false ? 0 : $position) - 80), 240, 'UTF-8');
            }
            $items[] = $item;
        }
        return ['pages' => $items, 'nextOffset' => $hasMore ? $offset + $limit : null];
    }
    /** Archive links only. Closed objectives never contribute to a report. */
    public function closedOkrs(array $identity): array
    {
        $links = [];
        foreach ((new PageLoader($this->contentDir))->listAll() as $id) {
            $page = $this->read($id, $identity);
            if (!$page) continue;
            [$meta] = FrontMatter::parse($page['markdown']);
            if (Okr::isClosed($meta)) $links[] = ['id' => $id, 'title' => $page['title']];
        }
        return $links;
    }

    public function skills(array $identity): WikiSkill
    {
        return new WikiSkill(new PageLoader($this->contentDir),
            fn(string $id) => $this->read($id, $identity)['markdown'] ?? null);
    }

    public function okrs(array $identity, array $filters = [], int $offset = 0, ?int $limit = null): array
    {
        return Okr::report(new PageLoader($this->contentDir), function ($id) use ($identity) {
            $page = $this->read($id, $identity);
            if (!$page) return null;
            [$meta, $body] = FrontMatter::parse($page['markdown']);
            return Okr::objective($meta, $body, ($identity['ifAuth'] ?? false) === true);
        }, $filters, $offset, $limit);
    }

    public function taxonomy(string $id, array $identity, string $format = 'tree'): ?array
    {
        $page = $this->read($id, $identity);
        return $page ? Taxonomy::document($page, $format) : null;
    }

    public function taxonomies(array $identity, ?string $namespace = null, int $offset = 0, int $limit = 50): array
    {
        $items = []; $matches = 0; $more = false;
        foreach ((new PageLoader($this->contentDir))->listAll() as $id) {
            if ($namespace !== null && (new PageId($id))->namespace() !== $namespace) continue;
            $page = $this->read($id, $identity);
            if (!$page) continue;
            [$meta, $body] = FrontMatter::parse($page['markdown']);
            try { $blocks = Taxonomy::blocks($body); }
            catch (InvalidArgumentException) { $blocks = []; }
            if (!$blocks && ($meta['taxonomy'] ?? false) !== true) continue;
            if ($matches++ < $offset) continue;
            if (count($items) >= $limit) { $more = true; break; }
            $items[] = ['id' => $id, 'title' => $page['title'], 'blocks' => count($blocks)];
        }
        return ['taxonomies' => $items, 'nextOffset' => $more ? $offset + $limit : null];
    }

    public function tables(string $id, array $identity): ?array
    {
        $page = $this->read($id, $identity);
        return $page ? MarkdownTable::listing($page) : null;
    }

    public function table(string $id, array $identity, string $selector = '1', string $format = 'json'): ?array
    {
        if (!in_array($format, ['json', 'csv'], true)) throw new InvalidArgumentException('Format must be json or csv');
        $page = $this->read($id, $identity);
        $document = $page ? MarkdownTable::document($page, $selector) : null;
        if ($document && $format === 'csv') return ['schemaVersion' => 1, 'pageId' => $document['pageId'], 'format' => 'csv', 'csv' => MarkdownTable::csv($document)];
        return $document;
    }

}
