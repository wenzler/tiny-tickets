<?php

declare(strict_types=1);

namespace TinyTickets;

use TinyTickets\Auth\AuthManager;
use TinyTickets\Auth\BasicAuthProvider;
use TinyTickets\Auth\CredentialVerifier;
use TinyTickets\Auth\LdapUserDirectoryProvider;
use TinyTickets\Auth\LocalUserDirectoryProvider;
use TinyTickets\Auth\UserDirectoryManager;
use TinyTickets\Core\HttpException;
use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Core\Router;
use TinyTickets\Core\Session;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\StorageCapabilitiesDTO;
use TinyTickets\Forms\FormRegistry;
use TinyTickets\Modules\AdminModule;
use TinyTickets\Modules\AssetModule;
use TinyTickets\Modules\AttachmentModule;
use TinyTickets\Modules\CategoryModule;
use TinyTickets\Modules\ChangeModule;
use TinyTickets\Modules\ReleaseModule;
use TinyTickets\Modules\ControlModule;
use TinyTickets\Modules\ScimModule;
use TinyTickets\Modules\CoreModule;
use TinyTickets\Modules\IncidentModule;
use TinyTickets\Modules\KnowledgeModule;
use TinyTickets\Modules\ImprovementModule;
use TinyTickets\Modules\CustomerModule;
use TinyTickets\Modules\ViewModule;
use TinyTickets\Modules\SecurityModule;
use TinyTickets\Modules\ModuleRegistry;
use TinyTickets\Modules\ProblemModule;
use TinyTickets\Modules\WorkflowModule;
use TinyTickets\Modules\UserNotificationModule;
use TinyTickets\Modules\RoutingRuleModule;
use TinyTickets\Modules\DataAdminModule;
use TinyTickets\Contracts\DataAdminContributorInterface;
use TinyTickets\Contracts\AuthorizationPolicyContributorInterface;
use TinyTickets\Data\Json\JsonAccessGrantRepository;
use TinyTickets\Services\AccessGrantService;
use TinyTickets\Services\AuthorizationPolicyRegistry;
use TinyTickets\Services\AuthorizationService;
use TinyTickets\Services\DataAdminRegistry;
use TinyTickets\Services\DataAuditService;
use TinyTickets\Services\DataLifecycleService;
use TinyTickets\Services\DataLifecycleJobHandler;
use TinyTickets\Services\ArchiveHoldService;
use TinyTickets\Services\GovernanceComplianceService;
use TinyTickets\Services\GovernanceAssessmentJobHandler;
use TinyTickets\Services\GovernanceLedgerService;
use TinyTickets\Governance\GovernanceAuditSourceRegistry;
use TinyTickets\Governance\GovernanceEvidenceProviderRegistry;
use TinyTickets\Governance\Audit\LifecycleAuditSource;
use TinyTickets\Governance\Audit\ComplianceAuditSource;
use TinyTickets\Governance\Audit\PrivacyAuditSource;
use TinyTickets\Governance\Audit\DataManagementAuditSource;
use TinyTickets\Governance\Audit\AppGrantAuditSource;
use TinyTickets\Governance\Audit\AppCredentialAuditSource;
use TinyTickets\Governance\Audit\DrawerConnectorAuditSource;
use TinyTickets\Governance\Evidence\ComplianceEvidenceProvider;
use TinyTickets\Governance\Evidence\DrawerManifestEvidenceProvider;
use TinyTickets\Governance\Evidence\PrivacyExportEvidenceProvider;
use TinyTickets\Governance\Evidence\ArchiveEvidenceProvider;
use TinyTickets\Services\LocalColdArchiveProvider;
use TinyTickets\Services\DrawerArchiveService;
use TinyTickets\Services\DataChangeService;
use TinyTickets\Services\ReportingQueryService;
use TinyTickets\Services\ReportingReadModelService;
use TinyTickets\Modules\NotificationSettingsModule;
use TinyTickets\Modules\SaleSailModule;
use TinyTickets\Modules\SupportQueueModule;
use TinyTickets\Modules\PlatformModule;
use TinyTickets\Modules\I18nModule;
use TinyTickets\Modules\ServiceRequestModule;
use TinyTickets\Modules\ServiceCatalogModule;
use TinyTickets\Modules\SlaModule;
use TinyTickets\Data\Json\JsonAssetRepository;
use TinyTickets\Data\Json\JsonSaleSailRepository;
use TinyTickets\Data\Json\JsonAttachmentRepository;
use TinyTickets\Data\Json\JsonCategoryRepository;
use TinyTickets\Data\Json\JsonDataListRepository;
use TinyTickets\Data\Json\JsonChangeRepository;
use TinyTickets\Data\Json\JsonReleaseRepository;
use TinyTickets\Data\Json\JsonChangeTemplateRepository;
use TinyTickets\Data\Json\JsonViewRepository;
use TinyTickets\Data\Json\JsonVulnerabilityRepository;
use TinyTickets\Data\Json\JsonCustomerOrganisationRepository;
use TinyTickets\Data\Json\JsonCustomerContactRepository;
use TinyTickets\Data\Json\JsonCustomerSiteRepository;
use TinyTickets\Data\Json\JsonContractRepository;
use TinyTickets\Data\Json\JsonChangeCalendarWindowRepository;
use TinyTickets\Data\Json\JsonFeedbackRepository;
use TinyTickets\Data\Json\JsonPirRepository;
use TinyTickets\Data\Json\JsonImprovementActionRepository;
use TinyTickets\Data\Json\JsonFileStore;
use TinyTickets\Data\Tenant\TenantStorageRouter;
use TinyTickets\Services\TenantBackupService;
use TinyTickets\Services\TenantStorageService;
use TinyTickets\Services\TenantResolver;
use TinyTickets\Services\AppContextService;
use TinyTickets\Services\AppEventService;
use TinyTickets\Services\AppProviderRegistry;
use TinyTickets\Contracts\PlatformControlClientInterface;
use TinyTickets\Contracts\ArchiveStorageProviderInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Data\Json\JsonGroupRepository;
use TinyTickets\Data\Json\JsonJobRepository;
use TinyTickets\Data\Json\JsonKnowledgeRepository;
use TinyTickets\Data\Json\JsonKnowledgeFeedbackRepository;
use TinyTickets\Data\Json\JsonKnowledgeVersionRepository;
use TinyTickets\Data\Json\JsonMailQueueRepository;
use TinyTickets\Data\Json\JsonOutboxRepository;
use TinyTickets\Data\Json\JsonProblemRepository;
use TinyTickets\Data\Json\JsonRoutingRuleRepository;
use TinyTickets\Data\Json\JsonServiceRequestRepository;
use TinyTickets\Data\Json\JsonServiceCatalogRepository;
use TinyTickets\Contracts\ServiceCatalogRepositoryInterface;
use TinyTickets\Data\Json\JsonSlaLevelRepository;
use TinyTickets\Data\Json\JsonSlaCalendarRepository;
use TinyTickets\Data\Json\JsonSlaPolicyRepository;
use TinyTickets\Data\Json\JsonSlaAlertRepository;
use TinyTickets\Data\Json\JsonSequenceRepository;
use TinyTickets\Data\Json\JsonTenantRepository;
use TinyTickets\Data\Json\JsonTenantDirectoryRepository;
use TinyTickets\Data\Json\JsonTicketRepository;
use TinyTickets\Data\Json\JsonTaskRepository;
use TinyTickets\Data\Json\JsonApprovalRepository;
use TinyTickets\Data\Json\JsonUserNotificationRepository;
use TinyTickets\Data\Json\JsonMajorIncidentUpdateRepository;
use TinyTickets\Data\Json\JsonUserRepository;
use TinyTickets\Routing\RoutingEngine;
use TinyTickets\Transformers\AssetInputTransformer;
use TinyTickets\Transformers\AssetTransformer;
use TinyTickets\Transformers\ChangeInputTransformer;
use TinyTickets\Transformers\ChangeTransformer;
use TinyTickets\Transformers\GroupTransformer;
use TinyTickets\Transformers\TicketInputTransformer;
use TinyTickets\Transformers\TicketTransformer;
use TinyTickets\Services\ArchiveService;
use TinyTickets\Services\AssetService;
use TinyTickets\Services\AttachmentService;
use TinyTickets\Services\AuthService;
use TinyTickets\Services\AuthSecurityService;
use TinyTickets\Services\OidcService;
use TinyTickets\Services\TenantQuotaService;
use TinyTickets\Services\ScimService;
use TinyTickets\Services\FieldAccessService;
use TinyTickets\Services\AttachmentScannerService;
use TinyTickets\Services\AttachmentAuditService;
use TinyTickets\Services\AttachmentMaintenanceService;
use TinyTickets\Services\RetentionService;
use TinyTickets\Services\CategoryService;
use TinyTickets\Services\DataListService;
use TinyTickets\Services\ChangeService;
use TinyTickets\Services\ReleaseService;
use TinyTickets\Services\ChangeTemplateService;
use TinyTickets\Services\ChangeCalendarWindowService;
use TinyTickets\Services\FeedbackService;
use TinyTickets\Services\PirService;
use TinyTickets\Services\ImprovementActionService;
use TinyTickets\Services\CustomerService;
use TinyTickets\Services\ViewService;
use TinyTickets\Services\WebhookService;
use TinyTickets\Services\ReportSubscriptionService;
use TinyTickets\Services\ReportDeliveryJobHandler;
use TinyTickets\Services\WebhookDeliveryJobHandler;
use TinyTickets\Services\VulnerabilityService;
use TinyTickets\Services\DirectoryProvisioningService;
use TinyTickets\Services\DemoSeeder;
use TinyTickets\Services\DirectoryService;
use TinyTickets\Services\MailAgentService;
use TinyTickets\Services\MailAgentSetupService;
use TinyTickets\Services\MailQueueService;
use TinyTickets\Services\GroupService;
use TinyTickets\Services\ArchiveRecordsJobHandler;
use TinyTickets\Services\JobHandlerRegistry;
use TinyTickets\Services\JobService;
use TinyTickets\Services\KnowledgeService;
use TinyTickets\Services\LocalKnowledgeSearchProvider;
use TinyTickets\Services\LoginThrottle;
use TinyTickets\Services\MetaService;
use TinyTickets\Services\NotificationService;
use TinyTickets\Services\PrivacyRequestService;
use TinyTickets\Services\PrivacyService;
use TinyTickets\Privacy\PrivacySubjectProviderRegistry;
use TinyTickets\Privacy\CorePrivacyProvider;
use TinyTickets\Privacy\TinyTicketsPrivacyProvider;
use TinyTickets\Privacy\DocDrawerPrivacyProvider;
use TinyTickets\Privacy\ScopeCrepePrivacyProvider;
use TinyTickets\Privacy\SaleSailPrivacyProvider;
use TinyTickets\Privacy\WorkPlazaPrivacyProvider;
use TinyTickets\Privacy\ArchivePrivacyProvider;
use TinyTickets\Archive\ArchiveObjectProviderRegistry;
use TinyTickets\Archive\Stage1PackageStore;
use TinyTickets\Archive\TinyTicketsRecordsArchiveProvider;
use TinyTickets\Archive\TinyTicketsCustomerArchiveProvider;
use TinyTickets\Archive\DocDrawerArchiveProvider;
use TinyTickets\Archive\ScopeCrepeArchiveProvider;
use TinyTickets\Archive\SaleSailArchiveProvider;
use TinyTickets\Archive\WorkPlazaArchiveProvider;
use TinyTickets\Services\ProblemService;
use TinyTickets\Services\ReportingService;
use TinyTickets\Services\ServiceProfileService;
use TinyTickets\Modules\ProjectModule;
use TinyTickets\Modules\DrawerModule;
use TinyTickets\Modules\WorkPlazaModule;
use TinyTickets\Data\Json\JsonDrawerRepository;
use TinyTickets\Services\DrawerAccessService;
use TinyTickets\Services\DrawerBuiltinConnectorService;
use TinyTickets\Services\DrawerConnectorService;
use TinyTickets\Services\DrawerService;
use TinyTickets\Support\DrawerStorage;
use TinyTickets\Data\Json\JsonProjectRepository;
use TinyTickets\Data\Json\JsonWorkItemRepository;
use TinyTickets\Data\Json\JsonSprintRepository;
use TinyTickets\Data\Json\JsonProjectHistoryRepository;
use TinyTickets\Data\Json\JsonStandupRepository;
use TinyTickets\Data\Json\JsonStandupSessionRepository;
use TinyTickets\Data\Json\JsonCeremonySessionRepository;
use TinyTickets\Services\CeremonyService;
use TinyTickets\Services\ProjectAccessService;
use TinyTickets\Services\ProjectService;
use TinyTickets\Services\WorkItemService;
use TinyTickets\Services\SprintService;
use TinyTickets\Services\ProjectInsightsService;
use TinyTickets\Services\Prince2Service;
use TinyTickets\Services\StandupService;
use TinyTickets\Services\WorkspacePluginService;
use TinyTickets\Support\ProjectCatalog;

