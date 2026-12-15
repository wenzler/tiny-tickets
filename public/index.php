<?php

declare(strict_types=1);

/**
 * Tiny Tickets front controller.
 *
 * Apache/Nginx should serve `public/` as the document root and forward every
 * non-file request here. API requests are handled by TinyTickets\App; all
 * other GET requests receive the minimal HTML shell, which the JS application
 * assembles into the full UI.
 */

$root = dirname(__DIR__);
require $root . '/src/Autoload.php';

$config = require $root . '/config/config.php';

// Security headers for both the API and the HTML shell.
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; font-src 'self'; connect-src 'self'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'");

$request = \TinyTickets\Core\Request::capture();

if (str_starts_with($request->path, '/api/') || $request->path === '/api') {
    $app = new \TinyTickets\App($config);
    $app->handle($request)->send();
    return;
}

// Unknown non-API files should be a plain 404, not the SPA shell.
if ($request->path !== '/' && !str_starts_with($request->path, '/index.php') && str_contains(basename($request->path), '.')) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Not found';
    return;
}

$version = (string) max(
    (int) @filemtime(__DIR__ . '/assets/css/app.css'),
    (int) @filemtime(__DIR__ . '/assets/js/app.js'),
    1
);

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-cache');
?>
<!DOCTYPE html>
<html lang="en" data-bs-theme="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="dark light">
    <meta name="description" content="Tiny Tickets — a small, data-driven IT service management incident desk.">
    <title>Tiny Tickets</title>
    <script src="/assets/js/theme-init.js?v=<?= $version ?>"></script>
    <link rel="icon" href="/assets/favicon.svg" type="image/svg+xml">
    <link rel="stylesheet" href="/assets/vendor/bootstrap/bootstrap.min.css">
    <link rel="stylesheet" href="/assets/vendor/bootstrap-icons/bootstrap-icons.min.css">
    <link rel="stylesheet" href="/assets/vendor/bootstrap-table/bootstrap-table.min.css">
    <link rel="stylesheet" href="/assets/css/app.css?v=<?= $version ?>">
</head>
<body>
    <div id="app" class="app-root">
        <div class="app-boot" role="status" aria-live="polite">
            <div class="spinner-border text-primary" aria-hidden="true"></div>
            <p class="mt-3 mb-0 text-body-secondary">Starting Tiny Tickets…</p>
        </div>
    </div>
    <noscript>
        <div class="container py-5">
            <div class="alert alert-warning">Tiny Tickets is a JavaScript application. Please enable JavaScript to continue.</div>
        </div>
    </noscript>
    <script src="/assets/vendor/jquery/jquery.min.js"></script>
    <script src="/assets/vendor/bootstrap/bootstrap.bundle.min.js"></script>
    <script src="/assets/vendor/bootstrap-table/bootstrap-table.min.js"></script>
    <script type="module" src="/assets/js/app.js?v=<?= $version ?>"></script>
</body>
</html>
