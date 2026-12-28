<?php

declare(strict_types=1);

namespace TinyTickets\Model;

use InvalidArgumentException;

/** Explicit non-object-method route classification (public/auth/provider). */
final class RouteDefinition
{
    public const METHODS = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'];
    public const CLASSIFICATIONS = ['public', 'auth', 'provider'];

    /** @param array<string,mixed> $metadata */
    public function __construct(
        public readonly string $id,
        public readonly string $httpMethod,
        public readonly string $path,
        public readonly string $classification,
        public readonly mixed $handler,
        public readonly string $description = '',
        public readonly array $metadata = [],
    ) {
        if (trim($id) === '' || trim($path) === '') {
            throw new InvalidArgumentException('Route requires id and path.');
        }
        if (!in_array($httpMethod, self::METHODS, true)) {
            throw new InvalidArgumentException('Invalid route HTTP method for ' . $id . ': ' . $httpMethod);
        }
        if (!in_array($classification, self::CLASSIFICATIONS, true)) {
            throw new InvalidArgumentException('Invalid route classification for ' . $id . ': ' . $classification);
        }
        if ((!is_string($handler) || trim($handler) === '') && !is_callable($handler)) {
            throw new InvalidArgumentException('Route ' . $id . ' requires a handler binding.');
        }
    }

    public static function fromArray(array $data): self
    {
        return new self(
            id: trim((string) ($data['id'] ?? '')),
            httpMethod: strtoupper(trim((string) ($data['httpMethod'] ?? $data['method'] ?? 'GET'))),
            path: trim((string) ($data['path'] ?? '')),
            classification: trim((string) ($data['classification'] ?? '')),
            handler: $data['handler'] ?? null,
            description: (string) ($data['description'] ?? ''),
            metadata: is_array($data['metadata'] ?? null) ? $data['metadata'] : [],
        );
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'httpMethod' => $this->httpMethod,
            'path' => $this->path,
            'classification' => $this->classification,
            'handler' => is_string($this->handler) ? $this->handler : 'callable',
            'description' => $this->description,
            'metadata' => $this->metadata,
        ];
    }
}