use TinyTickets\Services\ServiceRequestService;
use TinyTickets\Services\ServiceCatalogService;
use TinyTickets\Services\SlaLevelService;
use TinyTickets\Services\SlaCalendarService;
use TinyTickets\Services\SlaPolicyService;
use TinyTickets\Services\SlaAlertService;
use TinyTickets\Services\SlaCheckJobHandler;
use TinyTickets\Services\RoutingRuleService;
use TinyTickets\Services\SetupService;
use TinyTickets\Services\SlaService;
use TinyTickets\Services\TenantService;
use TinyTickets\Services\TenantTransferService;
use TinyTickets\Services\TenantDeletionService;
use TinyTickets\Services\TicketService;
use TinyTickets\Services\MajorIncidentService;
use TinyTickets\Services\WorkPlazaService;
use TinyTickets\Services\WorkPlazaInventoryService;
use TinyTickets\Modules\IntegrationModule;
use TinyTickets\Support\StreamHttpTransport;
use TinyTickets\Contracts\HttpTransportInterface;
use TinyTickets\Services\FulfilmentHookRegistry;
use TinyTickets\Services\TinyTicketsPortalApi;
use TinyTickets\Services\TinyTicketsCustomerApi;
use TinyTickets\Services\LocalSaleSailCustomerApiClient;
use TinyTickets\Services\SaleSailService;
use TinyTickets\Services\SaleSailMailService;
use TinyTickets\Services\LocalWorkPlazaApiClient;
use TinyTickets\Services\AppGrantService;
use TinyTickets\Services\AppCredentialService;
use TinyTickets\Services\AppTokenService;
use TinyTickets\Modules\TinyTicketsPortalModule;
use TinyTickets\Services\TaskService;
use TinyTickets\Services\ApprovalService;
use TinyTickets\Services\UserNotificationService;
use TinyTickets\Services\ApprovalPolicyService;
use TinyTickets\Services\NotificationSettingsService;
use TinyTickets\Services\SupportQueueService;
use TinyTickets\Services\WorkflowParentService;
use TinyTickets\Services\PluginCatalog;
use TinyTickets\Services\PlatformService;
use TinyTickets\Services\UserService;
use TinyTickets\Support\AttachmentStorage;
use TinyTickets\Support\Dates;
use TinyTickets\Support\JsonArchiveStore;
use TinyTickets\Support\Ids;
use TinyTickets\Support\ItsmConfig;

/**
 * Application composition root. Wires JSON repositories, services, DTO
 * transformers and controllers, then routes /api requests. There is no hidden
 * state: every persistence dependency is an interface from Contracts/.
 */
final class App
{
    public readonly ItsmConfig $itsm;
    public readonly Session $session;
    public readonly StorageInterface $store;
    public readonly FormRegistry $forms;
    public readonly ModuleRegistry $modules;
    public readonly bool $readOnly;

    public readonly JsonUserRepository $usersRepo;
    public readonly JsonAssetRepository $assetsRepo;
    public readonly JsonAttachmentRepository $attachmentsRepo;
    public readonly AttachmentStorage $attachmentStorage;
    public readonly JsonArchiveStore $archiveStore;
    public readonly JsonChangeRepository $changesRepo;
    public readonly JsonReleaseRepository $releasesRepo;
    public readonly JsonChangeTemplateRepository $changeTemplatesRepo;
    public readonly JsonChangeCalendarWindowRepository $calendarWindowsRepo;
    public readonly JsonFeedbackRepository $feedbackRepo;
    public readonly JsonPirRepository $pirRepo;
    public readonly JsonImprovementActionRepository $improvementActionsRepo;
    public readonly JsonCustomerOrganisationRepository $customerOrganisationsRepo;
    public readonly JsonCustomerContactRepository $customerContactsRepo;
    public readonly JsonCustomerSiteRepository $customerSitesRepo;
    public readonly JsonContractRepository $contractsRepo;
    public readonly JsonViewRepository $viewsRepo;
    public readonly JsonVulnerabilityRepository $vulnerabilitiesRepo;
    public readonly PlatformControlClientInterface $tenantsRepo;
    public readonly JsonGroupRepository $groupsRepo;
    public readonly JsonRoutingRuleRepository $rulesRepo;
    public readonly JsonTicketRepository $ticketsRepo;
    public readonly JsonTaskRepository $tasksRepo;
    public readonly JsonApprovalRepository $approvalsRepo;
    public readonly JsonUserNotificationRepository $userNotificationsRepo;
    public readonly JsonMajorIncidentUpdateRepository $majorIncidentUpdatesRepo;
    public readonly JsonOutboxRepository $outboxRepo;
    public readonly JsonSequenceRepository $sequenceRepo;
    public readonly JsonMailQueueRepository $mailQueuesRepo;
    public readonly JsonTenantDirectoryRepository $directoriesRepo;
    public readonly JsonCategoryRepository $categoriesRepo;
    public readonly JsonDataListRepository $dataListsRepo;
    public readonly JsonSlaLevelRepository $slaLevelsRepo;
    public readonly JsonSlaCalendarRepository $slaCalendarsRepo;
    public readonly JsonSlaPolicyRepository $slaPoliciesRepo;
    public readonly JsonSlaAlertRepository $slaAlertsRepo;
    public readonly JsonProblemRepository $problemsRepo;
    public readonly JsonServiceRequestRepository $serviceRequestsRepo;
    public readonly JsonKnowledgeRepository $knowledgeRepo;
    public readonly JsonKnowledgeFeedbackRepository $knowledgeFeedbackRepo;
    public readonly JsonKnowledgeVersionRepository $knowledgeVersionRepo;

