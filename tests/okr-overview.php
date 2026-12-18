<?php
spl_autoload_register(fn($class) => require_once __DIR__ . '/../core/' . $class . '.php');
function check(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
}
$dir = sys_get_temp_dir() . '/okr-overview-' . bin2hex(random_bytes(6));
mkdir($dir);
try {
    $pages = new PageLoader($dir);
    foreach (['a'=>['Zulu', 30], 'b'=>['Alpha', 90], 'c'=>['Beta', 60], 'd'=>['Empty', null],
              'denied'=>['Private', 100], 'login'=>['Members', 100], 'done'=>['Closed', 100]] as $id => [$title, $value]) {
        $pages->save(new PageId($id), [
            'okr' => ['team' => $id === 'c' ? 'B' : 'A', 'status' => $id === 'done' ? 'avslutad' : 'aktiv'],
            'require_login' => $id === 'login',
        ], "# $title\n" . ($value === null ? '' : "- [$value/100] Metric"));
    }
    $parser = new Parser([], $pages, null, fn($id) => $id->id() !== 'denied');
    $render = fn($opts) => $parser->toHtml('{{okr' . $opts . '}}');
    $default = $render('');
    check(substr_count($default, 'class="okr-card"') === 4 && str_contains($default, '<details>'), 'Default cards');
    $summary = $render('|view=summary');
    check(str_contains($summary, '60 %') && str_contains($summary, '<dd>4</dd>') && !str_contains($summary, 'href='), 'Only authorized, open objectives');
    check($summary === $render('|summary') && $summary === $render('|limit=0'), 'Summary shortcuts');
    $grouped = $render('|groupBy=team|view=summary');
    check(str_contains($grouped, 'okr-groups') && !str_contains($grouped, 'okr-card'), 'Summaries and groups only');
    $compact = $render('|view=compact|sort=progress|order=desc|limit=2|offset=1');
    check(str_contains($compact, 'Visar 2–3 av 4 mål') && str_contains($compact, 'okr-compact') && !str_contains($compact, '<details'), 'Compact range');
    check(str_contains($compact,'Beta') && str_contains($compact,'Zulu') && strpos($compact,'Beta') < strpos($compact,'Zulu') && !str_contains($compact,'Alpha'), 'Sort before slicing, null last');
    $limited = $render('|team=A|sort=title|limit=1|details=open');
    check(str_contains($limited,'Alpha') && str_contains($limited,'60 %') && str_contains($limited,'<details open>'), 'Filtered summary before limit');
    $minimal = $render('|summary=false|details=hidden|limit=1');
    check(str_contains($minimal,'Zulu') && !str_contains($minimal,'okr-summary') && !str_contains($minimal,'Metric'), 'Hide summary and results');
    check(str_contains($render('|offset=10'), 'Inga fler mål'), 'Offset past last page');
    foreach (['limit=-1','offset=x','sort=bad','view=bad','order=bad','details=bad','summary=bad','groupBy=bad'] as $bad) {
        check(!str_contains($render('|' . $bad), 'okr-report'), 'Reject ' . $bad);
    }
    check(!str_contains($parser->toHtml("```md\n{{okr|view=summary}}\n```"), 'okr-report'), 'Fenced syntax remains literal');
    echo "PASS: OKR views, filters, sorting, limits, authorization and aggregate scope\n";
} finally {
    foreach (glob($dir . '/*.md') as $file) unlink($file);
    rmdir($dir);
}
