<?php

declare(strict_types=1);

namespace TinyTickets\Model;

use InvalidArgumentException;

/** One declared field on an AppModel object. */
final class FieldDefinition
{
    public const TYPES = ['string', 'integer', 'number', 'boolean', 'datetime', 'enum', 'reference', 'string_list', 'json'];
    public const SOURCES = ['stored', 'computed', 'context', 'relation'];

    /** @param array<string,mixed> $metadata */
    public function __construct(
        public readonly string $name,
        public readonly string $type = 'string',
        public readonly string $source = 'stored',
        public readonly ?string $relation = null,
        public readonly array $metadata = [],
    ) {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_.]*$/', $name) !== 1) {
            throw new InvalidArgumentException('Invalid AppModel field name: ' . $name);
        }
        if (!in_array($type, self::TYPES, true)) {
            throw new InvalidArgumentException('Invalid AppModel field type for ' . $name . ': ' . $type);
        }
        if (!in_array($source, self::SOURCES, true)) {
            throw new InvalidArgumentException('Invalid AppModel field source for ' . $name . ': ' . $source);
        }
    }

    public static function fromArray(string $name, mixed $data): self
    {
        if (is_string($data)) {
            $data = ['type' => $data];
        }
        if (!is_array($data)) {
            $data = [];
        }
        return new self(
            name: $name,
            type: (string) ($data['type'] ?? 'string'),
            source: (string) ($data['source'] ?? 'stored'),
            relation: isset($data['relation']) && is_string($data['relation']) && trim($data['relation']) !== '' ? trim($data['relation']) : null,
            metadata: is_array($data['metadata'] ?? null) ? $data['metadata'] : [],
        );
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        $out = [
            'name' => $this->name,
            'type' => $this->type,
            'source' => $this->source,
        ];
        if ($this->relation !== null) {
            $out['relation'] = $this->relation;
        }
        if ($this->metadata !== []) {
            $out['metadata'] = $this->metadata;
        }
        return $out;
    }
}
