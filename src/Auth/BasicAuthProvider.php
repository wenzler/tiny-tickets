<?php

declare(strict_types=1);

namespace TinyTickets\Auth;

use TinyTickets\Core\HttpException;
use TinyTickets\Core\Request;
use TinyTickets\Dto\UserDTO;
use TinyTickets\Services\LoginThrottle;
use TinyTickets\Support\Input;

/**
 * HTTP Basic authentication verified through CredentialVerifier (local
 * secrets.json password hash or the tenant's LDAP/AD directory bind).
 *
 * It supports three equivalent ways to present credentials:
 *  - a standard `Authorization: Basic base64(email:password)` header (curl,
 *    API clients, Apache with CGIPassAuth On, or direct browser Basic auth);
 *  - PHP_AUTH_USER / PHP_AUTH_PW for SAPIs that expose those instead;
 *  - Apache Basic Auth: when REMOTE_USER is present, the Basic username must
 *    match REMOTE_USER and the same Basic password is still verified against
 *    the configured Tiny Tickets backend. A rejected credential returns a JSON
 *    401 without a second WWW-Authenticate challenge, so an outer Apache
 *    fence with different credentials cannot trap the browser in a prompt loop.
 *
 * The same LoginThrottle as the login form protects against password guessing.
 */
final class BasicAuthProvider implements AuthProviderInterface
{
    public function __construct(
        private readonly CredentialVerifier $passwords,
        private readonly LoginThrottle $throttle,
        private readonly bool $enabled = true,
        private readonly string $realm = 'Tiny Tickets',
    ) {
    }

    public function name(): string
    {
        return 'basic';
    }

    public function credentialsFingerprint(Request $request): ?string
    {
        if (!$this->enabled) {
            return null;
        }
        $credentials = $this->extractCredentials($request);
        $remoteUser = $this->remoteUser($request);
        if ($credentials === null) {
            return $remoteUser !== null
                ? hash('sha256', 'basic|remote-user-without-password|' . strtolower($remoteUser))
                : null;
        }
        return hash('sha256', 'basic|' . strtolower($credentials['username']) . '|' . $credentials['password'] . '|' . strtolower((string) $remoteUser));
    }

    public function authenticate(Request $request): ?UserDTO
    {
        if (!$this->enabled) {
            return null;
        }

        $credentials = $this->extractCredentials($request);
        $remoteUser = $this->remoteUser($request);

        if ($credentials === null) {
            if ($remoteUser !== null) {
                throw $this->unauthorized(
                    'Apache authenticated the request with REMOTE_USER but did not forward the Basic password. Enable CGIPassAuth On so Tiny Tickets can verify the forwarded password against the configured user backend.',
                    'basic_credentials_missing'
                );
            }
            return null;
        }

        $email = Input::normalizeEmail($credentials['username']);
        if ($remoteUser !== null && Input::normalizeEmail($remoteUser) !== $email) {
            throw $this->unauthorized(
                'The Apache REMOTE_USER does not match the Basic authentication username. Use the user email address as the Apache username.',
                'invalid_basic_credentials'
            );
        }
        if ($email === '' || $credentials['password'] === '') {
            throw $this->unauthorized('Invalid basic authentication credentials.', 'invalid_basic_credentials');
        }

        // The SPA probes /api/auth/session on every boot. An outer Apache Basic
        // fence can legitimately carry different credentials; probing must not
        // consume the login throttle or lock out the Tiny Tickets login form.
        $isSessionProbe = $request->path === '/api/auth/session';
        if (!$isSessionProbe) {
            $this->throttle->assertAllowed($request->ip, $email);
        }
        $user = $this->passwords->verify($email, $credentials['password']);
        if ($user === null) {
            if (!$isSessionProbe) {
                $this->throttle->recordFailure($request->ip, $email);
            }
            throw $this->unauthorized(
                'Invalid basic authentication credentials. The Basic password must match your configured Tiny Tickets credentials.',
                'invalid_basic_credentials'
            );
        }
        if (!$isSessionProbe) {
            $this->throttle->recordSuccess($request->ip, $email);
        }
        return $user;
    }

    /**
     * @return array{username:string, password:string}|null
     */
    private function extractCredentials(Request $request): ?array
    {
        $header = $request->header('authorization');
        if (is_string($header) && preg_match('/^\s*Basic\s+(.+)$/i', $header, $matches) === 1) {
            $decoded = base64_decode(trim($matches[1]), true);
            if ($decoded === false) {
                throw $this->unauthorized('The Basic authentication header is malformed.', 'invalid_basic_credentials');
            }
            $separator = strpos($decoded, ':');
            if ($separator === false) {
                throw $this->unauthorized('The Basic authentication header is malformed.', 'invalid_basic_credentials');
            }
            return [
                'username' => substr($decoded, 0, $separator),
                'password' => substr($decoded, $separator + 1),
            ];
        }
        if ($request->phpAuthUser !== null && $request->phpAuthUser !== '') {
            return [
                'username' => $request->phpAuthUser,
                'password' => (string) ($request->phpAuthPassword ?? ''),
            ];
        }
        return null;
    }

    private function remoteUser(Request $request): ?string
    {
        $value = $request->remoteUser;
        return $value !== null && trim($value) !== '' ? trim($value) : null;
    }

    /**
     * Rejected Basic credentials are reported as a JSON 401 without a
     * WWW-Authenticate challenge. The challenge would make the browser prompt
     * for a second password (or retry the same Apache credential) in an
     * endless loop when Apache is only fencing the app; Apache supplies its
     * own challenge before Tiny Tickets is reached.
     */
    private function unauthorized(string $message, string $code): HttpException
    {
        return new HttpException(401, $code, $message);
    }
}
