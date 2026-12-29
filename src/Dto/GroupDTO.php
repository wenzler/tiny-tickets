<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/**
 * A support group inside one tenant. `routingCursor` persists the round-robin
 * position between routing decisions.
 */
final class GroupDTO
{
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $name,
        public string $code,
        public string $description,
        public ?string $email,
        public string $routingStrategy,
        public int $routingCursor,
        public bool $active,
        public string $createdAt,
        public string $updatedAt,
        public ?string $externalId = null,
        public string $kind = 'team',
        public ?string $parentId = null,
        /** @var string[] */
        public array $managerIds = [],
        /** @var string[] */
        public array $deputyIds = [],
    ) {
    }

    public static function fromArray(array $data): self
    {
        foreach (['kind', 'parentId', 'managerIds', 'deputyIds'] as $field) {
            if (!array_key_exists($field, $data)) {
                throw new \RuntimeException('Group record is not in the current framework format (missing ' . $field . '); run php bin/migrate-framework-model offline.');
            }
        }
        if (!is_array($data['managerIds']) || !is_array($data['deputyIds']) || ($data['parentId'] !== null && !is_string($data['parentId']))) {
            throw new \RuntimeException('Group record is not in the current framework format (invalid hierarchy fields); run php bin/migrate-framework-model offline.');
        }
        return new self(
            (string) ($data['id'] ?? ''),
            (string) ($data['tenantId'] ?? ''),
            (string) ($data['name'] ?? ''),
            (string) ($data['code'] ?? ''),
            (string) ($data['description'] ?? ''),
            isset($data['email']) && $data['email'] !== '' ? (string) $data['email'] : null,
            (string) ($data['routingStrategy'] ?? 'round_robin'),
            (int) ($data['routingCursor'] ?? 0),
            (bool) ($data['active'] ?? true),
            (string) ($data['createdAt'] ?? ''),
            (string) ($data['updatedAt'] ?? ''),
            isset($data['externalId']) && $data['externalId'] !== '' ? (string) $data['externalId'] : null,
            trim((string) ($data['kind'] ?? 'team')) !== '' ? trim((string) ($data['kind'] ?? 'team')) : 'team',
            isset($data['parentId']) && is_string($data['parentId']) && trim($data['parentId']) !== '' ? trim($data['parentId']) : null,
            self::idList($data['managerIds'] ?? []),
            self::idList($data['deputyIds'] ?? []),
        );
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'tenantId' => $this->tenantId,
            'name' => $this->name,
            'code' => $this->code,
            'description' => $this->description,
            'email' => $this->email,
            'routingStrategy' => $this->routingStrategy,
            'routingCursor' => $this->routingCursor,
            'active' => $this->active,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
            'externalId' => $this->externalId,
            'kind' => $this->kind,
            'parentId' => $this->parentId,
            'managerIds' => $this->managerIds,
            'deputyIds' => $this->deputyIds,
        ];
    }

    /** @return string[] */
    private static function idList(mixed $value): array
    {
        $out = [];
        foreach (is_array($value) ? $value : [] as $item) {
            if ((is_string($item) || is_int($item)) && trim((string) $item) !== '') {
                $id = trim((string) $item);
                if (!in_array($id, $out, true)) {
                    $out[] = $id;
                }
            }
        }
        return $out;
    }
}
