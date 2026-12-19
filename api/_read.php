<?php
declare(strict_types=1);
if (!isset($tool)) { http_response_code(404); exit; }
ini_set('display_errors', '0');
$root = dirname(__DIR__);
spl_autoload_register(static function (string $class) use ($root): void {
    if (preg_match('/^[A-Za-z][A-Za-z0-9]*$/D', $class) && is_file($root . '/core/' . $class . '.php')) require_once $root . '/core/' . $class . '.php';
});
try {
    $auth = new Auth($root . '/data/users/users.php', true, 30, false);
    $keys = new McpKeys($root . '/data/users/mcp', $auth);
    $content = new McpContent($root . '/content', $auth,
        new NamespaceResolver(Helpers::loadConfig($root . '/config/namespaces.php')),
        new Acl(Helpers::loadConfig($root . '/config/acl.php')['groups'] ?? []));
    $response = McpReadApi::handle(new McpServer($keys, $content, Helpers::loadConfig($root . '/config/mcp.php')), $_SERVER, $_GET, $tool);
} catch (Throwable) {
    $response = ['status' => 500, 'headers' => ['Cache-Control' => 'no-store'], 'body' => ['error' => 'Internal server error']];
}
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
http_response_code($response['status']);
foreach ($response['headers'] as $name => $value) header($name . ': ' . $value);
if (is_string($response['body'])) echo $response['body'];
elseif ($response['body'] !== null) echo json_encode($response['body'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
