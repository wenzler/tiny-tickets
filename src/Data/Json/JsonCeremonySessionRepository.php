<?php
declare(strict_types=1);
namespace TinyTickets\Data\Json;

use TinyTickets\Contracts\CeremonySessionRepositoryInterface;
use TinyTickets\Dto\CeremonySessionDTO;

final class JsonCeremonySessionRepository implements CeremonySessionRepositoryInterface
{
    private const FILE = 'ceremony_sessions.json';
    private const DEFAULT_DOC = ['version' => 1, 'items' => []];

    public function __construct(private readonly JsonFileStore $store)
    {
    }

    public function forTenant(string $tenantId): array
    {
        $out = [];
        foreach (($this->store->readTenant($tenantId, self::FILE, self::DEFAULT_DOC)['items'] ?? []) as $item) {
            if (is_array($item) && ($item['tenantId'] ?? null) === $tenantId) {
                $out[] = CeremonySessionDTO::fromArray($item);
            }
        }
        return $out;
    }

    public function forProject(string $tenantId, string $projectId): array
    {
        return array_values(array_filter($this->forTenant($tenantId), static fn (CeremonySessionDTO $s): bool => $s->projectId === $projectId));
    }

    public function find(string $tenantId, string $id): ?CeremonySessionDTO
    {
        foreach ($this->forTenant($tenantId) as $session) {
            if ($session->id === $id) {
                return $session;
            }
        }
        return null;
    }

    public function findByContext(string $tenantId, string $projectId, string $ceremonyId, string $contextId): ?CeremonySessionDTO
    {
        foreach ($this->forProject($tenantId, $projectId) as $session) {
            if ($session->ceremonyId === $ceremonyId && $session->contextId === $contextId) {
                return $session;
            }
        }
        return null;
    }

    public function save(CeremonySessionDTO $session): void
    {
        $this->store->mutateTenant($session->tenantId, self::FILE, static function (array &$doc) use ($session): void {
            $doc['items'] = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            foreach ($doc['items'] as $index => $row) {
                if (is_array($row) && ($row['id'] ?? null) === $session->id) {
                    $doc['items'][$index] = $session->toArray();
                    return;
                }
            }
            $doc['items'][] = $session->toArray();
        }, self::DEFAULT_DOC);
    }

    public function delete(string $tenantId, string $id): void
    {
        $this->store->mutateTenant($tenantId, self::FILE, static function (array &$doc) use ($id): void {
            $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            $doc['items'] = array_values(array_filter($items, static fn (mixed $row): bool => !(is_array($row) && ($row['id'] ?? null) === $id)));
        }, self::DEFAULT_DOC);
    }
}
