<?php

declare(strict_types=1);

namespace TinyTickets\Model;

use InvalidArgumentException;

/** Invalidation/cache dependency declaration used by policy/result contracts. */
final class DependencyDefinition
{
    public const TYPES = ['principal', 'role', 'role_pack', 'team', 'relation', 'attribute', 'ownership', 'acl', 'role_slot', 'object', 'state', 'workflow', 'time', 'policy', 'app', 'context'];

    public function __construct(
        public readonly string $type,
        public readonly string $key,
        public readonly bool $versioned = true,
        public readonly ?string $version = null,
    ) {
        if (!in_array($type, self::TYPES, true)) {
            throw new InvalidArgumentException('Invalid dependency type: ' . $type);
        }
        if (trim($key) === '') {
            throw new InvalidArgumentException('Dependency requires a key.');
        }
    }

    public static function fromArray(array $data): self
    {
        if (is_string($data)) {
            return new self('context', trim($data));
        }
        return new self(
            type: (string) ($data['type'] ?? 'context'),
            key: trim((string) ($data['key'] ?? $data['id'] ?? '')),
            versioned: (bool) ($data['versioned'] ?? true),
            version: isset($data['version']) && is_scalar($data['version']) ? (string) $data['version'] : null,
        );
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'type' => $this->type,
            'key' => $this->key,
            'versioned' => $this->versioned,
            'version' => $this->version,
        ];
    }
}
