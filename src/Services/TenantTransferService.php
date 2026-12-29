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
        ];
        foreach ($this->app->appRuntime->manifestProviders() as $provider) {
            $export = $provider->exportTransferBlueprint($this->app, $tenantId);
            foreach ($export->sections as $sectionName => $sectionValue) {
                $sections[(string) $sectionName] = $sectionValue;
            }
            foreach ($export->warnings as $warning) {
                $warnings[] = $warning;
            }
        }
        $sections['accessGrants'] = $this->app->accessGrants->exportForTenant($tenantId);
        $sections['tasks'] = array_map(static fn (TaskDTO $t): array => $t->toArray(), $this->app->tasksRepo->forTenant($tenantId));
        $sections['approvals'] = array_map(static fn (ApprovalDTO $a): array => $a->toArray(), $this->app->approvalsRepo->forTenant($tenantId));
        $sections['mailQueues'] = array_map(static fn (MailQueueDTO $m): array => $m->toArray(), $this->app->mailQueuesRepo->forTenant($tenantId));
        $pluginDoc = $this->app->store->readTenant($tenantId, 'workspace_plugins.json', ['version' => 1, 'enabled' => []]);
        $sections['workspacePlugins'] = array_values(array_map('strval', is_array($pluginDoc['enabled'] ?? null) ? $pluginDoc['enabled'] : []));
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
        $warnings[] = 'Federation peer configuration and credentials are not included in exports; recreate peers, trust bindings and credentials after import/clone.';

        if ($mode === 'full') {
            foreach ($this->app->appRuntime->manifestProviders() as $provider) {
                $export = $provider->exportTransferFull($this->app, $tenantId, $includeAttachments);
                foreach ($export->sections as $sectionName => $sectionValue) {
                    $sections[(string) $sectionName] = $sectionValue;
                }
                foreach ($export->warnings as $warning) {
                    $warnings[] = $warning;
                }
            }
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
            $sections['federationReferences'] = $this->app->externalReferences->exportForTransfer($tenantId);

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
        $dry = $dryRun;
        $includeUsers = Input::bool($opts['includeUsers'] ?? true, true);
        $includeTransactions = Input::bool($opts['includeTransactions'] ?? true, true);
        $isDryPlaceholder = $dryRun && $targetTenantId === 'dry-run';
        $realTarget = $dryRun ? ($targetTenantId === 'dry-run' ? '' : $targetTenantId) : $targetTenantId;
        $full = ($sections['counters'] ?? null) !== null || array_key_exists('tickets', $sections) || array_key_exists('changes', $sections);
        $transfer = new AppTransferContext($this->app, $ctx, $targetTenantId, $dryRun, $includeTransactions, $full, $sections);
        $maps = &$transfer->maps;
        $counts = &$transfer->counts;
        $warnings = &$transfer->warnings;
        $groupMap = &$maps['group'];

        // --- Groups -------------------------------------------------------
        $existingGroups = [];
        if (!$isDryPlaceholder) {
            foreach ($this->app->groupsRepo->forTenant($realTarget) as $g) {
                $existingGroups[$g->code] = $g;
            }
        }
        $groupMap = [];
        $pendingGroupMeta = [];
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
            $kind = array_key_exists('kind', $raw)
                ? (trim((string) $raw['kind']) !== '' ? trim((string) $raw['kind']) : 'team')
                : ($existing?->kind ?? 'team');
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
                externalId: isset($raw['externalId']) && $raw['externalId'] !== '' ? (string) $raw['externalId'] : ($existing?->externalId),
                kind: $kind,
                parentId: $existing?->parentId,
                managerIds: $existing?->managerIds ?? [],
                deputyIds: $existing?->deputyIds ?? [],
            );
            $pendingGroupMeta[] = [
                'newId' => $newId,
                'hasParent' => array_key_exists('parentId', $raw),
                'parentId' => isset($raw['parentId']) && is_string($raw['parentId']) ? trim($raw['parentId']) : null,
                'hasManagers' => array_key_exists('managerIds', $raw),
                'managerIds' => Input::stringList($raw['managerIds'] ?? []),
                'hasDeputies' => array_key_exists('deputyIds', $raw),
                'deputyIds' => Input::stringList($raw['deputyIds'] ?? []),
            ];
            $counts['groups']++;
            if (!$dry) {
                $this->app->groupsRepo->save($group);
            }
        }


        foreach ($this->app->appRuntime->manifestProviders() as $provider) {
            $provider->planTransferImport($this->app, $transfer, $sections);
        }
        $assetMap = &$maps['asset'];
        $projectMap = &$maps['project'];
        $drawerMap = &$maps['drawer'];
        $connectorMap = &$maps['connector'];
        $orgMap = &$maps['org'];
        $contactMap = &$maps['contact'];
        $siteMap = &$maps['site'];
        $contractMap = &$maps['contract'];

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
                if (in_array($assignment->scopeType, [RoleAssignmentDTO::SCOPE_QUEUE, RoleAssignmentDTO::SCOPE_TEAM], true) && $assignment->scopeId !== null) {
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


        $maps['user'] = $userMap;
        unset($userMap);
        $userMap = &$maps['user'];
        $maps['group'] = $groupMap;

        // Team hierarchy and manager/deputy ids depend on both group and user maps.
        if (!$dry && $realTarget !== '') {
            foreach ($pendingGroupMeta as $meta) {
                $group = $this->app->groupsRepo->find($realTarget, (string) $meta['newId']);
                if ($group === null) {
                    continue;
                }
                $changed = false;
                if ($meta['hasParent']) {
                    $parentOld = is_string($meta['parentId']) ? $meta['parentId'] : '';
                    $group->parentId = $parentOld !== '' ? ($groupMap[$parentOld] ?? null) : null;
                    $changed = true;
                }
                if ($meta['hasManagers']) {
                    $mappedManagers = [];
                    foreach ($meta['managerIds'] as $oldUserId) {
                        if (isset($userMap[$oldUserId]) && !in_array($userMap[$oldUserId], $mappedManagers, true)) {
                            $mappedManagers[] = $userMap[$oldUserId];
                        }
                    }
                    $group->managerIds = $mappedManagers;
                    $changed = true;
                }
                if ($meta['hasDeputies']) {
                    $mappedDeputies = [];
                    foreach ($meta['deputyIds'] as $oldUserId) {
                        if (isset($userMap[$oldUserId]) && !in_array($userMap[$oldUserId], $mappedDeputies, true)) {
                            $mappedDeputies[] = $userMap[$oldUserId];
                        }
                    }
                    $group->deputyIds = $mappedDeputies;
                    $changed = true;
                }
                if ($changed) {
                    $group->updatedAt = Dates::now();
                    $this->app->groupsRepo->save($group);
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


        foreach ($this->app->appRuntime->manifestProviders() as $provider) {
            $provider->importTransferBlueprint($this->app, $transfer, $sections);
        }
        foreach ($this->app->appRuntime->manifestProviders() as $provider) {
            $provider->importTransferTransactions($this->app, $transfer, $sections);
        }
        foreach ($this->app->appRuntime->manifestProviders() as $provider) {
            $provider->importTransferDeferred($this->app, $transfer, $sections);
        }

        if ($full && $includeTransactions) {
            $ticketMap = &$maps['ticket'];
            $changeMap = &$maps['change'];
            $problemMap = &$maps['problem'];
            $serviceRequestMap = &$maps['serviceRequest'];
            $pirMap = &$maps['pir'];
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


        }



        $ticketMap = &$maps['ticket'];
        $changeMap = &$maps['change'];
        $problemMap = &$maps['problem'];
        $serviceRequestMap = &$maps['serviceRequest'];
        $knowledgeMap = &$maps['knowledge'];
        $assetMap = &$maps['asset'];
        $counts['federationReferences'] = 0;
        if (is_array($sections['federationReferences'] ?? null) && $sections['federationReferences'] !== []) {
            $ownerMapKeys = [
                'incident' => 'ticket',
                'ticket' => 'ticket',
                'project' => 'project',
                'work_item' => 'workItem',
                'change' => 'change',
                'problem' => 'problem',
                'service_request' => 'serviceRequest',
            ];
            $mapOwner = static function (string $ownerType, string $ownerId) use (&$maps, $ownerMapKeys): ?string {
                $key = $ownerMapKeys[$ownerType] ?? null;
                if ($key === null) {
                    return null;
                }
                $map = is_array($maps[$key] ?? null) ? $maps[$key] : [];
                return isset($map[$ownerId]) ? (string) $map[$ownerId] : null;
            };
            $import = $this->app->externalReferences->importForTransfer(
                $realTarget !== '' ? $realTarget : 'dry-run',
                array_values(array_filter($sections['federationReferences'], 'is_array')),
                $mapOwner,
                $ctx->user->id,
                $dry
            );
            $counts['federationReferences'] = $import['count'];
            foreach ($import['warnings'] as $warning) {
                $warnings[] = $warning;
            }
        }
        // --- Attachments --------------------------------------------------
        $counts['attachments'] = 0;
        $entityMaps = array_merge([
            'ticket' => $ticketMap,
            'change' => $changeMap,
            'problem' => $problemMap,
            'service_request' => $serviceRequestMap,
            'knowledge' => $knowledgeMap,
            'asset' => $assetMap,
        ], $transfer->attachmentEntityMaps);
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


        $objectMaps = [];
        foreach ($this->app->appRuntime->manifestProviders() as $provider) {
            $objectMaps = array_merge($objectMaps, $provider->transferObjectMaps($transfer));
        }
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
