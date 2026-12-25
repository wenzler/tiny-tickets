<?php

declare(strict_types=1);

namespace TinyTickets\Apps;

use RuntimeException;
use TinyTickets\Contracts\AppRuntimeProviderInterface;
use TinyTickets\Services\PluginCatalog;

/**
 * Generic registry of app runtime providers.
 *
 * Storage routing, SQL collection catalogs, layout migration, cascade deletion
 * and app service composition query this registry instead of hard-coding app
 * ids or per-app file lists in kernel files.
 */
final class AppRuntimeRegistry
{
    /** @var array<string, AppRuntimeProviderInterface> */
    private array $providers = [];

    /** @var array<string, string> document file => owning app id */
    private array $documentOwners = [];

    /** @var array<string, array<string, string>>|null */
    private ?array $fileMap = null;

    /** @var array<string, string>|null */
    private ?array $archiveTypeMap = null;

    /** @var array<string, array{table:string,columns:array<string,mixed>,highVolume?:bool}>|null */
    private ?array $collectionSpecs = null;

    /** @param array<int, AppRuntimeProviderInterface> $providers */
    public function __construct(array $providers = [])
    {
        foreach ($providers as $provider) {
            $this->register($provider);
        }
    }

    public static function builtIn(): self
    {
        return new self([
            new CoreAppRuntimeProvider(),
            new TinyTicketsAppProvider(),
            new ScopeCrepeAppProvider(),
            new DocDrawerAppProvider(),
            new WorkPlazaAppProvider(),
            new SaleSailAppProvider(),
            new GovernanceAppProvider(),
        ]);
    }

    public function register(AppRuntimeProviderInterface $provider): void
    {
        $appId = trim($provider->appId());
        if ($appId === '' || preg_match('/^[a-z0-9_]+$/', $appId) !== 1) {
            throw new RuntimeException('Invalid app runtime provider id.');
        }
        if (isset($this->providers[$appId])) {
            throw new RuntimeException('App runtime provider already registered: ' . $appId);
        }
        foreach ($provider->documents() as $file => $definition) {
            $file = (string) $file;
            if ($file === '' || $definition->file !== $file) {
                throw new RuntimeException('Invalid app document descriptor key for ' . $appId . ': ' . $file);
            }
            if (isset($this->documentOwners[$file])) {
                throw new RuntimeException('Duplicate storage document ownership for ' . $file . ' (' . $this->documentOwners[$file] . ' and ' . $appId . ')');
            }
            $this->documentOwners[$file] = $appId;
        }
        $this->providers[$appId] = $provider;
        $this->fileMap = null;
        $this->archiveTypeMap = null;
        $this->collectionSpecs = null;
    }

    public function has(string $appId): bool
    {
        return isset($this->providers[$appId]);
    }

    public function get(string $appId): ?AppRuntimeProviderInterface
    {
        return $this->providers[$appId] ?? null;
    }

    /** @return array<string, AppDocumentDefinition> */
    public function allDocuments(): array
    {
        $out = [];
        foreach ($this->providers as $provider) {
            foreach ($provider->documents() as $file => $definition) {
                $out[(string) $file] = $definition;
            }
        }
        return $out;
    }

    public function document(string $file): ?AppDocumentDefinition
    {
        foreach ($this->providers as $provider) {
            $documents = $provider->documents();
            if (isset($documents[$file])) {
                return $documents[$file];
            }
        }
        return null;
    }

    /** Validate manifest coverage and declarative storage metadata; throws on drift. */
    public function validate(?PluginCatalog $catalog = null): void
    {
        foreach ($this->providers as $appId => $provider) {
            foreach ($provider->documents() as $file => $definition) {
                if (!$definition instanceof AppDocumentDefinition) {
                    throw new RuntimeException('Invalid document descriptor for ' . $appId . '/' . $file);
                }
                if ($definition->file !== (string) $file || ($this->documentOwners[(string) $file] ?? null) !== $appId) {
                    throw new RuntimeException('Storage descriptor ownership mismatch for ' . $appId . '/' . $file);
                }
                if ($definition->table === null && $definition->columns !== []) {
                    throw new RuntimeException('Document ' . $file . ' declares columns without a SQL table.');
                }
                if ($definition->archiveType !== null && in_array($definition->archiveType, $provider->archiveTypes(), true) === false) {
                    throw new RuntimeException('Archive descriptor ' . $definition->archiveType . ' is not derived from provider ' . $appId);
                }
            }
            foreach ($provider->storageFiles() as $file) {
                if ($provider->documents() !== [] && !isset($provider->documents()[(string) $file])) {
                    throw new RuntimeException('Provider ' . $appId . ' exposes undeclared storage file ' . $file);
                }
            }
        }
        if ($catalog !== null) {
            $missing = $this->missingManifestProviders($catalog);
            if ($missing !== []) {
                throw new RuntimeException('Manifest apps without runtime providers: ' . implode(', ', $missing));
            }
            foreach ($catalog->all() as $app) {
                $appId = (string) ($app['id'] ?? '');
                $provider = $this->providers[$appId] ?? null;
                if ($provider === null) {
                    continue;
                }
                foreach ($provider->documents() as $file => $definition) {
                    if ($definition->file !== (string) $file || $this->documentOwners[(string) $file] !== $appId) {
                        throw new RuntimeException('Storage descriptor ownership mismatch for ' . $appId . '/' . $file);
                    }
                    if ($definition->table === null && $definition->columns !== []) {
                        throw new RuntimeException('Document ' . $file . ' declares columns without a SQL table.');
                    }
                }
            }
        }
    }

