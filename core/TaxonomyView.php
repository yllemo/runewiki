<?php
/** Escaped taxonomy presentation; view preferences never change export data. */
class TaxonomyView
{
    public static function render(array $flat, array $settings, string $export): string
    {
        $e = fn($value) => Helpers::e($value);
        $term = static function ($node) use ($e): string {
            return '<span class="taxonomy-label">' . $e($node['label']) . '</span>'
                . ($node['synonyms'] ? '<span class="taxonomy-synonyms">Synonymer: ' . $e(implode(', ', $node['synonyms'])) . '</span>' : '')
                . ($node['description'] !== '' ? '<span class="taxonomy-description">' . $e($node['description']) . '</span>' : '');
        };
        $render = function ($nodes) use (&$render, $term): string {
            $html = '<ul>';
            foreach ($nodes as $node) {
                $html .= '<li>';
                if ($node['children']) $html .= '<details open><summary class="taxonomy-term">' . $term($node) . '</summary>' . $render($node['children']) . '</details>';
                else $html .= '<div class="taxonomy-term">' . $term($node) . '</div>';
                $html .= '</li>';
            }
            return $html . '</ul>';
        };
        $html = '<section' . $export . ' class="wiki-taxonomy" data-taxonomy-nodes="' . $e(json_encode($flat, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) . '" data-taxonomy-view="' . $e($settings['view']) . '" aria-label="' . $e($settings['title']) . '">';
        $html .= '<div class="taxonomy-heading"><h2>' . $e($settings['title']) . '</h2><label>Vy <select data-taxonomy-view-select>';
        foreach (['tree' => 'Träd', 'collapsible' => 'Utfällbart', 'horizontal' => 'Horisontellt', 'cards' => 'Kort', 'table' => 'Tabell', 'radial' => 'Radiellt', 'treemap' => 'Mosaik', 'icicle' => 'Nivådiagram'] as $value => $label)
            $html .= '<option value="' . $value . '"' . ($settings['view'] === $value ? ' selected' : '') . '>' . $label . '</option>';
        $html .= '</select></label><button type="button" class="taxonomy-fullscreen" data-taxonomy-fullscreen hidden>⛶ Helskärm</button></div><div class="taxonomy-graphic" hidden></div><div class="taxonomy-hierarchy">' . $render(Taxonomy::tree($flat)) . '</div>';
        $html .= '<div class="taxonomy-table md-table-scroll" tabindex="0" role="region" aria-label="Begreppstabell"><table><thead><tr><th scope="col">Begrepp</th><th scope="col">Synonymer</th><th scope="col">Beskrivning</th><th scope="col">Sökväg</th><th scope="col">ID</th></tr></thead><tbody>';
        foreach ($flat as $node) $html .= '<tr><td>' . $e($node['label']) . '</td><td>' . $e(implode(', ', $node['synonyms'])) . '</td><td>' . $e($node['description']) . '</td><td>' . $e(implode(' › ', $node['path'])) . '</td><td><code>' . $e($node['id']) . '</code></td></tr>';
        return $html . '</tbody></table></div></section>';
    }
}
