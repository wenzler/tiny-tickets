<?php

declare(strict_types=1);

namespace TinyTickets;

use TinyTickets\Apps\AppRuntimeRegistry;
use TinyTickets\Apps\CoreAppRuntimeProvider;
use TinyTickets\Apps\TinyTicketsAppProvider;
use TinyTickets\Apps\ScopeCrepeAppProvider;
use TinyTickets\Apps\DocDrawerAppProvider;
use TinyTickets\Apps\WorkPlazaAppProvider;
use TinyTickets\Apps\SaleSailAppProvider;
use TinyTickets\Apps\GovernanceAppProvider;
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
use TinyTickets\Services\RemoteProviderEndpointService;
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
    public ItsmConfig $itsm;
    public Session $session;
    public StorageInterface $store;
    public FormRegistry $forms;
    public ModuleRegistry $modules;
    public AppRuntimeRegistry $appRuntime;
    public bool $readOnly;

    public JsonUserRepository $usersRepo;
    public JsonAssetRepository $assetsRepo;
    public JsonAttachmentRepository $attachmentsRepo;
    public AttachmentStorage $attachmentStorage;
    public JsonArchiveStore $archiveStore;
    public JsonChangeRepository $changesRepo;
    public JsonReleaseRepository $releasesRepo;
    public JsonChangeTemplateRepository $changeTemplatesRepo;
    public JsonChangeCalendarWindowRepository $calendarWindowsRepo;
    public JsonFeedbackRepository $feedbackRepo;
    public JsonPirRepository $pirRepo;
    public JsonImprovementActionRepository $improvementActionsRepo;
    public JsonCustomerOrganisationRepository $customerOrganisationsRepo;
    public JsonCustomerContactRepository $customerContactsRepo;
    public JsonCustomerSiteRepository $customerSitesRepo;
    public JsonContractRepository $contractsRepo;
    public JsonViewRepository $viewsRepo;
    public JsonVulnerabilityRepository $vulnerabilitiesRepo;
    public PlatformControlClientInterface $tenantsRepo;
    public JsonGroupRepository $groupsRepo;
    public JsonRoutingRuleRepository $rulesRepo;
    public JsonTicketRepository $ticketsRepo;
    public JsonTaskRepository $tasksRepo;
    public JsonApprovalRepository $approvalsRepo;
    public JsonUserNotificationRepository $userNotificationsRepo;
    public JsonMajorIncidentUpdateRepository $majorIncidentUpdatesRepo;
    public JsonOutboxRepository $outboxRepo;
    public JsonSequenceRepository $sequenceRepo;
    public JsonMailQueueRepository $mailQueuesRepo;
    public JsonTenantDirectoryRepository $directoriesRepo;
    public JsonCategoryRepository $categoriesRepo;
    public JsonDataListRepository $dataListsRepo;
    public JsonSlaLevelRepository $slaLevelsRepo;
    public JsonSlaCalendarRepository $slaCalendarsRepo;
    public JsonSlaPolicyRepository $slaPoliciesRepo;
    public JsonSlaAlertRepository $slaAlertsRepo;
    public JsonProblemRepository $problemsRepo;
    public JsonServiceRequestRepository $serviceRequestsRepo;
    public JsonKnowledgeRepository $knowledgeRepo;
    public JsonKnowledgeFeedbackRepository $knowledgeFeedbackRepo;
    public JsonKnowledgeVersionRepository $knowledgeVersionRepo;

    public SlaService $sla;
    public CredentialVerifier $credentialVerifier;
    public UserDirectoryManager $userDirectories;
    public AuthManager $authManager;
    public AssetService $assetService;
    public AttachmentService $attachmentService;
    public ChangeService $changeService;
    public ReleaseService $releaseService;
    public ChangeTemplateService $changeTemplateService;
    public ChangeCalendarWindowService $calendarWindowService;
    public FeedbackService $feedbackService;
    public PirService $pirService;
    public ImprovementActionService $improvementActionService;
    public CustomerService $customerService;
    public DirectoryProvisioningService $directoryProvisioning;
    public ViewService $viewService;
    public VulnerabilityService $vulnerabilityService;
    public PrivacyService $privacy;
    public PrivacyRequestService $privacyRequests;
    public PrivacySubjectProviderRegistry $privacyProviders;
    public NotificationService $notifications;
    public RoutingEngine $routingEngine;
    public SetupService $setup;
    public AuthService $auth;
    public TenantService $tenantService;
    public TenantTransferService $tenantTransferService;
    public GroupService $groupService;
    public UserService $userService;
    public RoutingRuleService $routingRuleService;
    public TicketService $ticketService;
    public MajorIncidentService $majorIncidentService;
    public WorkPlazaService $workPlazaService;
    public WorkPlazaInventoryService $workPlazaInventory;
    public FulfilmentHookRegistry $fulfilmentHooks;
    public WorkflowParentService $workflowParents;
    public TaskService $taskService;
    public ApprovalService $approvalService;
    public UserNotificationService $userNotificationService;
    public UserNotificationService $userNotifications;
    public ApprovalPolicyService $approvalPolicyService;
    public NotificationSettingsService $notificationSettingsService;
    public SupportQueueService $supportQueueService;
    public MetaService $metaService;
    public DirectoryService $directoryService;
    public MailQueueService $mailQueueService;
    public MailAgentService $mailAgentService;
    public MailAgentSetupService $mailAgentSetupService;
    public CategoryService $categoryService;
    public DataAdminRegistry $dataAdminRegistry;
    public AccessGrantService $accessGrants;
    public AuthorizationPolicyRegistry $authorizationPolicies;
    public AuthorizationService $authorization;
    public DataListService $dataListService;
    public SlaLevelService $slaLevelService;
    public SlaCalendarService $slaCalendarService;
    public SlaPolicyService $slaPolicyService;
    public SlaAlertService $slaAlertService;
    public ProblemService $problemService;
    public ServiceRequestService $serviceRequestService;
    public ServiceCatalogService $serviceCatalogService;
    public ServiceCatalogRepositoryInterface $serviceCatalogRepo;
    public KnowledgeService $knowledgeService;
    public ServiceProfileService $serviceProfileService;
    public ReportingService $reportingService;
    public ReportingReadModelService $reportingReadModelService;
    public DataChangeService $dataChangeService;
    public DataAuditService $dataAuditService;
    public TenantDeletionService $tenantDeletionService;
    public \TinyTickets\Contracts\JobRepositoryInterface $jobRepository;
    public JobHandlerRegistry $jobHandlers;
    public JobService $jobService;
    public WebhookService $webhooks;
    public AuthSecurityService $authSecurity;
    public OidcService $oidc;
    public FieldAccessService $fieldAccess;
    public TenantQuotaService $tenantQuotas;
    public AttachmentAuditService $attachmentAudit;
    public AttachmentScannerService $attachmentScanner;
    public AttachmentMaintenanceService $attachmentMaintenance;
    public RetentionService $retentionService;
    public ScimService $scimService;
    public ReportSubscriptionService $reportSubscriptions;
    public DemoSeeder $demoSeeder;
    public ArchiveService $archiveService;
    public StorageCapabilitiesDTO $storageCapabilities;
    public TenantStorageRouter $platformStore;
    public TenantStorageService $tenantStorageService;
    public TenantBackupService $tenantBackupService;
    public TenantResolver $tenantResolver;
    public PlatformControlClientInterface $platformControl;
    public AppContextService $appContexts;
    public AppEventService $appEvents;
    public AppProviderRegistry $appProviders;
    public JsonDrawerRepository $drawersRepo;
    public DrawerStorage $drawerStorage;
    public DrawerAccessService $drawerAccess;
    public DrawerConnectorService $drawerConnectors;
    public DrawerArchiveService $drawerArchiveService;
    public DrawerService $drawerService;
    public DataLifecycleService $dataLifecycleService;
    public ArchiveObjectProviderRegistry $archiveObjectProviders;
    public ArchiveHoldService $archiveHoldService;
    public ArchiveStorageProviderInterface $coldArchiveProvider;
    public GovernanceComplianceService $governanceComplianceService;
    public GovernanceLedgerService $governanceLedgerService;
    public GovernanceAuditSourceRegistry $governanceAuditSources;
    public GovernanceEvidenceProviderRegistry $governanceEvidenceProviders;
    public JsonProjectRepository $projectsRepo;
    public JsonWorkItemRepository $workItemsRepo;
    public JsonSprintRepository $sprintsRepo;
    public JsonProjectHistoryRepository $projectHistoryRepo;
    public JsonStandupRepository $standupsRepo;
    public JsonStandupSessionRepository $standupSessionsRepo;
    public JsonCeremonySessionRepository $ceremonySessionsRepo;
    public ProjectAccessService $projectAccess;
    public CeremonyService $ceremonyService;
    public ProjectService $projectService;
    public \TinyTickets\Services\ScopeCrepeProviderApi $scopeCrepeProviderApi;
    public ProjectInsightsService $projectInsights;
    public Prince2Service $prince2Service;
    public WorkItemService $workItemService;
    public SprintService $sprintService;
    public StandupService $standupService;
    public WorkspacePluginService $workspacePlugins;
    public AppGrantService $appGrants;
    public AppCredentialService $appCredentials;
    public RemoteProviderEndpointService $providerEndpoints;
    public AppTokenService $appTokens;
    public TinyTicketsPortalApi $tinyTicketsPortalApi;
    public JsonSaleSailRepository $saleSailRepo;
    public TinyTicketsCustomerApi $tinyTicketsCustomerApi;
    public SaleSailMailService $saleSailMailService;
    public SaleSailService $saleSailService;
    public PluginCatalog $pluginCatalog;
    public PlatformService $platformService;


    public string $baseUrl;
    public string $basePath;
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
        $this->pluginCatalog = new PluginCatalog($configDir . '/plugins.json');
        $runtimeProviders = [new CoreAppRuntimeProvider()];
        foreach ($this->pluginCatalog->all() as $appManifest) {
            $providerClass = $this->pluginCatalog->runtimeProviderClass((string) ($appManifest['id'] ?? ''));
            if ($providerClass !== null && class_exists($providerClass) && is_subclass_of($providerClass, \TinyTickets\Contracts\AppRuntimeProviderInterface::class)) {
                $runtimeProviders[] = new $providerClass();
            }
        }
        $this->appRuntime = new AppRuntimeRegistry($runtimeProviders);
        $this->appRuntime->validate($this->pluginCatalog);
        // Local JSON control plane: tenants, identities, throttles and control jobs.
        // Tenant business data is routed to each tenant's isolated storage volume.
        $controlStore = new JsonFileStore($dataDir, $this->readOnly);
        $this->store = new TenantStorageRouter($dataDir, $controlStore, $config, $this->readOnly, $this->appRuntime);
        $this->platformStore = $this->store;
        $this->storageCapabilities = $this->store->capabilities();

        // --- Kernel repositories (identity, admin, mail, workflow primitives) ---
        $this->usersRepo = new JsonUserRepository($this->store);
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
        $this->tasksRepo = new JsonTaskRepository($this->store);
        $this->approvalsRepo = new JsonApprovalRepository($this->store);
        $this->userNotificationsRepo = new JsonUserNotificationRepository($this->store);
        $this->userNotificationService = new UserNotificationService($this->userNotificationsRepo, $this->usersRepo, $this->readOnly);
        $this->userNotifications = $this->userNotificationService;
        $this->outboxRepo = new JsonOutboxRepository($this->store);
        $this->mailQueuesRepo = new JsonMailQueueRepository($this->store);
        $this->directoriesRepo = new JsonTenantDirectoryRepository($this->store);
        $this->categoriesRepo = new JsonCategoryRepository($this->store);
        $this->dataListsRepo = new JsonDataListRepository($this->store);
        $this->fulfilmentHooks = new FulfilmentHookRegistry();
        $this->appEvents = new AppEventService($this->store);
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

        // --- App runtime providers: repositories/storage helpers ---
        foreach ($this->appRuntime->all() as $provider) {
            $provider->registerRepositories($this);
        }

        // Kernel services that depend on app repositories.
        $this->workspacePlugins = new WorkspacePluginService($this->store, $this->projectsRepo, $this->drawersRepo, $this->pluginCatalog->byId(), $this->authorization);
        $this->dataAdminRegistry = new DataAdminRegistry($this->workspacePlugins, $this->authorization);
        $this->dataListService = new DataListService($this->dataListsRepo, $this->dataAdminRegistry);
        foreach ($this->appRuntime->all() as $provider) {
            $provider->registerSupportServices($this);
        }
        $this->notificationSettingsService = new NotificationSettingsService($this->store, $this->mailQueuesRepo, $this->groupsRepo, $this->authorization);
        $this->appGrants = new AppGrantService($this->store, $this->pluginCatalog, $this->usersRepo, $this->readOnly, $this->authorization, $this->workspacePlugins);
        $this->appCredentials = new AppCredentialService($this->store, $this->pluginCatalog, $this->usersRepo, $this->appGrants, $this->readOnly, $this->authorization);
        $appTokenTtl = (int) ($config['app_token_ttl'] ?? 300);
        if ($appTokenTtl < 1 || $appTokenTtl > 3600) {
            $appTokenTtl = 300;
        }
        $this->appTokens = new AppTokenService($this->usersRepo, $this->pluginCatalog, $this->appGrants, $this->workspacePlugins, $appTokenTtl, $this->appCredentials, $this->authorization);
        $this->providerEndpoints = new RemoteProviderEndpointService($this->store, $this->pluginCatalog, $this->usersRepo, $this->appGrants, $this->authorization);
        $this->platformService = new PlatformService($this->pluginCatalog, $this->workspacePlugins, $this->store, $this->directoriesRepo, $this->appGrants, $this->appCredentials, $this->usersRepo, $this->authorization, $this->providerEndpoints);
        $this->appContexts = new AppContextService($this->store, $this->pluginCatalog, $this->workspacePlugins, $this->appGrants);
        $this->appProviders = new AppProviderRegistry();

        // --- Domain infrastructure ------------------------------------------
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
        $this->oidc = new OidcService($this->authSecurity, $this->usersRepo, $this->tenantsRepo, $oidcTransport, $this->baseUrl);
        $this->scimService = new ScimService($this->usersRepo, $this->groupsRepo, $this->itsm, $this->authSecurity, $this->tenantQuotas);
        $this->archiveService = new ArchiveService($this->store);
        $coldArchiveDir = trim((string) ($config['cold_archive_dir'] ?? ''));
        if ($coldArchiveDir === '') {
            $coldArchiveDir = dirname($dataDir) . '/' . basename($dataDir) . '-cold-archive';
        }
        $this->coldArchiveProvider = new LocalColdArchiveProvider($coldArchiveDir, fn (string $tenantId): ?string => $this->store->tenantColdArchiveDirectory($tenantId));
        $this->archiveHoldService = new ArchiveHoldService($this->store);
        $this->retentionService = new RetentionService($this->store, $this->archiveHoldService, $this->attachmentsRepo, $this->attachmentStorage, $this->attachmentAudit, $this->itsm);
        $this->archiveObjectProviders = new ArchiveObjectProviderRegistry();
        foreach ($this->appRuntime->all() as $provider) {
            foreach ($provider->archiveProviders($this) as $archiveProvider) {
                $this->archiveObjectProviders->register($archiveProvider);
            }
        }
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
        $this->privacyProviders->register(new CorePrivacyProvider($this->usersRepo));
        foreach ($this->appRuntime->all() as $provider) {
            foreach ($provider->privacyProviders($this) as $privacyProvider) {
                $this->privacyProviders->register($privacyProvider);
            }
        }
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
        $this->approvalPolicyService = new ApprovalPolicyService($this->usersRepo, $this->itsm);
        $this->dataListService = new DataListService($this->dataListsRepo, $this->dataAdminRegistry);

        $throttle = new LoginThrottle($this->store, 5, 900, $this->readOnly);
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
        $this->mailQueueService = new MailQueueService($this->mailQueuesRepo, $this->authorization);
        $this->supportQueueService = new SupportQueueService($this->groupsRepo, $this->mailQueuesRepo, $this->usersRepo, $this->notificationSettingsService, $this->itsm);
        $this->mailAgentService = new MailAgentService($this->outboxRepo, $this->mailQueuesRepo, $this->ticketsRepo, $this->notifications, $this->store, $this->authorization);
        $this->mailAgentSetupService = new MailAgentSetupService($this->mailQueuesRepo, $this->usersRepo, $this->itsm, $this->baseUrl, $this->authorization);
        $this->jobRepository = new JsonJobRepository($this->store);
        $this->tenantDeletionService = new TenantDeletionService($this->store, $this->attachmentStorage, $this->jobRepository, $this->coldArchiveProvider, $this->appRuntime);
        $this->tenantService = new TenantService($this->tenantsRepo, $this->itsm, $this->mailQueuesRepo, $this->tenantDeletionService, $this->authorization, $this->usersRepo);
        $this->tenantStorageService = new TenantStorageService($this->tenantsRepo, $this->store, $this->usersRepo, $this->authorization);
        $this->groupService = new GroupService($this->groupsRepo, $this->itsm, $this->authorization);
        $this->userService = new UserService($this->usersRepo, $this->groupsRepo, $this->itsm, $this->assetsRepo, $this->userDirectories, $this->customerService, $this->directoryService, $this->projectsRepo, $this->drawersRepo, $this->authorization, $this->tenantQuotas);
        $this->accessGrants = new AccessGrantService(
            new JsonAccessGrantRepository($this->store),
            $this->usersRepo,
            $this->groupsRepo,
            $this->readOnly,
            null,
            $this->authorization
        );

        // --- App domain services -------------------------------------------
        foreach ($this->appRuntime->manifestProviders() as $provider) {
            $provider->registerServices($this);
        }

        // --- Governance registration and lifecycle wiring ------------------
        $this->dataChangeService = new DataChangeService($this->store, $this->dataAdminRegistry, $this->authorization);
        $this->dataAuditService = new DataAuditService($this->store, $this->dataAdminRegistry, $this->authorization);
        $this->governanceAuditSources = new GovernanceAuditSourceRegistry();
        $this->governanceEvidenceProviders = new GovernanceEvidenceProviderRegistry();
        foreach ($this->appRuntime->all() as $provider) {
            $provider->registerGovernance($this);
        }

        // --- Modules and routes --------------------------------------------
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
        foreach ($this->modules->all() as $module) {
            if ($module instanceof DataAdminContributorInterface) {
                $this->dataAdminRegistry->registerContribution(
                    $module->id(),
                    $this->pluginCatalog->appForModule($module->id()),
                    $module->contributeDataAdmin($this)
                );
            }
        }
        $this->metaService = new MetaService(
            $this->itsm,
            $this->groupsRepo,
            $this->usersRepo,
            $this->assetsRepo,
            new GroupTransformer($this->itsm),
            new AssetTransformer($this->itsm, $this->dataListService, $this->authorization),
            $this->directoriesRepo,
            fn (AuthContextDTO $ctx, array $meta): array => $this->workspacePlugins->contributeMeta($ctx, $this->modules->contributeMeta($ctx, $meta, $this), $this),
            $this->authorization,
            $this->fieldAccess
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
        $this->jobHandlers = new JobHandlerRegistry();
        $this->jobHandlers->register(new SlaCheckJobHandler($this->slaAlertService));
        $this->jobHandlers->register(new ArchiveRecordsJobHandler($this->archiveService));
        $this->jobHandlers->register(new WebhookDeliveryJobHandler($this->webhooks));
        $this->jobHandlers->register(new ReportDeliveryJobHandler($this->reportSubscriptions));
        $this->jobHandlers->register(new DataLifecycleJobHandler($this->dataLifecycleService));
        $this->jobHandlers->register(new GovernanceAssessmentJobHandler($this->governanceComplianceService));
        $this->jobService = new JobService($this->jobRepository, $this->jobHandlers, $this->tenantsRepo);
        $this->webhooks->setJobService($this->jobService);
        $this->reportSubscriptions->setJobService($this->jobService);
        $this->tenantTransferService = new TenantTransferService($this);
        $this->tenantBackupService = new TenantBackupService($this->tenantTransferService, $this->tenantService, $this->tenantStorageService);
        $this->demoSeeder = new DemoSeeder($this);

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

            if ($this->auth->isBearerRequest($request)) {
                $bearerContext = $this->auth->currentContext();
                if ($bearerContext !== null && $bearerContext->isActorless()) {
                    $actorlessPathAllowed = str_starts_with($request->path, '/api/tiny-tickets/v1/portal/')
                        || str_starts_with($request->path, '/api/apps/');
                    if (!$actorlessPathAllowed) {
                        throw HttpException::forbidden('Actorless provider credentials may only call declared provider endpoints.', 'actorless_forbidden');
                    }
                }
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

    public function config(string $key, mixed $default = null): mixed
    {
        return $this->config[$key] ?? $default;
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
