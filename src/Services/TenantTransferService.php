<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\App;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AssetDTO;
use TinyTickets\Dto\AttachmentDTO;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\CategoryDTO;
use TinyTickets\Dto\ChangeCalendarWindowDTO;
use TinyTickets\Dto\ChangeDTO;
use TinyTickets\Dto\ChangeTemplateDTO;
use TinyTickets\Dto\ContractDTO;
use TinyTickets\Dto\CustomerContactDTO;
use TinyTickets\Dto\CustomerOrganisationDTO;
use TinyTickets\Dto\CustomerSiteDTO;
use TinyTickets\Dto\DataListEntryDTO;
use TinyTickets\Dto\WorkPlazaProductDTO;
use TinyTickets\Dto\FeedbackDTO;
use TinyTickets\Dto\GroupDTO;
use TinyTickets\Dto\ImprovementActionDTO;
use TinyTickets\Dto\KnowledgeArticleDTO;
use TinyTickets\Dto\KnowledgeFeedbackDTO;
use TinyTickets\Dto\KnowledgeVersionDTO;
use TinyTickets\Dto\MailQueueDTO;
use TinyTickets\Dto\PirDTO;
use TinyTickets\Dto\ProblemDTO;
use TinyTickets\Dto\ProjectDTO;
use TinyTickets\Dto\ReleaseDTO;
use TinyTickets\Dto\SprintDTO;
use TinyTickets\Dto\StandupDTO;
use TinyTickets\Dto\StandupSessionDTO;
use TinyTickets\Dto\CeremonySessionDTO;
use TinyTickets\Dto\WorkItemDTO;
use TinyTickets\Dto\DrawerDTO;
use TinyTickets\Support\DrawioRenderer;
use TinyTickets\Dto\DrawerNodeDTO;
use TinyTickets\Dto\DrawerRevisionDTO;
use TinyTickets\Dto\DrawerFileDTO;
use TinyTickets\Dto\DeliveryHistoryEventDTO;
use TinyTickets\Dto\DeliverySnapshotDTO;
use TinyTickets\Dto\CommentDTO;
use TinyTickets\Dto\RoleAssignmentDTO;
use TinyTickets\Dto\RoutingRuleDTO;
use TinyTickets\Dto\ServiceRequestDTO;
use TinyTickets\Dto\ServiceCatalogItemDTO;
use TinyTickets\Dto\SlaCalendarDTO;
use TinyTickets\Dto\SlaPolicyDTO;
use TinyTickets\Dto\SlaLevelDTO;
use TinyTickets\Dto\TenantDTO;
use TinyTickets\Dto\TicketDTO;
use TinyTickets\Dto\TaskDTO;
use TinyTickets\Dto\MajorIncidentUpdateDTO;
use TinyTickets\Dto\ApprovalDTO;
use TinyTickets\Dto\UserDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\DrawerManifestVerifier;
use TinyTickets\Support\Ids;
use TinyTickets\Support\Input;

/**
 * Versioned tenant export / import / clone bundles.
 *
 * Security properties:
 *  - exports never include password hashes, API tokens, app secrets, outbox
 *    bodies or LDAP bind passwords;
 *  - importing local users creates unguessable password hashes so they must
 *    have a password set by an administrator before they can sign in;
 *  - master roles are stripped from imported tenant users;
 *  - every imported record is re-keyed and cross-references are remapped;
 *  - bundles carry a SHA-256 integrity hash over their sections;
 *  - clone/import require a master administrator (export also allows the
 *    tenant's own administrator), and clone rolls back on failure.
 */
final class TenantTransferService
{
    public const FORMAT = 'tiny-tickets-tenant';
    public const SCHEMA_VERSION = 1;
    private const COUNTER_BUCKETS = [
        'ticketCounters', 'assetCounters', 'changeCounters',
        'problemCounters', 'serviceRequestCounters', 'knowledgeCounters', 'releaseCounters',
    ];
    private const FULL_SECTIONS = [
        'tickets', 'changes', 'problems', 'serviceRequests', 'feedback', 'knowledgeFeedback', 'pirs', 'improvementActions', 'attachments', 'majorIncidentUpdates',
    ];

    public function __construct(private readonly App $app)
    {
    }

    /**
     * Export a tenant layout (blueprint) or blueprint plus transactional data.
     *
     * @return array<string, mixed>
     */
    public function export(AuthContextDTO $ctx, string $tenantId, array $opts = []): array
    {
        $tenant = $this->app->tenantsRepo->find($tenantId);
        if ($tenant === null) {
            throw HttpException::notFound('Tenant not found.', 'tenant_not_found');
        }
        if (!$this->app->authorization->can($ctx, 'core_tenant', 'export', CorePolicies::tenantObject($tenantId, $tenantId))) {
            throw HttpException::forbidden('You may only export your own organisation or, as a master administrator, any tenant.');
        }
        $mode = Input::str($opts, 'mode', 'blueprint') ?? 'blueprint';
        if (!in_array($mode, ['blueprint', 'full'], true)) {
            throw HttpException::validation(['mode' => 'Select blueprint or full export mode.']);
        }
        $includeAttachments = Input::bool($opts['includeAttachments'] ?? true, true);
        $warnings = [];

        $users = [];
        foreach ($this->app->usersRepo->forTenant($tenantId) as $user) {
            $raw = $user->toArray();
            unset($raw['passwordHash'], $raw['apiTokens'], $raw['lastLoginAt'], $raw['directoryId'], $raw['directoryRoleKeys']);
            $users[] = $raw;
        }

        $sections = [
            'tenant' => [
                'name' => $tenant->name,
                'slug' => $tenant->slug,
                'supportEmail' => $tenant->supportEmail,
                'timezone' => $tenant->timezone,
                'brandColor' => $tenant->brandColor,
                'strictFourEyes' => $tenant->strictFourEyes,
                'domains' => array_values($tenant->domains),
                'logoUrl' => $tenant->logoUrl,
                'loginMessage' => $tenant->loginMessage,
            ],
            'users' => $users,
            'groups' => array_map(static fn (GroupDTO $g): array => $g->toArray(), $this->app->groupsRepo->forTenant($tenantId)),
            'routingRules' => array_map(static fn (RoutingRuleDTO $r): array => $r->toArray(), $this->app->rulesRepo->forTenant($tenantId)),
            'serviceCatalogItems' => array_map(static fn (ServiceCatalogItemDTO $i): array => $i->toArray(), $this->app->serviceCatalogRepo->forTenant($tenantId)),
            'assets' => array_map(static fn (AssetDTO $a): array => $a->toArray(), $this->app->assetsRepo->forTenant($tenantId)),
            'customerOrganisations' => array_map(static fn (CustomerOrganisationDTO $o): array => $o->toArray(), $this->app->customerOrganisationsRepo->forTenant($tenantId)),
            'customerContacts' => array_map(static fn (CustomerContactDTO $c): array => $c->toArray(), $this->app->customerContactsRepo->forTenant($tenantId)),
            'customerSites' => array_map(static fn (CustomerSiteDTO $s): array => $s->toArray(), $this->app->customerSitesRepo->forTenant($tenantId)),
            'customerContracts' => array_map(static fn (ContractDTO $c): array => $c->toArray(), $this->app->contractsRepo->forTenant($tenantId)),
            'categories' => array_values(array_map(static fn (CategoryDTO $c): array => $c->toArray(), array_filter(
                $this->app->categoriesRepo->forTenant($tenantId),
                static fn (CategoryDTO $c): bool => !$c->base
            ))),
            'governanceLifecyclePolicies' => $this->app->dataLifecycleService->exportPoliciesForTenant($tenantId),
            'governanceAssessmentTemplates' => $this->app->governanceComplianceService->exportTemplatesForTenant($tenantId),
            'governanceObligations' => $this->app->governanceComplianceService->exportObligationsForTenant($tenantId),
            'governanceSettings' => $this->app->governanceComplianceService->exportSettingsForTenant($tenantId),
            'valueLists' => array_map(static fn (DataListEntryDTO $v): array => $v->toArray(), $this->app->dataListsRepo->forTenant($tenantId)),
            'slaLevels' => array_map(static fn (SlaLevelDTO $s): array => $s->toArray(), $this->app->slaLevelsRepo->forTenant($tenantId)),
            'slaCalendars' => array_map(static fn (SlaCalendarDTO $c): array => $c->toArray(), $this->app->slaCalendarsRepo->forTenant($tenantId)),
            'slaPolicies' => array_values(array_map(static fn (SlaPolicyDTO $p): array => $p->toArray(), array_filter([$this->app->slaPoliciesRepo->findForTenant($tenantId)]))),
            'knowledge' => array_map(static fn (KnowledgeArticleDTO $k): array => $k->toArray(), $this->app->knowledgeRepo->forTenant($tenantId)),
            'knowledgeVersions' => array_map(static fn (KnowledgeVersionDTO $v): array => $v->toArray(), $this->app->knowledgeVersionRepo->forTenant($tenantId)),
            'changeTemplates' => array_map(static fn (ChangeTemplateDTO $t): array => $t->toArray(), $this->app->changeTemplatesRepo->forTenant($tenantId)),
            'calendarWindows' => array_map(static fn (ChangeCalendarWindowDTO $w): array => $w->toArray(), $this->app->calendarWindowsRepo->forTenant($tenantId)),
            'releases' => array_map(static fn (ReleaseDTO $r): array => $r->toArray(), $this->app->releasesRepo->forTenant($tenantId)),
            'mailQueues' => array_map(static fn (MailQueueDTO $m): array => $m->toArray(), $this->app->mailQueuesRepo->forTenant($tenantId)),
            'views' => array_map(static fn ($v): array => $v->toArray(), $this->app->viewsRepo->forTenant($tenantId)),
            'vulnerabilities' => array_map(static fn ($v): array => $v->toArray(), $this->app->vulnerabilitiesRepo->forTenant($tenantId)),
            'projects' => array_map(static fn ($p): array => $p->toArray(), $this->app->projectsRepo->forTenant($tenantId)),
            'sprints' => array_map(static fn ($s): array => $s->toArray(), $this->app->sprintsRepo->forTenant($tenantId)),
            'workItems' => array_map(static fn ($w): array => $w->toArray(), $this->app->workItemsRepo->forTenant($tenantId)),
            'projectHistory' => [
                'events' => array_map(static fn (DeliveryHistoryEventDTO $e): array => $e->toArray(), $this->app->projectHistoryRepo->eventsForTenant($tenantId)),
                'snapshots' => array_map(static fn (DeliverySnapshotDTO $s): array => $s->toArray(), $this->app->projectHistoryRepo->snapshotsForTenant($tenantId)),
            ],
            'projectAccess' => $this->app->projectAccess->exportAccessForTenant($tenantId),
            'accessGrants' => $this->app->accessGrants->exportForTenant($tenantId),
            'prince2Governance' => $this->app->prince2Service->exportForTenant($tenantId),
            'drawerTemplates' => $this->app->drawerService->exportTemplatesForTenant($tenantId),
            'tasks' => array_map(static fn (TaskDTO $t): array => $t->toArray(), $this->app->tasksRepo->forTenant($tenantId)),
            'approvals' => array_map(static fn (ApprovalDTO $a): array => $a->toArray(), $this->app->approvalsRepo->forTenant($tenantId)),
        ];
        $pluginDoc = $this->app->store->readTenant($tenantId, 'workspace_plugins.json', ['version' => 1, 'enabled' => []]);
        $sections['workspacePlugins'] = array_values(array_map('strval', is_array($pluginDoc['enabled'] ?? null) ? $pluginDoc['enabled'] : []));
        $sailMailSettingsDoc = $this->app->store->readTenant($tenantId, 'sale_sail_mail_settings.json', []);
        if ($sailMailSettingsDoc !== []) {
            $sections['saleSailMailSettings'] = is_array($sailMailSettingsDoc) ? $sailMailSettingsDoc : [];
        }
        $grantDoc = $this->app->store->readTenant($tenantId, AppGrantService::FILE, AppGrantService::DEFAULT_DOC);
        $grantRows = [];
        foreach (($grantDoc['grants'] ?? []) as $grantRow) {
            if (!is_array($grantRow) || !is_string($grantRow['app'] ?? null) || !is_string($grantRow['provider'] ?? null)) {
                continue;
            }
            $grantRows[] = [
                'app' => $grantRow['app'],
                'provider' => $grantRow['provider'],
                'scopes' => array_values(array_map('strval', is_array($grantRow['scopes'] ?? null) ? $grantRow['scopes'] : [])),
                'explicit' => true,
                'updatedAt' => $grantRow['updatedAt'] ?? null,
                'updatedBy' => $grantRow['updatedBy'] ?? null,
            ];
        }
        $sections['appGrants'] = $grantRows;
        $sections['webhookSubscriptions'] = $this->app->webhooks->exportForTransfer($tenantId);
        $sections['reportSubscriptions'] = $this->app->reportSubscriptions->exportForTransfer($tenantId);
        $sections['authConfig'] = $this->app->authSecurity->exportForTransfer($tenantId);
        $sections['tenantQuotas'] = $this->app->tenantQuotas->exportForTransfer($tenantId);

        if ($mode === 'full') {
            $sections['tickets'] = array_map(static fn (TicketDTO $t): array => $t->toArray(), $this->app->ticketsRepo->forTenant($tenantId));
            $sections['changes'] = array_map(static fn (ChangeDTO $c): array => $c->toArray(), $this->app->changesRepo->forTenant($tenantId));
            $sections['problems'] = array_map(static fn (ProblemDTO $p): array => $p->toArray(), $this->app->problemsRepo->forTenant($tenantId));
            $sections['serviceRequests'] = array_map(static fn (ServiceRequestDTO $s): array => $s->toArray(), $this->app->serviceRequestsRepo->forTenant($tenantId));
            $sections['workPlazaProducts'] = array_map(static fn (WorkPlazaProductDTO $p): array => $p->toArray(), $this->app->workPlazaInventory->allForTenant($tenantId));

            // Sale Sail CRM records (isolated pre-contract prospect data).
            foreach ([
                'saleSailCampaigns' => 'sale_sail_campaigns.json',
                'saleSailCompanies' => 'sale_sail_companies.json',
                'saleSailContacts' => 'sale_sail_contacts.json',
                'saleSailLeads' => 'sale_sail_leads.json',
                'saleSailOpportunities' => 'sale_sail_opportunities.json',
                'saleSailOffers' => 'sale_sail_offers.json',
                'saleSailActivities' => 'sale_sail_activities.json',
                'saleSailMailThreads' => 'sale_sail_mail_threads.json',
                'saleSailMailMessages' => 'sale_sail_mail_messages.json',
            ] as $sectionName => $fileName) {
                $doc = $this->app->store->readTenant($tenantId, $fileName, ['version' => 1, 'items' => []]);
                $rows = [];
                foreach ((is_array($doc['items'] ?? null) ? $doc['items'] : []) as $item) {
                    if (is_array($item) && ($item['tenantId'] ?? $tenantId) === $tenantId) {
                        $rows[] = $item;
                    }
                }
                $sections[$sectionName] = $rows;
            }
            $drawerDrawers = [];
            $drawerNodes = [];
            $drawerRevisions = [];
            $drawerFiles = [];
            $drawerManifests = [];
            $drawerBlobs = [];
            foreach ($this->app->drawersRepo->drawersForTenant($tenantId) as $drawer) {
                $drawerDrawers[] = $drawer->toArray();
                foreach ($this->app->drawersRepo->nodesForDrawer($tenantId, $drawer->id) as $node) {
                    $drawerNodes[] = $node->toArray();
                    foreach ($this->app->drawersRepo->revisionsForNode($tenantId, $node->id) as $revision) {
                        $drawerRevisions[] = $revision->toArray();
                    }
                }
                foreach ($this->app->drawersRepo->filesForDrawer($tenantId, $drawer->id) as $file) {
                    $drawerFiles[] = $file->toArray();
                    if (!isset($drawerBlobs[$file->sha256])) {
                        $bytes = $this->app->drawerStorage->read($tenantId, $file->sha256);
                        if ($bytes !== null && strlen($bytes) === $file->sizeBytes && hash_equals($file->sha256, hash('sha256', $bytes))) {
                            $drawerBlobs[$file->sha256] = base64_encode($bytes);
                        } else {
                            $warnings[] = sprintf('Drawer file %s (%s) is missing or failed its integrity check and was skipped.', $file->filename, $file->id);
                        }
                    }
                }
            }
            $sections['drawerDrawers'] = $drawerDrawers;
            $sections['drawerNodes'] = $drawerNodes;
            $drawerManifests = $this->app->drawerService->exportManifestsForTenant($tenantId);
            foreach ($drawerManifests as $manifest) {
                if (!is_array($manifest) || !is_array($manifest['pdf'] ?? null)) {
                    continue;
                }
                $sha = (string) ($manifest['pdf']['sha256'] ?? '');
                if ($sha === '' || isset($drawerBlobs[$sha])) {
                    continue;
                }
                $bytes = $this->app->drawerStorage->read($tenantId, $sha);
                if ($bytes !== null && hash_equals($sha, hash('sha256', $bytes))) {
                    $drawerBlobs[$sha] = base64_encode($bytes);
                } else {
                    $warnings[] = sprintf('Drawer manifest PDF %s for manifest %s is missing or failed its integrity check and was skipped.', (string) ($manifest['pdf']['filename'] ?? $sha), (string) ($manifest['id'] ?? ''));
                }
            }
            $sections['drawerRevisions'] = $drawerRevisions;
            $sections['drawerFiles'] = $drawerFiles;
            $sections['drawerBlobs'] = $drawerBlobs;
            $sections['drawerManifests'] = $drawerManifests;
            $sections['drawerComments'] = $this->app->drawerService->exportCommentsForTenant($tenantId);
            $sections['drawerConnectors'] = $this->app->drawerConnectors->exportConnectorsForTenant($tenantId);
            if ($sections['drawerConnectors'] !== []) {
                $warnings[] = 'Doc Drawer connector definitions are exported without credentials; configure connector credentials after import/clone.';
            }
            $sections['feedback'] = array_map(static fn (FeedbackDTO $f): array => $f->toArray(), $this->app->feedbackRepo->forTenant($tenantId));
            $sections['knowledgeFeedback'] = array_map(static fn (KnowledgeFeedbackDTO $f): array => $f->toArray(), $this->app->knowledgeFeedbackRepo->forTenant($tenantId));
            $sections['privacyRequests'] = $this->app->privacyRequests->exportForTenant($tenantId);
            $sections['privacyRestrictions'] = $this->app->privacy->exportRestrictionsForTenant($tenantId);
            $sections['pirs'] = array_map(static fn (PirDTO $p): array => $p->toArray(), $this->app->pirRepo->forTenant($tenantId));
            $sections['improvementActions'] = array_map(static fn (ImprovementActionDTO $a): array => $a->toArray(), $this->app->improvementActionsRepo->forTenant($tenantId));
            $sections['majorIncidentUpdates'] = array_map(static fn (MajorIncidentUpdateDTO $u): array => $u->toArray(), $this->app->majorIncidentUpdatesRepo->forTenant($tenantId));
            $sections['standups'] = array_map(static fn (StandupDTO $s): array => $s->toArray(), $this->app->standupsRepo->forTenant($tenantId));
            $sections['standupSessions'] = array_map(static fn (StandupSessionDTO $s): array => $s->toArray(), $this->app->standupSessionsRepo->forTenant($tenantId));
            $sections['ceremonySessions'] = array_map(static fn (CeremonySessionDTO $s): array => $s->toArray(), $this->app->ceremonySessionsRepo->forTenant($tenantId));
            $warnings[] = 'Archived cold records and outbox email bodies are not included in exports.';

            $attachments = [];
            if ($includeAttachments) {
                foreach ($this->app->attachmentsRepo->forTenant($tenantId) as $attachment) {
                    $bytes = $this->app->attachmentStorage->read($attachment->id, $tenantId, \TinyTickets\Support\AttachmentStorage::appForEntityType($attachment->entityType));
                    if ($bytes === null) {
                        $warnings[] = sprintf('Attachment %s (%s) is missing from storage and was skipped.', $attachment->id, $attachment->filename);
                        continue;
                    }
                    if (strlen($bytes) !== $attachment->sizeBytes || !hash_equals($attachment->sha256, hash('sha256', $bytes))) {
                        $warnings[] = sprintf('Attachment %s (%s) failed its integrity check and was skipped.', $attachment->id, $attachment->filename);
                        continue;
                    }
                    $row = $attachment->toArray();
                    $row['contentBase64'] = base64_encode($bytes);
                    $attachments[] = $row;
                }
            }
            $sections['attachments'] = $attachments;

            $countersDoc = $this->app->store->readTenant($tenantId, 'counters.json', ['version' => 1]);
            $counters = [];
            foreach (self::COUNTER_BUCKETS as $bucket) {
                if (isset($countersDoc[$bucket][$tenantId])) {
                    $counters[$bucket] = (int) $countersDoc[$bucket][$tenantId];
                }
            }
            $sections['counters'] = $counters;
        }

        $counts = [];
        foreach ($sections as $name => $value) {
            if ($name === 'tenant') {
                continue;
            }
            $counts[$name] = is_array($value) ? count($value) : 0;
        }

        return [
            'format' => self::FORMAT,
            'schemaVersion' => self::SCHEMA_VERSION,
            'exportedAt' => Dates::now(),
            'mode' => $mode,
            'source' => ['tenantId' => $tenant->id, 'name' => $tenant->name, 'slug' => $tenant->slug],
            'warnings' => $warnings,
            'counts' => $counts,
            'sections' => $sections,
            'integrity' => [
                'algorithm' => 'sha256',
                'sectionsSha256' => $this->checksum($sections),
            ],
        ];
    }