    public readonly SlaService $sla;
    public readonly CredentialVerifier $credentialVerifier;
    public readonly UserDirectoryManager $userDirectories;
    public readonly AuthManager $authManager;
    public readonly AssetService $assetService;
    public readonly AttachmentService $attachmentService;
    public readonly ChangeService $changeService;
    public readonly ReleaseService $releaseService;
    public readonly ChangeTemplateService $changeTemplateService;
    public readonly ChangeCalendarWindowService $calendarWindowService;
    public readonly FeedbackService $feedbackService;
    public readonly PirService $pirService;
    public readonly ImprovementActionService $improvementActionService;
    public readonly CustomerService $customerService;
    public readonly DirectoryProvisioningService $directoryProvisioning;
    public readonly ViewService $viewService;
    public readonly VulnerabilityService $vulnerabilityService;
    public readonly PrivacyService $privacy;
    public readonly PrivacyRequestService $privacyRequests;
    public readonly PrivacySubjectProviderRegistry $privacyProviders;
    public readonly NotificationService $notifications;
    public readonly RoutingEngine $routingEngine;
    public readonly SetupService $setup;
    public readonly AuthService $auth;
    public readonly TenantService $tenantService;
    public readonly TenantTransferService $tenantTransferService;
    public readonly GroupService $groupService;
    public readonly UserService $userService;
    public readonly RoutingRuleService $routingRuleService;
    public readonly TicketService $ticketService;
    public readonly MajorIncidentService $majorIncidentService;
    public readonly WorkPlazaService $workPlazaService;
    public readonly WorkPlazaInventoryService $workPlazaInventory;
    public readonly FulfilmentHookRegistry $fulfilmentHooks;
    public readonly WorkflowParentService $workflowParents;
    public readonly TaskService $taskService;
    public readonly ApprovalService $approvalService;
    public readonly UserNotificationService $userNotificationService;
    public readonly UserNotificationService $userNotifications;
    public readonly ApprovalPolicyService $approvalPolicyService;
    public readonly NotificationSettingsService $notificationSettingsService;
    public readonly SupportQueueService $supportQueueService;
    public readonly MetaService $metaService;
    public readonly DirectoryService $directoryService;
    public readonly MailQueueService $mailQueueService;
    public readonly MailAgentService $mailAgentService;
    public readonly MailAgentSetupService $mailAgentSetupService;
    public readonly CategoryService $categoryService;
    public readonly DataAdminRegistry $dataAdminRegistry;
    public readonly AccessGrantService $accessGrants;
    public readonly AuthorizationPolicyRegistry $authorizationPolicies;
    public readonly AuthorizationService $authorization;
    public readonly DataListService $dataListService;
    public readonly SlaLevelService $slaLevelService;
    public readonly SlaCalendarService $slaCalendarService;
    public readonly SlaPolicyService $slaPolicyService;
    public readonly SlaAlertService $slaAlertService;
    public readonly ProblemService $problemService;
    public readonly ServiceRequestService $serviceRequestService;
    public readonly ServiceCatalogService $serviceCatalogService;
    public readonly ServiceCatalogRepositoryInterface $serviceCatalogRepo;
    public readonly KnowledgeService $knowledgeService;
    public readonly ServiceProfileService $serviceProfileService;
    public readonly ReportingService $reportingService;
    public readonly ReportingReadModelService $reportingReadModelService;
    public readonly DataChangeService $dataChangeService;
    public readonly DataAuditService $dataAuditService;
    public readonly TenantDeletionService $tenantDeletionService;
    public readonly \TinyTickets\Contracts\JobRepositoryInterface $jobRepository;
    public readonly JobHandlerRegistry $jobHandlers;
    public readonly JobService $jobService;
    public readonly WebhookService $webhooks;
    public readonly AuthSecurityService $authSecurity;
    public readonly OidcService $oidc;
    public readonly FieldAccessService $fieldAccess;
    public readonly TenantQuotaService $tenantQuotas;
    public readonly AttachmentAuditService $attachmentAudit;
    public readonly AttachmentScannerService $attachmentScanner;
    public readonly AttachmentMaintenanceService $attachmentMaintenance;
    public readonly RetentionService $retentionService;
    public readonly ScimService $scimService;
    public readonly ReportSubscriptionService $reportSubscriptions;
    public readonly DemoSeeder $demoSeeder;
    public readonly ArchiveService $archiveService;
    public readonly StorageCapabilitiesDTO $storageCapabilities;
    public readonly TenantStorageRouter $platformStore;
    public readonly TenantStorageService $tenantStorageService;
    public readonly TenantBackupService $tenantBackupService;
    public readonly TenantResolver $tenantResolver;
    public readonly PlatformControlClientInterface $platformControl;
    public readonly AppContextService $appContexts;
    public readonly AppEventService $appEvents;
    public readonly AppProviderRegistry $appProviders;
    public readonly JsonDrawerRepository $drawersRepo;
    public readonly DrawerStorage $drawerStorage;
    public readonly DrawerAccessService $drawerAccess;
    public readonly DrawerConnectorService $drawerConnectors;
    public readonly DrawerArchiveService $drawerArchiveService;
    public readonly DrawerService $drawerService;
    public readonly DataLifecycleService $dataLifecycleService;
    public readonly ArchiveObjectProviderRegistry $archiveObjectProviders;
    public readonly ArchiveHoldService $archiveHoldService;
    public readonly ArchiveStorageProviderInterface $coldArchiveProvider;
    public readonly GovernanceComplianceService $governanceComplianceService;
    public readonly GovernanceLedgerService $governanceLedgerService;
    public readonly GovernanceAuditSourceRegistry $governanceAuditSources;
    public readonly GovernanceEvidenceProviderRegistry $governanceEvidenceProviders;
    public readonly JsonProjectRepository $projectsRepo;
    public readonly JsonWorkItemRepository $workItemsRepo;
    public readonly JsonSprintRepository $sprintsRepo;
    public readonly JsonProjectHistoryRepository $projectHistoryRepo;
    public readonly JsonStandupRepository $standupsRepo;
    public readonly JsonStandupSessionRepository $standupSessionsRepo;
    public readonly JsonCeremonySessionRepository $ceremonySessionsRepo;
    public readonly ProjectAccessService $projectAccess;
    public readonly CeremonyService $ceremonyService;
    public readonly ProjectService $projectService;
    public readonly ProjectInsightsService $projectInsights;
    public readonly Prince2Service $prince2Service;
    public readonly WorkItemService $workItemService;
    public readonly SprintService $sprintService;
    public readonly StandupService $standupService;
    public readonly WorkspacePluginService $workspacePlugins;
    public readonly AppGrantService $appGrants;
    public readonly AppCredentialService $appCredentials;
    public readonly AppTokenService $appTokens;
    public readonly TinyTicketsPortalApi $tinyTicketsPortalApi;
    public readonly JsonSaleSailRepository $saleSailRepo;
    public readonly TinyTicketsCustomerApi $tinyTicketsCustomerApi;
    public readonly SaleSailMailService $saleSailMailService;
    public readonly SaleSailService $saleSailService;
    public readonly PluginCatalog $pluginCatalog;
    public readonly PlatformService $platformService;


    public readonly string $baseUrl;
    public readonly string $basePath;
    private Router $router;
    private array $config;

