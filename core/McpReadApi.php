<?php
/** Use the MCP authentication, schema validation and visibility rules for HTTP too. */
final class McpReadApi
{
    public static function handle(McpServer $server, array $http, array $query, string $tool): array
    {
        $method = $http['REQUEST_METHOD'] ?? 'GET';
        if (!in_array($method, ['GET', 'OPTIONS'], true)) {
            return ['status' => 405, 'headers' => ['Allow' => 'GET, OPTIONS', 'Cache-Control' => 'no-store'], 'body' => ['error' => 'Use GET']];
        }
        foreach (['offset', 'limit'] as $key) {
            if (isset($query[$key]) && is_string($query[$key]) && preg_match('/^[0-9]{1,6}$/D', $query[$key])) {
                $query[$key] = (int)$query[$key];
            }
        }
        $http['REQUEST_METHOD'] = $method === 'OPTIONS' ? 'OPTIONS' : 'POST';
        $http['CONTENT_TYPE'] = 'application/json';
        $http['HTTP_ACCEPT'] = 'application/json, text/event-stream';
        $http['HTTP_MCP_PROTOCOL_VERSION'] = '2025-11-25';
        $response = $server->handle($http, json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => $tool, 'arguments' => (object)$query]], JSON_THROW_ON_ERROR));
        if (isset($response['headers']['Access-Control-Allow-Methods'])) $response['headers']['Access-Control-Allow-Methods'] = 'GET, OPTIONS';
        if ($response['body']['result']->isError ?? false) {
            $response['status'] = 404;
            $response['body'] = ['error' => 'Not found'];
        } elseif (isset($response['body']['result'])) $response['body'] = $response['body']['result']->structuredContent;
        elseif (isset($response['body']['error'])) $response['body'] = ['error' => $response['body']['error']['message']];
        return $response;
    }
}
