<?php

declare(strict_types=1);

namespace TinyTickets\Apps;

/**
 * Declarative provider operation contract used by local dispatch and the core
 * provider HTTP dispatcher. Providers declare metadata and a handler once;
 * scopes, actorless allowance, idempotency/mutating shape and aliases are
 * enforced/derived by core.
 */
final class AppProviderOperation
{
    public readonly \Closure $handler;

    /**
     * @param callable(\TinyTickets\App,\TinyTickets\Dto\AuthContextDTO,string,array<string,mixed>):mixed $handler
     * @param string[] $scopes
     * @param array<int, array{method:string,path:string}> $aliases
     * @param array<string,mixed> $response
     */
    public function __construct(
        public readonly string $provider,
        public readonly string $name,
        callable $handler,
        public readonly array $scopes = [],
        public readonly bool $actorless = false,
        public readonly bool $mutating = false,
        public readonly ?bool $idempotent = null,
        public readonly ?string $httpMethod = null,
        public readonly ?string $path = null,
        public readonly array $aliases = [],
        public readonly int $successStatus = 200,
        public readonly array $response = [],
        public readonly ?string $description = null,
        public readonly string $apiVersion = 'v1',
        public readonly bool $deprecated = false,
        public readonly ?string $deprecatedSince = null,
        public readonly ?string $replacement = null,
        /** True when the operation handler owns idempotency receipts (e.g. provider callbacks). */
        public readonly bool $providerManagedIdempotency = false,
    ) {
        $this->handler = \Closure::fromCallable($handler);
        if (trim($apiVersion) === '' || preg_match('/^v[0-9]+$/', $apiVersion) !== 1) {
            throw new \InvalidArgumentException('Provider operation API version must use the vN format.');
        }
        if (trim($provider) === '' || preg_match('/^[a-z0-9_-]+$/', $provider) !== 1) {
            throw new \InvalidArgumentException('Provider operation requires a valid provider id.');
        }
        if (trim($name) === '' || preg_match('/^[A-Za-z0-9_.-]+$/', $name) !== 1) {
            throw new \InvalidArgumentException('Provider operation requires a valid operation name.');
        }
        if ($successStatus < 200 || $successStatus > 299) {
            throw new \InvalidArgumentException('Provider operation success status must be 2xx.');
        }
    }

    public function method(): string
    {
        $method = strtoupper(trim((string) ($this->httpMethod ?? ($this->mutating ? 'POST' : 'GET'))));
        if (!in_array($method, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            throw new \InvalidArgumentException('Unsupported provider operation HTTP method: ' . $method);
        }
        return $method;
    }

    public function isIdempotent(): bool
    {
        return $this->idempotent ?? !$this->mutating;
    }

    public function defaultPath(): string
    {
        if (is_string($this->path) && trim($this->path) !== '') {
            return $this->path;
        }
        return '/api/apps/' . rawurlencode($this->provider) . '/' . rawurlencode($this->name);
    }

    /** @return array<string,mixed> */
    public function metadata(): array
    {
        return [
            'provider' => $this->provider,
            'name' => $this->name,
            'scopes' => array_values($this->scopes),
            'actorless' => $this->actorless,
            'mutating' => $this->mutating,
            'idempotent' => $this->isIdempotent(),
            'httpMethod' => $this->method(),
            'path' => $this->defaultPath(),
            'aliases' => array_values($this->aliases),
            'successStatus' => $this->successStatus,
            'response' => $this->response,
            'description' => $this->description,
            'apiVersion' => $this->apiVersion,
            'deprecated' => $this->deprecated,
            'deprecatedSince' => $this->deprecatedSince,
            'replacement' => $this->replacement,
            'idempotency' => $this->mutating ? ($this->providerManagedIdempotency ? 'provider_managed' : 'gateway_managed') : 'read_only',
            'idempotencyKey' => $this->mutating ? 'supported' : 'not_applicable',
            'versionPrecondition' => 'optional:If-Match',
        ];
    }
}
