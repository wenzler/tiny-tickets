<?php

declare(strict_types=1);

namespace TinyTickets\Model;

use InvalidArgumentException;

/** Declarative custom/generic screen region slot binding. */
final class ScreenSlotDefinition
{
    /** @param array<string,mixed> $metadata */
    public function __construct(
        public readonly string $id,
        public readonly string $region,
        public readonly string $component,
        public readonly string $kind = 'custom',
        public readonly ?string $label = null,
        public readonly array $metadata = [],
    ) {
        if (trim($id) === '' || trim($region) === '' || trim($component) === '') {
            throw new InvalidArgumentException('Screen slot requires id, region and component.');
        }
        if (!in_array($kind, ['custom', 'builtin'], true)) {
            throw new InvalidArgumentException('Invalid screen slot kind for ' . $id . ': ' . $kind);
        }
    }

    public static function fromArray(array $data): self
    {
        return new self(
            id: trim((string) ($data['id'] ?? '')),
            region: trim((string) ($data['region'] ?? '')),
            component: trim((string) ($data['component'] ?? '')),
            kind: (string) ($data['kind'] ?? 'custom'),
            label: isset($data['label']) && is_string($data['label']) && trim($data['label']) !== '' ? trim($data['label']) : null,
            metadata: is_array($data['metadata'] ?? null) ? $data['metadata'] : [],
        );
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'region' => $this->region,
            'component' => $this->component,
            'kind' => $this->kind,
            'label' => $this->label,
            'metadata' => $this->metadata,
        ];
    }
}
