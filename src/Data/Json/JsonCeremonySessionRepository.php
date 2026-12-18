<?php
declare(strict_types=1);
namespace TinyTickets\Data\Json;

use TinyTickets\Contracts\CeremonySessionRepositoryInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Dto\CeremonySessionDTO;

final class JsonCeremonySessionRepository implements CeremonySessionRepositoryInterface
{
    private const FILE = 'ceremony_sessions.json';
    private const DEFAULT_DOC = ['version' => 1, 'items' => []];

    public function __construct(private readonly StorageInterface $store)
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
        return $this->findLatestByContext($tenantId, $projectId, $ceremonyId, $contextId);
    }

    /** @return CeremonySessionDTO[] */
    public function forContext(string $tenantId, string $projectId, string $ceremonyId, string $contextId): array
    {
        return array_values(array_filter(
            $this->forProject($tenantId, $projectId),
            static fn (CeremonySessionDTO $s): bool => $s->ceremonyId === $ceremonyId && $s->contextId === $contextId
        ));
    }

    public function findOpenByContext(string $tenantId, string $projectId, string $ceremonyId, string $contextId): ?CeremonySessionDTO
    {
        $open = array_values(array_filter(
            $this->forContext($tenantId, $projectId, $ceremonyId, $contextId),
            static fn (CeremonySessionDTO $s): bool => $s->status !== 'completed'
        ));
        return $this->latest($open);
    }

    public function findLatestByContext(string $tenantId, string $projectId, string $ceremonyId, string $contextId): ?CeremonySessionDTO
    {
        $all = $this->forContext($tenantId, $projectId, $ceremonyId, $contextId);
        $open = array_values(array_filter($all, static fn (CeremonySessionDTO $s): bool => $s->status !== 'completed'));
        return $this->latest($open) ?? $this->latest($all);
    }

    /** @param CeremonySessionDTO[] $sessions */
    private function latest(array $sessions): ?CeremonySessionDTO
    {
        $latest = null;
        $stamp = '';
        foreach ($sessions as $session) {
            $candidate = ($session->completedAt ?? '') !== '' ? (string) $session->completedAt : (string) $session->updatedAt;
            if ($latest === null || strcmp($candidate, $stamp) >= 0) {
                $latest = $session;
                $stamp = $candidate;
            }
        }
        return $latest;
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
