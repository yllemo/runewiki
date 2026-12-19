<?php
// php tests/mcp.php — isolated fixtures; no production accounts or keys are touched.
spl_autoload_register(static function ($class) { require_once __DIR__ . '/../core/' . $class . '.php'; });
function check(bool $value, string $message): void { if (!$value) throw new RuntimeException($message); }
$root = sys_get_temp_dir() . '/runewiki-mcp-test-' . bin2hex(random_bytes(8));
mkdir($root . '/content/private', 0700, true);
mkdir($root . '/content/login', 0700, true);
mkdir($root . '/users', 0700, true);
try {
    $auth = new Auth($root . '/users/users.php', false, 30, false);
    $auth->setPassword('alice', 'example-password');
    $auth->setUserGroups('alice', []);
    $auth->setPassword('bob', 'different-password');
    $auth->setUserGroups('bob', ['private-reader']);
    $keys = new McpKeys($root . '/users/mcp', $auth);
    $alice = $keys->issue('alice');
    $bob = $keys->issue('bob', true);
    check(!str_contains(file_get_contents($root . '/users/mcp/' . substr(hash('sha256', 'alice'), 0, 32) . '.php'), $alice), 'Never store bearer keys');
    file_put_contents($root . '/content/start.md', "# Public title\nPublic text\n<ifAuth>\n# Hidden title\nHIDDEN_NEEDLE\n<ifAuth>\nNESTED_SECRET\n</ifAuth>\n</ifAuth>\nAfter\n");
    file_put_contents($root . '/content/private/secret.md', "# PRIVATE_TITLE\nPRIVATE_NEEDLE");
    file_put_contents($root . '/content/login/members.md', '# Members');
    file_put_contents($root . '/content/_sidebar.md', '# System file');
    file_put_contents($root . '/outside.md', 'OUTSIDE_SECRET');
    $namespaces = new NamespaceResolver(['' => ['acl' => 'public'], 'private' => ['acl' => 'private'], 'login' => ['acl' => 'login']]);
    $content = new McpContent($root . '/content', $auth, $namespaces, new Acl(['private-reader' => ['private:read']]));
    $server = new McpServer($keys, $content);
    function rpc(McpServer $server, string $key, string $method, array $params = [], array $headers = [], string $version = '2026-07-28'): array {
        if ($version === '2026-07-28') $params['_meta'] = ['io.modelcontextprotocol/protocolVersion' => $version, 'io.modelcontextprotocol/clientCapabilities' => new stdClass()];
        $http = ['REQUEST_METHOD' => 'POST', 'HTTPS' => 'on', 'HTTP_AUTHORIZATION' => 'Bearer ' . $key,
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json, text/event-stream',
            'HTTP_MCP_PROTOCOL_VERSION' => $version, 'HTTP_MCP_METHOD' => $method];
        if (isset($params['name'])) $http['HTTP_MCP_NAME'] = $params['name'];
        return $server->handle(array_replace($http, $headers), json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => (object) $params]));
    }
    function call(McpServer $server, string $key, string $tool, array $args = []): array {
        return rpc($server, $key, 'tools/call', ['name' => $tool, 'arguments' => (object) $args]);
    }
    $discovery = rpc($server, $alice, 'server/discover');
    check($discovery['status'] === 200 && $discovery['body']['result']->resultType === 'complete', 'Modern discovery');
    check(count(rpc($server, $alice, 'tools/list')['body']['result']->tools) === 10, 'Ten read-only tools');
    check(rpc($server, $alice, 'ping')['body']['result']->resultType === 'complete', 'Modern ping');
    check(rpc($server, $alice, 'unknown')['status'] === 404, 'Modern unknown method is 404');
    check(rpc($server, $alice, 'tools/list', [], ['HTTP_MCP_METHOD' => 'ping'])['body']['error']['code'] === -32020, 'Method header mismatch');
    check(rpc($server, $alice, 'tools/list', [], ['HTTP_MCP_PROTOCOL_VERSION' => '1900-01-01'])['body']['error']['code'] === -32022, 'Unsupported version');
    check(rpc($server, $alice, 'tools/list', [], ['HTTP_ORIGIN' => 'https://evil.example'])['status'] === 403, 'Reject foreign origin');
    check(rpc($server, $alice, 'tools/list', [], ['HTTPS' => 'off'])['status'] === 403, 'Require HTTPS');
    check(rpc($server, $alice, 'tools/list', [], ['HTTPS' => 'off', 'HTTP_X_FORWARDED_PROTO' => 'https'])['status'] === 403, 'Do not trust spoofable forwarded headers');
    $_SESSION['runewiki_user'] = 'bob';
    check(rpc($server, '', 'tools/list')['status'] === 401, 'Browser session never substitutes for API key');
    check(rpc($server, $alice . '0', 'tools/list')['status'] === 401, 'Reject incorrect key');
    $list = call($server, $alice, 'list_pages');
    check(!str_contains(json_encode($list), 'PRIVATE') && !str_contains(json_encode($list), 'Hidden'), 'Listing hides protected metadata');
    check(count($list['body']['result']->structuredContent['pages']) === 2, 'Login allowed; private and system pages excluded');
    file_put_contents($root . '/content/protected.md', "---\nrequire_login: true\n---\n# PROTECTED_PAGE_TITLE\nPROTECTED_PAGE_BODY");
    check(call($server, $alice, 'read_page', ['id' => 'protected'])['body']['result']->isError === true, 'Unscoped MCP key cannot read login-only page');
    check(!str_contains(json_encode(call($server, $alice, 'list_pages')), 'protected'), 'MCP listing excludes login-only page');
    check(call($server, $alice, 'search_pages', ['query' => 'PROTECTED_PAGE'])['body']['result']->structuredContent['pages'] === [], 'MCP search excludes protected page');
    check(str_contains(json_encode(call($server, $bob, 'read_page', ['id' => 'protected'])), 'PROTECTED_PAGE_BODY'), 'Scoped personal key can read login-only page');
    $public = call($server, $alice, 'read_page', ['id' => 'start']);
    check(!str_contains(json_encode($public), 'HIDDEN_NEEDLE') && !str_contains(json_encode($public), 'NESTED_SECRET'), 'ifAuth excluded for unscoped key');
    check(str_contains(json_encode(call($server, $bob, 'read_page', ['id' => 'start'])), 'HIDDEN_NEEDLE'), 'ifAuth allowed for scoped key');
    check(call($server, $alice, 'search_pages', ['query' => 'HIDDEN_NEEDLE'])['body']['result']->structuredContent['pages'] === [], 'No hidden-content search side channel');
    check(call($server, $alice, 'search_pages', ['query' => 'PRIVATE_NEEDLE'])['body']['result']->structuredContent['pages'] === [], 'Search respects ACL');
    $denied = call($server, $alice, 'read_page', ['id' => 'private:secret']);
    check($denied['body']['result']->isError === true, 'Private read denied');
    check(json_encode($denied) === json_encode(call($server, $alice, 'read_page', ['id' => 'missing'])), 'No distinction between missing and forbidden');
    check(call($server, $bob, 'read_page', ['id' => 'private:secret'])['body']['result']->isError === false, 'Private group grants access');
    $auth->setUserGroups('bob', []);
    check(call($server, $bob, 'read_page', ['id' => 'private:secret'])['body']['result']->isError === true, 'Group removal takes effect immediately');
    foreach (['../outside', '..:outside', '/start', 'private/secret', '_sidebar', '%2e%2e/outside'] as $id) {
        check(call($server, $bob, 'read_page', ['id' => $id])['body']['result']->isError === true, 'Reject noncanonical/system path: ' . $id);
    }
    if (@symlink($root . '/outside.md', $root . '/content/alias.md')) {
        check(call($server, $bob, 'read_page', ['id' => 'alias'])['body']['result']->isError === true, 'Reject external symlink');
    }
    check(call($server, $alice, 'read_page', ['id' => 'start', 'user' => 'bob'])['body']['error']['code'] === -32602, 'Cannot impersonate via arguments');
    check(call($server, $alice, 'list_pages', ['limit' => -1])['body']['error']['code'] === -32602, 'Validate pagination');
    check(call($server, $alice, 'list_pages', ['limit' => 1])['body']['result']->structuredContent['nextOffset'] === 1, 'Pagination');
    file_put_contents($root . '/content/hidden-title.md', "<ifAuth>\n# SECRET_HEADING\n</ifAuth>\nOrdinary text");
    check(!str_contains(json_encode(call($server, $alice, 'list_pages')), 'SECRET_HEADING'), 'Titles computed only after ifAuth filtering');
    $encoded = '=?base64?' . base64_encode('read_page') . '?=';
    check(rpc($server, $alice, 'tools/call', ['name' => 'read_page', 'arguments' => (object) ['id' => 'start']], ['HTTP_MCP_NAME' => $encoded])['status'] === 200, 'Base64 name header');
    check(rpc($server, $alice, 'tools/call', ['name' => 'read_page'], ['HTTP_MCP_NAME' => 'search_pages'])['body']['error']['code'] === -32020, 'Name header mismatch');
    $legacy = rpc($server, $alice, 'initialize', ['protocolVersion' => '2025-11-25', 'capabilities' => new stdClass(), 'clientInfo' => (object) ['name' => 'test', 'version' => '1']], ['HTTP_MCP_PROTOCOL_VERSION' => ''], '2025-11-25');
    check($legacy['body']['result']->protocolVersion === '2025-11-25', 'Legacy handshake');
    check(count(rpc($server, $alice, 'tools/list', [], [], '2025-11-25')['body']['result']->tools) === 10, 'Legacy tools');
    $headers = ['HTTPS' => 'on', 'REQUEST_METHOD' => 'POST', 'HTTP_AUTHORIZATION' => 'Bearer ' . $alice,
        'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json, text/event-stream', 'HTTP_MCP_PROTOCOL_VERSION' => '2025-11-25'];
    check($server->handle($headers, '{')['body']['error']['code'] === -32700, 'Parse error');
    $tokenHeaders = $headers;
    unset($tokenHeaders['HTTP_AUTHORIZATION']);
    $tokenHeaders['HTTP_API_TOKEN'] = $alice;
    $notification = '{"jsonrpc":"2.0","method":"notifications/initialized"}';
    check($server->handle($tokenHeaders, $notification)['status'] === 202, 'API_TOKEN authenticates personal key');
    check($server->handle(array_merge($tokenHeaders, ['HTTP_API_TOKEN' => 'invalid']), $notification)['status'] === 401, 'Invalid API_TOKEN rejected');
    check($server->handle(array_merge($tokenHeaders, ['HTTP_AUTHORIZATION' => 'Bearer invalid']), $notification)['status'] === 401, 'Invalid Authorization cannot fall back to API_TOKEN');
    check($server->handle($headers, '[]')['body']['error']['code'] === -32600, 'No batches');
    check($server->handle($headers, str_repeat('x', 65537))['status'] === 413, 'Bound request size');
    check($server->handle($headers, '{"jsonrpc":"2.0","method":"notifications/initialized"}')['status'] === 202, 'Legacy notification has empty 202');
    check(!str_contains(MarkdownVisibility::filter("Before\n<ifAuth>\nSecret to EOF", false), 'Secret'), 'Unclosed ifAuth stays hidden');
    check(str_contains(MarkdownVisibility::filter("```md\n<ifAuth>\nExample\n</ifAuth>\n```", false), 'Example'), 'Fenced examples preserved');
    check(!str_contains(MarkdownVisibility::filter("<ifAuth>\n```text\nHidden code\n```\n</ifAuth>", false), 'Hidden code'), 'Code inside ifAuth stays hidden');
    $next = $keys->issue('alice', true);
    check($keys->authenticate($alice) === null && $keys->authenticate($next) !== null, 'Rotation invalidates old key');
    $taxKey = $keys->issue('alice');
    $tax = "---\ntaxonomy: true\n---\n:::taxonomi Ämnen\n- Teknik {#tech}\n  - Wiki {#wiki}\n<ifAuth>\n  - Secret {#secret}\n</ifAuth>\n:::";
    file_put_contents($root.'/content/terms.md',$tax);
    file_put_contents($root.'/content/private/terms.md',$tax);
    file_put_contents($root.'/content/locked.md',str_replace('taxonomy: true',"taxonomy: true\nrequire_login: true",$tax));
    $taxList=call($server,$taxKey,'list_taxonomies')['body']['result']->structuredContent;
    check(count($taxList['taxonomies'])===1&&$taxList['taxonomies'][0]['id']==='terms','Taxonomy discovery honors ACL and login');
    foreach(['tree','list','markdown'] as $format){
        $export=call($server,$taxKey,'read_taxonomy',['id'=>'terms','format'=>$format]);
        check($export['status']===200&&!str_contains(json_encode($export),'Secret'),'Taxonomy export filters ifAuth');
    }
    check(call($server,$taxKey,'read_taxonomy',['id'=>'private:terms'])['body']['result']->isError,'Private taxonomy denied');
    $apiHttp=['REQUEST_METHOD'=>'GET','HTTPS'=>'on','HTTP_AUTHORIZATION'=>'Bearer '.$taxKey];
    $api=TaxonomyApi::handle($server,$apiHttp,['id'=>'terms','format'=>'list']);
    check($api['status']===200&&count($api['body']['taxonomies'][0]['nodes'])===2,'REST flat export');
    check(TaxonomyApi::handle($server,array_replace($apiHttp,['HTTP_AUTHORIZATION'=>'Bearer wrong']),[])['status']===401,'REST requires personal key');
    check(TaxonomyApi::handle($server,$apiHttp,['id'=>'private:terms'])['status']===404,'REST private resource hidden');
    check(TaxonomyApi::handle($server,$apiHttp,['id'=>'terms','format'=>'bad'])['status']===400,'REST rejects unknown format');
    check(TaxonomyApi::handle($server,array_replace($apiHttp,['HTTP_ORIGIN'=>'https://evil.example']),[])['status']===403,'REST origin policy');
    $tableMd=":::table produits\n| ID | Value |\n| --- | --- |\n| 001 | Public |\n<ifAuth>\n| 002 | PRIVATE_CELL |\n</ifAuth>\n:::";
    file_put_contents($root.'/content/table-test.md',$tableMd);
    file_put_contents($root.'/content/private/table-test.md',$tableMd);
    $tables=call($server,$taxKey,'list_tables',['id'=>'table-test']);
    check($tables['body']['result']->structuredContent['tables'][0]['rowCount']===1,'MCP table discovery hides rows');
    foreach(['json','csv'] as $format){$export=call($server,$taxKey,'read_table',['id'=>'table-test','table'=>'produits','format'=>$format]);check($export['status']===200&&!str_contains(json_encode($export),'PRIVATE_CELL'),'MCP table formats filter ifAuth');}
    check(call($server,$taxKey,'read_table',['id'=>'private:table-test'])['body']['result']->isError,'MCP table ACL');
    $tableApi=TableApi::handle($server,$apiHttp,['id'=>'table-test','table'=>'produits','format'=>'csv']);
    check($tableApi['status']===200&&is_string($tableApi['body'])&&!str_contains($tableApi['body'],'PRIVATE_CELL'),'CSV API');
    check(TableApi::handle($server,array_replace($apiHttp,['HTTP_AUTHORIZATION'=>'Bearer wrong']),['id'=>'table-test'])['status']===401,'Table API key requirement');
    check(TableApi::handle($server,$apiHttp,['id'=>'private:table-test','table'=>'1'])['status']===404,'Table API ACL');
    check(TableApi::handle($server,$apiHttp,['id'=>'table-test','table'=>'1','format'=>'bad'])['status']===400,'Table format validation');
    $next=$taxKey;
    $keys->revoke('alice');
    check($keys->authenticate($next) === null, 'Revocation immediate');
    $alice = $keys->issue('alice');
    $bob = $keys->issue('bob', true);
    $auth->setUserGroups('bob', ['private-reader']);
    $loader = new PageLoader($root . '/content');
    $loader->saveRaw(new PageId('brief'), "---\nskill:\n  description: Test\n  include: [start, 'private:secret']\n---\n# Brief\nSummarize\n<ifAuth>\nHIDDEN_TASK\n</ifAuth>");
    $loader->saveRaw(new PageId('private:brief'), "---\nskill: true\n---\n# Private");
    $loader->saveRaw(new PageId('disabled'), "---\nskill:\n  enabled: false\n---\n# Disabled");
    $skills = call($server, $alice, 'list_skills')['body']['result']->structuredContent;
    check(array_column($skills['skills'], 'name') === ['Brief'], 'List only active, readable skills');
    $brief = call($server, $alice, 'read_skill', ['id'=>'brief'])['body']['result']->structuredContent;
    check(count($brief['references']) === 1 && !str_contains(json_encode($brief), 'HIDDEN'), 'Skill ACL and ifAuth');
    $brief = call($server, $bob, 'read_skill', ['id'=>'brief'])['body']['result']->structuredContent;
    check(count($brief['references']) === 2 && str_contains(json_encode($brief), 'HIDDEN_TASK'), 'Authorized references');
    $goal = "---\ntitle: Old\nokr:\n  team: Produkt\n  period: 2027-Q1\n  summary: {progress: 99}\n---\n"
        . "```md\n# Example\n- [x] Example\n```\n# **First** goal\n- [X] Done\n<!-- - [ ] Comment -->\n"
        . "## KR: Delivery\n- [ ] Work\n- [x] Plan\n<ifAuth>\n- [ ] SECRET_STEP\n</ifAuth>\n";
    $loader->saveRaw(new PageId('goal'), $goal);
    $saved = $loader->load(new PageId('goal'));
    check($saved['meta']['title'] === 'First goal' && $saved['meta']['okr']['summary']['progress'] == 75, 'First H1, public summary and equal KR weight');
    check(Okr::stamp($saved['raw']) === $saved['raw'], 'Idempotent OKR save');
    $loader->saveRaw(new PageId('goal2'), "---\nokr: true\n---\n# Second\n- [ ] Test\n");
    $loader->saveRaw(new PageId('empty'), "---\nokr: true\n---\n# Empty\n");
    $loader->saveRaw(new PageId('private:goal'), "---\nokr: true\n---\n# Secret goal\n- [x] Test");
    $loader->saveRaw(new PageId('hidden'), "---\nokr: true\nrequire_login: true\n---\n# Hidden goal\n- [x] Test");
    $report = call($server, $alice, 'list_okrs', ['groupBy'=>'team', 'limit'=>1])['body']['result']->structuredContent;
    check($report['summary']['objectives'] === 3 && $report['summary']['measured'] === 2 && $report['summary']['progress'] == 37.5, 'Aggregate before paging, ignore empty objectives');
    check(count($report['groups']) === 2 && $report['nextOffset'] === 1 && count($report['objectives']) === 1, 'Group totals before paging');
    $filtered = call($server, $alice, 'list_okrs', ['period'=>'2027-Q1', 'team'=>'Produkt'])['body']['result']->structuredContent;
    check($filtered['objectives'][0]['keyResults'][1]['progress'] == 50 && $filtered['summary']['total'] === 2, 'Filtered KR details');
    $member = call($server, $bob, 'list_okrs')['body']['result']->structuredContent;
    check($member['summary']['objectives'] === 5 && $member['objectives'][1]['summary']['progress'] == 66.67, 'ACL and ifAuth visibility');
    check(call($server, $alice, 'list_okrs', ['groupBy'=>'other'])['status'] === 400, 'Invalid OKR grouping');
    $loader->saveRaw(new PageId('goal'), Okr::changeState($saved, 'close'));
    $active = call($server, $alice, 'list_okrs', ['groupBy'=>'team','limit'=>1])['body']['result']->structuredContent;
    check($active['summary']['objectives'] === 2 && $active['summary']['progress'] == 0 && count($active['groups']) === 1, 'Exclude archived goals before grouping and paging');
    $expired = $keys->issue('alice');
    $keyPath = $root . '/users/mcp/' . substr(hash('sha256', 'alice'), 0, 32) . '.php';
    $stored = file_get_contents($keyPath);
    $stored = preg_replace('/"expires":\d+/', '"expires":1', $stored);
    file_put_contents($keyPath, $stored);
    check($keys->authenticate($expired) === null, 'Expired key denied');
    $next = $keys->issue('alice');
    $auth->setPassword('alice', 'changed-password');
    check($keys->authenticate($next) === null, 'Password change invalidates key');
    $next = $keys->issue('alice');
    $auth->deleteUser('alice');
    check($keys->authenticate($next) === null, 'Deletion invalidates key');
    $auth->setPassword('alice', 'changed-password');
    check($keys->authenticate($next) === null, 'Recreation does not restore old key');
    echo "PASS: MCP protocol, ACL, ifAuth, paths, key lifecycle and HTTP validation\n";
} finally {
    // Delete only files inside the unique test fixture directory.
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($iterator as $file) {
        if ($file->isDir() && !$file->isLink()) rmdir($file->getPathname()); else unlink($file->getPathname());
    }
    rmdir($root);
}
