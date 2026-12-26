<?php
// End-to-end checks against PHP's HTTP server and an isolated copy of the app.
// Run: php tests/mcp-http.php (requires proc_open and mbstring).
$repo = dirname(__DIR__);
spl_autoload_register(static function ($class) use ($repo) { require_once $repo . '/core/' . $class . '.php'; });
function check(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
function copyTree(string $from, string $to): void {
    if (!is_dir($to)) mkdir($to, 0700, true);
    foreach (new DirectoryIterator($from) as $item) {
        if ($item->isDot() || $item->isLink()) continue;
        $target = $to . '/' . $item->getFilename();
        if ($item->isDir()) copyTree($item->getPathname(), $target);
        else copy($item->getPathname(), $target);
    }
}
function request(string $url, string $method = 'GET', array $headers = [], string $body = ''): array {
    $context = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $headers),
        'content' => $body, 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 10]]);
    $text = file_get_contents($url, false, $context);
    preg_match('/\s(\d{3})\s/', $http_response_header[0], $match);
    return ['status' => (int) $match[1], 'headers' => $http_response_header, 'body' => $text];
}
$fixture = sys_get_temp_dir() . '/runewiki-mcp-http-' . bin2hex(random_bytes(8));
mkdir($fixture, 0700);
$process = null;
try {
    foreach (['core', 'admin', 'chat', 'mcp', 'api', 'templates', 'plugins'] as $dir) copyTree($repo . '/' . $dir, $fixture . '/' . $dir);
    copy($repo . '/index.php', $fixture . '/index.php');
    mkdir($fixture . '/config'); mkdir($fixture . '/content'); mkdir($fixture . '/data/users', 0700, true);
    file_put_contents($fixture . '/config/config.php', '<?php return ["auth_enabled" => true];');
    file_put_contents($fixture . '/config/namespaces.php', '<?php return ["" => ["acl" => "public"]];');
    file_put_contents($fixture . '/content/start.md', "# Visible\n<ifAuth>\nHTTP_HIDDEN_SECRET\n</ifAuth>");
    file_put_contents($fixture . '/config/plugins.php', '<?php return ["redirect" => ["enabled" => true]];');
    file_put_contents($fixture . '/content/redirect-test.md', "---\nredirect: https://example.com/target\n---\n# Redirect test");
    $auth = new Auth($fixture . '/data/users/users.php', true, 30, false);
    $auth->setPassword('alice', 'test-password');
    $auth->setPassword('bob', 'other-password');
    $keys = new McpKeys($fixture . '/data/users/mcp', $auth);
    $bobKey = $keys->issue('bob');
    // Fixture-only login. Never copied into or served from the real wiki.
    file_put_contents($fixture . '/router.php', <<<'PHP'
<?php
$_SERVER['HTTPS'] = 'on'; // Simulate trusted TLS termination in the fixture only.
putenv('GIT_ALLOW_PROTOCOL=file');
putenv('GIT_CONFIG_GLOBAL=' . __DIR__ . '/test.gitconfig');
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path === '/fixture-login') { session_start(); $_SESSION['runewiki_user'] = 'alice'; echo 'ok'; return; }
return require __DIR__ . '/index.php';
PHP);
    $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
    check($socket !== false, 'Allocate test port');
    $address = stream_socket_get_name($socket, false); fclose($socket);
    $command = [PHP_BINARY, '-d', 'extension_dir="' . str_replace('\\', '/', ini_get('extension_dir')) . '"',
        '-d', 'extension=mbstring', ... (extension_loaded('zip') ? ['-d', 'extension=zip'] : []), '-S', $address, $fixture . '/router.php'];
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['file', $fixture . '/server.log', 'a'], 2 => ['file', $fixture . '/server.log', 'a']], $pipes, $fixture);
    check(is_resource($process), 'Start PHP test server'); fclose($pipes[0]);
    $ready = false;
    for ($i = 0; $i < 50; $i++) {
        $probe = @stream_socket_client('tcp://' . $address, $errno, $error, 0.1);
        if ($probe) { fclose($probe); $ready = true; break; } usleep(100000);
    }
    check($ready, 'PHP server ready');
    $base = 'http://' . $address;
    $redirect = request($base . '/redirect-test');
    check($redirect['status'] === 302 && in_array('Location: https://example.com/target', $redirect['headers'], true) && $redirect['body'] === '', 'Page redirects immediately without rendered HTML');
    check(request($base . '/redirect-test?do=download')['status'] === 200, 'Download bypasses redirect');
    $focusPage = request($base . '/start?do=focus');
    check($focusPage['status'] === 200 && str_contains($focusPage['body'], 'const initialArticle =') && !str_contains($focusPage['body'], 'HTTP_HIDDEN_SECRET'), 'Focus opens current article and filters ifAuth');
    check(request($base . '/missing?do=focus')['status'] === 404, 'Missing focus article returns 404');
    check(request($base . '/admin/')['status'] === 302, 'Anonymous admin redirects');
    $login = request($base . '/fixture-login');
    $cookie = '';
    foreach ($login['headers'] as $header) if (preg_match('/^Set-Cookie: ([^;]+)/i', $header, $m)) $cookie = $m[1];
    check($cookie !== '', 'Fixture session cookie');
    foreach ([[], ['Cookie: ' . $cookie]] as $downloadHeaders) {
        $download = request($base . '/start?do=download', 'GET', $downloadHeaders);
        check($download['status'] === 200 && str_contains($download['body'], '# Visible'), 'Download retains public Markdown');
        check(str_contains($download['body'], 'HTTP_HIDDEN_SECRET') === ($downloadHeaders !== []), 'Downloads include login-only content only for authenticated users');
        check(!str_contains($download['body'], '<ifAuth>') && !str_contains($download['body'], '</ifAuth>'), 'Downloads omit auth control tags');
        check(in_array('Content-Length: ' . strlen($download['body']), $download['headers'], true), 'Download length matches filtered content');
    }
    $page = request($base . '/admin/', 'GET', ['Cookie: ' . $cookie]);
    check($page['status'] === 200 && str_contains($page['body'], 'Min MCP-nyckel'), 'Admin renders MCP tab');
    check((bool) preg_match('/name="csrf_token" value="([^"]+)"/', $page['body'], $m), 'Admin CSRF token');
    $csrf = $m[1];
    $svgHeaders = ['Cookie: ' . $cookie, 'Content-Type: application/x-www-form-urlencoded'];
    preg_match_all('/class="gbg-admin-panel" data-panel="([^"]+)"/', $page['body'], $panels);
    check($panels[1] === ['konto', 'mcp'], 'Only personal panels are rendered for editors');
    foreach (['save_mcp_logging', 'save_user_groups', 'save_settings', 'save_external_auth', 'save_admin_settings',
        'create_user', 'delete_user', 'save_metadata', 'save_restricted_namespaces', 'save_strings', 'reset_strings',
        'save_links', 'import_content', 'upload_logo', 'reset_logo', 'save_storage', 'server_skill', 'unknown'] as $action) {
        check(!str_contains($page['body'], 'value="' . $action . '"'), "No $action form for editors");
        $blocked = request($base . '/admin/', 'POST', $svgHeaders, http_build_query([
            'action'=>$action, 'active_tab'=>'mcp', 'csrf_token'=>$csrf, 'username'=>'alice', 'groups'=>['admin'],
        ]));
        check($blocked['status'] === 403, "Editor cannot use $action with valid CSRF and a personal tab");
    }
    foreach (['tab=anvandare', 'tab=grund', 'tab=okr&new_okr=goal', 'do=export_content'] as $query) {
        check(request($base . '/admin/?' . $query, 'GET', $svgHeaders)['status'] === 403, "Restricted $query");
    }
    foreach (['content_files', 'import_api'] as $endpoint) {
        check(request($base . '/admin/?do=' . $endpoint, 'POST', $svgHeaders,
            http_build_query(['csrf_token'=>$csrf, 'action'=>'change_password', 'operation'=>'list']))['status'] === 403,
            "Restricted $endpoint");
    }
    check(!in_array('admin', $auth->groupsFor('alice'), true), 'Editor cannot grant herself admin');
    echo "PASS: personal panels only, admin actions, exports and file APIs restricted\n";
    if (in_array('--settings-only', $argv, true)) {
        request($base . '/admin/', 'POST', $svgHeaders, http_build_query([
            'action'=>'change_password', 'csrf_token'=>$csrf, 'username'=>'bob', 'current_password'=>'test-password',
            'new_password'=>'changed-password', 'new_password_confirm'=>'changed-password',
        ]));
        check($auth->verifyPassword('alice', 'changed-password') && $auth->verifyPassword('bob', 'other-password'),
            'Editor changes only own password');
        $save = fn($tab, $fields) => request($base . '/admin/', 'POST', $svgHeaders,
            http_build_query($fields + ['action'=>'save_admin_settings', 'active_tab'=>$tab, 'csrf_token'=>$csrf]));
        check(str_contains($save('plugins', [])['body'], 'Gruppen admin krävs'), 'Editor cannot configure plugins');
        $auth->setUserGroups('alice', ['admin']);
        copyTree($fixture . '/templates/default', $fixture . '/templates/test-theme');
        copy($repo . '/config/plugins.php', $fixture . '/config/plugins.php');
        copy($repo . '/config/media.php', $fixture . '/config/media.php');
        $menu = request($base . '/admin/?tab=tema', 'GET', $svgHeaders)['body'];
        check(str_contains($menu, 'value="test-theme"') && str_contains($menu, 'value="example-plugin"'), 'Installed themes and plugins');
        check($save('tema', ['theme'=>'../admin'])['status'] !== 303, 'Reject invalid theme');
        check($save('tema', ['theme'=>'test-theme', 'csrf_token'=>'wrong'])['status'] !== 303, 'Check CSRF');
        check($save('tema', ['theme'=>'test-theme'])['status'] === 303, 'Save theme');
        check(str_contains(request($base . '/')['body'], '/templates/test-theme/'), 'Theme applied');
        check($save('plugins', ['plugins'=>['missing']])['status'] !== 303, 'Reject unknown plugin');
        check($save('plugins', ['plugins'=>['example-plugin']])['status'] === 303, 'Save plugins');
        $plugins = require $fixture . '/config/plugins.php';
        check(!$plugins['redirect']['enabled'] && $plugins['example-plugin']['enabled']
            && $plugins['example-plugin']['options']['date_format'] === 'Y-m-d', 'Preserve plugin options');
        check(request($base . '/redirect-test')['status'] === 200, 'Disabled plugin no longer runs');
        file_put_contents($fixture . '/content/home.md', '# New homepage');
        $general = ['language'=>'en', 'timezone'=>'UTC', 'start_page'=>'home', 'history_max_versions'=>'15'];
        check($save('grund', ['start_page'=>'missing'] + $general)['status'] !== 303, 'Reject missing homepage');
        check($save('grund', $general)['status'] === 303, 'Save basic settings');
        $home = request($base . '/')['body'];
        check(str_contains($home, 'New homepage') && str_contains($home, 'lang="en"')
            && !str_contains($home, 'data-dropdown="search"'), 'Render configured homepage');
        check(request($base . '/?do=search&q=home')['status'] === 404, 'Search disabled');
        $image = ['max_upload_size_mb'=>'12', 'allowed_extensions'=>['png','jpg'], 'require_auth_to_upload'=>'on'];
        check($save('bilder', ['allowed_extensions'=>['php']] + $image)['status'] !== 303, 'Reject invalid format');
        check($save('bilder', $image)['status'] === 303, 'Save image settings');
        check($save('bilder', $image)['status'] === 303, 'Re-save image settings');
        $media = require $fixture . '/config/media.php';
        check($media['max_upload_size_mb'] === 12 && $media['allowed_extensions'] === ['png','jpg']
            && $media['require_auth_to_upload'], 'Media preferences');
        check(str_contains(request($base . '/images', 'GET', $svgHeaders)['body'], 'accept=".png,.jpg"'), 'Available formats');
        file_put_contents($fixture . '/config/config.php', '<?php return ["auth_enabled" => false];');
        check(!str_contains(request($base . '/images')['body'], 'name="upload"'), 'Anonymous upload hidden');
        check(request($base . '/images?do=upload', 'POST', ['Accept: application/json'])['status'] === 401, 'Anonymous upload blocked');
        echo "PASS: admin settings\n";
        return;
    }
    if (in_array('--okr-only', $argv, true)) {
        $auth->setUserGroups('alice', ['admin']);
        file_put_contents($fixture . '/content/brief.md', "---\nskill:\n  enabled: true\n  description: Veckans beslut\n  include: [start]\n---\n# Veckorapport\nSammanfatta besluten.");
        $apiHeaders = ['Authorization: Bearer ' . $bobKey];
        check(request($base.'/api/skills')['status'] === 401, 'Skills API requires key');
        check(str_contains(request($base.'/api/skills','GET',$apiHeaders)['body'], 'Veckorapport'), 'List wiki skills');
        check(str_contains(request($base.'/api/skills?id=brief','GET',$apiHeaders)['body'], 'Sammanfatta'), 'Read wiki skill');
        check(request($base.'/api/skills?id=start','GET',$apiHeaders)['status'] === 404, 'Reject ordinary page');
        $skill = request($base.'/chat/?action=get-skill&skill=wiki:brief')['body'];
        check(str_contains($skill,'Visible') && !str_contains($skill,'HTTP_HIDDEN_SECRET'), 'Chat filters skill references');
        check(str_contains(request($base.'/brief2?do=edit&template=skill','GET',$svgHeaders)['body'], '## Uppdrag'), 'Skill template');
        foreach (['inline'=>'tags: [tag1, tag2]', 'block'=>"tags:\n- tag1\n- tag2"] as $id=>$yaml) {
            file_put_contents($fixture."/content/$id.md","---\n$yaml\n---\n# Test");
            $view = request($base.'/'.$id)['body'];
            check(str_contains($view,'q=tag:tag1') && str_contains($view,'q=tag:tag2'), "Clickable tags for $id");
        }
        $counts = array_column(json_decode(request($base.'/chat/?action=list-tags')['body'],true),'count','tag');
        check($counts['tag1']===2 && $counts['tag2']===2,'Chat counts tags across both YAML forms');
        $newGoal = request($base . '/admin/?tab=okr&new_okr=goal', 'GET', $svgHeaders);
        check(in_array('Location: /goal?do=edit&template=okr', $newGoal['headers'], true), 'Admin opens new objective');
        $template = request($base . '/goal?do=edit&template=okr', 'GET', $svgHeaders);
        check(str_contains($template['body'], 'owner: alice') && !is_file($fixture . '/content/goal.md'), 'OKR draft template only');
        $saveGoal = fn(string $body) => request($base . '/goal?do=save', 'POST', $svgHeaders,
            http_build_query(['csrf_token' => $csrf, 'body' => $body]));
        $metric = "---\nokr: true\n---\n# Intervjuer\n- [12/20] Kunder\n- [x] Pilot\n";
        check($saveGoal($metric)['status'] === 302, 'Save quantitative result');
        check(str_contains(file_get_contents($fixture . '/content/goal.md'), 'progress: 80'), '60 and 100 percent average');
        $metricApi = request($base . '/api/okr?id=goal', 'GET', ['Authorization: Bearer ' . $bobKey]);
        $result = json_decode($metricApi['body'], true)['objectives'][0]['keyResults'][0];
        check($result['current'] === 12 && $result['target'] === 20 && $result['progress'] === 60, 'Measured values in API');
        check($saveGoal(str_replace('12/20', '12/0', $metric))['status'] === 422, 'Require a positive target');
        check($saveGoal(str_replace('12/20', '22/20', $metric))['status'] === 302, 'Allow overachievement');
        check(str_contains(file_get_contents($fixture . '/content/goal.md'), 'progress: 100'), 'Cap overachievement');
        $rawGoal = "---\nokr:\n  team: Produkt\n  owner: Alex\n  period: 2027-Q1\n---\n# Nöjdare kunder\n- [x] Pilot\n## KR: Leverans\n- [x] A\n- [ ] B\n";
        check($saveGoal($rawGoal)['status'] === 302, 'Save OKR via editor');
        $saved = file_get_contents($fixture . '/content/goal.md');
        check(str_contains($saved, 'progress: 75'), 'Persist calculated progress');
        check(str_contains(request($base . '/goal?do=edit&template=okr', 'GET', $svgHeaders)['body'], 'owner: Alex'), 'Keep existing objective');
        check($saveGoal("---\nokr: true\n---\n- [ ] Missing heading")['status'] === 422, 'Require an objective heading');
        file_put_contents($fixture . '/content/dashboard.md', "# Översikt\n{{okr|team=Produkt}}");
        check(str_contains(request($base . '/dashboard')['body'], '75 %'), 'Dashboard renders');
        check(str_contains(request($base . '/admin/?tab=okr&team=Produkt', 'GET', $svgHeaders)['body'], 'Nöjdare kunder'), 'Admin OKR view');
        $change = request($base.'/admin/?do=content_files','POST',$svgHeaders,http_build_query([
            'operation'=>'save','path'=>'goal.md','revision'=>hash('sha256',$saved),'csrf_token'=>$csrf,
            'raw'=>str_replace('[ ] B','[x] B', $saved)]));
        check($change['status'] === 200 && str_contains(file_get_contents($fixture . '/content/goal.md'), 'progress: 100'), 'Raw editor recalculates');
        check(str_contains(request($base . '/dashboard')['body'], '100 %'), 'Live dashboard refresh');
        check(request($base . '/api/okr')['status'] === 401, 'API requires a key');
        $response = request($base . '/api/okr?team=Produkt&limit=1', 'GET', ['Authorization: Bearer ' . $bobKey]);
        check(json_decode($response['body'], true)['summary']['progress'] === 100, 'API result');
        $direct = "---\nokr:\n  team: Produkt\n  owner: Alex\n  period: 2027-Q1\n  status: Aktiv\n---\n# Pilot\n- [12/20] Intervjuer\n## KR: Test\n- [ ] Samma\n- [ ] Samma\n\n```md\n- [ ] Kod\n```\n";
        check($saveGoal($direct)['status'] === 302, 'Prepare inline OKRs');
        $view = request($base.'/goal', 'GET', $svgHeaders)['body'];
        check(substr_count($view, 'data-okr-row=') === 3 && str_contains($view, 'js/okr.js'), 'Editable results only on real rows');
        check(!str_contains(request($base.'/goal')['body'], 'data-okr-row='), 'Read-only visitors see no controls');
        $before = file_get_contents($fixture . '/content/goal.md');
        $params = ['csrf_token'=>$csrf, 'revision'=>hash('sha256', $before), 'row'=>'4', 'checked'=>'1'];
        $inline = fn(array $fields) => request($base.'/goal?do=okr-save', 'POST', $svgHeaders, http_build_query($fields + $params));
        check($inline(['csrf_token'=>'wrong'])['status'] === 403, 'Protect inline writes with CSRF');
        check(request($base.'/goal?do=okr-save','POST',['Content-Type: application/x-www-form-urlencoded'],http_build_query($params))['status'] === 403, 'Require edit permission');
        check($inline(['row'=>'7'])['status'] === 422, 'Reject fenced tasks');
        check($inline(['row'=>'1','current'=>'12','target'=>'0'])['status'] === 422, 'Reject zero target');
        check($inline(['row'=>'1','current'=>"1\n# Text",'target'=>'20'])['status'] === 422, 'Reject injected Markdown');
        check(file_get_contents($fixture . '/content/goal.md') === $before, 'Rejected updates leave file intact');
        $checked = $inline([]);
        $changed = file_get_contents($fixture . '/content/goal.md');
        check($checked['status'] === 200 && str_contains($changed, "- [ ] Samma\n- [x] Samma") && str_contains($changed, 'progress: 55'), 'Correct duplicate row and YAML');
        $history = new History($fixture . '/data/history', true);
        $goal = new PageId('goal');
        $revisions = $history->revisions($goal);
        check($history->read($goal, end($revisions)) === $before, 'Preserve pre-update Markdown in history');
        check($inline([])['status'] === 409, 'Reject stale update');
        $revision = json_decode($checked['body'], true)['revision'];
        $updated = $inline(['revision'=>$revision,'row'=>'1','current'=>'7,5','target'=>'10']);
        $changed = file_get_contents($fixture . '/content/goal.md');
        check($updated['status'] === 200 && str_contains($changed, '[7,5/10] Intervjuer') && str_contains($changed, 'progress: 62.5'), 'Metric and YAML persisted');
        check(str_contains(request($base.'/goal','GET',$svgHeaders)['body'], '62,5 %'), 'Persisted summary after reload');
        $action = fn($operation, $raw) => $inline(['operation'=>$operation, 'revision'=>hash('sha256', $raw)]);
        check($action('close', $before)['status'] === 409, 'Require current version to close');
        check($action('close', $changed)['status'] === 200, 'Close goal');
        $closed = file_get_contents($fixture . '/content/goal.md');
        [$archiveMeta, $archiveBody] = FrontMatter::parse($closed);
        check($archiveMeta['okr']['status'] === 'avslutad' && $archiveMeta['okr']['summary']['progress'] == 62.5, 'Preserve actual score');
        check($action('update', $closed)['status'] === 422, 'Closed goals have no writable results');
        check(!str_contains(request($base.'/dashboard')['body'], 'okr-report'), 'Closed goal excluded from dashboard');
        $response = request($base.'/api/okr','GET',['Authorization: Bearer '.$bobKey]);
        check(json_decode($response['body'], true)['summary']['objectives'] === 0, 'Closed goal excluded from API');
        check(str_contains(request($base.'/admin/?tab=okr&archive=1','GET',$svgHeaders)['body'], 'href="/goal"'), 'Archive links closed goal');
        check($action('reopen', $closed)['status'] === 200, 'Reopen goal');
        $reopened = file_get_contents($fixture . '/content/goal.md');
        check(FrontMatter::parse($reopened)[0]['okr']['status'] === 'Aktiv', 'Restore previous status');
        check($action('remove', $reopened)['status'] === 200, 'Detach goal');
        [$regularMeta, $regularBody] = FrontMatter::parse(file_get_contents($fixture . '/content/goal.md'));
        check(!isset($regularMeta['okr']) && $regularBody === $archiveBody && $regularMeta['title'] === 'Pilot', 'Keep article intact');
        check($saveGoal($changed)['status'] === 302, 'Restore interactive fixture');
        mkdir($fixture.'/skills/demo',0700,true);
        $package = "---\nname: Testpaket\n---\n# Testpaket\nOriginal";
        file_put_contents($fixture.'/skills/demo/SKILL.md',$package);
        $serverPost = ['action'=>'server_skill','slug'=>'demo','revision'=>hash('sha256','1'.$package),'csrf_token'=>$csrf];
        $changePackage = fn(array $fields) => request($base.'/admin/?tab=skills','POST',$svgHeaders,http_build_query($fields));
        $auth->setUserGroups('alice', ['editor']);
        check($changePackage($serverPost)['status']===403,'Only administrators may edit installed skills');
        $auth->setUserGroups('alice',['admin']);
        check($changePackage($serverPost)['status']===303,'Disable installed skill');
        check(!str_contains(request($base.'/chat/?action=get-skill&skill=demo')['body'],'Original'),'Disabled server skill blocked');
        $serverPost['revision'] = hash('sha256','0'.$package);
        check($changePackage($serverPost)['status']===303,'Enable installed skill');
        $serverPost['revision'] = hash('sha256','1'.$package);
        check($changePackage($serverPost+['raw'=>$package.' lokalt'])['status']===303,'Update installed skill');
        check(str_contains(request($base.'/chat/?action=get-skill&skill=demo')['body'],'Original lokalt'),'Server override loaded');
        check(file_get_contents($fixture.'/skills/demo/SKILL.md')===$package,'Keep package intact');
        $saveSkill = fn(array $fields) => request($base.'/?do=skill-save','POST',$svgHeaders,http_build_query($fields+['csrf_token'=>$csrf]));
        $briefPath = $fixture.'/content/brief.md';
        $toggleBrief = fn($op) => $saveSkill(['operation'=>$op,'id'=>'brief','revision'=>hash_file('sha256',$briefPath)]);
        check($toggleBrief('disable')['status']===200,'Pause wiki skill');
        check(request($base.'/api/skills?id=brief','GET',$apiHeaders)['status']===404,'Inactive wiki skill excluded from API');
        check($toggleBrief('enable')['status']===200,'Resume wiki skill');
        $restored = request($base.'/api/skills?id=brief','GET',$apiHeaders)['body'];
        check(str_contains($restored,'Sammanfatta') && str_contains($restored,'Visible'),'Preserve instructions and references');
        check($saveSkill(['operation'=>'create','name'=>'Kopia','id'=>'brief'])['status']===409,'No overwrite');
        check($saveSkill(['operation'=>'disable','id'=>'brief','revision'=>'old'])['status']===409,'Reject outdated skill');
        check($saveSkill(['operation'=>'create','name'=>'Ny','csrf_token'=>'wrong'])['status']===403,'Require CSRF');
        if (in_array('--browser', $argv, true)) {
            preg_match('/```markdown\R(.*?)\R```/s', file_get_contents($repo . '/guide-okr.md'), $example);
            file_put_contents($fixture . '/content/kundstart.md', $example[1]);
            file_put_contents($fixture . '/content/overview.md', "# Mål\n{{okr|view=summary|groupBy=team}}\n\n{{okr|view=compact|summary=false|limit=1|sort=progress}}");
            $browser = proc_open(['node', __DIR__ . '/okr-inline.cjs', $base], [], $pipes);
            check(proc_close($browser) === 0, 'Browser test');
        }
        echo "PASS: OKR editor, inline results, YAML, dashboard, admin, raw editor and authenticated API\n";
        return;
    }
    $gitPost = ['action'=>'save_storage', 'active_tab'=>'lagring', 'storage'=>'git', 'git_url'=>'git@gitlab.com:team/docs/wiki.git',
        'git_branch'=>'main', 'storage_password'=>'test-password', 'csrf_token'=>$csrf];
    $saveStorage = fn(array $fields) => request($base . '/admin/', 'POST', $svgHeaders, http_build_query($fields + $gitPost));
    $gitFile = $fixture . '/data/git/settings.json';
    foreach (['git_test', 'git_sync'] as $action) {
        check(str_contains($saveStorage(['action'=>$action])['body'], 'Gruppen admin krävs'), 'Git actions require admin');
    }
    $saveStorage([]);
    check(!file_exists($gitFile), 'Only admins can enable Git');
    $auth->setUserGroups('alice', ['admin']);
    $saveStorage(['csrf_token'=>'wrong']);
    $saveStorage(['storage_password'=>'wrong']);
    $saveStorage(['git_url'=>'https://secret@github.com/org/wiki.git']);
    check(!file_exists($gitFile), 'Protect Git settings and reject embedded credentials');
    $savedGit = $saveStorage([]);
    check(str_contains($savedGit['body'], 'git@gitlab.com:team/docs/wiki.git') && is_file($gitFile), 'Enable GitLab storage');
    $saveStorage(['git_url'=>'https://github.com/org/wiki.git']);
    check(json_decode(file_get_contents($gitFile), true)['url'] === 'https://github.com/org/wiki.git', 'Select GitHub storage');
    if (in_array('--git-only', $argv, true)) {
        mkdir("$fixture/images");
        copy("$repo/config/media.php", "$fixture/config/media.php");
        $remote = "$fixture/remote.git";
        $init = proc_open(['git', 'init', '--bare', '-q', $remote], [], $pipes);
        check(proc_close($init) === 0, 'Initialize local test remote');
        $url = str_replace('\\', '/', $remote);
        file_put_contents("$fixture/test.gitconfig", "[url \"$url\"]\n insteadOf = https://github.com/org/wiki.git\n");
        $statusFile = "$fixture/data/git/status.json";
        $initial = file_get_contents($statusFile);
        $saveStorage(['action'=>'git_sync', 'csrf_token'=>'wrong']);
        check(file_get_contents($statusFile) === $initial, 'CSRF protects manual sync');
        $test = $saveStorage(['action'=>'git_test']);
        check(str_contains($test['body'], 'grenen main saknas') && file_get_contents($statusFile) === $initial, 'Read-only test on empty repo');
        $manual = $saveStorage(['action'=>'git_sync']);
        $status = json_decode(file_get_contents($statusFile), true);
        check(str_contains($manual['body'], 'Synken lyckades') && $status['manual'] && $status['commit'], 'Manual push');
        check(str_contains($saveStorage(['action'=>'git_test'])['body'], 'Grenen main är läsbar'), 'Read existing remote branch');
        file_put_contents("$fixture/test.gitconfig", '');
        $failure = $saveStorage(['action'=>'git_sync']);
        check(str_contains($failure['body'], 'Synken misslyckades'), 'Show sync failure');
        $saveStorage(['action'=>'git_test']);
        $reloaded = request($base . '/admin/?tab=lagring', 'GET', ['Cookie: ' . $cookie]);
        check(str_contains($reloaded['body'], 'Git ls-remote misslyckades') && str_contains($reloaded['body'], substr($status['commit'], 0, 12)), 'Keep last error and last success');
        echo "PASS: Git connection test, manual sync, access controls and persistent status\n";
        return;
    }
    $saveStorage(['storage'=>'folder']);
    check(file_get_contents($gitFile) === '[]', 'Return to folder storage');
    echo "PASS: Git settings, permissions, CSRF, password, GitLab, GitHub and folder storage\n";
    $fileApi = $base . '/admin/?do=content_files';
    check(request($fileApi, 'POST', ['Content-Type: application/x-www-form-urlencoded'], 'operation=list')['status'] === 302, 'Content files require login');
    check(request($fileApi, 'POST', $svgHeaders, 'operation=list')['status'] === 403, 'Content files require CSRF');
    $fileRead = request($fileApi, 'POST', $svgHeaders, http_build_query(['operation'=>'read','path'=>'start.md','csrf_token'=>$csrf]));
    $fileData = json_decode($fileRead['body'], true);
    check($fileRead['status'] === 200 && str_contains($fileData['raw'] ?? '', 'HTTP_HIDDEN_SECRET'), 'Raw editor returns complete authorized source');
    check(request($fileApi, 'POST', $svgHeaders, http_build_query(['operation'=>'read','path'=>'../config/config.php','csrf_token'=>$csrf]))['status'] === 422, 'Content files reject traversal');
    $boundary = 'filetest' . bin2hex(random_bytes(8));
    $body = '';
    foreach (['operation'=>'upload','path'=>'file-editor/upload.md','csrf_token'=>$csrf] as $key=>$value) $body .= '--'.$boundary."\r\nContent-Disposition: form-data; name=\"".$key."\"\r\n\r\n".$value."\r\n";
    $body .= '--'.$boundary."\r\nContent-Disposition: form-data; name=\"file\"; filename=\"upload.md\"\r\nContent-Type: text/markdown\r\n\r\n# Uploaded raw\n\r\n--".$boundary."--\r\n";
    $uploaded = request($fileApi,'POST',['Cookie: '.$cookie,'Content-Type: multipart/form-data; boundary='.$boundary],$body);
    check($uploaded['status'] === 200 && file_get_contents($fixture.'/content/file-editor/upload.md') === "# Uploaded raw\n", 'Real Markdown upload stored in chosen folder');
    $deleteFile = ['operation'=>'delete','path'=>'file-editor/upload.md','revision'=>hash('sha256', "# Uploaded raw\n"),'csrf_token'=>$csrf];
    check(request($fileApi,'POST',$svgHeaders,http_build_query(array_merge($deleteFile,['csrf_token'=>'bad'])))['status']===403,'File delete requires CSRF');
    check(request($fileApi,'POST',$svgHeaders,http_build_query($deleteFile))['status']===200 && !is_file($fixture.'/content/file-editor/upload.md'),'Admin deletes Markdown file');
    mkdir($fixture.'/content/remove-ns/sub',0775,true);
    file_put_contents($fixture.'/content/remove-ns/sub/page.md','# Remove');
    $deleteNamespace=['operation'=>'delete_folder','path'=>'remove-ns','csrf_token'=>$csrf];
    check(request($fileApi,'POST',$svgHeaders,http_build_query(array_merge($deleteNamespace,['csrf_token'=>'bad'])))['status']===403,'Namespace delete requires CSRF');
    check(is_file($fixture.'/content/remove-ns/sub/page.md'),'Rejected namespace deletion preserves contents');
    check(request($fileApi,'POST',$svgHeaders,http_build_query($deleteNamespace))['status']===200&&!is_dir($fixture.'/content/remove-ns'),'Namespace endpoint removes subtree');
    file_put_contents($fixture.'/content/delete-test.md', '# Delete me');
    check(str_contains(request($base.'/delete-test','GET',$svgHeaders)['body'],'Ta bort sidan'),'View offers delete button');
    check(str_contains(request($base.'/delete-test?do=edit','GET',$svgHeaders)['body'],'All text är borttagen'),'Editor warns on empty save');
    check(request($base.'/delete-test?do=delete','POST',$svgHeaders,http_build_query(['csrf_token'=>$csrf]))['status']===302 && !is_file($fixture.'/content/delete-test.md'),'Article delete works');
    file_put_contents($fixture.'/content/taxonomy-test.md',"---\ntaxonomy: true\n---\n:::taxonomi Test\n- Public {#public}\n<ifAuth>\n- SECRET_TERM {#secret}\n</ifAuth>\n:::");
    $taxResponse=request($base.'/api/taxonomy?id=taxonomy-test&format=tree','GET',['Authorization: Bearer '.$bobKey]);
    check($taxResponse['status']===200&&str_contains($taxResponse['body'],'public')&&!str_contains($taxResponse['body'],'SECRET_TERM'),'Taxonomy HTTP API filters hidden terms');
    check(request($base.'/api/taxonomy?id=taxonomy-test')['status']===401,'Taxonomy API rejects missing key');
    file_put_contents($fixture.'/content/taxonomy-multi.md',":::taxonomi First\n- First {#first}\n:::\n\n:::taxonomi Second\n- Second {#second}\n:::");
    $blockExport=request($base.'/taxonomy-multi?do=taxonomy&block=2&format=csv');
    check($blockExport['status']===200&&str_contains($blockExport['body'],'Second')&&!str_contains($blockExport['body'],'First'),'Export selected taxonomy block');
    check(request($base.'/taxonomy-multi?do=taxonomy&block=3&format=tree')['status']===404,'Missing block returns 404');

    $csv=request($base.'/api/taxonomy?id=taxonomy-test&format=csv','GET',['Authorization: Bearer '.$bobKey]);
    check($csv['status']===200&&str_starts_with($csv['body'],"\xEF\xBB\xBFpageId;")&&!str_contains($csv['body'],'SECRET_TERM'),'API CSV filters protected terms');
    $direct=request($base.'/taxonomy-test?do=taxonomy&format=csv');
    check($direct['status']===200&&str_contains($direct['body'],'public')&&!str_contains($direct['body'],'SECRET_TERM'),'Public direct CSV');
    check(str_contains(request($base.'/taxonomy-test?do=taxonomy&format=csv','GET',$svgHeaders)['body'],'SECRET_TERM'),'Logged-in direct CSV includes ifAuth');
    file_put_contents($fixture.'/content/taxonomy-locked.md',"---\ntaxonomy: true\nrequire_login: true\n---\n:::taxonomi Test\n- HIDDEN_TAXONOMY\n:::");
    check(!str_contains(request($base.'/taxonomy-locked?do=taxonomy&format=csv')['body'],'HIDDEN_TAXONOMY'),'Direct export respects page login');

    $tableMd=":::table produkter\n| ID | Namn |\n| --- | --- |\n| 001 | Public |\n<ifAuth>\n| 002 | HIDDEN_CELL |\n</ifAuth>\n:::";
    file_put_contents($fixture.'/content/table-test.md',$tableMd);
    $tableCsv=request($base.'/table-test?do=table&table=produkter&format=csv');
    check($tableCsv['status']===200&&str_starts_with($tableCsv['body'],"\xEF\xBB\xBFID;")&&!str_contains($tableCsv['body'],'HIDDEN_CELL'),'Public named table CSV');
    check(str_contains(request($base.'/table-test?do=table&table=1&format=json','GET',$svgHeaders)['body'],'HIDDEN_CELL'),'Member table export includes ifAuth');
    $apiTable=request($base.'/api/table?id=table-test&table=produkter&format=csv','GET',['Authorization: Bearer '.$bobKey]);
    check($apiTable['status']===200&&!str_contains($apiTable['body'],'HIDDEN_CELL')&&str_contains($apiTable['body'],'Public'),'Key-scoped table API');
    check(request($base.'/api/table?id=table-test')['status']===401,'Table API requires key');
    file_put_contents($fixture.'/content/locked-table.md',"---\nrequire_login: true\n---\n".$tableMd);
    check(!str_contains(request($base.'/locked-table?do=table&format=csv')['body'],'Public'),'Direct table respects page protection');
    $viewTable="| ID | Name |\n| --- | --- |\n| 001 | Keep me |";
    file_put_contents($fixture.'/content/table-view.md',"# View\n".$viewTable);
    $viewRequest=['csrf_token'=>$csrf,'revision'=>hash('sha256',"# View\n".$viewTable),'original'=>$viewTable,'settings'=>json_encode(['order'=>[1,0],'hidden'=>[1],'sort'=>0,'direction'=>'desc','group'=>null])];
    check(request($base.'/table-view?do=table-save','POST',$svgHeaders,http_build_query(array_replace($viewRequest,['csrf_token'=>'bad'])))['status']===403,'Table view save CSRF');
    check(request($base.'/table-view?do=table-save','POST',$svgHeaders,http_build_query(array_replace($viewRequest,['revision'=>'old'])))['status']===409,'Table view stale revision');
    check(request($base.'/table-view?do=table-save','POST',$svgHeaders,http_build_query($viewRequest))['status']===200,'Table view persists');
    check(str_contains(file_get_contents($fixture.'/content/table-view.md'),$viewTable),'Saving view keeps hidden columns');
    check(str_contains(request($base.'/table-view','GET',$svgHeaders)['body'],'&quot;hidden&quot;:[1]'),'Saved view reloads');
    $dataSave=array_replace($viewRequest,['revision'=>hash('sha256',file_get_contents($fixture.'/content/table-view.md')),'settings'=>'{}','data'=>json_encode(['columns'=>['ID','Name'],'rows'=>[['003','Changed']]])]);
    check(request($base.'/table-view?do=table-save','POST',$svgHeaders,http_build_query($dataSave))['status']===200,'Cell data save succeeds');
    check(str_contains(file_get_contents($fixture.'/content/table-view.md'),'003 | Changed'),'New table data persisted');

    echo "PASS: admin content files login, CSRF, raw read, traversal and multipart upload\n";
    $diagramRaw = "---\ntitle: Diagram\ntags:\n  - test\n---\n# Diagram\n\n```mermaid\nflowchart LR\nA-->B\n```\n\nKeep this text.\n";
    file_put_contents($fixture . '/content/diagram.md', $diagramRaw);
    $diagramPost = ['csrf_token' => $csrf, 'revision' => hash('sha256', $diagramRaw), 'original' => "flowchart LR\nA-->B", 'source' => "flowchart LR\nA-->C"];
    check(!str_contains(request($base . '/diagram')['body'], 'id="wiki-mermaid-editor"'), 'Guest cannot save Mermaid');
    check(str_contains(request($base . '/diagram', 'GET', $svgHeaders)['body'], 'id="wiki-mermaid-editor"'), 'Editor receives save settings');
    check(request($base . '/diagram?do=mermaid-save', 'POST', ['Content-Type: application/x-www-form-urlencoded'], http_build_query($diagramPost))['status'] === 403, 'Mermaid edit requires permission');
    check(request($base . '/diagram?do=mermaid-save', 'POST', $svgHeaders, http_build_query(array_merge($diagramPost, ['csrf_token' => 'bad'])))['status'] === 403, 'Mermaid edit requires CSRF');
    $savedDiagram = request($base . '/diagram?do=mermaid-save', 'POST', $svgHeaders, http_build_query($diagramPost));
    check($savedDiagram['status'] === 200 && (json_decode($savedDiagram['body'], true)['ok'] ?? false), 'Mermaid save succeeds');
    $diagramAfter = file_get_contents($fixture . '/content/diagram.md');
    check(str_contains($diagramAfter, 'A-->C') && str_contains($diagramAfter, 'Keep this text.') && str_contains($diagramAfter, 'test'), 'Only requested diagram changes; metadata retained');
    check(count((new History($fixture . '/data/history', true))->revisions(new PageId('diagram'))) === 1, 'Mermaid save creates history');
    check(request($base . '/diagram?do=mermaid-save', 'POST', $svgHeaders, http_build_query($diagramPost))['status'] === 409, 'Stale Mermaid save rejected');
    echo "PASS: Mermaid persistence, permissions, CSRF, metadata, history and stale revision\n";
    $svgSource = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 100 100"><circle cx="50" cy="50" r="40" fill="#0077bc"/></svg>';
    $svgPost = ['csrf_token' => $csrf, 'id' => 'project:diagram.svg', 'source' => $svgSource, 'revision' => ''];
    check(request($base . '/?do=svg', 'POST', ['Content-Type: application/x-www-form-urlencoded'], http_build_query($svgPost))['status'] === 403, 'SVG save requires namespace editing permission');
    check(request($base . '/?do=svg', 'POST', $svgHeaders, http_build_query(array_merge($svgPost, ['csrf_token' => 'wrong'])))['status'] === 403, 'SVG save requires CSRF');
    $svgSaved = request($base . '/?do=svg', 'POST', $svgHeaders, http_build_query($svgPost));
    check($svgSaved['status'] === 200 && file_get_contents($fixture . '/images/project/diagram.svg') === $svgSource, 'SVG saved in correct namespace');
    $svgRead = request($base . '/?do=svg&id=project%3Adiagram.svg', 'GET', $svgHeaders);
    check($svgRead['status'] === 200 && json_decode($svgRead['body'], true)['source'] === $svgSource, 'SVG editor loads original source');
    check(request($base . '/?do=svg', 'POST', $svgHeaders, http_build_query($svgPost))['status'] === 422, 'SVG overwrite requires current revision');
    $svgPost['revision'] = json_decode($svgRead['body'], true)['revision'];
    $svgPost['source'] = str_replace('circle', 'script', $svgSource);
    check(request($base . '/?do=svg', 'POST', $svgHeaders, http_build_query($svgPost))['status'] === 422, 'Active SVG rejected by HTTP save');
    check(file_get_contents($fixture . '/images/project/diagram.svg') === $svgSource, 'Rejected SVG leaves file intact');
    file_put_contents($fixture . '/config/namespaces.php', '<?php return ["" => ["acl" => "public"], "project" => ["acl" => "private"]];');
    check(request($base . '/?do=svg&id=project%3Adiagram.svg', 'GET', $svgHeaders)['status'] === 403, 'SVG source respects private namespace ACL');
    file_put_contents($fixture . '/config/namespaces.php', '<?php return ["" => ["acl" => "public"]];');
    check(str_contains(request($base . '/images/', 'GET', $svgHeaders)['body'], 'data-svg-open="project:diagram.svg"'), 'Media manager offers SVG editor');
    echo "PASS: SVG HTTP read/save, namespace permissions, CSRF, conflict checks and validation\n";
    $colab = request($base . '/start?do=colab');
    check($colab['status'] === 200 && !str_contains($colab['body'], 'HTTP_HIDDEN_SECRET'), 'Guest collaboration respects ifAuth');
    preg_match('/name="csrf_token" value="([^"]+)"/', $colab['body'], $colabToken);
    $guestCookie = '';
    foreach ($colab['headers'] as $header) if (preg_match('/^Set-Cookie: ([^;]+)/i', $header, $match)) $guestCookie = $match[1];
    $guestHeaders = ['Cookie: ' . $guestCookie, 'Content-Type: application/x-www-form-urlencoded'];
    $comment = ['csrf_token' => $colabToken[1], 'action' => 'add', 'name' => 'Guest tester', 'text' => 'Guest review', 'quote' => 'Visible'];
    $posted = request($base . '/start?do=colab', 'POST', $guestHeaders, http_build_query($comment));
    check($posted['status'] === 200 && count(json_decode($posted['body'], true)['comments']) === 1, 'Guest can save comment without account');
    $commentId = json_decode($posted['body'], true)['comments'][0]['id'];
    $denied = ['csrf_token' => $colabToken[1], 'action' => 'delete', 'id' => $commentId];
    check(request($base . '/start?do=colab', 'POST', $guestHeaders, http_build_query($denied))['status'] === 403, 'Guests cannot delete comments');
    unset($denied['csrf_token']);
    check(request($base . '/start?do=colab', 'POST', $guestHeaders, http_build_query($denied))['status'] === 403, 'Comments require CSRF');
    $privateComment = ['csrf_token' => $csrf, 'action' => 'add', 'text' => 'PRIVATE_REVIEW', 'quote' => 'HTTP_HIDDEN_SECRET'];
    $memberHeaders = ['Cookie: ' . $cookie, 'Content-Type: application/x-www-form-urlencoded'];
    check(request($base . '/start?do=colab', 'POST', $memberHeaders, http_build_query($privateComment))['status'] === 200, 'Member can comment on private text');
    foreach (['list', 'export-json', 'export-text'] as $op) {
        $guestComments = request($base . '/start?do=colab&op=' . $op);
        check(str_contains($guestComments['body'], 'Guest review') && !str_contains($guestComments['body'], 'PRIVATE_REVIEW') && !str_contains($guestComments['body'], 'HTTP_HIDDEN_SECRET'), 'Guest list/export excludes private comments');
    }
    $resolve = ['csrf_token' => $csrf, 'action' => 'resolve', 'id' => $commentId];
    $resolved = request($base . '/start?do=colab', 'POST', $memberHeaders, http_build_query($resolve));
    check(json_decode($resolved['body'], true)['comments'][0]['resolved'] === true, 'Editor can resolve thread');
    echo "PASS: anonymous collaboration, CSRF, moderation and private comment exports\n";
    $settings = ['csrf_token' => $csrf, 'action' => 'save_settings', 'auth_enabled' => 'on', 'history_enabled' => 'on', 'colab_require_login' => 'on'];
    request($base . '/admin/', 'POST', $memberHeaders, http_build_query($settings));
    $savedConfig = require $fixture . '/config/config.php';
    check(($savedConfig['colab_require_login'] ?? false) === true, 'Admin can add collaboration login requirement to existing config');
    check(request($base . '/start?do=colab')['status'] === 302, 'Protected collaboration sends guests to login');
    check(!str_contains(request($base . '/start')['body'], 'Samarbeta och kommentera'), 'Collaboration menu hidden from guests when view requires login');
    check(str_contains(request($base . '/start', 'GET', $memberHeaders)['body'], 'Samarbeta och kommentera'), 'Collaboration menu visible to members');
    foreach (['list', 'export-json', 'export-text'] as $op) {
        check(request($base . '/start?do=colab&op=' . $op)['status'] === 401, 'Protected collaboration blocks guest data and exports');
        check(request($base . '/start?do=colab&op=' . $op, 'GET', $memberHeaders)['status'] === 200, 'Protected collaboration allows authenticated readers');
    }
    check(request($base . '/start?do=colab', 'POST', $guestHeaders, http_build_query($comment))['status'] === 401, 'Protected collaboration blocks guest writes');
    check(request($base . '/start?do=colab', 'GET', $memberHeaders)['status'] === 200, 'Protected collaboration allows member view');
    unset($settings['colab_require_login']);
    request($base . '/admin/', 'POST', $memberHeaders, http_build_query($settings));
    check(request($base . '/start?do=colab')['status'] === 200, 'Admin can re-enable guest collaboration');
    $settings['colab_feedback_require_login'] = 'on';
    request($base . '/admin/', 'POST', $memberHeaders, http_build_query($settings));
    check((require $fixture . '/config/config.php')['colab_feedback_require_login'] === true, 'Admin saves separate feedback requirement');
    $readOnly = request($base . '/start?do=colab');
    check($readOnly['status'] === 200 && str_contains($readOnly['body'], 'Logga in för att lämna feedback') && str_contains($readOnly['body'], 'id="colab-form" class="gbg-form" hidden'), 'Guests can view comments with login prompt instead of feedback form');
    check(str_contains(request($base . '/start')['body'], 'Samarbeta och kommentera'), 'Public collaboration menu remains visible with protected feedback');
    foreach (['list', 'export-json', 'export-text'] as $op) check(request($base . '/start?do=colab&op=' . $op)['status'] === 200, 'Feedback requirement preserves public read/export');
    foreach (['', $commentId] as $parent) {
        check(request($base . '/start?do=colab', 'POST', $guestHeaders, http_build_query(array_merge($comment, ['parent' => $parent])))['status'] === 401, 'Guest comments and replies blocked on server');
    }
    // Let the real comment throttle expire before testing authorized writes.
    sleep(5);
    check(request($base . '/start?do=colab', 'POST', $memberHeaders, http_build_query($privateComment))['status'] === 200, 'Members can still give feedback');
    unset($settings['colab_feedback_require_login']);
    request($base . '/admin/', 'POST', $memberHeaders, http_build_query($settings));
    check(request($base . '/start?do=colab', 'POST', $guestHeaders, http_build_query($comment))['status'] === 200, 'Turning off feedback requirement restores guest posting');
    echo "PASS: collaboration login setting, view, API, export and admin persistence\n";
    $editRedirect = request($base . '/redirect-test?do=edit', 'GET', ['Cookie: ' . $cookie]);
    check($editRedirect['status'] === 200 && str_contains($editRedirect['body'], 'https://example.com/target'), 'Redirect page remains editable');
    if (extension_loaded('zip')) {
        $zip = new ZipArchive(); $zip->open($fixture . '/import.zip', ZipArchive::CREATE);
        $zip->addFromString('content/imported/page.md', '# Imported'); $zip->close();
        $archive = file_get_contents($fixture . '/import.zip');
        $importHeaders = ['Cookie: ' . $cookie, 'Content-Type: application/x-www-form-urlencoded'];
        $begin = ['action' => 'import_begin', 'size' => strlen($archive)];
        check(request($base . '/admin/?do=import_api', 'POST', $importHeaders, http_build_query($begin))['status'] === 403, 'Chunk upload requires CSRF');
        $begin['csrf_token'] = $csrf;
        $job = json_decode(request($base . '/admin/?do=import_api', 'POST', $importHeaders, http_build_query($begin))['body'], true)['job'];
        while ($job['received'] < strlen($archive)) {
            $offset = $job['received']; $chunk = substr($archive, $offset, 53); $boundary = 'chunkboundary';
            $body = '';
            foreach (['csrf_token' => $csrf, 'action' => 'import_chunk', 'id' => $job['id'], 'offset' => $offset] as $k => $v) $body .= '--' . $boundary . "\r\nContent-Disposition: form-data; name=\"$k\"\r\n\r\n$v\r\n";
            $body .= '--' . $boundary . "\r\nContent-Disposition: form-data; name=\"chunk\"; filename=\"part.bin\"\r\nContent-Type: application/octet-stream\r\n\r\n" . $chunk . "\r\n--$boundary--\r\n";
            $headers = ['Cookie: ' . $cookie, 'Content-Type: multipart/form-data; boundary=' . $boundary];
            $job = json_decode(request($base . '/admin/?do=import_api', 'POST', $headers, $body)['body'], true)['job'];
            $retry = json_decode(request($base . '/admin/?do=import_api', 'POST', $headers, $body)['body'], true)['job'];
            check($job['received'] === $offset + strlen($chunk) && $retry['received'] === $job['received'], 'Chunk retry does not duplicate bytes');
        }
        $step = ['csrf_token' => $csrf, 'action' => 'import_step', 'id' => $job['id'], 'offset' => 0];
        $wrongJob = $step; $wrongJob['id'] = 'unknown';
        check(request($base . '/admin/?do=import_api', 'POST', $importHeaders, http_build_query($wrongJob))['status'] === 422, 'Unknown import job rejected');
        $done = json_decode(request($base . '/admin/?do=import_api', 'POST', $importHeaders, http_build_query($step))['body'], true)['job'];
        check($done['done'] && $done['imported'] === 1 && file_get_contents($fixture . '/content/imported/page.md') === '# Imported', 'Chunked ZIP imported to original folder');
        $retry = json_decode(request($base . '/admin/?do=import_api', 'POST', $importHeaders, http_build_query($step))['body'], true)['job'];
        check($retry['done'] && $retry['imported'] === 1 && !glob($fixture . '/data/imports/*.zip'), 'Completed batch retry safe and temporary ZIP removed');
        echo "PASS: chunked ZIP upload, retry offsets, CSRF, job validation and paged import\n";
    }
    // Real multipart uploads exercise PHP's is_uploaded_file/move_uploaded_file,
    // not a mocked filesystem write. Follow the namespace supplied to the editor.
    $imageBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII=');
    foreach (['start' => '', 'projekt:api' => 'projekt', 'projekt:api:start' => 'projekt', 'annat:ny' => 'annat'] as $articleId => $expectedNamespace) {
        $pageId = new PageId($articleId);
        $editorPage = request($base . $pageId->url() . '?do=edit', 'GET', ['Cookie: ' . $cookie]);
        check($editorPage['status'] === 200 && str_contains($editorPage['body'], 'window.WIKI_MEDIA_NS  = ' . json_encode($expectedNamespace) . ';'), 'Editor supplies correct upload namespace for ' . $articleId);
        $filename = 'bild-' . str_replace(':', '-', $articleId) . '.png';
        $boundary = 'runewiki-test-' . bin2hex(random_bytes(12));
        $multipart = '--' . $boundary . "\r\nContent-Disposition: form-data; name=\"csrf_token\"\r\n\r\n" . $csrf
            . "\r\n--" . $boundary . "\r\nContent-Disposition: form-data; name=\"upload\"; filename=\"" . $filename
            . "\"\r\nContent-Type: image/png\r\n\r\n" . $imageBytes . "\r\n--" . $boundary . "--\r\n";
        $uploadPath = '/images/' . ($expectedNamespace === '' ? '' : $expectedNamespace . '/');
        $uploadHeaders = ['Cookie: ' . $cookie, 'Accept: application/json', 'Content-Type: multipart/form-data; boundary=' . $boundary];
        $uploaded = request($base . $uploadPath . '?do=upload', 'POST', $uploadHeaders, $multipart);
        $result = json_decode($uploaded['body'], true);
        check($uploaded['status'] === 200 && ($result['ok'] ?? false), 'Multipart upload succeeds for ' . $articleId);
        check($result['url'] === $uploadPath . $filename, 'Returned URL matches namespace');
        check(file_get_contents($fixture . $result['url']) === $imageBytes, 'Image bytes saved in correct folder');
        check(request($base . $result['url'], 'GET', ['Cookie: ' . $cookie])['body'] === $imageBytes, 'Returned image URL serves uploaded bytes');
        if ($expectedNamespace !== '') check(!is_file($fixture . '/images/' . $filename), 'Namespaced image never lands in root');
        $rejectedName = 'rejected-' . $filename;
        $badUpload = str_replace([$csrf, $filename], ['invalid-csrf', $rejectedName], $multipart);
        check(request($base . $uploadPath . '?do=upload', 'POST', $uploadHeaders, $badUpload)['status'] === 403, 'Upload requires valid CSRF');
        check(!is_file($fixture . $uploadPath . $rejectedName), 'Rejected upload writes no file');
    }
    echo "PASS: editor namespace, real multipart uploads, exact folders, image URLs and CSRF\n";
    $auth->setUserGroups('alice', ['editor']);
    $post = ['action' => 'create_mcp_key', 'active_tab' => 'mcp', 'mcp_days' => '30', 'mcp_password' => 'test-password', 'username' => 'bob'];
    $formHeaders = ['Cookie: ' . $cookie, 'Content-Type: application/x-www-form-urlencoded'];
    request($base . '/admin/', 'POST', $formHeaders, http_build_query($post));
    check($keys->status('alice') === null, 'Missing CSRF cannot issue key');
    $post['csrf_token'] = $csrf;
    $wrongPassword = $post; $wrongPassword['mcp_password'] = 'wrong';
    request($base . '/admin/', 'POST', $formHeaders, http_build_query($wrongPassword));
    check($keys->status('alice') === null, 'Wrong password cannot issue key');
    $created = request($base . '/admin/', 'POST', $formHeaders, http_build_query($post));
    check($created['status'] === 200 && preg_match('/rw_mcp_[a-f0-9]{32}\.[a-f0-9]{64}/', $created['body'], $m) === 1, 'Admin displays issued key');
    $aliceKey = $m[0];
    check($keys->authenticate($aliceKey)['user'] === 'alice', 'Posted username cannot change key owner');
    check($keys->authenticate($bobKey) !== null, 'Other users key unchanged');
    check(!str_contains(request($base . '/admin/', 'GET', ['Cookie: ' . $cookie])['body'], $aliceKey), 'Key shown only at issuance');
    $body = json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'read_page',
        'arguments' => ['id' => 'start'], '_meta' => ['io.modelcontextprotocol/protocolVersion' => '2026-07-28', 'io.modelcontextprotocol/clientCapabilities' => new stdClass()]]]);
    $headers = ['Content-Type: application/json', 'Accept: application/json, text/event-stream',
        'MCP-Protocol-Version: 2026-07-28', 'Mcp-Method: tools/call', 'Mcp-Name: read_page'];
    check(request($base . '/mcp/', 'POST', [...$headers, 'Cookie: ' . $cookie], $body)['status'] === 401, 'Real endpoint ignores browser session');
    $read = request($base . '/mcp/index.php', 'POST', [...$headers, 'Authorization: Bearer ' . $aliceKey], $body);
    check($read['status'] === 200 && !str_contains($read['body'], 'HTTP_HIDDEN_SECRET'), 'Endpoint filters ifAuth');
    check((json_decode($read['body'], true)['result']['structuredContent']['id'] ?? '') === 'start', 'Real endpoint returns Markdown');
    check(request($base . '/mcp', 'POST', [...$headers, 'Authorization: Bearer ' . $aliceKey, 'Origin: https://evil.example'], $body)['status'] === 403, 'Real endpoint checks Origin');
    $post['mcp_ifauth'] = '1';
    $created = request($base . '/admin/', 'POST', $formHeaders, http_build_query($post));
    preg_match('/rw_mcp_[a-f0-9]{32}\.[a-f0-9]{64}/', $created['body'], $m); $scopedKey = $m[0];
    check(request($base . '/mcp/', 'POST', [...$headers, 'Authorization: Bearer ' . $aliceKey], $body)['status'] === 401, 'Admin rotation invalidates old key');
    check(str_contains(request($base . '/mcp/', 'POST', [...$headers, 'Authorization: Bearer ' . $scopedKey], $body)['body'], 'HTTP_HIDDEN_SECRET'), 'Admin checkbox enables ifAuth');
    $post['action'] = 'revoke_mcp_key';
    request($base . '/admin/', 'POST', $formHeaders, http_build_query($post));
    check(request($base . '/mcp/', 'POST', [...$headers, 'Authorization: Bearer ' . $scopedKey], $body)['status'] === 401, 'Admin revoke works');
    check(request($base . '/mcp/')['status'] === 405, 'GET not supported');
    check(!is_file($fixture . '/mcp/log.txt'), 'MCP logging off by default');
    $auth->setUserGroups('alice', ['admin']);
    $loggingPost = ['action' => 'save_mcp_logging', 'active_tab' => 'mcp', 'mcp_log_requests' => '1'];
    request($base . '/admin/', 'POST', $formHeaders, http_build_query($loggingPost));
    check(!is_file($fixture . '/config/mcp.php'), 'Logging settings require CSRF');
    $loggingPost['csrf_token'] = $csrf;
    $loggingSaved = request($base . '/admin/', 'POST', $formHeaders, http_build_query($loggingPost));
    check($loggingSaved['status'] === 200, 'Logging setting saves');
    request($base . '/mcp/', 'POST', [...$headers, 'API_TOKEN: ' . $scopedKey], $body);
    $log = file_get_contents($fixture . '/mcp/log.txt');
    $entry = json_decode(trim($log), true);
    check($entry['status'] === 401 && $entry['method'] === 'tools/call' && $entry['tool'] === 'read_page' && $entry['api_token_present'], 'Failed authentication logged with method, tool and header presence');
    check(!str_contains($log, $scopedKey) && !str_contains($log, 'arguments') && !str_contains($log, 'HTTP_HIDDEN_SECRET'), 'Log excludes credentials, arguments and content');
    unset($loggingPost['mcp_log_requests']);
    request($base . '/admin/', 'POST', $formHeaders, http_build_query($loggingPost));
    request($base . '/mcp/', 'POST', $headers, $body);
    check(file_get_contents($fixture . '/mcp/log.txt') === $log, 'Disabling logging stops writes');
    $article = "---\nname: Original\ntags: [alpha, beta]\ndate: 2020-01-02\nsources:\n  - id: source\n    title: Nested title\n---\n# Article\nUpdated body";
    $save = request($base . '/start?do=save', 'POST', $formHeaders, http_build_query(['csrf_token' => $csrf, 'body' => $article]));
    check($save['status'] === 302, 'Editor save succeeds');
    $savedRaw = file_get_contents($fixture . '/content/start.md');
    [$savedMeta] = FrontMatter::parse($savedRaw, true);
    check($savedMeta['name'] === 'Original' && $savedMeta['tags'] === ['alpha', 'beta'] && $savedMeta['date'] === '2020-01-02', 'Save preserves names, tags and dates');
    check($savedMeta['sources'][0]['title'] === 'Nested title' && $savedMeta['generated']['by'] === 'human:alice', 'Save preserves nested YAML and stamps author');
    $articlePage = request($base . '/start', 'GET', ['Cookie: ' . $cookie]);
    check($articlePage['status'] === 200 && !str_contains($articlePage['body'], 'data-metadata-toggle') && str_contains($articlePage['body'], 'Visa Metadata') && str_contains($articlePage['body'], 'do=metadata'), 'Article metadata link renders without toggle');
    $metadataPage = request($base . '/start?do=metadata', 'GET', ['Cookie: ' . $cookie]);
    check($metadataPage['status'] === 200 && str_contains($metadataPage['body'], 'Nested title'), 'Standalone metadata page renders nested fields');
    $invalid = request($base . '/start?do=save', 'POST', $formHeaders, http_build_query(['csrf_token' => $csrf, 'body' => "---\ntags: [broken\n---\nText"]));
    check($invalid['status'] === 422 && file_get_contents($fixture . '/content/start.md') === $savedRaw, 'Invalid YAML cannot overwrite article');
    $metadataPost = ['action' => 'save_metadata', 'active_tab' => 'metadata', 'visible_fields' => ['name'], 'editor_fields' => ['tags']];
    request($base . '/admin/', 'POST', $formHeaders, http_build_query($metadataPost));
    check(!is_file($fixture . '/config/metadata.php'), 'Metadata settings require CSRF');
    $metadataPost['csrf_token'] = $csrf;
    request($base . '/admin/', 'POST', $formHeaders, http_build_query($metadataPost));
    $settings = Metadata::settings($fixture);
    check($settings['visible_fields'] === ['name'] && $settings['editor_fields'] === ['tags'] && !$settings['auto_timestamp'], 'Admin persists metadata choices');
    $metadataPage = request($base . '/start?do=metadata', 'GET', ['Cookie: ' . $cookie]);
    check(str_contains($metadataPage['body'], 'Original') && !str_contains($metadataPage['body'], 'Nested title'), 'Display selection applied without deleting stored metadata');
    echo "PASS: metadata HTTP save, nested YAML, timestamps, display controls, invalid YAML and admin settings\n";
    $externalPost = ['action' => 'save_external_auth', 'active_tab' => 'auth', 'auth_password' => 'test-password',
        'oidc_enabled' => '1', 'oidc_label' => 'Organisationens konto', 'oidc_issuer' => 'https://id.example',
        'oidc_client_id' => 'wiki', 'oidc_client_secret' => 'fixture-secret-not-for-html',
        'oidc_redirect_uri' => 'https://wiki.example/?do=login&provider=oidc&callback=1',
        'oidc_token_auth' => 'client_secret_basic', 'oidc_users' => '{"subject-123":"alice"}',
        'ad_label' => 'AD', 'ad_users' => '{}'];
    request($base . '/admin/', 'POST', $formHeaders, http_build_query($externalPost));
    check(!is_file($fixture . '/config/auth.php'), 'External auth settings require CSRF');
    $externalPost['csrf_token'] = $csrf;
    $wrong = $externalPost; $wrong['auth_password'] = 'wrong';
    request($base . '/admin/', 'POST', $formHeaders, http_build_query($wrong));
    check(!is_file($fixture . '/config/auth.php'), 'External auth settings require local reauthentication');
    $savedAuth = request($base . '/admin/', 'POST', $formHeaders, http_build_query($externalPost));
    check($savedAuth['status'] === 200 && is_file($fixture . '/config/auth.php'), 'Save external auth settings');
    check(!str_contains($savedAuth['body'], 'fixture-secret-not-for-html'), 'Client secret never rendered');
    $externalPost['oidc_client_secret'] = '';
    request($base . '/admin/', 'POST', $formHeaders, http_build_query($externalPost));
    check(ExternalAuth::settings($fixture)['oidc']['client_secret'] === 'fixture-secret-not-for-html', 'Blank secret retains stored value');
    $loginPage = request($base . '/?do=login');
    check(str_contains($loginPage['body'], 'Organisationens konto') && str_contains($loginPage['body'], 'Lokalt wikikonto'), 'Login shows enabled provider and local fallback');
    $callback = request($base . '/?do=login&provider=oidc&callback=1&state=invalid&code=invalid');
    check(str_contains($callback['body'], 'kunde inte verifieras'), 'Reject unsolicited callback');
    echo "PASS: external auth admin CSRF, reauthentication, secret preservation and login controls\n";
    // Per-page login must work even in an otherwise completely open wiki.
    file_put_contents($fixture . '/config/config.php', '<?php return ["auth_enabled" => false];');
    $protectedRaw = "---\nrequire_login: true\ntags: [PAGE_SECRET_TAG]\n---\n# PAGE_SECRET_TITLE\nPAGE_SECRET_BODY\n[[start]]";
    file_put_contents($fixture . '/content/protected.md', $protectedRaw);
    foreach (['', 'download', 'metadata', 'reader', 'focus', 'colab', 'edit', 'history', 'move'] as $operation) {
        $url = $base . '/protected' . ($operation ? '?do=' . $operation : '');
        $denied = request($url);
        check($denied['status'] === 302 && !str_contains($denied['body'], 'PAGE_SECRET'), 'Guest blocked from page surface: ' . $operation);
        check(request($url, 'GET', $memberHeaders)['status'] === 200, 'Member allowed page surface: ' . $operation);
    }
    foreach (['save', 'delete', 'form', 'restore', 'move', 'colab'] as $operation) {
        check(request($base . '/protected?do=' . $operation, 'POST', $guestHeaders, http_build_query(['csrf_token' => $colabToken[1], 'body' => '# Overwritten']))['status'] === 302, 'Guest write bypass blocked: ' . $operation);
    }
    check(file_get_contents($fixture . '/content/protected.md') === $protectedRaw, 'Protected file unchanged after bypass attempts');
    foreach (['PAGE_SECRET', 'protected', 'tag:PAGE_SECRET_TAG', 'ns:_root'] as $query) {
        $searchBody = request($base . '/?do=search&q=' . rawurlencode($query))['body'];
        check(!str_contains($searchBody, 'PAGE_SECRET_TITLE') && !str_contains($searchBody, 'PAGE_SECRET_BODY'), 'Guest wiki search hides page in every search mode');
    }
    check(!str_contains(request($base . '/start')['body'], 'protected'), 'Guest footer and backlinks hide page');
    check(str_contains(request($base . '/?do=search&q=PAGE_SECRET', 'GET', $memberHeaders)['body'], 'PAGE_SECRET'), 'Member search includes page');
    mkdir($fixture . '/skills/test', 0700, true);
    file_put_contents($fixture . '/skills/test/SKILL.md', "---\nname: Test\ninclude: [protected]\n---\nInstructions");
    foreach (['list-content', 'search-content&q=PAGE_SECRET', 'search-content&q=tag%3APAGE_SECRET_TAG', 'list-tags', 'list-namespaces', 'get-content&id=protected', 'get-skill&skill=test'] as $query) {
        $result = request($base . '/chat/?action=' . $query);
        check($result['status'] === 200 && !str_contains($result['body'], 'PAGE_SECRET'), 'Chat guest surface filtered: ' . $query);
    }
    check(str_contains(request($base . '/chat/?action=get-content&id=protected', 'GET', $memberHeaders)['body'], 'PAGE_SECRET_BODY'), 'Member chat read allowed');
    check(str_contains(request($base . '/chat/?action=get-skill&skill=test', 'GET', $memberHeaders)['body'], 'PAGE_SECRET_BODY'), 'Member skill include allowed');
    file_put_contents($fixture . '/content/_sidebar.md', "---\nrequire_login: true\n---\nSIDEBAR_SECRET");
    file_put_contents($fixture . '/content/_topbar.md', "---\nrequire_login: true\n---\n- [TOPBAR_SECRET](/start)");
    check(!str_contains(request($base . '/start')['body'], 'BAR_SECRET'), 'Protected system pages hidden from guest layout');
    check(!str_contains(request($base . '/chat/')['body'], 'TOPBAR_SECRET'), 'Protected topbar hidden in chat');
    check(str_contains(request($base . '/start', 'GET', $memberHeaders)['body'], 'SIDEBAR_SECRET'), 'Member sidebar readable');
    $history = new History($fixture . '/data/history', true);
    $history->snapshot(new PageId('public-now'), $protectedRaw);
    $revision = $history->revisions(new PageId('public-now'))[0];
    file_put_contents($fixture . '/content/public-now.md', '# Public now');
    check(request($base . '/public-now?do=history&revision=' . $revision)['status'] === 302, 'Protected historical revision remains gated after page becomes public');
    file_put_contents($fixture . '/content/links.md', '# Links' . "\n[[protected]]");
    request($base . '/links', 'GET', $memberHeaders);
    check(!str_contains(request($base . '/links')['body'], 'PAGE_SECRET_TITLE'), 'Member-rendered title cannot leak via guest cache');
    check(in_array('Cache-Control: private, no-store', request($base . '/protected', 'GET', $memberHeaders)['headers'], true), 'Private responses cannot enter shared HTTP cache');
    echo "PASS: page frontmatter protection across views, writes, search, chat, menus, history and cache\n";
    echo "PASS: real HTTP endpoint, admin CSRF, reauthentication, owner isolation, rotation, revocation and ifAuth\n";
    mkdir($fixture . '/content/restricted', 0700, true);
    file_put_contents($fixture . '/content/restricted/secret.md', "# RESTRICTED_MARKER\nNamespace secret");
    file_put_contents($fixture . '/config/config.php', '<?php return ["auth_enabled" => false];');
    $restrictionPost = ['action'=>'save_restricted_namespaces','active_tab'=>'auth','restricted_namespaces'=>'restricted','csrf_token'=>$csrf];
    $badRestriction = request($base.'/admin/', 'POST', $svgHeaders, http_build_query(array_merge($restrictionPost,['csrf_token'=>'bad'])));
    check(!str_contains(file_get_contents($fixture.'/config/namespaces.php'), 'require_login'), 'Restriction settings require CSRF');
    $restrictionSave = request($base.'/admin/', 'POST', $svgHeaders, http_build_query($restrictionPost));
    check($restrictionSave['status']===200 && str_contains($restrictionSave['body'],'Skyddade namespaces sparade'), 'Restriction saved from admin');
    $nsConfig = require $fixture.'/config/namespaces.php';
    check($nsConfig['restricted']['require_login']===true && isset($nsConfig['']['acl']), 'Restrictions preserve existing ACL');
    foreach (['','download','reader','focus','metadata','colab','edit','history','move'] as $operation) {
        $url=$base.'/restricted/secret'.($operation?'?do='.$operation:'');
        check(request($url)['status']===302,'Namespace blocks guest: '.$operation);
        check(request($url,'GET',$memberHeaders)['status']===200,'Namespace allows member: '.$operation);
    }
    check(!str_contains(request($base.'/?do=search&q=RESTRICTED_MARKER')['body'],'Namespace secret'),'Namespace filtered from wiki search');
    foreach (['list-content','search-content&q=RESTRICTED_MARKER','get-content&id=restricted:secret','list-namespaces'] as $query) check(!str_contains(request($base.'/chat/?action='.$query)['body'],'RESTRICTED_MARKER'),'Namespace filtered from chat: '.$query);
    $restrictedContent = new McpContent($fixture.'/content', $auth, new NamespaceResolver($nsConfig), new Acl([]));
    check($restrictedContent->read('restricted:secret',['user'=>'alice','ifAuth'=>false])===null,'MCP unscoped key cannot read restricted namespace');
    check($restrictedContent->read('restricted:secret',['user'=>'alice','ifAuth'=>true])!==null,'MCP scoped key can read restricted namespace');
    check((new NamespaceResolver([''=>['require_login'=>true],'restricted'=>['require_login'=>false]]))->requiresLogin('restricted'),'Root restriction cannot be overridden by child');
    echo "PASS: restricted namespaces admin persistence, CSRF, views, chat, search and MCP with auth disabled\n";
} finally {
    if (is_resource($process)) { proc_terminate($process); proc_close($process); }
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($fixture, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($iterator as $file) {
        if ($file->isDir() && !$file->isLink()) rmdir($file->getPathname());
        else { if (!$file->isLink()) chmod($file->getPathname(), 0600); unlink($file->getPathname()); }
    }
    rmdir($fixture);
}
