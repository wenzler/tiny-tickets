<?php

declare(strict_types=1);

namespace TinyTickets;

use TinyTickets\Auth\AuthManager;
use TinyTickets\Auth\BasicAuthProvider;
use TinyTickets\Auth\CredentialVerifier;
use TinyTickets\Auth\LdapUserDirectoryProvider;
use TinyTickets\Auth\LocalUserDirectoryProvider;
use TinyTickets\Auth\UserDirectoryManager;
use TinyTickets\Controllers\AssetController;
use TinyTickets\Controllers\AuthController;
use TinyTickets\Controllers\CategoryController;
use TinyTickets\Controllers\ChangeController;
use TinyTickets\Controllers\GroupController;
use TinyTickets\Controllers\KnowledgeController;
use TinyTickets\Controllers\MailAgentController;
use TinyTickets\Controllers\MailQueueController;
use TinyTickets\Controllers\TenantDirectoryController;
use TinyTickets\Controllers\MetaController;
use TinyTickets\Controllers\NotificationController;
use TinyTickets\Controllers\ProblemController;
use TinyTickets\Controllers\ReportingController;
use TinyTickets\Controllers\ServiceRequestController;
use TinyTickets\Controllers\SlaLevelController;
use TinyTickets\Controllers\PrivacyController;
use TinyTickets\Controllers\RoutingRuleController;
use TinyTickets\Controllers\SetupController;
use TinyTickets\Controllers\TenantController;
use TinyTickets\Controllers\TicketController;
use TinyTickets\Controllers\UserController;
use TinyTickets\Core\HttpException;
use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Core\Router;
use TinyTickets\Core\Session;
use TinyTickets\Data\Json\JsonAssetRepository;
use TinyTickets\Data\Json\JsonCategoryRepository;
use TinyTickets\Data\Json\JsonChangeRepository;
use TinyTickets\Data\Json\JsonFileStore;
use TinyTickets\Data\Json\JsonGroupRepository;
use TinyTickets\Data\Json\JsonKnowledgeRepository;
use TinyTickets\Data\Json\JsonMailQueueRepository;
use TinyTickets\Data\Json\JsonOutboxRepository;
use TinyTickets\Data\Json\JsonProblemRepository;
use TinyTickets\Data\Json\JsonRoutingRuleRepository;
use TinyTickets\Data\Json\JsonServiceRequestRepository;
use TinyTickets\Data\Json\JsonSlaLevelRepository;
use TinyTickets\Data\Json\JsonSequenceRepository;
use TinyTickets\Data\Json\JsonTenantRepository;
use TinyTickets\Data\Json\JsonTenantDirectoryRepository;
use TinyTickets\Data\Json\JsonTicketRepository;
use TinyTickets\Data\Json\JsonUserRepository;
use TinyTickets\Routing\RoutingEngine;
use TinyTickets\Services\AssetService;
use TinyTickets\Services\AuthService;
use TinyTickets\Services\CategoryService;
use TinyTickets\Services\ChangeService;
use TinyTickets\Services\DirectoryService;
use TinyTickets\Services\MailAgentService;
use TinyTickets\Services\MailQueueService;
use TinyTickets\Services\GroupService;
use TinyTickets\Services\KnowledgeService;
use TinyTickets\Services\LoginThrottle;
use TinyTickets\Services\MetaService;
use TinyTickets\Services\NotificationService;
use TinyTickets\Services\PrivacyService;
use TinyTickets\Services\ProblemService;
use TinyTickets\Services\ReportingService;
use TinyTickets\Services\ServiceRequestService;
use TinyTickets\Services\SlaLevelService;
use TinyTickets\Services\RoutingRuleService;
use TinyTickets\Services\SetupService;
use TinyTickets\Services\SlaService;
use TinyTickets\Services\TenantService;
use TinyTickets\Services\TicketService;
use TinyTickets\Services\UserService;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\ItsmConfig;
use TinyTickets\Transformers\AssetInputTransformer;
use TinyTickets\Transformers\AssetTransformer;
use TinyTickets\Transformers\ChangeInputTransformer;
use TinyTickets\Transformers\ChangeTransformer;
use TinyTickets\Transformers\GroupTransformer;
use TinyTickets\Transformers\OutboxTransformer;
use TinyTickets\Transformers\RoutingRuleTransformer;
use TinyTickets\Transformers\TenantTransformer;
use TinyTickets\Transformers\TicketInputTransformer;
use TinyTickets\Transformers\TicketTransformer;
use TinyTickets\Transformers\UserTransformer;

