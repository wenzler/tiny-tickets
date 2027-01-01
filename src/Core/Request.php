<?php

declare(strict_types=1);

namespace TinyTickets\Core;

final class Request
{
    private ?array $jsonCache = null;
    private bool $jsonParsed = false;

    /**
     * @param array<string, mixed> $query
     * @param array<string, string> $headers
     * @param array<string, string> $cookies
     */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $query = [],
        public readonly array $headers = [],
        public readonly string $rawBody = '',
        public readonly array $cookies = [],
        public readonly string $ip = '0.0.0.0',
        /** Server-asserted identity from Apache Basic Auth / SSO, if present. */
        public readonly ?string $remoteUser = null,
        /** PHP_AUTH_USER / PHP_AUTH_PW fallbacks for environments that strip the Authorization header. */
        public readonly ?string $phpAuthUser = null,
        public readonly ?string $phpAuthPassword = null,
        /** URL path prefix when installed in a subdirectory, e.g. `/tickets` ('' at the web root). */
        public readonly string $basePath = '',
        /** Parsed application/x-www-form-urlencoded or multipart form fields. */
        public readonly array $form = [],
        /** Normalised single-file uploads from $_FILES keyed by field name. */
        public readonly array $files = [],
        /** Tenant slug extracted from an explicit /t/<slug>/ path prefix, if any. */
        public readonly ?string $resolvedTenantSlug = null,
    ) {
    }

    /**
     * Resolve the request URI path to an application-relative path, removing
     * the installation prefix when Tiny Tickets is served from a subdirectory.
     */
    public static function resolvePath(string $uriPath, string $basePath = ''): string
    {
        $path = rawurldecode($uriPath);
        $basePath = '/' . trim(str_replace('\\', '/', $basePath), '/');
        if ($basePath === '/') {
            $basePath = '';
        }
        if ($basePath !== '') {
            if ($path === $basePath) {
                $path = '/';
            } elseif (str_starts_with($path, $basePath . '/')) {
                $path = substr($path, strlen($basePath));
            }
        }
        return '/' . trim($path, '/');
    }

    /**
     * Split an application-relative path into its optional /t/<slug> tenant
     * realm prefix and the remaining application path.
     *
     * @return array{slug:?string,prefix:string,remainder:string}
     */
    public static function tenantPathParts(string $path): array
    {
        if (preg_match('#^/t/([A-Za-z0-9][A-Za-z0-9-]{0,31})(/.*)?$#', $path, $matches) === 1) {
            $slug = strtolower($matches[1]);
            $remainder = isset($matches[2]) && $matches[2] !== '' ? $matches[2] : '/';
            return ['slug' => $slug, 'prefix' => '/t/' . $slug, 'remainder' => $remainder];
        }
        return ['slug' => null, 'prefix' => '', 'remainder' => $path];
    }

    public static function capture(string $basePath = ''): self
    {
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $uriPath = parse_url($uri, PHP_URL_PATH);
        $path = self::resolvePath(is_string($uriPath) ? $uriPath : '/', $basePath);
        $basePath = '/' . trim(str_replace('\\', '/', $basePath), '/');
        if ($basePath === '/') {
            $basePath = '';
        }

        $headers = [];
        if (function_exists('getallheaders')) {
            $rawHeaders = getallheaders();
            if (is_array($rawHeaders)) {
                foreach ($rawHeaders as $name => $value) {
                    $headers[strtolower((string) $name)] = (string) $value;
                }
            }
        }
        foreach ($_SERVER as $key => $value) {
            if (str_starts_with((string) $key, 'HTTP_')) {
                $name = strtolower(str_replace('_', '-', substr((string) $key, 5)));
                if (!isset($headers[$name])) {
                    $headers[$name] = (string) $value;
                }
            }
        }
        if (isset($_SERVER['CONTENT_TYPE'])) {
            $headers['content-type'] = (string) $_SERVER['CONTENT_TYPE'];
        }
        if (isset($_SERVER['CONTENT_LENGTH'])) {
            $headers['content-length'] = (string) $_SERVER['CONTENT_LENGTH'];
        }

        $cookies = [];
        foreach ($_COOKIE as $name => $value) {
            if (is_string($value)) {
                $cookies[(string) $name] = $value;
            }
        }

        $rawBody = (string) file_get_contents('php://input');

        $remoteUser = $_SERVER['REMOTE_USER'] ?? $_SERVER['REDIRECT_REMOTE_USER'] ?? null;
        $phpAuthUser = $_SERVER['PHP_AUTH_USER'] ?? null;
        $phpAuthPassword = $_SERVER['PHP_AUTH_PW'] ?? null;

        $form = [];
        foreach (($_POST ?? []) as $key => $value) {
            if (is_string($key) && is_scalar($value)) {
                $form[$key] = (string) $value;
            }
        }
        $files = [];
        foreach (($_FILES ?? []) as $field => $entry) {
            if (!is_string($field) || !is_array($entry)) {
                continue;
            }
            if (isset($entry['name']) && is_array($entry['name'])) {
                continue; // Multiple-file fields are intentionally unsupported.
            }
            $files[$field] = [
                'name' => (string) ($entry['name'] ?? ''),
                'type' => (string) ($entry['type'] ?? ''),
                'tmp_name' => (string) ($entry['tmp_name'] ?? ''),
                'error' => (int) ($entry['error'] ?? UPLOAD_ERR_NO_FILE),
                'size' => (int) ($entry['size'] ?? 0),
            ];
        }

        return new self(
            $method,
            $path,
            $_GET,
            $headers,
            $rawBody,
            $cookies,
            (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'),
            is_string($remoteUser) && $remoteUser !== '' ? $remoteUser : null,
            is_string($phpAuthUser) && $phpAuthUser !== '' ? $phpAuthUser : null,
            is_string($phpAuthPassword) ? $phpAuthPassword : null,
            $basePath,
            $form,
            $files,
        );
    }

    public function withPath(string $path, ?string $resolvedTenantSlug = null): self
    {
        return new self(
            $this->method,
            $path,
            $this->query,
            $this->headers,
            $this->rawBody,
            $this->cookies,
            $this->ip,
            $this->remoteUser,
            $this->phpAuthUser,
            $this->phpAuthPassword,
            $this->basePath,
            $this->form,
            $this->files,
            $resolvedTenantSlug ?? $this->resolvedTenantSlug,
        );
    }

    public function header(string $name, ?string $default = null): ?string
    {
        return $this->headers[strtolower($name)] ?? $default;
    }

    public function query(string $key, mixed $default = null): mixed
    {
        return $this->query[$key] ?? $default;
    }

    public function queryString(string $key, ?string $default = null): ?string
    {
        $value = $this->query[$key] ?? null;
        return is_scalar($value) ? trim((string) $value) : $default;
    }

    public function queryInt(string $key, int $default, int $min = 0, int $max = PHP_INT_MAX): int
    {
        $value = $this->query[$key] ?? null;
        if (!is_scalar($value) || preg_match('/^-?\d+$/', trim((string) $value)) !== 1) {
            return $default;
        }
        return max($min, min($max, (int) $value));
    }

    public function formValue(string $key, string $default = ''): string
    {
        $value = $this->form[$key] ?? null;
        return is_string($value) ? trim($value) : $default;
    }

    /** @return array{name:string,type:string,tmp_name:string,error:int,size:int}|null */
    public function file(string $field): ?array
    {
        $file = $this->files[$field] ?? null;
        return is_array($file) ? $file : null;
    }

    /**
     * Decode the JSON request body. Empty bodies become an empty array.
     *
     * @return array<string, mixed>
     */
    public function json(): array
    {
        if ($this->jsonParsed) {
            return $this->jsonCache ?? [];
        }
        $this->jsonParsed = true;
        $raw = trim($this->rawBody);
        if ($raw === '') {
            $this->jsonCache = [];
            return [];
        }
        try {
            $decoded = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw HttpException::badRequest('The request body is not valid JSON.', 'invalid_json');
        }
        if (!is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
            throw HttpException::badRequest('The request body must be a JSON object.', 'invalid_json');
        }
        $this->jsonCache = $decoded;
        return $decoded;
    }
}
