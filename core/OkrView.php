<?php
final class OkrView
{
    public static function afterTitle(string $html, string $panel): string
    {
        $heading = strpos($html, '</h1>');
        return substr_replace($html, $panel, $heading === false ? 0 : $heading + 5, 0);
    }

    /** Mark source rows before parsing so identical labels and ordinary task lists stay distinct. */
    public static function markInputs(string $body, array $controls, array &$rows, bool $editable): string
    {
        $lines = explode("\n", str_replace(["\r\n", "\r"], "\n", ltrim($body)));
        $prefix = 'OKR' . bin2hex(random_bytes(12)) . 'R';
        foreach ($controls as $number => $control) {
            $token = $prefix . $number . 'Z';
            $value = $control['value'];
            $pattern = '~^( {0,3}[-*+]\s+)\[' . preg_quote($value, '~') . '\](?=\s)~';
            $lines[$number] = preg_replace($pattern, '$1' . $token, $lines[$number], 1, $count);
            if (!$count) continue;
            $rows[$token] = $control + ['number' => $number, 'editable' => $editable];
        }
        return implode("\n", $lines);
    }

    public static function resultRow(array $row, string $body): string
    {
        $name = Helpers::e($row['label']);
        $value = $row['value'];
        $editable = $row['editable'];
        $data = $editable ? ' data-okr-row="' . $row['number'] . '"' : '';
        $status = $editable ? '<small role="status"></small>' : '';
        $title = '<div class="okr-result-title">' . $body . '</div>';
        if (!str_contains($value, '/')) {
            $check = '<input type="checkbox" aria-label="' . $name . '" disabled' . ($value === ' ' ? '' : ' checked') . '>';
            return '<li class="okr-result okr-check"' . $data . '>' . $check . $title . $status . '</li>';
        }

        [$current, $target] = explode('/', $value);
        $values = '';
        foreach (['current' => ['Utfall', $current], 'target' => ['Mål', $target]] as $key => [$label, $number]) {
            $display = Helpers::e(str_replace('.', ',', $number));
            $values .= '<label><span>' . $label . '</span>' . ($editable
                ? '<input inputmode="decimal" name="' . $key . '" aria-label="' . $label . ' för ' . $name . '" value="' . $display . '"><strong class="okr-print-value">' . $display . '</strong>'
                : '<strong>' . $display . '</strong>') . '</label>';
        }
        $save = $editable ? '<button type="button" class="gbg-btn" disabled>Spara</button>' : '';
        return '<li class="okr-result okr-measure"><div class="okr-result-name">' . $title . self::meter($row) . '</div>'
            . '<div class="okr-metric"' . $data . '>' . $values . $save . $status . '</div></li>';
    }

