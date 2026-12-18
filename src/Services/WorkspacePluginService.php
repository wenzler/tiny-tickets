<?php
declare(strict_types=1);
namespace TinyTickets\Services;

use TinyTickets\Contracts\DrawerRepositoryInterface;
use TinyTickets\Contracts\ProjectRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Support\Roles;

/** Tenant-configurable workspace plugins shown inside the Tiny Tickets shell. */
final class WorkspacePluginService
{
    public const FILE = 'workspace_plugins.json';
    public const PROJECTS = 'scope_crepe';
    public const DOC_DRAWER = 'doc_drawer';
    private const CATALOG = [
        self::PROJECTS => [
            'id' => self::PROJECTS,
            'moduleId' => 'projects',
            'label' => 'Scope Crepe',
            'brand' => 'Scope Crepe',
            'description' => 'Project delivery workspace: projects, backlogs, sprints, boards, roadmap, standups and ceremonies.',
            'railIcon' => 'bi-kanban-fill',
            'railShortLabel' => 'SC',
            'entryRoute' => '/projects',
            'sidebarNote' => 'Project delivery workspace',
            'primaryAction' => [
                'id' => 'new-project',
                'label' => 'New project',
                'icon' => 'bi-plus-lg',
                'href' => '/projects?new=1',
                'permission' => 'projects.manage',
            ],
        ],
        self::DOC_DRAWER => [
            'id' => self::DOC_DRAWER,
            'moduleId' => 'drawer',
            'label' => 'Doc Drawer',
            'brand' => 'Doc Drawer',
            'description' => 'Documentation workspace: drawers, WYSIWYG Markdown pages, versioned files, immutable revisions and print/PDF.',
            'railIcon' => 'bi-journal-richtext',
            'railShortLabel' => 'DD',
            'entryRoute' => '/drawer',
            'sidebarNote' => 'Documentation workspace',
            'primaryAction' => [
                'id' => 'new-document',
                'label' => 'New document',
                'icon' => 'bi-plus-lg',
                'href' => '/drawer?new=1',
                'permission' => 'drawer.edit',
            ],
        ],
    ];

    /** @var array<string, array<string, mixed>> */
    private array $catalog;

    /** @param array<string, array<string, mixed>>|null $catalog optional manifest catalogue keyed by plugin id */
    public function __construct(
        private readonly StorageInterface $store,
        private readonly ProjectRepositoryInterface $projects,
        private readonly ?DrawerRepositoryInterface $drawers = null,
        ?array $catalog = null,
    ) {
        $this->catalog = $catalog !== null && $catalog !== [] ? $catalog : self::CATALOG;
    }

    /** @return array<string, array<string, mixed>> */
    public function catalog(): array { return $this->catalog; }

    /** @return string[] */
    public function enabledIds(string $tenantId): array
    {
        if ($this->store->tenantFileExists($tenantId, self::FILE)) {
            $doc = $this->store->readTenant($tenantId, self::FILE, ['version' => 1, 'enabled' => []]);
            $ids = is_array($doc['enabled'] ?? null) ? $doc['enabled'] : [];
            return array_values(array_intersect(array_keys($this->catalog), array_map('strval', $ids)));
        }
        // Tenants without an explicit setting enable plugins whose data already exists.
        $ids = [];
        if ($this->projects->forTenant($tenantId) !== []) {
            $ids[] = self::PROJECTS;
        }
        if ($this->drawers !== null && $this->drawers->drawersForTenant($tenantId) !== []) {
            $ids[] = self::DOC_DRAWER;
        }
        return $ids;
    }

    public function isEnabled(string $tenantId, string $pluginId): bool
    {
        return in_array($pluginId, $this->enabledIds($tenantId), true);
    }

    public function isEnabledFor(AuthContextDTO $ctx, string $pluginId): bool
    {
        return $this->isEnabled($ctx->tenant->id, $pluginId);
    }

    public function requireEnabled(AuthContextDTO $ctx, string $pluginId): void
    {
        if (!$this->isEnabled($ctx->tenant->id, $pluginId)) {
            throw HttpException::forbidden('The ' . ($this->catalog[$pluginId]['label'] ?? $pluginId) . ' workspace plugin is disabled for this tenant.', 'plugin_disabled');
        }
    }

    /** @return array<string, mixed> */
    public function listFor(AuthContextDTO $ctx): array
    {
        $enabled = $this->enabledIds($ctx->tenant->id);
        $canManage = $ctx->isMasterAdmin() || $ctx->can('admin.tenant');
        $rows = [];
        foreach ($this->catalog as $id => $plugin) {
            $rows[] = $plugin + ['enabled' => in_array($id, $enabled, true)];
        }
        return ['plugins' => $rows, 'enabled' => $enabled, 'canManage' => $canManage];
    }

    /** @return array<string, mixed> */
    public function setEnabled(AuthContextDTO $ctx, string $pluginId, bool $enabled): array
    {
        if (!$ctx->isMasterAdmin() && !$ctx->can('admin.tenant')) {
            throw HttpException::forbidden('Only master administrators or tenant administrators can configure workspace plugins.');
        }
        if (!isset($this->catalog[$pluginId])) {
            throw HttpException::validation(['plugin' => 'Select a valid workspace plugin.']);
        }
        $tenantId = $ctx->tenant->id;
        $ids = $this->enabledIds($tenantId);
        $ids = array_values(array_diff($ids, [$pluginId]));
        if ($enabled) {
            $ids[] = $pluginId;
        }
        $this->store->mutateTenant($tenantId, self::FILE, static function (array &$doc) use ($ids): void {
            $doc['version'] = 1;
            $doc['enabled'] = array_values(array_unique($ids));
            $doc['updatedAt'] = \TinyTickets\Support\Dates::now();
        }, ['version' => 1, 'enabled' => []]);
        return ['plugin' => $this->catalog[$pluginId] + ['enabled' => $enabled], 'enabled' => $ids];
    }

    /** @param array<string, mixed> $meta @return array<string, mixed> */
    public function contributeMeta(AuthContextDTO $ctx, array $meta): array
    {
        $list = $this->listFor($ctx);
        $byId = [];
        foreach ($list['plugins'] as $plugin) {
            $byId[$plugin['id']] = $plugin;
        }
        $meta['workspacePlugins'] = ['available' => $byId, 'enabled' => $list['enabled'], 'canManage' => $list['canManage']];
        return $meta;
    }
}
