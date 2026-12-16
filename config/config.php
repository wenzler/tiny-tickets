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

$mailTransport = strtolower($str('TINY_TICKETS_MAIL_TRANSPORT', 'log'));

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
    'base_path' => $basePath,
    'debug' => $bool('TINY_TICKETS_DEBUG', false),
    'app_url' => rtrim($str('TINY_TICKETS_URL', ''), '/'),
    'session' => [
        'name' => 'tiny_tickets_sid',
        'lifetime' => 60 * 60 * 12,
    ],
    'auth' => [
        // HTTP Basic authentication verified against the password hashes in
        // secrets.json. This also covers Apache Basic Auth (REMOTE_USER) when
        // Apache forwards the Authorization header (CGIPassAuth On). Set
        // TINY_TICKETS_AUTH_BASIC=0 to disable it and rely on form/session
        // login only. Additional providers (for example LDAP) can be added to
        // App::makeAuthManager() without touching controllers or the UI.
        'basic' => [
            'enabled' => $bool('TINY_TICKETS_AUTH_BASIC', true),
            'realm' => $str('TINY_TICKETS_AUTH_BASIC_REALM', 'Tiny Tickets'),
        ],
    ],
    'mail' => [
        // log: write messages to data/mail.log (great for development)
        // mail: hand off to PHP's mail() function
        // smtp: deliver through the SMTP server configured below
        'transport' => in_array($mailTransport, ['log', 'mail', 'smtp'], true) ? $mailTransport : 'log',
        'from_email' => $str('TINY_TICKETS_MAIL_FROM', 'no-reply@tiny-tickets.local'),
        'from_name' => $str('TINY_TICKETS_MAIL_FROM_NAME', 'Tiny Tickets'),
        'log_file' => rtrim($dataDir, '/') . '/mail.log',
        'smtp' => [
            'host' => $str('TINY_TICKETS_SMTP_HOST', '127.0.0.1'),
            'port' => (int) $str('TINY_TICKETS_SMTP_PORT', '587'),
            'encryption' => strtolower($str('TINY_TICKETS_SMTP_ENCRYPTION', 'tls')), // tls, ssl or none
            'username' => $str('TINY_TICKETS_SMTP_USERNAME', ''),
            'password' => $str('TINY_TICKETS_SMTP_PASSWORD', ''),
            'timeout' => (int) $str('TINY_TICKETS_SMTP_TIMEOUT', '10'),
        ],
    ],
];
