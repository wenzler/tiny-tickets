<?php
declare(strict_types=1);

// Router for PHP's built-in test server used by external Doc Drawer connector tests.
$stateFile = getenv('TT_FAKE_CONNECTOR_STATE') ?: (sys_get_temp_dir() . '/tt-fake-connector-state');
$state = is_file($stateFile) ? trim((string) file_get_contents($stateFile)) : 'state-one';
$path = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');
$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$auth = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? '');

header('Content-Type: application/json; charset=utf-8');

if (str_starts_with($path, '/jira/rest/api/2/search')) {
    if ($auth !== 'Basic ' . base64_encode('svc:secret')) {
        http_response_code(401);
        echo json_encode(['error' => 'fake auth failure', 'leak' => 'JIRA_SECRET_BODY']);
        exit;
    }
    $jql = (string) ($_GET['jql'] ?? '');
    echo json_encode([
        'issues' => [
            ['key' => 'OPS-1', 'fields' => ['summary' => 'Issue for ' . $jql, 'status' => ['name' => 'Open'], 'issuetype' => ['name' => 'Task'], 'priority' => ['name' => 'High'], 'assignee' => ['displayName' => 'Dana'], 'updated' => '2026-12-19T10:00:00Z']],
            ['key' => 'OPS-2', 'fields' => ['summary' => 'Second ' . $state, 'status' => ['name' => 'Done'], 'issuetype' => ['name' => 'Bug'], 'priority' => ['name' => 'Low'], 'assignee' => null, 'updated' => '2026-12-19T11:00:00Z']],
        ],
        'total' => 2,
    ]);
    exit;
}

if ($path === '/json/items' && $method === 'GET') {
    if ($auth !== 'Bearer tok123') {
        http_response_code(401);
        echo json_encode(['error' => 'fake bearer failure', 'leak' => 'JSON_TOKEN_BODY']);
        exit;
    }
    $q = (string) ($_GET['q'] ?? '');
    echo json_encode([
        'items' => [
            ['id' => '1', 'name' => 'Item for ' . $q, 'hidden' => 'NO_LEAK_FIELD', 'nested' => ['value' => 'v1']],
            ['id' => '2', 'name' => 'State ' . $state, 'hidden' => 'NO_LEAK_FIELD', 'nested' => ['value' => 'v2']],
        ],
        'total' => 2,
    ]);
    exit;
}

if ($path === '/json/search' && $method === 'POST') {
    if ($auth !== 'Bearer tok123') {
        http_response_code(401);
        echo json_encode(['error' => 'fake bearer failure', 'leak' => 'JSON_TOKEN_BODY']);
        exit;
    }
    $body = json_decode((string) file_get_contents('php://input'), true);
    $query = is_array($body) ? (string) ($body['query'] ?? '') : '';
    echo json_encode(['results' => [['id' => 'r1', 'title' => 'Search ' . $query . ' ' . $state]]]);
    exit;
}

if ($path === '/html/page') {
    header('Content-Type: text/html; charset=utf-8');
    echo '<html><body><script>alert(1)</script><h1>External HTML</h1><a href="https://example.com/docs">Docs</a><a href="javascript:alert(2)">Bad</a><div onclick="steal()">Click</div><iframe src="https://evil.example/"></iframe><p>State ' . htmlspecialchars($state, ENT_QUOTES, 'UTF-8') . '</p></body></html>';
    exit;
}

if ($path === '/fail') {
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'RAW_UPSTREAM_SECRET_BODY sk-secret-credential';
    exit;
}

if ($path === '/big') {
    header('Content-Type: application/json; charset=utf-8');
    echo str_repeat('x', 20000);
    exit;
}

http_response_code(404);
echo json_encode(['error' => 'fake route missing']);
