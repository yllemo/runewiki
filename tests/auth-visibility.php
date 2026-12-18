<?php
// Run with: php tests/auth-visibility.php
spl_autoload_register(static function ($class) { require_once __DIR__ . '/../core/' . $class . '.php'; });
require_once __DIR__ . '/../core/Helpers.php';
require_once __DIR__ . '/../core/PageId.php';
require_once __DIR__ . '/../core/Parser.php';
require_once __DIR__ . '/../core/MarkdownVisibility.php';
require_once __DIR__ . '/../core/PluginInterface.php';
require_once __DIR__ . '/../plugins/byrakrazy/plugin.php';

function check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$loggedIn = false;
$okrBody = "# Public goal\n- [x] Visible\n<ifAuth>\n- [ ] Secret\n</ifAuth>";
check(Okr::objective(['okr'=>true], $okrBody, false)['summary']['progress'] == 100, 'Hidden results excluded from public OKR');
check(Okr::objective(['okr'=>true], $okrBody, true)['summary']['progress'] == 50, 'Members see all OKR results');
$protected = ['meta'=>['okr'=>true], 'body'=>"# Goal\n<ifAuth>\n```md\nHidden\n```\n- [ ] Secret\n</ifAuth>\n<!--\n- [ ] Comment\n-->\n- [ ] Visible"];
foreach ([5, 8] as $row) {
    try {
        Okr::update($protected, false, $row, ['checked'=>'1']);
        check(false, 'Hidden result must not be editable');
    } catch (InvalidArgumentException $expected) {}
}
$updated = Okr::update($protected, false, 10, ['checked'=>'1']);
check(str_contains($updated, '[x] Visible') && str_contains($updated, '[ ] Secret'), 'Hidden multiline content preserves result positions');
$parser = new Parser(isAuthenticated: function () use (&$loggedIn): bool { return $loggedIn; });
$markdown = "Public before\n<ifAuth>\n**Members only**\n<ifAuth>\nNested private\n</ifAuth>\nStill private\n</ifAuth>\nPublic after";
$html = $parser->toHtml($markdown);
check(str_contains($html, 'Public before') && str_contains($html, 'Public after'), 'Public content must remain.');
check(!str_contains($html, 'Members') && !str_contains($html, 'private'), 'Anonymous output must omit nested private content.');
$loggedIn = true;
$html = $parser->toHtml($markdown);
check(str_contains($html, '<strong>Members only</strong>') && str_contains($html, 'Nested private') && str_contains($html, 'Still private'), 'Authenticated content must render Markdown.');
check(!str_contains($html, 'ifAuth'), 'Control markers must not render.');
$loggedIn = false;
check(!str_contains($parser->toHtml("Public\r\n<IFAUTH>\r\nSecret"), 'Secret'), 'Unclosed blocks and CRLF must fail closed.');
check(!str_contains((new Parser())->toHtml("<ifAuth>\nSecret\n</ifAuth>"), 'Secret'), 'Missing auth context must default to anonymous.');
check(str_contains($parser->toHtml("```markdown\n<ifAuth>\nExample\n</ifAuth>\n```"), '&lt;ifAuth&gt;'), 'Fenced examples must remain literal.');
check(!str_contains($parser->toHtml("<ifAuth>\n```text\nSecret\n```\n</ifAuth>"), 'Secret'), 'Code inside auth blocks must be hidden.');

$_SESSION['csrf_token'] = 'test-token';
$plugin = new ByrakrazyPlugin();
$forms = "Public\n<form>\naction pagemod . add\ntextbox \"First\"\n</form>\n<form>\naction pagemod . add\ntextbox \"Second\"\n</form>";
foreach ([true, false, true] as $loggedIn) {
    $ctx = $plugin->prepare(['id' => 'start', 'markdown' => $forms, 'authenticated' => $loggedIn]);
    $html = $plugin->render(['id' => 'start', 'html' => $parser->toHtml($ctx['markdown'])])['html'];
    check(str_contains($html, 'Public'), 'Public text must survive form preparation.');
    check(substr_count($html, '<form ') === ($loggedIn ? 2 : 0), 'Forms must follow current login state without stale output.');
    check(!str_contains($html, 'BYRAKRAZYFORM'), 'Form placeholders must not leak.');
    if ($loggedIn) check(str_contains($html, 'name="byrakrazy_form" value="1"'), 'Form indexes must remain stable.');
    else check(!str_contains($html, 'textbox') && !str_contains($html, 'csrf_token'), 'Anonymous output must omit form definitions and CSRF fields.');
}
echo "Auth visibility checks passed.\n";