    /**
     * Create a brand-new tenant from a bundle and import its data with all
     * identifiers remapped.
     *
     * @return array<string, mixed>
     */
    public function cloneTenant(AuthContextDTO $ctx, array $bundle, array $opts = []): array
    {
        if (!$this->app->authorization->can($ctx, 'core_tenant', 'clone', CorePolicies::tenantObject($ctx->tenant->id))) {
            throw HttpException::forbidden('Only master administrators can clone tenants.');
        }
        $sections = $this->validateBundle($bundle);
        $sourceTenant = is_array($sections['tenant'] ?? null) ? $sections['tenant'] : [];
        $name = Input::str($opts, 'name', '') ?? '';
        if ($name === '') {
            $name = ((string) ($sourceTenant['name'] ?? 'Imported')) . ' (copy)';
        }
        $slug = Input::slugify(Input::str($opts, 'slug', '') ?? '');
        if ($slug === '') {
            $base = Input::slugify(((string) ($sourceTenant['slug'] ?? 'tenant')) . '-copy');
            $slug = $base !== '' ? $base : 'tenant-copy';
            $suffix = 2;
            while ($this->app->tenantsRepo->findBySlug($slug) !== null) {
                $slug = substr($base, 0, 28) . '-' . $suffix;
                $suffix++;
            }
        }
        $dryRun = Input::bool($opts['dryRun'] ?? false, false);
        $payload = [
            'name' => $name,
            'slug' => $slug,
            'supportEmail' => $sourceTenant['supportEmail'] ?? null,
            'timezone' => $sourceTenant['timezone'] ?? 'UTC',
            'brandColor' => $sourceTenant['brandColor'] ?? '#4f8cff',
            'strictFourEyes' => (bool) ($sourceTenant['strictFourEyes'] ?? false),
            'domains' => is_array($sourceTenant['domains'] ?? null) ? $sourceTenant['domains'] : [],
            'logoUrl' => $sourceTenant['logoUrl'] ?? null,
            'loginMessage' => $sourceTenant['loginMessage'] ?? null,
        ];

        if ($dryRun) {
            // Validate tenant fields via a throw-away DTO check without writing.
            $errors = [];
            if (mb_strlen($name) < 2 || mb_strlen($name) > 100) {
                $errors['name'] = 'Tenant name must be between 2 and 100 characters.';
            }
            if (!Input::isSlug($slug)) {
                $errors['slug'] = 'Use 2-32 letters, numbers or hyphens; start and end with a letter or number.';
            } elseif ($this->app->tenantsRepo->findBySlug($slug) !== null) {
                $errors['slug'] = 'This slug is already used by another tenant.';
            }
            if ($errors !== []) {
                throw HttpException::validation($errors);
            }
            $result = $this->applySections('dry-run', $sections, $ctx, true, $opts);
            $result['dryRun'] = true;
            $result['tenant'] = ['name' => $name, 'slug' => strtolower($slug)];
            return $result;
        }

        $tenant = $this->app->tenantService->create($ctx, $payload);
        try {
            $result = $this->applySections($tenant->id, $sections, $ctx, false, $opts);
        } catch (\Throwable $e) {
            $this->app->tenantDeletionService->purgeTenantData($tenant->id);
            $this->app->tenantsRepo->delete($tenant->id);
            throw $e;
        }
        $result['dryRun'] = false;
        $result['tenant'] = ['id' => $tenant->id, 'name' => $tenant->name, 'slug' => $tenant->slug];
        return $result;
    }

    /**
     * Merge a bundle into an existing tenant. Supports dry-run analysis.
     *
     * @return array<string, mixed>
     */
    public function importInto(AuthContextDTO $ctx, string $targetTenantId, array $bundle, array $opts = []): array
    {
        if (!$this->app->authorization->can($ctx, 'core_tenant', 'import', CorePolicies::tenantObject($ctx->tenant->id))) {
            throw HttpException::forbidden('Only master administrators can import tenant bundles.');
        }
        $target = $this->app->tenantsRepo->find($targetTenantId);
        if ($target === null) {
            throw HttpException::notFound('Target tenant not found.', 'tenant_not_found');
        }
        $sections = $this->validateBundle($bundle);
        $dryRun = Input::bool($opts['dryRun'] ?? false, false);
        $result = $this->applySections($targetTenantId, $sections, $ctx, $dryRun, $opts);
        $result['dryRun'] = $dryRun;
        $result['tenant'] = ['id' => $target->id, 'name' => $target->name, 'slug' => $target->slug];
        return $result;
    }

