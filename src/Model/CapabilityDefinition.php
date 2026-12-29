<?php

declare(strict_types=1);

namespace TinyTickets\Model;

use InvalidArgumentException;

/** Framework/app capability descriptor generated or declared for object/method operations. */
final class CapabilityDefinition
{
    public const ACTOR_KINDS = ['user', 'service_account', 'delegated_app', 'actorless_provider'];
    public const SOURCES = ['declared', 'generated'];

    /** @param string[] $scopeKinds @param string[] $actorKinds @param string[] $aliases @param string[] $implies @param string[] $attributes @param string[] $relations @param array<string,mixed> $metadata */
    public function __construct(
        public readonly string $id,
        public readonly string $label,
        public readonly string $description = '',
        public readonly ?string $object = null,
        public readonly ?string $operation = null,
        public readonly string $source = 'declared',
        public readonly string $family = '',
        public readonly array $scopeKinds = [],
        public readonly array $actorKinds = [],
        public readonly array $aliases = [],
        public readonly array $implies = [],
        public readonly array $attributes = [],
        public readonly array $relations = [],
        public readonly array $metadata = [],
    ) {
        if (trim($id) === '' || trim($label) === '') {
            throw new InvalidArgumentException('Capability requires id and label.');
        }
        if (!in_array($source, self::SOURCES, true)) {
            throw new InvalidArgumentException('Invalid capability source for ' . $id . ': ' . $source);
        }
    }

    public static function fromArray(array $data): self
    {
        $list = static function (mixed $value): array {
            $out = [];
            foreach (is_array($value) ? $value : [] as $item) {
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
            object: isset($data['object']) && is_string($data['object']) && trim($data['object']) !== '' ? trim($data['object']) : null,
            operation: isset($data['operation']) && is_string($data['operation']) && trim($data['operation']) !== '' ? trim($data['operation']) : null,
            source: (string) ($data['source'] ?? 'declared'),
            family: trim((string) ($data['family'] ?? '')),
            scopeKinds: $list($data['scopeKinds'] ?? []),
            actorKinds: $list($data['actorKinds'] ?? []),
            aliases: $list($data['aliases'] ?? []),
            implies: $list($data['implies'] ?? []),
            attributes: $list($data['attributes'] ?? []),
            relations: $list($data['relations'] ?? []),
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
            'object' => $this->object,
            'operation' => $this->operation,
            'source' => $this->source,
            'family' => $this->family,
            'scopeKinds' => $this->scopeKinds,
            'actorKinds' => $this->actorKinds,
            'aliases' => $this->aliases,
            'implies' => $this->implies,
            'attributes' => $this->attributes,
            'relations' => $this->relations,
            'metadata' => $this->metadata,
        ];
    }
}
