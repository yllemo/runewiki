<?php
/** REST facade over the same authenticated read-only service as MCP. */
class TableApi
{
    public static function handle(McpServer $server, array $http, array $query): array
    {
        $method = $http['REQUEST_METHOD'] ?? 'GET';
        if (!in_array($method, ['GET', 'OPTIONS'], true)) return ['status' => 405, 'headers' => ['Allow' => 'GET, OPTIONS', 'Cache-Control' => 'no-store'], 'body' => ['error' => 'Use GET']];
        $csv = ($query['format'] ?? null) === 'csv';
        if ($csv) $query['format'] = 'json';
        $args = []; $read = array_key_exists('table', $query) || array_key_exists('format', $query);
        foreach ($query as $key => $value) {
            if (!in_array($key, $read ? ['id', 'table', 'format'] : ['id'], true) || !is_string($value))
                return ['status' => 400, 'headers' => ['Cache-Control' => 'no-store'], 'body' => ['error' => 'Invalid query']];
            if (in_array($key, ['offset', 'limit'], true)) {
                if (!ctype_digit($value) || strlen($value) > 6) return ['status' => 400, 'headers' => ['Cache-Control' => 'no-store'], 'body' => ['error' => 'Invalid pagination']];
                $value = (int)$value;
            }
            $args[$key] = $value;
        }
        $http['REQUEST_METHOD'] = $method === 'OPTIONS' ? 'OPTIONS' : 'POST';
        $http['CONTENT_TYPE'] = 'application/json';
        $http['HTTP_ACCEPT'] = 'application/json, text/event-stream';
        $http['HTTP_MCP_PROTOCOL_VERSION'] = '2025-11-25';
        $response = $server->handle($http, json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => $read ? 'read_table' : 'list_tables', 'arguments' => (object)$args]], JSON_THROW_ON_ERROR));
        if (isset($response['headers']['Access-Control-Allow-Methods'])) $response['headers']['Access-Control-Allow-Methods'] = 'GET, OPTIONS';
        $result = $response['body']['result'] ?? null;
        if ($result) {
            if ($result->isError) { $response['status'] = 404; $response['body'] = ['error' => 'Table unavailable']; }
            else {
                $response['body'] = $result->structuredContent;
                if ($csv) {
                    $response['body'] = MarkdownTable::csv($response['body']);
                    $response['headers']['Content-Type'] = 'text/csv; charset=utf-8';
                    $response['headers']['Content-Disposition'] = 'attachment; filename="table.csv"';
                }
            }
        } elseif (isset($response['body']['error'])) $response['body'] = ['error' => $response['body']['error']['message']];
        return $response;
    }
}
