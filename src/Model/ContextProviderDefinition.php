<?php

declare(strict_types=1);

namespace TinyTickets\Model;

use InvalidArgumentException;

/** Declares a standard/app context provider and the attributes/relations it supplies. */
final class ContextProviderDefinition
{
    public const SOURCES = ['request', 'object', 'workflow', 'environment', 'computed', 'app'];

    /** @param string[] $attributes @param string[] $relations @param array<string,mixed> $metadata */
    public function __construct(
        public readonly string $id,
        public readonly string $label,
        public readonly string $description = '',
        public readonly string $source = 'object',
        public readonly array $attributes = [],
        public readonly array $relations = [],
        public readonly array $metadata = [],
    ) {
        if (trim($id) === '' || trim($label) === '') {
            throw new InvalidArgumentException('Context provider requires id and label.');
        }
        if (!in_array($source, self::SOURCES, true)) {
            throw new InvalidArgumentException('Invalid context provider source for ' . $id . ': ' . $source);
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
            label: trim((string) ($data['label'] ?? '')),
            description: (string) ($data['description'] ?? ''),
            source: (string) ($data['source'] ?? 'object'),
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
            'source' => $this->source,
            'attributes' => $this->attributes,
            'relations' => $this->relations,
            'metadata' => $this->metadata,
        ];
    }
}
