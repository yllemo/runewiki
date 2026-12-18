<?php
final class OkrView
{
    public static function overview(string $options, PageLoader $pages, bool $authenticated, ?Closure $canRead): string
    {
        $filters = [];
        foreach (explode('|', $options) as $option) {
            if ($option === '') continue;
            $pair = explode('=', $option, 2);
            if (count($pair) !== 2) return '<p>Ogiltigt OKR-filter.</p>';
            if (trim($pair[0]) === 'groupBy') {
                if (!in_array(trim($pair[1]), Okr::GROUPS, true)) return '<p>Ogiltig OKR-gruppering.</p>';
            } elseif (!isset(Okr::FILTERS[trim($pair[0])])) return '<p>Ogiltigt OKR-filter.</p>';
            $filters[trim($pair[0])] = trim($pair[1]);
        }
        $report = Okr::report($pages, static function ($rawId) use ($pages, $authenticated, $canRead) {
            $id = new PageId($rawId);
            if ($canRead && !$canRead($id)) return null;
            $page = $pages->load($id);
            if (!$page || !PageAccess::canReadRaw($page['raw'], $authenticated)) return null;
            return Okr::objective($page['meta'], $page['body'], $authenticated);
        }, $filters);
        return self::render($report);
    }

    private static function meter(array $summary): string
    {
        $value = $summary['progress'];
        if ($value === null) return '<span>Inga mätvärden</span>';
        return '<span class="okr-meter"><progress max="100" value="' . $value . '" aria-label="Måluppfyllelse"></progress> <strong>'
            . str_replace('.', ',', (string)$value) . ' %</strong></span>';
    }

    public static function summary(array $objective): string
    {
        $summary = $objective['summary'];
        $labels = array_filter([$objective['period'], $objective['team'], $objective['owner'], $objective['status']], 'strlen');
        return '<div class="okr-summary"><span><strong>OKR</strong> ' . Helpers::e(implode(' · ', $labels))
            . '</span><span>' . $summary['completed'] . ' av ' . $summary['total'] . ' nyckelresultat klara</span>'
            . self::meter($summary) . '</div>';
    }

    public static function render(array $report): string
    {
        $s = $report['summary'];
        if (!$s['objectives']) return '<p>Inga synliga OKR-mål matchar urvalet.</p>';
        $html = '<section class="okr-report" aria-label="OKR-översikt"><div class="okr-summary"><strong>'
            . $s['objectives'] . ' mål</strong><span>' . $s['completed'] . ' av ' . $s['total']
            . ' nyckelresultat klara</span><span>Snitt för ' . $s['measured'] . ' mätbara mål</span>' . self::meter($s) . '</div>';
        if (!empty($report['groups'])) {
            $html .= '<div style="overflow-x:auto"><table><thead><tr><th>' . Okr::FILTERS[$report['groupBy']]
                . '</th><th>Mål</th><th>Klara nyckelresultat</th><th>Måluppfyllelse</th></tr></thead><tbody>';
            foreach ($report['groups'] as $group) {
                $row = $group['summary'];
                $html .= '<tr><th scope="row">' . Helpers::e($group['value'] === '' ? 'Ej angivet' : $group['value'])
                    . '</th><td>' . $row['objectives'] . '</td><td>' . $row['completed'] . ' av ' . $row['total']
                    . '</td><td>' . self::meter($row) . '</td></tr>';
            }
            $html .= '</tbody></table></div>';
        }
        foreach ($report['objectives'] as $item) {
            $html .= '<article><a href="' . Helpers::e((new PageId($item['id']))->url()) . '"><strong>'
                . Helpers::e($item['title']) . '</strong></a>' . self::summary($item);
            if ($item['keyResults']) {
                $html .= '<details><summary>Visa nyckelresultat</summary><ul>';
                foreach ($item['keyResults'] as $kr) {
                    $values = isset($kr['target']) ? $kr['current'] . '/' . $kr['target'] : $kr['completed'] . '/' . $kr['total'];
                    $html .= '<li>' . Helpers::e($kr['title']) . ' (' . str_replace('.', ',', $values) . ') ' . self::meter($kr) . '</li>';
                }
                $html .= '</ul></details>';
            }
            $html .= '</article>';
        }
        return $html . '</section>';
    }
}