    public function __construct(array $config)
    {
        $this->config = $config;
        $configDir = (string) $config['config_dir'];
        $dataDir = (string) $config['data_dir'];
        $this->basePath = self::normalizeBasePath((string) ($config['base_path'] ?? ''));
        $this->readOnly = (bool) ($config['read_only'] ?? false);
        $this->itsm = ItsmConfig::fromDirectory($configDir . '/itsm');
        $this->authorizationPolicies = new AuthorizationPolicyRegistry($this->itsm);
        $this->authorization = new AuthorizationService($this->authorizationPolicies);
        $this->fieldAccess = new FieldAccessService($this->itsm, $this->authorization);
        $this->forms = FormRegistry::fromDirectory($configDir . '/forms');
        $this->session = new Session($config['session'] ?? []);
        // Local JSON control plane: tenants, identities, throttles and control jobs.
        // Tenant business data is routed to each tenant's isolated storage volume.
        $controlStore = new JsonFileStore($dataDir, $this->readOnly);
        $this->store = new TenantStorageRouter($dataDir, $controlStore, $config, $this->readOnly);
        $this->platformStore = $this->store;
        $this->storageCapabilities = $this->store->capabilities();
        $this->workPlazaInventory = new WorkPlazaInventoryService($this->store, $this->authorization);
        $this->fulfilmentHooks = new FulfilmentHookRegistry();
        $this->fulfilmentHooks->register(WorkPlazaInventoryService::HOOK_KEY, function (\TinyTickets\Dto\ServiceRequestDTO $request, \TinyTickets\Dto\ServiceCatalogItemDTO $item): void {
            $this->workPlazaInventory->onRequestFulfilled($request, $item);
        });

        // --- Data layer (replace these implementations for another backend) ---
        $this->usersRepo = new JsonUserRepository($this->store);
        $this->assetsRepo = new JsonAssetRepository($this->store);
        $this->attachmentsRepo = new JsonAttachmentRepository($this->store);
        $this->tenantQuotas = new TenantQuotaService($this->store, $this->itsm, $this->usersRepo, $this->attachmentsRepo, $this->authorization);
        $this->attachmentStorage = new AttachmentStorage($this->store->directory(), $this->store);
        $this->attachmentAudit = new AttachmentAuditService($this->store, $this->authorization);
        $this->attachmentScanner = new AttachmentScannerService($this->itsm, is_array($config['attachment_scanner'] ?? null) ? $config['attachment_scanner'] : null);
        $this->attachmentMaintenance = new AttachmentMaintenanceService($this->attachmentsRepo, $this->attachmentStorage, $this->attachmentAudit);
        $this->archiveStore = new JsonArchiveStore($this->store);
        $this->tenantsRepo = new JsonTenantRepository($this->store);
        $this->tenantResolver = new TenantResolver($this->tenantsRepo);
        $this->platformControl = $this->tenantsRepo;
        $this->groupsRepo = new JsonGroupRepository($this->store);
        $this->rulesRepo = new JsonRoutingRuleRepository($this->store);
        $this->ticketsRepo = new JsonTicketRepository($this->store, $this->itsm, $this->archiveStore);
        $this->tasksRepo = new JsonTaskRepository($this->store);
        $this->approvalsRepo = new JsonApprovalRepository($this->store);
        $this->userNotificationsRepo = new JsonUserNotificationRepository($this->store);
        $this->userNotificationService = new UserNotificationService($this->userNotificationsRepo, $this->usersRepo, $this->readOnly);
        $this->userNotifications = $this->userNotificationService;
        $this->majorIncidentUpdatesRepo = new JsonMajorIncidentUpdateRepository($this->store);
        $this->changesRepo = new JsonChangeRepository($this->store, $this->archiveStore);
        $this->releasesRepo = new JsonReleaseRepository($this->store);
        $this->changeTemplatesRepo = new JsonChangeTemplateRepository($this->store);
        $this->calendarWindowsRepo = new JsonChangeCalendarWindowRepository($this->store);
        $this->feedbackRepo = new JsonFeedbackRepository($this->store);
        $this->pirRepo = new JsonPirRepository($this->store);
        $this->improvementActionsRepo = new JsonImprovementActionRepository($this->store);
        $this->customerOrganisationsRepo = new JsonCustomerOrganisationRepository($this->store);
        $this->saleSailRepo = new JsonSaleSailRepository($this->store);
        $this->customerContactsRepo = new JsonCustomerContactRepository($this->store);
        $this->customerSitesRepo = new JsonCustomerSiteRepository($this->store);
        $this->contractsRepo = new JsonContractRepository($this->store);
        $this->viewsRepo = new JsonViewRepository($this->store);
        $this->vulnerabilitiesRepo = new JsonVulnerabilityRepository($this->store);
        $this->drawersRepo = new JsonDrawerRepository($this->store);
        $this->drawerStorage = new DrawerStorage($this->store);
        $this->projectsRepo = new JsonProjectRepository($this->store);
        $this->workItemsRepo = new JsonWorkItemRepository($this->store);
        $this->sprintsRepo = new JsonSprintRepository($this->store);
        $this->projectHistoryRepo = new JsonProjectHistoryRepository($this->store);
        $this->standupsRepo = new JsonStandupRepository($this->store);
        $this->standupSessionsRepo = new JsonStandupSessionRepository($this->store);
        $this->ceremonySessionsRepo = new JsonCeremonySessionRepository($this->store);
        $this->projectAccess = new ProjectAccessService($this->projectsRepo, $this->store, $this->usersRepo, $this->groupsRepo, $this->authorization, $this->readOnly);
        $this->pluginCatalog = new PluginCatalog($configDir . '/plugins.json');
        $this->appEvents = new AppEventService($this->store);
        $this->workspacePlugins = new WorkspacePluginService($this->store, $this->projectsRepo, $this->drawersRepo, $this->pluginCatalog->byId(), $this->authorization);
        $this->dataAdminRegistry = new DataAdminRegistry($this->workspacePlugins, $this->authorization);
        $this->appGrants = new AppGrantService($this->store, $this->pluginCatalog, $this->usersRepo, $this->readOnly, $this->authorization);
        $this->appCredentials = new AppCredentialService($this->store, $this->pluginCatalog, $this->usersRepo, $this->appGrants, $this->readOnly, $this->authorization);
        $appTokenTtl = (int) ($config['app_token_ttl'] ?? 300);
        if ($appTokenTtl < 1 || $appTokenTtl > 3600) {
            $appTokenTtl = 300;
        }
        $this->appTokens = new AppTokenService($this->usersRepo, $this->pluginCatalog, $this->appGrants, $this->workspacePlugins, $appTokenTtl, $this->appCredentials, $this->authorization);
        $this->outboxRepo = new JsonOutboxRepository($this->store);
        $this->mailQueuesRepo = new JsonMailQueueRepository($this->store);
        $this->notificationSettingsService = new NotificationSettingsService($this->store, $this->mailQueuesRepo, $this->groupsRepo, $this->authorization);
        $this->directoriesRepo = new JsonTenantDirectoryRepository($this->store);
        $this->platformService = new PlatformService($this->pluginCatalog, $this->workspacePlugins, $this->store, $this->directoriesRepo, $this->appGrants, $this->appCredentials, $this->usersRepo, $this->authorization);
        $this->categoriesRepo = new JsonCategoryRepository($this->store);
        $this->dataListsRepo = new JsonDataListRepository($this->store);
        $this->slaLevelsRepo = new JsonSlaLevelRepository($this->store);
        $this->slaCalendarsRepo = new JsonSlaCalendarRepository($this->store);
        $this->slaPoliciesRepo = new JsonSlaPolicyRepository($this->store);
        $this->slaAlertsRepo = new JsonSlaAlertRepository($this->store);
        $this->problemsRepo = new JsonProblemRepository($this->store, $this->archiveStore);
        $this->serviceRequestsRepo = new JsonServiceRequestRepository($this->store, $this->archiveStore);
        $this->knowledgeRepo = new JsonKnowledgeRepository($this->store);
        $this->knowledgeFeedbackRepo = new JsonKnowledgeFeedbackRepository($this->store);
        $this->knowledgeVersionRepo = new JsonKnowledgeVersionRepository($this->store);
        $appConfig = $this->itsm->get('app', []);
        $this->sequenceRepo = new JsonSequenceRepository(
            $this->store,
            (string) ($appConfig['ticketPrefix'] ?? 'INC-'),
            (string) ($appConfig['assetPrefix'] ?? 'CI-'),
            (string) ($appConfig['changePrefix'] ?? 'CHG-'),
            (string) ($appConfig['problemPrefix'] ?? 'PRB-'),
            (string) ($appConfig['serviceRequestPrefix'] ?? 'SR-'),
            (string) ($appConfig['knowledgePrefix'] ?? 'KB-'),
            (string) ($appConfig['releasePrefix'] ?? 'REL-')
        );

        // --- Domain services -------------------------------------------------
        $this->privacy = new PrivacyService($this->usersRepo, $this->ticketsRepo, $this->store);

        $baseUrl = (string) ($config['app_url'] ?? '');
        if ($baseUrl === '') {
            $baseUrl = self::detectBaseUrl($this->basePath);
        }
        $this->baseUrl = $baseUrl;

        $this->notifications = new NotificationService(
            $this->outboxRepo,
            $this->privacy,
            $this->ticketsRepo,
            $this->mailQueuesRepo,
            $this->itsm,
            $this->baseUrl,
            $this->notificationSettingsService
        );
        $this->authSecurity = new AuthSecurityService(
            $this->store,
            $this->tenantsRepo,
            $this->usersRepo,
            $this->notifications,
            $this->authorization,
            $this->session,
            $this->baseUrl,
            $this->readOnly
        );
        $oidcTransport = isset($config['oidc_transport']) && $config['oidc_transport'] instanceof HttpTransportInterface
            ? $config['oidc_transport']
            : new StreamHttpTransport(10, 262144);
        $this->oidc = new OidcService(
            $this->authSecurity,
            $this->usersRepo,
            $this->tenantsRepo,
            $oidcTransport,
            $this->baseUrl
        );
        $this->scimService = new ScimService(
            $this->usersRepo,
            $this->groupsRepo,
            $this->itsm,
            $this->authSecurity,
            $this->tenantQuotas
        );
        $this->archiveService = new ArchiveService($this->store);
        $this->drawerArchiveService = new DrawerArchiveService($this->store, $this->drawersRepo, $this->drawerStorage);
        $coldArchiveDir = trim((string) ($config['cold_archive_dir'] ?? ''));
        if ($coldArchiveDir === '') {
            $coldArchiveDir = dirname($dataDir) . '/' . basename($dataDir) . '-cold-archive';
        }
        $this->coldArchiveProvider = new LocalColdArchiveProvider($coldArchiveDir, fn (string $tenantId): ?string => $this->store->tenantColdArchiveDirectory($tenantId));
        $this->archiveHoldService = new ArchiveHoldService($this->store);
        $this->retentionService = new RetentionService(
            $this->store,
            $this->archiveHoldService,
            $this->attachmentsRepo,
            $this->attachmentStorage,
            $this->attachmentAudit,
            $this->itsm
        );
        $this->archiveObjectProviders = new ArchiveObjectProviderRegistry();
        $packageStore = new Stage1PackageStore($this->store);
        $this->archiveObjectProviders->register(new TinyTicketsRecordsArchiveProvider($this->store, $this->archiveService));
        $this->archiveObjectProviders->register(new TinyTicketsCustomerArchiveProvider(
            $this->customerOrganisationsRepo,
            $this->customerContactsRepo,
            $this->customerSitesRepo,
            $this->contractsRepo,
            $packageStore
        ));
        $this->archiveObjectProviders->register(new DocDrawerArchiveProvider($this->drawerArchiveService, $this->store));
        $this->archiveObjectProviders->register(new ScopeCrepeArchiveProvider(
            $this->projectsRepo,
            $this->workItemsRepo,
            $this->sprintsRepo,
            $this->standupsRepo,
            $this->standupSessionsRepo,
            $this->ceremonySessionsRepo,
            $this->projectHistoryRepo,
            $this->store
        ));
        $this->archiveObjectProviders->register(new SaleSailArchiveProvider($this->saleSailRepo, $this->store));
        $this->archiveObjectProviders->register(new WorkPlazaArchiveProvider($this->workPlazaInventory, $this->store));
        $this->dataLifecycleService = new DataLifecycleService(
            $this->store,
            $this->coldArchiveProvider,
            $this->archiveHoldService,
            $this->archiveObjectProviders,
            $this->itsm,
            $this->authorization,
            $this->appEvents
        );
        $this->privacyProviders = new PrivacySubjectProviderRegistry();
        $this->privacyProviders->register(new TinyTicketsPrivacyProvider(
            $this->ticketsRepo,
            $this->serviceRequestsRepo,
            $this->outboxRepo,
            $this->feedbackRepo,
            $this->customerContactsRepo,
            $this->attachmentsRepo,
            $this->attachmentStorage
        ));
        $this->privacyProviders->register(new DocDrawerPrivacyProvider($this->drawersRepo, $this->drawerStorage, $this->store));
        $this->privacyProviders->register(new ScopeCrepePrivacyProvider(
            $this->projectsRepo,
            $this->workItemsRepo,
            $this->sprintsRepo,
            $this->standupsRepo,
            $this->ceremonySessionsRepo,
            $this->projectHistoryRepo
        ));
        $this->privacyProviders->register(new SaleSailPrivacyProvider($this->saleSailRepo));
        $this->privacyProviders->register(new WorkPlazaPrivacyProvider($this->workPlazaInventory));
        $this->privacyProviders->register(new ArchivePrivacyProvider($this->dataLifecycleService));
        $this->privacyProviders->register(new CorePrivacyProvider($this->usersRepo));
        $this->privacyRequests = new PrivacyRequestService(
            $this->store,
            $this->privacy,
            $this->usersRepo,
            $this->itsm,
            $this->tenantsRepo,
            $this->notifications,
            $this->baseUrl,
            $this->privacyProviders,
            $this->authorization,
            $this->appEvents
        );
        $this->routingEngine = new RoutingEngine(
            $this->rulesRepo,
            $this->groupsRepo,
            $this->usersRepo,
            $this->ticketsRepo,
            $this->itsm
        );

        $throttle = new LoginThrottle($this->store, 5, 900, $this->readOnly);
        $this->dataListService = new DataListService($this->dataListsRepo, $this->dataAdminRegistry);
        $this->customerService = new CustomerService(
            $this->customerOrganisationsRepo,
            $this->customerContactsRepo,
            $this->customerSitesRepo,
            $this->contractsRepo,
            $this->usersRepo,
            $this->assetsRepo,
            $this->itsm,
            $this->dataListService,
            $this->authorization,
            $this->fieldAccess
        );
        $this->slaCalendarService = new SlaCalendarService($this->slaCalendarsRepo, $this->assetsRepo, $this->groupsRepo, $this->contractsRepo);
        $this->slaPolicyService = new SlaPolicyService($this->slaPoliciesRepo, $this->itsm);
        $this->directoryService = new DirectoryService($this->directoriesRepo, $this->usersRepo, $this->itsm, $this->authorization);
        $this->userDirectories = new UserDirectoryManager(
            new LocalUserDirectoryProvider($this->usersRepo, $this->readOnly),
            new LdapUserDirectoryProvider($this->directoriesRepo, $this->directoryService),
            $this->directoriesRepo
        );
        $this->directoryProvisioning = new DirectoryProvisioningService(
            $this->directoryService,
            $this->directoriesRepo,
            $this->usersRepo,
            $this->tenantsRepo,
            $this->customerService,
            $this->itsm,
            $this->readOnly,
            $this->authorization
        );
        $this->credentialVerifier = new CredentialVerifier($this->usersRepo, $this->userDirectories, $this->directoryProvisioning);
        $this->authManager = $this->makeAuthManager($throttle, is_array($config['auth'] ?? null) ? $config['auth'] : []);
        $this->setup = new SetupService($this->usersRepo, $this->tenantsRepo, $this->groupsRepo, $this->itsm, $dataDir, $this->mailQueuesRepo, $this->directoryService);
        $this->auth = new AuthService(
            $this->usersRepo,
            $this->tenantsRepo,
            $this->itsm,
            $this->session,
            $throttle,
            $this->authManager,
            $this->credentialVerifier,
            $this->readOnly,
            $this->appTokens,
            $this->tenantResolver,
            $this->authSecurity
        );
        $this->approvalPolicyService = new ApprovalPolicyService($this->usersRepo, $this->itsm);
        $this->mailQueueService = new MailQueueService($this->mailQueuesRepo, $this->authorization);
        $this->supportQueueService = new SupportQueueService($this->groupsRepo, $this->mailQueuesRepo, $this->usersRepo, $this->notificationSettingsService, $this->itsm);
        $this->mailAgentService = new MailAgentService($this->outboxRepo, $this->mailQueuesRepo, $this->ticketsRepo, $this->notifications, $this->store, $this->authorization);
        $this->mailAgentSetupService = new MailAgentSetupService($this->mailQueuesRepo, $this->usersRepo, $this->itsm, $this->baseUrl, $this->authorization);
        $this->categoryService = new CategoryService($this->categoriesRepo, $this->itsm);
        $this->slaLevelService = new SlaLevelService($this->slaLevelsRepo, $this->itsm, $this->dataListService);
        $this->sla = new SlaService($this->itsm, $this->slaCalendarService, $this->slaPolicyService, $this->slaLevelService, $this->assetsRepo);
        // Tenant-runtime jobs are stored inside each tenant volume; platform jobs stay in the control store.
        $this->jobRepository = new JsonJobRepository($this->store);
        $this->tenantDeletionService = new TenantDeletionService($this->store, $this->attachmentStorage, $this->jobRepository, $this->coldArchiveProvider);
        $this->tenantService = new TenantService($this->tenantsRepo, $this->itsm, $this->mailQueuesRepo, $this->tenantDeletionService, $this->authorization, $this->usersRepo);
        $this->tenantStorageService = new TenantStorageService($this->tenantsRepo, $this->store, $this->usersRepo, $this->authorization);
        $this->appContexts = new AppContextService($this->store, $this->pluginCatalog, $this->workspacePlugins, $this->appGrants);
        $this->appProviders = new AppProviderRegistry();
        $this->assetService = new AssetService(
            $this->assetsRepo,
            $this->sequenceRepo,
            $this->usersRepo,
            $this->groupsRepo,
            $this->ticketsRepo,
            new AssetInputTransformer(),
            $this->itsm,
            $this->dataListService,
            $this->customerService,
            $this->authorization
        );
        $changeTransformer = new ChangeTransformer($this->itsm, $this->sla);
        $this->changeTemplateService = new ChangeTemplateService($this->changeTemplatesRepo, $this->itsm, $this->categoryService, $this->authorization);
        $this->calendarWindowService = new ChangeCalendarWindowService($this->calendarWindowsRepo, $this->assetsRepo, $this->authorization);
        $this->changeService = new ChangeService(
            $this->changesRepo,
            $this->sequenceRepo,
            $this->assetsRepo,
            $this->usersRepo,
            $this->itsm,
            new ChangeInputTransformer(),
            $changeTransformer,
            $this->categoryService,
            $this->changeTemplateService,
            $this->calendarWindowService,
            $this->customerService,
            $this->releasesRepo,
            $this->sla,
            $this->approvalPolicyService,
            $this->authorization,
            $this->appEvents
        );
        $this->releaseService = new ReleaseService(
            $this->releasesRepo,
            $this->sequenceRepo,
            $this->changesRepo,
            $this->changeService,
            $this->assetsRepo,
            $this->usersRepo,
            $this->groupsRepo,
            $this->calendarWindowService,
            $this->ticketsRepo,
            $this->pirRepo,
            $this->improvementActionsRepo,
            $this->itsm,
            $this->authorization,
            $this->appEvents
        );
        $this->feedbackService = new FeedbackService($this->feedbackRepo, $this->ticketsRepo, $this->usersRepo, $this->authorization, $this->appEvents);
        $this->pirService = new PirService($this->pirRepo, $this->ticketsRepo, $this->usersRepo, $this->changesRepo, $this->releasesRepo, $this->authorization);
        $this->improvementActionService = new ImprovementActionService($this->improvementActionsRepo, $this->usersRepo, $this->authorization);
        $this->groupService = new GroupService($this->groupsRepo, $this->itsm, $this->authorization);
        $this->userService = new UserService($this->usersRepo, $this->groupsRepo, $this->itsm, $this->assetsRepo, $this->userDirectories, $this->customerService, $this->directoryService, $this->projectsRepo, $this->drawersRepo, $this->authorization, $this->tenantQuotas);
        $this->routingRuleService = new RoutingRuleService($this->rulesRepo, $this->groupsRepo, $this->itsm, $this->routingEngine);
        $this->ticketService = new TicketService(
            $this->ticketsRepo,
            $this->groupsRepo,
            $this->usersRepo,
            $this->assetsRepo,
            $this->sequenceRepo,
            $this->routingEngine,
            new TicketInputTransformer($this->itsm),
            new TicketTransformer($this->itsm, $this->sla),
            $this->sla,
            $this->notifications,
            $this->itsm,
            $this->categoryService,
            $this->feedbackService,
            $this->pirService,
            $this->customerService,
            $this->directoryProvisioning,
            $this->projectsRepo,
            $this->workItemsRepo,
            $this->authorization,
            $this->appEvents,
            $this->tenantQuotas,
            $this->fieldAccess,
            $this->knowledgeRepo,
            $this->userNotificationService
        );
        $this->majorIncidentService = new MajorIncidentService(
            $this->ticketsRepo,
            $this->ticketService,
            $this->majorIncidentUpdatesRepo,
            $this->usersRepo,
            $this->assetsRepo,
            $this->problemsRepo,
            $this->changesRepo,
            $this->calendarWindowService,
            $this->notifications,
            $this->itsm,
            $this->pirService,
            $this->authorization
        );
        $this->slaAlertService = new SlaAlertService(
            $this->slaAlertsRepo,
            $this->sla,
            $this->ticketsRepo,
            $this->serviceRequestsRepo,
            $this->changesRepo,
            $this->usersRepo,
            $this->groupsRepo,
            $this->tenantsRepo,
            $this->notifications,
            $this->itsm,
            $this->assetsRepo
        );
        $this->modules = new ModuleRegistry();
        $this->modules->register(new CoreModule());
        $this->modules->register(new ScimModule());
        $this->modules->register(new IntegrationModule());
        $this->modules->register(new ControlModule());
        $this->modules->register(new IncidentModule());
        $this->modules->register(new ChangeModule());
        $this->modules->register(new ReleaseModule());
        $this->modules->register(new ProblemModule());
        $this->modules->register(new RoutingRuleModule());
        $this->modules->register(new DataAdminModule());
        $this->modules->register(new \TinyTickets\Modules\GovernanceModule());
        $this->modules->register(new NotificationSettingsModule());
        $this->modules->register(new SupportQueueModule());
        $this->modules->register(new WorkflowModule());
        $this->modules->register(new UserNotificationModule());
        $this->modules->register(new PlatformModule());
        $this->modules->register(new I18nModule());
        $this->modules->register(new ServiceRequestModule());
        $this->modules->register(new ServiceCatalogModule());
        $this->modules->register(new KnowledgeModule());
        $this->modules->register(new SlaModule());
        $this->modules->register(new AdminModule());
        $this->modules->register(new AssetModule());
        $this->modules->register(new CategoryModule());
        $this->modules->register(new AttachmentModule());
        $this->modules->register(new ImprovementModule());
        $this->modules->register(new CustomerModule());
        $this->modules->register(new ViewModule());
        $this->modules->register(new SecurityModule());
        $this->modules->register(new ProjectModule());
        $this->modules->register(new DrawerModule());
        $this->modules->register(new WorkPlazaModule());
        $this->modules->register(new TinyTicketsPortalModule());
        $this->modules->register(new SaleSailModule());

        foreach ($this->modules->all() as $module) {
            if ($module instanceof AuthorizationPolicyContributorInterface) {
                $this->authorizationPolicies->registerContributor(
                    $module,
                    $this->pluginCatalog->appForModule($module->id()) ?? 'core'
                );
            }
        }
        $this->accessGrants = new AccessGrantService(
            new JsonAccessGrantRepository($this->store),
            $this->usersRepo,
            $this->groupsRepo,
            $this->readOnly,
            null,
            $this->authorization
        );

        $this->metaService = new MetaService(
            $this->itsm,
            $this->groupsRepo,
            $this->usersRepo,
            $this->assetsRepo,
            new GroupTransformer($this->itsm),
            new AssetTransformer($this->itsm, $this->dataListService, $this->authorization),
            $this->directoriesRepo,
            fn (AuthContextDTO $ctx, array $meta): array => $this->workspacePlugins->contributeMeta($ctx, $this->modules->contributeMeta($ctx, $meta, $this)),
            $this->authorization,
            $this->fieldAccess
        );

        $this->problemService = new ProblemService($this->problemsRepo, $this->sequenceRepo, $this->assetsRepo, $this->usersRepo, $this->groupsRepo, $this->ticketsRepo, $this->changesRepo, $this->itsm, $this->categoryService, $this->customerService, $this->projectsRepo, $this->workItemsRepo, $this->authorization, $this->appEvents);
        $this->serviceCatalogRepo = new JsonServiceCatalogRepository($this->store);
        $this->serviceCatalogService = new ServiceCatalogService($this->serviceCatalogRepo, $this->usersRepo, $this->groupsRepo, $this->customerContactsRepo, $this->contractsRepo, $this->itsm, $this->dataListService, $this->assetsRepo);
        $this->serviceRequestService = new ServiceRequestService($this->serviceRequestsRepo, $this->sequenceRepo, $this->assetsRepo, $this->usersRepo, $this->groupsRepo, $this->itsm, $this->categoryService, $this->dataListService, $this->customerService, $this->directoryProvisioning, $this->serviceCatalogService, $this->approvalsRepo, $this->sla, $this->fulfilmentHooks, $this->approvalPolicyService, $this->authorization, $this->appEvents, $this->fieldAccess, $this->userNotificationService);
        $this->knowledgeService = new KnowledgeService(
            $this->knowledgeRepo,
            $this->sequenceRepo,
            $this->assetsRepo,
            $this->usersRepo,
            $this->itsm,
            $this->categoryService,
            $this->authorization,
            $this->appEvents,
            $this->knowledgeFeedbackRepo,
            $this->knowledgeVersionRepo,
            $this->ticketsRepo,
            new LocalKnowledgeSearchProvider()
        );
        $this->workflowParents = new WorkflowParentService(
            $this->ticketsRepo, $this->changesRepo, $this->problemsRepo, $this->serviceRequestsRepo, $this->pirRepo,
            $this->ticketService, $this->changeService, $this->problemService, $this->serviceRequestService, $this->pirService
        );
        $this->taskService = new TaskService($this->tasksRepo, $this->workflowParents, $this->usersRepo, $this->groupsRepo, $this->authorization, $this->userNotificationService);
        $this->approvalService = new ApprovalService($this->approvalsRepo, $this->workflowParents, $this->usersRepo, $this->groupsRepo, $this->itsm, $this->approvalPolicyService, $this->authorization, $this->userNotificationService);
        // Work Plaza is an API consumer: its facade only knows the client
        // contract. The in-shell adapter calls the Tiny Tickets portal API
        // boundary where tenant grants and actor permissions are enforced.
        $this->tinyTicketsPortalApi = new TinyTicketsPortalApi(
            $this->ticketsRepo,
            $this->ticketService,
            $this->serviceRequestsRepo,
            $this->serviceRequestService,
            $this->serviceCatalogService,
            $this->approvalsRepo,
            $this->approvalService,
            $this->feedbackRepo,
            $this->feedbackService,
            $this->knowledgeRepo,
            $this->notifications,
            $this->itsm,
            $this->appGrants,
            $this->authorization,
            $this->userNotificationService
        );
        $this->workPlazaService = new WorkPlazaService(new LocalWorkPlazaApiClient($this->tinyTicketsPortalApi), $this->workPlazaInventory);
        $this->workPlazaService->setAuthorization($this->authorization);
        $this->workPlazaService->setEvents($this->appEvents);
        // Sale Sail is an API consumer too: customer access goes through the
        // Sale Sail provider client and Tiny Tickets' grant/permission boundary.
        $this->tinyTicketsCustomerApi = new TinyTicketsCustomerApi($this->customerService, $this->appGrants);
        $this->appProviders->register('tiny_tickets', function (AuthContextDTO $ctx, string $operation, array $params): array {
            $calling = (string) ($params['callingApp'] ?? AppGrantService::APP_WORK_PLAZA);
            return match ($operation) {
                'overview' => $this->tinyTicketsPortalApi->overview($ctx, $calling),
                'catalogue.list' => $this->tinyTicketsPortalApi->catalogueList($ctx, $calling, is_array($params['params'] ?? null) ? $params['params'] : []),
                'requests.list' => $this->tinyTicketsPortalApi->requestList($ctx, $calling),
                'customers.organisations' => $this->tinyTicketsCustomerApi->organisations($ctx, $calling),
                default => throw new \TinyTickets\Core\HttpException(404, 'app_provider_operation_not_found', 'Unknown provider operation: ' . $operation),
            };
        });
        $this->viewService = new ViewService(
            $this->viewsRepo,
            $this->ticketService,
            $this->changeService,
            $this->problemService,
            $this->serviceRequestService,
            $this->knowledgeService,
            $this->assetService,
            $this->assetsRepo,
            $this->groupsRepo,
            $this->itsm,
            $this->store,
            $this->authorization
        );
        $this->vulnerabilityService = new VulnerabilityService($this->vulnerabilitiesRepo, $this->assetsRepo, $this->dataListService);
        $this->serviceProfileService = new ServiceProfileService(
            $this->assetsRepo,
            $this->ticketsRepo,
            $this->changesRepo,
            $this->problemsRepo,
            $this->serviceRequestsRepo,
            $this->knowledgeRepo,
            $this->feedbackRepo,
            $this->usersRepo,
            $this->groupsRepo,
            $this->customerOrganisationsRepo,
            $this->customerSitesRepo,
            $this->contractsRepo,
            $this->improvementActionsRepo,
            $this->pirRepo,
            $this->slaLevelService,
            $this->assetService,
            $this->vulnerabilityService,
            $this->dataListService,
            $this->sla,
            $this->authorization
        );
        $this->reportingService = new ReportingService($this->assetsRepo, $this->serviceProfileService, $this->vulnerabilityService, new ReportingQueryService($this->store, $this->itsm), $this->itsm, $this->sla, $this->authorization, $this->changesRepo, $this->knowledgeService);
        $this->reportingReadModelService = new ReportingReadModelService($this->store, $this->reportingService);
        $this->attachmentService = new AttachmentService($this->attachmentsRepo, $this->attachmentStorage, $this->itsm, $this->ticketService, $this->changeService, $this->problemService, $this->serviceRequestService, $this->knowledgeService, $this->assetService, $this->saleSailRepo, $this->authorization, $this->appEvents, $this->tenantQuotas, $this->attachmentScanner, $this->attachmentAudit);
        $this->saleSailMailService = new SaleSailMailService(
            $this->saleSailRepo,
            $this->itsm,
            $this->mailQueuesRepo,
            $this->attachmentService,
            $this->store,
            $this->usersRepo,
            $this->privacy,
            $this->authorization
        );
        $this->saleSailService = new SaleSailService(
            $this->saleSailRepo,
            $this->itsm,
            new LocalSaleSailCustomerApiClient($this->tinyTicketsCustomerApi),
            $this->usersRepo,
            $this->saleSailMailService,
            $this->workspacePlugins,
            $this->attachmentService,
            $this->approvalPolicyService,
            $this->authorization,
            $this->appEvents,
            $this->userNotificationService
        );
        $webhookConfig = $this->itsm->get('webhooks', []);
        $webhookConfig = is_array($webhookConfig) ? $webhookConfig : [];
        $webhookTransport = isset($config['webhook_transport']) && $config['webhook_transport'] instanceof HttpTransportInterface
            ? $config['webhook_transport']
            : new StreamHttpTransport(
                max(1, min(60, (int) ($webhookConfig['timeoutSeconds'] ?? 5))),
                max(1024, min(1_048_576, (int) ($webhookConfig['maxResponseBytes'] ?? 65536)))
            );
        $this->webhooks = new WebhookService(
            $this->store,
            $this->usersRepo,
            null,
            $webhookTransport,
            $this->authorization,
            $webhookConfig,
            (bool) ($config['webhook_allow_private_hosts'] ?? false)
        );
        $this->appEvents->setEventListener(function (array $event): void {
            $this->webhooks->onDomainEvent($event);
        });
        $this->reportSubscriptions = new ReportSubscriptionService(
            $this->store,
            $this->tenantsRepo,
            $this->usersRepo,
            $this->auth,
            $this->reportingService,
            $this->notifications,
            $this->authorization
        );
        $this->demoSeeder = new DemoSeeder($this);
        $this->jobHandlers = new JobHandlerRegistry();
        $this->jobHandlers->register(new SlaCheckJobHandler($this->slaAlertService));
        $this->jobHandlers->register(new ArchiveRecordsJobHandler($this->archiveService));
        $this->jobHandlers->register(new WebhookDeliveryJobHandler($this->webhooks));
        $this->jobHandlers->register(new ReportDeliveryJobHandler($this->reportSubscriptions));
        $this->jobService = new JobService($this->jobRepository, $this->jobHandlers, $this->tenantsRepo);
        $this->webhooks->setJobService($this->jobService);
        $this->reportSubscriptions->setJobService($this->jobService);
        $this->tenantTransferService = new TenantTransferService($this);
        $this->tenantBackupService = new TenantBackupService($this->tenantTransferService, $this->tenantService, $this->tenantStorageService);
        $projectCatalog = new ProjectCatalog($this->itsm);
        $this->projectInsights = new ProjectInsightsService($this->projectsRepo, $this->sprintsRepo, $this->workItemsRepo, $this->projectHistoryRepo, $projectCatalog, $this->projectAccess);
        $this->prince2Service = new Prince2Service($this->store, $this->projectsRepo, $this->workItemsRepo, $this->sprintsRepo, $this->ticketsRepo, $this->changesRepo, $this->releasesRepo, $this->usersRepo, $this->projectInsights, $this->projectAccess, $projectCatalog);
        $this->projectService = new ProjectService($this->projectsRepo, $this->workItemsRepo, $this->sprintsRepo, $this->usersRepo, $projectCatalog, $this->projectAccess, $this->ticketsRepo, $this->problemsRepo, $this->ceremonySessionsRepo, $this->prince2Service, $this->appEvents);
        $this->workItemService = new WorkItemService($this->workItemsRepo, $this->projectsRepo, $this->sprintsRepo, $this->usersRepo, $projectCatalog, $this->itsm, $this->projectAccess, $this->projectInsights, $this->appEvents);
        $this->sprintService = new SprintService($this->sprintsRepo, $this->projectsRepo, $this->workItemsRepo, $this->workItemService, $projectCatalog, $this->projectAccess, $this->ceremonySessionsRepo, $this->projectInsights);
        $this->standupService = new StandupService($this->standupsRepo, $this->standupSessionsRepo, $this->projectsRepo, $this->usersRepo, $projectCatalog, $this->projectAccess);
        $this->ceremonyService = new CeremonyService($this->ceremonySessionsRepo, $this->projectsRepo, $this->sprintsRepo, $this->usersRepo, $this->workItemService, $projectCatalog, $this->projectAccess);
        $this->drawerAccess = new DrawerAccessService($this->drawersRepo, $this->usersRepo, $this->itsm, $this->approvalPolicyService, $this->authorization);
        $this->drawerConnectors = new DrawerConnectorService(
            $this->store,
            $this->itsm,
            $this->usersRepo,
            $this->drawersRepo,
            $this->drawerAccess,
            isset($config['drawer_connector_transport']) && $config['drawer_connector_transport'] instanceof \TinyTickets\Contracts\HttpTransportInterface ? $config['drawer_connector_transport'] : null,
            is_array($config['drawer_connector_security'] ?? null) ? $config['drawer_connector_security'] : null,
            new DrawerBuiltinConnectorService($this->workItemService, $this->projectService)
        );
        $this->drawerService = new DrawerService($this->drawersRepo, $this->drawerStorage, $this->usersRepo, $this->itsm, $this->drawerAccess, $this->groupsRepo, $this->store, $this->drawerConnectors, $this->drawerArchiveService, $this->appEvents);
        $this->governanceComplianceService = new GovernanceComplianceService(
            $this->store,
            $this->itsm,
            $this->assetsRepo,
            $this->usersRepo,
            $this->workspacePlugins,
            $this->drawerService,
            $this->serviceProfileService,
            $this->tenantsRepo,
            $this->notifications,
            $this->improvementActionService,
            $this->taskService,
            $this->approvalService,
            $this->approvalPolicyService,
            $this->customerOrganisationsRepo,
            $this->contractsRepo,
            $this->projectsRepo,
            $this->dataListService,
            $this->authorization
        );
        $this->workflowParents->setGovernanceCompliance($this->governanceComplianceService);
        $this->approvalService->setGovernanceCompliance($this->governanceComplianceService);
        $this->jobHandlers->register(new DataLifecycleJobHandler($this->dataLifecycleService));
        $this->jobHandlers->register(new GovernanceAssessmentJobHandler($this->governanceComplianceService));
        $this->dataChangeService = new DataChangeService($this->store, $this->dataAdminRegistry, $this->authorization);
        $this->dataAuditService = new DataAuditService($this->store, $this->dataAdminRegistry, $this->authorization);
        foreach ($this->modules->all() as $module) {
            if ($module instanceof DataAdminContributorInterface) {
                $this->dataAdminRegistry->registerContribution(
                    $module->id(),
                    $this->pluginCatalog->appForModule($module->id()),
                    $module->contributeDataAdmin($this)
                );
            }
        }
        $this->governanceAuditSources = new GovernanceAuditSourceRegistry();
        $this->governanceAuditSources->register(new LifecycleAuditSource($this->dataLifecycleService));
        $this->governanceAuditSources->register(new ComplianceAuditSource($this->governanceComplianceService));
        $this->governanceAuditSources->register(new PrivacyAuditSource($this->privacyRequests));
        $this->governanceAuditSources->register(new DataManagementAuditSource($this->dataAuditService));
        $this->governanceAuditSources->register(new AppGrantAuditSource($this->appGrants));
        $this->governanceAuditSources->register(new AppCredentialAuditSource($this->appGrants));
        $this->governanceAuditSources->register(new DrawerConnectorAuditSource($this->drawerConnectors));
        $this->governanceEvidenceProviders = new GovernanceEvidenceProviderRegistry();
        $this->governanceEvidenceProviders->register(new ComplianceEvidenceProvider($this->governanceComplianceService));
        $this->governanceEvidenceProviders->register(new DrawerManifestEvidenceProvider($this->drawerService, $this->drawersRepo, $this->drawerAccess));
        $this->governanceEvidenceProviders->register(new PrivacyExportEvidenceProvider($this->privacyRequests));
        $this->governanceEvidenceProviders->register(new ArchiveEvidenceProvider($this->dataLifecycleService));
        $this->governanceLedgerService = new GovernanceLedgerService(
            $this->dataLifecycleService,
            $this->archiveHoldService,
            $this->archiveObjectProviders,
            $this->governanceComplianceService,
            $this->privacyRequests,
            $this->governanceAuditSources,
            $this->governanceEvidenceProviders,
            $this->authorization
        );

        // --- Routes: each management sub-system registers its own handlers ---
        $router = new Router();
        $this->modules->registerRoutes($router, $this);

        $this->router = $router;
    }

