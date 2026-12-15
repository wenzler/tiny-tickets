<?php

declare(strict_types=1);

/**
 * Tiny PSR-4 style autoloader. The application has no Composer dependency so
 * it can be dropped on any PHP 8.1+ host with the bundled front-end assets.
 */
spl_autoload_register(static function (string $class): void {
    $prefix = 'TinyTickets\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }

    $relative = substr($class, strlen($prefix));
    $file = __DIR__ . '/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($file)) {
        require $file;
    }
});
