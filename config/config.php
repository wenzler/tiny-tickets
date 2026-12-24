<?php

declare(strict_types=1);

/**
 * Runtime configuration for Tiny Tickets.
 *
 * Every value can be overridden with an environment variable so the same
 * code base works for local development and production without edits.
 */

$root = dirname(__DIR__);
$dataDir = getenv('TINY_TICKETS_DATA_DIR');
if ($dataDir === false || $dataDir === '') {
    $dataDir = $root . '/data';
} elseif (!str_starts_with($dataDir, '/') && preg_match('#^[A-Za-z]:[\\\\/]#', $dataDir) !== 1) {
    // Resolve relative data directories against the installation root so the
    // CLI and web server (which may have different working directories) always
    // use the same data tree.
    $dataDir = $root . '/' . preg_replace('#^\./#', '', $dataDir);
}

$coldArchiveDir = getenv('TINY_TICKETS_COLD_ARCHIVE_DIR');
if ($coldArchiveDir === false || $coldArchiveDir === '') {
    $coldArchiveDir = dirname(rtrim($dataDir, '/')) . '/' . basename(rtrim($dataDir, '/')) . '-cold-archive';
} elseif (!str_starts_with($coldArchiveDir, '/') && preg_match('#^[A-Za-z]:[\\\\/]#', $coldArchiveDir) !== 1) {
    $coldArchiveDir = $root . '/' . preg_replace('#^\./#', '', $coldArchiveDir);
}

$bool = static function (string $name, bool $default = false): bool {
    $value = getenv($name);
    if ($value === false || $value === '') {
        return $default;
    }
    return filter_var($value, FILTER_VALIDATE_BOOLEAN);
};

$str = static function (string $name, string $default = ''): string {
    $value = getenv($name);
    return ($value === false || $value === '') ? $default : (string) $value;
};

// URL path prefix when Tiny Tickets is served from a subdirectory (for example
// https://example.org/tickets). TINY_TICKETS_BASE_PATH overrides detection.
// Otherwise Apache/FPM tells us the front controller location through
// SCRIPT_NAME (`/tickets/index.php` -> `/tickets`). The built-in dev server
// reports `/index.php`, which yields the web root (`''`).
$basePath = trim($str('TINY_TICKETS_BASE_PATH', ''));
if ($basePath === '') {
    $scriptName = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));
    if (basename($scriptName) === 'index.php') {
        $scriptDir = rtrim(dirname($scriptName), '/');
        $basePath = ($scriptDir === '.' || $scriptDir === '/') ? '' : $scriptDir;
    }
}
$basePath = '/' . trim(preg_replace('#/+#', '/', '/' . $basePath) ?? '', '/');
if ($basePath === '/') {
    $basePath = '';
}

return [
    'root_dir' => $root,
    'config_dir' => __DIR__,
    'data_dir' => rtrim($dataDir, '/'),
    // Stage-2 long-term archive directory (kept outside the active tenant data tree).
    'cold_archive_dir' => rtrim($coldArchiveDir, '/'),
    'base_path' => $basePath,
    'debug' => $bool('TINY_TICKETS_DEBUG', false),
    // Demo/read-only deployment: reject mutating API calls cleanly and skip
    // non-essential login/token metadata writes. Combine with read-only data
    // directory permissions for defence in depth.
    'read_only' => $bool('TINY_TICKETS_READ_ONLY', false),
    'app_url' => rtrim($str('TINY_TICKETS_URL', ''), '/'),
    // Short-lived delegated app token lifetime (seconds, 1-3600) used when a
    // standalone app consumes another app's granted HTTP API on behalf of a user.
    'app_token_ttl' => (int) $str('TINY_TICKETS_APP_TOKEN_TTL', '300'),
    // SSRF guard override for outbound webhook URLs. Keep false in production;
    // set true only for trusted internal test receivers on an isolated network.
    'webhook_allow_private_hosts' => $bool('TINY_TICKETS_WEBHOOK_ALLOW_PRIVATE_HOSTS', false),
    'session' => [
        'name' => $str('TINY_TICKETS_SESSION_NAME', 'tiny_tickets_sid'),
        'lifetime' => 60 * 60 * 12,
        'same_site' => $str('TINY_TICKETS_SESSION_SAMESITE', 'Lax'),
        // Empty = automatic by HTTPS request; set 1/0 only for explicit proxy setups.
        'secure' => $str('TINY_TICKETS_SESSION_SECURE', ''),
    ],
    'security' => [
        // Enable HSTS only after HTTPS termination is verified for every route.
        'hsts' => $bool('TINY_TICKETS_HSTS', $bool('TINY_TICKETS_SECURITY_HSTS', false)),
        'hsts_max_age' => max(0, (int) $str('TINY_TICKETS_HSTS_MAX_AGE', '31536000')),
    ],
    'auth' => [
        // HTTP Basic authentication verified against the user's configured
        // backend (local secrets.json password hash or tenant LDAP/AD bind).
        // This also covers Apache Basic Auth (REMOTE_USER) when Apache forwards
        // the Authorization header (CGIPassAuth On). An established session is
        // authoritative, so an outer Apache fence with different credentials
        // does not block the Tiny Tickets login form. Set
        // TINY_TICKETS_AUTH_BASIC=0 to disable Basic provider authentication.
        'basic' => [
            'enabled' => $bool('TINY_TICKETS_AUTH_BASIC', true),
            'realm' => $str('TINY_TICKETS_AUTH_BASIC_REALM', 'Tiny Tickets'),
        ],
    ],
];