    public function handle(Request $request): Response
    {
        try {
            $pathTenant = $this->tenantResolver->pathTenant($request);
            if ($pathTenant !== null) {
                $request = $request->withPath($pathTenant['path'], $pathTenant['slug']);
            }
            // Explicit realm split: platform control-plane routes are never reachable
            // under a tenant path realm or a tenant query parameter.
            if (str_starts_with($request->path, '/api/control')) {
                if ($request->resolvedTenantSlug !== null || trim((string) ($request->queryString('tenant') ?? '')) !== '') {
                    throw new HttpException(403, 'realm_mismatch', 'Platform control-plane APIs must be called from the platform realm.');
                }
            }
            if ($this->readOnly && in_array($request->method, ['POST', 'PATCH', 'PUT', 'DELETE'], true)) {
                $readOnlyAllowed = ['/api/auth/login', '/api/auth/logout', '/api/auth/switch-tenant', '/api/auth/mfa/verify', '/api/platform/app-tokens/client-credentials'];
                if (!in_array($request->path, $readOnlyAllowed, true)) {
                    throw new HttpException(403, 'read_only', 'This deployment is read-only. Records and attachments cannot be changed.');
                }
            }

            $this->session->start($request);
            $this->auth->setRequest($request);
            if (!is_string($this->session->get('csrf_token')) || $this->session->get('csrf_token') === '') {
                $this->session->set('csrf_token', Ids::token(32));
            }

            $newSessionToken = $this->session->get('csrf_token');

            if (!$this->usersRepo->isInitialized() && !$this->allowedBeforeSetup($request)) {
                throw new HttpException(428, 'setup_required', 'Tiny Tickets has not been set up yet. Complete the setup wizard to continue.');
            }

            $publicTokenPost = $request->method === 'POST'
                && (preg_match('#^/api/feedback/[^/]+$#', $request->path) === 1
                    || $request->path === '/api/platform/app-tokens/client-credentials'
                    || $request->path === '/api/auth/password/forgot'
                    || $request->path === '/api/auth/password/reset'
                    || $request->path === '/api/auth/invite/accept'
                    || $request->path === '/api/auth/mfa/verify');
            if (in_array($request->method, ['POST', 'PATCH', 'PUT', 'DELETE'], true) && !$this->auth->isBearerRequest($request) && !$publicTokenPost) {
                $provided = $request->header('x-csrf-token');
                if (!is_string($provided) || !is_string($newSessionToken) || !hash_equals($newSessionToken, $provided)) {
                    throw new HttpException(403, 'csrf_failed', 'Your session token is missing or has expired. Refresh the page and try again.');
                }
            }

            // Apps are independently enableable, including Tiny Tickets itself.
            // Gate owned API prefixes centrally before routing to controllers.
            $gateAppId = $this->platformService->appForApiPath($request->path);
            if ($gateAppId !== null) {
                try {
                    $gateCtx = $this->auth->currentContext();
                } catch (\Throwable) {
                    $gateCtx = null;
                }
                if ($gateCtx !== null && !$this->workspacePlugins->isEnabled($gateCtx->tenant->id, $gateAppId)) {
                    $appLabel = $this->pluginCatalog->find($gateAppId)['label'] ?? $gateAppId;
                    throw HttpException::forbidden($appLabel . ' is disabled for this tenant.', 'plugin_disabled');
                }
            }
            if (str_starts_with($request->path, '/api/') && !$this->store->isReadOnly()) {
                try {
                    $rateCtx = $this->auth->currentContext();
                } catch (\Throwable) {
                    $rateCtx = null;
                }
                if ($rateCtx !== null) {
                    $this->tenantQuotas->consumeRequest($rateCtx->tenant->id, str_starts_with($request->path, '/api/scim/') ? 'scim' : 'api');
                }
            }
            $staged = $this->maybeStageDataChange($request);
            if ($staged !== null) {
                return $this->finalize($staged);
            }
            $response = $this->router->dispatch($request);
            if (in_array($request->method, ['POST', 'PATCH', 'PUT', 'DELETE'], true)
                && $response->status < 400) {
                try {
                    $ctx = $this->auth->currentContext();
                } catch (\Throwable) {
                    $ctx = null;
                }
                if ($ctx !== null && $ctx->user->hasRole('core:delegated_admin')) {
                    $this->authSecurity->recordEvent($ctx->tenant->id, $ctx->user->id, 'delegated_admin_action', 'success', [
                        'method' => $request->method, 'path' => $request->path, 'status' => $response->status,
                    ], $ctx->user->email, $request->ip);
                }
                $auditResource = $ctx !== null
                    ? $this->dataAdminRegistry->resourceForPath($ctx->tenant->id, $request->path)
                    : null;
                $auditPath = $auditResource !== null
                    && ((bool) ($auditResource['approval'] ?? true) || (bool) ($auditResource['auditOnly'] ?? false));
                if ($auditPath && $ctx !== null) {
                    $body = $request->json();
                    $this->dataAuditService->record(
                        $ctx,
                        'direct',
                        $request->method,
                        $request->path,
                        $request->query,
                        $body,
                        [
                            'summary' => $this->dataChangeService->describe($request->method, $request->path, $body),
                            'result' => $response->data,
                        ]
                    );
                }
            }
            return $this->finalize($response);
        } catch (HttpException $e) {
            return $this->finalize(Response::json([
                'error' => [
                    'code' => $e->errorCode,
                    'message' => $e->getMessage(),
                    'details' => $e->details,
                ],
            ], $e->status, $e->headers));
        } catch (\Throwable $e) {
            error_log(sprintf(
                '[tiny-tickets] %s %s failed: %s in %s:%d',
                $request->method,
                $request->path,
                $e->getMessage(),
                $e->getFile(),
                $e->getLine()
            ));
            $details = [];
            if (($this->config['debug'] ?? false) === true) {
                $details = ['exception' => get_class($e), 'message' => $e->getMessage(), 'file' => $e->getFile(), 'line' => $e->getLine()];
            }
            return $this->finalize(Response::json([
                'error' => [
                    'code' => 'server_error',
                    'message' => 'An unexpected error occurred. Please try again.',
                    'details' => $details,
                ],
            ], 500));
        }
    }

