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
use TinyTickets\Core\AppServiceRegistry;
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
use TinyTickets\Contracts\AppModelContributorInterface;
use TinyTickets\Contracts\AppMetaContributorInterface;
use TinyTickets\Data\Json\JsonAccessGrantRepository;
use TinyTickets\Services\AccessGrantService;
use TinyTickets\Services\ProviderOperationRegistry;
use TinyTickets\Services\ProviderOperationDispatcher;
use TinyTickets\Controllers\ProviderOperationController;
use TinyTickets\Services\AppContractRegistry;
use TinyTickets\Services\AuthorizationPolicyRegistry;
use TinyTickets\Services\AuthorizationService;
use TinyTickets\Services\AppModelRegistry;
use TinyTickets\Services\CapabilityRegistry;
use TinyTickets\Services\RolePackRegistry;
use TinyTickets\Services\CapabilityRbacService;
use TinyTickets\Services\CapabilityAssignmentService;
use TinyTickets\Services\FrameworkCapabilityAssignmentResolver;
use TinyTickets\Services\TeamHierarchyService;
use TinyTickets\Services\OwnershipService;
use TinyTickets\Services\RelationResolverRegistry;
use TinyTickets\Services\RelationResolverService;
use TinyTickets\Services\Relations\TeamRelationResolver;
use TinyTickets\Services\Relations\OwnershipRelationResolver;
use TinyTickets\Services\Relations\SharingRelationResolver;
use TinyTickets\Services\Relations\AclRelationResolver;
use TinyTickets\Services\Relations\RoleSlotRelationResolver;
use TinyTickets\Services\AttributeRegistry;
use TinyTickets\Services\ContextProviderRegistry;
use TinyTickets\Services\EvaluationContextService;
use TinyTickets\Services\PolicyConditionEvaluator;
use TinyTickets\Services\PolicyEvaluationService;
use TinyTickets\Services\RoleSlotService;
use TinyTickets\Services\ObjectContextLoaderRegistry;
use TinyTickets\Services\AppModelRouteCompiler;
use TinyTickets\Services\AppModelRecordStore;
use TinyTickets\Services\AppModelQueryCompiler;
use TinyTickets\Services\AppModelInputValidator;
use TinyTickets\Services\AppModelIdempotencyService;
use TinyTickets\Services\AppModelMethodHandlerRegistry;
use TinyTickets\Services\AppModelMethodRuntime;
use TinyTickets\Services\InvalidationSignalService;
use TinyTickets\Services\Context\TenantContextProvider;
use TinyTickets\Services\Context\PrincipalContextProvider;
use TinyTickets\Services\Context\TeamContextProvider;
use TinyTickets\Services\Context\AppEnablementContextProvider;
use TinyTickets\Services\Context\ObjectContextProvider;
use TinyTickets\Services\Context\OperationContextProvider;
use TinyTickets\Services\Context\WorkflowContextProvider;
use TinyTickets\Services\Context\EnvironmentContextProvider;
use TinyTickets\Services\EffectiveAccessService;
use TinyTickets\Services\AccessCacheService;
use TinyTickets\Services\InMemoryAccessCache;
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
use TinyTickets\Governance\Audit\DomainEventAuditSource;
use TinyTickets\Services\DomainEventPipeline;
use TinyTickets\Services\ScopedResourceService;
use TinyTickets\Services\AppSettingsService;
use TinyTickets\Resources\ScopedResourceRegistry;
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
use TinyTickets\Services\SkywriterPlanJobHandler;
use TinyTickets\Services\SkywriterObservabilityJobHandler;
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
    public TenantStorageRouter $platformStore;
    public StorageCapabilitiesDTO $storageCapabilities;
    public ?string $sharedBlobRoot = null;
    public \TinyTickets\Services\HaRuntimeService $haRuntime;
    public FormRegistry $forms;
    public ModuleRegistry $modules;
    public AppRuntimeRegistry $appRuntime;
    public PluginCatalog $pluginCatalog;
    public AuthorizationPolicyRegistry $authorizationPolicies;
    public AuthorizationService $authorization;
    public AppModelRegistry $appModels;
    public CapabilityRegistry $capabilityRegistry;
    public RolePackRegistry $rolePackRegistry;
    public CapabilityRbacService $capabilityRbac;
    public CapabilityAssignmentService $capabilityAssignments;
    public FrameworkCapabilityAssignmentResolver $frameworkCapabilityAssignments;
    public TeamHierarchyService $teamHierarchy;
    public OwnershipService $ownership;
    public RelationResolverRegistry $relationResolvers;
    public RelationResolverService $relations;
    public JsonAccessGrantRepository $accessGrantsRepo;
    public AttributeRegistry $attributeRegistry;
    public ObjectContextLoaderRegistry $objectContextLoaders;
    public ContextProviderRegistry $contextProviders;
    public EvaluationContextService $evaluationContexts;
    public PolicyConditionEvaluator $policyConditionEvaluator;
    public RoleSlotService $roleSlots;
    public PolicyEvaluationService $policyEvaluation;
    public InvalidationSignalService $invalidations;
    public InMemoryAccessCache $accessCache;
    public AccessCacheService $accessCacheService;
    public AppModelMethodHandlerRegistry $methodHandlers;
    public AppModelRecordStore $appModelRecordStore;
    public AppModelQueryCompiler $appModelQueryCompiler;
    public AppModelInputValidator $appModelInputValidator;
    public AppModelIdempotencyService $appModelIdempotency;
    public AppModelRouteCompiler $appModelRouteCompiler;
    public AppModelMethodRuntime $appModelRuntime;
    public EffectiveAccessService $effectiveAccess;
    public FieldAccessService $fieldAccess;
    public bool $readOnly;
    public string $baseUrl;
    public string $basePath;
    private Router $router;
    /** @var array<string,true> */
    private array $registeredModelRouteKeys = [];
    private array $config;
    private AppServiceRegistry $serviceRegistry;
    /** @var array{origin:?string,cors:bool,preflight:bool}|null */
    private ?array $httpOriginContext = null;

    public function services(): AppServiceRegistry
    {
        return $this->serviceRegistry;
    }

    public function registerService(string $id, mixed $value, array $dependencies = []): void
    {
        $this->serviceRegistry->register($id, $value, $dependencies);
    }

    public function registerServiceFactory(string $id, callable $factory, array $dependencies = []): void
    {
        $this->serviceRegistry->factory($id, $factory, $dependencies);
    }

    public function __set(string $name, mixed $value): void
    {
        $this->serviceRegistry->register($name, $value);
    }

    public function __get(string $name): mixed
    {
        return $this->serviceRegistry->get($name);
    }

    public function __isset(string $name): bool
    {
        return $this->serviceRegistry->has($name);
    }

    public function __construct(array $config)
    {
        $this->config = $config;
        $this->serviceRegistry = new AppServiceRegistry();
        $this->appContracts = new AppContractRegistry();
        $configDir = (string) $config['config_dir'];
        $dataDir = (string) $config['data_dir'];
        $this->basePath = self::normalizeBasePath((string) ($config['base_path'] ?? ''));
        $baseUrl = (string) ($config['app_url'] ?? '');
        if ($baseUrl === '') {
            $baseUrl = self::detectBaseUrl($this->basePath);
        }
        $this->baseUrl = $baseUrl;
        $this->readOnly = (bool) ($config['read_only'] ?? false);
        $this->itsm = ItsmConfig::fromDirectory($configDir . '/itsm');
        $this->authorizationPolicies = new AuthorizationPolicyRegistry($this->itsm);
        $this->authorization = new AuthorizationService($this->authorizationPolicies);
        $this->fieldAccess = new FieldAccessService($this->itsm, $this->authorization);
        $this->scopedResources = new ScopedResourceRegistry();
        $this->scopedResourceService = new ScopedResourceService($this->authorization, $this->scopedResources);
        $this->forms = FormRegistry::fromDirectory($configDir . '/forms');
        $haConfig = is_array($config['ha'] ?? null) ? $config['ha'] : [];
        $this->sharedBlobRoot = self::resolveSharedBlobRoot($haConfig, $dataDir);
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
        $this->providerOperations = new ProviderOperationRegistry();
        foreach ($this->appRuntime->all() as $provider) {
            foreach ($provider->operations() as $operation) {
                if (!$operation instanceof \TinyTickets\Apps\AppProviderOperation) {
                    throw new \RuntimeException('Provider ' . $provider->appId() . ' returned an invalid provider operation descriptor.');
                }
                $this->providerOperations->register($operation);
            }
        }
        foreach ($this->appRuntime->all() as $provider) {
            foreach ($provider->serviceDefinitions() as $serviceId => $definition) {
                if (!is_array($definition) || !isset($definition['factory']) || !is_callable($definition['factory'])) {
                    throw new \RuntimeException('Invalid service definition from provider ' . $provider->appId() . ': ' . $serviceId);
                }
                $this->serviceRegistry->factory((string) $serviceId, $definition['factory'], is_array($definition['dependencies'] ?? null) ? array_values(array_map('strval', $definition['dependencies'])) : []);
            }
        }
        // Control plane: local JSON by default; in HA mode a shared PostgreSQL
        // control-plane store (tenants, secrets, throttles, platform jobs,
        // control documents) is used behind PlatformControlClientInterface.
        $controlStore = new JsonFileStore($dataDir, $this->readOnly);
        $controlConnection = null;
        $controlClient = null;
        $haEnabled = (bool) ($haConfig['enabled'] ?? false);
        $controlPlaneMode = strtolower(trim((string) ($haConfig['control_plane'] ?? 'local')));
        if ($haEnabled && $controlPlaneMode === 'postgres') {
            try {
                $pgConfig = is_array($haConfig['postgres'] ?? null) ? $haConfig['postgres'] : [];
                $controlConnection = PostgresConnection::fromConfig(
                    self::controlPostgresConfig($pgConfig),
                    $this->readOnly,
                    self::haPostgresOptions($haConfig)
                );
                $controlStore = new PostgresDocumentStore($dataDir, $controlConnection);
                $controlClient = new PostgresPlatformControlClient($controlStore);
            } catch (\Throwable) {
                $controlConnection = null;
                $controlClient = null;
                $controlStore = new JsonFileStore($dataDir, $this->readOnly);
            }
        }
        $this->store = new TenantStorageRouter($dataDir, $controlStore, $config, $this->readOnly, $this->appRuntime);
        $this->platformStore = $this->store;
        $this->storageCapabilities = $this->store->capabilities();
        $sessionStoreMode = strtolower(trim((string) ($haConfig['session_store'] ?? 'native')));
        if ($haEnabled && in_array($sessionStoreMode, ['shared', 'database', 'postgres', 'db'], true)) {
            $this->session->useSharedHandler(new \TinyTickets\Core\SharedSessionHandler(
                $controlStore,
                max(60, (int) ($config['session']['lifetime'] ?? 43200))
            ));
        }

        // --- Kernel repositories (identity, admin, mail, workflow primitives) ---
        $this->usersRepo = new JsonUserRepository($this->store);
        $this->attachmentsRepo = new JsonAttachmentRepository($this->store);
        $this->tenantQuotas = new TenantQuotaService($this->store, $this->itsm, $this->usersRepo, $this->attachmentsRepo, $this->authorization);
        $this->attachmentStorage = new AttachmentStorage($this->store->directory(), $this->store, $this->sharedBlobRoot);
        $this->attachmentAudit = new AttachmentAuditService($this->store, $this->authorization);
        $this->attachmentScanner = new AttachmentScannerService($this->itsm, is_array($config['attachment_scanner'] ?? null) ? $config['attachment_scanner'] : null);
        $this->attachmentMaintenance = new AttachmentMaintenanceService($this->attachmentsRepo, $this->attachmentStorage, $this->attachmentAudit);
        $this->archiveStore = new JsonArchiveStore($this->store);
        $this->tenantsRepo = $controlClient ?? new JsonTenantRepository($this->store);
        $this->tenantResolver = new TenantResolver($this->tenantsRepo);
        $this->platformControl = $this->tenantsRepo;
        $controlProbe = isset($haConfig['control_probe']) && is_callable($haConfig['control_probe']) ? $haConfig['control_probe'] : null;
        $this->haRuntime = new \TinyTickets\Services\HaRuntimeService(
            $config,
            $this->store,
            $this->tenantsRepo,
            $this->usersRepo,
            $controlConnection,
            $controlProbe
        );
        $this->groupsRepo = new JsonGroupRepository($this->store);
        $this->accessGrantsRepo = new JsonAccessGrantRepository($this->store);
        $this->teamHierarchy = new TeamHierarchyService($this->groupsRepo, $this->usersRepo);
        $this->ownership = new OwnershipService($this->teamHierarchy);
        $this->relationResolvers = new RelationResolverRegistry();
        $this->relationResolvers->register(new TeamRelationResolver($this->groupsRepo, $this->usersRepo, $this->teamHierarchy, 'membership'));
        $this->relationResolvers->register(new TeamRelationResolver($this->groupsRepo, $this->usersRepo, $this->teamHierarchy, 'teams'));
        $this->relationResolvers->register(new OwnershipRelationResolver());
        $this->relationResolvers->register(new SharingRelationResolver());
        $this->relationResolvers->register(new RoleSlotRelationResolver());
        $this->relationResolvers->register(new AclRelationResolver($this->accessGrantsRepo));
        $this->relations = new RelationResolverService($this->relationResolvers);
        $this->scopedResourceService->setTeamHierarchy($this->teamHierarchy);
        $this->scopedResourceService->setOwnership($this->ownership);
        $this->scopedResourceService->setRelations($this->relations);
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
        $this->domainAuditService = new \TinyTickets\Services\DomainAuditService($this->store, $this->readOnly);
        $this->domainEvents = new DomainEventPipeline($this->appEvents, $this->userNotifications, $this->domainAuditService, $this->usersRepo, $this->itsm, $this->readOnly);
        $this->domainEventPipeline = $this->domainEvents;
        $this->domainEventRegistry = $this->domainEvents;
        $this->appSettings = new AppSettingsService($this->store, $this->usersRepo, $this->authorization, $this->domainAuditService, $this->readOnly);
        foreach ($this->appRuntime->all() as $provider) {
            foreach ($provider->scopedResources() as $resourceDefinition) {
                $this->scopedResources->register($resourceDefinition);
            }
        }
        foreach ($this->appRuntime->all() as $provider) {
            $definitions = $provider->domainEvents();
            if ($definitions !== []) {
                $this->domainEvents->registerDefinitions($definitions);
            }
        }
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
        $this->workspacePlugins = new WorkspacePluginService($this->store, $this->appContracts->optional('scope_crepe.references'), $this->appContracts->optional('doc_drawer.references'), $this->pluginCatalog->byId(), $this->authorization);
        $this->dataAdminRegistry = new DataAdminRegistry($this->workspacePlugins, $this->authorization);
        $this->dataListService = new DataListService($this->dataListsRepo, $this->dataAdminRegistry);
        foreach ($this->appRuntime->all() as $provider) {
            $provider->registerSupportServices($this);
        }
        $this->notificationSettingsService = new NotificationSettingsService($this->store, $this->mailQueuesRepo, $this->groupsRepo, $this->authorization);
        $this->appGrants = new AppGrantService($this->store, $this->pluginCatalog, $this->usersRepo, $this->readOnly, $this->authorization, $this->workspacePlugins, $this->providerOperations);
        $this->appCredentials = new AppCredentialService($this->store, $this->pluginCatalog, $this->usersRepo, $this->appGrants, $this->readOnly, $this->authorization);
        $this->providerEndpoints = new RemoteProviderEndpointService($this->store, $this->pluginCatalog, $this->usersRepo, $this->appGrants, $this->authorization);
        $federationTransport = isset($config['federation_transport']) && $config['federation_transport'] instanceof HttpTransportInterface
            ? $config['federation_transport']
            : null;
        $this->federationPeers = new \TinyTickets\Services\FederationPeerService(
            $this->store,
            $this->pluginCatalog,
            $this->usersRepo,
            $this->appGrants,
            $this->appCredentials,
            $this->workspacePlugins,
            $this->authorization,
            $this->itsm,
            $this->providerOperations,
            $this->baseUrl,
            $federationTransport
        );
        $this->providerIdempotency = new \TinyTickets\Services\ProviderIdempotencyService($this->store, $this->itsm);
        $this->providerOperationDispatcher = new ProviderOperationDispatcher($this->providerOperations, $this->appGrants, $this->federationPeers);
        $this->externalReferences = new \TinyTickets\Services\ExternalReferenceService(
            $this->store,
            $this->authorization,
            $this->appGrants,
            $this->appContracts->optional('tiny_tickets.references'),
            $this->appContracts->optional('scope_crepe.references'),
            $this->itsm,
            $this->federationPeers
        );
        $appTokenTtl = (int) ($config['app_token_ttl'] ?? 300);
        if ($appTokenTtl < 1 || $appTokenTtl > 3600) {
            $appTokenTtl = 300;
        }
        $this->appTokens = new AppTokenService($this->usersRepo, $this->pluginCatalog, $this->appGrants, $this->workspacePlugins, $appTokenTtl, $this->appCredentials, $this->authorization, $this->providerOperations, $this->federationPeers);
        $this->appContexts = new AppContextService($this->store, $this->pluginCatalog, $this->workspacePlugins, $this->appGrants);
        $this->appProviders = new AppProviderRegistry();
        foreach ($this->providerOperations->providerIds() as $providerId) {
            $this->appProviders->register($providerId, function (AuthContextDTO $ctx, string $operation, array $params) use ($providerId): array {
                $calling = isset($params['callingApp']) && is_string($params['callingApp']) && $params['callingApp'] !== ''
                    ? $params['callingApp']
                    : null;
                unset($params['callingApp']);
                return $this->providerOperationDispatcher->dispatchLocal($this, $ctx, $providerId, $operation, $params, $calling);
            });
        }

        // --- Domain infrastructure ------------------------------------------
        $this->privacy = new PrivacyService($this->usersRepo, $this->appContracts->optional('tiny_tickets.references'), $this->store);
        $this->notifications = new NotificationService(
            $this->outboxRepo,
            $this->privacy,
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
        $this->standaloneDeployments = new \TinyTickets\Services\StandaloneDeploymentService(
            $this->pluginCatalog,
            $this->workspacePlugins,
            $this->authSecurity,
            $this->providerOperations,
            $this->appGrants,
            rtrim($this->baseUrl, '/'),
            $this->itsm->get('federation', []) ?? [],
            $appTokenTtl,
            max(60, min(2592000, (int) ($config['standalone_refresh_ttl'] ?? 28800))),
            max(30, min(600, (int) ($config['standalone_code_ttl'] ?? 120)))
        );
        $this->platformService = new PlatformService($this->pluginCatalog, $this->workspacePlugins, $this->store, $this->directoriesRepo, $this->appGrants, $this->appCredentials, $this->usersRepo, $this->authorization, $this->providerEndpoints, $this->federationPeers, $this->standaloneDeployments, $this->haRuntime);
        $this->scimService = new ScimService($this->usersRepo, $this->groupsRepo, $this->itsm, $this->authSecurity, $this->tenantQuotas);
        $this->archiveService = new ArchiveService($this->store);
        $coldArchiveDir = trim((string) ($config['cold_archive_dir'] ?? ''));
        if ($coldArchiveDir === '') {
            $coldArchiveDir = dirname($dataDir) . '/' . basename($dataDir) . '-cold-archive';
        }
        if ($this->sharedBlobRoot !== null) {
            $this->coldArchiveProvider = new LocalColdArchiveProvider($this->sharedBlobRoot . '/cold_archive');
        } else {
            $this->coldArchiveProvider = new LocalColdArchiveProvider($coldArchiveDir, fn (string $tenantId): ?string => $this->store->tenantColdArchiveDirectory($tenantId));
        }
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
        $this->standaloneAuth = new \TinyTickets\Services\StandaloneAuthService(
            $this->store,
            $this->usersRepo,
            $this->tenantsRepo,
            $this->appTokens,
            $this->workspacePlugins,
            $this->pluginCatalog,
            $this->appGrants,
            $this->standaloneDeployments,
            $this->oidc,
            $this->auth,
            $this->authSecurity,
            max(60, min(2592000, (int) ($config['standalone_refresh_ttl'] ?? 28800))),
            max(30, min(600, (int) ($config['standalone_code_ttl'] ?? 120))),
            $this->readOnly
        );
        $this->identityFederation = new \TinyTickets\Services\IdentityFederationService(
            $this->store,
            $this->authSecurity,
            $this->oidc,
            $this->usersRepo,
            $this->tenantsRepo,
            $this->appTokens,
            $this->auth,
            $this->appGrants,
            $this->pluginCatalog,
            $this->workspacePlugins,
            $this->federationPeers,
            $this->readOnly
        );
        $this->mailQueueService = new MailQueueService($this->mailQueuesRepo, $this->authorization);
        $this->supportQueueService = new SupportQueueService($this->groupsRepo, $this->mailQueuesRepo, $this->usersRepo, $this->notificationSettingsService, $this->itsm);
        $this->mailAgentService = new MailAgentService($this->outboxRepo, $this->mailQueuesRepo, $this->appContracts->optional('tiny_tickets.references'), $this->notifications, $this->store, $this->authorization);
        $this->mailAgentSetupService = new MailAgentSetupService($this->mailQueuesRepo, $this->usersRepo, $this->itsm, $this->baseUrl, $this->authorization);
        $this->jobRepository = new JsonJobRepository($this->store);
        $this->tenantDeletionService = new TenantDeletionService($this->store, $this->attachmentStorage, $this->jobRepository, $this->coldArchiveProvider, $this->appRuntime, $this->drawerStorage ?? null);
        $this->tenantService = new TenantService($this->tenantsRepo, $this->itsm, $this->mailQueuesRepo, $this->tenantDeletionService, $this->authorization, $this->usersRepo);
        $this->tenantStorageService = new TenantStorageService($this->tenantsRepo, $this->store, $this->usersRepo, $this->authorization, $this->haRuntime);
        $this->groupService = new GroupService($this->groupsRepo, $this->itsm, $this->authorization, $this->usersRepo, $this->dataListService, $this->teamHierarchy, $this->relations);
        $this->userService = new UserService($this->usersRepo, $this->groupsRepo, $this->itsm, $this->assetsRepo, $this->userDirectories, $this->customerService, $this->directoryService, $this->appContracts->optional('scope_crepe.references'), $this->appContracts->optional('doc_drawer.references'), $this->authorization, $this->tenantQuotas, $this->relations);
        $this->accessGrants = new AccessGrantService(
            $this->accessGrantsRepo,
            $this->usersRepo,
            $this->groupsRepo,
            $this->readOnly,
            null,
            $this->authorization,
            $this->relations
        );

        // --- App domain services -------------------------------------------
        foreach ($this->appRuntime->manifestProviders() as $provider) {
            $provider->registerServices($this);
        }

        foreach ($this->appRuntime->all() as $provider) {
            foreach ($provider->appSettings($this) as $settingsDefinition) {
                $this->appSettings->register($settingsDefinition);
            }
        }

        // --- Governance registration and lifecycle wiring ------------------
        $this->dataChangeService = new DataChangeService($this->store, $this->dataAdminRegistry, $this->authorization);
        $this->dataAuditService = new DataAuditService($this->store, $this->dataAdminRegistry, $this->authorization);
        $this->governanceAuditSources = new GovernanceAuditSourceRegistry();
        $this->governanceAuditSources->register(new DomainEventAuditSource($this->domainAuditService));
        $this->governanceEvidenceProviders = new GovernanceEvidenceProviderRegistry();
        foreach ($this->appRuntime->all() as $provider) {
            $provider->registerGovernance($this);
        }

        // --- Modules and routes --------------------------------------------
        $this->providerOperationController = new ProviderOperationController($this, $this->providerOperationDispatcher, $this->auth, $this->workspacePlugins, $this->pluginCatalog, $this->providerIdempotency);
        $this->modules = new ModuleRegistry();
        foreach ($this->appRuntime->all() as $provider) {
            foreach ($provider->modules() as $module) {
                if (is_string($module) && class_exists($module)) {
                    $module = new $module();
                }
                if (!$module instanceof \TinyTickets\Modules\ModuleInterface) {
                    throw new \RuntimeException('Provider ' . $provider->appId() . ' returned an invalid module.');
                }
                $this->modules->register($module);
            }
        }
        foreach ($this->appRuntime->all() as $provider) {
            if (!$provider instanceof AppModelContributorInterface) {
                continue;
            }
            $descriptor = $provider->appModel();
            if ($descriptor instanceof \TinyTickets\Model\AppModelDefinition) {
                $capabilities = array_map(static fn ($cap): string => $cap->id, array_values($descriptor->capabilities));
            } elseif (is_array($descriptor)) {
                $capabilities = [];
                foreach (is_array($descriptor['capabilities'] ?? null) ? $descriptor['capabilities'] : [] as $cap) {
                    if (is_array($cap) && is_string($cap['id'] ?? null)) {
                        $capabilities[] = $cap['id'];
                    } elseif (is_string($cap)) {
                        $capabilities[] = $cap;
                    }
                }
            } else {
                $capabilities = [];
            }
            $this->authorizationPolicies->registerPermissions($capabilities);
            $packs = $descriptor instanceof \TinyTickets\Model\AppModelDefinition
                ? $descriptor->rolePacks
                : (is_array($descriptor) && is_array($descriptor['rolePacks'] ?? null) ? $descriptor['rolePacks'] : []);
            foreach ($packs as $pack) {
                $roles = $pack instanceof \TinyTickets\Model\RolePackDefinition
                    ? $pack->roles
                    : (is_array($pack) && is_array($pack['roles'] ?? null) ? $pack['roles'] : []);
                foreach ($roles as $role) {
                    if ($role instanceof \TinyTickets\Model\RoleDefinition) {
                        $metadata = $role->metadata;
                        $permissions = array_values(array_unique(array_merge(
                            $role->capabilities,
                            is_array($metadata['authContextPermissions'] ?? null) ? $metadata['authContextPermissions'] : []
                        )));
                        $this->authorizationPolicies->registerRole([
                            'id' => $role->id,
                            'label' => $role->label,
                            'description' => $role->description,
                            'rank' => $metadata['rank'] ?? 0,
                            'color' => $metadata['color'] ?? 'secondary',
                            'platformScoped' => $metadata['platformScoped'] ?? in_array('platform', $role->allowedScopes, true),
                            'landingRoutes' => is_array($metadata['landingRoutes'] ?? null) ? $metadata['landingRoutes'] : [],
                            'permissions' => $permissions,
                        ]);
                    } elseif (is_array($role)) {
                        $metadata = is_array($role['metadata'] ?? null) ? $role['metadata'] : [];
                        $capabilities = is_array($role['capabilities'] ?? null) ? $role['capabilities'] : [];
                        $permissions = array_values(array_unique(array_merge(
                            $capabilities,
                            is_array($metadata['authContextPermissions'] ?? null) ? $metadata['authContextPermissions'] : []
                        )));
                        $this->authorizationPolicies->registerRole([
                            'id' => (string) ($role['id'] ?? ''),
                            'label' => (string) ($role['label'] ?? ($role['id'] ?? '')),
                            'description' => (string) ($role['description'] ?? ''),
                            'rank' => $metadata['rank'] ?? 0,
                            'color' => $metadata['color'] ?? 'secondary',
                            'platformScoped' => $metadata['platformScoped'] ?? in_array('platform', is_array($role['allowedScopes'] ?? null) ? $role['allowedScopes'] : [], true),
                            'landingRoutes' => is_array($metadata['landingRoutes'] ?? null) ? $metadata['landingRoutes'] : [],
                            'permissions' => $permissions,
                        ]);
                    }
                }
            }
        }
        foreach ($this->modules->all() as $module) {
            if ($module instanceof AuthorizationPolicyContributorInterface) {
                $this->authorizationPolicies->registerContributor(
                    $module,
                    $this->pluginCatalog->appForModule($module->id()) ?? 'core'
                );
            }
        }
        foreach ($this->appRuntime->all() as $provider) {
            if ($provider instanceof AuthorizationPolicyContributorInterface) {
                $this->authorizationPolicies->registerContributor($provider, $provider->appId());
            }
        }
        $this->capabilityRegistry = new CapabilityRegistry($this->itsm);
        $this->rolePackRegistry = new RolePackRegistry($this->capabilityRegistry);
        $this->capabilityRbac = new CapabilityRbacService($this->capabilityRegistry, $this->rolePackRegistry);
        $this->capabilityAssignments = new CapabilityAssignmentService($this->capabilityRegistry, $this->rolePackRegistry);
        $this->attributeRegistry = new AttributeRegistry($this->itsm);
        $this->appModels = new AppModelRegistry($this->forms, $this->authorizationPolicies, null, $this->capabilityRegistry, $this->rolePackRegistry, $this->attributeRegistry);
        foreach ($this->appRuntime->all() as $provider) {
            if ($provider instanceof \TinyTickets\Contracts\RelationResolverContributorInterface) {
                foreach ($provider->relationResolvers() as $relationResolver) {
                    if (!$relationResolver instanceof \TinyTickets\Contracts\RelationResolverInterface) {
                        throw new \RuntimeException('Provider ' . $provider->appId() . ' returned an invalid relation resolver.');
                    }
                    $this->relationResolvers->register($relationResolver);
                }
            }
            if ($provider instanceof AppModelContributorInterface) {
                $this->appModels->registerContributor($provider, $provider->appId());
            }
        }
        $this->appModels->validate();
        $this->relations->validateModels($this->appModels);
        $this->frameworkCapabilityAssignments = new FrameworkCapabilityAssignmentResolver(
            $this->capabilityAssignments,
            $this->rolePackRegistry,
            $this->usersRepo,
            array_values(array_filter($this->appRuntime->all(), static fn (object $provider): bool => $provider instanceof \TinyTickets\Contracts\CapabilityAssignmentContributorInterface))
        );
        $this->auth->setRolePackRegistry($this->rolePackRegistry);
        $this->userService->setRolePackRegistry($this->rolePackRegistry);
        $this->approvalPolicyService->setRolePackRegistry($this->rolePackRegistry);
        if (isset($this->approvalService) && method_exists($this->approvalService, 'setRolePackRegistry')) {
            $this->approvalService->setRolePackRegistry($this->rolePackRegistry);
        }
        if (isset($this->saleSailService) && method_exists($this->saleSailService, 'setRolePackRegistry')) {
            $this->saleSailService->setRolePackRegistry($this->rolePackRegistry);
        }
        $this->objectContextLoaders = new ObjectContextLoaderRegistry();
        $this->policyConditionEvaluator = new PolicyConditionEvaluator($this->attributeRegistry);
        $this->roleSlots = new RoleSlotService($this->appModels, $this->attributeRegistry, $this->policyConditionEvaluator, $this->capabilityRegistry);
        if (isset($this->prince2Service) && method_exists($this->prince2Service, 'setRoleSlotService')) {
            $this->prince2Service->setRoleSlotService($this->roleSlots);
        }
        $this->contextProviders = new ContextProviderRegistry($this->attributeRegistry, $this->appModels);
        $this->contextProviders->register(new TenantContextProvider());
        $this->contextProviders->register(new PrincipalContextProvider($this->capabilityRbac));
        $this->contextProviders->register(new AppEnablementContextProvider($this->workspacePlugins));
        $this->contextProviders->register(new EnvironmentContextProvider($this->readOnly));
        $this->contextProviders->register(new ObjectContextProvider($this->objectContextLoaders));
        $this->contextProviders->register(new TeamContextProvider($this->teamHierarchy));
        $this->contextProviders->register(new OperationContextProvider());
        $this->contextProviders->register(new WorkflowContextProvider());
        foreach ($this->appRuntime->all() as $provider) {
            if ($provider instanceof \TinyTickets\Contracts\ContextProviderContributorInterface) {
                foreach ($provider->contextProviders() as $contextProvider) {
                    if (!$contextProvider instanceof \TinyTickets\Contracts\ContextProviderInterface) {
                        throw new \RuntimeException('Provider ' . $provider->appId() . ' returned an invalid context provider.');
                    }
                    $this->contextProviders->register($contextProvider);
                }
            }
        }
        $this->evaluationContexts = new EvaluationContextService($this->contextProviders, $this->attributeRegistry, $this->domainAuditService, $this->appModels);
        $this->policyEvaluation = new PolicyEvaluationService($this->capabilityRbac, $this->attributeRegistry, $this->policyConditionEvaluator, $this->roleSlots, $this->appModels, $this->fieldAccess);
        $this->invalidations = new InvalidationSignalService();
        $this->accessCache = new InMemoryAccessCache();
        $this->accessCacheService = new AccessCacheService(
            $this->accessCache,
            $this->invalidations,
            $this->capabilityRegistry,
            $this->rolePackRegistry,
            $this->attributeRegistry,
            $this->appModels,
            $this->authorizationPolicies,
        );
        $this->relations->addInvalidationListener(function (array $signal): void {
            $tenantId = trim((string) ($signal['tenantId'] ?? ''));
            if ($tenantId === '') {
                return;
            }
            $keys = [];
            foreach (is_array($signal['dependencies'] ?? null) ? $signal['dependencies'] : [] as $dependency) {
                if (!is_string($dependency) || trim($dependency) === '') {
                    continue;
                }
                $dependency = trim($dependency);
                $keys[] = $dependency;
                if (str_starts_with($dependency, 'acl:')) {
                    $parts = explode(':', $dependency);
                    if (isset($parts[1]) && $parts[1] !== '') {
                        $keys[] = 'query:' . $parts[1];
                    }
                }
            }
            foreach (is_array($signal['relations'] ?? null) ? $signal['relations'] : [] as $relation) {
                if (is_string($relation) && trim($relation) !== '' && trim($relation) !== '*') {
                    $keys[] = 'relation:' . trim($relation);
                }
            }
            if ($keys !== []) {
                $this->invalidations->bump($tenantId, array_values(array_unique($keys)), 'relation.' . (string) ($signal['reason'] ?? 'invalidated'), [
                    'relations' => is_array($signal['relations'] ?? null) ? $signal['relations'] : [],
                ]);
            }
        });
        $this->capabilityAssignments->addInvalidationListener(function (array $result): void {
            $assignment = $result['assignment'] ?? null;
            if (!$assignment instanceof \TinyTickets\Dto\CapabilityAssignmentDTO) {
                return;
            }
            $tenantId = trim((string) ($assignment->tenantId ?? ''));
            if ($tenantId === '') {
                return;
            }
            $keys = [
                'principal:' . $assignment->principalId,
                'role:' . $assignment->roleId,
                'role_pack:' . $assignment->roleId,
                'policy:' . $assignment->roleId,
            ];
            if ($assignment->scopeId !== null && trim($assignment->scopeId) !== '') {
                $keys[] = match ($assignment->scopeType) {
                    'team', 'team_subtree' => 'team:' . $assignment->scopeId,
                    'owner', 'consuming_team' => 'ownership:' . $assignment->scopeId,
                    default => $assignment->scopeType . ':' . $assignment->scopeId,
                };
            }
            $this->invalidations->bump($tenantId, array_values(array_unique($keys)), 'capability_assignment.' . (string) ($result['event'] ?? 'updated'), [
                'assignmentId' => $assignment->id,
                'revision' => $result['version'] ?? null,
            ]);
        });
        $this->workspacePlugins->addInvalidationListener(function (array $signal): void {
            $tenantId = trim((string) ($signal['tenantId'] ?? ''));
            $keys = is_array($signal['keys'] ?? null) ? array_values(array_map('strval', $signal['keys'])) : [];
            if ($tenantId !== '' && $keys !== []) {
                $this->invalidations->bump($tenantId, $keys, 'workspace_plugin.updated', ['appId' => $signal['appId'] ?? null]);
            }
        });
        $this->methodHandlers = new AppModelMethodHandlerRegistry();
        $this->appModelRecordStore = new AppModelRecordStore($this->store);
        $this->appModelQueryCompiler = new AppModelQueryCompiler($this->attributeRegistry, $this->appModels, $this->teamHierarchy, $this->relations, $this->accessCacheService);
        $this->appModelInputValidator = new AppModelInputValidator($this->forms, $this->fieldAccess);
        $this->appModelIdempotency = new AppModelIdempotencyService($this->store);
        $approvalService = $this->serviceRegistry->has('approvalService') ? $this->serviceRegistry->get('approvalService') : null;
        $approvalRepo = $this->serviceRegistry->has('approvalsRepo') ? $this->serviceRegistry->get('approvalsRepo') : null;
        $workflowParents = $this->serviceRegistry->has('workflowParents') ? $this->serviceRegistry->get('workflowParents') : null;
        $userNotifications = $this->serviceRegistry->has('userNotificationService') ? $this->serviceRegistry->get('userNotificationService') : null;
        $usersRepo = $this->serviceRegistry->has('usersRepo') ? $this->serviceRegistry->get('usersRepo') : null;
        $domainEvents = $this->serviceRegistry->has('domainEvents') ? $this->serviceRegistry->get('domainEvents') : null;
        $domainAudit = $this->serviceRegistry->has('domainAuditService') ? $this->serviceRegistry->get('domainAuditService') : null;
        $this->appModelRuntime = new AppModelMethodRuntime(
            $this->appModels,
            $this->appModelRecordStore,
            $this->appModelQueryCompiler,
            $this->appModelInputValidator,
            $this->evaluationContexts,
            $this->policyEvaluation,
            $this->capabilityAssignments,
            $this->auth,
            $this->fieldAccess,
            $this->invalidations,
            $this->appModelIdempotency,
            $this->methodHandlers,
            $domainEvents instanceof DomainEventPipeline ? $domainEvents : null,
            $domainAudit instanceof \TinyTickets\Services\DomainAuditService ? $domainAudit : null,
            $approvalService instanceof ApprovalService ? $approvalService : null,
            $approvalRepo instanceof \TinyTickets\Contracts\ApprovalRepositoryInterface ? $approvalRepo : null,
            $workflowParents instanceof WorkflowParentService ? $workflowParents : null,
            $userNotifications instanceof UserNotificationService ? $userNotifications : null,
            $usersRepo instanceof \TinyTickets\Contracts\UserRepositoryInterface ? $usersRepo : null,
            $this->readOnly,
            assignmentProvider: fn (\TinyTickets\Model\EvaluationContext $context): array => $this->frameworkCapabilityAssignments->resolve($context),
            plugins: $this->workspacePlugins,
            cache: $this->accessCacheService,
        );
        $this->appModelRouteCompiler = new AppModelRouteCompiler($this->appModels);
        $this->effectiveAccess = new EffectiveAccessService(
            $this->appModels,
            $this->appModelRecordStore,
            $this->appModelRuntime,
            $this->appModelQueryCompiler,
            $this->evaluationContexts,
            $this->workspacePlugins,
            $this->invalidations,
            $this->accessCacheService,
            $this->fieldAccess,
            $this->domainAuditService,
        );
        foreach ($this->modules->all() as $module) {
            if ($module instanceof DataAdminContributorInterface) {
                $this->dataAdminRegistry->registerContribution(
                    $module->id(),
                    $this->pluginCatalog->appForModule($module->id()),
                    $module->contributeDataAdmin($this)
                );
            }
        }
        foreach ($this->appRuntime->all() as $provider) {
            if ($provider instanceof DataAdminContributorInterface) {
                $this->dataAdminRegistry->registerContribution(
                    $provider->appId(),
                    $provider->appId(),
                    $provider->contributeDataAdmin($this)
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
            function (AuthContextDTO $ctx, array $meta): array {
                $meta = $this->modules->contributeMeta($ctx, $meta, $this);
                foreach ($this->appRuntime->all() as $provider) {
                    if ($provider instanceof AppMetaContributorInterface) {
                        $meta = $provider->contributeMeta($ctx, $meta, $this);
                    }
                }
                return $this->workspacePlugins->contributeMeta($ctx, $meta, $this);
            },
            $this->authorization,
            $this->fieldAccess,
            $this->rolePackRegistry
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
        if (isset($this->skywriterPlanService) && $this->skywriterPlanService instanceof \TinyTickets\Services\SkywriterPlanService) {
            $this->jobHandlers->register(new SkywriterPlanJobHandler($this->skywriterPlanService));
        }
        if (isset($this->skywriterObservabilityService) && $this->skywriterObservabilityService instanceof \TinyTickets\Services\SkywriterObservabilityService) {
            $this->jobHandlers->register(new SkywriterObservabilityJobHandler($this->skywriterObservabilityService));
        }
        $this->jobService = new JobService($this->jobRepository, $this->jobHandlers, $this->tenantsRepo);
        $this->webhooks->setJobService($this->jobService);
        $this->reportSubscriptions->setJobService($this->jobService);
        if (isset($this->skywriterPlanService) && $this->skywriterPlanService instanceof \TinyTickets\Services\SkywriterPlanService) {
            $this->skywriterPlanService->setJobService($this->jobService);
        }
        if (isset($this->skywriterObservabilityService) && $this->skywriterObservabilityService instanceof \TinyTickets\Services\SkywriterObservabilityService) {
            $this->skywriterObservabilityService->setJobService($this->jobService);
        }
        $this->tenantTransferService = new TenantTransferService($this);
        $this->tenantBackupService = new TenantBackupService($this->tenantTransferService, $this->tenantService, $this->tenantStorageService);
        $this->demoSeeder = new DemoSeeder($this);

        $this->serviceRegistry->validate();
        $router = new Router();
        $this->modules->registerRoutes($router, $this);
        $this->router = $router;
        $this->registerModelRoutes();
    }

    /** Register a schema-versioned AppModel after composition and bind its generated routes. */
    public function registerAppModel(\TinyTickets\Model\AppModelDefinition|array $descriptor, string $source = 'descriptor', ?string $defaultAppId = null): void
    {
        $this->appModels->registerDescriptor($descriptor, $source, $defaultAppId);
        $this->appModels->validate();
        $this->relations->validateModels($this->appModels);
        $this->frameworkCapabilityAssignments = new FrameworkCapabilityAssignmentResolver(
            $this->capabilityAssignments,
            $this->rolePackRegistry,
            $this->usersRepo,
            array_values(array_filter($this->appRuntime->all(), static fn (object $provider): bool => $provider instanceof \TinyTickets\Contracts\CapabilityAssignmentContributorInterface))
        );
        $this->auth->setRolePackRegistry($this->rolePackRegistry);
        $this->userService->setRolePackRegistry($this->rolePackRegistry);
        $this->approvalPolicyService->setRolePackRegistry($this->rolePackRegistry);
        if (isset($this->approvalService) && method_exists($this->approvalService, 'setRolePackRegistry')) {
            $this->approvalService->setRolePackRegistry($this->rolePackRegistry);
        }
        if (isset($this->saleSailService) && method_exists($this->saleSailService, 'setRolePackRegistry')) {
            $this->saleSailService->setRolePackRegistry($this->rolePackRegistry);
        }
        $this->registerModelRoutes();
    }

    private function registerModelRoutes(): void
    {
        foreach ($this->appModelRouteCompiler->methodEntries() as $entry) {
            $method = $entry['method'];
            $key = $method->httpMethod . ' ' . $method->path;
            if (isset($this->registeredModelRouteKeys[$key])) {
                continue;
            }
            if ($this->router->has($method->httpMethod, $method->path)) {
                throw new \RuntimeException('Duplicate AppModel route ' . $key . ' for app ' . $entry['appId'] . '.');
            }
            $this->registeredModelRouteKeys[$key] = true;
            $this->router->add($method->httpMethod, $method->path, function (Request $request, array $params = []) use ($entry): Response {
                return $this->appModelRuntime->dispatchMethod($entry['model'], $entry['object'], $entry['method'], $request, $params);
            });
        }
        foreach ($this->appModelRouteCompiler->explicitEntries() as $entry) {
            $definition = $entry['definition'];
            $key = $definition->httpMethod . ' ' . $definition->path;
            if (isset($this->registeredModelRouteKeys[$key])) {
                continue;
            }
            if ($this->router->has($definition->httpMethod, $definition->path)) {
                throw new \RuntimeException('Duplicate AppModel route ' . $key . ' for app ' . $entry['appId'] . '.');
            }
            $this->registeredModelRouteKeys[$key] = true;
            $this->router->add($definition->httpMethod, $definition->path, function (Request $request, array $params = []) use ($entry): Response {
                return $this->appModelRuntime->dispatchExplicit($entry, $request, $params);
            });
        }
    }

    public function handle(Request $request): Response
    {
        $this->httpOriginContext = null;
        $this->accessCacheService->beginRequest();
        try {
            $pathTenant = $this->tenantResolver->pathTenant($request);
            if ($pathTenant !== null) {
                $request = $request->withPath($pathTenant['path'], $pathTenant['slug']);
            }
            if ($this->haRuntime->enabled() && !in_array($request->path, ['/api/health', '/api/health/live', '/api/health/ready'], true)) {
                $this->haRuntime->assertReady();
            }
            $this->httpOriginContext = $this->resolveHttpOrigin($request);
            if (strtoupper($request->method) === 'OPTIONS') {
                return $this->finalize($this->preflightResponse($request));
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
                        || str_starts_with($request->path, '/api/apps/')
                        || str_starts_with($request->path, '/api/provider/')
                        || $this->providerOperations->allowsActorlessPath($request->path);
                    if (!$actorlessPathAllowed) {
                        throw HttpException::forbidden('Actorless provider credentials may only call declared provider endpoints.', 'actorless_forbidden');
                    }
                }
            }

            $publicTokenPost = $request->method === 'POST'
                && (preg_match('#^/api/feedback/[^/]+$#', $request->path) === 1
                    || $request->path === '/api/platform/app-tokens/client-credentials'
                    || $request->path === '/api/auth/standalone/token'
                    || $request->path === '/api/auth/standalone/refresh'
                    || $request->path === '/api/auth/standalone/revoke'
                    || $request->path === '/api/auth/identity/exchange'
                    || $request->path === '/api/auth/password/forgot'
                    || $request->path === '/api/auth/password/reset'
                    || $request->path === '/api/auth/invite/accept'
                    || $request->path === '/api/auth/mfa/verify'
                    || $request->path === '/api/privacy/requests'
                    || $request->path === '/api/privacy/requests/verify'
                    || $request->path === '/api/privacy/unsubscribe'
                    || preg_match('#^/api/public/knowledge-feedback/[^/]+$#', $request->path) === 1);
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
                if ($ctx !== null && $ctx->user?->hasRole('core:delegated_admin') === true) {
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
        } finally {
            $this->accessCacheService->endRequest();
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

    /** @return array{origin:?string,cors:bool,preflight:bool} */
    private function resolveHttpOrigin(Request $request): array
    {
        $origin = $this->standaloneDeployments->requestOrigin($request);
        if ($origin === null) {
            return ['origin' => null, 'cors' => false, 'preflight' => false];
        }
        if ($origin === 'invalid' || $origin === 'null') {
            throw new HttpException(403, 'origin_not_allowed', 'The request origin is not allowed for this installation.', ['origin' => $origin]);
        }
        if ($this->standaloneDeployments->isSameOrigin($request)) {
            return ['origin' => $origin, 'cors' => false, 'preflight' => false];
        }
        if (!$this->standaloneDeployments->isOriginAllowed($origin)) {
            throw new HttpException(403, 'origin_not_allowed', 'The request origin is not allowed for this installation.', ['origin' => $origin]);
        }
        if (!$this->standaloneDeployments->isCrossOriginPathAllowed($request->path)) {
            throw new HttpException(403, 'origin_not_allowed', 'Cross-origin browser requests are only allowed for standalone deployment and provider API endpoints.', ['origin' => $origin]);
        }
        $preflight = strtoupper($request->method) === 'OPTIONS';
        return ['origin' => $origin, 'cors' => true, 'preflight' => $preflight];
    }

    private function preflightResponse(Request $request): Response
    {
        $context = $this->httpOriginContext;
        if ($context === null || !$context['cors'] || $context['origin'] === null) {
            throw new HttpException(403, 'origin_not_allowed', 'Cross-origin preflight requests require a registered standalone app origin.', []);
        }
        if (!$this->standaloneDeployments->isCrossOriginPathAllowed($request->path)) {
            throw new HttpException(403, 'origin_not_allowed', 'Cross-origin browser requests are only allowed for standalone deployment and provider API endpoints.', ['origin' => $context['origin']]);
        }
        return Response::noContent();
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
            ['GET', '/api/health/live'],
            ['GET', '/api/health/ready'],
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
        $origin = $this->httpOriginContext['origin'] ?? null;
        $cors = (bool) ($this->httpOriginContext['cors'] ?? false);
        if ($origin !== null && $origin !== '' && $cors) {
            $response->withHeader('Access-Control-Allow-Origin', $origin);
            $response->withHeader('Vary', 'Origin');
            $response->withHeader('Access-Control-Expose-Headers', 'X-Correlation-Id, X-Provider-Api-Version, X-Tiny-Tickets-Provider-API, X-Idempotency-Key, Idempotent-Replayed, Retry-After');
            $response->withHeader('Cross-Origin-Resource-Policy', 'cross-origin');
            if (!empty($this->httpOriginContext['preflight'])) {
                $response->withHeader('Access-Control-Allow-Methods', 'GET, POST, PUT, PATCH, DELETE, OPTIONS');
                $response->withHeader('Access-Control-Allow-Headers', 'Accept, Authorization, Content-Type, X-CSRF-Token, X-Tiny-Tickets-App, X-Tiny-Tickets-Provider-API, X-Correlation-Id, X-Idempotency-Key, If-Match, X-Federation-Install-Id, X-Federation-Peer-Id');
                $response->withHeader('Access-Control-Max-Age', '600');
            }
        }
        $response->withHeader('X-Content-Type-Options', 'nosniff');
        $response->withHeader('X-Frame-Options', 'DENY');
        $response->withHeader('Referrer-Policy', 'no-referrer');
        $response->withHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
        $response->withHeader('Cross-Origin-Opener-Policy', 'same-origin');
        if (!isset($response->headers['Cache-Control']) && !isset($response->headers['cache-control'])) {
            $response->withHeader('Cache-Control', 'no-store');
        }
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

    /** @param array<string, mixed> $ha */
    private static function resolveSharedBlobRoot(array $ha, string $dataDir): ?string
    {
        $raw = trim((string) ($ha['shared_blob_root'] ?? ''));
        if ($raw === '' || strtolower(trim((string) ($ha['blob_store'] ?? 'local'))) === 'local') {
            return null;
        }
        if (str_starts_with($raw, '/') || preg_match('#^[A-Za-z]:[\\\\/]#', $raw) === 1) {
            return rtrim($raw, '/');
        }
        return rtrim($dataDir, '/') . '/' . ltrim($raw, '/');
    }

    /** @param array<string, mixed> $pg */
    private static function controlPostgresConfig(array $pg): array
    {
        return [
            'postgres_dsn' => trim((string) ($pg['dsn'] ?? '')),
            'postgres_host' => trim((string) ($pg['host'] ?? '127.0.0.1')) ?: '127.0.0.1',
            'postgres_port' => (int) ($pg['port'] ?? 5432),
            'postgres_dbname' => trim((string) ($pg['dbname'] ?? 'tiny_tickets')),
            'postgres_user' => trim((string) ($pg['user'] ?? '')),
            'postgres_password' => (string) ($pg['password'] ?? ''),
            'postgres_sslmode' => trim((string) ($pg['sslmode'] ?? 'prefer')) ?: 'prefer',
        ];
    }

    /** @param array<string, mixed> $ha @return array<string, mixed> */
    private static function haPostgresOptions(array $ha): array
    {
        $pg = is_array($ha['postgres'] ?? null) ? $ha['postgres'] : [];
        return [
            'isolationLevel' => (string) ($pg['isolation_level'] ?? 'serializable'),
            'retryAttempts' => max(1, min(10, (int) ($pg['retry_attempts'] ?? 4))),
            'retryBackoffMs' => max(0, min(5000, (int) ($pg['retry_backoff_ms'] ?? 100))),
            'connectAttempts' => max(1, min(10, (int) ($pg['connect_attempts'] ?? 3))),
            'connectBackoffMs' => max(0, min(5000, (int) ($pg['connect_backoff_ms'] ?? 200))),
            'statementTimeoutMs' => max(0, min(600000, (int) ($pg['statement_timeout_ms'] ?? 30000))),
            'lockTimeoutMs' => max(0, min(600000, (int) ($pg['lock_timeout_ms'] ?? 10000))),
            'idleInTransactionTimeoutMs' => max(0, min(600000, (int) ($pg['idle_in_transaction_timeout_ms'] ?? 60000))),
            'autoMigrate' => (bool) ($ha['auto_migrate'] ?? $pg['auto_migrate'] ?? false),
        ];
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
