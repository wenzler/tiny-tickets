<?php

declare(strict_types=1);

namespace TinyTickets\Data\Json;

use TinyTickets\Contracts\ChangeTemplateRepositoryInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Dto\ChangeTemplateDTO;

final class JsonChangeTemplateRepository implements ChangeTemplateRepositoryInterface
{
    private const FILE = 'change_templates.json';
    private const DEFAULT_DOC = ['version' => 1, 'items' => []];

    public function __construct(private readonly StorageInterface $store)
    {
    }

    public function forTenant(string $tenantId): array
    {
        $out = [];
        foreach (($this->store->readTenant($tenantId, self::FILE, self::DEFAULT_DOC)['items'] ?? []) as $item) {
            if (is_array($item) && ($item['tenantId'] ?? null) === $tenantId) {
                $out[] = ChangeTemplateDTO::fromArray($item);
            }
        }
        usort($out, static fn (ChangeTemplateDTO $a, ChangeTemplateDTO $b): int => strnatcasecmp($a->name, $b->name) ?: strcmp($a->id, $b->id));
        return $out;
    }

    public function find(string $tenantId, string $id): ?ChangeTemplateDTO
    {
        foreach ($this->forTenant($tenantId) as $template) {
            if ($template->id === $id) {
                return $template;
            }
        }
        return null;
    }

    public function save(ChangeTemplateDTO $template): void
    {
        $this->store->mutateTenant($template->tenantId, self::FILE, static function (array &$doc) use ($template): void {
            $doc['items'] = $doc['items'] ?? [];
            foreach ($doc['items'] as $index => $item) {
                if (is_array($item) && ($item['id'] ?? null) === $template->id) {
                    $doc['items'][$index] = $template->toArray();
                    return;
                }
            }
            $doc['items'][] = $template->toArray();
        }, self::DEFAULT_DOC);
    }
}