    /** Dispatch a synthetic internal request for approved data changes. */
    public function dispatchInternal(Request $request): Response
    {
        return $this->router->dispatch($request);
    }

    /**
     * Stage mutating data-management requests for approval unless the actor is
     * the installation master or holds the Data Manager role.
     */
    private function maybeStageDataChange(Request $request): ?Response
    {
        if (!in_array($request->method, ['POST', 'PATCH', 'PUT', 'DELETE'], true)) {
            return null;
        }
        try {
            $ctx = $this->auth->currentContext();
        } catch (\Throwable) {
            return null;
        }
        if ($ctx === null) {
            return null;
        }
        $path = $request->path;
        $match = $this->dataAdminRegistry->matchAction($ctx->tenant->id, $path, $request->method);
        if ($match === null) {
            return null;
        }
        $resource = $match['resource'];
        if (!(bool) ($resource['approval'] ?? true)) {
            return null;
        }
        if ($this->dataChangeService->canApprove($ctx)) {
            return null;
        }
        if (!$this->dataChangeService->canSubmitResource($ctx, $resource)) {
            return null;
        }
        $body = $request->json();
        $summary = $this->dataChangeService->describe($request->method, $path, $body);
        $change = $this->dataChangeService->submit(
            $ctx,
            $request->method,
            $path,
            $request->query,
            $body,
            $summary
        );
        $this->dataAuditService->record($ctx, 'submitted', $request->method, $path, $request->query, $body, [
            'summary' => $summary,
            'changeId' => (string) ($change['id'] ?? ''),
        ]);
        return Response::json([
            'data' => ['pending' => true, 'change' => $change],
            'meta' => ['pending' => true, 'message' => 'Submitted for Data Manager approval.'],
        ], 202);
    }

