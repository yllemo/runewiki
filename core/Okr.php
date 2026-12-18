<?php
declare(strict_types=1);

/** One objective per page. Markdown is authoritative, even after external edits. */
final class Okr
{
    public const FILTERS = ['period' => 'Period', 'team' => 'Team', 'owner' => 'Ansvarig', 'status' => 'Status', 'namespace' => 'Namespace', 'id' => 'Sid-ID'];
    public const GROUPS = ['period', 'team', 'owner', 'status'];

    private static function fields(array $meta): ?array
    {
        $config = $meta['okr'] ?? null;
        if ($config === true) $config = [];
        if (!is_array($config) || ($config && array_is_list($config))) return null;
        $fields = [];
        foreach (self::GROUPS as $key) {
            $fields[$key] = is_scalar($config[$key] ?? null) ? trim((string)$config[$key]) : '';
        }
        return $fields;
    }

    public static function stamp(string $raw): string
    {
        if (!str_contains($raw, 'okr')) return $raw;
        [$meta, $body] = FrontMatter::parse($raw);
        if (!isset($meta['okr']) || $meta['okr'] === false) return $raw;
        return FrontMatter::build(self::metadata($meta, $body), $body);
    }

    /** Persist only public counts. Never copy text from ifAuth into YAML. */
    public static function metadata(array $meta, string $body): array
    {
        if (!isset($meta['okr']) || $meta['okr'] === false) return $meta;
        if (self::fields($meta) === null) throw new InvalidArgumentException('Ange okr som true eller en YAML-mappning.');
        foreach (self::GROUPS as $field) {
            if (isset($meta['okr'][$field]) && !is_scalar($meta['okr'][$field])) {
                throw new InvalidArgumentException("okr.$field måste vara ett enkelt värde.");
            }
        }
        $objective = self::objective($meta, $body, false, true);
        if (!$objective) throw new InvalidArgumentException('Ett OKR-mål behöver en synlig # rubrik som titel.');
        if ($meta['okr'] === true) $meta['okr'] = [];
        $meta['title'] = $objective['title'];
        $meta['okr']['summary'] = $objective['summary'];
        return $meta;
    }

    public static function objective(array $meta, string $body, bool $authenticated, bool $strict = false): ?array
    {
        $fields = self::fields($meta);
        if ($fields === null) return null;
        $body = MarkdownVisibility::filter($body, $authenticated);
        $body = preg_replace('/<!--.*?(?:-->|\z)/s', '', $body);
        $title = $fence = $group = null;
        $results = [];
        foreach (explode("\n", $body) as $line) {
            if (preg_match('/^ {0,3}(`{3,}|~{3,})(.*)$/', $line, $m)) {
                if ($fence === null) $fence = $m[1];
                elseif ($m[1][0] === $fence[0] && strlen($m[1]) >= strlen($fence) && trim($m[2]) === '') $fence = null;
                continue;
            }
            if ($fence !== null) continue;
            if (preg_match('/^ {0,3}#[ \t]+\S/', $line)) {
                $title ??= PageLoader::headingTitle($line);
                $group = null;
                continue;
            }
            if ($title === null) continue;
            if (preg_match('/^ {0,3}##\s+(.+)$/', $line, $h)) {
                $group = preg_match('/^KR\s*:\s*(\S.*)$/i', $h[1], $m) ? trim($m[1]) : null;
                $index = null;
                continue;
            }
            // A measured result stands on its own and ends any preceding checklist.
            if (preg_match('~^ {0,3}[-*+]\s+\[([0-9]+(?:[.,][0-9]+)?)/([0-9]+(?:[.,][0-9]+)?)\]\s+(\S.*)$~', $line, $m)) {
                $current = (float)str_replace(',', '.', $m[1]);
                $target = (float)str_replace(',', '.', $m[2]);
                if ($target <= 0 || !is_finite($current) || !is_finite($target)) {
                    if ($strict) throw new InvalidArgumentException('Ett OKR-mätetal behöver ett positivt målvärde, exempelvis [12/20].');
                    continue;
                }
                $results[] = ['title' => trim($m[3]), 'current' => $current, 'target' => $target,
                    'completed' => (int)($current >= $target), 'total' => 1];
                $group = null;
                continue;
            }
            if (!preg_match('/^ {0,3}[-*+]\s+\[([ xX])\]\s+(\S.*)$/', $line, $m)) continue;
            if ($group === null || !isset($index)) {
                $index = count($results);
                $results[] = ['title' => $group ?? trim($m[2]), 'completed' => 0, 'total' => 0];
            }
            $results[$index]['total']++;
            if ($m[1] !== ' ') $results[$index]['completed']++;
        }
        if ($title === null) return null;
        $total = count($results);
        $completed = 0;
        $sum = 0;
        foreach ($results as $i => $result) {
            $fraction = isset($result['target']) ? min(1, $result['current'] / $result['target']) : $result['completed'] / $result['total'];
            $sum += $fraction;
            if ($result['completed'] === $result['total']) $completed++;
            $results[$i]['progress'] = round(100 * $fraction, 2);
        }
        $progress = $total ? round(100 * $sum / $total, 2) : null;
        return ['title' => $title] + $fields + ['summary' => compact('total', 'completed', 'progress'), 'keyResults' => $results];
    }

