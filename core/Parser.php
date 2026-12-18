<?php
/**
 * core/Parser.php
 *
 * Markdown- och wikisyntax-parser. Hanterar:
 *
 *   # rubrik, **fet**, *kursiv*, `kod`, ```kodblock```, listor, citat
 *
 *   [[namespace:page]]             DokuWiki-stil wikilänk
 *   [[namespace/page]]             slash-stil (normaliseras till kolon)
 *   [[namespace:page|Etikett]]     wikilänk med etikett
 *   [[wp>Sidnamn]]                 interwiki-länk (config/interwiki.php)
 *   [[https://example.com]]        absolut URL i wiki-syntax
 *
 *   [text](/namespace/page)        intern Markdown-länk (kollar om sidan finns)
 *   [text](namespace:page)         intern Markdown-länk med kolon-ID
 *   [text](https://example.com)    extern Markdown-länk
 *
 *   {{namespace:bild.png}}         media-embed
 *   {{namespace:bild.png|Alt}}
 *
 * Wikilänkar till sidor som inte finns pekar mot ?do=edit och får
 * CSS-klassen "wikilink-new" (röd, streckad) — precis som DokuWiki.
 */

class Parser
{
    public const VERSION = '28';
    private const CALLOUTS = [
        'simple' => '', 'info' => 'Information', 'note' => 'Notering',
        'tip' => 'Tips', 'important' => 'Viktigt', 'warning' => 'Varning',
        'danger' => 'Varning', 'caution' => 'Varning', 'help' => 'Hjälp',
        'download' => 'Nedladdning', 'todo' => 'Att göra', 'success' => 'Klart',
        'tldr' => 'TLDR – summering', 'taxonomi' => 'Taxonomi', 'taxonomy' => 'Taxonomi', 'table' => 'Tabell',
    ];
    private array $tableViews = [];
    private array $exportTables = [];
    private array $exportTaxonomies = [];
    private array $interwiki;
    private ?PageLoader $pageLoader;
    private ?PluginManager $plugins;
    private array $codeBlocks = [];
    private array $headingIds = [];
    private bool $headingLinks = true;

    public function __construct(array $interwiki = [], ?PageLoader $pageLoader = null, ?PluginManager $plugins = null, private ?Closure $canReadPage = null, private ?Closure $isAuthenticated = null)
    {
        $this->interwiki  = $interwiki;
        $this->pageLoader = $pageLoader;
        $this->plugins    = $plugins;
    }

    private array $okrRows = [];

    public function toHtml(string $markdown, bool $headingLinks = true, array $okrRows = []): string
    {
        $this->okrRows = $okrRows;
        $this->headingLinks = $headingLinks;
        $this->codeBlocks = [];
        $this->headingIds = [];

        $markdown = str_replace(["\r\n", "\r"], "\n", $markdown);
        $markdown = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $markdown);
        $markdown = $this->extractFencedCode($markdown);
        $this->tableViews = [];
        $visibleSettings = $this->filterAuthBlocks($markdown);
        preg_match_all('/<!--runewiki-table-view (.*?)-->/s', $visibleSettings, $settings);
        foreach ($settings[1] as $setting) {
            $saved = json_decode($setting, true);
            if (is_array($saved) && is_string($saved['table'] ?? null) && is_array($saved['view'] ?? null)) $this->tableViews[$saved['table']] = $saved['view'];
        }
        // Author notes are invisible in rendered Markdown; code examples stay literal.
        $markdown = preg_replace_callback('/`[^`\n]+`|<!--.*?(?:-->|\z)/s',
            fn ($m) => str_starts_with($m[0], '<!--') ? '' : $m[0], $markdown);
        $markdown = $this->filterAuthBlocks($markdown);

        $this->exportTables = []; $this->exportTaxonomies = [];
        try {
            foreach (MarkdownTable::extract($markdown) as $table) {
                $key = hash('sha256', serialize([$table['columns'], $table['rows']]));
                $this->exportTables[$key][] = $table['name'] ?? (string)$table['index'];
            }
        } catch (InvalidArgumentException) {}
        try {
            foreach (Taxonomy::blocks($markdown) as $index => $block) {
                $key = hash('sha256', serialize(Taxonomy::parse($block['body'])));
                $this->exportTaxonomies[$key][] = (string)($index + 1);
            }
        } catch (InvalidArgumentException) {}
        $result = $this->renderBlocks($markdown);
        if ($okrRows) {
            $result = strtr($result, array_map(static fn($row) => '[' . $row['value'] . ']', $okrRows));
            $this->okrRows = [];
        }
        $result = $this->restoreCodeBlocks($result);