    /** @return array<string, array<string, mixed>> */
    public function validateBundle(array $bundle): array
    {
        $errors = [];
        if (($bundle['format'] ?? null) !== self::FORMAT) {
            $errors['bundle'] = 'This file is not a Tiny Tickets tenant export.';
        }
        if ((int) ($bundle['schemaVersion'] ?? 0) !== self::SCHEMA_VERSION) {
            $errors['bundle'] = 'Unsupported export schema version.';
        }
        $sections = $bundle['sections'] ?? null;
        if (!is_array($sections)) {
            $errors['bundle'] = 'The export file has no data sections.';
        }
        $mode = $bundle['mode'] ?? null;
        if (!in_array($mode, ['blueprint', 'full'], true)) {
            $errors['bundle'] = 'The export file has an invalid mode.';
        }
        if (!isset($errors['bundle']) && is_array($sections)) {
            $integrity = $bundle['integrity'] ?? null;
            $expected = is_array($integrity) ? ($integrity['sectionsSha256'] ?? '') : '';
            if (!is_string($expected) || $expected === '' || !hash_equals($expected, $this->checksum($sections))) {
                $errors['bundle'] = 'Bundle integrity check failed: the file was modified or truncated.';
            }
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        return $sections;
    }

    /** @param array<string, mixed> $sections */
    private function checksum(array $sections): string
    {
        return hash('sha256', json_encode($sections, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    /**
     * Core merge/remap engine shared by clone and merge import.
     *
     * @param array<string, mixed> $sections
     * @return array{counts:array<string,int>,warnings:array<int,string>}
     */
    private function applySections(string $targetTenantId, array $sections, AuthContextDTO $ctx, bool $dryRun, array $opts): array
    {
        $counts = [];
        $warnings = [];
        $dry = $dryRun;
        $includeUsers = Input::bool($opts['includeUsers'] ?? true, true);
        $includeTransactions = Input::bool($opts['includeTransactions'] ?? true, true);
        $isDryPlaceholder = $dryRun && $targetTenantId === 'dry-run';
        $realTarget = $dryRun ? ($targetTenantId === 'dry-run' ? '' : $targetTenantId) : $targetTenantId;

        // --- Groups -------------------------------------------------------
        $existingGroups = [];
        if (!$isDryPlaceholder) {
            foreach ($this->app->groupsRepo->forTenant($realTarget) as $g) {
                $existingGroups[$g->code] = $g;
            }
        }
        $groupMap = [];
        $counts['groups'] = 0;
        foreach (($sections['groups'] ?? []) as $raw) {
            if (!is_array($raw) || !is_string($raw['id'] ?? null)) {
                continue;
            }
            $oldId = (string) $raw['id'];
            $code = strtoupper(trim((string) ($raw['code'] ?? '')));
            if ($code === '') {
                $code = strtoupper(Input::slugify((string) ($raw['name'] ?? $oldId)));
            }
            $existing = $existingGroups[$code] ?? null;
            $newId = $existing?->id ?? Ids::new('grp');
            $groupMap[$oldId] = $newId;
            if ($existing === null) {
                $existingGroups[$code] = GroupDTO::fromArray($raw);
            }
            $sameTarget = (string) ($existing?->tenantId ?? '') === $realTarget;
            $group = new GroupDTO(
                id: $newId,
                tenantId: $realTarget,
                name: trim((string) ($raw['name'] ?? 'Support group')),
                code: $code,
                description: (string) ($raw['description'] ?? ''),
                email: isset($raw['email']) && $raw['email'] !== '' ? strtolower((string) $raw['email']) : null,
                routingStrategy: (string) ($raw['routingStrategy'] ?? 'round_robin'),
                routingCursor: $existing !== null && $sameTarget ? $existing->routingCursor : 0,
                active: (bool) ($raw['active'] ?? true),
                createdAt: $existing !== null && $sameTarget ? $existing->createdAt : (string) ($raw['createdAt'] ?? Dates::now()),
                updatedAt: Dates::now(),
            );
            $counts['groups']++;
            if (!$dry) {
                $this->app->groupsRepo->save($group);
            }
        }

        // --- Pre-plan asset ids (users need CI scope ids) ------------------
        $existingAssetsByCi = [];
        $existingAssetIds = [];
        if (!$isDryPlaceholder) {
            foreach ($this->app->assetsRepo->forTenant($realTarget) as $a) {
                $existingAssetsByCi[strtolower($a->ciNumber)] = $a;
                $existingAssetIds[$a->id] = true;
            }
        }
        $assetMap = [];
        $assetRows = [];
        foreach (($sections['assets'] ?? []) as $raw) {
            if (!is_array($raw) || !is_string($raw['id'] ?? null)) {
                continue;
            }
            $oldId = (string) $raw['id'];
            $ciNumber = (string) ($raw['ciNumber'] ?? '');
            $existing = $ciNumber !== '' ? ($existingAssetsByCi[strtolower($ciNumber)] ?? null) : null;
            $newId = $existing?->id ?? Ids::new('ast');
            $assetMap[$oldId] = $newId;
            $assetRows[] = ['oldId' => $oldId, 'newId' => $newId, 'existing' => $existing, 'raw' => $raw];
        }

        // --- Pre-plan project ids (users can carry project-scoped roles) ---
        $existingProjectsByKey = [];
        if (!$isDryPlaceholder) {
            foreach ($this->app->projectsRepo->forTenant($realTarget) as $p) {
                $existingProjectsByKey[strtoupper($p->key)] = $p;
            }
        }
        $projectMap = [];
        $projectRows = [];
        foreach (($sections['projects'] ?? []) as $raw) {
            if (!is_array($raw) || !is_string($raw['id'] ?? null)) {
                continue;
            }
            $oldId = (string) $raw['id'];
            $key = strtoupper(trim((string) ($raw['key'] ?? '')));
            $existing = $key !== '' ? ($existingProjectsByKey[$key] ?? null) : null;
            $newId = $existing?->id ?? Ids::new('prj');
            $projectMap[$oldId] = $newId;
            $projectRows[] = ['oldId' => $oldId, 'newId' => $newId, 'existing' => $existing, 'raw' => $raw];
        }

        // --- Pre-plan drawer ids (users can carry drawer-scoped roles) -----
        $existingDrawersByKey = [];
        if (!$isDryPlaceholder) {
            foreach ($this->app->drawersRepo->drawersForTenant($realTarget) as $drawer) {
                $existingDrawersByKey[strtoupper($drawer->key)] = $drawer;
            }
        }
        $drawerMap = [];
        foreach (($sections['drawerDrawers'] ?? []) as $raw) {
            if (!is_array($raw) || !is_string($raw['id'] ?? null)) {
                continue;
            }
            $oldId = (string) $raw['id'];
            $key = strtoupper(trim((string) ($raw['key'] ?? '')));
            $existing = $key !== '' ? ($existingDrawersByKey[$key] ?? null) : null;
            $drawerMap[$oldId] = $existing?->id ?? Ids::new('drw');
        }
        $connectorMap = [];
        foreach (($sections['drawerConnectors'] ?? []) as $raw) {
            if (is_array($raw) && is_string($raw['id'] ?? null)) {
                $connectorMap[$raw['id']] = Ids::new('dcon');
            }
        }

        // --- Users --------------------------------------------------------
        $userMap = [];
        $plannedUsers = [];
        $counts['users'] = 0;
        $importedLocalUserWarning = false;
        if ($includeUsers) {
            foreach (($sections['users'] ?? []) as $raw) {
                if (!is_array($raw) || !is_string($raw['id'] ?? null)) {
                    continue;
                }
                $oldId = (string) $raw['id'];
                $email = strtolower(trim((string) ($raw['email'] ?? '')));
                if ($email === '') {
                    $warnings[] = 'Skipped a user without an email address.';
                    continue;
                }
                $existing = $this->app->usersRepo->findByTenantEmail($realTarget, $email);
                if ($existing === null) {
                    $globalOwners = array_values(array_filter(
                        $this->app->usersRepo->findAllByEmail($email),
                        static fn ($owner): bool => $owner->tenantId === null
                    ));
                    if ($globalOwners !== []) {
                        $warnings[] = sprintf('Skipped user %s: this email belongs to a platform administrator.', $email);
                        continue;
                    }
                }
                $newId = $existing !== null && !$isDryPlaceholder ? $existing->id : Ids::new('usr');
                $userMap[$oldId] = $newId;
                $plannedUsers[] = ['oldId' => $oldId, 'newId' => $newId, 'existing' => $existing, 'raw' => $raw, 'email' => $email];
            }
        }

        // --- Plan customer master data maps (needed by users/assets) --------
        $existingOrgsByKey = [];
        $existingContactsByEmail = [];
        $existingSitesByKey = [];
        $existingContractsByKey = [];
        if (!$isDryPlaceholder) {
            foreach ($this->app->customerOrganisationsRepo->forTenant($realTarget) as $o) {
                $existingOrgsByKey[mb_strtolower($o->code !== '' ? $o->code : $o->name)] = $o;
                $existingOrgsByKey['name:' . mb_strtolower($o->name)] = $o;
            }
            foreach ($this->app->customerContactsRepo->forTenant($realTarget) as $c) {
                $existingContactsByEmail[mb_strtolower($c->email)] = $c;
            }
            foreach ($this->app->customerSitesRepo->forTenant($realTarget) as $site) {
                $existingSitesByKey[$site->organisationId . '|' . mb_strtolower($site->name)] = $site;
            }
            foreach ($this->app->contractsRepo->forTenant($realTarget) as $contract) {
                $existingContractsByKey[mb_strtolower($contract->reference)] = $contract;
                $existingContractsByKey['org:' . $contract->organisationId . '|' . mb_strtolower($contract->name)] = $contract;
            }
        }
        $orgMap = [];
        $orgRows = [];
        foreach (($sections['customerOrganisations'] ?? []) as $raw) {
            if (!is_array($raw) || !is_string($raw['id'] ?? null)) {
                continue;
            }
            $oldId = $raw['id'];
            $code = trim((string) ($raw['code'] ?? ''));
            $name = trim((string) ($raw['name'] ?? ''));
            $existing = $existingOrgsByKey[mb_strtolower($code !== '' ? $code : $name)] ?? $existingOrgsByKey['name:' . mb_strtolower($name)] ?? null;
            $newId = $existing?->id ?? Ids::new('org');
            $orgMap[$oldId] = $newId;
            $orgRows[] = ['raw' => $raw, 'newId' => $newId, 'existing' => $existing];
        }
        $contactMap = [];
        $contactRows = [];
        foreach (($sections['customerContacts'] ?? []) as $raw) {
            if (!is_array($raw) || !is_string($raw['id'] ?? null)) {
                continue;
            }
            $email = strtolower(trim((string) ($raw['email'] ?? '')));
            if ($email === '') {
                continue;
            }
            $existing = $existingContactsByEmail[$email] ?? null;
            $newId = $existing?->id ?? Ids::new('ctc');
            $contactMap[$raw['id']] = $newId;
            $contactRows[] = ['raw' => $raw, 'newId' => $newId, 'existing' => $existing, 'email' => $email];
        }
        $siteMap = [];
        $siteRows = [];
        foreach (($sections['customerSites'] ?? []) as $raw) {
            if (!is_array($raw) || !is_string($raw['id'] ?? null)) {
                continue;
            }
            $mappedOrg = $orgMap[$raw['organisationId'] ?? ''] ?? '';
            $key = $mappedOrg . '|' . mb_strtolower((string) ($raw['name'] ?? ''));
            $existing = $existingSitesByKey[$key] ?? null;
            $newId = $existing?->id ?? Ids::new('site');
            $siteMap[$raw['id']] = $newId;
            $siteRows[] = ['raw' => $raw, 'newId' => $newId, 'existing' => $existing, 'organisationId' => $mappedOrg];
        }
        $contractMap = [];
        $contractRows = [];
        foreach (($sections['customerContracts'] ?? []) as $raw) {
            if (!is_array($raw) || !is_string($raw['id'] ?? null)) {
                continue;
            }
            $mappedOrg = $orgMap[$raw['organisationId'] ?? ''] ?? '';
            $reference = trim((string) ($raw['reference'] ?? ''));
            $existing = ($reference !== '' ? ($existingContractsByKey[mb_strtolower($reference)] ?? null) : null)
                ?? ($existingContractsByKey['org:' . $mappedOrg . '|' . mb_strtolower((string) ($raw['name'] ?? ''))] ?? null);
            $newId = $existing?->id ?? Ids::new('ctr');
            $contractMap[$raw['id']] = $newId;
            $contractRows[] = ['raw' => $raw, 'newId' => $newId, 'existing' => $existing, 'organisationId' => $mappedOrg];
        }

        foreach ($plannedUsers as $entry) {
            $raw = $entry['raw'];
            $existing = $entry['existing'];
            $groupIds = [];
            foreach (($raw['groupIds'] ?? []) as $oldGroupId) {
                if (is_string($oldGroupId) && isset($groupMap[$oldGroupId]) && !in_array($groupMap[$oldGroupId], $groupIds, true)) {
                    $groupIds[] = $groupMap[$oldGroupId];
                }
            }
            $assignments = [];
            $rawAssignments = is_array($raw['assignments'] ?? null) ? $raw['assignments'] : [];
            if ($rawAssignments === [] && is_array($raw['roles'] ?? null)) {
                foreach ($raw['roles'] as $role) {
                    $rawAssignments[] = ['role' => (string) $role, 'scopeType' => 'tenant', 'scopeId' => null];
                }
            }
            foreach ($rawAssignments as $ra) {
                $assignment = RoleAssignmentDTO::fromArray($ra);
                if ($assignment === null) {
                    continue;
                }
                if ($assignment->role === 'core:master_administrator') {
                    continue; // Never import global master privileges into a tenant.
                }
                $scopeId = null;
                if ($assignment->scopeType === RoleAssignmentDTO::SCOPE_QUEUE && $assignment->scopeId !== null) {
                    $scopeId = $groupMap[$assignment->scopeId] ?? null;
                    if ($scopeId === null) {
                        continue;
                    }
                } elseif ($assignment->scopeType === RoleAssignmentDTO::SCOPE_CI && $assignment->scopeId !== null) {
                    $scopeId = $assetMap[$assignment->scopeId] ?? null;
                    if ($scopeId === null) {
                        continue;
                    }
                } elseif ($assignment->scopeType === RoleAssignmentDTO::SCOPE_PROJECT && $assignment->scopeId !== null) {
                    $scopeId = $projectMap[$assignment->scopeId] ?? null;
                    if ($scopeId === null) {
                        continue;
                    }
                } elseif ($assignment->scopeType === RoleAssignmentDTO::SCOPE_DRAWER) {
                    $scopeId = $assignment->scopeId !== null ? ($drawerMap[$assignment->scopeId] ?? null) : null;
                    if ($scopeId === null) {
                        continue;
                    }
                }
                $assignments[$assignment->role . '|' . $assignment->scopeType . '|' . ($scopeId ?? '')] = new RoleAssignmentDTO($assignment->role, $assignment->scopeType, $scopeId);
            }
            if ($assignments === []) {
                $assignments['app:tiny_tickets:service_requester|tenant|'] = new RoleAssignmentDTO('app:tiny_tickets:service_requester', RoleAssignmentDTO::SCOPE_TENANT, null);
            }
            $authSource = in_array(($raw['authSource'] ?? 'local'), ['local', 'ldap'], true) ? (string) $raw['authSource'] : 'local';
            $passwordHash = $existing !== null && !$isDryPlaceholder
                ? $existing->passwordHash
                : password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT);
            $accountType = in_array(($raw['accountType'] ?? 'person'), ['person', 'service'], true) ? (string) $raw['accountType'] : 'person';
            $user = new UserDTO(
                id: $entry['newId'],
                tenantId: $realTarget,
                name: trim((string) ($raw['name'] ?? $entry['email'])),
                email: $entry['email'],
                title: (string) ($raw['title'] ?? ''),
                passwordHash: $passwordHash,
                roles: [],
                groupIds: $groupIds,
                active: (bool) ($raw['active'] ?? true),
                createdAt: $existing !== null && !$isDryPlaceholder ? $existing->createdAt : (string) ($raw['createdAt'] ?? Dates::now()),
                updatedAt: Dates::now(),
                lastLoginAt: $existing !== null && !$isDryPlaceholder ? $existing->lastLoginAt : null,
                assignments: array_values($assignments),
                authSource: $authSource,
                externalId: isset($raw['externalId']) && $raw['externalId'] !== '' ? (string) $raw['externalId'] : null,
                directoryId: null,
                apiTokens: $existing !== null && !$isDryPlaceholder ? $existing->apiTokens : [],
                accountType: $accountType,
                apiOnly: (bool) ($raw['apiOnly'] ?? ($accountType === 'service')),
                phone: isset($raw['phone']) && $raw['phone'] !== '' ? (string) $raw['phone'] : null,
                location: isset($raw['location']) && $raw['location'] !== '' ? (string) $raw['location'] : null,
            );
            $counts['users']++;
            if ($authSource === 'local' && $existing === null && !$dry) {
                $importedLocalUserWarning = true;
            }
            if (!$dry) {
                $this->app->usersRepo->save($user);
            }
        }
        if ($importedLocalUserWarning) {
            $warnings[] = 'Imported local users have unguessable passwords; an administrator must set a new password before they can sign in.';
        }

        // --- Projects, sprints and work items (Scope Crepe plugin) --------
        $counts['projects'] = 0;
        foreach ($projectRows as $entry) {
            $raw = $entry['raw'];
            $existing = $entry['existing'];
            $raw['id'] = $entry['newId'];
            $raw['tenantId'] = $realTarget;
            $raw['leadId'] = $this->mapId($raw['leadId'] ?? null, $userMap);
            $raw['memberIds'] = $this->mapList($raw['memberIds'] ?? [], $userMap);
            if ($existing !== null) {
                $raw['key'] = $existing->key;
                $raw['createdAt'] = $existing->createdAt;
            }
            $raw['updatedAt'] = Dates::now();
            $counts['projects']++;
            if (!$dry) {
                $this->app->projectsRepo->save(ProjectDTO::fromArray($raw));
            }
        }
        $sprintMap = [];
        $counts['sprints'] = 0;
        foreach (($sections['sprints'] ?? []) as $raw) {
            if (!is_array($raw)) {
                continue;
            }
            $oldId = is_string($raw['id'] ?? null) ? $raw['id'] : null;
            $mappedProject = $this->mapId($raw['projectId'] ?? null, $projectMap);
            if ($mappedProject === null) {
                continue;
            }
            $newId = Ids::new('spr');
            if ($oldId !== null) {
                $sprintMap[$oldId] = $newId;
            }
            $raw['id'] = $newId;
            $raw['tenantId'] = $realTarget;
            $raw['projectId'] = $mappedProject;
            $raw['archived'] = false;
            $counts['sprints']++;
            if (!$dry) {
                $this->app->sprintsRepo->save(SprintDTO::fromArray($raw));
            }
        }
        $workItemMap = [];
        $counts['workItems'] = 0;
        $preparedWorkItems = [];
        foreach (($sections['workItems'] ?? []) as $raw) {
            if (!is_array($raw)) {
                continue;
            }
            $mappedProject = $this->mapId($raw['projectId'] ?? null, $projectMap);
            if ($mappedProject === null) {
                continue;
            }
            $oldId = is_string($raw['id'] ?? null) ? $raw['id'] : null;
            $newId = Ids::new('wi');
            if ($oldId !== null) {
                $workItemMap[$oldId] = $newId;
            }
            $preparedWorkItems[] = ['raw' => $raw, 'newId' => $newId, 'projectId' => $mappedProject];
        }
        foreach ($preparedWorkItems as $entry) {
            $raw = $entry['raw'];
            $raw['id'] = $entry['newId'];
            $raw['tenantId'] = $realTarget;
            $raw['projectId'] = $entry['projectId'];
            $raw['reporterId'] = $this->mapId($raw['reporterId'] ?? null, $userMap) ?? $ctx->user->id;
            $raw['assigneeId'] = $this->mapId($raw['assigneeId'] ?? null, $userMap);
            $raw['epicId'] = $this->mapId($raw['epicId'] ?? null, $workItemMap);
            $raw['parentId'] = $this->mapId($raw['parentId'] ?? null, $workItemMap);
            $raw['sprintId'] = $this->mapId($raw['sprintId'] ?? null, $sprintMap);
            $remappedDependencies = [];
            $rawDeps = $raw['dependsOnIds'] ?? [];
            if (is_array($rawDeps)) {
                foreach ($rawDeps as $oldDependencyId) {
                    if (!is_string($oldDependencyId)) {
                        continue;
                    }
                    $mappedDependency = $workItemMap[$oldDependencyId] ?? null;
                    if ($mappedDependency !== null && !in_array($mappedDependency, $remappedDependencies, true)) {
                        $remappedDependencies[] = $mappedDependency;
                    }
                }
            }
            $raw['dependsOnIds'] = $remappedDependencies;
            $comments = [];
            foreach (($raw['comments'] ?? []) as $comment) {
                if (!is_array($comment)) {
                    continue;
                }
                $comment['id'] = Ids::new('cmt');
                $comment['authorId'] = $this->mapId($comment['authorId'] ?? null, $userMap) ?? $ctx->user->id;
                $comments[] = $comment;
            }
            $raw['comments'] = $comments;
            $raw['events'] = $this->mapEvents($raw['events'] ?? [], $userMap);
            $raw['archived'] = false;
            $counts['workItems']++;
            if (!$dry) {
                $this->app->workItemsRepo->save(WorkItemDTO::fromArray($raw));
            }
        }
        $counts['projectHistoryEvents'] = 0;
        $counts['projectHistorySnapshots'] = 0;
        if (is_array($sections['projectHistory'] ?? null)) {
            foreach (($sections['projectHistory']['events'] ?? []) as $raw) {
                if (!is_array($raw)) {
                    continue;
                }
                $mappedProject = $this->mapId($raw['projectId'] ?? null, $projectMap);
                if ($mappedProject === null) {
                    continue;
                }
                $raw['id'] = Ids::new('phe');
                $raw['tenantId'] = $realTarget;
                $raw['projectId'] = $mappedProject;
                $raw['sprintId'] = $this->mapId($raw['sprintId'] ?? null, $sprintMap);
                $raw['fromSprintId'] = $this->mapId($raw['fromSprintId'] ?? null, $sprintMap);
                $raw['toSprintId'] = $this->mapId($raw['toSprintId'] ?? null, $sprintMap);
                $raw['workItemId'] = $this->mapId($raw['workItemId'] ?? null, $workItemMap);
                $raw['actorId'] = $this->mapId($raw['actorId'] ?? null, $userMap);
                $counts['projectHistoryEvents']++;
                if (!$dry) {
                    $this->app->projectHistoryRepo->saveEvent(DeliveryHistoryEventDTO::fromArray($raw));
                }
            }
            foreach (($sections['projectHistory']['snapshots'] ?? []) as $raw) {
                if (!is_array($raw)) {
                    continue;
                }
                $mappedProject = $this->mapId($raw['projectId'] ?? null, $projectMap);
                if ($mappedProject === null) {
                    continue;
                }
                $raw['id'] = Ids::new('phs');
                $raw['tenantId'] = $realTarget;
                $raw['projectId'] = $mappedProject;
                $raw['sprintId'] = $this->mapId($raw['sprintId'] ?? null, $sprintMap);
                if (!isset($raw['scope']) || $raw['scope'] === '') {
                    $raw['scope'] = $raw['sprintId'] !== null ? 'sprint' : 'project';
                }
                $counts['projectHistorySnapshots']++;
                if (!$dry) {
                    $this->app->projectHistoryRepo->saveSnapshot(DeliverySnapshotDTO::fromArray($raw));
                }
            }
        }
        if (is_array($sections['workspacePlugins'] ?? null)) {
            $enabledPlugins = array_values(array_unique(array_map('strval', array_filter($sections['workspacePlugins'], 'is_string'))));
            $counts['workspacePlugins'] = count($enabledPlugins);
            if (!$dry && $realTarget !== '') {
                $this->app->store->mutateTenant($realTarget, 'workspace_plugins.json', static function (array &$doc) use ($enabledPlugins): void {
                    $doc['version'] = 1;
                    $doc['enabled'] = $enabledPlugins;
                    $doc['updatedAt'] = Dates::now();
                }, ['version' => 1, 'enabled' => []]);
            }
        }
        if (is_array($sections['governanceLifecyclePolicies'] ?? null)) {
            $counts['governanceLifecyclePolicies'] = $this->app->dataLifecycleService->importPolicies($realTarget, $sections['governanceLifecyclePolicies'], $dry);
        }
        if (is_array($sections['governanceAssessmentTemplates'] ?? null)) {
            $counts['governanceAssessmentTemplates'] = $this->app->governanceComplianceService->importTemplates($realTarget, $sections['governanceAssessmentTemplates'], $dry);
        }
        if (is_array($sections['governanceSettings'] ?? null)) {
            $counts['governanceSettings'] = $this->app->governanceComplianceService->importSettings($realTarget, $sections['governanceSettings'], $dry);
        }
        if (is_array($sections['tenantQuotas'] ?? null)) {
            $quotaImport = $this->app->tenantQuotas->importForTransfer($realTarget, $sections['tenantQuotas'], $dry);
            $counts['tenantQuotas'] = $quotaImport['imported'] ? 1 : 0;
            foreach ($quotaImport['warnings'] as $warning) {
                $warnings[] = $warning;
            }
        }
        if (is_array($sections['authConfig'] ?? null)) {
            $authImport = $this->app->authSecurity->importForTransfer($realTarget, $sections['authConfig'], $dry);
            $counts['authConfig'] = $authImport['imported'] ? 1 : 0;
            foreach ($authImport['warnings'] as $warning) {
                $warnings[] = $warning;
            }
        }
        if (is_array($sections['reportSubscriptions'] ?? null)) {
            $reportImport = $this->app->reportSubscriptions->importForTransfer($realTarget, $sections['reportSubscriptions'], $ctx->user->id, $dry, [
                'serviceId' => $assetMap,
                'groupId' => $groupMap,
                'customerOrganisationId' => $orgMap,
                'contractId' => $contractMap,
            ]);
            $counts['reportSubscriptions'] = $reportImport['count'];
            foreach ($reportImport['warnings'] as $warning) {
                $warnings[] = $warning;
            }
        }
        if (is_array($sections['webhookSubscriptions'] ?? null)) {
            $webhookImport = $this->app->webhooks->importForTransfer($realTarget, $sections['webhookSubscriptions'], $dry);
            $counts['webhookSubscriptions'] = $webhookImport['count'];
            foreach ($webhookImport['warnings'] as $warning) {
                $warnings[] = $warning;
            }
        }
        if (is_array($sections['appGrants'] ?? null)) {
            $importedGrants = [];
            foreach ($sections['appGrants'] as $grantRow) {
                if (!is_array($grantRow) || !is_string($grantRow['app'] ?? null) || !is_string($grantRow['provider'] ?? null)) {
                    continue;
                }
                $importedGrants[] = [
                    'app' => $grantRow['app'],
                    'provider' => $grantRow['provider'],
                    'scopes' => array_values(array_unique(array_map('strval', is_array($grantRow['scopes'] ?? null) ? $grantRow['scopes'] : []))),
                    'explicit' => true,
                    'updatedAt' => is_string($grantRow['updatedAt'] ?? null) ? $grantRow['updatedAt'] : Dates::now(),
                    'updatedBy' => $this->mapId($grantRow['updatedBy'] ?? null, $userMap) ?? $ctx->user->id,
                ];
            }
            $counts['appGrants'] = count($importedGrants);
            if (!$dry && $realTarget !== '') {
                $now = Dates::now();
                $this->app->store->mutateTenant($realTarget, AppGrantService::FILE, static function (array &$doc) use ($importedGrants, $now): void {
                    $doc['version'] = 1;
                    $doc['grants'] = $importedGrants;
                    $doc['updatedAt'] = $now;
                }, AppGrantService::DEFAULT_DOC);
            }
        }

        // --- Sale Sail CRM records ---------------------------------------
        // Every Sale Sail record gets a fresh id; internal links between CRM
        // records and links to Tiny Tickets customers/users are remapped.
        // Transactional CRM records are skipped when transactions are excluded.
        if (!$includeTransactions) {
            foreach (['saleSailCampaigns', 'saleSailCompanies', 'saleSailContacts', 'saleSailLeads', 'saleSailOpportunities', 'saleSailOffers', 'saleSailActivities', 'saleSailMailThreads', 'saleSailMailMessages'] as $sectionName) {
                if (array_key_exists($sectionName, $sections)) {
                    $counts[$sectionName] = 0;
                }
            }
        }
        $sailSections = $includeTransactions ? [
            'saleSailCampaigns' => ['file' => 'sale_sail_campaigns.json', 'prefix' => 'ssm'],
            'saleSailCompanies' => ['file' => 'sale_sail_companies.json', 'prefix' => 'ssc'],
            'saleSailContacts' => ['file' => 'sale_sail_contacts.json', 'prefix' => 'ssp'],
            'saleSailLeads' => ['file' => 'sale_sail_leads.json', 'prefix' => 'ssl'],
            'saleSailOpportunities' => ['file' => 'sale_sail_opportunities.json', 'prefix' => 'sso'],
            'saleSailOffers' => ['file' => 'sale_sail_offers.json', 'prefix' => 'ssf'],
            'saleSailActivities' => ['file' => 'sale_sail_activities.json', 'prefix' => 'ssa'],
            'saleSailMailThreads' => ['file' => 'sale_sail_mail_threads.json', 'prefix' => 'sst'],
            'saleSailMailMessages' => ['file' => 'sale_sail_mail_messages.json', 'prefix' => 'sse'],
        ] : [];
        $sailIdMaps = [];
        foreach ($sailSections as $sectionName => $meta) {
            $sailIdMaps[$sectionName] = [];
            foreach (($sections[$sectionName] ?? []) as $raw) {
                if (is_array($raw) && is_string($raw['id'] ?? null) && $raw['id'] !== '') {
                    $sailIdMaps[$sectionName][$raw['id']] = Ids::new($meta['prefix']);
                }
            }
        }
        $sailMap = static function (mixed $value, array $map): ?string {
            if (!is_string($value) || $value === '') {
                return null;
            }
            return $map[$value] ?? null;
        };
        foreach ($sailSections as $sectionName => $meta) {
            $rows = [];
            foreach (($sections[$sectionName] ?? []) as $raw) {
                if (!is_array($raw) || !is_string($raw['id'] ?? null) || !isset($sailIdMaps[$sectionName][$raw['id']])) {
                    continue;
                }
                $raw['id'] = $sailIdMaps[$sectionName][$raw['id']];
                $raw['tenantId'] = $realTarget !== '' ? $realTarget : (string) ($raw['tenantId'] ?? '');
                if (array_key_exists('ownerId', $raw)) {
                    $raw['ownerId'] = $this->mapId($raw['ownerId'], $userMap);
                }
                switch ($sectionName) {
                    case 'saleSailCompanies':
                        if (array_key_exists('convertedOrganisationId', $raw)) {
                            $raw['convertedOrganisationId'] = $this->mapId($raw['convertedOrganisationId'], $orgMap);
                        }
                        break;
                    case 'saleSailContacts':
                        if (array_key_exists('companyId', $raw)) {
                            $raw['companyId'] = $sailMap($raw['companyId'], $sailIdMaps['saleSailCompanies']);
                        }
                        if (array_key_exists('convertedContactId', $raw)) {
                            $raw['convertedContactId'] = $this->mapId($raw['convertedContactId'], $contactMap);
                        }
                        break;
                    case 'saleSailLeads':
                        if (array_key_exists('campaignId', $raw) && $raw['campaignId'] !== null && $raw['campaignId'] !== '') {
                            $raw['campaignId'] = $sailMap($raw['campaignId'], $sailIdMaps['saleSailCampaigns']);
                        }
                        if (array_key_exists('companyId', $raw)) {
                            $raw['companyId'] = $sailMap($raw['companyId'], $sailIdMaps['saleSailCompanies']);
                        }
                        if (array_key_exists('contactId', $raw)) {
                            $raw['contactId'] = $sailMap($raw['contactId'], $sailIdMaps['saleSailContacts']);
                        }
                        if (array_key_exists('convertedOrganisationId', $raw)) {
                            $raw['convertedOrganisationId'] = $this->mapId($raw['convertedOrganisationId'], $orgMap);
                        }
                        if (array_key_exists('convertedContactId', $raw)) {
                            $raw['convertedContactId'] = $this->mapId($raw['convertedContactId'], $contactMap);
                        }
                        if (array_key_exists('convertedContractId', $raw)) {
                            $raw['convertedContractId'] = $this->mapId($raw['convertedContractId'], $contractMap);
                        }
                        if (array_key_exists('convertedOpportunityId', $raw)) {
                            $raw['convertedOpportunityId'] = $sailMap($raw['convertedOpportunityId'], $sailIdMaps['saleSailOpportunities']);
                        }
                        break;
                    case 'saleSailOpportunities':
                        if (array_key_exists('leadId', $raw)) {
                            $raw['leadId'] = $sailMap($raw['leadId'], $sailIdMaps['saleSailLeads']);
                        }
                        break;
                    case 'saleSailOffers':
                        if (array_key_exists('leadId', $raw)) {
                            $raw['leadId'] = $sailMap($raw['leadId'], $sailIdMaps['saleSailLeads']);
                        }
                        if (array_key_exists('opportunityId', $raw)) {
                            $raw['opportunityId'] = $sailMap($raw['opportunityId'], $sailIdMaps['saleSailOpportunities']);
                        }
                        if (array_key_exists('submittedById', $raw)) {
                            $raw['submittedById'] = $this->mapId($raw['submittedById'], $userMap);
                        }
                        if (array_key_exists('decidedById', $raw)) {
                            $raw['decidedById'] = $this->mapId($raw['decidedById'], $userMap);
                        }
                        if (array_key_exists('sentById', $raw)) {
                            $raw['sentById'] = $this->mapId($raw['sentById'], $userMap);
                        }
                        if (array_key_exists('sentMailMessageId', $raw)) {
                            $raw['sentMailMessageId'] = $sailMap($raw['sentMailMessageId'], $sailIdMaps['saleSailMailMessages']);
                        }
                        if (array_key_exists('sentMailThreadId', $raw)) {
                            $raw['sentMailThreadId'] = $sailMap($raw['sentMailThreadId'], $sailIdMaps['saleSailMailThreads']);
                        }
                        break;
                    case 'saleSailActivities':
                        if (array_key_exists('leadId', $raw)) {
                            $raw['leadId'] = $sailMap($raw['leadId'], $sailIdMaps['saleSailLeads']);
                        }
                        if (array_key_exists('opportunityId', $raw)) {
                            $raw['opportunityId'] = $sailMap($raw['opportunityId'], $sailIdMaps['saleSailOpportunities']);
                        }
                        break;
                    case 'saleSailMailThreads':
                        if (array_key_exists('leadId', $raw)) {
                            $raw['leadId'] = $sailMap($raw['leadId'], $sailIdMaps['saleSailLeads']);
                        }
                        if (array_key_exists('opportunityId', $raw)) {
                            $raw['opportunityId'] = $sailMap($raw['opportunityId'], $sailIdMaps['saleSailOpportunities']);
                        }
                        if (array_key_exists('companyId', $raw)) {
                            $raw['companyId'] = $sailMap($raw['companyId'], $sailIdMaps['saleSailCompanies']);
                        }
                        if (array_key_exists('contactId', $raw)) {
                            $raw['contactId'] = $sailMap($raw['contactId'], $sailIdMaps['saleSailContacts']);
                        }
                        break;
                    case 'saleSailMailMessages':
                        if (array_key_exists('threadId', $raw)) {
                            $raw['threadId'] = $sailMap($raw['threadId'], $sailIdMaps['saleSailMailThreads']) ?? '';
                        }
                        // Mail account ids are tenant-local; keep the address and resolve the account again.
                        if (array_key_exists('accountId', $raw)) {
                            $raw['accountId'] = null;
                        }
                        $raw['leaseToken'] = null;
                        $raw['leaseExpiresAt'] = null;
                        break;
                }
                $rows[] = $raw;
            }
            $counts[$sectionName] = count($rows);
            if (!$dry && $realTarget !== '' && $rows !== []) {
                $this->app->store->mutateTenant($realTarget, $meta['file'], static function (array &$doc) use ($rows): void {
                    $existing = is_array($doc['items'] ?? null) ? $doc['items'] : [];
                    foreach ($rows as $row) {
                        $existing[] = $row;
                    }
                    $doc['version'] = 1;
                    $doc['items'] = array_values($existing);
                }, ['version' => 1, 'items' => []]);
            }
        }
        if (is_array($sections['saleSailMailSettings'] ?? null) && $sections['saleSailMailSettings'] !== []) {
            $settingsRow = $sections['saleSailMailSettings'];
            $settingsRow['tenantId'] = $realTarget;
            $settingsRow['defaultAccountId'] = '';
            $settingsRow['updatedAt'] = Dates::now();
            $counts['saleSailMailSettings'] = 1;
            if (!$dry && $realTarget !== '') {
                $this->app->store->mutateTenant($realTarget, 'sale_sail_mail_settings.json', static function (array &$doc) use ($settingsRow): void {
                    $doc = $settingsRow;
                }, ['version' => 1, 'tenantId' => $realTarget]);
            }
        }

        // --- Assets -------------------------------------------------------
        $counts['assets'] = 0;
        foreach ($assetRows as $entry) {
            $raw = $entry['raw'];
            $existing = $entry['existing'];
            $raw['id'] = $entry['newId'];
            $raw['tenantId'] = $realTarget;
            $raw['ciNumber'] = $existing?->ciNumber ?? (string) ($raw['ciNumber'] ?? '');
            $raw['ownerId'] = $this->mapId($raw['ownerId'] ?? null, $userMap);
            $raw['supportGroupId'] = $this->mapId($raw['supportGroupId'] ?? null, $groupMap);
            $raw['roomId'] = $this->mapId($raw['roomId'] ?? null, $assetMap);
            $raw['rackId'] = $this->mapId($raw['rackId'] ?? null, $assetMap);
            $raw['networkId'] = $this->mapId($raw['networkId'] ?? null, $assetMap);
            $raw['decommissionedById'] = $this->mapId($raw['decommissionedById'] ?? null, $userMap);
            $raw['customerOrganisationId'] = $this->mapId($raw['customerOrganisationId'] ?? null, $orgMap);
            $raw['siteId'] = $this->mapId($raw['siteId'] ?? null, $siteMap);
            $raw['contractId'] = $this->mapId($raw['contractId'] ?? null, $contractMap);
            $deps = [];
            foreach (($raw['dependsOnIds'] ?? []) as $dep) {
                if (is_string($dep) && isset($assetMap[$dep]) && !in_array($assetMap[$dep], $deps, true)) {
                    $deps[] = $assetMap[$dep];
                }
            }
            $raw['dependsOnIds'] = $deps;
            if ($existing !== null && $realTarget !== '') {
                $raw['createdAt'] = $existing->createdAt;
            }
            $counts['assets']++;
            if (!$dry) {
                $this->app->assetsRepo->save(AssetDTO::fromArray($raw));
            }
        }
        if (is_array($sections['governanceObligations'] ?? null)) {
            $obligationRows = [];
            foreach ($sections['governanceObligations'] as $rawObligation) {
                if (!is_array($rawObligation)) {
                    continue;
                }
                $rawObligation['evidenceOwnerId'] = $this->mapId($rawObligation['evidenceOwnerId'] ?? null, $userMap);
                $rawObligation['serviceIds'] = $this->mapList($rawObligation['serviceIds'] ?? [], $assetMap);
                $obligationRows[] = $rawObligation;
            }
            $counts['governanceObligations'] = $this->app->governanceComplianceService->importObligations($realTarget, $obligationRows, $dry);
        }

        // --- Customer organisations, contacts, sites and contracts --------
        $counts['customerOrganisations'] = 0;
        foreach ($orgRows as $entry) {
            $raw = $entry['raw'];
            $existing = $entry['existing'];
            $raw['id'] = $entry['newId'];
            $raw['tenantId'] = $realTarget;
            $raw['accountManagerId'] = $this->mapId($raw['accountManagerId'] ?? null, $userMap);
            $raw['directoryId'] = null; // directory connections/secrets are never exported
            if ($existing !== null) {
                $raw['createdAt'] = $existing->createdAt;
                $raw['code'] = $existing->code;
            }
            $counts['customerOrganisations']++;
            if (!$dry) {
                $this->app->customerOrganisationsRepo->save(CustomerOrganisationDTO::fromArray($raw));
            }
        }
        $counts['customerContacts'] = 0;
        foreach ($contactRows as $entry) {
            $raw = $entry['raw'];
            $existing = $entry['existing'];
            $raw['id'] = $entry['newId'];
            $raw['tenantId'] = $realTarget;
            $raw['email'] = $entry['email'];
            $raw['organisationId'] = $this->mapId($raw['organisationId'] ?? null, $orgMap) ?? ($existing?->organisationId ?? '');
            $raw['userId'] = $this->mapId($raw['userId'] ?? null, $userMap);
            if ($raw['organisationId'] === '') {
                $warnings[] = sprintf('Skipped customer contact %s: owning organisation was not imported.', $entry['email']);
                continue;
            }
            if ($existing !== null) {
                $raw['createdAt'] = $existing->createdAt;
            }
            $counts['customerContacts']++;
            if (!$dry) {
                $this->app->customerContactsRepo->save(CustomerContactDTO::fromArray($raw));
            }
        }
        $counts['customerSites'] = 0;
        foreach ($siteRows as $entry) {
            $raw = $entry['raw'];
            $existing = $entry['existing'];
            if ($entry['organisationId'] === '') {
                continue;
            }
            $raw['id'] = $entry['newId'];
            $raw['tenantId'] = $realTarget;
            $raw['organisationId'] = $entry['organisationId'];
            if ($existing !== null) {
                $raw['createdAt'] = $existing->createdAt;
            }
            $counts['customerSites']++;
            if (!$dry) {
                $this->app->customerSitesRepo->save(CustomerSiteDTO::fromArray($raw));
            }
        }
        $counts['customerContracts'] = 0;
        foreach ($contractRows as $entry) {
            $raw = $entry['raw'];
            $existing = $entry['existing'];
            if ($entry['organisationId'] === '') {
                continue;
            }
            $raw['id'] = $entry['newId'];
            $raw['tenantId'] = $realTarget;
            $raw['organisationId'] = $entry['organisationId'];
            $raw['coveredAssetIds'] = $this->mapList($raw['coveredAssetIds'] ?? [], $assetMap);
            $raw['ownerId'] = $this->mapId($raw['ownerId'] ?? null, $userMap);
            if ($existing !== null) {
                $raw['createdAt'] = $existing->createdAt;
            }
            $counts['customerContracts']++;
            if (!$dry) {
                $this->app->contractsRepo->save(ContractDTO::fromArray($raw));
            }
        }

        // --- Categories ---------------------------------------------------
        $counts['categories'] = 0;
        $existingCategories = [];
        if (!$isDryPlaceholder) {
            foreach ($this->app->categoriesRepo->forTenant($realTarget) as $c) {
                $existingCategories[$c->objectType . '|' . $c->id] = $c;
            }
        }
        foreach (($sections['categories'] ?? []) as $raw) {
            if (!is_array($raw) || !is_string($raw['id'] ?? null)) {
                continue;
            }
            $objectType = (string) ($raw['objectType'] ?? '');
            $existing = $existingCategories[$objectType . '|' . $raw['id']] ?? null;
            $raw['tenantId'] = $realTarget;
            $raw['base'] = false;
            if ($existing !== null) {
                $raw['createdAt'] = $existing->createdAt;
            }
            $counts['categories']++;
            if (!$dry) {
                $this->app->categoriesRepo->save(CategoryDTO::fromArray($raw));
            }
        }

        // --- Value lists --------------------------------------------------
        $counts['valueLists'] = 0;
        $existingValues = [];
        $validListKeys = $this->app->dataListService->listKeys();
        if (!$isDryPlaceholder) {
            foreach ($this->app->dataListsRepo->forTenant($realTarget) as $v) {
                $existingValues[$v->listKey . '|' . $v->id] = $v;
            }
        }
        foreach (($sections['valueLists'] ?? []) as $raw) {
            if (!is_array($raw) || !is_string($raw['id'] ?? null)) {
                continue;
            }
            $listKey = (string) ($raw['listKey'] ?? '');
            if (!in_array($listKey, $validListKeys, true)) {
                $warnings[] = sprintf('Skipped value-list entry %s: unknown list %s.', (string) $raw['id'], $listKey);
                continue;
            }
            $reserved = false;
            foreach ($this->app->dataListService->baseEntries($listKey) as $base) {
                if ($base->id === $raw['id']) {
                    $reserved = true;
                    break;
                }
            }
            if ($reserved) {
                $warnings[] = sprintf('Skipped value-list entry %s/%s: id is reserved by the immutable base list.', $listKey, (string) $raw['id']);
                continue;
            }
            $existing = $existingValues[$listKey . '|' . $raw['id']] ?? null;
            $raw['tenantId'] = $realTarget;
            if ($existing !== null) {
                $raw['createdAt'] = $existing->createdAt;
            }
            $counts['valueLists']++;
            if (!$dry) {
                $this->app->dataListsRepo->save(DataListEntryDTO::fromArray($raw));
            }
        }

        // --- SLA levels ---------------------------------------------------
        $counts['slaLevels'] = 0;
        $existingSla = [];
        if (!$isDryPlaceholder) {
            foreach ($this->app->slaLevelsRepo->forTenant($realTarget) as $s) {
                $existingSla[$s->criticality . '|' . $s->environment] = $s;
            }
        }
        foreach (($sections['slaLevels'] ?? []) as $raw) {
            if (!is_array($raw)) {
                continue;
            }
            $key = ((string) ($raw['criticality'] ?? 'medium')) . '|' . ((string) ($raw['environment'] ?? 'production'));
            $existing = $existingSla[$key] ?? null;
            $raw['id'] = $existing?->id ?? Ids::new('sla');
            $raw['tenantId'] = $realTarget;
            if ($existing !== null) {
                $raw['createdAt'] = $existing->createdAt;
            }
            $counts['slaLevels']++;
            if (!$dry) {
                $this->app->slaLevelsRepo->save(SlaLevelDTO::fromArray($raw));
            }
        }

        // --- Routing rules ------------------------------------------------
        $counts['routingRules'] = 0;
        $existingRules = [];
        if (!$isDryPlaceholder) {
            foreach ($this->app->rulesRepo->forTenant($realTarget) as $r) {
                $existingRules[$r->name] = $r;
            }
        }
        foreach (($sections['routingRules'] ?? []) as $raw) {
            if (!is_array($raw)) {
                continue;
            }
            $groupId = $this->mapId($raw['groupId'] ?? null, $groupMap);
            if ($groupId === null) {
                $warnings[] = sprintf('Skipped routing rule "%s": target support group was not imported.', (string) ($raw['name'] ?? ''));
                continue;
            }
            $existing = $existingRules[(string) ($raw['name'] ?? '')] ?? null;
            $raw['id'] = $existing?->id ?? Ids::new('rule');
            $raw['tenantId'] = $realTarget;
            $raw['groupId'] = $groupId;
            $raw['createdById'] = $this->mapId($raw['createdById'] ?? null, $userMap) ?? $ctx->user->id;
            $raw['routingCursor'] = 0;
            if ($existing !== null) {
                $raw['createdAt'] = $existing->createdAt;
            }
            $counts['routingRules']++;
            if (!$dry) {
                $this->app->rulesRepo->save(RoutingRuleDTO::fromArray($raw));
            }
        }

        // --- Service catalogue items --------------------------------------
        $counts['serviceCatalogItems'] = 0;
        $existingCatalog = [];
        if (!$isDryPlaceholder) {
            foreach ($this->app->serviceCatalogRepo->forTenant($realTarget) as $item) {
                $existingCatalog[strtolower($item->code)] = $item;
            }
        }
        $catalogMap = [];
        foreach (($sections['serviceCatalogItems'] ?? []) as $raw) {
            if (!is_array($raw)) {
                continue;
            }
            $code = strtolower(trim((string) ($raw['code'] ?? '')));
            if ($code === '') {
                $warnings[] = 'Skipped a service catalogue item without a code.';
                continue;
            }
            $existing = $existingCatalog[$code] ?? null;
            $raw['id'] = $existing?->id ?? Ids::new('cat');
            if (isset($raw['id']) && isset($existing) === false) {
                $catalogMap[(string) ($raw['id'] ?? '')] = $raw['id'];
            }
            $raw['tenantId'] = $realTarget;
            $raw['ownerId'] = $this->mapId($raw['ownerId'] ?? null, $userMap);
            $raw['supportGroupId'] = $this->mapId($raw['supportGroupId'] ?? null, $groupMap);
            if (is_array($raw['eligibility'] ?? null)) {
                $elig = $raw['eligibility'];
                if (isset($elig['groups']) && is_array($elig['groups'])) {
                    $elig['groups'] = array_values(array_unique(array_filter(array_map(fn ($id) => is_string($id) ? ($groupMap[$id] ?? $id) : null, $elig['groups']))));
                }
                if (isset($elig['organisations']) && is_array($elig['organisations'])) {
                    $elig['organisations'] = array_values(array_unique(array_filter(array_map(fn ($id) => is_string($id) ? ($orgMap[$id] ?? $id) : null, $elig['organisations']))));
                }
                if (isset($elig['contracts']) && is_array($elig['contracts'])) {
                    $elig['contracts'] = array_values(array_unique(array_filter(array_map(fn ($id) => is_string($id) ? ($contractMap[$id] ?? $id) : null, $elig['contracts']))));
                }
                $raw['eligibility'] = $elig;
            }
            if ($existing !== null) {
                $raw['createdAt'] = $existing->createdAt;
            } else {
                $raw['createdAt'] = (string) ($raw['createdAt'] ?? Dates::now());
            }
            $counts['serviceCatalogItems']++;
            if (!$dry) {
                $this->app->serviceCatalogRepo->save(ServiceCatalogItemDTO::fromArray($raw));
            }
        }

        // --- Mail queues --------------------------------------------------
        $counts['mailQueues'] = 0;
        $existingQueues = [];
        if (!$isDryPlaceholder) {
            foreach ($this->app->mailQueuesRepo->forTenant($realTarget) as $q) {
                $existingQueues[strtolower($q->email)] = $q;
            }
        }
        foreach (($sections['mailQueues'] ?? []) as $raw) {
            if (!is_array($raw)) {
                continue;
            }
            $email = strtolower(trim((string) ($raw['email'] ?? '')));
            if ($email === '' || !Input::isEmail($email)) {
                $warnings[] = 'Skipped a mail queue with an invalid email address.';
                continue;
            }
            $existing = $existingQueues[$email] ?? null;
            if ($existing !== null && !$isDryPlaceholder && $existing->tenantId !== $realTarget) {
                $warnings[] = sprintf('Skipped mail queue %s: address is used by another tenant.', $email);
                continue;
            }
            $raw['id'] = $existing?->id ?? Ids::new('mq');
            $raw['tenantId'] = $realTarget;
            $raw['email'] = $email;
            if ($existing !== null) {
                $raw['createdAt'] = $existing->createdAt;
            }
            $counts['mailQueues']++;
            if (!$dry) {
                $this->app->mailQueuesRepo->save(MailQueueDTO::fromArray($raw));
            }
        }

        // --- Change templates --------------------------------------------
        $counts['changeTemplates'] = 0;
        $existingTemplates = [];
        if (!$isDryPlaceholder) {
            foreach ($this->app->changeTemplatesRepo->forTenant($realTarget) as $t) {
                $existingTemplates[mb_strtolower($t->name)] = $t;
            }
        }
        $templateMap = [];
        foreach (($sections['changeTemplates'] ?? []) as $raw) {
            if (!is_array($raw)) {
                continue;
            }
            $name = trim((string) ($raw['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $existing = $existingTemplates[mb_strtolower($name)] ?? null;
            $newId = $existing?->id ?? Ids::new('ctpl');
            if (is_string($raw['id'] ?? null)) {
                $templateMap[$raw['id']] = $newId;
            }
            $raw['id'] = $newId;
            $raw['tenantId'] = $realTarget;
            $raw['createdById'] = $this->mapId($raw['createdById'] ?? null, $userMap) ?? $ctx->user->id;
            $raw['updatedById'] = $this->mapId($raw['updatedById'] ?? null, $userMap) ?? $ctx->user->id;
            if ($existing !== null) {
                $raw['createdAt'] = $existing->createdAt;
            }
            $counts['changeTemplates']++;
            if (!$dry) {
                $this->app->changeTemplatesRepo->save(ChangeTemplateDTO::fromArray($raw));
            }
        }

        // --- Calendar windows --------------------------------------------
        $counts['calendarWindows'] = 0;
        $windowMap = [];
        $existingWindows = [];
        if (!$isDryPlaceholder) {
            foreach ($this->app->calendarWindowsRepo->forTenant($realTarget) as $w) {
                $existingWindows[$w->name . '|' . $w->start] = $w;
            }
        }
        foreach (($sections['calendarWindows'] ?? []) as $raw) {
            if (!is_array($raw)) {
                continue;
            }
            $key = ((string) ($raw['name'] ?? '')) . '|' . ((string) ($raw['start'] ?? ''));
            $existing = $existingWindows[$key] ?? null;
            $oldWindowId = is_string($raw['id'] ?? null) ? $raw['id'] : null;
            $raw['id'] = $existing?->id ?? Ids::new('cw');
            if ($oldWindowId !== null) {
                $windowMap[$oldWindowId] = $raw['id'];
            }
            $raw['tenantId'] = $realTarget;
            $assetIds = [];
            foreach (($raw['assetIds'] ?? []) as $oldAssetId) {
                if (is_string($oldAssetId) && isset($assetMap[$oldAssetId]) && !in_array($assetMap[$oldAssetId], $assetIds, true)) {
                    $assetIds[] = $assetMap[$oldAssetId];
                }
            }
            $raw['assetIds'] = $assetIds;
            $raw['createdById'] = $this->mapId($raw['createdById'] ?? null, $userMap) ?? $ctx->user->id;
            if ($existing !== null) {
                $raw['createdAt'] = $existing->createdAt;
            }
            $counts['calendarWindows']++;
            if (!$dry) {
                $this->app->calendarWindowsRepo->save(ChangeCalendarWindowDTO::fromArray($raw));
            }
        }

        // --- SLA calendars & tenant SLA policy ----------------------------
        $counts['slaCalendars'] = 0;
        $existingCalendars = [];
        if (!$isDryPlaceholder) {
            foreach ($this->app->slaCalendarsRepo->forTenant($realTarget) as $calendar) {
                $existingCalendars[mb_strtolower($calendar->name)] = $calendar;
            }
        }
        foreach (($sections['slaCalendars'] ?? []) as $raw) {
            if (!is_array($raw)) {
                continue;
            }
            $name = trim((string) ($raw['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $existing = $existingCalendars[mb_strtolower($name)] ?? null;
            $raw['id'] = $existing?->id ?? Ids::new('slacal');
            $raw['tenantId'] = $realTarget;
            $raw['supportGroupIds'] = $this->mapList($raw['supportGroupIds'] ?? [], $groupMap);
            $raw['assetIds'] = $this->mapList($raw['assetIds'] ?? [], $assetMap);
            $raw['contractIds'] = $this->mapList($raw['contractIds'] ?? [], $contractMap);
            if ($existing !== null) {
                $raw['createdAt'] = $existing->createdAt;
            }
            $counts['slaCalendars']++;
            if (!$dry) {
                $this->app->slaCalendarsRepo->save(SlaCalendarDTO::fromArray($raw));
            }
        }
        $counts['slaPolicies'] = 0;
        foreach (($sections['slaPolicies'] ?? []) as $raw) {
            if (!is_array($raw)) {
                continue;
            }
            $existingPolicy = $isDryPlaceholder ? null : $this->app->slaPoliciesRepo->findForTenant($realTarget);
            $raw['id'] = $existingPolicy?->id ?? Ids::new('slapol');
            $raw['tenantId'] = $realTarget;
            if ($existingPolicy !== null) {
                $raw['createdAt'] = $existingPolicy->createdAt;
            }
            $counts['slaPolicies']++;
            if (!$dry) {
                $this->app->slaPoliciesRepo->save(SlaPolicyDTO::fromArray($raw));
            }
        }

        // --- Imported vulnerability definitions (NIST NVD / CVE) ---
        $counts['vulnerabilities'] = 0;
        $vulnRows = array_values(array_filter($sections['vulnerabilities'] ?? [], 'is_array'));
        if ($vulnRows !== []) {
            $counts['vulnerabilities'] = count($vulnRows);
            if (!$dry) {
                $this->app->vulnerabilityService->importVulnerabilities($realTarget, $vulnRows);
            }
        }

        // --- Saved views (shared configuration; personal defaults are not exported) ---
        $counts['views'] = 0;
        $existingViews = [];
        if (!$isDryPlaceholder) {
            foreach ($this->app->viewsRepo->forTenant($realTarget) as $v) {
                $existingViews[mb_strtolower($v->name) . '|' . $v->visibility] = $v;
            }
        }
        foreach (($sections['views'] ?? []) as $raw) {
            if (!is_array($raw) || !is_string($raw['name'] ?? null)) {
                continue;
            }
            $visibility = in_array(($raw['visibility'] ?? 'shared'), ['shared', 'private'], true) ? (string) $raw['visibility'] : 'shared';
            if ($visibility === 'private') {
                continue;
            }
            $existing = $existingViews[mb_strtolower((string) $raw['name']) . '|' . $visibility] ?? null;
            $raw['id'] = $existing?->id ?? Ids::new('view');
            $raw['tenantId'] = $realTarget;
            $raw['ownerId'] = $this->mapId($raw['ownerId'] ?? null, $userMap) ?? $ctx->user->id;
            $raw['visibility'] = 'shared';
            $raw['isDefault'] = false;
            if ($existing !== null) {
                $raw['createdAt'] = $existing->createdAt;
            }
            $counts['views']++;
            if (!$dry) {
                $this->app->viewsRepo->save(\TinyTickets\Dto\ViewDTO::fromArray($raw));
            }
        }

        // --- Knowledge ----------------------------------------------------
        $counts['knowledge'] = 0;
        $knowledgeMap = [];
        foreach (($sections['knowledge'] ?? []) as $raw) {
            if (!is_array($raw)) {
                continue;
            }
            $newId = Ids::new('kb');
            if (is_string($raw['id'] ?? null)) {
                $knowledgeMap[$raw['id']] = $newId;
            }
            $raw['id'] = $newId;
            $raw['tenantId'] = $realTarget;
            $raw['reference'] = $dry ? (string) ($raw['reference'] ?? 'KB-000000') : $this->app->sequenceRepo->nextKnowledgeNumber($realTarget);
            $raw['authorId'] = $this->mapId($raw['authorId'] ?? null, $userMap) ?? $ctx->user->id;
            $raw['ownerId'] = $this->mapId($raw['ownerId'] ?? null, $userMap) ?? $raw['authorId'];
            $raw['reviewerId'] = $this->mapId($raw['reviewerId'] ?? null, $userMap);
            $raw['assetIds'] = $this->mapList($raw['assetIds'] ?? [], $assetMap);
            $raw['events'] = $this->mapEvents($raw['events'] ?? [], $userMap);
            $counts['knowledge']++;
            if (!$dry) {
                $this->app->knowledgeRepo->save(KnowledgeArticleDTO::fromArray($raw));
            }
        }
        $counts['knowledgeVersions'] = 0;
        foreach (($sections['knowledgeVersions'] ?? []) as $raw) {
            if (!is_array($raw)) {
                continue;
            }
            $oldArticleId = is_string($raw['articleId'] ?? null) ? $raw['articleId'] : '';
            $newArticleId = $knowledgeMap[$oldArticleId] ?? null;
            if ($newArticleId === null) {
                continue;
            }
            $raw['id'] = Ids::new('kbv');
            $raw['tenantId'] = $realTarget;
            $raw['articleId'] = $newArticleId;
            $raw['ownerId'] = $this->mapId($raw['ownerId'] ?? null, $userMap);
            $raw['createdById'] = $this->mapId($raw['createdById'] ?? null, $userMap);
            $raw['assetIds'] = $this->mapList($raw['assetIds'] ?? [], $assetMap);
            $counts['knowledgeVersions']++;
            if (!$dry) {
                $this->app->knowledgeVersionRepo->save(KnowledgeVersionDTO::fromArray($raw));
            }
        }

        // --- Full transactional data -------------------------------------
        $ticketMap = [];
        $ticketNumberMap = [];
        $changeMap = [];
        $problemMap = [];
        $serviceRequestMap = [];
        $feedbackMap = [];
        $pirMap = [];
        $deferredDuplicateLinks = [];
        $releaseMap = [];
        $full = ($sections['counters'] ?? null) !== null || array_key_exists('tickets', $sections) || array_key_exists('changes', $sections);
        $counts['knowledgeFeedback'] = 0;
        if ($full && $includeTransactions) {
            foreach (($sections['knowledgeFeedback'] ?? []) as $raw) {
                if (!is_array($raw)) {
                    continue;
                }
                $oldArticleId = is_string($raw['articleId'] ?? null) ? $raw['articleId'] : '';
                $newArticleId = $knowledgeMap[$oldArticleId] ?? null;
                if ($newArticleId === null) {
                    continue;
                }
                $raw['id'] = Ids::new('kbf');
                $raw['tenantId'] = $realTarget;
                $raw['articleId'] = $newArticleId;
                $raw['submittedById'] = $this->mapId($raw['submittedById'] ?? null, $userMap);
                $counts['knowledgeFeedback']++;
                if (!$dry) {
                    $this->app->knowledgeFeedbackRepo->save(KnowledgeFeedbackDTO::fromArray($raw));
                }
            }
        }
        $importReleases = function () use ($sections, $realTarget, $dry, $ctx, $userMap, $groupMap, $windowMap, &$changeMap, &$ticketMap, &$counts, &$releaseMap): void {
            $counts['releases'] = 0;
            foreach (($sections['releases'] ?? []) as $raw) {
                if (!is_array($raw)) {
                    continue;
                }
                $oldReleaseId = is_string($raw['id'] ?? null) ? $raw['id'] : null;
                $newReleaseId = Ids::new('rel');
                if ($oldReleaseId !== null) {
                    $releaseMap[$oldReleaseId] = $newReleaseId;
                }
                $raw['id'] = $newReleaseId;
                $raw['tenantId'] = $realTarget;
                $raw['reference'] = $dry ? (string) ($raw['reference'] ?? 'REL-000000') : $this->app->sequenceRepo->nextReleaseNumber($realTarget);
                $raw['ownerId'] = $this->mapId($raw['ownerId'] ?? null, $userMap);
                $raw['supportGroupId'] = $this->mapId($raw['supportGroupId'] ?? null, $groupMap);
                $raw['maintenanceWindowId'] = $this->mapId($raw['maintenanceWindowId'] ?? null, $windowMap);
                $raw['changeIds'] = $this->mapList($raw['changeIds'] ?? [], $changeMap);
                $raw['incidentIds'] = $this->mapList($raw['incidentIds'] ?? [], $ticketMap);
                $raw['createdById'] = $this->mapId($raw['createdById'] ?? null, $userMap) ?? $ctx->user->id;
                $raw['cancelledById'] = $this->mapId($raw['cancelledById'] ?? null, $userMap);
                $raw['events'] = $this->mapEvents($raw['events'] ?? [], $userMap);
                $goNoGo = [];
                foreach (($raw['goNoGo'] ?? []) as $item) {
                    if (is_string($item)) {
                        $label = trim($item);
                        if ($label !== '') {
                            $goNoGo[] = ['id' => Ids::new('gng'), 'label' => $label, 'done' => false, 'notes' => ''];
                        }
                        continue;
                    }
                    if (!is_array($item)) {
                        continue;
                    }
                    $label = trim((string) ($item['label'] ?? $item['title'] ?? $item['name'] ?? ''));
                    if ($label === '') {
                        continue;
                    }
                    $goNoGo[] = [
                        'id' => Ids::new('gng'),
                        'label' => $label,
                        'done' => (bool) ($item['done'] ?? false),
                        'notes' => trim((string) ($item['notes'] ?? '')),
                    ];
                }
                $raw['goNoGo'] = $goNoGo;
                $raw['archived'] = false;
                $counts['releases']++;
                if (!$dry) {
                    $this->app->releasesRepo->save(ReleaseDTO::fromArray($raw));
                }
            }
        };
        if ($full && $includeTransactions) {
            // Tickets first (problems/changes reference them; feedback/PIR attach to them).
            $counts['tickets'] = 0;
            foreach (($sections['tickets'] ?? []) as $raw) {
                if (!is_array($raw)) {
                    continue;
                }
                $oldId = is_string($raw['id'] ?? null) ? $raw['id'] : null;
                $newId = Ids::new('tkt');
                $newNumber = $dry ? (string) ($raw['number'] ?? 'INC-000000') : $this->app->sequenceRepo->nextTicketNumber($realTarget);
                if ($oldId !== null) {
                    $ticketMap[$oldId] = $newId;
                    $ticketNumberMap[$oldId] = $newNumber;
                }
                $raw['id'] = $newId;
                $raw['tenantId'] = $realTarget;
                $raw['number'] = $newNumber;
                $raw['reportedById'] = $this->mapId($raw['reportedById'] ?? null, $userMap);
                $raw['groupId'] = $this->mapId($raw['groupId'] ?? null, $groupMap);
                $raw['assigneeId'] = $this->mapId($raw['assigneeId'] ?? null, $userMap);
                $raw['assetIds'] = $this->mapList($raw['assetIds'] ?? [], $assetMap);
                $raw['knowledgeArticleIds'] = $this->mapList($raw['knowledgeArticleIds'] ?? [], $knowledgeMap);
                $raw['customerOrganisationId'] = $this->mapId($raw['customerOrganisationId'] ?? null, $orgMap);
                $raw['customerContactId'] = $this->mapId($raw['customerContactId'] ?? null, $contactMap);
                $raw['siteId'] = $this->mapId($raw['siteId'] ?? null, $siteMap);
                $raw['contractId'] = $this->mapId($raw['contractId'] ?? null, $contractMap);
                $raw['projectId'] = $this->mapId($raw['projectId'] ?? null, $projectMap);
                $raw['workItemId'] = $this->mapId($raw['workItemId'] ?? null, $workItemMap);
                $raw['majorIncidentDeclaredById'] = $this->mapId($raw['majorIncidentDeclaredById'] ?? null, $userMap);
                $raw['incidentCommanderId'] = $this->mapId($raw['incidentCommanderId'] ?? null, $userMap);
                $raw['commsLeadId'] = $this->mapId($raw['commsLeadId'] ?? null, $userMap);
                $raw['scribeId'] = $this->mapId($raw['scribeId'] ?? null, $userMap);
                $oldDuplicateId = is_string($raw['duplicateOfTicketId'] ?? null) && $raw['duplicateOfTicketId'] !== '' ? (string) $raw['duplicateOfTicketId'] : null;
                $raw['duplicateOfTicketId'] = null;
                if ($oldDuplicateId !== null) {
                    $deferredDuplicateLinks[$newId] = $oldDuplicateId;
                }
                if (is_array($raw['comments'] ?? null)) {
                    foreach ($raw['comments'] as &$comment) {
                        if (is_array($comment)) {
                            $comment['authorId'] = $this->mapId($comment['authorId'] ?? null, $userMap) ?? (string) ($comment['authorId'] ?? '');
                        }
                    }
                    unset($comment);
                }
                $raw['events'] = $this->mapEvents($raw['events'] ?? [], $userMap);
                $raw['archived'] = false;
                $counts['tickets']++;
                if (!$dry) {
                    $this->app->ticketsRepo->save(TicketDTO::fromArray($raw));
                }
            }
            foreach ($deferredDuplicateLinks as $newTicketId => $oldDuplicateId) {
                if (!isset($ticketMap[$oldDuplicateId])) {
                    continue;
                }
                if (!$dry) {
                    $linkedTicket = $this->app->ticketsRepo->find($realTarget, $newTicketId);
                    if ($linkedTicket !== null) {
                        $linkedTicket->duplicateOfTicketId = $ticketMap[$oldDuplicateId];
                        $this->app->ticketsRepo->save($linkedTicket);
                    }
                }
            }

            $counts['changes'] = 0;
            foreach (($sections['changes'] ?? []) as $raw) {
                if (!is_array($raw)) {
                    continue;
                }
                $newId = Ids::new('chg');
                if (is_string($raw['id'] ?? null)) {
                    $changeMap[$raw['id']] = $newId;
                }
                $raw['id'] = $newId;
                $raw['tenantId'] = $realTarget;
                $raw['reference'] = $dry ? (string) ($raw['reference'] ?? 'CHG-000000') : $this->app->sequenceRepo->nextChangeNumber($realTarget);
                foreach (['createdById', 'submittedById', 'decidedById', 'startedById', 'cancelledById'] as $key) {
                    $raw[$key] = $this->mapId($raw[$key] ?? null, $userMap);
                }
                $raw['assetIds'] = $this->mapList($raw['assetIds'] ?? [], $assetMap);
                $raw['templateId'] = $this->mapId($raw['templateId'] ?? null, $templateMap);
                $raw['customerOrganisationId'] = $this->mapId($raw['customerOrganisationId'] ?? null, $orgMap);
                $raw['contractId'] = $this->mapId($raw['contractId'] ?? null, $contractMap);
                $raw['events'] = $this->mapEvents($raw['events'] ?? [], $userMap);
                $raw['archived'] = false;
                $counts['changes']++;
                if (!$dry) {
                    $this->app->changesRepo->save(ChangeDTO::fromArray($raw));
                }
            }

            $importReleases();

            $counts['problems'] = 0;
            foreach (($sections['problems'] ?? []) as $raw) {
                if (!is_array($raw)) {
                    continue;
                }
                $newId = Ids::new('prb');
                if (is_string($raw['id'] ?? null)) {
                    $problemMap[$raw['id']] = $newId;
                }
                $raw['id'] = $newId;
                $raw['tenantId'] = $realTarget;
                $raw['reference'] = $dry ? (string) ($raw['reference'] ?? 'PRB-000000') : $this->app->sequenceRepo->nextProblemNumber($realTarget);
                $raw['ownerId'] = $this->mapId($raw['ownerId'] ?? null, $userMap);
                $raw['supportGroupId'] = $this->mapId($raw['supportGroupId'] ?? null, $groupMap);
                $raw['createdById'] = $this->mapId($raw['createdById'] ?? null, $userMap) ?? $ctx->user->id;
                $raw['assetIds'] = $this->mapList($raw['assetIds'] ?? [], $assetMap);
                $raw['incidentIds'] = $this->mapList($raw['incidentIds'] ?? [], $ticketMap);
                $raw['changeIds'] = $this->mapList($raw['changeIds'] ?? [], $changeMap);
                $raw['customerOrganisationId'] = $this->mapId($raw['customerOrganisationId'] ?? null, $orgMap);
                $raw['contractId'] = $this->mapId($raw['contractId'] ?? null, $contractMap);
                $raw['projectId'] = $this->mapId($raw['projectId'] ?? null, $projectMap);
                $raw['workItemId'] = $this->mapId($raw['workItemId'] ?? null, $workItemMap);
                $raw['events'] = $this->mapEvents($raw['events'] ?? [], $userMap);
                $raw['archived'] = false;
                $counts['problems']++;
                if (!$dry) {
                    $this->app->problemsRepo->save(ProblemDTO::fromArray($raw));
                }
            }

            $counts['serviceRequests'] = 0;
            foreach (($sections['serviceRequests'] ?? []) as $raw) {
                if (!is_array($raw)) {
                    continue;
                }
                $newId = Ids::new('srv');
                if (is_string($raw['id'] ?? null)) {
                    $serviceRequestMap[$raw['id']] = $newId;
                }
                $raw['id'] = $newId;
                $raw['tenantId'] = $realTarget;
                $raw['reference'] = $dry ? (string) ($raw['reference'] ?? 'SR-000000') : $this->app->sequenceRepo->nextServiceRequestNumber($realTarget);
                $raw['requestedById'] = $this->mapId($raw['requestedById'] ?? null, $userMap) ?? '';
                $raw['supportGroupId'] = $this->mapId($raw['supportGroupId'] ?? null, $groupMap);
                $raw['assigneeId'] = $this->mapId($raw['assigneeId'] ?? null, $userMap);
                $raw['assetIds'] = $this->mapList($raw['assetIds'] ?? [], $assetMap);
                $raw['customerOrganisationId'] = $this->mapId($raw['customerOrganisationId'] ?? null, $orgMap);
                $raw['customerContactId'] = $this->mapId($raw['customerContactId'] ?? null, $contactMap);
                $raw['siteId'] = $this->mapId($raw['siteId'] ?? null, $siteMap);
                $raw['contractId'] = $this->mapId($raw['contractId'] ?? null, $contractMap);
                $raw['events'] = $this->mapEvents($raw['events'] ?? [], $userMap);
                $raw['archived'] = false;
                $counts['serviceRequests']++;
                if (!$dry) {
                    $this->app->serviceRequestsRepo->save(ServiceRequestDTO::fromArray($raw));
                }
            }

            $counts['workPlazaProducts'] = 0;
            foreach (($sections['workPlazaProducts'] ?? []) as $raw) {
                if (!is_array($raw)) {
                    continue;
                }
                $raw['id'] = Ids::new('prd');
                $raw['tenantId'] = $realTarget;
                $raw['userId'] = $this->mapId($raw['userId'] ?? null, $userMap) ?? '';
                $raw['sourceRequestId'] = $this->mapId($raw['sourceRequestId'] ?? null, $serviceRequestMap) ?? '';
                $raw['lastRequestId'] = $this->mapId($raw['lastRequestId'] ?? null, $serviceRequestMap) ?? '';
                $raw['removalRequestId'] = $this->mapId($raw['removalRequestId'] ?? null, $serviceRequestMap) ?? '';
                $raw['removalCatalogItemId'] = $this->mapId($raw['removalCatalogItemId'] ?? null, $catalogMap ?? []);
                $raw['events'] = array_values(array_filter(is_array($raw['events'] ?? null) ? $raw['events'] : [], 'is_array'));
                $counts['workPlazaProducts']++;
                if (!$dry) {
                    $this->app->workPlazaInventory->save(WorkPlazaProductDTO::fromArray($raw));
                }
            }

            $counts['feedback'] = 0;
            foreach (($sections['feedback'] ?? []) as $raw) {
                if (!is_array($raw) || !is_string($raw['ticketId'] ?? null) || !isset($ticketMap[$raw['ticketId']])) {
                    continue;
                }
                $oldFeedbackId = is_string($raw['id'] ?? null) ? $raw['id'] : null;
                $newFeedbackId = Ids::new('fbk');
                if ($oldFeedbackId !== null) {
                    $feedbackMap[$oldFeedbackId] = $newFeedbackId;
                }
                $raw['id'] = $newFeedbackId;
                $raw['tenantId'] = $realTarget;
                $raw['ticketId'] = $ticketMap[$raw['ticketId']];
                $raw['ticketNumber'] = $ticketNumberMap[$raw['ticketId']] ?? (string) ($raw['ticketNumber'] ?? '');
                $counts['feedback']++;
                if (!$dry) {
                    $this->app->feedbackRepo->save(FeedbackDTO::fromArray($raw));
                }
            }

            $counts['privacyRequests'] = $this->app->privacyRequests->importForTenant(
                is_array($sections['privacyRequests'] ?? null) ? array_values(array_filter($sections['privacyRequests'], 'is_array')) : [],
                $realTarget,
                $userMap,
                $dry
            );
            $counts['privacyRestrictions'] = $this->app->privacy->importRestrictionsForTenant(
                is_array($sections['privacyRestrictions'] ?? null) ? array_values(array_filter($sections['privacyRestrictions'], 'is_array')) : [],
                $realTarget,
                $dry
            );

            $counts['pirs'] = 0;
            foreach (($sections['pirs'] ?? []) as $raw) {
                if (!is_array($raw)) {
                    continue;
                }
                $newId = Ids::new('pir');
                if (is_string($raw['id'] ?? null)) {
                    $pirMap[$raw['id']] = $newId;
                }
                $raw['id'] = $newId;
                $raw['tenantId'] = $realTarget;
                $oldPirTicketId = is_string($raw['ticketId'] ?? null) ? $raw['ticketId'] : null;
                $raw['ticketId'] = $this->mapId($raw['ticketId'] ?? null, $ticketMap);
                if ($oldPirTicketId !== null && isset($ticketNumberMap[$oldPirTicketId])) {
                    $raw['ticketNumber'] = $ticketNumberMap[$oldPirTicketId];
                }
                $raw['facilitatorId'] = $this->mapId($raw['facilitatorId'] ?? null, $userMap);
                $raw['createdById'] = $this->mapId($raw['createdById'] ?? null, $userMap) ?? $ctx->user->id;
                $raw['releaseId'] = $this->mapId($raw['releaseId'] ?? null, $releaseMap);
                $raw['changeId'] = $this->mapId($raw['changeId'] ?? null, $changeMap);
                $counts['pirs']++;
                if (!$dry) {
                    $this->app->pirRepo->save(PirDTO::fromArray($raw));
                }
            }

            $counts['improvementActions'] = 0;
            foreach (($sections['improvementActions'] ?? []) as $raw) {
                if (!is_array($raw)) {
                    continue;
                }
                $raw['id'] = Ids::new('imp');
                $raw['tenantId'] = $realTarget;
                $raw['ownerId'] = $this->mapId($raw['ownerId'] ?? null, $userMap);
                $raw['createdById'] = $this->mapId($raw['createdById'] ?? null, $userMap) ?? $ctx->user->id;
                $sourceMap = match ((string) ($raw['sourceType'] ?? '')) {
                    'pir' => $pirMap,
                    'problem' => $problemMap,
                    'change_failure' => $changeMap,
                    'release_failure' => $releaseMap,
                    'feedback' => $feedbackMap,
                    default => [],
                };
                $raw['sourceId'] = $this->mapId($raw['sourceId'] ?? null, $sourceMap);
                $counts['improvementActions']++;
                if (!$dry) {
                    $this->app->improvementActionsRepo->save(ImprovementActionDTO::fromArray($raw));
                }
            }
            $workflowParentMaps = [
                'ticket' => $ticketMap,
                'change' => $changeMap,
                'problem' => $problemMap,
                'service_request' => $serviceRequestMap,
                'pir' => $pirMap,
            ];
            $counts['tasks'] = 0;
            foreach (($sections['tasks'] ?? []) as $raw) {
                if (!is_array($raw)) {
                    continue;
                }
                $parentType = (string) ($raw['parentType'] ?? '');
                $oldParentId = is_string($raw['parentId'] ?? null) ? $raw['parentId'] : '';
                $mappedParent = isset($workflowParentMaps[$parentType][$oldParentId]) ? $workflowParentMaps[$parentType][$oldParentId] : null;
                if ($mappedParent === null) {
                    continue;
                }
                $raw['id'] = Ids::new('tsk');
                $raw['tenantId'] = $realTarget;
                $raw['parentId'] = $mappedParent;
                $raw['assigneeId'] = $this->mapId($raw['assigneeId'] ?? null, $userMap);
                $raw['groupId'] = $this->mapId($raw['groupId'] ?? null, $groupMap);
                $raw['createdById'] = $this->mapId($raw['createdById'] ?? null, $userMap) ?? $ctx->user->id;
                $raw['completedById'] = $this->mapId($raw['completedById'] ?? null, $userMap);
                $raw['events'] = $this->mapEvents($raw['events'] ?? [], $userMap);
                $raw['archived'] = false;
                $counts['tasks']++;
                if (!$dry) {
                    $this->app->tasksRepo->save(TaskDTO::fromArray($raw));
                }
            }
            $counts['approvals'] = 0;
            foreach (($sections['approvals'] ?? []) as $raw) {
                if (!is_array($raw)) {
                    continue;
                }
                $parentType = (string) ($raw['parentType'] ?? '');
                $oldParentId = is_string($raw['parentId'] ?? null) ? $raw['parentId'] : '';
                $mappedParent = isset($workflowParentMaps[$parentType][$oldParentId]) ? $workflowParentMaps[$parentType][$oldParentId] : null;
                if ($mappedParent === null) {
                    continue;
                }
                $raw['id'] = Ids::new('apr');
                $raw['tenantId'] = $realTarget;
                $raw['parentId'] = $mappedParent;
                $raw['requestedById'] = $this->mapId($raw['requestedById'] ?? null, $userMap) ?? $ctx->user->id;
                $steps = [];
                foreach (($raw['steps'] ?? []) as $step) {
                    if (!is_array($step)) {
                        continue;
                    }
                    $type = (string) ($step['approverType'] ?? 'user');
                    if ($type === 'user') {
                        $mappedApprover = $this->mapId($step['approverId'] ?? null, $userMap);
                        if ($mappedApprover === null) {
                            continue;
                        }
                        $step['approverId'] = $mappedApprover;
                    } elseif ($type === 'group') {
                        $mappedGroup = $this->mapId($step['approverId'] ?? null, $groupMap);
                        if ($mappedGroup === null) {
                            continue;
                        }
                        $step['approverId'] = $mappedGroup;
                    }
                    $step['id'] = Ids::new('ast');
                    $step['decidedById'] = $this->mapId($step['decidedById'] ?? null, $userMap);
                    $step['delegatedFromId'] = $this->mapId($step['delegatedFromId'] ?? null, $userMap);
                    $steps[] = $step;
                }
                if ($steps === []) {
                    continue;
                }
                $raw['steps'] = $steps;
                $raw['events'] = $this->mapEvents($raw['events'] ?? [], $userMap);
                $counts['approvals']++;
                if (!$dry) {
                    $this->app->approvalsRepo->save(ApprovalDTO::fromArray($raw));
                }
            }

            $counts['majorIncidentUpdates'] = 0;
            foreach (($sections['majorIncidentUpdates'] ?? []) as $raw) {
                if (!is_array($raw)) {
                    continue;
                }
                $oldTicketId = is_string($raw['ticketId'] ?? null) ? (string) $raw['ticketId'] : '';
                if ($oldTicketId === '' || !isset($ticketMap[$oldTicketId])) {
                    continue;
                }
                $raw['id'] = Ids::new('miu');
                $raw['tenantId'] = $realTarget;
                $raw['ticketId'] = $ticketMap[$oldTicketId];
                $raw['authorId'] = $this->mapId($raw['authorId'] ?? null, $userMap) ?? $ctx->user->id;
                $counts['majorIncidentUpdates']++;
                if (!$dry) {
                    $this->app->majorIncidentUpdatesRepo->save(MajorIncidentUpdateDTO::fromArray($raw));
                }
            }

            $counts['standups'] = 0;
            foreach (($sections['standups'] ?? []) as $raw) {
                if (!is_array($raw)) {
                    continue;
                }
                $mappedProject = $this->mapId($raw['projectId'] ?? null, $projectMap);
                $mappedUser = $this->mapId($raw['userId'] ?? null, $userMap);
                if ($mappedProject === null || $mappedUser === null) {
                    continue;
                }
                $raw['id'] = Ids::new('std');
                $raw['tenantId'] = $realTarget;
                $raw['projectId'] = $mappedProject;
                $raw['userId'] = $mappedUser;
                $counts['standups']++;
                if (!$dry) {
                    $this->app->standupsRepo->save(StandupDTO::fromArray($raw));
                }
            }
            $counts['standupSessions'] = 0;
            foreach (($sections['standupSessions'] ?? []) as $raw) {
                if (!is_array($raw)) {
                    continue;
                }
                $mappedProject = $this->mapId($raw['projectId'] ?? null, $projectMap);
                if ($mappedProject === null) {
                    continue;
                }
                $raw['id'] = Ids::new('stds');
                $raw['tenantId'] = $realTarget;
                $raw['projectId'] = $mappedProject;
                $raw['speakingOrder'] = $this->mapList($raw['speakingOrder'] ?? [], $userMap);
                $raw['spokenUserIds'] = $this->mapList($raw['spokenUserIds'] ?? [], $userMap);
                $raw['currentSpeakerId'] = $this->mapId($raw['currentSpeakerId'] ?? null, $userMap);
                $counts['standupSessions']++;
                if (!$dry) {
                    $this->app->standupSessionsRepo->save(StandupSessionDTO::fromArray($raw));
                }
            }
            $counts['ceremonySessions'] = 0;
            foreach (($sections['ceremonySessions'] ?? []) as $raw) {
                if (!is_array($raw)) {
                    continue;
                }
                $mappedProject = $this->mapId($raw['projectId'] ?? null, $projectMap);
                if ($mappedProject === null) {
                    continue;
                }
                $raw['id'] = Ids::new('cer');
                $raw['tenantId'] = $realTarget;
                $raw['projectId'] = $mappedProject;
                $raw['facilitatorId'] = $this->mapId($raw['facilitatorId'] ?? null, $userMap);
                if (isset($raw['contextId']) && isset($sprintMap[(string) $raw['contextId']])) {
                    $raw['contextId'] = $sprintMap[(string) $raw['contextId']];
                }
                $raw['sprintId'] = $this->mapId($raw['sprintId'] ?? null, $sprintMap);
                $stepStates = [];
                foreach (($raw['stepStates'] ?? []) as $stepKey => $state) {
                    if (!is_string($stepKey) || !is_array($state)) {
                        continue;
                    }
                    if (is_array($state['estimates'] ?? null)) {
                        $mappedEstimates = [];
                        foreach ($state['estimates'] as $oldItemId => $value) {
                            if (isset($workItemMap[(string) $oldItemId])) {
                                $mappedEstimates[$workItemMap[(string) $oldItemId]] = $value;
                            }
                        }
                        $state['estimates'] = $mappedEstimates;
                    }
                    $stepStates[$stepKey] = $state;
                }
                $raw['stepStates'] = $stepStates;
                $decisions = [];
                foreach (($raw['decisionLog'] ?? []) as $entry) {
                    if (!is_array($entry)) {
                        continue;
                    }
                    $entry['id'] = Ids::new('dec');
                    $entry['byId'] = $this->mapId($entry['byId'] ?? null, $userMap);
                    if (($entry['type'] ?? '') === 'item_refined') {
                        $entry['itemId'] = $this->mapId($entry['itemId'] ?? null, $workItemMap);
                        $entry['sprintId'] = $this->mapId($entry['sprintId'] ?? null, $sprintMap);
                    }
                    $decisions[] = $entry;
                }
                $raw['decisionLog'] = $decisions;
                $actionItems = [];
                foreach (($raw['actionItems'] ?? []) as $action) {
                    if (!is_array($action)) {
                        continue;
                    }
                    $action['id'] = Ids::new('act');
                    $action['ownerId'] = $this->mapId($action['ownerId'] ?? null, $userMap);
                    $action['workItemId'] = $this->mapId($action['workItemId'] ?? null, $workItemMap);
                    $action['createdById'] = $this->mapId($action['createdById'] ?? null, $userMap);
                    $actionItems[] = $action;
                }
                $raw['actionItems'] = $actionItems;
                $counts['ceremonySessions']++;
                if (!$dry) {
                    $this->app->ceremonySessionsRepo->save(CeremonySessionDTO::fromArray($raw));
                }
            }
        } elseif ($full && !$includeTransactions) {
            $counts['transactionsSkipped'] = 1;
        }
        if (!($full && $includeTransactions)) {
            $importReleases();
        }

        $counts['prince2Governance'] = 0;
        if (is_array($sections['prince2Governance'] ?? null) && $sections['prince2Governance'] !== []) {
            $counts['prince2Governance'] = $this->app->prince2Service->importForTenant(
                array_values(array_filter($sections['prince2Governance'], 'is_array')),
                $realTarget,
                $projectMap,
                $userMap,
                $workItemMap,
                $sprintMap,
                $ticketMap,
                $changeMap,
                $releaseMap
            );
        }

        $counts['drawerTemplates'] = 0;
        if (is_array($sections['drawerTemplates'] ?? null)) {
            $counts['drawerTemplates'] = $this->app->drawerService->importTemplates(
                array_values(array_filter($sections['drawerTemplates'], 'is_array')),
                $realTarget,
                $userMap,
                $dry
            );
        }

        $counts['projectAccess'] = 0;
        if (is_array($sections['projectAccess'] ?? null) && $sections['projectAccess'] !== []) {
            $counts['projectAccess'] = $this->app->projectAccess->importAccessForTenant(
                array_values(array_filter($sections['projectAccess'], 'is_array')),
                $realTarget,
                $projectMap,
                $userMap,
                $groupMap,
                $dry
            );
        }

        // --- Doc Drawer data: drawers, ACLs, revisions, files and blobs ----
        $counts['drawerBlobs'] = 0;
        $validDrawerBlobs = [];
        foreach (($sections['drawerBlobs'] ?? []) as $sha => $encoded) {
            if (!is_string($sha) || preg_match('/^[a-f0-9]{64}$/', $sha) !== 1 || !is_string($encoded)) {
                continue;
            }
            $bytes = base64_decode($encoded, true);
            if ($bytes === false || !hash_equals($sha, hash('sha256', $bytes))) {
                $warnings[] = 'Skipped a Doc Drawer blob that failed its integrity check.';
                continue;
            }
            $validDrawerBlobs[$sha] = true;
            $counts['drawerBlobs']++;
            if (!$dry) {
                $this->app->drawerStorage->write($realTarget, $sha, $bytes);
            }
        }
        $nodeMap = [];
        foreach (($sections['drawerNodes'] ?? []) as $raw) {
            if (is_array($raw) && is_string($raw['id'] ?? null)) {
                $nodeMap[$raw['id']] = Ids::new('drn');
            }
        }
        $counts['drawerDrawers'] = 0;
        foreach (($sections['drawerDrawers'] ?? []) as $raw) {
            if (!is_array($raw) || !is_string($raw['id'] ?? null)) {
                continue;
            }
            $mappedDrawer = $drawerMap[$raw['id']] ?? null;
            if ($mappedDrawer === null) {
                continue;
            }
            $raw['id'] = $mappedDrawer;
            $raw['tenantId'] = $realTarget;
            $raw['createdBy'] = $this->mapId($raw['createdBy'] ?? null, $userMap) ?? $ctx->user->id;
            $access = [];
            foreach ((is_array($raw['access'] ?? null) ? $raw['access'] : []) as $entry) {
                if (!is_array($entry)) {
                    continue;
                }
                $type = (string) ($entry['principalType'] ?? '');
                $principalId = (string) ($entry['principalId'] ?? '');
                $role = (string) ($entry['role'] ?? '');
                if ($type === 'user') {
                    $principalId = $this->mapId($principalId, $userMap) ?? '';
                    if ($principalId === '') {
                        $warnings[] = sprintf('Skipped drawer ACL entry for a user that was not imported into the target tenant (drawer %s).', (string) ($raw['key'] ?? ''));
                        continue;
                    }
                } elseif ($type === 'group') {
                    $principalId = $this->mapId($principalId, $groupMap) ?? '';
                    if ($principalId === '') {
                        $warnings[] = sprintf('Skipped drawer ACL entry for a support group that was not imported into the target tenant (drawer %s).', (string) ($raw['key'] ?? ''));
                        continue;
                    }
                } elseif ($type !== 'directory_group') {
                    continue;
                }
                if ($principalId === '' || $role === '') {
                    continue;
                }
                $access[] = ['principalType' => $type, 'principalId' => $principalId, 'role' => $role];
            }
            $raw['access'] = $access;
            $accessEvents = [];
            foreach ((is_array($raw['accessEvents'] ?? null) ? $raw['accessEvents'] : []) as $event) {
                if (!is_array($event)) {
                    continue;
                }
                $event['by'] = $this->mapId($event['by'] ?? null, $userMap);
                if (($event['scope'] ?? '') === 'node') {
                    $mappedEventNode = is_string($event['nodeId'] ?? null) ? ($nodeMap[$event['nodeId']] ?? null) : null;
                    if ($mappedEventNode === null) {
                        continue;
                    }
                    $event['nodeId'] = $mappedEventNode;
                }
                $accessEvents[] = $event;
            }
            $raw['accessEvents'] = $accessEvents;
            $counts['drawerDrawers']++;
            if (!$dry) {
                $this->app->drawersRepo->saveDrawer(DrawerDTO::fromArray($raw));
            }
        }

        $revisionMap = [];
        foreach (($sections['drawerRevisions'] ?? []) as $raw) {
            if (is_array($raw) && is_string($raw['id'] ?? null)) {
                $revisionMap[$raw['id']] = Ids::new('drev');
            }
        }
        $drawerFileMap = [];
        foreach (($sections['drawerFiles'] ?? []) as $raw) {
            if (!is_array($raw) || !is_string($raw['id'] ?? null)) {
                continue;
            }
            $sha = is_string($raw['sha256'] ?? null) ? $raw['sha256'] : '';
            if ($sha !== '' && isset($validDrawerBlobs[$sha])) {
                $drawerFileMap[$raw['id']] = Ids::new('drf');
            }
        }
        $counts['drawerFiles'] = 0;
        foreach (($sections['drawerFiles'] ?? []) as $raw) {
            if (!is_array($raw) || !is_string($raw['id'] ?? null) || !isset($drawerFileMap[$raw['id']])) {
                continue;
            }
            $mappedDrawer = $this->mapId($raw['drawerId'] ?? null, $drawerMap);
            if ($mappedDrawer === null) {
                continue;
            }
            $raw['id'] = $drawerFileMap[$raw['id']];
            $raw['tenantId'] = $realTarget;
            $raw['drawerId'] = $mappedDrawer;
            $raw['nodeId'] = $this->mapId($raw['nodeId'] ?? null, $nodeMap);
            $raw['uploadedById'] = $this->mapId($raw['uploadedById'] ?? null, $userMap) ?? $ctx->user->id;
            $raw['uploadedByName'] = (string) ($raw['uploadedByName'] ?? $ctx->user->name);
            $counts['drawerFiles']++;
            if (!$dry) {
                $this->app->drawersRepo->saveFile(DrawerFileDTO::fromArray($raw));
            }
        }
        $counts['drawerConnectors'] = 0;
        if (is_array($sections['drawerConnectors'] ?? null) && $sections['drawerConnectors'] !== []) {
            $counts['drawerConnectors'] = $this->app->drawerConnectors->importConnectors(
                array_values(array_filter($sections['drawerConnectors'], 'is_array')),
                $realTarget,
                $userMap,
                $connectorMap,
                $dry
            );
        }
        $counts['drawerRevisions'] = 0;
        foreach (($sections['drawerRevisions'] ?? []) as $raw) {
            if (!is_array($raw) || !is_string($raw['id'] ?? null) || !isset($revisionMap[$raw['id']])) {
                continue;
            }
            $mappedDrawer = $this->mapId($raw['drawerId'] ?? null, $drawerMap);
            $mappedNode = $this->mapId($raw['nodeId'] ?? null, $nodeMap);
            if ($mappedDrawer === null || $mappedNode === null) {
                continue;
            }
            $raw['id'] = $revisionMap[$raw['id']];
            $raw['tenantId'] = $realTarget;
            $raw['drawerId'] = $mappedDrawer;
            $raw['nodeId'] = $mappedNode;
            $raw['parentRevisionId'] = $this->mapId($raw['parentRevisionId'] ?? null, $revisionMap);
            $raw['authorId'] = $this->mapId($raw['authorId'] ?? null, $userMap) ?? $ctx->user->id;
            $raw['authorName'] = (string) ($raw['authorName'] ?? $ctx->user->name);
            $markdown = (string) ($raw['markdown'] ?? '');
            $raw['markdown'] = preg_replace_callback('/drawer-file:\/\/([a-zA-Z0-9_]+)/', static function (array $m) use ($drawerFileMap): string {
                return 'drawer-file://' . ($drawerFileMap[$m[1]] ?? $m[1]);
            }, $markdown) ?? $markdown;
            $raw['markdown'] = DrawioRenderer::rewriteEmbedFileIds((string) $raw['markdown'], $drawerFileMap);
            $raw['markdown'] = DrawerConnectorService::rewriteConnectorIds((string) $raw['markdown'], $connectorMap);
            $attachments = [];
            foreach ((is_array($raw['attachments'] ?? null) ? $raw['attachments'] : []) as $attachment) {
                if (!is_array($attachment)) {
                    continue;
                }
                $oldAttachmentId = (string) ($attachment['id'] ?? '');
                if (isset($drawerFileMap[$oldAttachmentId])) {
                    $attachment['id'] = $drawerFileMap[$oldAttachmentId];
                    $attachments[] = $attachment;
                }
            }
            usort($attachments, static fn (array $a, array $b): int => strcmp((string) ($a['id'] ?? ''), (string) ($b['id'] ?? '')));
            $raw['attachments'] = $attachments;
            $snapshots = [];
            foreach ((is_array($raw['connectorSnapshots'] ?? null) ? $raw['connectorSnapshots'] : []) as $snapshot) {
                if (!is_array($snapshot)) {
                    continue;
                }
                $snapshot['connectorId'] = $this->mapId($snapshot['connectorId'] ?? null, $connectorMap) ?? ($snapshot['connectorId'] ?? null);
                $snapshots[] = $snapshot;
            }
            $raw['connectorSnapshots'] = $snapshots;
            $title = (string) ($raw['title'] ?? '');
            $raw['hash'] = DrawerManifestVerifier::revisionHash($title, (string) $raw['markdown'], $attachments, $snapshots);
            $workflow = [];
            foreach ((is_array($raw['workflow'] ?? null) ? $raw['workflow'] : []) as $event) {
                if (!is_array($event)) {
                    continue;
                }
                $event['byId'] = $this->mapId($event['byId'] ?? null, $userMap) ?? $ctx->user->id;
                $workflow[] = $event;
            }
            $raw['workflow'] = $workflow;
            $counts['drawerRevisions']++;
            if (!$dry) {
                $this->app->drawersRepo->saveRevision(DrawerRevisionDTO::fromArray($raw));
            }
        }
        $counts['drawerNodes'] = 0;
        foreach (($sections['drawerNodes'] ?? []) as $raw) {
            if (!is_array($raw) || !is_string($raw['id'] ?? null) || !isset($nodeMap[$raw['id']])) {
                continue;
            }
            $mappedDrawer = $this->mapId($raw['drawerId'] ?? null, $drawerMap);
            if ($mappedDrawer === null) {
                continue;
            }
            $raw['id'] = $nodeMap[$raw['id']];
            $raw['tenantId'] = $realTarget;
            $raw['drawerId'] = $mappedDrawer;
            $raw['parentId'] = $this->mapId($raw['parentId'] ?? null, $nodeMap);
            $raw['currentRevisionId'] = $this->mapId($raw['currentRevisionId'] ?? null, $revisionMap);
            $raw['publishedRevisionId'] = $this->mapId($raw['publishedRevisionId'] ?? null, $revisionMap);
            $raw['currentFileId'] = $this->mapId($raw['currentFileId'] ?? null, $drawerFileMap);
            $raw['createdBy'] = $this->mapId($raw['createdBy'] ?? null, $userMap) ?? $ctx->user->id;
            $nodeAccess = [];
            foreach ((is_array($raw['access'] ?? null) ? $raw['access'] : []) as $entry) {
                if (!is_array($entry)) {
                    continue;
                }
                $type = (string) ($entry['principalType'] ?? '');
                $principalId = (string) ($entry['principalId'] ?? '');
                $role = (string) ($entry['role'] ?? '');
                if ($type === 'user') {
                    $principalId = $this->mapId($principalId, $userMap) ?? '';
                    if ($principalId === '') {
                        $warnings[] = sprintf('Skipped drawer node ACL entry for a user that was not imported into the target tenant (node %s).', (string) ($raw['title'] ?? ''));
                        continue;
                    }
                } elseif ($type === 'group') {
                    $principalId = $this->mapId($principalId, $groupMap) ?? '';
                    if ($principalId === '') {
                        $warnings[] = sprintf('Skipped drawer node ACL entry for a support group that was not imported into the target tenant (node %s).', (string) ($raw['title'] ?? ''));
                        continue;
                    }
                } elseif ($type !== 'directory_group') {
                    continue;
                }
                if ($principalId === '' || $role === '') {
                    continue;
                }
                $nodeAccess[] = ['principalType' => $type, 'principalId' => $principalId, 'role' => $role];
            }
            $raw['access'] = $nodeAccess;
            $raw['inheritAccess'] = !array_key_exists('inheritAccess', $raw) || (bool) $raw['inheritAccess'];
            $counts['drawerNodes']++;
            if (!$dry) {
                $this->app->drawersRepo->saveNode(DrawerNodeDTO::fromArray($raw));
            }
        }
        $counts['drawerComments'] = 0;
        if (is_array($sections['drawerComments'] ?? null) && $sections['drawerComments'] !== []) {
            $counts['drawerComments'] = $this->app->drawerService->importComments(
                array_values(array_filter($sections['drawerComments'], 'is_array')),
                $realTarget,
                $drawerMap,
                $nodeMap,
                $revisionMap,
                $userMap,
                $dry
            );
        }
        $counts['drawerManifests'] = 0;
        if (is_array($sections['drawerManifests'] ?? null) && $sections['drawerManifests'] !== []) {
            $counts['drawerManifests'] = $this->app->drawerService->importManifests(
                array_values(array_filter($sections['drawerManifests'], 'is_array')),
                $realTarget,
                $drawerMap,
                $nodeMap,
                $revisionMap,
                $userMap,
                $dry,
                $warnings
            );
        }

        // --- Attachments --------------------------------------------------
        $counts['attachments'] = 0;
        $entityMaps = [
            'ticket' => $ticketMap,
            'change' => $changeMap,
            'problem' => $problemMap,
            'service_request' => $serviceRequestMap,
            'knowledge' => $knowledgeMap,
            'asset' => $assetMap,
            'sale_sail_mail_message' => $sailIdMaps['saleSailMailMessages'] ?? [],
            'sale_sail_offer' => $sailIdMaps['saleSailOffers'] ?? [],
        ];
        foreach (($sections['attachments'] ?? []) as $raw) {
            if (!is_array($raw)) {
                continue;
            }
            $entityType = (string) ($raw['entityType'] ?? '');
            $oldEntityId = (string) ($raw['entityId'] ?? '');
            $newEntityId = $entityMaps[$entityType][$oldEntityId] ?? null;
            if ($newEntityId === null) {
                continue;
            }
            $encoded = (string) ($raw['contentBase64'] ?? '');
            $bytes = base64_decode($encoded, true);
            if ($bytes === false || $bytes === '' || !hash_equals((string) ($raw['sha256'] ?? ''), hash('sha256', $bytes))) {
                $warnings[] = sprintf('Skipped attachment %s: content checksum does not match.', (string) ($raw['filename'] ?? 'unknown'));
                continue;
            }
            $newAttachmentId = Ids::new('att');
            $raw['id'] = $newAttachmentId;
            $raw['tenantId'] = $realTarget;
            $raw['entityId'] = $newEntityId;
            $raw['sizeBytes'] = strlen($bytes);
            $raw['uploadedById'] = $this->mapId($raw['uploadedById'] ?? null, $userMap) ?? $ctx->user->id;
            unset($raw['contentBase64']);
            $counts['attachments']++;
            if (!$dry) {
                $this->app->attachmentStorage->write($newAttachmentId, $bytes, $realTarget, \TinyTickets\Support\AttachmentStorage::appForEntityType((string) ($raw['entityType'] ?? 'ticket')));
                $this->app->attachmentsRepo->save(AttachmentDTO::fromArray($raw));
            }
        }

        $objectMaps = [
            'scope_crepe:project' => $projectMap,
            'projects:project' => $projectMap,
            'project' => $projectMap,
            'scope_crepe:work_item' => $workItemMap,
            'work_item' => $workItemMap,
            'scope_crepe:sprint' => $sprintMap,
            'sprint' => $sprintMap,
            'doc_drawer:drawer' => $drawerMap,
            'drawer' => $drawerMap,
            'doc_drawer:node' => $nodeMap,
            'drawer_node' => $nodeMap,
            'tiny_tickets:ticket' => $ticketMap,
            'ticket' => $ticketMap,
            'tiny_tickets:change' => $changeMap,
            'change' => $changeMap,
            'tiny_tickets:problem' => $problemMap,
            'problem' => $problemMap,
            'tiny_tickets:service_request' => $serviceRequestMap,
            'service_request' => $serviceRequestMap,
            'tiny_tickets:asset' => $assetMap,
            'asset' => $assetMap,
            'tiny_tickets:knowledge' => $knowledgeMap,
            'knowledge' => $knowledgeMap,
            'tiny_tickets:release' => $releaseMap,
            'release' => $releaseMap,
        ];
        $counts['accessGrants'] = 0;
        if (is_array($sections['accessGrants'] ?? null) && $sections['accessGrants'] !== []) {
            $counts['accessGrants'] = $this->app->accessGrants->importForTenant(
                array_values(array_filter($sections['accessGrants'], 'is_array')),
                $realTarget,
                $userMap,
                $groupMap,
                $objectMaps,
                $dry,
                $warnings
            );
        }

        // --- Counters (merge max so future numbering never regresses) ----
        if (!$dry && is_array($sections['counters'] ?? null)) {
            $this->app->store->mutateTenant($realTarget, 'counters.json', static function (array &$doc) use ($sections, $realTarget): void {
                foreach (self::COUNTER_BUCKETS as $bucket) {
                    if (!isset($sections['counters'][$bucket])) {
                        continue;
                    }
                    $doc[$bucket] = is_array($doc[$bucket] ?? null) ? $doc[$bucket] : [];
                    $doc[$bucket][$realTarget] = max((int) ($doc[$bucket][$realTarget] ?? 0), (int) $sections['counters'][$bucket]);
                }
            }, ['version' => 1]);
        }

        return ['counts' => $counts, 'warnings' => array_values(array_unique($warnings))];
    }

    /** @param array<string,string> $map */
    private function mapId(mixed $oldId, array $map): ?string
    {
        if (!is_string($oldId) || $oldId === '') {
            return null;
        }
        return $map[$oldId] ?? null;
    }

    /** @param array<string,string> $map @return string[] */
    private function mapList(mixed $ids, array $map): array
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
    private function mapEvents(mixed $events, array $userMap): array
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
