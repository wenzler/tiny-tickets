<?php

declare(strict_types=1);

namespace TinyTickets\Model;

use InvalidArgumentException;

/** Typed bounded relationship declaration backed by a canonical resolver. */
final class RelationDefinition
{
    public const TRAVERSALS = ['direct', 'subtree', 'inherited'];

    /** @param array<string,mixed> $metadata */
    public function __construct(
        public readonly string $id,
        public readonly string $label,
        public readonly string $fromType = '*',
        public readonly string $toType = '*',
        public readonly string $scopeKind = 'owner',
        public readonly string $traversal = 'direct',
        public readonly string $resolver = 'ownership',
        public readonly int $maxDepth = 1,
        public readonly array $metadata = [],
    ) {
        if (trim($id) === '' || trim($label) === '') {
            throw new InvalidArgumentException('Relation requires id and label.');
        }
        if (!in_array($traversal, self::TRAVERSALS, true)) {
            throw new InvalidArgumentException('Invalid relation traversal for ' . $id . ': ' . $traversal);
        }
        if ($maxDepth < 1 || $maxDepth > 10) {
            throw new InvalidArgumentException('Relation maxDepth must be between 1 and 10 for ' . $id);
        }
        if (trim($resolver) === '') {
            throw new InvalidArgumentException('Relation requires a canonical resolver: ' . $id);
        }
    }

    public static function fromArray(array $data): self
    {
        return new self(
            id: trim((string) ($data['id'] ?? '')),
            label: trim((string) ($data['label'] ?? '')),
            fromType: trim((string) ($data['fromType'] ?? '*')) ?: '*',
            toType: trim((string) ($data['toType'] ?? '*')) ?: '*',
            scopeKind: trim((string) ($data['scopeKind'] ?? 'owner')) ?: 'owner',
            traversal: (string) ($data['traversal'] ?? 'direct'),
            resolver: trim((string) ($data['resolver'] ?? 'ownership')) ?: 'ownership',
            maxDepth: (int) ($data['maxDepth'] ?? 1),
            metadata: is_array($data['metadata'] ?? null) ? $data['metadata'] : [],
        );
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'label' => $this->label,
            'fromType' => $this->fromType,
            'toType' => $this->toType,
            'scopeKind' => $this->scopeKind,
            'traversal' => $this->traversal,
            'resolver' => $this->resolver,
            'maxDepth' => $this->maxDepth,
            'metadata' => $this->metadata,
        ];
    }
}
