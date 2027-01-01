<?php

declare(strict_types=1);

/**
 * Tiny Tickets front controller.
 *
 * Apache/Nginx should serve `public/` as the document root (or alias it into a
 * subdirectory) and forward every non-file request here. API requests are
 * handled by TinyTickets\App; all other GET requests receive the minimal HTML
 * shell, which the JS application assembles into the full UI.
 */

$root = dirname(__DIR__);
require $root . '/src/Autoload.php';

$config = require $root . '/config/config.php';
$basePath = (string) ($config['base_path'] ?? '');
$esc = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$assetBase = $basePath . '/assets';

// Security headers for both the API and the HTML shell.
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; font-src 'self'; connect-src 'self'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'");
if (!empty($config['security']['hsts'])) {
    header('Strict-Transport-Security: max-age=' . max(0, (int) ($config['security']['hsts_max_age'] ?? 31536000)) . '; includeSubDomains');
}

$request = \TinyTickets\Core\Request::capture($basePath);

// Tenant realm path prefix /t/<slug>/...: API requests are dispatched to the
// app (which resolves and strips the prefix); shell requests keep the prefix
// in the API base meta so the SPA always talks to the same tenant realm.
$tenantPath = \TinyTickets\Core\Request::tenantPathParts($request->path);
$tenantPrefix = $tenantPath['prefix'];
$tenantRemainder = $tenantPath['remainder'];
$apiBasePath = $basePath . $tenantPrefix;

if (str_starts_with($request->path, '/api/') || $request->path === '/api' || str_starts_with($tenantRemainder, '/api/') || $tenantRemainder === '/api') {
    $app = new \TinyTickets\App($config);
    $app->handle($request)->send();
    return;
}

if ($tenantPrefix !== '') {
    $request = new \TinyTickets\Core\Request(
        $request->method,
        '/',
        $request->query,
        $request->headers,
        $request->rawBody,
        $request->cookies,
        $request->ip,
        $request->remoteUser,
        $request->phpAuthUser,
        $request->phpAuthPassword,
        $request->basePath,
        $request->form,
        $request->files,
        $tenantPath['slug']
    );
}

// Unknown non-API files should be a plain 404, not the SPA shell.
if ($request->path !== '/' && !str_starts_with($request->path, '/index.php') && str_contains(basename($request->path), '.')) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Not found';
    return;
}

$assetVersionFiles = [
    __DIR__ . '/assets/css/tokens.css',
    __DIR__ . '/assets/css/app.css',
    __DIR__ . '/assets/css/components.css',
    __DIR__ . '/assets/css/plugins.css',
    __DIR__ . '/assets/js/app.js',
];
foreach (['/assets/js', '/assets/css'] as $assetDir) {
    $dir = __DIR__ . $assetDir;
    if (!is_dir($dir)) {
        continue;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($iterator as $file) {
        if ($file instanceof SplFileInfo && $file->isFile() && in_array(strtolower($file->getExtension()), ['js', 'mjs', 'css'], true)) {
            $assetVersionFiles[] = $file->getPathname();
        }
    }
}
$version = (string) max(array_map(static fn (string $file): int => (int) @filemtime($file), $assetVersionFiles) ?: [1]);

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-cache');
?>
<!DOCTYPE html>
<html lang="en" data-bs-theme="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="dark light">
    <meta name="description" content="Tiny Tickets - a small, data-driven IT service management incident desk.">
    <meta name="tiny-tickets-base-path" content="<?= $esc($apiBasePath) ?>">
    <title>Tiny Tickets</title>
    <script src="<?= $esc($assetBase) ?>/js/theme-init.js?v=<?= $version ?>"></script>
    <link rel="icon" href="<?= $esc($assetBase) ?>/favicon.svg" type="image/svg+xml">
    <link rel="stylesheet" href="<?= $esc($assetBase) ?>/vendor/bootstrap/bootstrap.min.css">
    <link rel="stylesheet" href="<?= $esc($assetBase) ?>/vendor/bootstrap-icons/bootstrap-icons.min.css">
    <link rel="stylesheet" href="<?= $esc($assetBase) ?>/vendor/bootstrap-table/bootstrap-table.min.css">
    <link rel="stylesheet" href="<?= $esc($assetBase) ?>/css/tokens.css?v=<?= $version ?>">
    <link rel="stylesheet" href="<?= $esc($assetBase) ?>/css/app.css?v=<?= $version ?>">
    <link rel="stylesheet" href="<?= $esc($assetBase) ?>/css/components.css?v=<?= $version ?>">
    <link rel="stylesheet" href="<?= $esc($assetBase) ?>/css/plugins.css?v=<?= $version ?>">
</head>
<body>
    <div id="app" class="app-root">
        <div class="app-boot" role="status" aria-live="polite">
            <div class="spinner-border text-primary" aria-hidden="true"></div>
            <p class="mt-3 mb-0 text-body-secondary">Starting Tiny Tickets...</p>
        </div>
    </div>
    <noscript>
        <div class="container py-5">
            <div class="alert alert-warning">Tiny Tickets is a JavaScript application. Please enable JavaScript to continue.</div>
        </div>
    </noscript>
    <script src="<?= $esc($assetBase) ?>/vendor/jquery/jquery.min.js"></script>
    <script src="<?= $esc($assetBase) ?>/vendor/bootstrap/bootstrap.bundle.min.js"></script>
    <script src="<?= $esc($assetBase) ?>/vendor/bootstrap-table/bootstrap-table.min.js"></script>
    <script type="module" src="<?= $esc($assetBase) ?>/js/app.js?v=<?= $version ?>"></script>
</body>
</html>