    /** @return array<string, AppRuntimeProviderInterface> */
    public function all(): array
    {
        return $this->providers;
    }

    /** @return array<int, AppRuntimeProviderInterface> */
    public function manifestProviders(): array
    {
        return array_values(array_filter(
            $this->providers,
            static fn (AppRuntimeProviderInterface $provider): bool => $provider->appId() !== 'core'
        ));
    }

    /** @return string[] manifest apps without a registered runtime provider */
    public function missingManifestProviders(PluginCatalog $catalog): array
    {
        $missing = [];
        foreach ($catalog->all() as $app) {
            $appId = (string) ($app['id'] ?? '');
            if ($appId !== '' && !isset($this->providers[$appId])) {
                $missing[] = $appId;
            }
        }
        return $missing;
    }

    /** @return array<string, array{table:string,columns:array<string,mixed>,highVolume?:bool}> */
    public function storageCollections(): array
    {
        if ($this->collectionSpecs === null) {
            $specs = [];
            foreach ($this->providers as $provider) {
                foreach ($provider->storageCollections() as $file => $spec) {
                    $specs[(string) $file] = $spec;
                }
            }
            $this->collectionSpecs = $specs;
        }
        return $this->collectionSpecs;
    }

    /** @return string[] */
    public function highVolumeTables(): array
    {
        $tables = [];
        foreach ($this->storageCollections() as $spec) {
            if (!empty($spec['highVolume']) && isset($spec['table'])) {
                $tables[] = (string) $spec['table'];
            }
        }
        return array_values(array_unique($tables));
    }

    /** @return array<string, string> file/prefix => appId */
    public function fileMap(): array
    {
        if ($this->fileMap === null) {
            $map = [];
            foreach ($this->providers as $provider) {
                $appId = $provider->appId();
                foreach ($provider->storageFiles() as $file) {
                    $map[(string) $file] = $appId;
                }
                foreach ($provider->storageFilePrefixes() as $prefix) {
                    $map['prefix:' . (string) $prefix] = $appId;
                }
            }
            $this->fileMap = $map;
        }
        return $this->fileMap;
    }

    /** @return array<string, string> archive type/prefix => appId */
    public function archiveTypeMap(): array
    {
        if ($this->archiveTypeMap === null) {
            $map = [];
            foreach ($this->providers as $provider) {
                $appId = $provider->appId();
                foreach ($provider->archiveTypes() as $type) {
                    $map[(string) $type] = $appId;
                }
                foreach ($provider->archiveTypePrefixes() as $prefix) {
                    $map['prefix:' . (string) $prefix] = $appId;
                }
            }
            $this->archiveTypeMap = $map;
        }
        return $this->archiveTypeMap;
    }

    public function appForFile(string $file): ?string
    {
        $file = ltrim(str_replace('\\', '/', $file), '/');
        if (str_starts_with($file, 'apps/')) {
            $parts = explode('/', $file);
            return isset($parts[1]) && preg_match('/^[a-z0-9_]+$/', $parts[1]) === 1 ? $parts[1] : null;
        }
        if (str_starts_with($file, 'archive/')) {
            if (preg_match('#^archive/\d{4}/([a-z0-9_]+)\.json$#', $file, $matches) === 1) {
                return $this->archiveTypeApp($matches[1]);
            }
            return null;
        }
        return $this->mapOwner($file);
    }

    public function archiveTypeApp(string $type): ?string
    {
        return $this->mapOwner($type, true);
    }

    private function mapOwner(string $value, bool $archive = false): ?string
    {
        $map = $archive ? $this->archiveTypeMap() : $this->fileMap();
        if (isset($map[$value])) {
            return $this->normalisedOwner($map[$value]);
        }
        $best = null;
        $bestLength = -1;
        foreach ($map as $key => $owner) {
            if (!str_starts_with((string) $key, 'prefix:')) {
                continue;
            }
            $prefix = substr((string) $key, 7);
            if ($prefix !== '' && str_starts_with($value, $prefix) && strlen($prefix) > $bestLength) {
                $best = $owner;
                $bestLength = strlen($prefix);
            }
        }
        return $best !== null ? $this->normalisedOwner($best) : null;
    }

    private function normalisedOwner(string $owner): ?string
    {
        return $owner === 'core' || $owner === '' ? null : $owner;
    }

    /** @return string[] */
    public function deletionFiles(): array
    {
        $files = [];
        foreach ($this->providers as $provider) {
            foreach ($provider->deletionFiles() as $file) {
                $files[(string) $file] = true;
            }
        }
        return array_keys($files);
    }

    /** @return string[] */
    public function layoutMigrationFiles(): array
    {
        $files = [];
        foreach ($this->providers as $provider) {
            foreach ($provider->layoutMigrationFiles() as $file) {
                $files[(string) $file] = true;
            }
        }
        return array_keys($files);
    }

    /** @return array<int, AppRuntimeProviderInterface> */
    public function forStorageFile(string $file): array
    {
        $owner = $this->appForFile($file);
        return $owner !== null && isset($this->providers[$owner]) ? [$this->providers[$owner]] : [];
    }
}
