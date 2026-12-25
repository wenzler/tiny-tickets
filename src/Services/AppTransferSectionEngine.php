<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use RuntimeException;
use TinyTickets\App;
use TinyTickets\Support\Ids;

/** Generic engine for declarative app transfer sections. */
final class AppTransferSectionEngine
{
    /**
     * Validate section names, dependencies and ordering (cycles fail fast).
     *
     * @param array<string,AppTransferSection> $sections
     * @return array<string,AppTransferSection> dependency-ordered sections
     */
    public function validateAndOrder(array $sections): array
    {
        foreach ($sections as $key => $section) {
            if (!$section instanceof AppTransferSection) {
                throw new RuntimeException('Invalid app transfer section: ' . (string) $key);
            }
            if ((string) $key !== $section->name || $section->name === '') {
                throw new RuntimeException('Transfer section key/name mismatch: ' . (string) $key);
            }
            if (!in_array($section->phase, ['blueprint', 'transactions', 'deferred'], true)) {
                throw new RuntimeException('Invalid transfer section phase for ' . $section->name . ': ' . $section->phase);
            }
            foreach ($section->dependsOn as $dependency) {
                if (!isset($sections[$dependency])) {
                    throw new RuntimeException('Unknown transfer section dependency: ' . $section->name . ' requires ' . $dependency);
                }
            }
        }

        $ordered = [];
        $visiting = [];
        $visited = [];
        $visit = function (string $name, array $chain = []) use (&$visit, &$ordered, &$visiting, &$visited, $sections): void {
            if (isset($visited[$name])) {
                return;
            }
            if (isset($visiting[$name])) {
                $chain[] = $name;
                throw new RuntimeException('Circular transfer section dependency: ' . implode(' -> ', $chain));
            }
            $visiting[$name] = true;
            foreach ($sections[$name]->dependsOn as $dependency) {
                $visit($dependency, array_merge($chain, [$name]));
            }
            unset($visiting[$name]);
            $visited[$name] = true;
            $ordered[$name] = $sections[$name];
        };
        foreach (array_keys($sections) as $name) {
            $visit((string) $name);
        }
        return $ordered;
    }

    /** @param array<string,AppTransferSection> $sections */
    public function exportBlueprint(array $sections, App $app, string $tenantId): AppTransferExport
    {
        return $this->exportPhase($this->validateAndOrder($sections), $app, $tenantId, 'blueprint', false);
    }

    /** @param array<string,AppTransferSection> $sections */
    public function exportFull(array $sections, App $app, string $tenantId, bool $includeAttachments): AppTransferExport
    {
        return $this->exportPhase($this->validateAndOrder($sections), $app, $tenantId, 'transactions', true);
    }

    /**
     * @param array<string,AppTransferSection> $sections
     */
    private function exportPhase(array $sections, App $app, string $tenantId, string $phase, bool $full): AppTransferExport
    {
        $out = [];
        foreach ($sections as $section) {
            if ($section->phase !== $phase || ($phase === 'blueprint' && $section->fullOnly)) {
                continue;
            }
            if ($phase === 'transactions' && $section->transactionsOnly && !$full) {
                continue;
            }
            $out[$section->name] = $section->exportRows($app, $tenantId, $full);
        }
        return new AppTransferExport($out, []);
    }

    /** @param array<string,AppTransferSection> $sections @param array<string,mixed> $bundleSections */
    public function plan(array $sections, App $app, AppTransferContext $context, array $bundleSections): void
    {
        $sections = $this->validateAndOrder($sections);
        foreach ($sections as $section) {
            $this->planIds($section, $context, $bundleSections);
            if ($section->plan !== null) {
                ($section->plan)($app, $context, $bundleSections);
            }
        }
    }

    /**
     * Pre-plan deterministic ids/maps so later sections can remap references
     * even when rows have not been saved yet (and during dry-runs).
     *
     * @param array<string,mixed> $bundleSections
     */
    private function planIds(AppTransferSection $section, AppTransferContext $context, array $bundleSections): void
    {
        $rows = isset($bundleSections[$section->name]) && is_array($bundleSections[$section->name]) ? $bundleSections[$section->name] : [];
        if ($rows === []) {
            return;
        }
        $map = [];
        foreach ($rows as $index => $raw) {
            if (!is_array($raw)) {
                continue;
            }
            $oldId = $section->idField !== null && isset($raw[$section->idField]) && is_string($raw[$section->idField]) ? $raw[$section->idField] : null;
            $needsPlan = $section->idPrefix !== null || $section->naturalKey !== null || $section->naturalKeyField !== null || $section->findExisting !== null || $section->existing !== null;
            if (!$needsPlan) {
                continue;
            }
            $existing = $section->existingId($context, $raw, null);
            // If natural-key matching is declared and no existing match was found, generate a new id.
            if ($existing === null && ($section->naturalKey !== null || $section->naturalKeyField !== null) && $section->findExisting !== null) {
                $existing = null;
            }
            $newId = $existing ?? ($section->idPrefix !== null && $section->idPrefix !== '' ? Ids::new($section->idPrefix) : $oldId);
            if ($newId === null || $newId === '') {
                continue;
            }
            $plannedKey = $oldId !== null && $oldId !== '' ? $oldId : ('#' . (string) $index);
            $context->plannedIds[$section->name][$plannedKey] = $newId;
            if ($oldId !== null && $oldId !== '') {
                $map[$oldId] = $newId;
            }
        }
        if ($section->idMap !== null && $section->idMap !== '') {
            if ($map !== []) {
                self::writePath($context, $section->idMap, array_merge(self::readPath($context, $section->idMap), $map));
            }
        }
    }

