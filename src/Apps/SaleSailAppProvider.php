<?php

declare(strict_types=1);

namespace TinyTickets\Apps;

use TinyTickets\App;
use TinyTickets\Archive\SaleSailArchiveProvider;
use TinyTickets\Data\Json\JsonSaleSailRepository;
use TinyTickets\Privacy\SaleSailPrivacyProvider;
use TinyTickets\Services\LocalSaleSailCustomerApiClient;
use TinyTickets\Services\SaleSailMailService;
use TinyTickets\Services\SaleSailService;

/** Sale Sail CRM app runtime ownership. */
final class SaleSailAppProvider extends AbstractAppRuntimeProvider
{
    public function appId(): string
    {
        return 'sale_sail';
    }

    public function storageFilePrefixes(): array
    {
        return ['sale_sail_'];
    }

    public function documents(): array
    {
        $files = [
            'sale_sail_campaigns.json', 'sale_sail_companies.json', 'sale_sail_contacts.json',
            'sale_sail_leads.json', 'sale_sail_opportunities.json', 'sale_sail_offers.json',
            'sale_sail_activities.json', 'sale_sail_mail_threads.json', 'sale_sail_mail_messages.json',
            'sale_sail_mail_settings.json', 'sale_sail_mail_agents.json',
        ];
        $documents = [];
        foreach ($files as $file) {
            $documents[$file] = $this->doc($file);
        }
        return $documents;
    }

    public function archiveTypePrefixes(): array
    {
        return ['sale_sail_'];
    }

    public function frameworkMigration(): array
    {
        $withOwner = static fn (string $file): array => [
            'file' => $file,
            'appId' => 'sale_sail',
            'scope' => 'tenant',
            'collection' => 'items',
            'fields' => [
                'ownerId' => ['from' => ['ownerId'], 'kind' => 'user', 'default' => null],
                'ownerTeamId' => ['from' => ['ownerTeamId', 'teamId'], 'kind' => 'team', 'default' => null],
                'sharedWith' => ['from' => ['sharedWith'], 'kind' => 'shares', 'default' => []],
            ],
        ];
        $withTeam = static fn (string $file): array => [
            'file' => $file,
            'appId' => 'sale_sail',
            'scope' => 'tenant',
            'collection' => 'items',
            'fields' => [
                'ownerTeamId' => ['from' => ['ownerTeamId', 'teamId'], 'kind' => 'team', 'default' => null],
                'sharedWith' => ['from' => ['sharedWith'], 'kind' => 'shares', 'default' => []],
            ],
        ];
        return [
            'ownershipDocuments' => [
                $withOwner('sale_sail_leads.json'),
                $withOwner('sale_sail_opportunities.json'),
                $withTeam('sale_sail_companies.json'),
                $withTeam('sale_sail_contacts.json'),
                $withOwner('sale_sail_mail_threads.json'),
            ],
        ];
    }
    public function domainEvents(): array
    {
        $defs = [];
        $events = [
            'offer.submitted' => ['sale_sail_offer', 'offerId', 'title', ['status', 'leadId', 'opportunityId']],
            'offer.approved' => ['sale_sail_offer', 'offerId', 'title', ['status', 'leadId', 'opportunityId']],
            'offer.changes_requested' => ['sale_sail_offer', 'offerId', 'title', ['status', 'leadId', 'opportunityId']],
            'lead.created' => ['lead', 'leadId', 'reference', ['status', 'ownerId', 'source']],
            'opportunity.won' => ['opportunity', 'opportunityId', 'reference', ['stage', 'amount', 'currency', 'ownerId']],
        ];
        foreach ($events as $type => [$entityType, $idKey, $refKey, $detailKeys]) {
            $defs[] = \TinyTickets\Domain\DomainDefinitionFactory::event('sale_sail', $type, $entityType, $idKey, $refKey);
            $defs[] = \TinyTickets\Domain\DomainDefinitionFactory::audit('sale_sail', $type, $entityType, $idKey, $refKey, $detailKeys, 'success');
        }
        foreach (['sale_sail_offer_requested', 'sale_sail_offer_approved', 'sale_sail_offer_rejected'] as $type) {
            $defs[] = \TinyTickets\Domain\DomainDefinitionFactory::notification('sale_sail', $type);
        }
        return $defs;
    }

    public function modules(): array
    {
        return [new \TinyTickets\Modules\SaleSailModule()];
    }

    public function registerRepositories(App $app): void
    {
        $app->saleSailRepo = new JsonSaleSailRepository($app->store);
        $app->appContracts->register('sale_sail.attachment_entities', new \TinyTickets\Services\SaleSailAttachmentEntityContract($app->saleSailRepo));
    }

    public function registerServices(App $app): void
    {
        $app->saleSailMailService = new SaleSailMailService(
            $app->saleSailRepo,
            $app->itsm,
            $app->mailQueuesRepo,
            $app->attachmentService,
            $app->store,
            $app->usersRepo,
            $app->privacy,
            $app->authorization,
            $app->groupsRepo,
            $app->appSettings
        );
        $app->saleSailService = new SaleSailService(
            $app->saleSailRepo,
            $app->itsm,
            new LocalSaleSailCustomerApiClient($app->tinyTicketsCustomerApi),
            $app->usersRepo,
            $app->saleSailMailService,
            $app->workspacePlugins,
            $app->attachmentService,
            $app->approvalPolicyService,
            $app->authorization,
            $app->appEvents,
            $app->userNotificationService,
            $app->domainEvents,
            $app->groupsRepo
        );
    }