    public static function overview(string $options, PageLoader $pages, bool $authenticated, ?Closure $canRead): string
    {
        $filters = [];
        $settings = ['view' => 'cards', 'summary' => 'true', 'details' => 'closed', 'sort' => 'id',
            'order' => 'asc', 'limit' => null, 'offset' => 0];
        $choices = [
            'view' => ['cards', 'summary', 'compact'],
            'summary' => ['true', 'false'],
            'details' => ['closed', 'open', 'hidden'],
            'sort' => ['id', 'title', 'progress', ...Okr::GROUPS],
            'order' => ['asc', 'desc'],
        ];
        foreach (explode('|', $options) as $option) {
            $option = trim($option);
            if ($option === '') continue;
            if (in_array($option, ['summary', 'compact'], true)) $option = 'view=' . $option;
            [$key, $value] = array_pad(array_map('trim', explode('=', $option, 2)), 2, null);
            if ($value === null) return '<p>Ange OKR-parametern som namn=värde.</p>';
            if (isset($choices[$key])) {
                if (!in_array($value, $choices[$key], true)) {
                    return '<p>För ' . $key . ' kan du välja ' . implode(', ', $choices[$key]) . '.</p>';
                }
                $settings[$key] = $value;
            } elseif ($key === 'offset' || $key === 'limit') {
                if (!preg_match('/^[0-9]{1,6}$/D', $value)) return '<p>Ange ' . $key . ' som ett heltal mellan 0 och 999999.</p>';
                $settings[$key] = (int)$value;
            } elseif ($key === 'groupBy' && !in_array($value, Okr::GROUPS, true)) {
                return '<p>För groupBy kan du välja ' . implode(', ', Okr::GROUPS) . '.</p>';
            } elseif ($key === 'groupBy' || isset(Okr::FILTERS[$key])) {
                $filters[$key] = $value;
            } else {
                return '<p>Ogiltig OKR-parameter: ' . Helpers::e($key) . '.</p>';
            }
        }
        $summaryOnly = $settings['view'] === 'summary' || $settings['limit'] === 0;
        $sorted = !$summaryOnly && ($settings['sort'] !== 'id' || $settings['order'] !== 'asc');
        $offset = $settings['offset'];
        $limit = $summaryOnly ? 0 : $settings['limit'];
        $report = Okr::report($pages, static function ($rawId) use ($pages, $authenticated, $canRead, $settings) {
            $id = new PageId($rawId);
            if ($canRead && !$canRead($id)) return null;
            $page = $pages->load($id);
            if (!$page || !PageAccess::canReadRaw($page['raw'], $authenticated)) return null;
            $item = Okr::objective($page['meta'], $page['body'], $authenticated);
            if ($item && ($settings['view'] !== 'cards' || $settings['details'] === 'hidden')) $item['keyResults'] = [];
            return $item;
        }, $filters, $sorted ? 0 : $offset, $sorted ? null : $limit);
        if ($sorted) {
            $key = $settings['sort'];
            $direction = $settings['order'] === 'desc' ? -1 : 1;
            usort($report['objectives'], static function ($a, $b) use ($key, $direction) {
                $left = $key === 'progress' ? $a['summary']['progress'] : $a[$key];
                $right = $key === 'progress' ? $b['summary']['progress'] : $b[$key];
                // Unmeasured objectives always follow measured ones, including descending sorts.
                if (($left === null) !== ($right === null)) return $left === null ? 1 : -1;
                $cmp = $key === 'progress' ? $left <=> $right : strcmp(mb_strtolower($left), mb_strtolower($right));
                return $cmp ? $direction * $cmp : strcmp($a['id'], $b['id']);
            });
            $report['objectives'] = array_slice($report['objectives'], $offset, $limit);
        }
        if ($summaryOnly) $settings['view'] = 'summary';
        return self::render($report, $settings);
    }

    public static function meter(array $summary): string
    {
        $value = $summary['progress'];
        if ($value === null) return '<span>Inga mätvärden</span>';
        return '<span class="okr-meter"><progress max="100" value="' . $value . '" aria-label="Måluppfyllelse"></progress> <strong>'
            . str_replace('.', ',', (string)$value) . ' %</strong></span>';
    }

    private static function score(array $summary, string $caption): string
    {
        $progress = $summary['progress'];
        $percent = $progress === null ? '–' : str_replace('.', ',', (string)$progress) . ' %';
        return '<div class="okr-score"><svg viewBox="0 0 48 48" aria-hidden="true" width="64" height="64">'
            . '<circle cx="24" cy="24" r="20"/><circle cx="24" cy="24" r="20" pathLength="100" stroke-dasharray="'
            . ($progress ?? 0) . ' 100"/></svg><div><span class="okr-caption">' . $caption . '</span>'
            . '<strong>' . $percent . '</strong><span class="okr-count">' . ($progress === null ? 'Inga mätvärden'
                : $summary['completed'] . ' av ' . $summary['total'] . ' nyckelresultat klara') . '</span></div></div>';
    }

    private static function metadata(array $objective): string
    {
        $fields = '';
        foreach (['period', 'team', 'owner', 'status'] as $key) {
            if ($objective[$key] === '') continue;
            $value = Helpers::e($objective[$key]);
            if ($key === 'status') $value = '<span class="okr-state">' . $value . '</span>';
            $fields .= '<div><dt>' . Okr::FILTERS[$key] . '</dt><dd>' . $value . '</dd></div>';
        }
        return $fields ? '<dl class="okr-meta">' . $fields . '</dl>' : '';
    }

