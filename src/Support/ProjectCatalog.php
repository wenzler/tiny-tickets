<?php

declare(strict_types=1);

namespace TinyTickets\Support;

/**
 * Read-only accessor for the project-management fragment
 * (config/itsm/projects.json). Keeps methodology vocabularies, checklists and
 * forecast defaults out of service logic.
 */
final class ProjectCatalog
{
    public function __construct(private readonly ItsmConfig $config)
    {
    }

    /** @return array<int, array<string, mixed>> */
    public function projectTypes(): array
    {
        return $this->listOf('projectTypes');
    }

    public function projectType(string $id): ?array
    {
        return $this->find($this->projectTypes(), $id);
    }

    public function projectTypeLabel(string $id): string
    {
        return (string) ($this->projectType($id)['label'] ?? $id);
    }

    /** @return array<string, mixed> */
    public function capabilities(string $typeId): array
    {
        $caps = $this->projectType($typeId)['capabilities'] ?? [];
        return is_array($caps) ? $caps : [];
    }

    public function supports(string $typeId, string $capability): bool
    {
        return (bool) ($this->capabilities($typeId)[$capability] ?? false);
    }

    /** @return string[] */
    public function statusesFor(string $typeId): array
    {
        $statuses = $this->projectType($typeId)['statuses'] ?? [];
        if (!is_array($statuses) || $statuses === []) {
            return array_map(static fn (array $s): string => (string) $s['id'], $this->workItemStatuses());
        }
        return array_values(array_map('strval', $statuses));
    }

    /** @return array<int, array<string, mixed>> */
    public function projectStatuses(): array
    {
        return $this->listOf('projectStatuses');
    }

    public function projectStatus(string $id): ?array
    {
        return $this->find($this->projectStatuses(), $id);
    }

    /** @return array<int, array<string, mixed>> */
    public function workItemTypes(): array
    {
        return $this->listOf('workItemTypes');
    }

    public function workItemType(string $id): ?array
    {
        return $this->find($this->workItemTypes(), $id);
    }

    /** @return array<int, array<string, mixed>> */
    public function workItemStatuses(): array
    {
        return $this->listOf('workItemStatuses');
    }

    public function workItemStatus(string $id): ?array
    {
        return $this->find($this->workItemStatuses(), $id);
    }

    public function isDoneStatus(string $statusId): bool
    {
        return ($this->workItemStatus($statusId)['category'] ?? '') === 'done';
    }

    /** @return array<int, array<string, mixed>> */
    public function boardStatuses(string $typeId): array
    {
        $allowed = $this->statusesFor($typeId);
        return array_values(array_filter(
            $this->workItemStatuses(),
            static fn (array $s): bool => (bool) ($s['column'] ?? false) && in_array((string) $s['id'], $allowed, true)
        ));
    }

    /** @return array<int, array<string, mixed>> */
    public function waterfallPhases(): array
    {
        return $this->listOf('waterfallPhases');
    }

    public function waterfallPhase(string $id): ?array
    {
        return $this->find($this->waterfallPhases(), $id);
    }

    /** @return array<int, array<string, mixed>> */
    public function sprintStatuses(): array
    {
        return $this->listOf('sprintStatuses');
    }

    public function sprintStatus(string $id): ?array
    {
        return $this->find($this->sprintStatuses(), $id);
    }

    /** @return array<int, array<string, mixed>> */
    public function planningTechniques(): array
    {
        return $this->listOf('planningTechniques');
    }

    /** @return array<int, array<string, mixed>> */
    public function sprintReviewChecklist(): array
    {
        return $this->listOf('sprintReviewChecklist');
    }

    /** @return string[] */
    public function retrospectivePrompts(): array
    {
        $prompts = $this->config->get('retrospectivePrompts', []);
        return is_array($prompts) ? array_values(array_map('strval', $prompts)) : [];
    }

    /** @return array<int, array<string, mixed>> */
    public function standupChecklist(): array
    {
        return $this->listOf('standupChecklist');
    }

    /** @return string[] */
    public function definitionOfDone(): array
    {
        $items = $this->config->get('definitionOfDone', []);
        return is_array($items) ? array_values(array_map('strval', $items)) : [];
    }

    /** @return array<int, array<string, mixed>> */
    public function ceremonyDefinitions(): array
    {
        return $this->listOf('ceremonyDefinitions');
    }

