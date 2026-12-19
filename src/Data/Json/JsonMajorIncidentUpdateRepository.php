<?php
declare(strict_types=1);
namespace TinyTickets\Data\Json;

use TinyTickets\Contracts\MajorIncidentUpdateRepositoryInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Dto\MajorIncidentUpdateDTO;

final class JsonMajorIncidentUpdateRepository implements MajorIncidentUpdateRepositoryInterface
{
    private const FILE = 'major_incident_updates.json';
    private const DEFAULT_DOC = ['version' => 1, 'items' => []];

    public function __construct(private readonly StorageInterface $store)
    {
    }

    public function forTenant(string $tenantId): array
    {
        $out = [];
        foreach (($this->store->readTenant($tenantId, self::FILE, self::DEFAULT_DOC)['items'] ?? []) as $item) {
            if (is_array($item) && ($item['tenantId'] ?? null) === $tenantId) {
                $out[] = MajorIncidentUpdateDTO::fromArray($item);
            }
        }
        usort($out, static fn (MajorIncidentUpdateDTO $a, MajorIncidentUpdateDTO $b): int => [$a->createdAt, $a->id] <=> [$b->createdAt, $b->id]);
        return $out;
    }

    public function forTicket(string $tenantId, string $ticketId): array
    {
        return array_values(array_filter(
            $this->forTenant($tenantId),
            static fn (MajorIncidentUpdateDTO $u): bool => $u->ticketId === $ticketId
        ));
    }

    public function find(string $tenantId, string $id): ?MajorIncidentUpdateDTO
    {
        foreach ($this->forTenant($tenantId) as $update) {
            if ($update->id === $id) {
                return $update;
            }
        }
        return null;
    }

    public function save(MajorIncidentUpdateDTO $update): void
    {
        $this->store->mutateTenant($update->tenantId, self::FILE, static function (array &$doc) use ($update): void {
            $doc['items'] = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            foreach ($doc['items'] as $i => $item) {
                if (is_array($item) && ($item['id'] ?? null) === $update->id) {
                    $doc['items'][$i] = $update->toArray();
                    return;
                }
            }
            $doc['items'][] = $update->toArray();
        }, self::DEFAULT_DOC);
    }
}
