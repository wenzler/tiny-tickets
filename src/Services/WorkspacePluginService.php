<?php
declare(strict_types=1);
namespace TinyTickets\Services;

use TinyTickets\Contracts\DrawerReferenceContractInterface;
use TinyTickets\Contracts\ProjectReferenceContractInterface;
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
    public const SALE_SAIL = 'sale_sail';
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
                'labelKey' => 'pages.projects.newProject',
                'icon' => 'bi-plus-lg',
                'href' => '/projects?new=1',
                'permission' => 'app:scope_crepe:projects.manage',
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
                'id' => 'new-drawer',
                'label' => 'New drawer',
                'labelKey' => 'pages.drawer.newDrawer',
                'icon' => 'bi-plus-lg',
                'href' => '/drawer?new=1',
                'permission' => 'app:doc_drawer:drawer.manage',
            ],
        ],
        self::SALE_SAIL => [
            'id' => self::SALE_SAIL,
            'moduleId' => 'sale_sail',
            'label' => 'Sale Sail',
            'brand' => 'Sale Sail',
            'description' => 'Sales CRM workspace: leads, companies, contacts, opportunities, activities, a cold-call-to-sale checklist assistant, inbound email capture and qualified-lead transfer into Tiny Tickets.',
            'railIcon' => 'bi-briefcase-fill',
            'railShortLabel' => 'SS',
            'entryRoute' => '/sale-sail',
            'sidebarNote' => 'CRM pipeline and cold-call assistant',
            'primaryAction' => [
                'id' => 'new-lead',
                'label' => 'New lead',
                'labelKey' => 'pages.saleSail.newLead',
                'icon' => 'bi-plus-lg',
                'href' => '/sale-sail?new=1',
                'permission' => 'app:sale_sail:manage',
            ],
        ],
    ];

    /** @var array<string, array<string, mixed>> */
    private array $catalog;
    /** @var callable(array<string,mixed>):void|null */
    private $invalidationSink = null;
    /** @var array<int,callable(array<string,mixed>):void> */
    private array $invalidationListeners = [];

    /** @param array<string, array<string, mixed>>|null $catalog optional manifest catalogue keyed by plugin id */
    public function __construct(
        private readonly StorageInterface $store,
        private readonly ?ProjectReferenceContractInterface $projects = null,
        private readonly ?DrawerReferenceContractInterface $drawers = null,
        ?array $catalog = null,
        private readonly ?AuthorizationService $authorization = null,
    ) {
        $this->catalog = $catalog !== null && $catalog !== [] ? $catalog : self::CATALOG;
    }

    /** @return array<string, array<string, mixed>> */
    public function catalog(): array { return $this->catalog; }

    /** @param callable(array<string,mixed>):void|null $sink */
    public function setInvalidationSink(?callable $sink): void
    {
        if ($sink !== null && !is_callable($sink)) {
            throw new \RuntimeException('Workspace plugin invalidation sink must be callable.');
        }
        $this->invalidationSink = $sink;
    }

    /** @return string[] */
    public function alwaysEnabledIds(): array
    {
        $out = [];
        foreach ($this->catalog as $id => $plugin) {
            if ((bool) ($plugin['alwaysEnabled'] ?? false)) {
                $out[] = (string) $id;
            }
        }
        return $out;
    }

    /** @param string[] $ids @return string[] */
    private function withAlwaysEnabled(array $ids): array
    {
        $allIds = array_keys($this->catalog);
        $merged = array_values(array_unique(array_merge($ids, $this->alwaysEnabledIds())));
        return array_values(array_intersect($allIds, $merged));
    }

    /** @return string[] */
    public function enabledIds(string $tenantId): array
    {
        $allIds = array_keys($this->catalog);
        if ($this->store->tenantFileExists($tenantId, self::FILE)) {
            $doc = $this->store->readTenant($tenantId, self::FILE, ['version' => 1, 'enabled' => []]);
            $ids = is_array($doc['enabled'] ?? null) ? array_map('strval', $doc['enabled']) : [];
            if ((int) ($doc['appsVersion'] ?? 1) >= 2) {
                return $this->withAlwaysEnabled(array_values(array_intersect($allIds, $ids)));
            }
            // Legacy workspace_plugins.json stored only optional plugins; the
            // core Tiny Tickets app was implicit and remains enabled until the
            // first version-2 save records the full enabled app list.
            $legacy = array_values(array_intersect($allIds, $ids));
            if (isset($this->catalog['tiny_tickets']) && !in_array('tiny_tickets', $legacy, true)) {
                array_unshift($legacy, 'tiny_tickets');
            }
            return $this->withAlwaysEnabled(array_values(array_unique($legacy)));
        }
        // Tenants without an explicit setting enable built-in default apps when their data exists.
        $ids = [];
        if (isset($this->catalog['tiny_tickets'])) {
            $ids[] = 'tiny_tickets';
        }
        if (isset($this->catalog['work_plaza'])) {
            $ids[] = 'work_plaza';
        }
        if (isset($this->catalog[self::PROJECTS]) && $this->projects !== null && $this->projects->tenantHasProjects($tenantId)) {
            $ids[] = self::PROJECTS;
        }
        if ($this->drawers !== null && isset($this->catalog[self::DOC_DRAWER]) && $this->drawers->tenantHasDrawers($tenantId)) {
            $ids[] = self::DOC_DRAWER;
        }
        if (isset($this->catalog[self::SALE_SAIL])) {
            foreach (['sale_sail_campaigns.json', 'sale_sail_companies.json', 'sale_sail_contacts.json', 'sale_sail_leads.json', 'sale_sail_opportunities.json', 'sale_sail_offers.json', 'sale_sail_activities.json', 'sale_sail_mail_threads.json', 'sale_sail_mail_messages.json'] as $file) {
                if ($this->store->tenantFileExists($tenantId, $file)) {
                    $ids[] = self::SALE_SAIL;
                    break;
                }
            }
        }
        return $this->withAlwaysEnabled($ids);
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
        $canManage = $this->authorization !== null
            ? $this->authorization->can($ctx, 'core_platform', 'manage_plugins', CorePolicies::tenantObject($ctx->tenant->id))
            : ($ctx->isMasterAdmin() || $ctx->can('core:admin.tenant'));
        $doc = $this->store->readTenant($ctx->tenant->id, self::FILE, ['version' => 1, 'enabled' => []]);
        $lifecycle = is_array($doc['lifecycle'] ?? null) ? $doc['lifecycle'] : [];
        $rows = [];
        foreach ($this->catalog as $id => $plugin) {
            $state = is_array($lifecycle[$id] ?? null) ? $lifecycle[$id] : [];
            $rows[] = $plugin + [
                'enabled' => in_array($id, $enabled, true),
                'namespace' => 'tenant:' . $ctx->tenant->id . ':app:' . $id,
                'version' => (string) ($plugin['version'] ?? '1.0.0'),
                'enabledAt' => $state['enabledAt'] ?? null,
                'disabledAt' => $state['disabledAt'] ?? null,
            ];
        }
        return ['plugins' => $rows, 'enabled' => $enabled, 'canManage' => $canManage];
    }

    /** @return array<string, mixed> */
    public function setEnabled(AuthContextDTO $ctx, string $appId, bool $enabled): array
    {
        $allowed = $this->authorization !== null
            ? $this->authorization->can($ctx, 'core_platform', 'manage_plugins', CorePolicies::tenantObject($ctx->tenant->id))
            : ($ctx->isMasterAdmin() || $ctx->can('core:admin.tenant'));
        if (!$allowed) {
            throw HttpException::forbidden('Only master administrators or tenant administrators can configure apps.');
        }
        if (!isset($this->catalog[$appId])) {
            throw HttpException::validation(['appId' => 'Select a valid app.']);
        }
        if ((bool) ($this->catalog[$appId]['alwaysEnabled'] ?? false)) {
            throw HttpException::conflict('This built-in app is always enabled and cannot be toggled.', 'app_always_enabled');
        }
        $tenantId = $ctx->tenant->id;
        $ids = $this->enabledIds($tenantId);
        $ids = array_values(array_diff($ids, [$appId]));
        if ($enabled) {
            $ids[] = $appId;
        }
        // Keep catalogue order deterministic.
        $ids = array_values(array_intersect(array_keys($this->catalog), $ids));
        $now = \TinyTickets\Support\Dates::now();
        $this->store->mutateTenant($tenantId, self::FILE, static function (array &$doc) use ($ids, $appId, $enabled, $now): void {
            $doc['version'] = 1;
            $doc['appsVersion'] = 2;
            $doc['enabled'] = array_values(array_unique($ids));
            $lifecycle = is_array($doc['lifecycle'] ?? null) ? $doc['lifecycle'] : [];
            $state = is_array($lifecycle[$appId] ?? null) ? $lifecycle[$appId] : [];
            $state['enabled'] = $enabled;
            if ($enabled) {
                $state['enabledAt'] = $now;
            } else {
                $state['disabledAt'] = $now;
            }
            $lifecycle[$appId] = $state;
            $doc['lifecycle'] = $lifecycle;
            $doc['updatedAt'] = $now;
        }, ['version' => 1, 'enabled' => []]);
        $signal = [
            'event' => 'workspace_plugin.updated',
            'tenantId' => $tenantId,
            'appId' => $appId,
            'enabled' => $enabled,
            'keys' => ['app:' . $appId, 'environment:enabled_apps'],
        ];
        foreach ($this->invalidationListeners as $listener) {
            try {
                $listener($signal);
            } catch (Throwable $e) {
                error_log('[tiny-tickets] Workspace plugin invalidation listener failed: ' . $e->getMessage());
            }
        }
        if ($this->invalidationSink !== null) {
            try {
                ($this->invalidationSink)($signal);
            } catch (Throwable $e) {
                error_log('[tiny-tickets] Workspace plugin invalidation sink failed: ' . $e->getMessage());
            }
        }
        return ['plugin' => $this->catalog[$appId] + [
            'enabled' => $enabled,
            'namespace' => 'tenant:' . $tenantId . ':app:' . $appId,
            'version' => (string) ($this->catalog[$appId]['version'] ?? '1.0.0'),
        ], 'enabled' => $ids];
    }

    /** @param callable(array<string,mixed>):void $listener */
    public function addInvalidationListener(callable $listener): void
    {
        $this->invalidationListeners[] = $listener;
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