    /** @param array<string,AppTransferSection> $sections @param array<string,mixed> $bundleSections */
    public function importBlueprint(array $sections, App $app, AppTransferContext $context, array $bundleSections): void
    {
        $this->importPhase($this->validateAndOrder($sections), $app, $context, $bundleSections, 'blueprint');
    }

    /** @param array<string,AppTransferSection> $sections @param array<string,mixed> $bundleSections */
    public function importTransactions(array $sections, App $app, AppTransferContext $context, array $bundleSections): void
    {
        if (!$context->full || !$context->includeTransactions) {
            return;
        }
        $this->importPhase($this->validateAndOrder($sections), $app, $context, $bundleSections, 'transactions');
    }

    /** @param array<string,AppTransferSection> $sections @param array<string,mixed> $bundleSections */
    public function importDeferred(array $sections, App $app, AppTransferContext $context, array $bundleSections): void
    {
        $this->importPhase($this->validateAndOrder($sections), $app, $context, $bundleSections, 'deferred');
    }

    /**
     * @param array<string,AppTransferSection> $sections
     * @param array<string,mixed> $bundleSections
     */
    private function importPhase(array $sections, App $app, AppTransferContext $context, array $bundleSections, string $phase): void
    {
        foreach ($sections as $section) {
            if ($section->phase !== $phase) {
                continue;
            }
            if ($section->fullOnly && !$context->full) {
                continue;
            }
            if ($phase === 'transactions' && !$section->transactionsOnly && !$context->includeTransactions) {
                continue;
            }
            $rows = isset($bundleSections[$section->name]) && is_array($bundleSections[$section->name]) ? $bundleSections[$section->name] : [];
            $context->counts[$section->name] = 0;
            foreach ($rows as $index => $raw) {
                if (!is_array($raw)) {
                    continue;
                }
                $oldId = $section->idField !== null && isset($raw[$section->idField]) && is_string($raw[$section->idField]) ? $raw[$section->idField] : null;
                $plannedKey = $oldId !== null && $oldId !== '' ? $oldId : ('#' . (string) $index);
                $newId = $context->plannedIds[$section->name][$plannedKey] ?? $section->existingId($context, $raw, $oldId);
                if ($section->idField !== null && $newId !== null && $newId !== '') {
                    $raw[$section->idField] = $newId;
                }
                if ($section->idMap !== null && $section->idMap !== '' && $oldId !== null && $newId !== null && $oldId !== '' && $newId !== '') {
                    $current = self::readPath($context, $section->idMap);
                    $current[$oldId] = $newId;
                    self::writePath($context, $section->idMap, $current);
                }
                if ($section->prepare !== null) {
                    $mapped = ($section->prepare)($raw, $context);
                    if (!is_array($mapped)) {
                        continue;
                    }
                    $raw = $mapped;
                }
                if ($section->stripSecrets) {
                    $raw = AppTransferSanitizer::stripSecrets($raw);
                }
                if ($section->setTenantId && $context->realTenant() !== '') {
                    $raw['tenantId'] = $context->realTenant();
                }
                if ($section->save !== null && !$context->dryRun) {
                    ($section->save)($raw, $context);
                }
                $context->counts[$section->name] = (int) ($context->counts[$section->name] ?? 0) + 1;
            }
        }
    }

    private static function readPath(AppTransferContext $context, string $path): array
    {
        if (!str_contains($path, '.')) {
            $value = $context->maps[$path] ?? [];
            return is_array($value) ? $value : [];
        }
        $segments = explode('.', $path);
        $current = $context;
        foreach ($segments as $segment) {
            if (is_array($current)) {
                $current = $current[$segment] ?? [];
            } elseif (is_object($current) && isset($current->{$segment})) {
                $current = $current->{$segment};
            } else {
                return [];
            }
        }
        return is_array($current) ? $current : [];
    }

    /** @param array<string,mixed> $value */
    private static function writePath(AppTransferContext $context, string $path, array $value): void
    {
        if (!str_contains($path, '.')) {
            $context->maps[$path] = $value;
            return;
        }
        $segments = explode('.', $path);
        $ref = &$context;
        $last = array_pop($segments);
        foreach ($segments as $segment) {
            if (is_array($ref)) {
                $ref[$segment] ??= [];
                $ref = &$ref[$segment];
            } else {
                $ref->{$segment} ??= [];
                $ref = &$ref->{$segment};
            }
        }
        if (is_array($ref)) {
            $ref[$last] = $value;
        } else {
            $ref->{$last} = $value;
        }
    }
}
