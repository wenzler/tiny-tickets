<?php

declare(strict_types=1);

/**
 * Router script for PHP's built-in development server:
 *
 *   php -S 127.0.0.1:8080 -t public public/router.php
 *
 * Existing static files are served by the built-in server; every other
 * request is handled by public/index.php.
 */

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$file = __DIR__ . (is_string($path) ? $path : '/');
if ($path !== '/' && is_file($file)) {
    return false;
}

require __DIR__ . '/index.php';