    public static function actions(bool $closed): string
    {
        $state = $closed
            ? '<span>OKR avslutat</span><button type="button" data-okr-action="reopen">Öppna igen</button>'
            : '<button type="button" data-okr-action="close">Avsluta mål</button>';
        return '<div class="okr-actions">' . $state
            . '<button type="button" data-okr-action="remove">Ta bort OKR från artikeln</button>'
            . '<small role="status"></small></div>';
    }

    public static function summary(array $objective): string
    {
        return '<div class="okr-summary">' . self::score($objective['summary'], 'Måluppfyllelse')
            . self::metadata($objective) . '</div>';
    }

    public static function render(array $report, array $settings = []): string
    {
        $s = $report['summary'];
        if (!$s['objectives']) return '<p>Inga synliga OKR-mål matchar urvalet.</p>';
        $view = $settings['view'] ?? 'cards';
        $html = '<section class="okr-report" aria-label="OKR-översikt">';
        if ($view === 'summary' || ($settings['summary'] ?? 'true') === 'true') {
            $html .= '<div class="okr-summary">' . self::score($s, 'Genomsnittlig måluppfyllelse')
                . '<dl class="okr-meta"><div><dt>Antal mål</dt><dd>' . $s['objectives'] . '</dd></div>'
                . '<div><dt>Mätbara mål</dt><dd>' . $s['measured'] . '</dd></div></dl></div>';
        }
        if (!empty($report['groups'])) {
            $html .= '<div class="okr-groups"><table><thead><tr><th>' . Okr::FILTERS[$report['groupBy']]
                . '</th><th>Mål</th><th>Klara nyckelresultat</th><th>Måluppfyllelse</th></tr></thead><tbody>';
            foreach ($report['groups'] as $group) {
                $row = $group['summary'];
                $html .= '<tr><th scope="row">' . Helpers::e($group['value'] === '' ? 'Ej angivet' : $group['value'])
                    . '</th><td data-label="Mål">' . $row['objectives'] . '</td><td data-label="Klara nyckelresultat">' . $row['completed'] . ' av ' . $row['total']
                    . '</td><td data-label="Måluppfyllelse">' . self::meter($row) . '</td></tr>';
            }
            $html .= '</tbody></table></div>';
        }
        if ($view === 'summary') return $html . '</section>';
        $shown = count($report['objectives']);
        if (!$shown) return $html . '<p>Inga fler mål. Minska offset för att visa tidigare mål.</p></section>';
        if ($shown < $s['objectives']) {
            $offset = $settings['offset'] ?? 0;
            $range = $shown === 1 ? 'mål ' . ($offset + 1) : ($offset + 1) . '–' . ($offset + $shown);
            $html .= '<p class="gbg-hint">Visar ' . $range . ' av ' . $s['objectives'] . ($shown === 1 ? '' : ' mål') . '</p>';
        }
        if ($view === 'compact') $html .= '<ul class="okr-compact">';
        foreach ($report['objectives'] as $item) {
            if ($view === 'compact') {
                $html .= '<li><a href="' . Helpers::e((new PageId($item['id']))->url()) . '">' . Helpers::e($item['title'])
                    . '</a>' . self::meter($item['summary']) . '</li>';
                continue;
            }
            $html .= '<article class="okr-card"><div class="okr-card-head"><a href="' . Helpers::e((new PageId($item['id']))->url()) . '"><strong>'
                . Helpers::e($item['title']) . '</strong></a>' . self::meter($item['summary']) . '</div>' . self::metadata($item);
            if ($item['keyResults']) {
                $open = ($settings['details'] ?? 'closed') === 'open';
                $html .= $open ? '<details open><summary>Nyckelresultat</summary><ul>' : '<details><summary>Visa nyckelresultat</summary><ul>';
                foreach ($item['keyResults'] as $kr) {
                    $values = isset($kr['target']) ? $kr['current'] . '/' . $kr['target'] : $kr['completed'] . '/' . $kr['total'];
                    $html .= '<li><span>' . Helpers::e($kr['title']) . ' (' . str_replace('.', ',', $values) . ')</span> ' . self::meter($kr) . '</li>';
                }
                $html .= '</ul></details>';
            }
            $html .= '</article>';
        }
        return $html . ($view === 'compact' ? '</ul>' : '') . '</section>';
    }
}