    public function baseUrl(): string
    {
        return $this->baseUrl;
    }

    /**
     * Build the ordered list of request-based authentication providers.
     * Add future providers here (for example LDAP after BasicAuthProvider or
     * before it when Basic should only be a fallback) without changing
     * controllers, services or the UI.
     *
     * @param array<string, mixed> $authConfig
     */
    private function makeAuthManager(LoginThrottle $throttle, array $authConfig): AuthManager
    {
        $manager = new AuthManager();

        // HTTP Basic / Apache Basic Auth (REMOTE_USER + forwarded password).
        $basicConfig = is_array($authConfig['basic'] ?? null) ? $authConfig['basic'] : [];
        $basicEnabled = (bool) ($basicConfig['enabled'] ?? true);
        if ($basicEnabled) {
            $manager->add(new BasicAuthProvider(
                $this->credentialVerifier,
                $throttle,
                true,
                (string) ($basicConfig['realm'] ?? 'Tiny Tickets')
            ));
        }

        // Future LDAP / Active Directory provider example:
        // if (!empty($authConfig['ldap']['enabled'])) {
        //     $manager->add(new \TinyTickets\Auth\LdapAuthProvider(...));
        // }

        return $manager;
    }

    private function allowedBeforeSetup(Request $request): bool
    {
        $allowed = [
            ['GET', '/api/health'],
            ['GET', '/api/setup/status'],
            ['POST', '/api/setup/complete'],
            ['GET', '/api/auth/session'],
            ['GET', '/api/meta/forms/setup'],
        ];
        foreach ($allowed as [$method, $path]) {
            if ($request->method === $method && $request->path === $path) {
                return true;
            }
        }
        return false;
    }

