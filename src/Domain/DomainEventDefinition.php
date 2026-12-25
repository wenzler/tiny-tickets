<?php

declare(strict_types=1);

namespace TinyTickets\Domain;

/** Declarative domain event contract (producer, version, entity shape and sanitizer). */
final class DomainEventDefinition
{
    /** @param array<string,mixed> $metadata */
    public function __construct(
        public readonly string $appId,
        public readonly string $type,
        public readonly int $version = 1,
        public readonly string $entityType = '',
        public readonly ?string $entityIdKey = null,
        public readonly ?string $referenceKey = null,
        public readonly ?\Closure $sanitizer = null,
        public readonly array $metadata = [],
    ) {
    }

    /** @param array<string,mixed> $payload @return array<string,mixed> */
    public function sanitize(array $payload): array
    {
        $clean = $this->sanitizer !== null
            ? ($this->sanitizer)($payload)
            : DomainEventSanitizer::sanitizePayload($payload);
        return is_array($clean) ? $clean : [];
    }

    /** @param array<string,mixed> $payload @return array{type:string,id:?string,reference:?string}|null */
    public function entity(array $payload): ?array
    {
        if ($this->entityType === '') {
            return null;
        }
        $id = $this->entityIdKey !== null ? ($payload[$this->entityIdKey] ?? null) : null;
        $reference = $this->referenceKey !== null ? ($payload[$this->referenceKey] ?? null) : null;
        return [
            'type' => $this->entityType,
            'id' => is_scalar($id) && (string) $id !== '' ? (string) $id : null,
            'reference' => is_scalar($reference) && (string) $reference !== '' ? (string) $reference : null,
        ];
    }
}
