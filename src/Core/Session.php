<?php

declare(strict_types=1);

namespace TinyTickets\Core;

/**
 * Thin wrapper around PHP's native session storage. Sessions hold only the
 * authenticated user id, the active tenant id and the CSRF token.
 */
final class Session
{
    private bool $started = false;
    private ?\SessionHandlerInterface $sharedHandler = null;

    public function __construct(private readonly array $config)
    {
    }

    /** Bind a shared session save handler (HA modes) before the session starts. */
    public function useSharedHandler(\SessionHandlerInterface $handler): void
    {
        if (!$this->started) {
            $this->sharedHandler = $handler;
        }
    }

    public function usesSharedHandler(): bool
    {
        return $this->sharedHandler !== null;
    }

    public function start(Request $request): void
    {
        if ($this->started || session_status() === PHP_SESSION_ACTIVE) {
            $this->started = true;
            return;
        }

        if ($this->sharedHandler !== null) {
            session_set_save_handler($this->sharedHandler, true);
        }
        session_name((string) ($this->config['name'] ?? 'tiny_tickets_sid'));
        session_set_cookie_params($this->cookieOptions($request));
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.cookie_httponly', '1');
        ini_set('session.gc_maxlifetime', (string) max(60, (int) ($this->config['lifetime'] ?? 43200)));
        session_start();
        $this->started = true;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $_SESSION[$key] ?? $default;
    }

    public function set(string $key, mixed $value): void
    {
        $_SESSION[$key] = $value;
    }

    public function forget(string $key): void
    {
        unset($_SESSION[$key]);
    }

    public function regenerate(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
    }

    public function destroy(): void
    {
        $_SESSION = [];
        if (ini_get('session.use_cookies') && !headers_sent()) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', [
                'expires' => time() - 42000,
                'path' => $params['path'] ?: '/',
                'domain' => $params['domain'] ?? '',
                'secure' => (bool) ($params['secure'] ?? false),
                'httponly' => (bool) ($params['httponly'] ?? true),
                'samesite' => $params['samesite'] ?? 'Lax',
            ]);
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
    }

    /** @return array{lifetime:int,path:string,secure:bool,httponly:bool,samesite:string} */
    public function cookieOptions(Request $request): array
    {
        $devicePath = '/' . trim($request->basePath, '/');
        $devicePath = $devicePath === '/' ? '' : $devicePath;
        $cookiePath = $devicePath . '/';
        if ($request->resolvedTenantSlug !== null && $request->resolvedTenantSlug !== '') {
            $cookiePath = $devicePath . '/t/' . rawurlencode($request->resolvedTenantSlug);
        }
        $sameSite = ucfirst(strtolower(trim((string) ($this->config['same_site'] ?? 'Lax'))));
        if (!in_array($sameSite, ['Lax', 'Strict', 'None'], true)) {
            $sameSite = 'Lax';
        }
        $secureConfig = $this->config['secure'] ?? '';
        $secure = is_bool($secureConfig)
            ? $secureConfig
            : (trim((string) $secureConfig) === '' ? $this->isHttps($request) : filter_var($secureConfig, FILTER_VALIDATE_BOOLEAN));
        if ($sameSite === 'None') {
            $secure = true;
        }
        return [
            'lifetime' => 0,
            'path' => $cookiePath,
            'secure' => $secure,
            'httponly' => true,
            'samesite' => $sameSite,
        ];
    }

    private function isHttps(Request $request): bool
    {
        $https = $request->header('x-forwarded-proto');
        if ($https !== null) {
            return strtolower(trim(explode(',', $https)[0])) === 'https';
        }
        return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    }
}
