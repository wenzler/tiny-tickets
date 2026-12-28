<?php

declare(strict_types=1);

namespace TinyTickets\Model;

use InvalidArgumentException;

/** Compiled screen metadata bound to an AppModel object/form/template/slots. */
final class ScreenDefinition
{
    public const KINDS = ['list', 'detail', 'create', 'edit', 'action', 'custom'];

    /** @param array<string,ScreenSlotDefinition> $slots @param array<string,mixed> $metadata */
    public function __construct(
        public readonly string $id,
        public readonly string $object,
        public readonly string $kind,
        public readonly string $title = '',
        public readonly string $subtitle = '',
        public readonly ?string $form = null,
        public readonly ?string $template = null,
        public readonly array $slots = [],
        public readonly array $metadata = [],
    ) {
        if (trim($id) === '' || trim($object) === '') {
            throw new InvalidArgumentException('Screen requires id and object.');
        }
        if (!in_array($kind, self::KINDS, true)) {
            throw new InvalidArgumentException('Invalid screen kind for ' . $id . ': ' . $kind);
        }
        foreach ($slots as $slot) {
            if (!$slot instanceof ScreenSlotDefinition) {
                throw new InvalidArgumentException('Screen ' . $id . ' contains an invalid slot descriptor.');
            }
        }
    }

    public static function fromArray(array $data): self
    {
        $slots = [];
        foreach (is_array($data['slots'] ?? null) ? $data['slots'] : [] as $key => $rawSlot) {
            if ($rawSlot instanceof ScreenSlotDefinition) {
                $slots[$rawSlot->id] = $rawSlot;
                continue;
            }
            if (!is_array($rawSlot)) {
                continue;
            }
            if (!isset($rawSlot['id']) && is_string($key)) {
                $rawSlot['id'] = $key;
            }
            $slot = ScreenSlotDefinition::fromArray($rawSlot);
            $slots[$slot->id] = $slot;
        }
        return new self(
            id: trim((string) ($data['id'] ?? '')),
            object: trim((string) ($data['object'] ?? '')),
            kind: (string) ($data['kind'] ?? 'list'),
            title: (string) ($data['title'] ?? ''),
            subtitle: (string) ($data['subtitle'] ?? ''),
            form: isset($data['form']) && is_string($data['form']) && trim($data['form']) !== '' ? trim($data['form']) : null,
            template: isset($data['template']) && is_string($data['template']) && trim($data['template']) !== '' ? trim($data['template']) : null,
            slots: $slots,
            metadata: is_array($data['metadata'] ?? null) ? $data['metadata'] : [],
        );
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'object' => $this->object,
            'kind' => $this->kind,
            'title' => $this->title,
            'subtitle' => $this->subtitle,
            'form' => $this->form,
            'template' => $this->template,
            'slots' => array_map(static fn (ScreenSlotDefinition $s): array => $s->toArray(), array_values($this->slots)),
            'metadata' => $this->metadata,
        ];
    }
}