/**
 * Application composition root. Wires JSON repositories, services, DTO
 * transformers and controllers, then routes /api requests. There is no hidden
 * state: every persistence dependency is an interface from Contracts/.
 */
final class App
{
    public readonly ItsmConfig $itsm;
    public readonly Session $session;
    public readonly JsonFileStore $store;

    public readonly JsonUserRepository $usersRepo;
    public readonly JsonAssetRepository $assetsRepo;
    public readonly JsonChangeRepository $changesRepo;
    public readonly JsonTenantRepository $tenantsRepo;
    public readonly JsonGroupRepository $groupsRepo;
    public readonly JsonRoutingRuleRepository $rulesRepo;
    public readonly JsonTicketRepository $ticketsRepo;
    public readonly JsonOutboxRepository $outboxRepo;
    public readonly JsonSequenceRepository $sequenceRepo;
    public readonly JsonMailQueueRepository $mailQueuesRepo;
    public readonly JsonTenantDirectoryRepository $directoriesRepo;
    public readonly JsonCategoryRepository $categoriesRepo;
    public readonly JsonSlaLevelRepository $slaLevelsRepo;
    public readonly JsonProblemRepository $problemsRepo;
    public readonly JsonServiceRequestRepository $serviceRequestsRepo;
    public readonly JsonKnowledgeRepository $knowledgeRepo;

    public readonly SlaService $sla;
    public readonly CredentialVerifier $credentialVerifier;
    public readonly UserDirectoryManager $userDirectories;
    public readonly AuthManager $authManager;
    public readonly AssetService $assetService;
    public readonly ChangeService $changeService;
    public readonly PrivacyService $privacy;
    public readonly NotificationService $notifications;
    public readonly RoutingEngine $routingEngine;
    public readonly SetupService $setup;
    public readonly AuthService $auth;
    public readonly TenantService $tenantService;
    public readonly GroupService $groupService;
    public readonly UserService $userService;
    public readonly RoutingRuleService $routingRuleService;
    public readonly TicketService $ticketService;
    public readonly MetaService $metaService;
    public readonly DirectoryService $directoryService;
    public readonly MailQueueService $mailQueueService;
    public readonly MailAgentService $mailAgentService;
    public readonly CategoryService $categoryService;
    public readonly SlaLevelService $slaLevelService;
    public readonly ProblemService $problemService;
    public readonly ServiceRequestService $serviceRequestService;
    public readonly KnowledgeService $knowledgeService;
    public readonly ReportingService $reportingService;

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
        $this->itsm = ItsmConfig::fromFile($configDir . '/itsm.json');
        $this->session = new Session($config['session'] ?? []);
        $this->store = new JsonFileStore($dataDir);

        // --- Data layer (replace these implementations for another backend) ---
        $this->usersRepo = new JsonUserRepository($this->store);
        $this->assetsRepo = new JsonAssetRepository($this->store);
        $this->tenantsRepo = new JsonTenantRepository($this->store);
        $this->groupsRepo = new JsonGroupRepository($this->store);
        $this->rulesRepo = new JsonRoutingRuleRepository($this->store);
        $this->ticketsRepo = new JsonTicketRepository($this->store, $this->itsm);
        $this->changesRepo = new JsonChangeRepository($this->store);
        $this->outboxRepo = new JsonOutboxRepository($this->store);
        $this->mailQueuesRepo = new JsonMailQueueRepository($this->store);
        $this->directoriesRepo = new JsonTenantDirectoryRepository($this->store);
        $this->categoriesRepo = new JsonCategoryRepository($this->store);
        $this->slaLevelsRepo = new JsonSlaLevelRepository($this->store);
        $this->problemsRepo = new JsonProblemRepository($this->store);
        $this->serviceRequestsRepo = new JsonServiceRequestRepository($this->store);
        $this->knowledgeRepo = new JsonKnowledgeRepository($this->store);
        $appConfig = $this->itsm->get('app', []);
        $this->sequenceRepo = new JsonSequenceRepository(
            $this->store,
            (string) ($appConfig['ticketPrefix'] ?? 'INC-'),
            (string) ($appConfig['assetPrefix'] ?? 'CI-'),
            (string) ($appConfig['changePrefix'] ?? 'CHG-'),
            (string) ($appConfig['problemPrefix'] ?? 'PRB-'),
            (string) ($appConfig['serviceRequestPrefix'] ?? 'SR-'),
            (string) ($appConfig['knowledgePrefix'] ?? 'KB-')
        );