    private function finalize(Response $response): Response
    {
        $response->withHeader('X-Content-Type-Options', 'nosniff');
        $response->withHeader('X-Frame-Options', 'DENY');
        $response->withHeader('Referrer-Policy', 'no-referrer');
        $response->withHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
        $response->withHeader('Cross-Origin-Opener-Policy', 'same-origin');
        $response->withHeader('Cache-Control', 'no-store');
        if (!isset($response->headers['Content-Security-Policy'])) {
            $response->withHeader('Content-Security-Policy', "default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; font-src 'self' data:; connect-src 'self'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'; object-src 'none'");
        }
        $security = is_array($this->config['security'] ?? null) ? $this->config['security'] : [];
        if (!empty($security['hsts'])) {
            $maxAge = max(0, (int) ($security['hsts_max_age'] ?? 31536000));
            $response->withHeader('Strict-Transport-Security', 'max-age=' . $maxAge . '; includeSubDomains');
        }
        return $response;
    }

    private static function normalizeBasePath(string $basePath): string
    {
        $basePath = '/' . trim(str_replace('\\', '/', $basePath), '/');
        return $basePath === '/' ? '' : $basePath;
    }

    private static function detectBaseUrl(string $basePath = ''): string
    {
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string) $_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https');
        $host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
        return ($https ? 'https' : 'http') . '://' . $host . $basePath;
    }
}
