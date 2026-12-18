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
            if (!in_array($app['kind'] ?? '', ['core', 'workspace'], true)) {
                $app['kind'] = 'workspace';
            }
            $app['alwaysEnabled'] = (bool) ($app['alwaysEnabled'] ?? ($app['kind'] === 'core'));
            $app['manifest'] = is_array($app['manifest'] ?? null) ? $app['manifest'] : [];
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
}