    /** Summaries cover all matches, independent of pagination. */
    public static function report(PageLoader $pages, callable $read, array $filters = [], int $offset = 0, ?int $limit = null): array
    {
        $items = [];
        $count = 0;
        $totals = self::emptyTotals();
        $groups = [];
        $groupBy = $filters['groupBy'] ?? '';
        if ($groupBy !== '' && !in_array($groupBy, self::GROUPS, true)) throw new InvalidArgumentException('Ogiltig OKR-gruppering.');
        foreach ($pages->listAll() as $id) {
            if (isset($filters['id']) && $filters['id'] !== $id) continue;
            if (isset($filters['namespace']) && $filters['namespace'] !== (new PageId($id))->namespace()) continue;
            $objective = $read($id);
            if (!$objective) continue;
            foreach (self::GROUPS as $key) {
                if (isset($filters[$key]) && $filters[$key] !== $objective[$key]) continue 2;
            }
            self::add($totals, $objective['summary']);
            if ($groupBy !== '') {
                $key = $objective[$groupBy];
                $groups[$key] ??= self::emptyTotals();
                self::add($groups[$key], $objective['summary']);
            }
            if ($count++ >= $offset && ($limit === null || count($items) < $limit)) $items[] = ['id' => $id] + $objective;
        }
        $report = ['summary' => self::finish($totals), 'objectives' => $items,
            'nextOffset' => $offset + count($items) < $count ? $offset + count($items) : null];
        if ($groupBy !== '') {
            $report['groupBy'] = $groupBy;
            $report['groups'] = [];
            ksort($groups, SORT_NATURAL);
            foreach ($groups as $value => $group) $report['groups'][] = ['value' => (string)$value, 'summary' => self::finish($group)];
        }
        return $report;
    }

    private static function emptyTotals(): array
    {
        return ['objectives' => 0, 'measured' => 0, 'total' => 0, 'completed' => 0, 'sum' => 0];
    }

    private static function add(array &$totals, array $summary): void
    {
        $totals['objectives']++;
        $totals['total'] += $summary['total'];
        $totals['completed'] += $summary['completed'];
        if ($summary['progress'] !== null) {
            $totals['sum'] += $summary['progress'];
            $totals['measured']++;
        }
    }

    private static function finish(array $totals): array
    {
        $totals['progress'] = $totals['measured'] ? round($totals['sum'] / $totals['measured'], 2) : null;
        unset($totals['sum']);
        return $totals;
    }
}