    public function archiveProviders(App $app): array
    {
        return [new SaleSailArchiveProvider($app->saleSailRepo, $app->store)];
    }

    public function privacyProviders(App $app): array
    {
        return [new SaleSailPrivacyProvider($app->saleSailRepo)];
    }

    public function appSettings(App $app): array
    {
        $normalizeDomain = static function (string $domain): string {
            $domain = strtolower(trim($domain));
            $domain = ltrim($domain, '@');
            $domain = preg_replace('/^https?:\/\//', '', $domain) ?? $domain;
            $domain = explode('/', $domain)[0];
            $domain = explode(':', $domain)[0];
            $domain = rtrim($domain, '.');
            if (str_starts_with($domain, 'www.')) {
                $domain = substr($domain, 4);
            }
            return preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)+$/', $domain) === 1 ? $domain : '';
        };
        return [
            new \TinyTickets\Settings\AppSettingsDefinition(
                id: 'sale_sail_mail_settings',
                appId: 'sale_sail',
                file: 'sale_sail_mail_settings.json',
                fields: [
                    'defaultAccountId' => ['type' => 'string', 'default' => '', 'storage_key' => 'defaultAccountId'],
                    'allowedDomains' => ['type' => 'string_list', 'default' => [], 'storage_key' => 'allowedDomains'],
                    'unknownSenderPolicy' => [
                        'type' => 'enum',
                        'options' => ['create_lead', 'ignore'],
                        'default' => 'create_lead',
                        'storage_key' => 'unknownSenderPolicy',
                    ],
                    'sharingMode' => [
                        'type' => 'enum',
                        'options' => ['owner_only', 'team_shared', 'tenant_view_all'],
                        'default' => 'owner_only',
                        'storage_key' => 'sharingMode',
                    ],
                ],
                permissions: ['read' => 'app:sale_sail:view', 'manage' => 'app:sale_sail:mail.manage'],
                defaultDocumentLabel: 'Sale Sail mail settings',
                customValidator: static function (array $doc, array $input, \TinyTickets\Dto\AuthContextDTO $ctx, array $current) use ($app, $normalizeDomain): array {
                    $errors = [];
                    $defaultAccountId = trim((string) ($doc['defaultAccountId'] ?? ''));
                    if ($defaultAccountId !== '') {
                        $account = $app->mailQueuesRepo->find($ctx->tenant->id, $defaultAccountId);
                        if ($account === null || !$account->enabled || !$account->outboundEnabled) {
                            $errors['defaultAccountId'] = 'Choose an enabled outbound mail account.';
                        }
                    }
                    $domains = is_array($doc['allowedDomains'] ?? null) ? $doc['allowedDomains'] : [];
                    if (count($domains) > 100) {
                        $errors['allowedDomains'] = 'Up to 100 allowed domains can be configured.';
                    } else {
                        foreach ($domains as $domain) {
                            $value = trim((string) $domain);
                            if ($value === '' || $normalizeDomain($value) !== $value) {
                                $errors['allowedDomains'] = 'Enter valid domain names such as partner.example.';
                                break;
                            }
                        }
                    }
                    return $errors;
                },
                exportPolicy: 'include',
                audit: true,
                writeTimestamps: true,
                metadata: ['schema' => 'sale-sail-mail-settings-v1'],
                authorize: static function (\TinyTickets\Dto\AuthContextDTO $ctx, string $operation): bool {
                    if ($operation === 'manage') {
                        return $ctx->isMasterAdmin() || $ctx->tenantCan('core:admin.tenant') || $ctx->tenantCan('app:sale_sail:mail.manage');
                    }
                    return $ctx->can('app:sale_sail:view') || $ctx->can('app:sale_sail:mail.use') || $ctx->can('app:sale_sail:manage') || $ctx->can('app:sale_sail:mail.manage') || $ctx->can('core:admin.tenant');
                },
            ),
        ];
    }

    public function exportTransferBlueprint(App $app, string $tenantId): \TinyTickets\Services\AppTransferExport
    {
        $sailMailSettingsDoc = $app->store->readTenant($tenantId, 'sale_sail_mail_settings.json', []);
        $sections = [];
        if ($sailMailSettingsDoc !== []) {
            $sections['saleSailMailSettings'] = is_array($sailMailSettingsDoc) ? $sailMailSettingsDoc : [];
        }
        return new \TinyTickets\Services\AppTransferExport($sections, []);
    }

    public function exportTransferFull(App $app, string $tenantId, bool $includeAttachments): \TinyTickets\Services\AppTransferExport
    {
        $sections = [];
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
            $doc = $app->store->readTenant($tenantId, $fileName, ['version' => 1, 'items' => []]);
            $rows = [];
            foreach ((is_array($doc['items'] ?? null) ? $doc['items'] : []) as $item) {
                if (is_array($item) && ($item['tenantId'] ?? $tenantId) === $tenantId) {
                    $rows[] = $item;
                }
            }
            $sections[$sectionName] = $rows;
        }
        return new \TinyTickets\Services\AppTransferExport($sections, []);
    }


    public function planTransferImport(App $app, \TinyTickets\Services\AppTransferContext $ctx, array $sections): void
    {
        $includeTransactions = $ctx->includeTransactions;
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
                    $sailIdMaps[$sectionName][$raw['id']] = \TinyTickets\Support\Ids::new($meta['prefix']);
                }
            }
        }
        $ctx->collectionMaps['sail'] = $sailIdMaps;
        $ctx->attachmentEntityMaps = array_merge($ctx->attachmentEntityMaps, [
            'sale_sail_mail_message' => $sailIdMaps['saleSailMailMessages'] ?? [],
            'sale_sail_offer' => $sailIdMaps['saleSailOffers'] ?? [],
        ]);
    }

    public function importTransferBlueprint(App $app, \TinyTickets\Services\AppTransferContext $ctx, array $sections): void
    {
        $counts = &$ctx->counts;
        $realTarget = $ctx->realTenant();
        $dry = $ctx->dryRun;
        if (is_array($sections['saleSailMailSettings'] ?? null) && $sections['saleSailMailSettings'] !== []) {
            $settingsRow = $sections['saleSailMailSettings'];
            $settingsRow['tenantId'] = $realTarget;
            $settingsRow['defaultAccountId'] = '';
            $settingsRow['sharingMode'] = in_array($settingsRow['sharingMode'] ?? null, ['owner_only', 'team_shared', 'tenant_view_all'], true)
                ? $settingsRow['sharingMode']
                : 'owner_only';
            $settingsRow['updatedAt'] = \TinyTickets\Support\Dates::now();
            $counts['saleSailMailSettings'] = 1;
            if (!$dry && $realTarget !== '') {
                $app->store->mutateTenant($realTarget, 'sale_sail_mail_settings.json', static function (array &$doc) use ($settingsRow): void {
                    $doc = $settingsRow;
                }, ['version' => 1, 'tenantId' => $realTarget]);
            }
        }
    }

    public function importTransferTransactions(App $app, \TinyTickets\Services\AppTransferContext $ctx, array $sections): void
    {
        $maps = &$ctx->maps;
        $counts = &$ctx->counts;
        $realTarget = $ctx->realTenant();
        $dry = $ctx->dryRun;
        $userMap = &$maps['user'];
        $groupMap = &$maps['group'];
        $orgMap = &$maps['org'];
        $contactMap = &$maps['contact'];
        $contractMap = &$maps['contract'];
        $includeTransactions = $ctx->includeTransactions;

        if (!$includeTransactions) {
            foreach (['saleSailCampaigns', 'saleSailCompanies', 'saleSailContacts', 'saleSailLeads', 'saleSailOpportunities', 'saleSailOffers', 'saleSailActivities', 'saleSailMailThreads', 'saleSailMailMessages'] as $sectionName) {
                if (array_key_exists($sectionName, $sections)) {
                    $counts[$sectionName] = 0;
                }
            }
            return;
        }
        $sailSections = [
            'saleSailCampaigns' => ['file' => 'sale_sail_campaigns.json', 'prefix' => 'ssm'],
            'saleSailCompanies' => ['file' => 'sale_sail_companies.json', 'prefix' => 'ssc'],
            'saleSailContacts' => ['file' => 'sale_sail_contacts.json', 'prefix' => 'ssp'],
            'saleSailLeads' => ['file' => 'sale_sail_leads.json', 'prefix' => 'ssl'],
            'saleSailOpportunities' => ['file' => 'sale_sail_opportunities.json', 'prefix' => 'sso'],
            'saleSailOffers' => ['file' => 'sale_sail_offers.json', 'prefix' => 'ssf'],
            'saleSailActivities' => ['file' => 'sale_sail_activities.json', 'prefix' => 'ssa'],
            'saleSailMailThreads' => ['file' => 'sale_sail_mail_threads.json', 'prefix' => 'sst'],
            'saleSailMailMessages' => ['file' => 'sale_sail_mail_messages.json', 'prefix' => 'sse'],
        ];
        $sailIdMaps = $ctx->collectionMaps['sail'] ?? [];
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
                if (array_key_exists('teamId', $raw)) {
                    $raw['teamId'] = is_string($raw['teamId']) && $raw['teamId'] !== ''
                        ? ($this->mapId($raw['teamId'], $groupMap) ?? null)
                        : null;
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
                $app->store->mutateTenant($realTarget, $meta['file'], static function (array &$doc) use ($rows): void {
                    $existing = is_array($doc['items'] ?? null) ? $doc['items'] : [];
                    foreach ($rows as $row) {
                        $existing[] = $row;
                    }
                    $doc['version'] = 1;
                    $doc['items'] = array_values($existing);
                }, ['version' => 1, 'items' => []]);
            }
        }
    }

}
