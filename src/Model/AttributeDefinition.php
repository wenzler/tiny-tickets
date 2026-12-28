<?php

declare(strict_types=1);

namespace TinyTickets\Model;

use InvalidArgumentException;

/** Typed context/resource/action/environment/workflow attribute declaration. */
final class AttributeDefinition
{
    public const NAMESPACES = ['subject', 'team', 'resource', 'action', 'environment', 'workflow', 'time', 'role_slot'];
    public const TYPES = ['string', 'integer', 'number', 'boolean', 'datetime', 'enum', 'reference', 'string_list'];
    public const SOURCES = ['stored', 'computed', 'context', 'relation', 'workflow', 'environment'];

    /** @param string[] $enum @param array<string,mixed> $metadata */
    public function __construct(
        public readonly string $id,
        public readonly string $label,
        public readonly string $namespace,
        public readonly string $type = 'string',
        public readonly string $source = 'stored',
        public readonly ?string $object = null,
        public readonly ?string $relation = null,
        public readonly array $enum = [],
        public readonly array $metadata = [],
    ) {
        if (trim($id) === '' || trim($label) === '') {
            throw new InvalidArgumentException('Attribute requires id and label.');
        }
        if (!in_array($namespace, self::NAMESPACES, true)) {
            throw new InvalidArgumentException('Invalid attribute namespace for ' . $id . ': ' . $namespace);
        }
        if (!in_array($type, self::TYPES, true)) {
            throw new InvalidArgumentException('Invalid attribute type for ' . $id . ': ' . $type);
        }
        if (!in_array($source, self::SOURCES, true)) {
            throw new InvalidArgumentException('Invalid attribute source for ' . $id . ': ' . $source);
        }
    }

    public static function fromArray(array $data): self
    {
        $enum = [];
        foreach (is_array($data['enum'] ?? null) ? $data['enum'] : [] as $value) {
            if (is_string($value) && trim($value) !== '') {
                $enum[] = trim($value);
            }
        }
        return new self(
            id: trim((string) ($data['id'] ?? '')),
            label: trim((string) ($data['label'] ?? '')),
            namespace: (string) ($data['namespace'] ?? 'resource'),
            type: (string) ($data['type'] ?? 'string'),
            source: (string) ($data['source'] ?? 'stored'),
            object: isset($data['object']) && is_string($data['object']) && trim($data['object']) !== '' ? trim($data['object']) : null,
            relation: isset($data['relation']) && is_string($data['relation']) && trim($data['relation']) !== '' ? trim($data['relation']) : null,
            enum: array_values(array_unique($enum)),
            metadata: is_array($data['metadata'] ?? null) ? $data['metadata'] : [],
        );
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'label' => $this->label,
            'namespace' => $this->namespace,
            'type' => $this->type,
            'source' => $this->source,
            'object' => $this->object,
            'relation' => $this->relation,
            'enum' => $this->enum,
            'metadata' => $this->metadata,
        ];
    }
}