        // --- Domain services -------------------------------------------------
        $this->sla = new SlaService($this->itsm);
        $this->privacy = new PrivacyService($this->usersRepo, $this->ticketsRepo);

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
            $this->baseUrl
        );
        $this->routingEngine = new RoutingEngine(
            $this->rulesRepo,
            $this->groupsRepo,
            $this->usersRepo,
            $this->ticketsRepo,
            $this->itsm
        );

        $throttle = new LoginThrottle($this->store);
        $this->directoryService = new DirectoryService($this->directoriesRepo, $this->usersRepo);
        $this->userDirectories = new UserDirectoryManager(
            new LocalUserDirectoryProvider($this->usersRepo),
            new LdapUserDirectoryProvider($this->directoriesRepo, $this->directoryService),
            $this->directoriesRepo
        );
        $this->credentialVerifier = new CredentialVerifier($this->usersRepo, $this->userDirectories);
        $this->authManager = $this->makeAuthManager($throttle, is_array($config['auth'] ?? null) ? $config['auth'] : []);
        $this->setup = new SetupService($this->usersRepo, $this->tenantsRepo, $this->groupsRepo, $this->itsm, $dataDir, $this->mailQueuesRepo, $this->directoryService);
        $this->auth = new AuthService(
            $this->usersRepo,
            $this->tenantsRepo,
            $this->itsm,
            $this->session,
            $throttle,
            $this->authManager,
            $this->credentialVerifier
        );
        $this->mailQueueService = new MailQueueService($this->mailQueuesRepo);
        $this->mailAgentService = new MailAgentService($this->outboxRepo, $this->mailQueuesRepo, $this->ticketsRepo, $this->notifications, $this->store);
        $this->categoryService = new CategoryService($this->categoriesRepo, $this->itsm);
        $this->slaLevelService = new SlaLevelService($this->slaLevelsRepo, $this->itsm);
        $this->tenantService = new TenantService($this->tenantsRepo, $this->itsm, $this->mailQueuesRepo);
        $this->assetService = new AssetService(
            $this->assetsRepo,
            $this->sequenceRepo,
            $this->usersRepo,
            $this->groupsRepo,
            $this->ticketsRepo,
            new AssetInputTransformer(),
            $this->itsm
        );
        $changeTransformer = new ChangeTransformer($this->itsm);
        $this->changeService = new ChangeService(
            $this->changesRepo,
            $this->sequenceRepo,
            $this->assetsRepo,
            $this->usersRepo,
            $this->itsm,
            new ChangeInputTransformer(),
            $changeTransformer,
            $this->categoryService
        );
        $this->groupService = new GroupService($this->groupsRepo, $this->itsm);
        $this->userService = new UserService($this->usersRepo, $this->groupsRepo, $this->itsm, $this->assetsRepo, $this->userDirectories);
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
            $this->categoryService
        );
        $changeController = new ChangeController($this->changeService, $this->auth);
        $assetTransformer = new AssetTransformer($this->itsm);
        $this->metaService = new MetaService(
            $this->itsm,
            $this->groupsRepo,
            $this->usersRepo,
            $this->assetsRepo,
            new GroupTransformer($this->itsm),
            $assetTransformer,
            $this->directoriesRepo,
            $this->categoryService
        );

        $this->problemService = new ProblemService($this->problemsRepo, $this->sequenceRepo, $this->assetsRepo, $this->usersRepo, $this->groupsRepo, $this->ticketsRepo, $this->changesRepo, $this->itsm, $this->categoryService);
        $this->serviceRequestService = new ServiceRequestService($this->serviceRequestsRepo, $this->sequenceRepo, $this->assetsRepo, $this->usersRepo, $this->groupsRepo, $this->itsm, $this->categoryService);
        $this->knowledgeService = new KnowledgeService($this->knowledgeRepo, $this->sequenceRepo, $this->assetsRepo, $this->usersRepo, $this->itsm, $this->categoryService);
        $this->reportingService = new ReportingService($this->assetsRepo, $this->ticketsRepo, $this->changesRepo, $this->problemsRepo, $this->serviceRequestsRepo, $this->knowledgeRepo, $this->slaLevelService);

        // --- Controllers / transformers --------------------------------------
        $userTransformer = new UserTransformer($this->itsm);
        $tenantTransformer = new TenantTransformer();
        $groupTransformer = new GroupTransformer($this->itsm);
        $ruleTransformer = new RoutingRuleTransformer($this->itsm);
        $outboxTransformer = new OutboxTransformer();

        $setupController = new SetupController($this->setup, $this->auth, $this->session, $userTransformer, $tenantTransformer);
        $authController = new AuthController(
            $this->auth,
            $this->setup,
            $this->tenantService,
            $this->metaService,
            $userTransformer,
            $tenantTransformer,
            $this->session
        );
        $metaController = new MetaController($this->auth, $this->setup, $configDir . '/forms');
        $ticketController = new TicketController($this->ticketService, $this->auth);
        $assetController = new AssetController(
            $this->assetService,
            $this->ticketService,
            $this->usersRepo,
            $this->groupsRepo,
            $assetTransformer,
            $this->auth
        );
        $groupController = new GroupController($this->groupService, $this->usersRepo, $groupTransformer, $this->auth);
        $userController = new UserController($this->userService, $this->groupsRepo, $userTransformer, $this->auth);
        $ruleController = new RoutingRuleController($this->routingRuleService, $this->groupsRepo, $ruleTransformer, $this->auth);
        $tenantController = new TenantController($this->tenantService, $tenantTransformer, $this->auth);
        $notificationController = new NotificationController($this->outboxRepo, $this->notifications, $outboxTransformer, $this->auth);
        $privacyController = new PrivacyController($this->privacy);
        $mailQueueController = new MailQueueController($this->mailQueueService, $this->auth);
        $mailAgentController = new MailAgentController($this->mailAgentService, $this->auth);
        $tenantDirectoryController = new TenantDirectoryController($this->directoryService, $this->userDirectories, $this->tenantsRepo, $this->auth);
        $categoryController = new CategoryController($this->categoryService, $this->auth);
        $slaLevelController = new SlaLevelController($this->slaLevelService, $this->auth);
        $problemController = new ProblemController($this->problemService, $this->auth);
        $serviceRequestController = new ServiceRequestController($this->serviceRequestService, $this->auth);
        $knowledgeController = new KnowledgeController($this->knowledgeService, $this->auth);
        $reportingController = new ReportingController($this->reportingService, $this->auth);

        // --- Routes ----------------------------------------------------------
        $router = new Router();
        $router->get('/api/health', fn (Request $r, array $p = []) => Response::json([
            'data' => ['status' => 'ok', 'app' => $this->itsm->appName(), 'version' => $this->itsm->appVersion(), 'time' => Dates::now()],
        ]));

        $router->get('/api/setup/status', fn (Request $r, array $p = []) => $setupController->status($r));
        $router->post('/api/setup/complete', fn (Request $r, array $p = []) => $setupController->complete($r));

        $router->get('/api/auth/session', fn (Request $r, array $p = []) => $authController->session($r));
        $router->post('/api/auth/login', fn (Request $r, array $p = []) => $authController->login($r));
        $router->post('/api/auth/logout', fn (Request $r, array $p = []) => $authController->logout($r));
        $router->get('/api/auth/context', fn (Request $r, array $p = []) => $authController->context($r));
        $router->post('/api/auth/switch-tenant', fn (Request $r, array $p = []) => $authController->switchTenant($r));

        $router->get('/api/meta/forms/{name}', fn (Request $r, array $p) => $metaController->form($r, $p));

        $router->get('/api/categories', fn (Request $r, array $p = []) => $categoryController->index($r));
        $router->post('/api/categories', fn (Request $r, array $p = []) => $categoryController->create($r));
        $router->patch('/api/categories/{id}', fn (Request $r, array $p) => $categoryController->update($r, $p));
        $router->delete('/api/categories/{id}', fn (Request $r, array $p) => $categoryController->deactivate($r, $p));
        $router->get('/api/sla-levels', fn (Request $r, array $p = []) => $slaLevelController->index($r));
        $router->patch('/api/sla-levels/{id}', fn (Request $r, array $p) => $slaLevelController->update($r, $p));
        $router->get('/api/problems', fn (Request $r, array $p = []) => $problemController->index($r));
        $router->post('/api/problems', fn (Request $r, array $p = []) => $problemController->create($r));
        $router->get('/api/problems/{id}', fn (Request $r, array $p) => $problemController->show($r, $p));
        $router->patch('/api/problems/{id}', fn (Request $r, array $p) => $problemController->update($r, $p));
        $router->post('/api/problems/{id}/transition', fn (Request $r, array $p) => $problemController->transition($r, $p));
        $router->get('/api/service-requests', fn (Request $r, array $p = []) => $serviceRequestController->index($r));
        $router->post('/api/service-requests', fn (Request $r, array $p = []) => $serviceRequestController->create($r));
        $router->get('/api/service-requests/{id}', fn (Request $r, array $p) => $serviceRequestController->show($r, $p));
        $router->post('/api/service-requests/{id}/action', fn (Request $r, array $p) => $serviceRequestController->action($r, $p));
        $router->get('/api/knowledge', fn (Request $r, array $p = []) => $knowledgeController->index($r));
        $router->post('/api/knowledge', fn (Request $r, array $p = []) => $knowledgeController->create($r));
        $router->get('/api/knowledge/{id}', fn (Request $r, array $p) => $knowledgeController->show($r, $p));
        $router->patch('/api/knowledge/{id}', fn (Request $r, array $p) => $knowledgeController->update($r, $p));
        $router->post('/api/knowledge/{id}/action', fn (Request $r, array $p) => $knowledgeController->action($r, $p));
        $router->get('/api/reports/service-owner', fn (Request $r, array $p = []) => $reportingController->serviceOwner($r));

        $router->get('/api/tickets', fn (Request $r, array $p = []) => $ticketController->index($r));
        $router->post('/api/tickets', fn (Request $r, array $p = []) => $ticketController->create($r));
        $router->get('/api/tickets/dashboard', fn (Request $r, array $p = []) => $ticketController->dashboard($r));
        $router->get('/api/tickets/{id}', fn (Request $r, array $p) => $ticketController->show($r, $p));
        $router->patch('/api/tickets/{id}', fn (Request $r, array $p) => $ticketController->update($r, $p));
        $router->post('/api/tickets/{id}/comments', fn (Request $r, array $p) => $ticketController->addComment($r, $p));

        $router->get('/api/changes', fn (Request $r, array $p = []) => $changeController->index($r));
        $router->post('/api/changes', fn (Request $r, array $p = []) => $changeController->create($r));
        $router->get('/api/changes/calendar', fn (Request $r, array $p = []) => $changeController->calendar($r));
        $router->get('/api/changes/{id}', fn (Request $r, array $p) => $changeController->show($r, $p));
        $router->patch('/api/changes/{id}', fn (Request $r, array $p) => $changeController->update($r, $p));
        $router->post('/api/changes/{id}/submit', fn (Request $r, array $p) => $changeController->submit($r, $p));
        $router->post('/api/changes/{id}/approve', fn (Request $r, array $p) => $changeController->approve($r, $p));
        $router->post('/api/changes/{id}/reject', fn (Request $r, array $p) => $changeController->reject($r, $p));
        $router->post('/api/changes/{id}/start', fn (Request $r, array $p) => $changeController->start($r, $p));
        $router->post('/api/changes/{id}/complete', fn (Request $r, array $p) => $changeController->complete($r, $p));
        $router->post('/api/changes/{id}/cancel', fn (Request $r, array $p) => $changeController->cancel($r, $p));

        $router->get('/api/assets', fn (Request $r, array $p = []) => $assetController->index($r));
        $router->post('/api/assets', fn (Request $r, array $p = []) => $assetController->create($r));
        $router->get('/api/assets/{id}', fn (Request $r, array $p) => $assetController->show($r, $p));
        $router->patch('/api/assets/{id}', fn (Request $r, array $p) => $assetController->update($r, $p));
        $router->post('/api/assets/{id}/decommission', fn (Request $r, array $p) => $assetController->decommission($r, $p));
        $router->post('/api/assets/{id}/reactivate', fn (Request $r, array $p) => $assetController->reactivate($r, $p));

        $router->get('/api/groups', fn (Request $r, array $p = []) => $groupController->index($r));
        $router->post('/api/groups', fn (Request $r, array $p = []) => $groupController->create($r));
        $router->patch('/api/groups/{id}', fn (Request $r, array $p) => $groupController->update($r, $p));
        $router->delete('/api/groups/{id}', fn (Request $r, array $p) => $groupController->deactivate($r, $p));

        $router->get('/api/users', fn (Request $r, array $p = []) => $userController->index($r));
        $router->post('/api/users', fn (Request $r, array $p = []) => $userController->create($r));
        $router->patch('/api/users/{id}', fn (Request $r, array $p) => $userController->update($r, $p));
        $router->delete('/api/users/{id}', fn (Request $r, array $p) => $userController->deactivate($r, $p));
        $router->get('/api/users/{id}/tokens', fn (Request $r, array $p) => $userController->tokens($r, $p));
        $router->post('/api/users/{id}/tokens', fn (Request $r, array $p) => $userController->createToken($r, $p));
        $router->delete('/api/users/{id}/tokens/{tokenId}', fn (Request $r, array $p) => $userController->revokeToken($r, $p));

        $router->get('/api/routing-rules', fn (Request $r, array $p = []) => $ruleController->index($r));
        $router->post('/api/routing-rules', fn (Request $r, array $p = []) => $ruleController->create($r));
        $router->post('/api/routing-rules/test', fn (Request $r, array $p = []) => $ruleController->test($r));
        $router->patch('/api/routing-rules/{id}', fn (Request $r, array $p) => $ruleController->update($r, $p));
        $router->delete('/api/routing-rules/{id}', fn (Request $r, array $p) => $ruleController->delete($r, $p));

        $router->get('/api/tenants', fn (Request $r, array $p = []) => $tenantController->index($r));
        $router->post('/api/tenants', fn (Request $r, array $p = []) => $tenantController->create($r));
        $router->patch('/api/tenants/{id}', fn (Request $r, array $p) => $tenantController->update($r, $p));

        $router->get('/api/notifications', fn (Request $r, array $p = []) => $notificationController->index($r));
        $router->post('/api/notifications/{id}/retry', fn (Request $r, array $p) => $notificationController->retry($r, $p));

        $router->get('/api/mail-queues', fn (Request $r, array $p = []) => $mailQueueController->index($r));
        $router->post('/api/mail-queues', fn (Request $r, array $p = []) => $mailQueueController->create($r));
        $router->patch('/api/mail-queues/{id}', fn (Request $r, array $p) => $mailQueueController->update($r, $p));
        $router->get('/api/mail-agents', fn (Request $r, array $p = []) => $mailAgentController->agents($r));

        $router->get('/api/tenants/{id}/directory', fn (Request $r, array $p) => $tenantDirectoryController->show($r, $p));
        $router->put('/api/tenants/{id}/directory', fn (Request $r, array $p) => $tenantDirectoryController->save($r, $p));
        $router->post('/api/tenants/{id}/directory/test', fn (Request $r, array $p) => $tenantDirectoryController->test($r, $p));
        $router->get('/api/directory/users', fn (Request $r, array $p = []) => $tenantDirectoryController->lookup($r));

        $router->get('/api/agent/mail/queues', fn (Request $r, array $p = []) => $mailAgentController->queues($r));
        $router->post('/api/agent/mail/lease', fn (Request $r, array $p = []) => $mailAgentController->lease($r));
        $router->post('/api/agent/mail/messages/{id}/ack', fn (Request $r, array $p) => $mailAgentController->ack($r, $p));
        $router->post('/api/agent/mail/messages/{id}/fail', fn (Request $r, array $p) => $mailAgentController->fail($r, $p));
        $router->post('/api/agent/mail/bounce', fn (Request $r, array $p = []) => $mailAgentController->bounce($r));
        $router->post('/api/agent/mail/heartbeat', fn (Request $r, array $p = []) => $mailAgentController->heartbeat($r));
        $router->post('/api/agent/mail/inbound', fn (Request $r, array $p = []) => $mailAgentController->inbound($r));

        $router->post('/api/privacy/unsubscribe', fn (Request $r, array $p = []) => $privacyController->unsubscribe($r));

        $this->router = $router;
    }

    public function handle(Request $request): Response
    {
        try {
            $this->session->start($request);
            $this->auth->setRequest($request);
            if (!is_string($this->session->get('csrf_token')) || $this->session->get('csrf_token') === '') {
                $this->session->set('csrf_token', Ids::token(32));
            }

            $newSessionToken = $this->session->get('csrf_token');

            if (!$this->usersRepo->isInitialized() && !$this->allowedBeforeSetup($request)) {
                throw new HttpException(428, 'setup_required', 'Tiny Tickets has not been set up yet. Complete the setup wizard to continue.');
            }

            if (in_array($request->method, ['POST', 'PATCH', 'PUT', 'DELETE'], true) && !$this->auth->isBearerRequest($request)) {
                $provided = $request->header('x-csrf-token');
                if (!is_string($provided) || !is_string($newSessionToken) || !hash_equals($newSessionToken, $provided)) {
                    throw new HttpException(403, 'csrf_failed', 'Your session token is missing or has expired. Refresh the page and try again.');
                }
            }

            return $this->finalize($this->router->dispatch($request));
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
        $response->withHeader('Referrer-Policy', 'no-referrer');
        $response->withHeader('Cache-Control', 'no-store');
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
