<?php

declare(strict_types=1);

namespace TinyTickets\Data\Json;

use TinyTickets\Contracts\SlaAlertRepositoryInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Dto\SlaAlertDTO;

final class JsonSlaAlertRepository implements SlaAlertRepositoryInterface
{
    private const FILE = 'sla_alerts.json';
    private const DEFAULT_DOC = ['version' => 1, 'items' => []];

    public function __construct(private readonly StorageInterface $store)
    {
    }

    public function forTenant(string $tenantId): array
    {
        $out = [];
        foreach (($this->store->readTenant($tenantId, self::FILE, self::DEFAULT_DOC)['items'] ?? []) as $item) {
            if (is_array($item) && ($item['tenantId'] ?? null) === $tenantId) {
                $out[] = SlaAlertDTO::fromArray($item);
            }
        }
        usort($out, static fn (SlaAlertDTO $a, SlaAlertDTO $b): int => [$b->triggeredAt, $b->id] <=> [$a->triggeredAt, $a->id]);
        return $out;
    }

    public function save(SlaAlertDTO $alert): void
    {
        $this->store->mutateTenant($alert->tenantId, self::FILE, static function (array &$doc) use ($alert): void {
            $doc['items'] = $doc['items'] ?? [];
            foreach ($doc['items'] as $index => $item) {
                if (is_array($item) && ($item['id'] ?? null) === $alert->id) {
                    $doc['items'][$index] = $alert->toArray();
                    return;
                }
            }
            $doc['items'][] = $alert->toArray();
        }, self::DEFAULT_DOC);
    }
}
