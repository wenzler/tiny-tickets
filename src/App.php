<?php

declare(strict_types=1);

namespace TinyTickets;

use TinyTickets\Contracts\MailTransportInterface;
use TinyTickets\Controllers\AssetController;
use TinyTickets\Controllers\AuthController;
use TinyTickets\Controllers\GroupController;
use TinyTickets\Controllers\MetaController;
use TinyTickets\Controllers\NotificationController;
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
use TinyTickets\Data\Json\JsonFileStore;
use TinyTickets\Data\Json\JsonGroupRepository;
use TinyTickets\Data\Json\JsonOutboxRepository;
use TinyTickets\Data\Json\JsonRoutingRuleRepository;
use TinyTickets\Data\Json\JsonSequenceRepository;
use TinyTickets\Data\Json\JsonTenantRepository;
use TinyTickets\Data\Json\JsonTicketRepository;
use TinyTickets\Data\Json\JsonUserRepository;
use TinyTickets\Mail\LogMailTransport;
use TinyTickets\Mail\Mailer;
use TinyTickets\Mail\PhpMailTransport;
use TinyTickets\Mail\SmtpMailTransport;
use TinyTickets\Routing\RoutingEngine;
use TinyTickets\Services\AssetService;
use TinyTickets\Services\AuthService;
use TinyTickets\Services\GroupService;
use TinyTickets\Services\LoginThrottle;
use TinyTickets\Services\MetaService;
use TinyTickets\Services\NotificationService;
use TinyTickets\Services\PrivacyService;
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
    public readonly JsonTenantRepository $tenantsRepo;
    public readonly JsonGroupRepository $groupsRepo;
    public readonly JsonRoutingRuleRepository $rulesRepo;
    public readonly JsonTicketRepository $ticketsRepo;
    public readonly JsonOutboxRepository $outboxRepo;
    public readonly JsonSequenceRepository $sequenceRepo;

    public readonly SlaService $sla;
    public readonly AssetService $assetService;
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

    public readonly string $baseUrl;
    private Router $router;
    private array $config;

    public function __construct(array $config)
    {
        $this->config = $config;
        $configDir = (string) $config['config_dir'];
        $dataDir = (string) $config['data_dir'];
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
        $this->outboxRepo = new JsonOutboxRepository($this->store);
        $prefix = (string) ($this->itsm->get('app')['ticketPrefix'] ?? 'INC-');
        $assetPrefix = (string) ($this->itsm->get('app')['assetPrefix'] ?? 'CI-');
        $this->sequenceRepo = new JsonSequenceRepository($this->store, $prefix, $assetPrefix);

        // --- Domain services -------------------------------------------------
        $this->sla = new SlaService($this->itsm);
        $this->privacy = new PrivacyService($this->usersRepo, $this->ticketsRepo);

        $baseUrl = (string) ($config['app_url'] ?? '');
        if ($baseUrl === '') {
            $baseUrl = self::detectBaseUrl();
        }
        $this->baseUrl = $baseUrl;

        $mailConfig = $config['mail'] ?? [];
        $transportName = strtolower((string) ($mailConfig['transport'] ?? 'log'));
        $transport = $this->makeMailTransport($transportName, $mailConfig);
        $mailer = new Mailer($transport, [
            'fromEmail' => (string) ($mailConfig['from_email'] ?? 'no-reply@tiny-tickets.local'),
            'fromName' => (string) ($mailConfig['from_name'] ?? 'Tiny Tickets'),
        ]);
        $this->notifications = new NotificationService(
            $this->outboxRepo,
            $this->privacy,
            $mailer,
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
        $this->setup = new SetupService($this->usersRepo, $this->tenantsRepo, $this->groupsRepo, $this->itsm, $dataDir);
        $this->auth = new AuthService($this->usersRepo, $this->tenantsRepo, $this->itsm, $this->session, $throttle);
        $this->tenantService = new TenantService($this->tenantsRepo, $this->itsm);
        $this->assetService = new AssetService(
            $this->assetsRepo,
            $this->sequenceRepo,
            $this->usersRepo,
            $this->groupsRepo,
            $this->ticketsRepo,
            new AssetInputTransformer(),
            $this->itsm
        );
        $this->groupService = new GroupService($this->groupsRepo, $this->itsm);
        $this->userService = new UserService($this->usersRepo, $this->groupsRepo, $this->itsm);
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
            $this->itsm
        );
        $assetTransformer = new AssetTransformer($this->itsm);
        $this->metaService = new MetaService(
            $this->itsm,
            $this->groupsRepo,
            $this->usersRepo,
            $this->assetsRepo,
            new GroupTransformer($this->itsm),
            $assetTransformer
        );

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

        $router->get('/api/tickets', fn (Request $r, array $p = []) => $ticketController->index($r));
        $router->post('/api/tickets', fn (Request $r, array $p = []) => $ticketController->create($r));
        $router->get('/api/tickets/dashboard', fn (Request $r, array $p = []) => $ticketController->dashboard($r));
        $router->get('/api/tickets/{id}', fn (Request $r, array $p) => $ticketController->show($r, $p));
        $router->patch('/api/tickets/{id}', fn (Request $r, array $p) => $ticketController->update($r, $p));
        $router->post('/api/tickets/{id}/comments', fn (Request $r, array $p) => $ticketController->addComment($r, $p));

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

        $router->post('/api/privacy/unsubscribe', fn (Request $r, array $p = []) => $privacyController->unsubscribe($r));

        $this->router = $router;
    }

    public function handle(Request $request): Response
    {
        try {
            $this->session->start($request);
            if (!is_string($this->session->get('csrf_token')) || $this->session->get('csrf_token') === '') {
                $this->session->set('csrf_token', Ids::token(32));
            }

            $newSessionToken = $this->session->get('csrf_token');

            if (!$this->usersRepo->isInitialized() && !$this->allowedBeforeSetup($request)) {
                throw new HttpException(428, 'setup_required', 'Tiny Tickets has not been set up yet. Complete the setup wizard to continue.');
            }

            if (in_array($request->method, ['POST', 'PATCH', 'PUT', 'DELETE'], true)) {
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
            ], $e->status));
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

    private function makeMailTransport(string $name, array $mailConfig): MailTransportInterface
    {
        if ($name === 'smtp') {
            return new SmtpMailTransport(is_array($mailConfig['smtp'] ?? null) ? $mailConfig['smtp'] : []);
        }
        if ($name === 'mail') {
            return new PhpMailTransport();
        }
        $logFile = basename((string) ($mailConfig['log_file'] ?? 'mail.log'));
        return new LogMailTransport($this->store, $logFile !== '' ? $logFile : 'mail.log');
    }

    private static function detectBaseUrl(): string
    {
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string) $_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https');
        $host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
        return ($https ? 'https' : 'http') . '://' . $host;
    }
}
