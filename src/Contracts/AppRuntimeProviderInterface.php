<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

use TinyTickets\App;
use TinyTickets\Services\AppTransferContext;
use TinyTickets\Services\AppTransferExport;

/**
 * Runtime ownership contract for a built-in platform app.
 *
 * The manifest (`config/plugins.json` + AppModuleInterface) remains the
 * declarative deployment contract. Runtime providers own the executable side:
 * repositories/services, storage collections/file ownership, deletion and
 * migration lists, transfer section export/import handlers and archive/privacy
 * contributions. The kernel only orchestrates these providers.
 */
interface AppRuntimeProviderInterface
{
    public function appId(): string;

    /**
     * Declarative ownership metadata for every tenant document/file owned by this app.
     *
     * @return array<string, \TinyTickets\Apps\AppDocumentDefinition>
     */
    public function documents(): array;

    /**
     * Relational collection specs keyed by tenant JSON document name.
     *
     * @return array<string, array{table:string,columns:array<string,mixed>,highVolume?:bool}>
     */
    public function storageCollections(): array;

    /** @return string[] tenant document names routed to this app */
    public function storageFiles(): array;

    /** @return string[] tenant document name prefixes routed to this app */
    public function storageFilePrefixes(): array;

    /** @return string[] archive object types owned by this app */
    public function archiveTypes(): array;

    /** @return string[] archive object type prefixes owned by this app */
    public function archiveTypePrefixes(): array;

    /** @return string[] tenant files purged during cascade deletion */
    public function deletionFiles(): array;

    /** @return string[] legacy flat files handled by the offline JSON layout migration */
    public function layoutMigrationFiles(): array;

    /** @return array<string, array{factory:callable, dependencies?:string[]}> lazy service definitions */
    public function serviceDefinitions(): array;

    /** @return array<int, \TinyTickets\Modules\ModuleInterface|string> modules owned by this app */
    public function modules(): array;

    /** @return array<int, \TinyTickets\Apps\AppProviderOperation> declared provider operations */
    public function operations(): array;

    /** @return array<int, object> declarative domain event, notification and audit definitions */
    public function domainEvents(): array;

    /** @return array<int, \TinyTickets\Resources\ScopedResourceDefinition> scoped resource definitions */
    public function scopedResources(): array;

    /** @return array<int, \TinyTickets\Settings\AppSettingsDefinition> typed app settings definitions */
    public function appSettings(App $app): array;

    /** Register app repositories and storage helpers (before core service composition completes). */
    public function registerRepositories(App $app): void;

    /** Register small foundation services other kernel/app services depend on. */
    public function registerSupportServices(App $app): void;

    /** Register app domain services after core infrastructure and other app repositories exist. */
    public function registerServices(App $app): void;

    /** Register governance compliance/audit/evidence wiring after lifecycle and privacy services exist. */
    public function registerGovernance(App $app): void;

    /** @return array<int, object> archive object providers contributed by this app */
    public function archiveProviders(App $app): array;

    /** @return array<int, object> privacy subject providers contributed by this app */
    public function privacyProviders(App $app): array;

    /**
     * Optional provider-owned purge cleanup invoked before the tenant tree is
     * removed. Returns removed counts keyed by kind.
     *
     * @return array<string,int>
     */
    public function purgeTenantData(string $tenantId, \TinyTickets\Contracts\StorageInterface $store): array;

    /** @return array<string, \TinyTickets\Services\AppTransferSection> declarative transfer sections owned by this app */
    public function transferSections(): array;

    /** Export blueprint/configuration sections owned by this app. */
    public function exportTransferBlueprint(App $app, string $tenantId): AppTransferExport;

    /** Export full transactional sections owned by this app. */
    public function exportTransferFull(App $app, string $tenantId, bool $includeAttachments): AppTransferExport;

    /** Plan identifier maps/rows used by later import phases. */
    public function planTransferImport(App $app, AppTransferContext $context, array $sections): void;

    /** Import blueprint/master-data sections owned by this app. */
    public function importTransferBlueprint(App $app, AppTransferContext $context, array $sections): void;

    /** Import transactional sections owned by this app (honours context includeTransactions/dry-run). */
    public function importTransferTransactions(App $app, AppTransferContext $context, array $sections): void;

    /** Import late sections that need maps from every app (for example prince2 governance). */
    public function importTransferDeferred(App $app, AppTransferContext $context, array $sections): void;

    /**
     * Object id maps contributed for cross-app access-grant import.
     *
     * @return array<string, array<string, string>>
     */
    public function transferObjectMaps(AppTransferContext $context): array;
}
