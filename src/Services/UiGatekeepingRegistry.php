<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use RuntimeException;
use TinyTickets\Contracts\UiGatekeepingContributorInterface;

/**
 * Normalized registry of app UI views and navigation groups. Descriptors are
 * validated against the registered authorization object types/operations so
 * view visibility is derived from object policies rather than a second role
 * matrix.
 */
final class UiGatekeepingRegistry
{
    public const SCHEMA = 'tiny-tickets-ui-gate-v1';
    public const SCHEMA_VERSION = 1;

    /** @var array<string, array{groups:array<string,array<string,mixed>>,views:array<string,array<string,mixed>>}> */
    private array $apps = [];
    /** @var array<string, string> */
    private array $viewSources = [];

    public function registerContributor(
        UiGatekeepingContributorInterface $contributor,
        ?string $defaultAppId = null,
        ?AuthorizationPolicyRegistry $policies = null,
    ): void {
        $this->registerDescriptor($contributor->uiGatekeeping(), get_class($contributor), $defaultAppId, $policies);
    }

    /** @param array<string, mixed> $descriptor */
    public function registerDescriptor(
        array $descriptor,
        string $source = 'descriptor',
        ?string $defaultAppId = null,
        ?AuthorizationPolicyRegistry $policies = null,
    ): void {
        $appId = trim((string) ($descriptor['appId'] ?? $defaultAppId ?? ''));
        if ($appId === '' || preg_match('/^[A-Za-z0-9_.-]+$/', $appId) !== 1) {
            throw new RuntimeException(sprintf('Invalid UI gatekeeping appId in %s.', $source));
        }
        $groups = $this->normalizeGroups($descriptor['groups'] ?? [], $source);
        $views = [];
        $rawViews = $descriptor['views'] ?? [];
        if (!is_array($rawViews) || $rawViews === []) {
            throw new RuntimeException(sprintf('UI gatekeeping descriptor for "%s" must declare at least one view in %s.', $appId, $source));
        }
        foreach ($rawViews as $rawView) {
            if (!is_array($rawView)) {
                throw new RuntimeException(sprintf('UI gatekeeping view must be an object for "%s" in %s.', $appId, $source));
            }
            $view = $this->normalizeView($rawView, $appId, $groups, $source, $policies);
            if (isset($this->viewSources[$view['id']]) || isset($views[$view['id']])) {
                throw new RuntimeException(sprintf(
                    'Duplicate UI gatekeeping view "%s" declared by %s and %s.',
                    $view['id'],
                    $this->viewSources[$view['id']] ?? $source,
                    $source
                ));
            }
            $views[$view['id']] = $view;
        }
        $existing = $this->apps[$appId] ?? ['groups' => [], 'views' => []];
        foreach ($groups as $groupId => $group) {
            if (isset($existing['groups'][$groupId])) {
                throw new RuntimeException(sprintf('Duplicate UI gatekeeping group "%s" for app "%s" in %s.', $groupId, $appId, $source));
            }
            $existing['groups'][$groupId] = $group;
        }
        foreach ($views as $id => $view) {
            $existing['views'][$id] = $view;
            $this->viewSources[$id] = $source;
        }
        $this->apps[$appId] = $existing;
    }

    public function hasApp(string $appId): bool
    {
        return isset($this->apps[$appId]);
    }

    /** @return array<string, array{groups:array<string,array<string,mixed>>,views:array<string,array<string,mixed>>}> */
    public function apps(): array
    {
        return $this->apps;
    }

    /** @return array<string, mixed> */
    public function catalogMetadata(): array
    {
        return [
            'schema' => self::SCHEMA,
            'schemaVersion' => self::SCHEMA_VERSION,
            'apps' => array_map(static fn (array $app): array => [
                'groups' => array_values($app['groups']),
                'views' => array_values($app['views']),
            ], $this->apps),
        ];
    }

    /** @param array<int, mixed> $rawGroups @return array<string, array<string, mixed>> */
    private function normalizeGroups(array $rawGroups, string $source): array
    {
        $groups = [];
        foreach ($rawGroups as $rawGroup) {
            if (!is_array($rawGroup)) {
                throw new RuntimeException(sprintf('Invalid UI gatekeeping group in %s.', $source));
            }
            $id = trim((string) ($rawGroup['id'] ?? ''));
            if ($id === '' || preg_match('/^[A-Za-z0-9_.-]+$/', $id) !== 1) {
                throw new RuntimeException(sprintf('UI gatekeeping group requires a valid id in %s.', $source));
            }
            if (isset($groups[$id])) {
                throw new RuntimeException(sprintf('Duplicate UI gatekeeping group "%s" in %s.', $id, $source));
            }
            $label = trim((string) ($rawGroup['label'] ?? ''));
            $labelKey = trim((string) ($rawGroup['labelKey'] ?? ''));
            if ($label === '' && $labelKey === '') {
                throw new RuntimeException(sprintf('UI gatekeeping group "%s" requires label or labelKey in %s.', $id, $source));
            }
            $groups[$id] = [
                'id' => $id,
                'label' => $label !== '' ? $label : $id,
                'labelKey' => $labelKey,
                'icon' => trim((string) ($rawGroup['icon'] ?? 'bi-folder2')) ?: 'bi-folder2',
                'order' => (int) ($rawGroup['order'] ?? 100),
            ];
        }
        return $groups;
    }