    public function ceremonyDefinition(string $id): ?array
    {
        return $this->find($this->ceremonyDefinitions(), $id);
    }

    /** @return array<int, array<string, mixed>> */
    public function ceremoniesFor(string $typeId, string $governanceFramework = 'standard'): array
    {
        $out = [];
        foreach ($this->ceremonyDefinitions() as $def) {
            $types = is_array($def['projectTypes'] ?? null) ? array_map('strval', $def['projectTypes']) : [];
            $requiredFramework = trim((string) ($def['governanceFramework'] ?? ''));
            if ($requiredFramework !== '' && $requiredFramework !== $governanceFramework) {
                continue;
            }
            if (in_array($typeId, $types, true)) {
                $out[] = $def;
            }
        }
        return $out;
    }

    public function ceremonyFor(string $typeId, string $id, string $governanceFramework = 'standard'): ?array
    {
        return $this->find($this->ceremoniesFor($typeId, $governanceFramework), $id);
    }

    /** @return array<string, mixed> */
    public function prince2Config(): array
    {
        $cfg = $this->config->get('prince2', []);
        return is_array($cfg) ? $cfg : [];
    }

    /** @return array<int, array{value:string,code:string,label:string}> */
    public function currencies(): array
    {
        $rows = $this->config->get('currencies', []);
        if (!is_array($rows) || $rows === []) {
            $rows = [
                ['code' => 'GBP', 'label' => 'British pound (GBP)'],
                ['code' => 'EUR', 'label' => 'Euro (EUR)'],
                ['code' => 'USD', 'label' => 'US dollar (USD)'],
                ['code' => 'CNY', 'label' => 'Chinese yuan (CNY / RMB)'],
                ['code' => 'JPY', 'label' => 'Japanese yen (JPY)'],
            ];
        }
        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $code = strtoupper(trim((string) ($row['code'] ?? $row['id'] ?? $row['value'] ?? '')));
            if (preg_match('/^[A-Z]{3}$/', $code) !== 1) {
                continue;
            }
            $out[] = ['value' => $code, 'code' => $code, 'label' => (string) ($row['label'] ?? $code)];
        }
        return $out;
    }

    /** @return string[] */
    public function currencyCodes(): array
    {
        return array_values(array_unique(array_column($this->currencies(), 'code')));
    }

    public function normalizeCurrency(string $value): ?string
    {
        $code = strtoupper(trim($value));
        if ($code === 'RMB') {
            $code = 'CNY';
        }
        if (preg_match('/^[A-Z]{3}$/', $code) !== 1) {
            return null;
        }
        $codes = $this->currencyCodes();
        if ($codes !== [] && !in_array($code, $codes, true)) {
            return null;
        }
        return $code;
    }

    /** @return array<int, array<string, mixed>> */
    public function prince2Roles(): array
    {
        $roles = $this->prince2Config()['roles'] ?? [];
        return is_array($roles) ? array_values(array_filter($roles, 'is_array')) : [];
    }

    /** @return array<string, mixed> */
    public function costForecast(): array
    {
        $cfg = $this->config->get('costForecast', []);
        $cfg = is_array($cfg) ? $cfg : [];
        return [
            'unit' => (string) ($cfg['unit'] ?? 'currency'),
            'currency' => (string) ($cfg['currency'] ?? 'GBP'),
            'hourlyRate' => (float) ($cfg['hourlyRate'] ?? 75),
            'pointsToHours' => (float) ($cfg['pointsToHours'] ?? 4),
            'note' => (string) ($cfg['note'] ?? ''),
        ];
    }

    /**
     * Initial review checklist in persisted shape (id => checked/notes).
     *
     * @return array<string, array{checked: bool, notes: string}>
     */
    public function initialReviewChecklist(): array
    {
        $out = [];
        foreach ($this->sprintReviewChecklist() as $item) {
            if (isset($item['id'])) {
                $out[(string) $item['id']] = ['checked' => false, 'notes' => ''];
            }
        }
        return $out;
    }

    /** @return array<int, array<string, mixed>> */
    private function listOf(string $key): array
    {
        $items = $this->config->get($key, []);
        return is_array($items) ? array_values(array_filter($items, 'is_array')) : [];
    }

    private function find(array $items, string $id): ?array
    {
        foreach ($items as $item) {
            if (isset($item['id']) && (string) $item['id'] === $id) {
                return $item;
            }
        }
        return null;
    }
}
