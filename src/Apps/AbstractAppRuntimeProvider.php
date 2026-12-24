<?php

declare(strict_types=1);

namespace TinyTickets\Apps;

use TinyTickets\App;
use TinyTickets\Contracts\AppRuntimeProviderInterface;
use TinyTickets\Services\AppTransferContext;
use TinyTickets\Services\AppTransferExport;

/** Default no-op implementation for app runtime ownership hooks. */
abstract class AbstractAppRuntimeProvider implements AppRuntimeProviderInterface
{
    abstract public function appId(): string;

    public function storageCollections(): array
    {
        return [];
    }

    public function storageFiles(): array
    {
        return [];
    }

    public function storageFilePrefixes(): array
    {
        return [];
    }

    public function archiveTypes(): array
    {
        return [];
    }

    public function archiveTypePrefixes(): array
    {
        return [];
    }

    public function deletionFiles(): array
    {
        return [];
    }

    public function layoutMigrationFiles(): array
    {
        return $this->deletionFiles();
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

    public function exportTransferBlueprint(App $app, string $tenantId): AppTransferExport
    {
        return new AppTransferExport();
    }

    public function exportTransferFull(App $app, string $tenantId, bool $includeAttachments): AppTransferExport
    {
        return new AppTransferExport();
    }

    public function planTransferImport(App $app, AppTransferContext $context, array $sections): void
    {
    }

    public function importTransferBlueprint(App $app, AppTransferContext $context, array $sections): void
    {
    }

    public function importTransferTransactions(App $app, AppTransferContext $context, array $sections): void
    {
    }

    public function importTransferDeferred(App $app, AppTransferContext $context, array $sections): void
    {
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