    /** @param array<string, mixed> $rawView @param array<string, array<string, mixed>> $groups @return array<string, mixed> */
    private function normalizeView(array $rawView, string $appId, array $groups, string $source, ?AuthorizationPolicyRegistry $policies): array
    {
        $id = trim((string) ($rawView['id'] ?? ''));
        if ($id === '' || preg_match('/^[A-Za-z0-9_.:-]+$/', $id) !== 1) {
            throw new RuntimeException(sprintf('UI gatekeeping view requires a valid id in %s.', $source));
        }
        $route = trim((string) ($rawView['route'] ?? ''));
        if ($route === '' || !str_starts_with($route, '/')) {
            throw new RuntimeException(sprintf('UI gatekeeping view "%s" requires an absolute route in %s.', $id, $source));
        }
        $routePatterns = [];
        foreach (array_merge([$route], is_array($rawView['routePatterns'] ?? null) ? $rawView['routePatterns'] : []) as $pattern) {
            if (!is_string($pattern) || !str_starts_with(trim($pattern), '/')) {
                throw new RuntimeException(sprintf('UI gatekeeping view "%s" has an invalid route pattern in %s.', $id, $source));
            }
            $pattern = trim($pattern);
            if (!in_array($pattern, $routePatterns, true)) {
                $routePatterns[] = $pattern;
            }
        }
        $allOf = $this->normalizeConditions($rawView['require'] ?? null, $id, $source, $policies);
        $anyOf = $this->normalizeConditions($rawView['anyOf'] ?? null, $id, $source, $policies);
        if ($allOf === [] && $anyOf === []) {
            throw new RuntimeException(sprintf('UI gatekeeping view "%s" must declare object/operation requirements in %s.', $id, $source));
        }
        $nav = null;
        if (isset($rawView['nav']) && is_array($rawView['nav'])) {
            $rawNav = $rawView['nav'];
            $groupId = trim((string) ($rawNav['group'] ?? ''));
            if ($groupId !== '' && !isset($groups[$groupId])) {
                throw new RuntimeException(sprintf('UI gatekeeping view "%s" references unknown group "%s" in %s.', $id, $groupId, $source));
            }
            $label = trim((string) ($rawNav['label'] ?? ''));
            $labelKey = trim((string) ($rawNav['labelKey'] ?? ''));
            if ($label === '' && $labelKey === '') {
                throw new RuntimeException(sprintf('UI gatekeeping view "%s" navigation requires label or labelKey in %s.', $id, $source));
            }
            $nav = [
                'key' => trim((string) ($rawNav['key'] ?? $id)) ?: $id,
                'group' => $groupId !== '' ? $groupId : null,
                'label' => $label !== '' ? $label : $id,
                'labelKey' => $labelKey,
                'icon' => trim((string) ($rawNav['icon'] ?? 'bi-square')) ?: 'bi-square',
                'order' => (int) ($rawNav['order'] ?? 100),
            ];
        }
        return [
            'id' => $id,
            'app' => $appId,
            'route' => $route,
            'routePatterns' => $routePatterns,
            'require' => $allOf,
            'anyOf' => $anyOf,
            'nav' => $nav,
        ];
    }

    /** @return array<int, array{object:string,operation:string,scope:string}> */
    private function normalizeConditions(mixed $raw, string $viewId, string $source, ?AuthorizationPolicyRegistry $policies): array
    {
        if ($raw === null) {
            return [];
        }
        $list = is_array($raw) && array_is_list($raw) ? $raw : [$raw];
        if ($list === []) {
            return [];
        }
        $conditions = [];
        foreach ($list as $condition) {
            if (!is_array($condition)) {
                throw new RuntimeException(sprintf('UI gatekeeping view "%s" condition must be an object in %s.', $viewId, $source));
            }
            $object = strtolower(trim((string) ($condition['object'] ?? '')));
            $operation = strtolower(trim((string) ($condition['operation'] ?? '')));
            if ($object === '' || $operation === '') {
                throw new RuntimeException(sprintf('UI gatekeeping view "%s" condition requires object and operation in %s.', $viewId, $source));
            }
            if ($policies !== null && !$policies->hasOperation($object, $operation)) {
                throw new RuntimeException(sprintf('UI gatekeeping view "%s" references unknown operation "%s.%s" in %s.', $viewId, $object, $operation, $source));
            }
            $scope = strtolower(trim((string) ($condition['scope'] ?? 'tenant')));
            if (!in_array($scope, ['tenant', 'platform', 'site', 'cluster', 'host', 'project'], true)) {
                throw new RuntimeException(sprintf('UI gatekeeping view "%s" has unknown condition scope "%s" in %s.', $viewId, $scope, $source));
            }
            $conditions[] = ['object' => $object, 'operation' => $operation, 'scope' => $scope];
        }
        return $conditions;
    }
}
