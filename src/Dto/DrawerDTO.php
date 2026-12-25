<?php
declare(strict_types=1);
namespace TinyTickets\Dto;

/** A Doc Drawer space (drawer). */
final class DrawerDTO
{
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $key,
        public string $name,
        public string $description,
        public string $visibility,
        public string $createdBy,
        public string $createdAt,
        public string $updatedAt,
        public bool $archived = false,
        /** @var array<int, array{principalType:string,principalId:string,role:string}> */
        public array $access = [],
        /** @var array<int, array<string, mixed>> */
        public array $accessEvents = [],
        public ?string $teamId = null,
    ) {
    }

    public static function fromArray(array $d): self
    {
        $visibility = (string) ($d['visibility'] ?? 'tenant');
        if (!in_array($visibility, ['tenant', 'restricted'], true)) {
            $visibility = 'tenant';
        }
        $access = [];
        if (is_array($d['access'] ?? null)) {
            foreach ($d['access'] as $entry) {
                if (!is_array($entry)) {
                    continue;
                }
                $pt = (string) ($entry['principalType'] ?? '');
                $pid = trim((string) ($entry['principalId'] ?? ''));
                $role = (string) ($entry['role'] ?? '');
                if (in_array($pt, ['user', 'group', 'directory_group'], true) && $pid !== '' && $role !== '') {
                    $access[] = ['principalType' => $pt, 'principalId' => $pid, 'role' => $role];
                }
            }
        }
        $accessEvents = [];
        if (is_array($d['accessEvents'] ?? null)) {
            foreach ($d['accessEvents'] as $event) {
                if (is_array($event)) {
                    $accessEvents[] = $event;
                }
            }
        }
        return new self(
            (string) ($d['id'] ?? ''),
            (string) ($d['tenantId'] ?? ''),
            strtoupper(trim((string) ($d['key'] ?? ''))),
            (string) ($d['name'] ?? ''),
            (string) ($d['description'] ?? ''),
            $visibility,
            (string) ($d['createdBy'] ?? ''),
            (string) ($d['createdAt'] ?? ''),
            (string) ($d['updatedAt'] ?? ''),
            (bool) ($d['archived'] ?? false),
            $access,
            $accessEvents,
            isset($d['teamId']) && $d['teamId'] !== '' ? (string) $d['teamId'] : null,
        );
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id, 'tenantId' => $this->tenantId, 'key' => $this->key,
            'name' => $this->name, 'description' => $this->description,
            'visibility' => $this->visibility, 'createdBy' => $this->createdBy,
            'createdAt' => $this->createdAt, 'updatedAt' => $this->updatedAt, 'archived' => $this->archived,
            'access' => array_values($this->access),
            'accessEvents' => array_values($this->accessEvents),
            'teamId' => $this->teamId,
        ];
    }
}
