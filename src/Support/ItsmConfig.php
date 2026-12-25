<?php

declare(strict_types=1);

namespace TinyTickets\Support;

use RuntimeException;

/**
 * Read-only access to the data-driven ITSM definitions. By default these are
 * loaded from per-domain fragments in config/itsm/*.json (statuses, priorities,
 * matrix, categories, workflow, roles, permissions and module catalogues).
 */
final class ItsmConfig
{
    private array $data;
    private array $byId = [];

    public function __construct(array $data)
    {
        $this->data = $data;
    }

    /**
     * Load the ITSM definitions from a directory of per-domain JSON fragments
     * (config/itsm/*.json). Each file contributes top-level keys; keeping one
     * domain per file means adding or customising a module does not require
     * editing a monolithic config document. Duplicate keys are rejected so
     * ownership of a definition stays unambiguous.
     */
    public static function fromDirectory(string $directory): self
    {
        if (!is_dir($directory)) {
            throw new RuntimeException('ITSM configuration directory not found: ' . $directory);
        }
        $files = glob(rtrim($directory, '/') . '/*.json') ?: [];
        sort($files);
        if ($files === []) {
            throw new RuntimeException('ITSM configuration directory is empty: ' . $directory);
        }
        $data = [];
        $owners = [];
        foreach ($files as $file) {
            $fragment = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($fragment) || ($fragment !== [] && array_is_list($fragment))) {
                throw new RuntimeException('ITSM configuration fragment must be a JSON object: ' . basename($file));
            }
            foreach ($fragment as $key => $value) {
                if (!is_string($key)) {
                    throw new RuntimeException('ITSM configuration keys must be strings: ' . basename($file));
                }
                if (array_key_exists($key, $data)) {
                    throw new RuntimeException(sprintf(
                        'ITSM configuration key "%s" is defined in both %s and %s.',
                        $key,
                        $owners[$key],
                        basename($file)
                    ));
                }
                $data[$key] = $value;
                $owners[$key] = basename($file);
            }
        }
        return new self($data);
    }

    /** Load the fragmented ITSM configuration directory. */
    public static function fromPath(string $path): self
    {
        return self::fromDirectory($path);
    }

    public function all(): array
    {
        return $this->data;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->data[$key] ?? $default;
    }

    public function appName(): string
    {
        return (string) ($this->data['app']['name'] ?? 'Tiny Tickets');
    }

    public function appVersion(): string
    {
        return (string) ($this->data['app']['version'] ?? '1.0.0');
    }

    /** @return array<int, array<string, mixed>> */
    public function roles(): array
    {
        return $this->data['roles'] ?? [];
    }

    public function role(string $id): ?array
    {
        return $this->find($this->roles(), Roles::canonical($id));
    }

    public function roleLabel(string $id): string
    {
        return (string) ($this->role($id)['label'] ?? $id);
    }

    public function roleColor(string $id): string
    {
        return (string) ($this->role($id)['color'] ?? 'secondary');
    }

    public function roleRank(string $id): int
    {
        return (int) ($this->role($id)['rank'] ?? 0);
    }

    /** True for app/kernel roles explicitly declared for platform-scoped assignments. */
    public function roleIsPlatformScoped(string $role): bool
    {
        return (bool) ($this->role($role)['platformScoped'] ?? false);
    }

    /** @return string[] */
    public function roleIds(): array
    {
        return array_map(static fn (array $r): string => (string) $r['id'], $this->roles());
    }

    /** @return string[] */
    public function platformScopedRoleIds(): array
    {
        $out = [];
        foreach ($this->roles() as $role) {
            if (!empty($role['platformScoped']) && isset($role['id'])) {
                $out[] = (string) $role['id'];
            }
        }
        return $out;
    }

    /** @return string[] */
    public function permissionsForRole(string $role): array
    {
        return $this->data['permissions'][Roles::canonical($role)] ?? [];
    }

    /** @return string[] */
    public function permissionsForRoles(array $roles): array
    {
        $out = [];
        foreach ($roles as $role) {
            foreach ($this->permissionsForRole((string) $role) as $permission) {
                if (!in_array($permission, $out, true)) {
                    $out[] = $permission;
                }
            }
        }
        return $out;
    }

    /** @return array<int, array<string, mixed>> */
    public function statuses(): array
    {
        return $this->data['statuses'] ?? [];
    }

    public function status(string $id): ?array
    {
        return $this->find($this->statuses(), $id);
    }

    public function statusLabel(string $id): string
    {
        return (string) ($this->status($id)['label'] ?? $id);
    }

    public function statusColor(string $id): string
    {
        return (string) ($this->status($id)['color'] ?? 'secondary');
    }

    public function statusIcon(string $id): string
    {
        return (string) ($this->status($id)['icon'] ?? 'bi-circle');
    }

    public function statusRank(string $id): int
    {
        foreach ($this->statuses() as $index => $status) {
            if ($status['id'] === $id) {
                return $index;
            }
        }
        return 999;
    }

    /** @return string[] */
    public function statusIds(): array
    {
        return array_map(static fn (array $s): string => (string) $s['id'], $this->statuses());
    }

    public function isKnownStatus(string $id): bool
    {
        return $this->status($id) !== null;
    }

    /** @return string[] */
    public function activeStatuses(): array
    {
        return $this->data['activeStatuses'] ?? ['new', 'assigned', 'in_progress', 'on_hold'];
    }

    /** Default active-term search recency window in days (configurable search policy). */
    public function searchRecentDays(): int
    {
        $days = (int) ($this->data['searchRecentDays'] ?? 90);
        return max(1, min(3650, $days));
    }

    /** Maximum allowed date range for explicit historical term searches. */
    public function searchMaxRangeDays(): int
    {
        $days = (int) ($this->data['searchMaxRangeDays'] ?? 3660);
        return max(1, min(36500, $days));
    }

    /** @return array<string, string[]> */
    public function workflow(): array
    {
        return $this->data['workflow'] ?? [];
    }

    /** @return string[] */
    public function allowedTransitions(string $from): array
    {
        return $this->workflow()[$from] ?? [];
    }

    public function canTransition(string $from, string $to): bool
    {
        return in_array($to, $this->allowedTransitions($from), true);
    }

    /** @return array<int, array<string, mixed>> */
    public function priorities(): array
    {
        $priorities = $this->data['priorities'] ?? [];
        usort($priorities, static fn (array $a, array $b): int => ((int) ($a['rank'] ?? 99)) <=> ((int) ($b['rank'] ?? 99)));
        return $priorities;
    }

    public function priority(string $id): ?array
    {
        return $this->find($this->data['priorities'] ?? [], $id);
    }

    public function priorityLabel(string $id): string
    {
        return (string) ($this->priority($id)['label'] ?? $id);
    }

    public function priorityShortLabel(string $id): string
    {
        return (string) ($this->priority($id)['shortLabel'] ?? $id);
    }

    public function priorityColor(string $id): string
    {
        return (string) ($this->priority($id)['color'] ?? 'secondary');
    }

    public function priorityIcon(string $id): string
    {
        return (string) ($this->priority($id)['icon'] ?? 'bi-flag');
    }

    public function priorityRank(string $id): int
    {
        return (int) ($this->priority($id)['rank'] ?? 999);
    }

    /** @return string[] */
    public function priorityIds(): array
    {
        return array_map(static fn (array $p): string => (string) $p['id'], $this->priorities());
    }

    /** @return array{responseMinutes:int, resolutionMinutes:int} */
    public function slaTargets(string $priority): array
    {
        $p = $this->priority($priority);
        return [
            'responseMinutes' => (int) ($p['responseMinutes'] ?? 240),
            'resolutionMinutes' => (int) ($p['resolutionMinutes'] ?? 2880),
        ];
    }

    /** @return array<int, array<string, mixed>> */
    public function impacts(): array
    {
        return $this->data['impacts'] ?? [];
    }

    /** @return array<int, array<string, mixed>> */
    public function urgencies(): array
    {
        return $this->data['urgencies'] ?? [];
    }

    public function isKnownImpact(string $id): bool
    {
        return $this->find($this->impacts(), $id) !== null;
    }

    public function isKnownUrgency(string $id): bool
    {
        return $this->find($this->urgencies(), $id) !== null;
    }

    public function impactLabel(string $id): string
    {
        return (string) ($this->find($this->impacts(), $id)['shortLabel'] ?? ucfirst($id));
    }

    public function urgencyLabel(string $id): string
    {
        return (string) ($this->find($this->urgencies(), $id)['shortLabel'] ?? ucfirst($id));
    }

    /**
     * ITIL-style 3x3 priority matrix. A major incident is always P1 Critical.
     */
    public function derivePriority(string $impact, string $urgency, bool $majorIncident = false): string
    {
        if ($majorIncident) {
            $forced = (string) ($this->data['app']['majorIncidentPriority'] ?? 'critical');
            if ($this->priority($forced) !== null) {
                return $forced;
            }
        }
        $matrix = $this->data['priorityMatrix'] ?? [];
        $candidate = $matrix[$impact][$urgency] ?? 'medium';
        return $this->priority((string) $candidate) !== null ? (string) $candidate : 'medium';
    }

    /** @return array<int, array<string, mixed>> */
    public function categories(): array
    {
        return $this->data['categories'] ?? [];
    }

    public function category(string $id): ?array
    {
        return $this->find($this->categories(), $id);
    }

    public function categoryLabel(string $id): string
    {
        return (string) ($this->category($id)['label'] ?? $id);
    }

    /** @return string[] */
    public function categoryIds(): array
    {
        return array_map(static fn (array $c): string => (string) $c['id'], $this->categories());
    }

    public function subcategory(string $categoryId, string $subcategoryId): ?array
    {
        $category = $this->category($categoryId);
        if ($category === null) {
            return null;
        }
        return $this->find($category['subcategories'] ?? [], $subcategoryId);
    }

    public function subcategoryLabel(string $categoryId, ?string $subcategoryId): ?string
    {
        if ($subcategoryId === null || $subcategoryId === '') {
            return null;
        }
        $sub = $this->subcategory($categoryId, $subcategoryId);
        return $sub !== null ? (string) $sub['label'] : $subcategoryId;
    }

    /** @return array<int, array<string, mixed>> */
    public function channels(): array
    {
        return $this->data['channels'] ?? [];
    }

    public function channel(string $id): ?array
    {
        return $this->find($this->channels(), $id);
    }

    public function channelLabel(string $id): string
    {
        return (string) ($this->channel($id)['label'] ?? $id);
    }

    public function channelIcon(string $id): string
    {
        return (string) ($this->channel($id)['icon'] ?? 'bi-chat');
    }

    /** @return string[] */
    public function channelIds(): array
    {
        return array_map(static fn (array $c): string => (string) $c['id'], $this->channels());
    }

    /** @return array<int, array<string, mixed>> */
    public function resolutionCodes(): array
    {
        return $this->data['resolutionCodes'] ?? [];
    }

    public function resolutionCode(string $id): ?array
    {
        return $this->find($this->resolutionCodes(), $id);
    }

    public function resolutionCodeLabel(?string $id): ?string
    {
        if ($id === null || $id === '') {
            return null;
        }
        return (string) ($this->resolutionCode($id)['label'] ?? $id);
    }

    /** @return array<int, array<string, mixed>> */
    public function routingStrategies(): array
    {
        return $this->data['routingStrategies'] ?? [];
    }

    public function routingStrategy(string $id): ?array
    {
        return $this->find($this->routingStrategies(), $id);
    }

    public function routingStrategyLabel(string $id): string
    {
        return (string) ($this->routingStrategy($id)['label'] ?? $id);
    }

    /** @return array<int, array<string, mixed>> */
    public function ruleMatchModes(): array
    {
        return $this->data['ruleMatchModes'] ?? [];
    }

    /** @return array<int, array<string, mixed>> */
    public function commentVisibilities(): array
    {
        return $this->data['commentVisibilities'] ?? [];
    }

    /** @return string[] */
    public function timezones(): array
    {
        return $this->data['timezones'] ?? ['UTC'];
    }

    // -----------------------------------------------------------------
    // Change management
    // -----------------------------------------------------------------

    /** @return array<int, array<string, mixed>> */
    public function changeTypes(): array
    {
        return $this->data['changeTypes'] ?? [];
    }

    public function changeType(string $id): ?array
    {
        return $this->find($this->changeTypes(), $id);
    }

    /** @return string[] */
    public function changeTypeIds(): array
    {
        return array_map(static fn (array $t): string => (string) $t['id'], $this->changeTypes());
    }

    public function changeTypeLabel(string $id): string
    {
        return (string) ($this->changeType($id)['label'] ?? $id);
    }

    public function changeTypeColor(string $id): string
    {
        return (string) ($this->changeType($id)['color'] ?? 'secondary');
    }

    public function changeTypeIcon(string $id): string
    {
        return (string) ($this->changeType($id)['icon'] ?? 'bi-arrow-left-right');
    }

    /** @return array<int, array<string, mixed>> */
    public function changeRisks(): array
    {
        return $this->data['changeRisks'] ?? [];
    }

    /** @return string[] */
    public function changeRiskIds(): array
    {
        return array_map(static fn (array $r): string => (string) $r['id'], $this->changeRisks());
    }

    public function changeRiskLabel(string $id): string
    {
        return (string) ($this->find($this->changeRisks(), $id)['label'] ?? $id);
    }

    public function changeRiskColor(string $id): string
    {
        return (string) ($this->find($this->changeRisks(), $id)['color'] ?? 'secondary');
    }

    public function changeRiskIcon(string $id): string
    {
        return (string) ($this->find($this->changeRisks(), $id)['icon'] ?? 'bi-shield');
    }

    /** @return array<int, array<string, mixed>> */
    public function changeImpacts(): array
    {
        return $this->data['changeImpacts'] ?? [];
    }

    /** @return string[] */
    public function changeImpactIds(): array
    {
        return array_map(static fn (array $i): string => (string) $i['id'], $this->changeImpacts());
    }

    public function changeImpactLabel(string $id): string
    {
        return (string) ($this->find($this->changeImpacts(), $id)['label'] ?? $id);
    }

    public function changeImpactShortLabel(string $id): string
    {
        return (string) ($this->find($this->changeImpacts(), $id)['shortLabel'] ?? ucfirst($id));
    }

    /** @return array<int, array<string, mixed>> */
    public function changeCategories(): array
    {
        return $this->data['changeCategories'] ?? [];
    }

    /** @return string[] */
    public function changeCategoryIds(): array
    {
        return array_map(static fn (array $c): string => (string) $c['id'], $this->changeCategories());
    }

    public function changeCategoryLabel(string $id): string
    {
        return (string) ($this->find($this->changeCategories(), $id)['label'] ?? $id);
    }

    /** @return array<int, array<string, mixed>> */
    public function changeStatuses(): array
    {
        return $this->data['changeStatuses'] ?? [];
    }

    public function changeStatus(string $id): ?array
    {
        return $this->find($this->changeStatuses(), $id);
    }

    /** @return string[] */
    public function changeStatusIds(): array
    {
        return array_map(static fn (array $s): string => (string) $s['id'], $this->changeStatuses());
    }

    public function changeStatusLabel(string $id): string
    {
        return (string) ($this->changeStatus($id)['label'] ?? $id);
    }

    public function changeStatusColor(string $id): string
    {
        return (string) ($this->changeStatus($id)['color'] ?? 'secondary');
    }

    public function changeStatusIcon(string $id): string
    {
        return (string) ($this->changeStatus($id)['icon'] ?? 'bi-circle');
    }

    /** The overview bucket for a status: current, upcoming or past. */
    public function changeStatusGroup(string $id): string
    {
        $group = (string) ($this->changeStatus($id)['group'] ?? 'upcoming');
        return in_array($group, ['current', 'upcoming', 'past'], true) ? $group : 'upcoming';
    }

    /** @return array<int, array<string, mixed>> */
    public function releaseStatuses(): array
    {
        return $this->data['releaseStatuses'] ?? [];
    }

    public function releaseStatus(string $id): ?array
    {
        return $this->find($this->releaseStatuses(), $id);
    }

    /** @return string[] */
    public function releaseStatusIds(): array
    {
        return array_map(static fn (array $s): string => (string) $s['id'], $this->releaseStatuses());
    }

    public function releaseStatusLabel(string $id): string
    {
        return (string) ($this->releaseStatus($id)['label'] ?? $id);
    }

    public function releaseStatusColor(string $id): string
    {
        return (string) ($this->releaseStatus($id)['color'] ?? 'secondary');
    }

    public function releaseStatusIcon(string $id): string
    {
        return (string) ($this->releaseStatus($id)['icon'] ?? 'bi-circle');
    }

    /** Convert any config list with `id` + `label` keys into id => label. */
    public function labelMap(string $key): array
    {
        $map = [];
        foreach (($this->data[$key] ?? []) as $item) {
            if (isset($item['id'])) {
                $map[(string) $item['id']] = (string) ($item['label'] ?? $item['id']);
            }
        }
        return $map;
    }

    // -----------------------------------------------------------------
    // Configuration items (assets) - ITIL CMDB basics
    // -----------------------------------------------------------------

    /** @return array<int, array<string, mixed>> */
    public function assetTypes(): array
    {
        return $this->data['assetTypes'] ?? [];
    }

    public function assetType(string $id): ?array
    {
        return $this->find($this->assetTypes(), $id);
    }

    /** @return string[] */
    public function assetTypeIds(): array
    {
        return array_map(static fn (array $t): string => (string) $t['id'], $this->assetTypes());
    }

    public function assetTypeLabel(string $id): string
    {
        return (string) ($this->assetType($id)['label'] ?? $id);
    }

    public function assetTypeColor(string $id): string
    {
        return (string) ($this->assetType($id)['color'] ?? 'secondary');
    }

    public function assetTypeIcon(string $id): string
    {
        return (string) ($this->assetType($id)['icon'] ?? 'bi-hdd-stack');
    }

    /** @return array<int, array<string, mixed>> */
    public function assetLifecycleStatuses(): array
    {
        return $this->data['assetLifecycleStatuses'] ?? [];
    }

    public function assetLifecycleStatus(string $id): ?array
    {
        return $this->find($this->assetLifecycleStatuses(), $id);
    }

    /** @return string[] */
    public function assetLifecycleIds(): array
    {
        return array_map(static fn (array $s): string => (string) $s['id'], $this->assetLifecycleStatuses());
    }

    /** Statuses an administrator may choose on the asset form (everything except decommissioned). @return string[] */
    public function editableAssetLifecycleIds(): array
    {
        return array_values(array_filter($this->assetLifecycleIds(), static fn (string $id): bool => $id !== 'decommissioned'));
    }

    /** @return array<int, array<string, mixed>> */
    public function editableAssetLifecycleStatuses(): array
    {
        return array_values(array_filter(
            $this->assetLifecycleStatuses(),
            static fn (array $status): bool => ($status['id'] ?? '') !== 'decommissioned'
        ));
    }

    public function assetLifecycleLabel(string $id): string
    {
        return (string) ($this->assetLifecycleStatus($id)['label'] ?? $id);
    }

    public function assetLifecycleColor(string $id): string
    {
        return (string) ($this->assetLifecycleStatus($id)['color'] ?? 'secondary');
    }

    public function assetLifecycleIcon(string $id): string
    {
        return (string) ($this->assetLifecycleStatus($id)['icon'] ?? 'bi-circle');
    }

    /** @return array<int, array<string, mixed>> */
    public function criticalities(): array
    {
        return $this->data['criticalities'] ?? [];
    }

    public function criticality(string $id): ?array
    {
        return $this->find($this->criticalities(), $id);
    }

    /** @return string[] */
    public function criticalityIds(): array
    {
        return array_map(static fn (array $c): string => (string) $c['id'], $this->criticalities());
    }

    public function criticalityLabel(string $id): string
    {
        return (string) ($this->criticality($id)['label'] ?? $id);
    }

    public function criticalityColor(string $id): string
    {
        return (string) ($this->criticality($id)['color'] ?? 'secondary');
    }

    public function criticalityIcon(string $id): string
    {
        return (string) ($this->criticality($id)['icon'] ?? 'bi-flag');
    }

    /** @return array<int, array<string, mixed>> */
    public function environments(): array
    {
        return $this->data['environments'] ?? [];
    }

    /** @return string[] */
    public function environmentIds(): array
    {
        return array_map(static fn (array $e): string => (string) $e['id'], $this->environments());
    }

    public function environmentLabel(string $id): string
    {
        return (string) ($this->find($this->environments(), $id)['label'] ?? $id);
    }

    /** @return array<int, array<string, mixed>> */
    public function licenseTypes(): array
    {
        return $this->data['licenseTypes'] ?? [];
    }

    /** @return string[] */
    public function licenseTypeIds(): array
    {
        return array_map(static fn (array $t): string => (string) $t['id'], $this->licenseTypes());
    }

    public function licenseTypeLabel(?string $id): ?string
    {
        if ($id === null || $id === '') {
            return null;
        }
        return (string) ($this->find($this->licenseTypes(), $id)['label'] ?? $id);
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

    /** @return string[] */
    public function complianceStatusIds(): array
    {
        return array_map(static fn (array $c): string => (string) $c['id'], $this->data['complianceStatuses'] ?? []);
    }
}
