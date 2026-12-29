<?php

declare(strict_types=1);

namespace TinyTickets\Apps;

use TinyTickets\App;
use TinyTickets\Contracts\AppRuntimeProviderInterface;
use TinyTickets\Services\AppTransferContext;
use TinyTickets\Services\AppTransferExport;
use TinyTickets\Services\AppTransferSection;
use TinyTickets\Services\AppTransferSectionEngine;

/** Default no-op implementation for app runtime ownership hooks. */
abstract class AbstractAppRuntimeProvider implements AppRuntimeProviderInterface, \TinyTickets\Contracts\RelationResolverContributorInterface, \TinyTickets\Contracts\ContextProviderContributorInterface, \TinyTickets\Contracts\FrameworkMigrationContributorInterface
{
    abstract public function appId(): string;

    /** @return array<string, AppDocumentDefinition> */
    public function documents(): array
    {
        return [];
    }

    /** @return array<string, array{table:string,columns:array<string,mixed>,highVolume?:bool}> */
    public function storageCollections(): array
    {
        $out = [];
        foreach ($this->documents() as $file => $definition) {
            if ($definition->table !== null && $definition->table !== '') {
                $out[(string) $file] = $definition->collectionSpec();
            }
        }
        return $out;
    }

    /** @return string[] */
    public function storageFiles(): array
    {
        $out = [];
        foreach ($this->documents() as $file => $definition) {
            if ($definition->isAppRouted()) {
                $out[] = (string) $file;
            }
        }
        return $out;
    }

    /** @return string[] */
    protected function extraArchiveTypes(): array
    {
        return [];
    }

    public function storageFilePrefixes(): array
    {
        return [];
    }

    public function archiveTypes(): array
    {
        $out = $this->extraArchiveTypes();
        foreach ($this->documents() as $definition) {
            if ($definition->archiveType !== null && $definition->archiveType !== '') {
                $out[] = $definition->archiveType;
            }
        }
        return array_values(array_unique($out));
    }

    public function archiveTypePrefixes(): array
    {
        return [];
    }

    public function deletionFiles(): array
    {
        $out = [];
        foreach ($this->documents() as $file => $definition) {
            if ($definition->delete) {
                $out[] = (string) $file;
            }
        }
        return $out;
    }

    public function layoutMigrationFiles(): array
    {
        $out = [];
        foreach ($this->documents() as $file => $definition) {
            if ($definition->migrate) {
                $out[] = (string) $file;
            }
        }
        return $out;
    }

    /** Helper for building a descriptor in provider documents(). */
    protected function doc(string $file, array $options = []): AppDocumentDefinition
    {
        return new AppDocumentDefinition(
            file: $file,
            namespace: (string) ($options['namespace'] ?? 'app'),
            table: isset($options['table']) ? (string) $options['table'] : null,
            columns: is_array($options['columns'] ?? null) ? $options['columns'] : [],
            highVolume: (bool) ($options['highVolume'] ?? false),
            archiveType: isset($options['archiveType']) ? (string) $options['archiveType'] : null,
            delete: (bool) ($options['delete'] ?? true),
            migrate: (bool) ($options['migrate'] ?? true),
            transferSection: isset($options['transferSection']) ? (string) $options['transferSection'] : null,
            transferPhase: isset($options['transferPhase']) ? (string) $options['transferPhase'] : null,
            transferFullOnly: (bool) ($options['transferFullOnly'] ?? false),
        );
    }

    public function serviceDefinitions(): array
    {
        return [];
    }

    public function modules(): array
    {
        return [];
    }

    /** @return array<int, AppProviderOperation> */
    public function operations(): array
    {
        return [];
    }

    /** @return array<int, object> */
    public function domainEvents(): array
    {
        return [];
    }

    /** @return array<int, \TinyTickets\Resources\ScopedResourceDefinition> */
    public function scopedResources(): array
    {
        return [];
    }

    /** @return \TinyTickets\Contracts\RelationResolverInterface[] */
    public function relationResolvers(): array
    {
        return [];
    }

    /** @return \TinyTickets\Contracts\ContextProviderInterface[] */
    public function contextProviders(): array
    {
        return [];
    }

    /** @return \TinyTickets\Model\FrameworkMigrationDefinition|array<string,mixed> */
    public function frameworkMigration(): \TinyTickets\Model\FrameworkMigrationDefinition|array
    {
        return [];
    }

    /** @return array<int, \TinyTickets\Settings\AppSettingsDefinition> */
    public function appSettings(App $app): array
    {
        return [];
    }

    public function registerRepositories(App $app): void
    {
    }

    public function registerSupportServices(App $app): void
    {
    }

    public function registerServices(App $app): void
    {
    }

    public function registerGovernance(App $app): void
    {
    }

    public function archiveProviders(App $app): array
    {
        return [];
    }

    public function privacyProviders(App $app): array
    {
        return [];
    }

    public function purgeTenantData(string $tenantId, \TinyTickets\Contracts\StorageInterface $store): array
    {
        return [];
    }

    /** @return array<string, AppTransferSection> */
    public function transferSections(): array
    {
        return [];
    }

    public function exportTransferBlueprint(App $app, string $tenantId): AppTransferExport
    {
        return (new AppTransferSectionEngine())->exportBlueprint($this->transferSections(), $app, $tenantId);
    }

    public function exportTransferFull(App $app, string $tenantId, bool $includeAttachments): AppTransferExport
    {
        return (new AppTransferSectionEngine())->exportFull($this->transferSections(), $app, $tenantId, $includeAttachments);
    }

    public function planTransferImport(App $app, AppTransferContext $context, array $sections): void
    {
        (new AppTransferSectionEngine())->plan($this->transferSections(), $app, $context, $sections);
    }

    public function importTransferBlueprint(App $app, AppTransferContext $context, array $sections): void
    {
        (new AppTransferSectionEngine())->importBlueprint($this->transferSections(), $app, $context, $sections);
    }

    public function importTransferTransactions(App $app, AppTransferContext $context, array $sections): void
    {
        (new AppTransferSectionEngine())->importTransactions($this->transferSections(), $app, $context, $sections);
    }

    public function importTransferDeferred(App $app, AppTransferContext $context, array $sections): void
    {
        (new AppTransferSectionEngine())->importDeferred($this->transferSections(), $app, $context, $sections);
    }

    public function transferObjectMaps(AppTransferContext $context): array
    {
        return [];
    }

    /** @param array<string,string> $map */
    protected function mapId(mixed $oldId, array $map): ?string
    {
        if (!is_string($oldId) || $oldId === '') {
            return null;
        }
        return $map[$oldId] ?? null;
    }

    /** @param array<string,string> $map @return string[] */
    protected function mapList(mixed $ids, array $map): array
    {
        $out = [];
        if (!is_array($ids)) {
            return $out;
        }
        foreach ($ids as $oldId) {
            if (is_string($oldId) && isset($map[$oldId]) && !in_array($map[$oldId], $out, true)) {
                $out[] = $map[$oldId];
            }
        }
        return $out;
    }

    /** @param array<string,string> $userMap @return array<int, array<string, mixed>> */
    protected function mapEvents(mixed $events, array $userMap): array
    {
        $out = [];
        if (!is_array($events)) {
            return $out;
        }
        foreach ($events as $event) {
            if (!is_array($event)) {
                continue;
            }
            if (isset($event['actorId']) && is_string($event['actorId']) && $event['actorId'] !== '') {
                $event['actorId'] = $this->mapId($event['actorId'], $userMap) ?? $event['actorId'];
            }
            $out[] = $event;
        }
        return $out;
    }
}