        if ($this->plugins) {
            $ctx    = $this->plugins->trigger('after_parse', ['html' => $result, 'markdown' => $markdown]);
            $result = $ctx['html'] ?? $result;
        }

        return $result;
    }

    // ── Block-nivå ────────────────────────────────────────────────────────────

    /** Auth markers occupy their own lines; fenced examples remain literal. */
    private function filterAuthBlocks(string $markdown): string
    {
        $authenticated = $this->isAuthenticated !== null && ($this->isAuthenticated)();
        return MarkdownVisibility::filter($markdown, $authenticated);
    }

    private function extractFencedCode(string $md): string
    {
        return preg_replace_callback('/^ {0,3}(`{3,}|~{3,})([^\n]*)\n(.*?)\n {0,3}\1[ \t]*(?=\n|$)/ms', function ($m) {
            $token = "\x01CODEBLOCK" . count($this->codeBlocks) . "\x01";
            $lang  = Helpers::e(preg_split('/\s+/', trim($m[2]))[0]);
            $code  = Helpers::e($m[3]);
            if (strtolower($lang) === 'svg') {
                try {
                    $source = SvgDocument::validate($m[3]);
                    $this->codeBlocks[] = '<figure class="wiki-svg"><img class="gbg-lightbox-img" src="data:image/svg+xml;base64,' . base64_encode($source) . '" alt="SVG-diagram" loading="lazy"></figure>';
                    return "\n\n" . $token . "\n\n";
                } catch (RuntimeException) { /* Invalid/active SVG stays escaped code. */ }
            }
            $this->codeBlocks[] = '<pre><code' . ($lang ? ' class="language-' . $lang . '"' : '') . '>' . $code . '</code></pre>';
            return "\n\n" . $token . "\n\n";
        }, $md);
    }

    private function restoreCodeBlocks(string $html): string
    {
        foreach ($this->codeBlocks as $i => $codeHtml) {
            $html = str_replace("\x01CODEBLOCK{$i}\x01", $codeHtml, $html);
        }
        return $html;
    }

    /** Parse blocks line by line, including adjacent blocks and nested lists. */
    private function renderBlocks(string $markdown): string
    {
        $lines = explode("\n", trim($markdown, "\n"));
        $html = [];
        for ($i = 0, $count = count($lines); $i < $count;) {
            $line = $lines[$i];
            if (trim($line) === '') { $i++; continue; }
            if ($this->pageLoader && preg_match('/^ {0,3}\{\{okr(\|[^{}]*)?\}\}[ \t]*$/', $line, $okr)) {
                $html[] = OkrView::overview($okr[1] ?? '', $this->pageLoader,
                    $this->isAuthenticated !== null && ($this->isAuthenticated)(), $this->canReadPage);
                $i++; continue;
            }
            if (preg_match('/^ {0,3}\{\{tag-\[([^\]\r\n]+)\](?:#([0-9]+))?((?:\|(?:list|numbered|compact|cards|noheading))*)\}\}[ \t]*$/u', $line, $tagged)) {
                $tag = trim($tagged[1]);
                $limit = max(1, min(100, (int)(($tagged[2] ?? '') !== '' ? $tagged[2] : 10)));
                $items = $tag === '' ? [] : ($this->pageLoader?->recent($limit, $this->isAuthenticated !== null && ($this->isAuthenticated)(), $tag) ?? []);
                $html[] = $this->renderPageList($items, 'Sidor med taggen ' . $tag, $tagged[3] ?? '', true);
                $i++; continue;
            }
            if (preg_match('/^ {0,3}\{\{recent(?:#([0-9]+))?((?:\|(?:list|numbered|compact|cards|noheading))*)\}\}[ \t]*$/', $line, $recent)) {
                $limit = max(1, min(100, (int)(($recent[1] ?? '') !== '' ? $recent[1] : 10)));
                $items = $this->pageLoader?->recent($limit, $this->isAuthenticated !== null && ($this->isAuthenticated)()) ?? [];
                $html[] = $this->renderPageList($items, 'Senast ändrat', $recent[2] ?? '');
                $i++; continue;
            }

            if (preg_match('/^ {0,3}\{\{iframe:([^|{}]+)(?:\|([^|{}]*))?(?:\|(\d+))?\}\}[ \t]*$/', $line, $frame)) {
                $url = trim($frame[1]);
                $absolute = filter_var($url, FILTER_VALIDATE_URL) && in_array(strtolower(parse_url($url, PHP_URL_SCHEME) ?? ''), ['http', 'https'], true);
                $relative = preg_match('~^/(?!/)[^\\\\\s<>]*$~', $url);
                if (($absolute || $relative) && !preg_match('/[\x00-\x20\\\\]/', $url)) {
                    $title = trim($frame[2] ?? '') ?: 'Inbäddad sida';
                    $height = max(200, min(1600, (int) ($frame[3] ?? 600)));
                    $html[] = '<figure class="wiki-embed"><iframe src="' . Helpers::e($url) . '" title="' . Helpers::e($title)
                        . '" height="' . $height . '" loading="lazy" sandbox="allow-scripts allow-forms allow-popups allow-popups-to-escape-sandbox" referrerpolicy="strict-origin-when-cross-origin"></iframe>'
                        . '<figcaption><a href="' . Helpers::e($url) . '" target="_blank" rel="noopener noreferrer" data-new-tab="true">'
                        . Helpers::e($title) . ' — öppna i ny flik ↗</a></figcaption></figure>';
                    $i++; continue;
                }
            }
            if (preg_match('/^\x01CODEBLOCK\d+\x01$/', trim($line))) {
                $html[] = trim($line); $i++; continue;
            }
            $callout = $this->calloutOpening($line);
            if ($callout !== null) {
                $depth = 1;
                for ($end = $i + 1; $end < $count; $end++) {
                    if ($this->calloutOpening($lines[$end]) !== null) $depth++;
                    elseif (preg_match('/^ {0,3}:::[ \t]*$/', $lines[$end]) && --$depth === 0) break;
                }
                // Leave an unclosed container as text instead of swallowing the page.
                if ($end < $count) {
                    $html[] = $this->renderCallout($callout['type'], $callout['title'], implode("\n", array_slice($lines, $i + 1, $end - $i - 1)));
                    $i = $end + 1;
                    continue;
                }
            }
            if (preg_match('/^ {0,3}(#{1,6})\s+(.+?)\s*#*$/', $line, $m)) {
                $level = strlen($m[1]);
                $content = $this->inline($m[2]);
                $text = html_entity_decode(strip_tags($content), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $slug = trim(preg_replace('/[^\pL\pN_-]+/u', '-', mb_strtolower($text, 'UTF-8')), '-') ?: 'rubrik';
                $anchor = $slug;
                for ($suffix = 2; isset($this->headingIds[$anchor]); $suffix++) $anchor = $slug . '-' . $suffix;
                $this->headingIds[$anchor] = true;
                $html[] = "<h{$level} id=\"" . Helpers::e($anchor) . '" class="wiki-heading">' . $content
                    . ($this->headingLinks ? '<a class="wiki-heading-anchor" href="#' . rawurlencode($anchor) . '" aria-label="' . Helpers::e('Länk till rubriken: ' . $text)
                    . '" title="Länk till denna rubrik"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M10 13a5 5 0 0 0 7 0l3-3a5 5 0 0 0-7-7l-2 2M14 11a5 5 0 0 0-7 0l-3 3a5 5 0 0 0 7 7l2-2"/></svg></a>' : '') . "</h{$level}>";
                $i++; continue;
            }
            if (preg_match('/^ {0,3}(?:(?:\*\s*){3,}|(?:-\s*){3,}|(?:_\s*){3,})$/', $line)) {
                $html[] = '<hr>'; $i++; continue;
            }
            if (isset($lines[$i + 1]) && str_contains($line, '|') && ($align = $this->tableAlignment($lines[$i + 1])) !== null
                && count($this->tableCells($line)) === count($align)) {
                $row = function (string $text, string $tag) use ($align): string {
                    $cells = $this->tableCells($text);
                    $out = '<tr>';
                    foreach ($align as $n => $alignment) {
                        $out .= '<' . $tag . ($tag === 'th' ? ' scope="col"' : '') . ' class="md-align-' . $alignment . '">'
                            . $this->inline($cells[$n] ?? '') . '</' . $tag . '>';
                    }
                    return $out . '</tr>';
                };
                $exportColumns = $this->tableCells($line); $exportRows = [];
                $tableSource = [$line, $lines[$i + 1]];
                $table = '<div class="md-table-scroll" role="region" aria-label="Tabell" tabindex="0"><table><thead>' . $row($line, 'th') . '</thead><tbody>';
                $i += 2;
                while ($i < $count && trim($lines[$i]) !== '' && str_contains($lines[$i], '|')) {
                    $tableSource[] = $lines[$i];
                    $exportRows[] = array_slice(array_pad($this->tableCells($lines[$i]), count($align), ''), 0, count($align));
                    $table .= $row($lines[$i++], 'td');
                }
                $key = hash('sha256', serialize([$exportColumns, $exportRows]));
                if (!empty($this->exportTables[$key])) $table = str_replace('<div class="md-table-scroll"', '<div data-export-table="' . Helpers::e(array_shift($this->exportTables[$key])) . '" class="md-table-scroll"', $table);
                $savedView = $this->tableViews[TableViewDocument::key(implode("\n", $tableSource))] ?? [];
                try { $savedView = TableViewDocument::validate($savedView, count($align)); }
                catch (InvalidArgumentException) { $savedView = TableViewDocument::validate([], count($align)); }
                $table = '<div data-table-cells="' . Helpers::e(json_encode(['columns' => $exportColumns, 'rows' => $exportRows], JSON_THROW_ON_ERROR)) . '" ' . substr($table, 5);
                $table = '<div data-table-key="' . TableViewDocument::key(implode("\n", $tableSource)) . '" data-table-view="' . Helpers::e(json_encode($savedView, JSON_THROW_ON_ERROR)) . '" ' . substr($table, 5);
                $table = '<div data-table-source="' . Helpers::e(implode("\n", $tableSource)) . '" ' . substr($table, 5);
                $html[] = $table . '</tbody></table></div>';
                continue;
            }
            if (preg_match('/^ {0,3}> ?/', $line)) {
                $quote = [];
                while ($i < $count && preg_match('/^ {0,3}> ?(.*)$/', $lines[$i], $m)) {
                    $quote[] = $m[1]; $i++;
                }
                if (preg_match('/^\[!([a-z]+)\](?:[ \t]+(.*))?$/i', $quote[0], $alert) && array_key_exists(strtolower($alert[1]), self::CALLOUTS)) {
                    array_shift($quote);
                    $html[] = $this->renderCallout(strtolower($alert[1]), $alert[2] ?? '', $this->extractFencedCode(implode("\n", $quote)));
                } else {
                    $html[] = '<blockquote>' . $this->renderBlocks(implode("\n", $quote)) . '</blockquote>';
                }
                continue;
            }
            if (preg_match('/^( *)([-+*]|\d+[.)])\s+(.*)$/', $line, $m)) {
                $indent = strlen($m[1]);
                $ordered = ctype_digit($m[2][0]);
                $tag = $ordered ? 'ol' : 'ul';
                $list = '<' . $tag . ($ordered && (int) $m[2] !== 1 ? ' start="' . (int) $m[2] . '"' : '') . '>';
                while ($i < $count && preg_match('/^( *)([-+*]|\d+[.)])\s+(.*)$/', $lines[$i], $m)
                    && strlen($m[1]) === $indent && ctype_digit($m[2][0]) === $ordered) {
                    $contentIndent = strpos($lines[$i], $m[3], $indent + strlen($m[2]));
                    $item = [$m[3]];
                    $i++;
                    while ($i < $count) {
                        if (trim($lines[$i]) === '') {
                            if (isset($lines[$i + 1]) && strlen($lines[$i + 1]) - strlen(ltrim($lines[$i + 1], ' ')) > $indent) {
                                $item[] = ''; $i++; continue;
                            }
                            break;
                        }
                        $leading = strlen($lines[$i]) - strlen(ltrim($lines[$i], ' '));
                        if ($leading <= $indent) break;
                        $item[] = substr($lines[$i++], min($leading, $contentIndent));
                    }
                    $okr = null;
                    if ($this->okrRows && preg_match('/^(OKR[a-f0-9]+R\d+Z)\s+/', $item[0], $marker)) {
                        $okr = $this->okrRows[$marker[1]] ?? null;
                        if ($okr) $item[0] = substr($item[0], strlen($marker[0]));
                    }
                    $task = !$okr && preg_match('/^\[([ xX])\]\s+(.*)$/', $item[0], $check);
                    if ($task) $item[0] = $check[2];
                    $body = $this->renderBlocks(implode("\n", $item));
                    $body = preg_replace('/^<p>(.*?)<\/p>/s', '$1', $body);
                    if ($okr) {
                        $list .= OkrView::resultRow($okr, $body);
                        continue;
                    }
                    $list .= '<li' . ($task ? ' class="md-task"' : '') . '>'
                        . ($task ? '<input type="checkbox" disabled aria-label="' . ($check[1] === ' ' ? 'Ej klar' : 'Klar') . '"' . ($check[1] !== ' ' ? ' checked' : '') . '> ' : '')
                        . $body . '</li>';
                }
                $html[] = $list . '</' . $tag . '>';
                continue;
            }
            if (isset($lines[$i + 1]) && preg_match('/^ {0,3}(=+|-+)\s*$/', $lines[$i + 1], $m)) {
                $level = $m[1][0] === '=' ? 1 : 2;
                $html[] = "<h{$level}>" . $this->inline($line) . "</h{$level}>";
                $i += 2; continue;
            }
            $paragraph = [$line]; $i++;
            while ($i < $count && trim($lines[$i]) !== '' && !$this->startsBlock($lines, $i)) {
                $paragraph[] = $lines[$i++];
            }
            $html[] = '<p>' . $this->inline(implode("\n", $paragraph)) . '</p>';
        }
        return implode("\n", $html);
    }

    private function renderPageList(array $items, string $title, string $flags, bool $tagged = false): string
    {
        $options = explode('|', $flags);
        $style = 'list';
        foreach ($options as $option) if (in_array($option, ['list', 'numbered', 'compact', 'cards'], true)) $style = $option;
        $title = Helpers::e($title);
        $listTag = $style === 'numbered' ? 'ol' : 'ul';
        $html = '<section class="wiki-recent wiki-page-list--' . $style . ($tagged ? ' wiki-tag-pages' : '') . '" aria-label="' . $title . '">';
        if (!in_array('noheading', $options, true)) $html .= '<h2>' . $title . '</h2>';
        if (!$items) return $html . '<p>Inga sidor att visa.</p></section>';
        $html .= '<' . $listTag . '>';
        foreach ($items as $item) $html .= '<li><a href="' . Helpers::e($item['url']) . '">' . Helpers::e($item['title']) . '</a></li>';
        return $html . '</' . $listTag . '></section>';
    }

    private function startsBlock(array $lines, int $i): bool
    {
        if ($this->pageLoader && preg_match('/^ {0,3}\{\{okr(\|[^{}]*)?\}\}[ \t]*$/', $lines[$i])) return true;
        if (preg_match('/^ {0,3}\{\{tag-\[([^\]\r\n]+)\](?:#[0-9]+)?(?:\|(?:list|numbered|compact|cards|noheading))*\}\}[ \t]*$/u', $lines[$i])) return true;
        if (preg_match('/^ {0,3}\{\{recent(?:#[0-9]+)?(?:\|(?:list|numbered|compact|cards|noheading))*\}\}[ \t]*$/', $lines[$i])) return true;
        return $this->calloutOpening($lines[$i]) !== null
            || preg_match('/^ {0,3}\{\{iframe:/', $lines[$i])
            || preg_match('/^\s*(?:#{1,6}\s|>|[-+*]\s|\d+[.)]\s|\x01CODEBLOCK|(?:-\s*){3,}$|(?:\*\s*){3,}$|(?:_\s*){3,}$)/', $lines[$i])
            || (isset($lines[$i + 1]) && ((str_contains($lines[$i], '|') && $this->tableAlignment($lines[$i + 1]) !== null)
                || preg_match('/^ {0,3}(?:=+|-+)\s*$/', $lines[$i + 1])));
    }

    private function calloutOpening(string $line): ?array
    {
        if (!preg_match('/^ {0,3}:::[ \t]*([a-z]+)(?:[ \t]+(.*))?[ \t]*$/i', $line, $match)) return null;
        $type = strtolower($match[1]);
        return array_key_exists($type, self::CALLOUTS) ? ['type' => $type, 'title' => trim($match[2] ?? '')] : null;
    }

    private function renderCallout(string $type, string $title, string $body): string
    {
        if ($type === 'table') {
            try {
                MarkdownTable::extract(":::table " . $title . "\n" . $body . "\n:::");
                $body = preg_replace('/\n[ \t]*\n+/', "\n", $body);
                return '<section class="wiki-named-table" aria-label="' . Helpers::e($title) . '"><p class="gbg-hint">' . Helpers::e($title) . '</p>' . $this->renderBlocks($body) . '</section>';
            } catch (InvalidArgumentException $e) { return '<p>' . Helpers::e($e->getMessage()) . '</p><pre>' . Helpers::e($body) . '</pre>'; }
        }
        if (in_array($type, ['taxonomi', 'taxonomy'], true)) {
            try {
                $flat = Taxonomy::parse($body);
                $key = hash('sha256', serialize($flat));
                $export = !empty($this->exportTaxonomies[$key]) ? ' data-export-taxonomy="' . array_shift($this->exportTaxonomies[$key]) . '"' : '';
                return TaxonomyView::render($flat, Taxonomy::settings($title), $export);
            } catch (InvalidArgumentException $e) {
                return '<aside class="md-callout"><p>' . Helpers::e($e->getMessage()) . '</p><pre>' . Helpers::e($body) . '</pre></aside>';
            }
        }
        $title = $title !== '' ? $title : self::CALLOUTS[$type];
        return '<aside class="md-callout md-callout-' . $type . '">'
            . ($title !== '' ? '<p class="md-callout-title">' . $this->inline($title) . '</p>' : '')
            . '<div class="md-callout-body">' . $this->renderBlocks($body) . '</div></aside>';
    }

    private function tableCells(string $line): array { return MarkdownTable::cells($line); }
    private function tableAlignment(string $line): ?array { return MarkdownTable::alignment($line); }

    // ── Inline-nivå ───────────────────────────────────────────────────────────

    private function inline(string $text): string
    {
        // Varje igenkänt mönster tokeniseras → säker HTML genereras direkt.
        // Återstående klartext escapes med htmlspecialchars (skyddar mot XSS).
        $safe = [];
        $tok  = function (string $html) use (&$safe): string {
            $key        = "\x03" . count($safe) . "\x03";
            $safe[$key] = $html;
            return $key;
        };

        // Inline-kod `...`
        $text = preg_replace_callback('/`([^`]+)`/', fn ($m) =>
            $tok('<code>' . Helpers::e($m[1]) . '</code>'), $text);

        $text = preg_replace_callback('/\\\\([\\\\`*_{}\[\]()#+.!|>~-])/', fn ($m) => $tok(Helpers::e($m[1])), $text);

        // Standard Markdown images use the same lightbox as wiki media embeds.
        $text = preg_replace_callback('/!\[([^\]\x03]*)\]\(([^()\s"\x03]+)(?:\s+"([^"\x03]*)")?\)/', function ($m) use ($tok) {
            $url = $m[2];
            [$url, $size] = $this->imageSize($url);
            if (preg_match('/^[a-z][a-z0-9+.-]*:/i', $url) && !preg_match('#^https?://#i', $url)) return $tok(Helpers::e($m[0]));
            return $tok('<img class="gbg-lightbox-img" src="' . Helpers::e($url) . '" alt="' . Helpers::e($m[1]) . '" loading="lazy"'
                . $size . (isset($m[3]) ? ' title="' . Helpers::e($m[3]) . '"' : '') . '>');
        }, $text);

        // Button links: explicit labels and a fixed palette; never accept executable URLs.
        $text = preg_replace_callback('/\{\{button:([^{}|\x03]+)\|([^{}|\x03]+)(?:\|([^{}|\x03]+))?\}\}/', function ($m) use ($tok) {
            $url = trim($m[1]);
            $label = trim($m[2]);
            $color = trim($m[3] ?? 'blue');
            $external = filter_var($url, FILTER_VALIDATE_URL) && preg_match('~^https?://~i', $url);
            $internal = preg_match('~^/(?!/)[^\\\\\s<>]*$~', $url);
            if ((!$external && !$internal) || preg_match('/[\x00-\x20\x7f\\\\]/', $url) || $label === ''
                || !in_array($color, ['blue', 'green', 'red', 'purple', 'gray'], true)) return $tok(Helpers::e($m[0]));
            return $tok('<a class="wiki-button wiki-button--' . $color . '" href="' . Helpers::e($url)
                . '" target="_blank" rel="noopener noreferrer" title="Öppnas i ny flik">' . Helpers::e($label) . '</a>');
        }, $text);

        // Media-embed {{id}} eller {{id|Alt}}
        $text = preg_replace_callback('/\{\{([^{}|\x03]+)(?:\|([^{}\x03]+))?\}\}/', fn ($m) =>
            $tok($this->renderMedia(trim($m[1]), isset($m[2]) ? trim($m[2]) : null)), $text);

        // Wiki-/interwiki-länkar [[...]]
        $text = preg_replace_callback('/\[\[([^\[\]\x03]+)\]\]/', fn ($m) =>
            $tok($this->renderWikiLink(trim($m[1]))), $text);

        // Markdown-länk [text](url)
        $text = preg_replace_callback('/\[([^\[\]]+)\]\(([^()\s"\x03]+)(?:\s+"[^"\x03]*")?\)/', fn ($m) =>
            $tok($this->renderMarkdownLink($m[1], $m[2])), $text);

        // Tokens protect code/HTML while allowing emphasis around links and code.
        $text = htmlspecialchars($text, ENT_NOQUOTES, 'UTF-8');
        $text = preg_replace('/\*\*\*(.+?)\*\*\*/s', '<strong><em>$1</em></strong>', $text);
        $text = preg_replace('/\*\*(.+?)\*\*/s', '<strong>$1</strong>', $text);
        $text = preg_replace('/(?<!\w)__(.+?)__(?!\w)/s', '<strong>$1</strong>', $text);
        $text = preg_replace('/~~(.+?)~~/s', '<del>$1</del>', $text);
        $text = preg_replace('/(?<!\*)\*(?!\*)(.+?)(?<!\*)\*(?!\*)/s', '<em>$1</em>', $text);
        $text = preg_replace('/(?<!\w)_(?!_)(.+?)(?<!_)_(?!\w)/s', '<em>$1</em>', $text);
        // Later tokens may contain earlier ones (e.g. inline code in link labels).
        foreach (array_reverse($safe, true) as $key => $html) $text = str_replace($key, $html, $text);
        return nl2br(trim($text));
    }

    // ── Länk-renderers ────────────────────────────────────────────────────────

    /**
     * Renderar [[...]] — DokuWiki-stil wikilänk, interwiki eller absolut URL.
     */
    private function renderWikiLink(string $inner): string
    {
        $label = null;
        if (str_contains($inner, '|')) {
            [$inner, $label] = array_map('trim', explode('|', $inner, 2));
            $label = html_entity_decode($label, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }

        // Absolut URL inuti [[ ]]
        if (preg_match('#^https?://#i', $inner)) {
            $text = $label ?? $inner;
            return '<a href="' . Helpers::e($inner) . '" rel="noopener noreferrer">' . Helpers::e($text) . '</a>';
        }

        // Interwiki: shortcut>referens, t.ex. [[wp>Göteborg]]
        if (preg_match('/^([a-zA-Z0-9_]+)>(.+)$/', $inner, $m)) {
            return $this->renderInterwikiLink($m[1], $m[2], $label);
        }

        // Normalisera snedstreck → kolon ([[namespace/page]] → namespace:page)
        [$inner, $fragment] = array_pad(explode('#', $inner, 2), 2, null);
        if ($inner === '' && $fragment !== null) return '<a href="#' . Helpers::e(rawurlencode(rawurldecode($fragment))) . '">' . Helpers::e($label ?? rawurldecode($fragment)) . '</a>';
        $inner = str_replace('/', ':', trim($inner, '/:'));

        try {
            $pageId = new PageId($inner);
        } catch (\Throwable) {
            return Helpers::e($inner);
        }

        return $this->renderPageLink($pageId, $label, $fragment);
    }

    /**
     * Renderar [text](url) — extern länk, intern wiki-länk eller ankare.
     */
    private function renderMarkdownLink(string $text, string $href): string
    {
        // Ankarlänk
        if (str_starts_with($href, '#')) {
            return '<a href="' . Helpers::e($href) . '">' . Helpers::e($text) . '</a>';
        }

        // Extern URL
        if (preg_match('#^(https?|ftp|mailto):#i', $href) || str_starts_with($href, '//')) {
            return '<a href="' . Helpers::e($href) . '" rel="noopener noreferrer">' . Helpers::e($text) . '</a>';
        }

        // Intern länk → försök mappa till wiki-sida
        [$href, $fragment] = array_pad(explode('#', $href, 2), 2, null);
        $pageId = $this->hrefToPageId($href);
        if ($pageId) {
            return $this->renderPageLink($pageId, $text, $fragment);
        }

        // Övriga relativa sökvägar
        return '<a href="' . Helpers::e($href . ($fragment !== null ? '#' . $fragment : '')) . '">' . Helpers::e($text) . '</a>';
    }

    /**
     * Gemensam renderer: slår upp om sidan finns och väljer rätt klass/URL.
     */
    private function renderPageLink(PageId $pageId, ?string $label, ?string $fragment = null): string
    {
        $exists = $this->pageLoader ? $this->pageLoader->linkExists($pageId) : true;
        $readable = (!$this->pageLoader || $this->pageLoader->exists($pageId))
            && (!$this->canReadPage || ($this->canReadPage)($pageId));
        $locked = $exists && !$readable;
        $class  = $exists ? 'wikilink-exists' . ($locked ? ' wikilink-locked' : '') : 'wikilink-new';
        $href   = $exists ? $pageId->url() : $pageId->editUrl();
        if ($fragment !== null) $href .= '#' . rawurlencode(rawurldecode($fragment));
        $text   = $label ?? $pageId->title();
        if ($label === null && $exists && $this->pageLoader && $readable) {
            $text = $this->pageLoader->load($pageId)['title'] ?? $text;
        }
        $title  = $exists ? $pageId->id() : $pageId->id() . ' (skapa sida)';
        $notice = $this->isAuthenticated && ($this->isAuthenticated)() ? 'Behörighet krävs' : 'Inloggning krävs';
        if ($locked) $title .= ' (' . $notice . ')';
        $icon = $locked ? ' <svg class="wikilink-lock" viewBox="0 0 24 24" aria-hidden="true"><rect x="5" y="10" width="14" height="11" rx="2"/><path d="M8 10V7a4 4 0 0 1 8 0v3"/></svg>' : '';

        return '<a class="' . $class . '" href="' . Helpers::e($href) . '" title="' . Helpers::e($title) . '"'
            . ($locked ? ' aria-label="' . Helpers::e($text . ' – ' . $notice) . '"' : '') . '>'
            . Helpers::e($text) . $icon . '</a>';
    }

    /**
     * Konverterar en href till PageId om det ser ut som en intern wiki-sida.
     * /namespace/page  → namespace:page
     * namespace:page   → namespace:page
     * page             → page
     */
    private function hrefToPageId(string $href): ?PageId
    {
        // /namespace/page
        if (str_starts_with($href, '/') && strlen($href) > 1) {
            $path = trim(rawurldecode($href), '/');
            try { return new PageId(str_replace('/', ':', $path)); } catch (\Throwable) { return null; }
        }

        // namespace:page eller enstaka sidnamn (inga snedstreck, inget protokoll)
        if (!str_contains($href, '/') && preg_match('/^[\pL\pN][\pL\pN_\-.:]*$/u', $href)) {
            try { return new PageId($href); } catch (\Throwable) { return null; }
        }

        return null;
    }

    private function renderInterwikiLink(string $shortcut, string $reference, ?string $label): string
    {
        if (!isset($this->interwiki[$shortcut])) {
            return Helpers::e("[[{$shortcut}>{$reference}]]");
        }
        $href = str_replace('%s', rawurlencode(str_replace(' ', '_', $reference)), $this->interwiki[$shortcut]);
        $text = $label ?? ($shortcut . ':' . $reference);

        return '<a class="interwiki interwiki-' . Helpers::e($shortcut) . '" href="' . Helpers::e($href)
            . '" rel="nofollow noopener" title="' . Helpers::e($href) . '">' . Helpers::e($text) . '</a>';
    }

    /** Only a complete numeric size query is syntax; ordinary URL queries stay intact. */
    private function imageSize(string $source): array
    {
        if (!preg_match('/\?([1-9][0-9]{0,3})(?:x([1-9][0-9]{0,3}))?$/D', $source, $match)) return [$source, ''];
        $width = (int) $match[1];
        $attributes = ' width="' . $width . '"';
        $style = 'width:' . $width . 'px;max-width:100%;height:auto';
        if (isset($match[2])) {
            $height = (int) $match[2];
            $attributes .= ' height="' . $height . '"';
            $style .= ';aspect-ratio:' . $width . '/' . $height . ';object-fit:contain';
        }
        return [substr($source, 0, -strlen($match[0])), $attributes . ' style="' . $style . '"'];
    }

    private function renderMedia(string $id, ?string $alt): string
    {
        [$id, $size] = $this->imageSize($id);
        try {
            $mediaId = new MediaId($id);
        } catch (\Throwable) {
            return Helpers::e("{{{$id}}}");
        }

        $altText = $alt ?? $mediaId->filename();

        if ($mediaId->isImage()) {
            // .gbg-lightbox-img styr theme.js/style.css lightbox (se
            // assets/js/theme.js) — bara embeddade bilder ska öppnas i en
            // lightbox vid klick, inte t.ex. header-loggan.
            return '<img class="gbg-lightbox-img" src="' . Helpers::e($mediaId->url()) . '" alt="' . Helpers::e($altText) . '" loading="lazy"' . $size . '>';
        }

        return '<a class="media-download" href="' . Helpers::e($mediaId->url()) . '">' . Helpers::e($altText) . '</a>';
    }
}
