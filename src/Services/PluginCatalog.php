<?php
declare(strict_types=1);
namespace TinyTickets\Services;

use RuntimeException;

/** Loads the platform app/plugin manifests from config/plugins.json. */
final class PluginCatalog
{
    /** @var array<int, array<string, mixed>> */
    private array $apps = [];

    public function __construct(string $manifestPath)
    {
        if (!is_file($manifestPath)) {
            throw new RuntimeException('Plugin manifest catalogue is missing: ' . $manifestPath);
        }
        $raw = file_get_contents($manifestPath);
        if ($raw === false) {
            throw new RuntimeException('Unable to read plugin manifest catalogue: ' . $manifestPath);
        }
        $doc = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        foreach (($doc['apps'] ?? []) as $app) {
            if (!is_array($app) || !isset($app['id']) || !is_string($app['id']) || $app['id'] === '') {
                continue;
            }
            if (!in_array($app['kind'] ?? '', ['core', 'workspace', 'app'], true)) {
                $app['kind'] = 'app';
            }
            $app['builtIn'] = (bool) ($app['builtIn'] ?? ($app['kind'] === 'core'));
            $app['alwaysEnabled'] = (bool) ($app['alwaysEnabled'] ?? false);
            $app['moduleIds'] = is_array($app['moduleIds'] ?? null) ? array_values(array_map('strval', $app['moduleIds'])) : [];
            $app['apiPrefixes'] = is_array($app['apiPrefixes'] ?? null) ? array_values(array_map('strval', $app['apiPrefixes'])) : [];
            $app['manifest'] = is_array($app['manifest'] ?? null) ? $app['manifest'] : [];
            $rawAdminSections = is_array($app['adminSections'] ?? null)
                ? $app['adminSections']
                : (is_array($app['manifest']['adminSections'] ?? null) ? $app['manifest']['adminSections'] : []);
            $adminSections = [];
            foreach ($rawAdminSections as $section) {
                if (!is_array($section)) {
                    continue;
                }
                $id = trim((string) ($section['id'] ?? ''));
                $label = trim((string) ($section['label'] ?? ''));
                $href = trim((string) ($section['href'] ?? ''));
                if ($id === '' || $label === '' || $href === '' || !str_starts_with($href, '/')) {
                    continue;
                }
                $adminSections[] = [
                    'id' => $id,
                    'app' => (string) $app['id'],
                    'group' => trim((string) ($section['group'] ?? 'Apps')) ?: 'Apps',
                    'label' => $label,
                    'description' => trim((string) ($section['description'] ?? '')),
                    'icon' => trim((string) ($section['icon'] ?? 'bi-grid')) ?: 'bi-grid',
                    'href' => $href,
                    'permissions' => is_array($section['permissions'] ?? null)
                        ? array_values(array_filter(array_map(static fn ($p): string => trim((string) $p), $section['permissions']), static fn (string $p): bool => $p !== ''))
                        : [],
                ];
            }
            $app['adminSections'] = $adminSections;
            $this->apps[] = $app;
        }
        if ($this->apps === []) {
            throw new RuntimeException('Plugin manifest catalogue does not contain any apps.');
        }
    }

    /** @return array<int, array<string, mixed>> */
    public function all(): array
    {
        return $this->apps;
    }

    /** @return array<string, array<string, mixed>> */
    public function byId(): array
    {
        $out = [];
        foreach ($this->apps as $app) {
            $out[(string) $app['id']] = $app;
        }
        return $out;
    }

    /** @return array<string, array<string, mixed>> */
    public function core(): array
    {
        return array_filter($this->byId(), static fn (array $app): bool => ($app['kind'] ?? '') === 'core');
    }

    /** @return array<string, array<string, mixed>> */
    public function optional(): array
    {
        return array_filter($this->byId(), static fn (array $app): bool => ($app['kind'] ?? '') !== 'core');
    }

    public function find(string $id): ?array
    {
        return $this->byId()[$id] ?? null;
    }

    /** @return string[] */
    public function moduleIds(): array
    {
        $ids = [];
        foreach ($this->apps as $app) {
            foreach ($app['moduleIds'] as $moduleId) {
                $ids[$moduleId] = (string) $app['id'];
            }
        }
        return $ids;
    }

    public function appForModule(string $moduleId): ?string
    {
        foreach ($this->apps as $app) {
            if (in_array($moduleId, $app['moduleIds'], true)) {
                return (string) $app['id'];
            }
        }
        return null;
    }

    /** @return array{app:string,prefix:string}|null */
    public function appForApiPath(string $path): ?array
    {
        $best = null;
        foreach ($this->apps as $app) {
            foreach ($app['apiPrefixes'] as $prefix) {
                if ($path === $prefix || str_starts_with($path, $prefix . '/')) {
                    if ($best === null || strlen($prefix) > strlen($best['prefix'])) {
                        $best = ['app' => (string) $app['id'], 'prefix' => $prefix];
                    }
                }
            }
        }
        return $best;
    }
}
