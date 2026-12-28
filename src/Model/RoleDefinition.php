<?php

declare(strict_types=1);

namespace TinyTickets\Model;

use InvalidArgumentException;

/** App-owned capability role definition (no UI routes/views). */
final class RoleDefinition
{
    public const ACTOR_KINDS = ['user', 'service_account', 'delegated_app', 'actorless_provider'];

    /** @param string[] $capabilities @param string[] $allowedScopes @param string[] $allowedActorKinds @param array<string,mixed> $objectHints @param array<string,mixed> $metadata */
    public function __construct(
        public readonly string $id,
        public readonly string $label,
        public readonly string $description = '',
        public readonly array $capabilities = [],
        public readonly array $allowedScopes = ['tenant'],
        public readonly array $allowedActorKinds = ['user'],
        public readonly array $objectHints = [],
        public readonly array $metadata = [],
    ) {
        if (trim($id) === '' || trim($label) === '') {
            throw new InvalidArgumentException('Role requires id and label.');
        }
        foreach ($allowedActorKinds as $kind) {
            if (!in_array($kind, self::ACTOR_KINDS, true)) {
                throw new InvalidArgumentException('Invalid role actor kind for ' . $id . ': ' . $kind);
            }
        }
    }

    public static function fromArray(array $data): self
    {
        $list = static function (mixed $value, array $default = []): array {
            $out = [];
            foreach (is_array($value) ? $value : $default as $item) {
                if (is_string($item) && trim($item) !== '') {
                    $out[] = trim($item);
                }
            }
            return array_values(array_unique($out));
        };
        return new self(
            id: trim((string) ($data['id'] ?? '')),
            label: trim((string) ($data['label'] ?? $data['id'] ?? '')),
            description: (string) ($data['description'] ?? ''),
            capabilities: $list($data['capabilities'] ?? []),
            allowedScopes: $list($data['allowedScopes'] ?? ['tenant'], ['tenant']),
            allowedActorKinds: $list($data['allowedActorKinds'] ?? ['user'], ['user']),
            objectHints: is_array($data['objectHints'] ?? null) ? $data['objectHints'] : [],
            metadata: is_array($data['metadata'] ?? null) ? $data['metadata'] : [],
        );
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'label' => $this->label,
            'description' => $this->description,
            'capabilities' => $this->capabilities,
            'allowedScopes' => $this->allowedScopes,
            'allowedActorKinds' => $this->allowedActorKinds,
            'objectHints' => $this->objectHints,
            'metadata' => $this->metadata,
        ];
    }
}
