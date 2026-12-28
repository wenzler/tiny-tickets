<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use RuntimeException;
use TinyTickets\App;
use TinyTickets\Dto\AssetDTO;
use TinyTickets\Dto\ContractDTO;
use TinyTickets\Dto\CustomerContactDTO;
use TinyTickets\Dto\CustomerOrganisationDTO;
use TinyTickets\Dto\CustomerSiteDTO;
use TinyTickets\Dto\DeliverySnapshotDTO;
use TinyTickets\Dto\FeedbackDTO;
use TinyTickets\Dto\KnowledgeFeedbackDTO;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\RoleAssignmentDTO;
use TinyTickets\Dto\SaleSailActivityDTO;
use TinyTickets\Dto\SaleSailCampaignDTO;
use TinyTickets\Dto\SaleSailCompanyDTO;
use TinyTickets\Dto\SaleSailContactDTO;
use TinyTickets\Dto\SaleSailLeadDTO;
use TinyTickets\Dto\SaleSailMailMessageDTO;
use TinyTickets\Dto\SaleSailMailThreadDTO;
use TinyTickets\Dto\SaleSailOfferDTO;
use TinyTickets\Dto\SaleSailOpportunityDTO;
use TinyTickets\Dto\SkywriterBillingAccountDTO;
use TinyTickets\Dto\SkywriterInvoiceDraftDTO;
use TinyTickets\Dto\SkywriterRateCardDTO;
use TinyTickets\Dto\SkywriterPlanDTO;
use TinyTickets\Dto\SkywriterPlanStepDTO;
use TinyTickets\Dto\TimelineEventDTO;
use TinyTickets\Dto\UserDTO;
use TinyTickets\Support\FixedDecimal;
use TinyTickets\Core\HttpException;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\Roles;

/**
 * Builds a realistic demo tenant for a ~100-server managed-service provider:
 * rooms, racks, networks, switches, exactly 100 servers, applications,
 * databases, business services, incidents across the last ~18 months,
 * problems, changes past/current/upcoming, service requests and KCS articles.
 *
 * Intended for demo/sandbox installations only: the `demo` login intentionally
 * uses the password `demo`. Run through bin/seed-demo on an empty data dir.
 */
final class DemoSeeder
{
    private AuthContextDTO $ctx;
    private AuthContextDTO $changeCoordinatorCtx;
    private string $tenantId = '';
    private string $tenantSlug = '';
    private string $tenantName = '';
    private string $demoEmail = 'demo';
    /** @var array<string, array{org:CustomerOrganisationDTO,sites:CustomerSiteDTO[],contacts:CustomerContactDTO[],contract:ContractDTO}> */
    private array $customerProfiles = [];
    private int $nowTs = 0;
    /** @var array<string, UserDTO> */
    private array $users = [];
    /** @var array<string, array<string, mixed>> */
    private array $groups = [];
    /** @var AssetDTO[] */
    private array $services = [];
    /** @var AssetDTO[] */
    private array $servers = [];
    /** @var AssetDTO[] */
    private array $software = [];
    /** @var AssetDTO[] */
    private array $databases = [];
    /** @var AssetDTO[] */
    private array $applications = [];
    /** @var AssetDTO[] */
    private array $networks = [];
    /** @var AssetDTO[] */
    private array $switches = [];
    /** @var array<string, string[]> */
    private array $incidentsByService = [];
    /** @var array<string, array<string, string>> */
    private array $demoListValueIds = [];
    private ?UserDTO $masterUser = null;

    public function __construct(private readonly App $app)
    {
    }

    /** @return array<string, mixed> summary */
    public function seed(): array
    {
        if ($this->app->setup->isInitialized()) {
            throw new RuntimeException('The installation is already initialised. Re-run with --reset in a throwaway/demo data directory.');
        }
        if ($this->app->store->isReadOnly()) {
            throw new RuntimeException('The data store is read-only; the demo tenant cannot be seeded.');
        }
        $this->resetState();
        $this->nowTs = time();

        $setup = $this->app->setup->complete([
            'tenantName' => 'Northwind Technology Group',
            'tenantSlug' => 'northwind-tech',
            'supportEmail' => 'servicedesk@northwind.example',
            'mailQueueEmail' => 'no-reply@northwind.example',
            'timezone' => 'Europe/London',
            'adminName' => 'Northwind Master Admin',
            'adminEmail' => 'root@northwind.example',
            'adminPassword' => 'NorthwindAdmin!2026',
            'adminPasswordConfirm' => 'NorthwindAdmin!2026',
            'groupName' => 'Service Desk',
            'groupDescription' => 'First-line service desk for incidents and service requests.',
            'authBackend' => 'local',
        ]);
        $tenant = $setup['tenant'];
        $this->masterUser = $setup['user'];
        $this->tenantId = $tenant->id;
        $this->tenantSlug = $tenant->slug;
        $this->tenantName = $tenant->name;
        $serviceDesk = $setup['group'];
        $this->groups['servicedesk'] = ['id' => $serviceDesk->id, 'name' => $serviceDesk->name];

        $this->createDemoUser($serviceDesk->id);
        $this->createExtraGroups();
        $this->createStaffUsers();
        $this->createDemoRoleAccounts();
        $this->seedData();

        return $this->summary($tenant->name, $tenant->slug);
    }

    /**
     * Add a fresh demo tenant to an existing (already initialised and writable)
     * installation. The tenant is a normal isolated workspace that the master
     * administrator can switch to and delete later.
     *
     * @return array<string, mixed> summary
     */
    public function seedAdditionalTenant(UserDTO $masterUser): array
    {
        if (!$this->app->setup->isInitialized()) {
            throw new RuntimeException('The installation is not initialised yet. Run the setup wizard or bin/seed-demo first.');
        }
        if ($this->app->store->isReadOnly()) {
            throw new RuntimeException('The data store is read-only; a demo tenant cannot be created.');
        }
        if (!$masterUser->hasRole(Roles::MASTER)) {
            throw HttpException::forbidden('Only master administrators can add a demo tenant.');
        }
        foreach ($this->app->tenantsRepo->all() as $existing) {
            if ($existing->slug === 'northwind-demo' || strcasecmp($existing->name, 'Northwind Technology Group (Demo)') === 0) {
                throw HttpException::conflict('A demo tenant already exists. Switch to it or delete it before creating another.', 'demo_tenant_exists');
            }
        }
        $this->resetState();
        $this->nowTs = time();
        $this->masterUser = $masterUser;

        $masterCtx = $this->app->auth->contextForUser($masterUser);
        $slug = 'northwind-demo';
        if ($this->app->tenantsRepo->findBySlug($slug) !== null) {
            $slug .= '-' . strtolower(bin2hex(random_bytes(2)));
        }
        $tenant = $this->app->tenantService->create($masterCtx, [
            'name' => 'Northwind Technology Group (Demo)',
            'slug' => $slug,
            'supportEmail' => 'servicedesk@northwind.example',
            'timezone' => 'Europe/London',
            'brandColor' => '#f59e0b',
        ]);
        $this->tenantId = $tenant->id;
        $this->tenantSlug = $tenant->slug;
        $this->tenantName = $tenant->name;

        $tenantMasterCtx = $this->app->auth->contextForUser($masterUser, $tenant->id);
        foreach ([
            ['servicedesk', 'Service Desk', 'SERVICEDESK', 'First-line service desk for incidents and service requests.'],
            ['infrastructure', 'Infrastructure', 'INFRA', 'Data centre, compute and storage operations.'],
            ['network', 'Network Operations', 'NETOPS', 'Core network, routing, switching and firewalls.'],
            ['applications', 'Applications & Data', 'APPS', 'Business applications, integration and databases.'],
            ['security', 'Security', 'SECURITY', 'Identity, endpoint and security operations.'],
            ['workplace', 'Workplace Technology', 'WORKPLACE', 'End-user devices, collaboration and onboarding.'],
            ['sales', 'North America Sales', 'SALES-NA', 'Sales team for North America prospects and shared CRM mail.'],
        ] as [$key, $name, $code, $description]) {
            $group = $this->app->groupService->create($tenantMasterCtx, [
                'name' => $name, 'code' => $code, 'description' => $description,
                'routingStrategy' => $key === 'security' ? 'queue' : (in_array($key, ['infrastructure', 'network', 'applications'], true) ? 'least_load' : 'round_robin'),
            ]);
            $this->groups[$key] = ['id' => $group->id, 'name' => $group->name];
        }

        $this->createDemoUser($this->groups['servicedesk']['id']);
        $this->createStaffUsers();
        $this->createDemoRoleAccounts();
        $this->seedData();

        return $this->summary($tenant->name, $tenant->slug);
    }

    private function resetState(): void
    {
        $this->tenantId = '';
        $this->tenantSlug = '';
        $this->tenantName = '';
        $this->demoEmail = 'demo';
        $this->customerProfiles = [];
        $this->users = [];
        $this->groups = [];
        $this->services = [];
        $this->servers = [];
        $this->software = [];
        $this->databases = [];
        $this->applications = [];
        $this->networks = [];
        $this->switches = [];
        $this->incidentsByService = [];
        $this->masterUser = null;
    }

    private function createDemoUser(string $serviceDeskGroupId): void
    {
        $email = $this->uniqueEmail('demo');
        $demoUser = $this->createUser(
            'Dana Demo',
            $email,
            'IT Service Manager',
            ['core:tenant_administrator', 'app:tiny_tickets:change_manager', 'app:tiny_tickets:incident_manager'],
            [$serviceDeskGroupId]
        );
        $this->demoEmail = $email;
        $this->ctx = $this->app->auth->contextForUser($demoUser);
        $this->users['demo'] = $demoUser;
    }

    private function createExtraGroups(): void
    {
        foreach ([
            ['infrastructure', 'Infrastructure', 'INFRA', 'Data centre, compute and storage operations.'],
            ['network', 'Network Operations', 'NETOPS', 'Core network, routing, switching and firewalls.'],
            ['applications', 'Applications & Data', 'APPS', 'Business applications, integration and databases.'],
            ['security', 'Security', 'SECURITY', 'Identity, endpoint and security operations.'],
            ['workplace', 'Workplace Technology', 'WORKPLACE', 'End-user devices, collaboration and onboarding.'],
        ] as [$key, $name, $code, $description]) {
            $group = $this->app->groupService->create($this->ctx, [
                'name' => $name,
                'code' => $code,
                'description' => $description,
                'routingStrategy' => $key === 'security' ? 'queue' : (in_array($key, ['infrastructure', 'network', 'applications'], true) ? 'least_load' : 'round_robin'),
            ]);
            $this->groups[$key] = ['id' => $group->id, 'name' => $group->name];
        }
    }

    private function createStaffUsers(): void
    {
        foreach ([
            ['alex', 'Alex Morgan', 'alex.morgan@northwind.example', 'Incident & Problem Manager', ['app:tiny_tickets:incident_manager', 'app:tiny_tickets:problem_manager', 'app:tiny_tickets:service_request_manager', 'app:tiny_tickets:knowledge_manager'], ['servicedesk']],
            ['priya', 'Priya Shah', 'priya.shah@northwind.example', 'Infrastructure Lead', ['app:tiny_tickets:support_agent', 'app:tiny_tickets:problem_coordinator', 'app:tiny_tickets:configuration_manager', 'app:tiny_tickets:change_coordinator'], ['infrastructure']],
            ['tom', 'Tom Becker', 'tom.becker@northwind.example', 'Change Coordinator', ['app:tiny_tickets:change_coordinator', 'app:tiny_tickets:support_agent'], ['applications']],
            ['maya', 'Maya Chen', 'maya.chen@northwind.example', 'Network Engineer', ['app:tiny_tickets:support_agent', 'app:tiny_tickets:configuration_manager'], ['network']],
            ['oliver', 'Oliver Grant', 'oliver.grant@northwind.example', 'Database & Application Support', ['app:tiny_tickets:support_agent', 'app:tiny_tickets:problem_coordinator'], ['applications']],
            ['sofia', 'Sofia Rossi', 'sofia.rossi@northwind.example', 'Service Desk Analyst', ['app:tiny_tickets:support_agent'], ['servicedesk']],
            ['liam', 'Liam Walsh', 'liam.walsh@northwind.example', 'Security Analyst', ['app:tiny_tickets:support_agent', 'app:tiny_tickets:change_coordinator'], ['security']],
            ['hannah', 'Hannah Brooks', 'hannah.brooks@northwind.example', 'Knowledge Manager', ['app:tiny_tickets:knowledge_manager', 'app:tiny_tickets:knowledge_coordinator', 'app:tiny_tickets:support_agent'], ['servicedesk']],
            ['noah', 'Noah Patel', 'noah.patel@northwind.example', 'DCIM & Asset Manager', ['app:tiny_tickets:configuration_manager', 'app:tiny_tickets:support_agent'], ['infrastructure']],
            ['emma', 'Emma Clarke', 'emma.clarke@northwind.example', 'Workplace Engineer', ['app:tiny_tickets:support_agent'], ['workplace']],
            ['lucas', 'Lucas Meyer', 'lucas.meyer@northwind.example', 'Applications Lead', ['app:tiny_tickets:support_agent', 'app:tiny_tickets:problem_coordinator', 'app:tiny_tickets:change_coordinator'], ['applications']],
            ['nina', 'Nina Kowalski', 'nina.kowalski@northwind.example', 'Data Manager', ['app:tiny_tickets:data_manager'], ['servicedesk']],
        ] as [$key, $name, $email, $title, $roles, $groupKeys]) {
            $groupIds = array_map(fn (string $gk): string => $this->groups[$gk]['id'], $groupKeys);
            $this->users[$key] = $this->createUser($name, $email, $title, $roles, $groupIds);
        }
        $this->changeCoordinatorCtx = $this->app->auth->contextForUser($this->users['tom']);
    }

    /** Explicit tenant-scoped demo role accounts for verifying administration, approval and workspace boundaries. */
    private function createDemoRoleAccounts(): void
    {
        // Every demo account uses a deliverable-shape email address so seeded
        // requesters can create tickets and service requests without editing.
        $servicedesk = $this->groups['servicedesk']['id'] ?? '';
        $defs = [
            ['demo-tenant-admin', 'demo-tenant-admin@northwind.example', 'Demo Tenant Admin', 'Tenant Administrator', ['core:tenant_administrator'], [$servicedesk]],
            ['demo-user', 'demo-user@northwind.example', 'Demo User', 'Service Requester', ['app:tiny_tickets:service_requester'], []],
            ['demo-agent', 'demo-agent@northwind.example', 'Demo Support Agent', 'Support Agent', ['app:tiny_tickets:support_agent'], [$servicedesk]],
            ['demo-service-owner', 'demo-service-owner@northwind.example', 'Demo Service Owner', 'Service Owner', ['app:tiny_tickets:configuration_manager', 'app:tiny_tickets:support_agent'], [$this->groups['applications']['id'] ?? $servicedesk]],
            ['demo-project-owner', 'demo-project-owner@northwind.example', 'Demo Project Owner', 'Project Owner', ['app:scope_crepe:project_manager', 'app:scope_crepe:project_product_owner'], [$servicedesk]],
            ['demo-drawer-owner', 'demo-drawer-owner@northwind.example', 'Demo Drawer Owner', 'Drawer Owner', ['app:doc_drawer:drawer_admin'], [$servicedesk]],
            ['demo-data-admin', 'demo-data-admin@northwind.example', 'Demo Data Administrator', 'Data Administrator', ['app:tiny_tickets:data_admin'], [$servicedesk]],
            ['demo-data-manager', 'demo-data-manager@northwind.example', 'Demo Data Manager', 'Data Manager', ['app:tiny_tickets:data_manager'], [$servicedesk]],
            ['demo-governance-manager', 'demo-governance-manager@northwind.example', 'Demo Governance Manager', 'Governance Manager', ['core:governance_manager'], []],
            ['demo-governance-risk-manager', 'demo-governance-risk-manager@northwind.example', 'Demo Governance Risk Manager', 'Governance Risk Manager', ['core:governance_risk_manager'], []],
            ['demo-governance-board', 'demo-governance-board@northwind.example', 'Demo Governance Board', 'Governance Board', ['core:governance_board'], []],
            ['demo-governance-reviewer', 'demo-governance-reviewer@northwind.example', 'Demo Governance Reviewer', 'Governance Reviewer', ['core:governance_reviewer'], []],
            ['demo-governance-auditor', 'demo-governance-auditor@northwind.example', 'Demo Governance Auditor', 'Governance Auditor', ['core:governance_auditor'], []],
            ['demo-sales-rep', 'demo-sales-rep@northwind.example', 'Demo Sales Rep', 'Sales Representative', ['app:sale_sail:sales_rep'], [$this->groups['sales']['id'] ?? '']],
            ['demo-sales-manager', 'demo-sales-manager@northwind.example', 'Demo Sales Manager', 'Sales Manager', ['app:sale_sail:sales_manager'], [$this->groups['sales']['id'] ?? '']],
            ['demo-skywriter-operator', 'demo-skywriter-operator@northwind.example', 'Demo Skywriter Operator', 'Skywriter Tenant Operator', ['app:skywriter:tenant_operator'], [$servicedesk]],
            ['demo-skywriter-approver', 'demo-skywriter-approver@northwind.example', 'Demo Skywriter Approver', 'Skywriter Approver', ['app:skywriter:approver'], [$servicedesk]],
            ['demo-skywriter-billing-admin', 'demo-skywriter-billing-admin@northwind.example', 'Demo Skywriter Billing Admin', 'Skywriter Billing Administrator', ['app:skywriter:billing_admin'], [$servicedesk]],
            ['demo-skywriter-billing-approver', 'demo-skywriter-billing-approver@northwind.example', 'Demo Skywriter Billing Approver', 'Skywriter Billing Approver', ['app:skywriter:billing_approver'], [$servicedesk]],
        ];
        foreach ($defs as [$login, $email, $name, $title, $roles, $groupIds]) {
            if ($this->demoAccountExists($email)) {
                continue;
            }
            $groupIds = array_values(array_filter($groupIds));
            $this->users[$login] = $this->createUser($name, $email, $title, $roles, $groupIds);
        }
    }

    private function demoAccountExists(string $email): bool
    {
        return $this->app->usersRepo->findByTenantEmail($this->tenantId, $email) !== null;
    }

    private function seedData(): void
    {
        $this->seedSla();
        $this->app->slaLevelService->listForTenant($this->tenantId);
        $this->seedInfrastructure();
        $this->seedCustomers();
        $this->seedBusinessServices();
        $this->seedServiceCatalogue();
        $this->seedVulnerabilities();
        $this->seedRoutingRules();
        $this->seedIncidents();
        $this->seedProblems();
        $this->seedChanges();
        $this->seedServiceRequests();
        $this->seedKnowledge();
        $this->seedAttachments();
        $this->seedContinualImprovement();
        $this->seedReleases();
        $this->seedProjects();
        $this->seedVerificationProject();
        $this->seedVerificationWorkflow();
        $this->seedDocDrawer();
        $this->seedVerificationDrawer();
        $this->seedVerificationDataGovernance();
        $this->seedVerificationMajorIncident();
        $this->seedVerificationWorkPlaza();
        $this->seedSaleSail();
        $this->seedVerificationPrivacy();
        $this->seedSkywriter();
        $this->seedAppCredentials();
        $this->seedGovernanceLifecycle();
        $this->seedGovernanceCompliance();
    }

    /**
     * Standing verification fixture for Work Plaza: a requester catalogue
     * request routed into the manager approval inbox, with a requester
     * follow-up message. Work Plaza consumes the existing demo catalogue items
     * and published knowledge articles.
     */
    private function seedVerificationWorkPlaza(): void
    {
        try {
            $requesterUser = $this->users['emma'] ?? $this->users['sofia'] ?? null;
            if ($requesterUser === null) {
                return;
            }
            $item = null;
            foreach ($this->app->serviceCatalogRepo->forTenant($this->tenantId) as $candidate) {
                if ($candidate->code === 'new-starter-onboarding') {
                    $item = $candidate;
                    break;
                }
            }
            if ($item === null) {
                return;
            }
            $plazaCtx = $this->app->auth->contextForUser($requesterUser);
            $request = $this->app->serviceRequestService->create($plazaCtx, [
                'catalogueItemId' => $item->id,
                'formData' => [
                    'title' => 'Work Plaza verification new starter',
                    'description' => 'Verification fixture submitted from the Work Plaza offering form.',
                    'startDate' => $this->date(14),
                    'equipment' => 'laptop',
                    'accessories' => ['dock', 'headset'],
                ],
            ]);
            $this->app->workPlazaService->requestMessage($plazaCtx, $request->id, [
                'body' => 'Verification fixture follow-up: please confirm the laptop will be ready before the start date.',
            ]);
        } catch (\Throwable $e) {
            error_log('[tiny-tickets] Work Plaza verification fixtures skipped: ' . $e->getMessage());
        }
    }

    /**
     * Standing verification fixture for major-incident command: an existing
     * open seeded major incident is given command roles, a stakeholder summary,
     * a next-update deadline and public, stakeholder and internal updates.
     */
    private function seedVerificationMajorIncident(): void
    {
        try {
            $major = null;
            foreach ($this->app->ticketsRepo->forTenant($this->tenantId) as $ticket) {
                if ($ticket->majorIncident && !$ticket->archived && in_array($ticket->status, ['new', 'assigned', 'in_progress', 'on_hold'], true)) {
                    $major = $ticket;
                    break;
                }
            }
            if ($major === null) {
                return;
            }
            $commander = $this->userId('alex') ?? $this->userId('demo');
            $comms = $this->userId('sofia') ?? $commander;
            $scribe = $this->userId('demo-agent') ?? $this->userId('demo');
            $this->app->majorIncidentService->updateCommand($this->ctx, $major->id, [
                'incidentCommanderId' => $commander,
                'commsLeadId' => $comms,
                'scribeId' => $scribe,
                'majorStatus' => 'monitoring',
                'stakeholderSummary' => 'Verification fixture: customer-facing summary of impact, current workaround and next update.',
                'nextUpdateDueAt' => $this->iso(0, 1),
            ]);
            $this->app->majorIncidentService->addUpdate($this->ctx, $major->id, [
                'title' => 'Verification major incident declared',
                'body' => 'We are investigating a major service disruption affecting multiple users. Command roles are assigned and the next update will follow within 30 minutes.',
                'visibility' => 'public',
                'channel' => 'portal',
                'nextUpdateDueAt' => $this->iso(0, 1),
            ]);
            $this->app->majorIncidentService->addUpdate($this->ctx, $major->id, [
                'title' => 'Stakeholder brief - mitigation in progress',
                'body' => 'Mitigation is in progress and affected services are being restored in a controlled sequence.',
                'visibility' => 'stakeholder',
                'channel' => 'email',
            ]);
            $this->app->majorIncidentService->addUpdate($this->ctx, $major->id, [
                'title' => 'Internal command log',
                'body' => 'Internal verification note: confirm rollback plan and assign scribe follow-ups before the next bridge call.',
                'visibility' => 'internal',
                'channel' => 'other',
            ]);
        } catch (\Throwable $e) {
            error_log('[tiny-tickets] major incident verification fixtures skipped: ' . $e->getMessage());
        }
    }

    /**
     * Standing verification fixtures for data-management governance: one pending,
     * one approved and one rejected data change request for the Data Manager and
     * Data Administrator demo accounts.
     */
    private function seedVerificationDataGovernance(): void
    {
        try {
            $manager = $this->users['demo-data-manager'] ?? $this->users['nina'] ?? null;
            if ($manager === null) {
                return;
            }
            $managerCtx = $this->app->auth->contextForUser($manager);
            $changes = $this->app->dataChangeService;

            $audit = $this->app->dataAuditService;

            // Pending fixture: Data Manager can approve it from Data -> Data management -> Approvals.
            $pendingBody = [
                'objectType' => 'problem', 'id' => 'ver-pending-category', 'label' => 'VER pending custom category',
                'description' => 'Verification fixture: pending data-management approval.',
            ];
            $pendingSummary = $changes->describe('POST', '/api/categories', $pendingBody);
            $pending = $changes->submit($this->ctx, 'POST', '/api/categories', [], $pendingBody, $pendingSummary);
            $audit->record($this->ctx, 'submitted', 'POST', '/api/categories', [], $pendingBody, ['summary' => $pendingSummary, 'changeId' => (string) $pending['id']]);

            // Approved fixture.
            $approvedBody = ['name' => 'VER approved routing fixture'];
            $approvedSummary = $changes->describe('PATCH', '/api/routing-rules/verification', $approvedBody);
            $approved = $changes->submit($this->ctx, 'PATCH', '/api/routing-rules/verification', [], $approvedBody, $approvedSummary);
            $audit->record($this->ctx, 'submitted', 'PATCH', '/api/routing-rules/verification', [], $approvedBody, ['summary' => $approvedSummary, 'changeId' => (string) $approved['id']]);
            $changes->approve($managerCtx, (string) $approved['id'], ['id' => 'verification-approved-fixture'], 'Seeded verification approval');
            $audit->record($managerCtx, 'approved', 'PATCH', '/api/routing-rules/verification', [], $approvedBody, ['summary' => $approvedSummary, 'changeId' => (string) $approved['id'], 'decisionNote' => 'Seeded verification approval', 'result' => ['data' => ['id' => 'verification-approved-fixture']]]);

            // Rejected fixture.
            $rejectedBody = ['name' => 'VER rejected contract fixture'];
            $rejectedSummary = $changes->describe('PATCH', '/api/customers/contracts/verification', $rejectedBody);
            $rejected = $changes->submit($this->ctx, 'PATCH', '/api/customers/contracts/verification', [], $rejectedBody, $rejectedSummary);
            $audit->record($this->ctx, 'submitted', 'PATCH', '/api/customers/contracts/verification', [], $rejectedBody, ['summary' => $rejectedSummary, 'changeId' => (string) $rejected['id']]);
            $changes->reject($managerCtx, (string) $rejected['id'], 'Seeded verification rejection');
            $audit->record($managerCtx, 'rejected', 'PATCH', '/api/customers/contracts/verification', [], $rejectedBody, ['summary' => $rejectedSummary, 'changeId' => (string) $rejected['id'], 'decisionNote' => 'Seeded verification rejection']);
        } catch (\Throwable $e) {
            // Keep demo seeding resilient if optional verification fixtures cannot be created.
        }
    }

    /**
     * Standing verification project: every new feature that needs manual
     * testing should add its fixture/state here so the demo tenant always
     * contains an end-to-end sandbox for Scope Crepe capabilities.
     */
    private function seedVerificationProject(): void
    {
        try {
            $ctx = $this->ctx;
            $demoId = $this->userId('demo');
            $mayaId = $this->userId('maya');
            $oliverId = $this->userId('oliver');
            $sofiaId = $this->userId('sofia');
            $project = $this->app->projectService->create($ctx, [
                'key' => 'VER',
                'name' => 'Feature verification project',
                'description' => 'Standing verification sandbox. Seeded with every Scope Crepe feature and state (work item types/statuses/priorities, sprints, standup, ceremonies and records, comments, incident/problem pointers) so new capabilities can be checked end-to-end in the demo tenant.',
                'type' => 'scrum',
                'status' => 'active',
                'leadId' => $mayaId,
                'memberIds' => array_values(array_filter([$demoId, $mayaId, $oliverId, $sofiaId])),
                'startDate' => $this->date(-56),
                'targetDate' => $this->date(60),
                'sprintLengthDays' => 14,
                'hourlyRate' => 110,
                'currency' => 'EUR',
                'governanceFramework' => 'prince2',
            ]);

            // Older completed sprint so velocity charts have at least two data points.
            $historySprint = $this->app->sprintService->create($ctx, $project->id, [
                'name' => 'VER Sprint 0 - Earlier completed baseline',
                'goal' => 'Deliver the first baseline verification increment.',
                'startDate' => $this->date(-56),
                'endDate' => $this->date(-43),
                'capacityPoints' => 8,
            ]);
            $this->app->sprintService->start($ctx, $historySprint->id);
            $this->app->workItemService->create($ctx, $project->id, [
                'title' => 'Earlier baseline story delivered in Sprint 0',
                'type' => 'story',
                'status' => 'done',
                'priority' => 'medium',
                'sprintId' => $historySprint->id,
                'assigneeId' => $mayaId,
                'storyPoints' => 3,
                'estimateHours' => 8,
                'description' => 'Completed story fixture for velocity trend and historical burndown charts.',
                'labels' => ['verification', 'history'],
            ]);
            $this->app->workItemService->create($ctx, $project->id, [
                'title' => 'Earlier baseline task delivered in Sprint 0',
                'type' => 'task',
                'status' => 'done',
                'priority' => 'low',
                'sprintId' => $historySprint->id,
                'assigneeId' => $oliverId,
                'estimateHours' => 4,
                'description' => 'Completed task fixture for historical cost and hour snapshots.',
                'labels' => ['verification', 'history'],
            ]);
            $this->app->sprintService->complete($ctx, $historySprint->id, [
                'reviewNotes' => 'Earlier baseline increment accepted.',
                'retrospective' => 'Keep historical verification fixtures seeded for chart comparison.',
            ]);

            $epicActive = $this->app->workItemService->create($ctx, $project->id, [
                'title' => 'Verification epic - active delivery flow',
                'type' => 'epic',
                'status' => 'in_progress',
                'priority' => 'high',
                'assigneeId' => $mayaId,
                'description' => 'Parent epic for in-flight verification work across the board.',
                'startDate' => $this->date(-14),
                'dueDate' => $this->date(30),
                'labels' => ['verification', 'epic'],
            ]);
            $epicDone = $this->app->workItemService->create($ctx, $project->id, [
                'title' => 'Verification epic - completed baseline',
                'type' => 'epic',
                'status' => 'done',
                'priority' => 'low',
                'assigneeId' => $oliverId,
                'description' => 'Completed epic used to verify done/archived reporting and forecasts.',
                'startDate' => $this->date(-40),
                'dueDate' => $this->date(-15),
                'labels' => ['verification', 'done'],
            ]);
            // Cross-project dependency fixtures: NSP depends on the completed VER
            // baseline epic (resolved), while the active VER epic depends on the
            // in-progress NSP portal epic (unresolved cross-project blocker).
            $nspProject = $this->app->projectsRepo->findByKey($this->tenantId, 'NSP');
            if ($nspProject !== null) {
                foreach ($this->app->workItemsRepo->forProject($this->tenantId, $nspProject->id) as $nspItem) {
                    if ($nspItem->type !== 'epic' || $nspItem->archived) {
                        continue;
                    }
                    $this->app->workItemService->update($ctx, $nspItem->id, ['dependsOnIds' => [$epicDone->id]]);
                    $this->app->workItemService->update($ctx, $epicActive->id, ['dependsOnIds' => [$nspItem->id]]);
                    break;
                }
            }

            // Completed sprint with review checklist and retrospective text.
            $completedSprint = $this->app->sprintService->create($ctx, $project->id, [
                'name' => 'VER Sprint 1 - Completed baseline',
                'goal' => 'Deliver the baseline verification story and task.',
                'startDate' => $this->date(-28),
                'endDate' => $this->date(-15),
                'capacityPoints' => 16,
            ]);
            $this->app->sprintService->start($ctx, $completedSprint->id);
            $doneStory = $this->app->workItemService->create($ctx, $project->id, [
                'title' => 'Completed story in a finished sprint',
                'type' => 'story',
                'status' => 'done',
                'priority' => 'high',
                'epicId' => $epicDone->id,
                'sprintId' => $completedSprint->id,
                'assigneeId' => $oliverId,
                'storyPoints' => 5,
                'description' => 'Delivered baseline capability used to verify completed sprints.',
                'acceptanceCriteria' => 'Story is done and appears in the completed sprint and history.',
                'labels' => ['verification', 'done'],
            ]);
            $doneTask = $this->app->workItemService->create($ctx, $project->id, [
                'title' => 'Completed task in a finished sprint',
                'type' => 'task',
                'status' => 'done',
                'priority' => 'medium',
                'epicId' => $epicDone->id,
                'sprintId' => $completedSprint->id,
                'assigneeId' => $mayaId,
                'estimateHours' => 4,
                'remainingHours' => 0,
                'description' => 'Finished implementation task for baseline verification.',
            ]);
            $checklist = [];
            foreach ((new \TinyTickets\Support\ProjectCatalog($this->app->itsm))->sprintReviewChecklist() as $item) {
                if (isset($item['id'])) {
                    $checklist[(string) $item['id']] = ['checked' => true, 'notes' => 'Verified in demo seed'];
                }
            }
            $this->app->sprintService->complete($ctx, $completedSprint->id, [
                'reviewChecklist' => $checklist,
                'reviewNotes' => 'Baseline verification increment accepted by the demo team.',
                'retrospective' => 'Keep fixtures small and update the verification project with every new feature.',
            ]);

            // Planned and active sprints for planning/board/review checks.
            $plannedSprint = $this->app->sprintService->create($ctx, $project->id, [
                'name' => 'VER Sprint 2 - Planned verification',
                'goal' => 'Exercise planned sprint, backlog refinement and carry-over.',
                'startDate' => $this->date(15),
                'endDate' => $this->date(29),
                'capacityPoints' => 20,
            ]);
            $activeSprint = $this->app->sprintService->create($ctx, $project->id, [
                'name' => 'VER Sprint 3 - Active verification',
                'goal' => 'Exercise active board columns, WIP and standup.',
                'startDate' => $this->date(-7),
                'endDate' => $this->date(7),
                'capacityPoints' => 18,
            ]);
            $this->app->sprintService->start($ctx, $activeSprint->id);

            // Work item matrix: every type, status and priority.
            $inProgressStory = $this->app->workItemService->create($ctx, $project->id, [
                'title' => 'Verify in-progress story on the active board',
                'type' => 'story',
                'status' => 'in_progress',
                'priority' => 'critical',
                'epicId' => $epicActive->id,
                'sprintId' => $activeSprint->id,
                'assigneeId' => $mayaId,
                'storyPoints' => 5,
                'estimateHours' => 16,
                'remainingHours' => 8,
                'startDate' => $this->date(-3),
                'dueDate' => $this->date(5),
                'description' => 'In-progress story covering critical priority, epic parentage, points and comments.',
                'acceptanceCriteria' => 'Board column, epic linkage, comment thread and timeline are populated.',
                'labels' => ['verification', 'in-progress'],
            ]);
            $this->app->workItemService->addComment($ctx, $inProgressStory->id, [
                'body' => 'Verification comment: confirm timeline and comment count render on the work item page.',
            ]);
            $reviewStory = $this->app->workItemService->create($ctx, $project->id, [
                'title' => 'Verify review-column story with acceptance criteria',
                'type' => 'story',
                'status' => 'review',
                'priority' => 'high',
                'epicId' => $epicActive->id,
                'sprintId' => $activeSprint->id,
                'assigneeId' => $oliverId,
                'storyPoints' => 3,
                'description' => 'Review status fixture for board and workflow checks.',
                'acceptanceCriteria' => 'Review column shows this story and moving it updates the timeline.',
                'labels' => ['verification', 'review', 'blocked'],
            ]);
            $activeDoneTask = $this->app->workItemService->create($ctx, $project->id, [
                'title' => 'Verify done task in the active sprint',
                'type' => 'task',
                'status' => 'done',
                'priority' => 'medium',
                'epicId' => $epicActive->id,
                'sprintId' => $activeSprint->id,
                'assigneeId' => $demoId,
                'storyPoints' => 2,
                'estimateHours' => 3,
                'remainingHours' => 0,
                'description' => 'Done task in the active sprint for burn-down and review checks.',
            ]);
            $subtask = $this->app->workItemService->create($ctx, $project->id, [
                'title' => 'Sub-task under the in-progress verification story',
                'type' => 'subtask',
                'status' => 'backlog',
                'priority' => 'medium',
                'parentId' => $inProgressStory->id,
                'epicId' => $epicActive->id,
                'assigneeId' => $mayaId,
                'estimateHours' => 2,
                'description' => 'Sub-task fixture exercising parent/child relationships.',
            ]);
            $plannedBug = $this->app->workItemService->create($ctx, $project->id, [
                'title' => 'Bug in planned sprint - ready for verification',
                'type' => 'bug',
                'status' => 'ready',
                'priority' => 'high',
                'epicId' => $epicActive->id,
                'sprintId' => $plannedSprint->id,
                'assigneeId' => $oliverId,
                'estimateHours' => 4,
                'description' => 'Bug fixture for planned sprint, ready status and bug type rendering.',
                'labels' => ['verification', 'bug'],
            ]);
            $backlogStory = $this->app->workItemService->create($ctx, $project->id, [
                'title' => 'Backlog story one-liner for ceremony refinement',
                'type' => 'story',
                'status' => 'backlog',
                'priority' => 'medium',
                'epicId' => $epicActive->id,
                'sprintId' => $plannedSprint->id,
                'assigneeId' => $sofiaId,
                'storyPoints' => 2,
                'description' => 'One-liner intentionally refined during the seeded sprint planning ceremony.',
                'acceptanceCriteria' => 'Refined title, description, acceptance criteria and points persisted.',
                'labels' => ['verification', 'refine'],
            ]);
            $backlogTask = $this->app->workItemService->create($ctx, $project->id, [
                'title' => 'Unassigned backlog task for prioritisation checks',
                'type' => 'task',
                'status' => 'backlog',
                'priority' => 'low',
                'estimateHours' => 6,
                'description' => 'Unsprinted low-priority task used to verify backlog ordering and filters.',
                'labels' => ['verification', 'backlog'],
            ]);
            // Trigger a move event on the review story for timeline coverage.
            $this->app->workItemService->move($ctx, $reviewStory->id, ['status' => 'review']);
            $this->app->workItemService->update($ctx, $doneStory->id, ['remainingHours' => 0]);

            // Private standup preparation, team order and an active shared-screen session.
            $today = $this->date(0);
            foreach ([
                [$demoId, 'Reviewed verification project coverage.', 'Add new feature fixtures to the verification project.', ''],
                [$mayaId, 'Prepared board and sprint checks.', 'Walk through the active verification sprint and blockers.', 'Waiting on a sample AD group sync for reviewer mapping.'],
                [$oliverId, 'Checked ceremony records.', 'Demo the completed planning and retrospective artifacts.', ''],
            ] as [$userId, $yesterday, $todayNote, $blockers]) {
                if ($userId === null) {
                    continue;
                }
                if ($userId === $demoId) {
                    $this->app->standupService->save($ctx, $project->id, [
                        'date' => $today, 'yesterday' => $yesterday, 'today' => $todayNote, 'blockers' => $blockers,
                    ]);
                } else {
                    // Seed other members' private notes directly (same approach as the portal demo project).
                    $this->app->standupsRepo->save(new \TinyTickets\Dto\StandupDTO(
                        Ids::new('std'), $this->tenantId, $project->id, $today, $userId,
                        $yesterday, $todayNote, $blockers, Dates::now(), Dates::now()
                    ));
                }
            }
            $this->app->standupService->setOrder($ctx, $project->id, [
                'date' => $today,
                'speakingOrder' => array_values(array_filter([$mayaId, $oliverId, $demoId])),
                'timerSeconds' => 120,
            ]);
            $this->app->standupService->sessionAction($ctx, $project->id, ['date' => $today, 'action' => 'start']);

            // Completed sprint planning record with refined item, promoted action and decision.
            $this->app->ceremonyService->action($ctx, $project->id, 'sprint_planning', [
                'action' => 'start', 'sprintId' => $plannedSprint->id,
            ]);
            $this->app->ceremonyService->action($ctx, $project->id, 'sprint_planning', [
                'action' => 'saveState', 'sprintId' => $plannedSprint->id, 'stepId' => 'goal',
                'state' => ['notes' => 'Verify every new feature in this project before release.'],
            ]);
            $this->app->ceremonyService->action($ctx, $project->id, 'sprint_planning', [
                'action' => 'saveState', 'sprintId' => $plannedSprint->id, 'stepId' => 'confidence',
                'state' => ['vote' => 4, 'notes' => 'Team confident in the planned verification scope.'],
            ]);
            $this->app->ceremonyService->action($ctx, $project->id, 'sprint_planning', [
                'action' => 'commitItem', 'sprintId' => $plannedSprint->id, 'stepId' => 'refine',
                'itemId' => $backlogStory->id,
                'title' => 'Refined verification story covering ceremony refinement',
                'description' => 'Refined from one-liner during the seeded sprint planning ceremony.',
                'acceptanceCriteria' => 'Refined title, description, acceptance criteria and points persisted on the work item.',
                'storyPoints' => 5,
            ]);
            $planningWithAction = $this->app->ceremonyService->action($ctx, $project->id, 'sprint_planning', [
                'action' => 'addActionItem', 'sprintId' => $plannedSprint->id,
                'text' => 'Promote ceremony action into a backlog verification task',
                'ownerId' => $mayaId, 'dueDate' => $this->date(10),
            ]);
            $actionItems = $planningWithAction['session']['actionItems'];
            $lastAction = end($actionItems);
            if (is_array($lastAction) && isset($lastAction['id'])) {
                $this->app->ceremonyService->action($ctx, $project->id, 'sprint_planning', [
                    'action' => 'promoteActionItem', 'sprintId' => $plannedSprint->id,
                    'actionItemId' => (string) $lastAction['id'],
                ]);
            }
            $this->app->ceremonyService->action($ctx, $project->id, 'sprint_planning', [
                'action' => 'addDecision', 'sprintId' => $plannedSprint->id,
                'text' => 'Carry the refined verification story into the planned sprint.',
            ]);
            $this->app->ceremonyService->action($ctx, $project->id, 'sprint_planning', [
                'action' => 'complete', 'sprintId' => $plannedSprint->id,
                'summary' => 'Verification sprint goal agreed; one story refined and one action promoted to a work item.',
            ]);

            // Completed retrospective record for the finished sprint with an open action.
            $this->app->ceremonyService->action($ctx, $project->id, 'retrospective', [
                'action' => 'start', 'sprintId' => $completedSprint->id,
            ]);
            $this->app->ceremonyService->action($ctx, $project->id, 'retrospective', [
                'action' => 'saveState', 'sprintId' => $completedSprint->id, 'stepId' => 'data',
                'state' => [
                    'checklist' => ['items_reviewed' => true, 'blockers_reviewed' => true, 'docs_reviewed' => true],
                    'notes' => 'Reviewed all baseline verification items.',
                ],
            ]);
            $this->app->ceremonyService->action($ctx, $project->id, 'retrospective', [
                'action' => 'saveState', 'sprintId' => $completedSprint->id, 'stepId' => 'well',
                'state' => ['notes' => 'Small fixtures made verification quick and repeatable.'],
            ]);
            $this->app->ceremonyService->action($ctx, $project->id, 'retrospective', [
                'action' => 'addActionItem', 'sprintId' => $completedSprint->id,
                'text' => 'Review verification fixtures at each feature slice',
                'ownerId' => $demoId, 'dueDate' => $this->date(7),
            ]);
            $this->app->ceremonyService->action($ctx, $project->id, 'retrospective', [
                'action' => 'complete', 'sprintId' => $completedSprint->id,
                'summary' => 'Baseline verification retrospective recorded with one open follow-up action.',
            ]);

            // In-progress sprint review session for the active sprint.
            $this->app->ceremonyService->action($ctx, $project->id, 'sprint_review', [
                'action' => 'start', 'sprintId' => $activeSprint->id,
            ]);
            $this->app->ceremonyService->action($ctx, $project->id, 'sprint_review', [
                'action' => 'saveState', 'sprintId' => $activeSprint->id, 'stepId' => 'increment',
                'state' => [
                    'checklist' => ['increment_demo' => true, 'accepted_stories' => false, 'metrics_review' => false],
                    'notes' => 'Sprint review session left in progress for verification.',
                ],
            ]);

            // Point one-way incident/problem pointers at the verification project too.
            $incidents = $this->app->ticketsRepo->forTenant($this->tenantId);
            foreach ($incidents as $incident) {
                if ($incident->projectId === null) {
                    $incident->projectId = $project->id;
                    $incident->workItemId = $plannedBug->id;
                    $this->app->ticketsRepo->save($incident);
                    break;
                }
            }
            $problems = $this->app->problemsRepo->forTenant($this->tenantId);
            foreach ($problems as $problem) {
                if ($problem->projectId === null) {
                    $problem->projectId = $project->id;
                    $problem->workItemId = $inProgressStory->id;
                    $this->app->problemsRepo->save($problem);
                    break;
                }
            }
            $this->seedVerificationDeliveryHistory($project, $historySprint, $completedSprint, $activeSprint);
            $this->seedVerificationPrince2($project);
            $this->seedVerificationProjectAccess($project);
        } catch (\Throwable $e) {
            // Keep demo seeding resilient if optional verification project fixtures cannot be created.
        }
    }

    /**
     * Persisted daily Scope Crepe delivery history for the verification project:
     * historical project rollups plus completed/active sprint burndown points.
     */
    private function seedVerificationDeliveryHistory($project, $historySprint, $completedSprint, $activeSprint): void
    {
        $repo = $this->app->projectHistoryRepo;
        $pointsToHours = (float) ((new \TinyTickets\Support\ProjectCatalog($this->app->itsm))->costForecast()['pointsToHours'] ?? 4);
        $totalPoints = 0.0;
        $totalHours = 0.0;
        $itemCount = 0;
        foreach ($this->app->workItemsRepo->forProject($this->tenantId, $project->id) as $item) {
            if ($item->archived) {
                continue;
            }
            $itemCount++;
            $points = (float) ($item->storyPoints ?? 0);
            $hours = $item->estimateHours !== null ? (float) $item->estimateHours : $points * $pointsToHours;
            $totalPoints += $points;
            $totalHours += $hours;
        }
        $today = $this->date(0);
        $samples = [
            [-56, 0.18, 0.0],
            [-49, 0.25, 0.0],
            [-43, 0.3, 0.18],
            [-35, 0.4, 0.24],
            [-28, 0.5, 0.3],
            [-21, 0.62, 0.38],
            [-15, 0.72, 0.5],
            [-10, 0.82, 0.58],
            [-7, 0.88, 0.62],
            [-1, 0.97, 0.72],
        ];
        foreach ($samples as [$offset, $scopeFactor, $progressFactor]) {
            $date = $this->date($offset);
            if ($date >= $today) {
                continue;
            }
            $scopePoints = round($totalPoints * $scopeFactor, 2);
            $completedPoints = round($scopePoints * $progressFactor, 2);
            $scopeHours = round($totalHours * $scopeFactor, 2);
            $completedHours = round($scopeHours * $progressFactor, 2);
            $count = max(1, (int) round($itemCount * $scopeFactor));
            $doneCount = min($count, (int) round($count * $progressFactor));
            $repo->saveSnapshot(new DeliverySnapshotDTO(
                Ids::new('phs'),
                $this->tenantId,
                $project->id,
                null,
                'project',
                $date,
                max(0.0, round($scopePoints - $completedPoints, 2)),
                $completedPoints,
                $scopePoints,
                max(0.0, round($scopeHours - $completedHours, 2)),
                $completedHours,
                $scopeHours,
                $count,
                $doneCount,
                null,
                $offset >= -7 ? 1 : 0,
                $date . 'T12:00:00.000Z',
                'demo',
            ));
        }
        $sprintSamples = [
            [$historySprint->id, -56, 3, 0, 12, 0, 2, 0, 8, 0],
            [$historySprint->id, -50, 3, 0, 12, 0, 2, 0, 8, 0],
            [$historySprint->id, -47, 3, 3, 12, 12, 2, 2, 8, 0],
            [$historySprint->id, -43, 3, 3, 12, 12, 2, 2, 8, 0],
            [$completedSprint->id, -28, 5, 0, 24, 0, 2, 0, 16, 0],
            [$completedSprint->id, -22, 5, 0, 24, 0, 2, 0, 16, 0],
            [$completedSprint->id, -18, 5, 0, 24, 0, 2, 0, 16, 0],
            [$completedSprint->id, -15, 5, 5, 24, 24, 2, 2, 16, 0],
            [$activeSprint->id, -7, 10, 0, 31, 0, 3, 0, 18, 1],
            [$activeSprint->id, -4, 8, 0, 31, 0, 3, 0, 18, 1],
            [$activeSprint->id, -1, 10, 2, 31, 3, 3, 1, 18, 1],
        ];
        foreach ($sprintSamples as [$sprintId, $offset, $committed, $completed, $hours, $completedHours, $count, $doneCount, $capacity, $blocked]) {
            $date = $this->date($offset);
            if ($date >= $today) {
                continue;
            }
            $repo->saveSnapshot(new DeliverySnapshotDTO(
                Ids::new('phs'),
                $this->tenantId,
                $project->id,
                $sprintId,
                'sprint',
                $date,
                max(0.0, round($committed - $completed, 2)),
                (float) $completed,
                (float) $committed,
                max(0.0, round($hours - $completedHours, 2)),
                (float) $completedHours,
                (float) $hours,
                $count,
                $doneCount,
                $capacity,
                $blocked,
                $date . 'T12:00:00.000Z',
                'demo',
            ));
        }
    }

    /**
     * Project access ACL fixture: direct user, support group and AD/LDAP group
     * entries plus a single project-manager coverage warning for manual checks.
     */
    private function seedVerificationProjectAccess(\TinyTickets\Dto\ProjectDTO $project): void
    {
        $servicedesk = $this->groupId('servicedesk');
        $entries = [
            ['principalType' => 'user', 'principalId' => (string) $this->userId('oliver'), 'role' => 'app:scope_crepe:project_manager'],
            ['principalType' => 'user', 'principalId' => (string) $this->userId('maya'), 'role' => 'app:scope_crepe:project_coordinator'],
            ['principalType' => 'directory_group', 'principalId' => 'CN=PRINCE2Board,OU=Groups,DC=northwind,DC=example', 'role' => 'app:scope_crepe:project_product_owner'],
        ];
        if ($servicedesk !== null) {
            $entries[] = ['principalType' => 'group', 'principalId' => $servicedesk, 'role' => 'app:scope_crepe:project_member'];
        }
        $this->app->projectAccess->updateAccess($this->ctx, $project->id, ['entries' => $entries]);
    }

    /**
     * PRINCE2 v7 governance fixture on the verification project (Scrum delivery
     * with governance overlay): tailored roles, tolerances, PID/business case/
     * highlight products, quality/risk/benefit registers and board decisions.
     */
    private function seedVerificationPrince2(\TinyTickets\Dto\ProjectDTO $project): void
    {
        $ctx = $this->ctx;
        $demoId = $this->userId('demo');
        $mayaId = $this->userId('maya');
        $oliverId = $this->userId('oliver');
        $sofiaId = $this->userId('sofia');
        $workItems = $this->app->workItemsRepo->forProject($this->tenantId, $project->id);
        $firstStoryId = null;
        foreach ($workItems as $item) {
            if (!$item->archived && $item->type === 'story') {
                $firstStoryId = $item->id;
                break;
            }
        }
        $this->app->prince2Service->updateSettings($ctx, $project->id, [
            'tailoring' => [
                'size' => 'medium',
                'environment' => 'standard',
                'notes' => 'Tailored for the verification project: Scrum delivery with a lightweight PRINCE2 v7 board, PID and tolerance reporting.',
                'principles' => [
                    'continued_business_justification' => true,
                    'learn_from_experience' => true,
                    'defined_roles_and_responsibilities' => true,
                    'manage_by_stages' => true,
                    'manage_by_exception' => true,
                    'focus_on_products' => true,
                    'tailor_to_suit_environment' => true,
                ],
            ],
            'roles' => [
                'executive' => $mayaId,
                'senior_user' => $demoId,
                'senior_supplier' => $oliverId,
                'project_manager' => $demoId,
                'team_manager' => $oliverId,
                'project_assurance' => $sofiaId,
                'change_authority' => $mayaId,
            ],
            'tolerances' => [
                'time' => ['threshold' => 5],
                'cost' => ['threshold' => 500, 'baseline' => 12000],
                'scope' => ['threshold' => 5, 'baseline' => 30],
                'quality' => ['threshold' => 2],
                'risk' => ['threshold' => 1],
                'benefit' => ['threshold' => 10],
            ],
        ]);
        $pid = $this->app->prince2Service->createProduct($ctx, $project->id, [
            'type' => 'pid',
            'title' => 'VER Project initiation documentation',
            'status' => 'approved',
            'ownerId' => $demoId,
            'stage' => 'Initiation',
            'dueDate' => $this->date(5),
            'content' => 'Verification PID covering approach, roles, tailoring, tolerances, plans and business case.',
            'linkedWorkItemIds' => $firstStoryId !== null ? [$firstStoryId] : [],
        ])['product'];
        $this->app->prince2Service->updateProduct($ctx, $project->id, (string) $pid['id'], ['status' => 'baselined']);
        $this->app->prince2Service->createProduct($ctx, $project->id, [
            'type' => 'business_case',
            'title' => 'VER Business case and benefits',
            'status' => 'approved',
            'ownerId' => $demoId,
            'stage' => 'Initiation',
            'content' => 'Benefits, costs and continued business justification for the verification project.',
        ]);
        $this->app->prince2Service->createProduct($ctx, $project->id, [
            'type' => 'highlight_report',
            'title' => 'VER Highlight report - active stage',
            'status' => 'draft',
            'ownerId' => $demoId,
            'stage' => 'Active sprint stage',
            'content' => 'Progress, risks, issues and tolerance status for the current stage.',
        ]);
        $risk = $this->app->prince2Service->createRegisterEntry($ctx, $project->id, [
            'registerType' => 'risk',
            'title' => 'Verification environment availability risk',
            'description' => 'Shared verification environment downtime could delay checks.',
            'status' => 'open',
            'priority' => 'high',
            'severity' => 'high',
            'likelihood' => 4,
            'ownerId' => $oliverId,
            'linkedProductId' => $pid['id'],
            'linkedWorkItemId' => $firstStoryId,
        ])['entry'];
        $this->app->prince2Service->createRegisterEntry($ctx, $project->id, [
            'registerType' => 'quality',
            'title' => 'Verify acceptance criteria evidence',
            'description' => 'Confirm acceptance evidence is attached for completed verification stories.',
            'status' => 'open',
            'priority' => 'medium',
            'ownerId' => $sofiaId,
            'linkedProductId' => $pid['id'],
        ]);
        $stageDecision = $this->app->prince2Service->createDecision($ctx, $project->id, [
            'type' => 'stage_gate',
            'title' => 'Approve initiation stage completion',
            'context' => 'PID, business case and tailoring baselined; proceed to delivery stages.',
            'stage' => 'Initiation',
        ])['decision'];
        $this->app->prince2Service->decideDecision($ctx, $project->id, (string) $stageDecision['id'], [
            'action' => 'approve',
            'rationale' => 'Initiation products and roles reviewed in the verification fixture.',
        ]);
        $this->app->prince2Service->createRegisterEntry($ctx, $project->id, [
            'registerType' => 'benefit',
            'title' => 'Portal adoption benefit tracking',
            'description' => 'Track adoption against the expected benefit baseline.',
            'status' => 'open',
            'priority' => 'medium',
            'ownerId' => $demoId,
            'plannedValue' => 100,
            'actualValue' => 70,
        ]);
        $this->app->prince2Service->createRegisterEntry($ctx, $project->id, [
            'registerType' => 'issue',
            'title' => 'Verification incident linkage issue',
            'description' => 'Confirm linked incident updates flow into verification reviews.',
            'status' => 'open',
            'priority' => 'medium',
            'ownerId' => $oliverId,
            'linkedWorkItemId' => $firstStoryId,
        ]);
        $this->app->prince2Service->createDecision($ctx, $project->id, [
            'type' => 'exception',
            'title' => 'Exception: benefit realisation shortfall',
            'context' => 'Benefit actuals are below plan and exceed the benefit tolerance; request board guidance and a corrective plan.',
            'stage' => 'Delivery',
        ]);
        unset($risk);
    }

    /**
     * Standing workflow verification fixtures: shared tasks/checklists and
     * approval chains attached to demo records, covering task statuses,
     * checklist completion, approval modes and chain decisions.
     */
    private function seedVerificationWorkflow(): void
    {
        try {
            $ctx = $this->ctx;
            $mayaId = $this->userId('maya');
            $oliverId = $this->userId('oliver');
            $sophiaGroup = $this->groupId('servicedesk');
            $change = $this->app->changesRepo->forTenant($this->tenantId)[0] ?? null;
            $problem = $this->app->problemsRepo->forTenant($this->tenantId)[0] ?? null;
            $pir = $this->app->pirRepo->forTenant($this->tenantId)[0] ?? null;
            $serviceRequest = $this->app->serviceRequestsRepo->forTenant($this->tenantId)[0] ?? null;
            $checklist = [
                ['label' => 'Review implementation plan and rollback steps', 'done' => true],
                ['label' => 'Confirm affected CIs and maintenance window', 'done' => true],
                ['label' => 'Record post-implementation verification', 'done' => false],
            ];
            if ($change !== null) {
                $task = $this->app->taskService->create($ctx, [
                    'parentType' => 'change', 'parentId' => $change->id,
                    'title' => 'Verification change implementation checklist',
                    'description' => 'Checklist fixture for the shared task primitive on a change record.',
                    'status' => 'todo', 'assigneeId' => $mayaId, 'groupId' => $sophiaGroup,
                    'dueAt' => $this->date(5), 'checklist' => $checklist,
                ]);
                $taskId = $task['task']['id'];
                $this->app->taskService->update($ctx, $taskId, ['status' => 'in_progress']);
                $this->app->taskService->create($ctx, [
                    'parentType' => 'change', 'parentId' => $change->id,
                    'title' => 'Verification task - blocked follow-up',
                    'description' => 'Blocked task fixture awaiting an external dependency.',
                    'status' => 'blocked', 'assigneeId' => $oliverId, 'groupId' => $sophiaGroup,
                    'dueAt' => $this->date(10), 'checklist' => [['label' => 'Unblock dependency', 'done' => false]],
                ]);
                $this->app->taskService->create($ctx, [
                    'parentType' => 'change', 'parentId' => $change->id,
                    'title' => 'Verification task - completed prep',
                    'description' => 'Completed task fixture with audit trail.',
                    'status' => 'in_progress', 'assigneeId' => $mayaId,
                    'checklist' => [['label' => 'Draft verification plan', 'done' => true]],
                ]);
                $tasks = $this->app->taskService->list($ctx, ['parentType' => 'change', 'parentId' => $change->id])['tasks'];
                foreach ($tasks as $row) {
                    if (($row['title'] ?? '') === 'Verification task - completed prep') {
                        $this->app->taskService->complete($ctx, (string) $row['id']);
                    }
                }
                // Ordered pending approval chain (self-approval allowed only for this demo fixture so demo login can exercise it).
                $this->app->approvalService->create($ctx, [
                    'parentType' => 'change', 'parentId' => $change->id,
                    'chainName' => 'Change advisory board (verification)',
                    'title' => 'CAB verification approval', 'mode' => 'ordered',
                    'dueAt' => $this->date(7),
                    'steps' => [
                        ['name' => 'Change manager review', 'approverType' => 'role', 'approverId' => 'app:tiny_tickets:change_manager'],
                        ['name' => 'Tenant administrator sign-off', 'approverType' => 'role', 'approverId' => 'core:tenant_administrator'],
                    ],
                ]);
            }
            if ($problem !== null) {
                $this->app->taskService->create($ctx, [
                    'parentType' => 'problem', 'parentId' => $problem->id,
                    'title' => 'Problem RCA verification task',
                    'description' => 'Investigate root cause and record findings in the problem record.',
                    'status' => 'in_progress', 'assigneeId' => $mayaId, 'dueAt' => $this->date(3),
                    'checklist' => [['label' => 'Collect incident timeline', 'done' => true], ['label' => 'Document root cause', 'done' => false]],
                ]);
                $cancelled = $this->app->taskService->create($ctx, [
                    'parentType' => 'problem', 'parentId' => $problem->id,
                    'title' => 'Verification task - cancelled duplicate',
                    'description' => 'Cancelled task fixture.',
                    'status' => 'todo', 'checklist' => [],
                ]);
                $this->app->taskService->update($ctx, $cancelled['task']['id'], ['status' => 'cancelled']);
            }
            if ($serviceRequest !== null) {
                $this->app->taskService->create($ctx, [
                    'parentType' => 'service_request', 'parentId' => $serviceRequest->id,
                    'title' => 'Service request fulfilment verification task',
                    'description' => 'Checklist fixture for service request fulfilment.',
                    'status' => 'todo', 'assigneeId' => $oliverId, 'groupId' => $sophiaGroup,
                    'checklist' => [['label' => 'Confirm requester details', 'done' => false], ['label' => 'Complete fulfilment and notify requester', 'done' => false]],
                ]);
                $approval = $this->app->approvalService->create($ctx, [
                    'parentType' => 'service_request', 'parentId' => $serviceRequest->id,
                    'chainName' => 'Service request approval (verification)', 'mode' => 'any',
                    'steps' => [['name' => 'Incident manager approval', 'approverType' => 'role', 'approverId' => 'app:tiny_tickets:incident_manager']],
                ]);
                $approvalId = $approval['approval']['id'];
                $this->app->approvalService->decide($this->roleContext('alex'), $approvalId, ['action' => 'approve', 'note' => 'Approved in verification fixture']);
            }
            if ($pir !== null) {
                $this->app->taskService->create($ctx, [
                    'parentType' => 'pir', 'parentId' => $pir->id,
                    'title' => 'PIR action verification task',
                    'description' => 'Capture lessons learned follow-ups from the post-incident review.',
                    'status' => 'todo', 'assigneeId' => $mayaId,
                    'checklist' => [['label' => 'Review PIR summary', 'done' => false]],
                ]);
                $this->app->approvalService->create($ctx, [
                    'parentType' => 'pir', 'parentId' => $pir->id,
                    'chainName' => 'PIR publication approval (verification)', 'mode' => 'all',
                    'steps' => [
                        ['name' => 'Incident manager review', 'approverType' => 'role', 'approverId' => 'app:tiny_tickets:incident_manager'],
                        ['name' => 'Tenant administrator review', 'approverType' => 'role', 'approverId' => 'core:tenant_administrator'],
                    ],
                ]);
            }
        } catch (\Throwable $e) {
            error_log('[tiny-tickets] workflow verification fixtures skipped: ' . $e->getMessage());
        }
    }

    /**
     * Standing verification drawer: covers every Doc Drawer workflow state,
     * restrictions, drawer ACL principals, versioned files and inline images.
     * Add fixtures for new Doc Drawer features here when they are introduced.
     */
    private function seedVerificationDrawer(): void
    {
        try {
            $ctx = $this->ctx;
            $approverCtx = $this->roleContext('demo-tenant-admin');
            if ($approverCtx->user->id === $ctx->user->id) {
                $approverCtx = $this->roleContext('demo-drawer-owner');
            }
            $drawer = $this->app->drawerService->createDrawer($ctx, [
                'key' => 'VER',
                'name' => 'Feature verification documentation',
                'description' => 'Standing verification drawer covering publishing workflow states, restricted pages, drawer ACL entries, versioned files and inline images. Add fixtures for every new Doc Drawer feature.',
                'visibility' => 'restricted',
            ]);
            $access = [
                ['principalType' => 'user', 'principalId' => (string) $this->userId('demo'), 'role' => 'app:doc_drawer:drawer_admin'],
                ['principalType' => 'user', 'principalId' => (string) $this->userId('maya'), 'role' => 'app:doc_drawer:drawer_author'],
                ['principalType' => 'user', 'principalId' => (string) $this->userId('oliver'), 'role' => 'app:doc_drawer:drawer_reviewer'],
                ['principalType' => 'user', 'principalId' => (string) $this->userId('sofia'), 'role' => 'app:doc_drawer:drawer_publisher'],
            ];
            $serviceDeskGroupId = $this->groupId('servicedesk');
            if ($serviceDeskGroupId !== null) {
                $access[] = ['principalType' => 'group', 'principalId' => $serviceDeskGroupId, 'role' => 'app:doc_drawer:drawer_reader'];
            }
            $access[] = [
                'principalType' => 'directory_group',
                'principalId' => 'CN=DocDrawer-Verification,OU=Groups,DC=northwind,DC=example',
                'role' => 'app:doc_drawer:drawer_reviewer',
            ];
            $this->app->drawerService->updateAccess($ctx, $drawer['id'], ['access' => $access]);
            $verTemplate = $this->app->drawerService->createTemplate($ctx, [
                'label' => 'VER service verification runbook',
                'description' => 'Tenant-specific Doc Drawer template fixture for the verification drawer.',
                'titlePrefix' => 'VER service runbook - ',
                'icon' => 'bi-journal-code',
                'headings' => ['Service summary', 'Verification checklist'],
                'markdown' => "# {{title}}\n\n_Reviewed: {{date}}_\n\n## Service summary\n\nDescribe the service and ownership.\n\n## Verification checklist\n\n- [ ] Confirm health checks\n- [ ] Confirm rollback owner\n",
            ])['template'];
            $this->app->drawerService->createNode($ctx, $drawer['id'], [
                'type' => 'page',
                'title' => 'VER template verification runbook',
                'templateId' => $verTemplate['id'],
            ]);

            $workflowFolder = $this->app->drawerService->createNode($ctx, $drawer['id'], [
                'type' => 'folder', 'title' => 'Workflow states',
            ]);
            $filesFolder = $this->app->drawerService->createNode($ctx, $drawer['id'], [
                'type' => 'folder', 'title' => 'Files and images',
            ]);
            $folderId = $workflowFolder['node']['id'];

            $publish = function (string $pageId, bool $approveNote = false) use ($ctx, $approverCtx): void {
                $this->app->drawerService->workflow($ctx, $pageId, ['action' => 'submit', 'note' => 'Verification fixture ready for review']);
                $this->app->drawerService->workflow($approverCtx, $pageId, ['action' => 'approve', 'note' => $approveNote ? 'Approved during verification fixture seeding' : '']);
                $this->app->drawerService->workflow($ctx, $pageId, ['action' => 'publish']);
            };

            // 1) Published page with a newer unpublished draft.
            $pendingDraft = $this->app->drawerService->createNode($ctx, $drawer['id'], [
                'type' => 'page', 'title' => 'Published page with pending draft', 'parentId' => $folderId,
                'markdown' => "# Published page with pending draft\n\n## Published baseline\n\nReaders see this published revision.\n",
                'message' => 'Published baseline for verification',
            ]);
            $publish($pendingDraft['node']['id']);
            $this->app->drawerService->savePage($ctx, $pendingDraft['node']['id'], [
                'title' => 'Published page with pending draft',
                'markdown' => "# Published page with pending draft\n\n## Published baseline\n\nReaders see this published revision.\n\n## Pending draft\n\nThis newer draft is not public until it is submitted, approved and published.\n",
                'message' => 'Pending draft after published baseline',
            ]);

            // 2) Draft only.
            $this->app->drawerService->createNode($ctx, $drawer['id'], [
                'type' => 'page', 'title' => 'Draft only page', 'parentId' => $folderId,
                'markdown' => "# Draft only page\n\nUnsubmitted draft hidden from readers.\n",
                'message' => 'Unpublished draft fixture',
            ]);

            // 3) In review.
            $inReview = $this->app->drawerService->createNode($ctx, $drawer['id'], [
                'type' => 'page', 'title' => 'In review page', 'parentId' => $folderId,
                'markdown' => "# In review page\n\nAwaiting approval; edits are locked until withdrawn.\n",
                'message' => 'In-review fixture',
            ]);
            $this->app->drawerService->workflow($ctx, $inReview['node']['id'], ['action' => 'submit', 'note' => 'Please review this verification page']);

            // 4) Approved, not yet published.
            $approved = $this->app->drawerService->createNode($ctx, $drawer['id'], [
                'type' => 'page', 'title' => 'Approved awaiting publish page', 'parentId' => $folderId,
                'markdown' => "# Approved awaiting publish page\n\nApproved revision waiting for publication.\n",
                'message' => 'Approved fixture',
            ]);
            $this->app->drawerService->workflow($ctx, $approved['node']['id'], ['action' => 'submit', 'note' => 'Ready for approval']);
            $this->app->drawerService->workflow($approverCtx, $approved['node']['id'], ['action' => 'approve', 'note' => 'Approved by another drawer admin (four-eyes fixture)']);

            // 5) Changes requested.
            $changes = $this->app->drawerService->createNode($ctx, $drawer['id'], [
                'type' => 'page', 'title' => 'Changes requested page', 'parentId' => $folderId,
                'markdown' => "# Changes requested page\n\nRevision needs updates before approval.\n",
                'message' => 'Changes requested fixture',
            ]);
            $this->app->drawerService->workflow($ctx, $changes['node']['id'], ['action' => 'submit', 'note' => 'Submit for review']);
            $this->app->drawerService->workflow($ctx, $changes['node']['id'], ['action' => 'reject', 'note' => 'Add verification evidence and resubmit.']);

            // 6) Published with superseded history (two published revisions).
            $history = $this->app->drawerService->createNode($ctx, $drawer['id'], [
                'type' => 'page', 'title' => 'Published with superseded history', 'parentId' => $folderId,
                'markdown' => "# Published with superseded history\n\n## First published revision\n\nOlder published content.\n",
                'message' => 'First published revision',
            ]);
            $publish($history['node']['id']);
            $this->app->drawerService->savePage($ctx, $history['node']['id'], [
                'title' => 'Published with superseded history',
                'markdown' => "# Published with superseded history\n\n## Second published revision\n\nUpdated content that supersedes the first revision.\n",
                'message' => 'Second published revision',
            ]);
            $publish($history['node']['id']);

            // 7) Restricted published page.
            $restricted = $this->app->drawerService->createNode($ctx, $drawer['id'], [
                'type' => 'page', 'title' => 'Restricted published page', 'parentId' => $folderId,
                'restricted' => true,
                'markdown' => "# Restricted published page\n\nOnly drawer-assigned roles can read this restricted page.\n",
                'message' => 'Restricted page fixture',
            ]);
            $this->app->drawerService->workflow($ctx, $restricted['node']['id'], ['action' => 'submit', 'note' => 'Restricted verification page']);
            $this->app->drawerService->workflow($approverCtx, $restricted['node']['id'], ['action' => 'approve', 'note' => 'Restricted content approved by another drawer admin']);
            $this->app->drawerService->workflow($ctx, $restricted['node']['id'], ['action' => 'publish']);

            // 8) Versioned text file node.
            $tmpV1 = tempnam(sys_get_temp_dir(), 'tt-drawer-ver-');
            $tmpV2 = tempnam(sys_get_temp_dir(), 'tt-drawer-ver-');
            if ($tmpV1 !== false && $tmpV2 !== false) {
                $v1 = "Doc Drawer verification checklist v1\n- Check published and draft visibility\n";
                $v2 = "Doc Drawer verification checklist v2\n- Check published and draft visibility\n- Check ACL enforcement and approval workflow\n";
                file_put_contents($tmpV1, $v1);
                file_put_contents($tmpV2, $v2);
                $fileNode = $this->app->drawerService->uploadFileNode($ctx, $drawer['id'], [
                    'name' => 'verification-checklist.txt', 'type' => 'text/plain', 'tmp_name' => $tmpV1,
                    'error' => UPLOAD_ERR_OK, 'size' => strlen($v1),
                ], ['title' => 'Verification checklist (versioned file)', 'parentId' => $filesFolder['node']['id']]);
                $this->app->drawerService->uploadFileVersion($ctx, $fileNode['node']['id'], [
                    'name' => 'verification-checklist.txt', 'type' => 'text/plain', 'tmp_name' => $tmpV2,
                    'error' => UPLOAD_ERR_OK, 'size' => strlen($v2),
                ]);
                @unlink($tmpV1);
                @unlink($tmpV2);
            }

            // 8b) OpenDocument upload fixture.
            $tmpOdt = tempnam(sys_get_temp_dir(), 'tt-drawer-odt-');
            if ($tmpOdt !== false) {
                file_put_contents($tmpOdt, "PK\x03\x04 verification OpenDocument fixture");
                $this->app->drawerService->uploadFileNode($ctx, $drawer['id'], [
                    'name' => 'verification-openoffice.odt', 'type' => 'application/vnd.oasis.opendocument.text', 'tmp_name' => $tmpOdt,
                    'error' => UPLOAD_ERR_OK, 'size' => filesize($tmpOdt),
                ], ['title' => 'OpenDocument upload fixture (.odt)', 'parentId' => $filesFolder['node']['id']]);
                @unlink($tmpOdt);
            }

            // 9) Inline image attachment referenced by drawer-file:// in a published page.
            $tmpPng = tempnam(sys_get_temp_dir(), 'tt-drawer-ver-');
            if ($tmpPng !== false) {
                $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Y9ZQmcAAAAASUVORK5CYII=', true);
                if (is_string($png) && $png !== '') {
                    file_put_contents($tmpPng, $png);
                    $image = $this->app->drawerService->uploadImage($ctx, $drawer['id'], [
                        'name' => 'verification-pixel.png', 'type' => 'image/png', 'tmp_name' => $tmpPng,
                        'error' => UPLOAD_ERR_OK, 'size' => strlen($png),
                    ]);
                    $imagePage = $this->app->drawerService->createNode($ctx, $drawer['id'], [
                        'type' => 'page', 'title' => 'Page with inline image attachment', 'parentId' => $filesFolder['node']['id'],
                        'markdown' => "# Page with inline image attachment\n\nThe revision manifest pins this image attachment:\n\n![Verification pixel](" . $image['markdownUrl'] . ")\n",
                        'message' => 'Inline image fixture',
                    ]);
                    $publish($imagePage['node']['id']);
                }
                @unlink($tmpPng);
            }

            // 9b) draw.io diagram upload and published page embed rendered offline as SVG.
            $tmpDrawio = tempnam(sys_get_temp_dir(), 'tt-drawer-drawio-');
            if ($tmpDrawio !== false) {
                $drawioXml = '<mxfile host="app.diagrams.net"><diagram id="ver-diagram" name="Verification diagram"><mxGraphModel dx="600" dy="400" grid="1" gridSize="10" page="1" pageWidth="850" pageHeight="1100"><root><mxCell id="0"/><mxCell id="1" parent="0"/><mxCell id="2" value="Service desk" style="rounded=1;whiteSpace=wrap;html=1;fillColor=#dae8fc;strokeColor=#6c8ebf;fontSize=13;" vertex="1" parent="1"><mxGeometry x="40" y="50" width="150" height="64" as="geometry"/></mxCell><mxCell id="3" value="Infrastructure" style="rounded=1;whiteSpace=wrap;html=1;fillColor=#d5e8d4;strokeColor=#82b366;fontSize=13;" vertex="1" parent="1"><mxGeometry x="290" y="50" width="150" height="64" as="geometry"/></mxCell><mxCell id="4" value="Escalate verified outage" style="endArrow=classic;html=1;" edge="1" parent="1" source="2" target="3"><mxGeometry relative="1" as="geometry"/></mxCell></root></mxGraphModel></diagram></mxfile>';
                file_put_contents($tmpDrawio, $drawioXml);
                $diagramNode = $this->app->drawerService->uploadFileNode($ctx, $drawer['id'], [
                    'name' => 'verification-architecture.drawio', 'type' => 'application/xml', 'tmp_name' => $tmpDrawio,
                    'error' => UPLOAD_ERR_OK, 'size' => strlen($drawioXml),
                ], ['title' => 'Verification architecture diagram (.drawio)', 'parentId' => $filesFolder['node']['id']]);
                $diagramFileId = (string) ($diagramNode['file']['id'] ?? '');
                if ($diagramFileId !== '') {
                    $diagramPage = $this->app->drawerService->createNode($ctx, $drawer['id'], [
                        'type' => 'page', 'title' => 'Draw.io diagram embed verification', 'parentId' => $filesFolder['node']['id'],
                        'markdown' => "# Draw.io diagram embed verification\n\nThe published revision embeds an uploaded .drawio file and pins its hash in the manifest:\n\n:::drawio{\"fileId\":\"" . $diagramFileId . "\",\"caption\":\"Verification service escalation diagram\",\"height\":320}\n",
                        'message' => 'Draw.io embed verification fixture',
                    ]);
                    $publish($diagramPage['node']['id']);
                }
                @unlink($tmpDrawio);
            }

            // 10) Page comments, reply, resolved thread and an orphaned inline anchor fixture.
            $commentPage = $this->app->drawerService->createNode($ctx, $drawer['id'], [
                'type' => 'page', 'title' => 'Page with review comments', 'parentId' => $folderId,
                'markdown' => "# Page with review comments\n\n## Review notes\n\nREMOVE_ME Please verify this published statement before approval.\n\nThe rest of the page stays published.\n",
                'message' => 'Comment verification fixture',
            ]);
            $publish($commentPage['node']['id']);
            $commentPageNode = $this->app->drawerService->showNode($ctx, $commentPage['node']['id']);
            $publishedRevisionId = (string) ($commentPageNode['publishedRevision']['id'] ?? '');
            $rootComment = $this->app->drawerService->createComment($ctx, $commentPage['node']['id'], [
                'body' => 'Reviewer note: confirm the published statement is still accurate.',
            ])['comment'];
            $this->app->drawerService->createComment($ctx, $commentPage['node']['id'], [
                'body' => 'Author reply: statement confirmed against the source evidence.',
                'parentId' => $rootComment['id'],
            ]);
            $inlineAnchor = 'REMOVE_ME Please verify this published statement before approval.';
            $commentMarkdown = (string) ($commentPageNode['revision']['markdown'] ?? '');
            $inlineStart = (int) strpos($commentMarkdown, $inlineAnchor);
            $this->app->drawerService->createComment($ctx, $commentPage['node']['id'], [
                'body' => 'Inline review: clarify this sentence and remove the fixture marker.',
                'anchor' => [
                    'quote' => $inlineAnchor,
                    'start' => $inlineStart,
                    'end' => $inlineStart + strlen($inlineAnchor),
                    'revisionId' => $publishedRevisionId,
                ],
            ]);
            $resolvedThread = $this->app->drawerService->createComment($ctx, $commentPage['node']['id'], [
                'body' => 'Resolved verification thread fixture.',
            ])['comment'];
            $this->app->drawerService->setCommentResolved($ctx, $resolvedThread['id'], true);
            $this->app->drawerService->savePage($ctx, $commentPage['node']['id'], [
                'title' => 'Page with review comments',
                'markdown' => "# Page with review comments\n\n## Review notes\n\nThe statement was revised and the fixture marker removed.\n",
                'message' => 'Revise text to create an orphaned inline anchor fixture',
            ]);

            // 11) Node-level restrict-only allowlist with inherited and broken inheritance fixtures.
            $restrictedFolder = $this->app->drawerService->createNode($ctx, $drawer['id'], [
                'type' => 'folder', 'title' => 'Restricted allowlist folder',
            ]);
            $restrictedPage = $this->app->drawerService->createNode($ctx, $drawer['id'], [
                'type' => 'page', 'title' => 'Allowlist inherited page', 'parentId' => $restrictedFolder['node']['id'],
                'markdown' => "# Allowlist inherited page\n\nInherits the folder restrict-only allowlist.\n",
                'message' => 'Inherited node ACL fixture',
            ]);
            $publish($restrictedPage['node']['id']);
            $this->app->drawerService->updateNodeAccess($ctx, $restrictedFolder['node']['id'], [
                'inheritAccess' => true,
                'access' => [
                    ['principalType' => 'user', 'principalId' => (string) $this->userId('demo'), 'role' => 'app:doc_drawer:drawer_admin'],
                    ['principalType' => 'user', 'principalId' => (string) $this->userId('demo-tenant-admin'), 'role' => 'app:doc_drawer:drawer_admin'],
                    ['principalType' => 'user', 'principalId' => (string) $this->userId('maya'), 'role' => 'app:doc_drawer:drawer_author'],
                    ['principalType' => 'user', 'principalId' => (string) $this->userId('oliver'), 'role' => 'app:doc_drawer:drawer_reviewer'],
                ],
            ]);
            $brokenPage = $this->app->drawerService->createNode($ctx, $drawer['id'], [
                'type' => 'page', 'title' => 'Allowlist break-inheritance page', 'parentId' => $restrictedFolder['node']['id'],
                'markdown' => "# Allowlist break-inheritance page\n\nBreaks parent inheritance while staying within the drawer role ceiling.\n",
                'message' => 'Break-inheritance node ACL fixture',
            ]);
            $publish($brokenPage['node']['id']);
            $this->app->drawerService->updateNodeAccess($ctx, $brokenPage['node']['id'], [
                'inheritAccess' => false,
                'access' => [
                    ['principalType' => 'user', 'principalId' => (string) $this->userId('demo'), 'role' => 'app:doc_drawer:drawer_admin'],
                    ['principalType' => 'user', 'principalId' => (string) $this->userId('demo-tenant-admin'), 'role' => 'app:doc_drawer:drawer_admin'],
                    ['principalType' => 'user', 'principalId' => (string) $this->userId('maya'), 'role' => 'app:doc_drawer:drawer_author'],
                    ['principalType' => 'user', 'principalId' => (string) $this->userId('sofia'), 'role' => 'app:doc_drawer:drawer_publisher'],
                ],
            ]);

            // 12) Published revision snapshot manifest with an attached PDF and a cryptographic ES256 signature.
            $snapshotPage = $this->app->drawerService->createNode($ctx, $drawer['id'], [
                'type' => 'page', 'title' => 'Signed snapshot manifest verification', 'parentId' => $filesFolder['node']['id'],
                'markdown' => "# Signed snapshot manifest verification\n\nThis published revision carries a PDF snapshot manifest with an approval audit trail and an ES256 browser-style signature.\n",
                'message' => 'Signed snapshot verification fixture',
            ]);
            $publish($snapshotPage['node']['id']);
            $snapshotDetail = $this->app->drawerService->showNode($ctx, $snapshotPage['node']['id']);
            $snapshotRevisionId = (string) ($snapshotDetail['publishedRevision']['id'] ?? $snapshotDetail['revision']['id'] ?? '');
            if ($snapshotRevisionId !== '') {
                $pdfFixture = "%PDF-1.4\n% Tiny Tickets Doc Drawer verification snapshot\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";
                $snapshotManifest = $this->app->drawerService->createManifest($ctx, $snapshotPage['node']['id'], [
                    'revisionId' => $snapshotRevisionId,
                    'pdfBytes' => $pdfFixture,
                    'pdfFilename' => 'verification-signed-snapshot.pdf',
                ]);
                $signingKey = @openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
                if ($signingKey !== false) {
                    $privatePem = '';
                    @openssl_pkey_export($signingKey, $privatePem);
                    $details = @openssl_pkey_get_details($signingKey);
                    $ec = is_array($details) && is_array($details['ec'] ?? null) ? $details['ec'] : null;
                    $signature = '';
                    if ($ec !== null && isset($ec['x'], $ec['y']) && @openssl_sign((string) $snapshotManifest['hash'], $signature, $privatePem, OPENSSL_ALGO_SHA256)) {
                        $b64url = static fn (string $bytes): string => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
                        $this->app->drawerService->addManifestSignature($ctx, (string) $snapshotManifest['id'], [
                            'algorithm' => 'ES256',
                            'signatureBase64' => base64_encode($signature),
                            'publicKeyJwk' => [
                                'kty' => 'EC', 'crv' => 'P-256',
                                'x' => $b64url((string) $ec['x']), 'y' => $b64url((string) $ec['y']),
                            ],
                            'keyLabel' => 'Demo verification signing key',
                        ]);
                    }
                }
            }
            // 13) Built-in Scope Crepe project-items connector embed snapshot page.
            $verProjectId = null;
            foreach ($this->app->projectsRepo->forTenant($this->tenantId) as $project) {
                if ($project->key === 'VER') {
                    $verProjectId = $project->id;
                    break;
                }
            }
            if ($verProjectId !== null) {
                $scopeConnectorPage = $this->app->drawerService->createNode($ctx, $drawer['id'], [
                    'type' => 'page', 'title' => 'Scope Crepe connector embed verification', 'parentId' => $filesFolder['node']['id'],
                    'markdown' => "# Scope Crepe connector embed verification\n\nThis published revision freezes a built-in Scope Crepe project-items connector table:\n\n:::connector{\"connector\":\"scope_crepe.project_items\",\"projectId\":\"" . $verProjectId . "\",\"mode\":\"snapshot\",\"title\":\"VER project items\"}\n",
                    'message' => 'Scope Crepe built-in connector embed verification fixture',
                ]);
                $publish($scopeConnectorPage['node']['id']);
            }
            // 14) Archived folder/page/file fixture for the Doc Drawer archive and restore workflow.
            $archivedFixture = $this->app->drawerService->createNode($ctx, $drawer['id'], [
                'type' => 'page', 'title' => 'Archived verification page', 'parentId' => $filesFolder['node']['id'],
                'markdown' => "# Archived verification page\n\nThis page is a standing fixture for the Doc Drawer archive/restore workflow. Restore it to return it to the active tree.\n",
                'message' => 'Archived Doc Drawer fixture',
            ]);
            $this->app->drawerService->setNodeArchived($ctx, $archivedFixture['node']['id'], true);

            // 15) Inactive sample external connector definition (credentials are added by administrators in the Connectors modal).
            if ($this->app->drawerConnectors->exportConnectorsForTenant($this->tenantId) === []) {
                $this->app->drawerConnectors->createConnector($ctx, [
                    'name' => 'Example Jira (inactive sample)',
                    'type' => 'jira',
                    'description' => 'Sample admin-managed Jira connector definition. Configure a base URL and credentials, then activate it for snapshot/live embeds.',
                    'baseUrl' => 'https://jira.example.com',
                    'authMode' => 'none',
                    'headers' => [],
                    'operations' => [],
                    'rateLimitPerMinute' => 30,
                    'active' => false,
                ]);
            }
        } catch (\Throwable $e) {
            // Keep demo seeding resilient if optional verification drawer fixtures cannot be created.
        }
    }

    /**
     * Standing privacy request centre fixtures covering request types, states,
     * verification, release, restriction and erasure/anonymisation.
     */
    private function seedVerificationPrivacy(): void
    {
        try {
            $ctx = $this->ctx;
            $tenantId = $this->tenantId;
            $frontend = $this->app->privacyRequests;
            $mkTicket = function (string $title, string $name, string $email) use ($ctx): void {
                $this->app->ticketService->create($ctx, [
                    'title' => $title,
                    'description' => 'Privacy verification fixture incident for ' . $email . '.',
                    'category' => 'other', 'impact' => 'low', 'urgency' => 'low', 'channel' => 'phone',
                    'requesterName' => $name, 'requesterEmail' => $email, 'notifyRequester' => false,
                ]);
            };
            $mk = function (string $type, string $name, string $email, string $details) use ($frontend): \TinyTickets\Dto\PrivacyRequestDTO {
                $result = $frontend->submit([
                    'type' => $type, 'name' => $name, 'email' => $email, 'details' => $details, 'tenant' => $this->tenantSlug,
                ], '127.0.0.1');
                $request = $frontend->lookup($this->tenantId, (string) $result['reference']);
                if ($request === null) {
                    throw new \RuntimeException('Privacy fixture request was not created.');
                }
                return $request;
            };

            // Pending verification + overdue fixture.
            $pending = $mk('restriction', 'Pending Person', 'privacy.pending@northwind.example', 'Please restrict processing of my support records while I verify my identity.');
            $pending->submittedAt = gmdate('Y-m-d\TH:i:s.000\Z', time() - 38 * 86400);
            $pending->receivedAt = $pending->submittedAt;
            $pending->dueAt = gmdate('Y-m-d\TH:i:s.000\Z', time() - 8 * 86400);
            $pending->updatedAt = $pending->submittedAt;
            $frontend->save($pending);

            // Verified request awaiting handler progress.
            $verifiedOnly = $mk('access', 'Verified Person', 'privacy.verified@northwind.example', 'Please confirm my verified access request is queued for handling.');
            $frontend->manualVerify($ctx, $verifiedOnly->id, ['method' => 'email_token']);

            // Completed access request with prepared, released and downloadable export.
            $mkTicket('Privacy access fixture incident', 'Access Person', 'privacy.access@northwind.example');
            $access = $mk('access', 'Access Person', 'privacy.access@northwind.example', 'Please provide a copy of the personal data held about me.');
            $frontend->manualVerify($ctx, $access->id, ['method' => 'email_token', 'note' => 'Verification email confirmed for demo fixture.']);
            $frontend->prepareExport($ctx, $access->id, ['includeInternalNotes' => false]);
            $frontend->update($ctx, $access->id, ['action' => 'release_export']);
            $frontend->update($ctx, $access->id, ['action' => 'update_status', 'status' => 'completed', 'outcomeMessage' => 'Your subject access export was released via a short-lived signed download link.']);

            // Verified in-progress access/portability request with a ready export awaiting release.
            $mkTicket('Privacy export ready fixture incident', 'Export Person', 'privacy.export@northwind.example');
            $ready = $mk('portability', 'Export Person', 'privacy.export@northwind.example', 'Please provide a portable machine-readable copy of my data.');
            $frontend->manualVerify($ctx, $ready->id, ['method' => 'email_token']);
            $frontend->prepareExport($ctx, $ready->id, ['includeInternalNotes' => false]);
            $frontend->update($ctx, $ready->id, ['action' => 'release_export']);

            // Active processing restriction fixture.
            $mkTicket('Privacy restriction fixture incident', 'Restricted Person', 'privacy.restricted@northwind.example');
            $restriction = $mk('restriction', 'Restricted Person', 'privacy.restricted@northwind.example', 'Please restrict processing and stop automated service update emails.');
            $frontend->manualVerify($ctx, $restriction->id, ['method' => 'manual', 'note' => 'Identity checked by phone callback.']);
            $frontend->update($ctx, $restriction->id, ['action' => 'apply_restriction', 'note' => 'Restriction applied for demo fixture.']);

            // Completed erasure/anonymisation fixture.
            $mkTicket('Privacy erasure fixture incident', 'Erased Person', 'privacy.erased@northwind.example');
            $erasure = $mk('erasure', 'Erased Person', 'privacy.erased@northwind.example', 'Please erase my personal data where no retention obligation applies.');
            $frontend->manualVerify($ctx, $erasure->id, ['method' => 'email_token']);
            $frontend->erasurePreview($ctx, $erasure->id);
            $frontend->executeErasure($ctx, $erasure->id, ['confirm' => true]);

            // Applied rectification fixture.
            $mkTicket('Privacy rectification fixture incident', 'Old Rectify Name', 'privacy.rectify@northwind.example');
            $rectify = $mk('rectification', 'Old Rectify Name', 'privacy.rectify@northwind.example', 'Please correct my contact name and phone number.');
            $frontend->manualVerify($ctx, $rectify->id, ['method' => 'email_token']);
            $frontend->update($ctx, $rectify->id, ['action' => 'apply_rectification', 'fields' => ['name' => 'Corrected Rectify Name', 'phone' => '+44 20 7946 0999']]);
            $frontend->update($ctx, $rectify->id, ['action' => 'update_status', 'status' => 'completed', 'outcomeMessage' => 'Your correction request was applied to matching incident and contact records.']);

            // Objection in progress and complaint withdrawn fixtures.
            $objection = $mk('objection', 'Objecting Person', 'privacy.objection@northwind.example', 'I object to automated processing of my incident data for reporting.');
            $frontend->manualVerify($ctx, $objection->id, ['method' => 'manual']);
            $frontend->update($ctx, $objection->id, ['action' => 'update_status', 'status' => 'in_progress', 'note' => 'Objection routed to privacy officer review.']);
            $complaint = $mk('complaint', 'Complaint Person', 'privacy.complaint@northwind.example', 'General privacy enquiry about how email notifications are handled.');
            $frontend->update($ctx, $complaint->id, ['action' => 'update_status', 'status' => 'withdrawn', 'note' => 'Requester withdrew the enquiry.']);

            // Rejected request fixture and consent withdrawal fixture.
            $rejected = $mk('access', 'Rejected Person', 'privacy.rejected@northwind.example', 'Please send me all records matching my email address.');
            $frontend->manualVerify($ctx, $rejected->id, ['method' => 'manual']);
            $frontend->update($ctx, $rejected->id, ['action' => 'update_status', 'status' => 'rejected', 'outcomeMessage' => 'We could not verify the identity or scope of this request; contact the privacy team for assistance.']);
            $consent = $mk('consent_withdrawal', 'Consent Person', 'privacy.consent@northwind.example', 'Please withdraw my consent for email updates.');
            $frontend->manualVerify($ctx, $consent->id, ['method' => 'email_token']);
            $frontend->update($ctx, $consent->id, ['action' => 'withdraw_consent']);
            $frontend->update($ctx, $consent->id, ['action' => 'update_status', 'status' => 'completed', 'outcomeMessage' => 'Email updates have been withdrawn for matching records.']);

            // Cross-app subject fixture: Emma has a demo account, incidents, Work Plaza inventory and Doc Drawer activity.
            $crossApp = $mk('access', 'Emma Clarke', 'emma.clarke@northwind.example', 'Please provide a copy of my personal data across the demo apps.');
            $frontend->manualVerify($ctx, $crossApp->id, ['method' => 'manual', 'note' => 'Cross-app provider coverage demo fixture.']);
        } catch (\Throwable $e) {
            error_log('[tiny-tickets] privacy verification fixtures skipped: ' . $e->getMessage());
        }
    }

    /** Seed a small Doc Drawer documentation workspace for the demo tenant. */
    private function seedDocDrawer(): void
    {
        try {
            $this->app->store->mutateTenant($this->tenantId, 'workspace_plugins.json', static function (array &$doc): void {
                $enabled = is_array($doc['enabled'] ?? null) ? array_values(array_map('strval', $doc['enabled'])) : [];
                if (!in_array('scope_crepe', $enabled, true)) {
                    $enabled[] = 'scope_crepe';
                }
                if (!in_array('doc_drawer', $enabled, true)) {
                    $enabled[] = 'doc_drawer';
                }
                $doc['version'] = 1;
                $doc['enabled'] = $enabled;
                $doc['updatedAt'] = Dates::now();
            }, ['version' => 1, 'enabled' => []]);
            $drawer = $this->app->drawerService->createDrawer($this->ctx, [
                'key' => 'OPS',
                'name' => 'Service Operations Documentation',
                'description' => 'Runbooks, service handover notes and maintenance summaries for the Northwind service desk.',
                'visibility' => 'tenant',
            ]);
            $folder = $this->app->drawerService->createNode($this->ctx, $drawer['id'], [
                'type' => 'folder',
                'title' => 'Core services',
            ]);
            $handover = $this->app->drawerService->createNode($this->ctx, $drawer['id'], [
                'type' => 'page',
                'title' => 'Core service handover',
                'parentId' => $folder['node']['id'],
                'markdown' => "# Core service handover\n\n## Service overview\n\nNorthwind operates the core collaboration, payroll and customer service platforms for managed-service customers.\n\n## Key contacts\n\n- Service desk: `servicedesk@northwind.example`\n- Infrastructure escalation: Infrastructure team support queue\n\n## Maintenance windows\n\n| Service | Window | Notes |\n| --- | --- | --- |\n| Network | Sunday 01:00-04:00 UTC | Change approved via CAB |\n| Payroll | Last Sunday of month | Batch freeze during run |\n\n## Runbook checklist\n\n- Confirm monitoring and backups are healthy\n- Check open major incidents and problems\n- Record handover notes in this drawer\n",
                'message' => 'Initial handover documentation',
            ]);
            $vpn = $this->app->drawerService->createNode($this->ctx, $drawer['id'], [
                'type' => 'page',
                'title' => 'VPN maintenance summary',
                'parentId' => $folder['node']['id'],
                'markdown' => "# VPN maintenance summary\n\n## Summary\n\nRemote access concentrator firmware was upgraded during the scheduled maintenance window.\n\n## Verification\n\n- Reconnect test from representative clients\n- Health checks on both gateways\n- Updated KCS article linked from the service desk\n\nSee also the Core service handover page for escalation contacts.\n",
                'message' => 'Maintenance summary draft',
            ]);
            $approverCtx = $this->roleContext('demo-tenant-admin');
            if ($approverCtx->user->id === $this->ctx->user->id) {
                $approverCtx = $this->roleContext('demo-drawer-owner');
            }
            foreach ([$handover['node']['id'], $vpn['node']['id']] as $demoPageId) {
                $this->app->drawerService->workflow($this->ctx, $demoPageId, ['action' => 'submit', 'note' => 'Demo content ready for review']);
                $this->app->drawerService->workflow($approverCtx, $demoPageId, ['action' => 'approve', 'note' => 'Approved demo content']);
                $this->app->drawerService->workflow($this->ctx, $demoPageId, ['action' => 'publish']);
            }
        } catch (\Throwable $e) {
            // Keep demo seeding resilient if optional Doc Drawer content cannot be created.
        }
    }

    /** Seed a small Scope Crepe delivery workspace for the demo tenant. */
    private function seedProjects(): void
    {
        try {
            $this->app->store->mutateTenant($this->tenantId, 'workspace_plugins.json', static function (array &$doc): void {
                $doc['version'] = 1;
                $doc['enabled'] = ['scope_crepe', 'work_plaza'];
                $doc['updatedAt'] = Dates::now();
            }, ['version' => 1, 'enabled' => []]);
            $demoId = $this->userId('demo');
            $mayaId = $this->userId('maya');
            $oliverId = $this->userId('oliver');
            $ctx = $this->ctx;
            $start = $this->date(-7);
            $end = $this->date(7);
            $project = $this->app->projectService->create($ctx, [
                'key' => 'NSP',
                'name' => 'Northwind Service Portal',
                'description' => 'Improve the customer service portal experience and self-service status tracking.',
                'type' => 'scrum',
                'status' => 'active',
                'leadId' => $mayaId,
                'memberIds' => array_values(array_filter([$demoId, $mayaId, $oliverId])),
                'startDate' => $this->date(-30),
                'targetDate' => $this->date(75),
                'sprintLengthDays' => 14,
                'hourlyRate' => 95,
                'currency' => 'USD',
            ]);
            $epic = $this->app->workItemService->create($ctx, $project->id, [
                'title' => 'Give customers clear request status and updates',
                'type' => 'epic',
                'status' => 'in_progress',
                'priority' => 'high',
                'description' => 'Customers should see the latest state of their request without contacting the desk.',
                'startDate' => $this->date(-14),
                'dueDate' => $this->date(45),
            ]);
            $story = $this->app->workItemService->create($ctx, $project->id, [
                'title' => 'Show latest request status on the portal',
                'type' => 'story',
                'status' => 'ready',
                'priority' => 'high',
                'epicId' => $epic->id,
                'assigneeId' => $oliverId,
                'storyPoints' => 5,
                'description' => 'Display the current state and next expected update for a customer\'s open requests.',
                'acceptanceCriteria' => 'Status is visible on mobile and desktop; last updated time is shown.',
                'labels' => ['portal', 'customer'],
            ]);
            $this->app->workItemService->create($ctx, $project->id, [
                'title' => 'Reduce repeat status-check contacts',
                'type' => 'task',
                'status' => 'backlog',
                'priority' => 'medium',
                'epicId' => $epic->id,
                'estimateHours' => 12,
                'description' => 'Add a proactive portal notification when an incident is assigned or resolved.',
            ]);
            $sprint = $this->app->sprintService->create($ctx, $project->id, [
                'name' => 'Sprint 1 - Portal status',
                'goal' => 'Let customers see reliable request status on the portal.',
                'startDate' => $start,
                'endDate' => $end,
                'capacityPoints' => 20,
            ]);
            $this->app->workItemService->update($ctx, $story->id, ['sprintId' => $sprint->id]);
            $this->app->sprintService->start($ctx, $sprint->id);
            $today = $this->date(0);
            $this->app->standupService->save($ctx, $project->id, [
                'date' => $today,
                'yesterday' => 'Finished the status card layout review with the service desk.',
                'today' => 'Connect the status card to the request timeline API.',
                'blockers' => '',
            ]);
            if ($mayaId !== null) {
                // Seed a second team member's private preparation note directly.
                $this->app->standupsRepo->save(new \TinyTickets\Dto\StandupDTO(
                    Ids::new('std'), $this->tenantId, $project->id, $today, $mayaId,
                    'Reviewed customer feedback on status updates.',
                    'Agree acceptance criteria for the notification story with the team.',
                    '', Dates::now(), Dates::now()
                ));
                $this->app->standupService->setOrder($ctx, $project->id, [
                    'date' => $today,
                    'speakingOrder' => array_values(array_filter([$mayaId, $oliverId, $demoId])),
                    'timerSeconds' => 120,
                ]);
            }
            // One-way pointers from an incident and a problem to why this work exists.
            $incidents = $this->app->ticketsRepo->forTenant($this->tenantId);
            if ($incidents !== []) {
                $incident = $incidents[0];
                $incident->projectId = $project->id;
                $incident->workItemId = $story->id;
                $this->app->ticketsRepo->save($incident);
            }
            $problems = $this->app->problemsRepo->forTenant($this->tenantId);
            if ($problems !== []) {
                $problem = $problems[0];
                $problem->projectId = $project->id;
                $this->app->problemsRepo->save($problem);
            }
        } catch (\Throwable $e) {
            // Keep demo seeding resilient if optional project demo data cannot be created.
        }
    }

    /** Seed a small Sale Sail CRM pipeline (isolated prospects plus one qualified opportunity). */
    private function seedSaleSail(): void
    {
        try {
            $tenantId = $this->tenantId;
            if ($this->app->saleSailRepo->leadsForTenant($tenantId) !== []) {
                return;
            }
            $this->app->store->mutateTenant($tenantId, 'workspace_plugins.json', static function (array &$doc): void {
                $enabled = is_array($doc['enabled'] ?? null) ? array_values(array_map('strval', $doc['enabled'])) : [];
                foreach (['tiny_tickets', 'work_plaza', 'scope_crepe', 'doc_drawer', 'sale_sail'] as $id) {
                    if (!in_array($id, $enabled, true)) {
                        $enabled[] = $id;
                    }
                }
                $doc['version'] = 1;
                $doc['appsVersion'] = 2;
                $doc['enabled'] = array_values(array_unique($enabled));
                $doc['updatedAt'] = Dates::now();
            }, ['version' => 1, 'enabled' => []]);
            $now = Dates::now();
            $ownerId = $this->userId('demo-sales-rep') ?? $this->userId('demo');
            $managerId = $this->userId('demo-sales-manager') ?? $ownerId;
            $salesTeamId = $this->groupId('sales');
            $campaign = new SaleSailCampaignDTO(
                id: Ids::new('ssm'), tenantId: $tenantId, name: 'Managed Service Desk - Q3 outbound', product: 'Managed Service Desk',
                context: 'Outbound campaign to operations and IT leaders at growing companies. Lead with slow triage, shared-inbox pain and predictable per-user support.',
                keyMessages: 'One service desk for every site; faster response; predictable pricing; UK-based support.',
                objectionHandling: 'Already have a provider: ask what would trigger a review before renewal. No budget: ask what range makes it a clear yes and who signs it off.',
                callScript: "Hi {{firstName}}, I am calling {{company}} about {{product}}. We help teams with {{interest}} by giving them one service desk with predictable support.\n\nDiscovery: What happens today when someone has an IT issue?\n\nNext: {{nextStep}}",
                materials: [['label' => 'Managed Service Desk one-pager', 'url' => 'https://example.invalid/one-pager'], ['label' => 'Security overview', 'url' => 'https://example.invalid/security']],
                infoPackageSubject: 'Information pack for {{company}}',
                infoPackageBody: "Hi {{firstName}},\n\nAs discussed, here is the information pack for {{company}}.\n\nBest regards",
                createdAt: $now, updatedAt: $now
            );
            $this->app->saleSailRepo->saveCampaign($campaign);
            $companyA = new SaleSailCompanyDTO(Ids::new('ssc'), $tenantId, 'Harbour Logistics Ltd', 'https://harbour-logistics.example', 'Transport & logistics', '+44 20 7946 0110', 'Bristol', 'United Kingdom', 'prospect', 'outbound_call', 'Regional freight operator evaluating a managed service desk pilot.', null, null, $now, $now);
            $contactA = new SaleSailContactDTO(Ids::new('ssp'), $tenantId, $companyA->id, 'Priya Nair', 'priya.nair@harbour-logistics.example', '+44 7700 900110', 'Operations Director', 'Decision maker for service operations.', 'outbound_call', null, null, $now, $now);
            $companyA->teamId = $salesTeamId;
            $contactA->teamId = $salesTeamId;
            $this->app->saleSailRepo->saveCompany($companyA);
            $this->app->saleSailRepo->saveContact($contactA);
            $checklistNew = ['research_company' => true, 'find_decision_maker' => true, 'confirm_person' => true];
            $leadNew = new SaleSailLeadDTO(Ids::new('ssl'), $tenantId, $companyA->id, $contactA->id, $companyA->name, $contactA->name, $contactA->email, $contactA->phone, $contactA->jobTitle, 'outbound_call', 'working', 'warm', $ownerId, 24000.0, 'EUR', 'Uses a shared inbox for IT issues; frustrated by slow triage.', 'Book a 20-minute discovery call for Tuesday morning.', $checklistNew, null, null, null, null, null, null, $now, $now, 'Slow triage and shared inbox pain', null, 'Cut triage delays and give staff a single service desk', 'Before the Q3 renewal', '', $this->date(2) . 'T09:30:00.000Z', 'call', 0, '', false, '', '', $campaign->id, 'Regional freight operator with two depots using a shared mailbox.', 'Priya owns service operations and is the main decision maker.');
            $leadNew->teamId = $salesTeamId;
            $this->app->saleSailRepo->saveLead($leadNew);

            $companyB = new SaleSailCompanyDTO(Ids::new('ssc'), $tenantId, 'Meadow Retail Group', 'https://meadow-retail.example', 'Retail', '+44 20 7946 0120', 'Manchester', 'United Kingdom', 'active', 'referral', 'Existing customer expansion: interested in a service desk uplift.', null, null, $now, $now);
            $contactB = new SaleSailContactDTO(Ids::new('ssp'), $tenantId, $companyB->id, 'Tom Alvarez', 'tom.alvarez@meadow-retail.example', '+44 7700 900120', 'Head of IT Service', 'Technical evaluator and budget holder for the uplift.', 'referral', null, null, $now, $now);
            $companyB->teamId = $salesTeamId;
            $contactB->teamId = $salesTeamId;
            $this->app->saleSailRepo->saveCompany($companyB);
            $this->app->saleSailRepo->saveContact($contactB);
            $allDone = [];
            foreach ($this->app->saleSailService->checklistTemplate() as $item) {
                $allDone[$item['id']] = true;
            }
            $leadQualified = new SaleSailLeadDTO(Ids::new('ssl'), $tenantId, $companyB->id, $contactB->id, $companyB->name, $contactB->name, $contactB->email, $contactB->phone, $contactB->jobTitle, 'referral', 'qualified', 'hot', $managerId, 36000.0, 'EUR', 'Wants a six-month managed service desk pilot with quarterly review.', 'Confirm start date and prepare draft contract.', $allDone, null, null, null, null, null, null, $now, $now, 'Wants a six-month managed service desk pilot with quarterly review.', null, 'Wants a six-month managed service desk pilot with quarterly review.', 'Q3 pilot start after budget approval', '35-40k EUR annual', $this->date(3) . 'T14:00:00.000Z', 'call', 0, '', false, '', '', $campaign->id, 'Retail group expanding service desk to stores.', 'Tom is technical evaluator and budget holder.');
            $leadQualified->teamId = $salesTeamId;
            $this->app->saleSailRepo->saveLead($leadQualified);

            $opportunity = new SaleSailOpportunityDTO(Ids::new('sso'), $tenantId, $leadQualified->id, 'Meadow Retail - service desk uplift', $companyB->name, $contactB->name, $contactB->email, 'proposal', 36000.0, 'EUR', 50, $this->date(21), $managerId, 'Sent proposal; follow up on Thursday to confirm the start date.', 'Pilot proposal shared with Tom.', '', $allDone, null, $now, $now);
            $opportunity->teamId = $salesTeamId;
            $this->app->saleSailRepo->saveOpportunity($opportunity);
            $harbourOpportunity = new SaleSailOpportunityDTO(
                Ids::new('sso'), $tenantId, $leadNew->id, 'Harbour Logistics - discovery opportunity',
                $companyA->name, $contactA->name, $contactA->email, 'qualification', 24000.0, 'EUR', 25,
                $this->date(14), $ownerId, 'Book a 20-minute discovery call for Tuesday morning.',
                'Early opportunity prepared alongside the discovery offer.', '', $checklistNew, null, $now, $now
            );
            $harbourOpportunity->teamId = $salesTeamId;
            $this->app->saleSailRepo->saveOpportunity($harbourOpportunity);
            $this->app->saleSailRepo->saveOffer(new SaleSailOfferDTO(
                id: Ids::new('ssf'), tenantId: $tenantId, leadId: $leadQualified->id, opportunityId: $opportunity->id,
                title: 'Meadow Retail - pilot offer', amount: 36000.0, currency: 'EUR', status: 'prepared',
                offerType: 'formal',
                notes: 'Six-month managed service desk pilot; quarterly service review included.',
                bodyText: "Hi Tom,\n\nThank you for reviewing our proposal. This offer covers a six-month managed service desk pilot across your stores, including quarterly service reviews and predictable per-user pricing.\n\nPlease confirm the start date and we will schedule kick-off.\n\nBest regards",
                createdAt: $now, updatedAt: $now
            ));
            $this->app->saleSailRepo->saveOffer(new SaleSailOfferDTO(
                id: Ids::new('ssf'), tenantId: $tenantId, leadId: $leadQualified->id, opportunityId: $opportunity->id,
                title: 'Meadow Retail - initial indication', amount: 33000.0, currency: 'EUR', status: 'superseded',
                offerType: 'preliminary',
                notes: 'Earlier indication before adding out-of-hours cover and quarterly reviews.',
                bodyText: "Hi Tom,\n\nHere is the initial indication for the managed service desk pilot before out-of-hours cover and quarterly reviews were added.\n\nBest regards",
                createdAt: $now, updatedAt: $now
            ));
            $pendingOffer = new SaleSailOfferDTO(
                id: Ids::new('ssf'), tenantId: $tenantId, leadId: $leadNew->id, opportunityId: $harbourOpportunity->id,
                title: 'Harbour Logistics - discovery offer', amount: 24000.0, currency: 'EUR', status: 'pending_approval',
                offerType: 'formal',
                notes: 'Prepared by the demo sales rep for manager approval.',
                bodyText: "Hi Priya,\n\nThanks for the discovery call. Based on your priorities around slow triage and shared-inbox pain, this offer covers a managed service desk for both depots with predictable per-user pricing.\n\nThe attached PDF summarises scope, assumptions and validity.\n\nBest regards",
                createdAt: $now, updatedAt: $now, submittedById: $ownerId, submittedAt: $now,
            );
            $this->app->saleSailRepo->saveOffer($pendingOffer);
            try {
                $this->app->attachmentService->storeBytes(
                    $this->ctx,
                    'sale_sail_offer',
                    $pendingOffer->id,
                    'harbour-logistics-discovery-offer.pdf',
                    "%PDF-1.4\n% Sale Sail demo offer PDF fixture\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n",
                    'Demo Sale Sail offer PDF awaiting approval'
                );
            } catch (\Throwable) {
            }

            $this->app->saleSailRepo->saveActivity(new SaleSailActivityDTO(Ids::new('ssa'), $tenantId, $leadNew->id, null, 'call', 'Discovery call with Priya Nair', 'Discussed current triage pain and agreed to a follow-up demo.', 'outbound', null, null, $ownerId, 'manual', null, $now, $now));
            $this->app->saleSailRepo->saveActivity(new SaleSailActivityDTO(Ids::new('ssa'), $tenantId, $leadQualified->id, $opportunity->id, 'email', 'Proposal sent', 'Pilot proposal and service catalogue sent for review.', 'outbound', null, null, $ownerId, 'manual', null, $now, $now));

            // Sale Sail plain-text CRM mail fixture: converted inbound HTML reply + sent reply with a protected text attachment.
            $mailAccounts = $this->app->mailQueuesRepo->forTenant($tenantId);
            $mailAccount = $mailAccounts[0] ?? $this->app->mailQueueService->ensureDefault($tenantId, $this->tenantName, $this->tenantSlug);
            if ($mailAccount !== null) {
                $this->app->saleSailRepo->saveMailSettings($tenantId, [
                    'defaultAccountId' => $mailAccount->id,
                    'allowedDomains' => [],
                    'unknownSenderPolicy' => 'create_lead',
                    'sharingMode' => 'team_shared',
                    'updatedAt' => $now,
                    'updatedById' => $ownerId,
                ]);
            }
            $fixtureTag = substr(hash('sha256', $tenantId), 0, 8);
            $mailThread = new SaleSailMailThreadDTO(
                id: Ids::new('sst'), tenantId: $tenantId, subject: 'Discovery follow-up - Harbour Logistics',
                leadId: $leadNew->id, opportunityId: null, companyId: $companyA->id, contactId: $contactA->id,
                ownerId: $ownerId, lastMessageAt: $now, messageCount: 2, createdAt: $now, updatedAt: $now
            );
            $mailThread->teamId = $salesTeamId;
            $this->app->saleSailRepo->saveMailThread($mailThread);
            $inboundMessage = new SaleSailMailMessageDTO(
                id: Ids::new('sse'), tenantId: $tenantId, threadId: $mailThread->id,
                accountId: $mailAccount?->id, accountEmail: $mailAccount?->email ?? 'sales@northwind.example',
                direction: 'inbound', status: 'received', fromEmail: $contactA->email, fromName: $contactA->name,
                toEmails: [$mailAccount?->email ?? 'sales@northwind.example'], ccEmails: [],
                subject: 'Discovery follow-up - Harbour Logistics',
                bodyText: "Thanks for the call. Could you send the managed service desk information pack?\n\nPriya",
                messageId: '<demo-sale-sail-inbound-' . $fixtureTag . '@harbour-logistics.example>',
                inReplyTo: '', references: '', ownerId: $ownerId, source: 'inbound_email',
                error: null, transport: null, attempts: 0, leaseToken: null, leaseExpiresAt: null,
                sentAt: null, receivedAt: $now, createdAt: $now, updatedAt: $now
            );
            $this->app->saleSailRepo->saveMailMessage($inboundMessage);
            $outboundMessage = new SaleSailMailMessageDTO(
                id: Ids::new('sse'), tenantId: $tenantId, threadId: $mailThread->id,
                accountId: $mailAccount?->id, accountEmail: $mailAccount?->email ?? 'sales@northwind.example',
                direction: 'outbound', status: 'sent', fromEmail: $mailAccount?->email ?? 'sales@northwind.example',
                fromName: $mailAccount?->name ?? 'Sale Sail',
                toEmails: [$contactA->email], ccEmails: [],
                subject: 'Re: Discovery follow-up - Harbour Logistics',
                bodyText: "Hi Priya,\n\nThanks for your time today. I have attached the managed service desk one-pager and we can walk through the security overview on our next call.\n\nBest regards",
                messageId: '<demo-sale-sail-outbound-' . $fixtureTag . '@northwind.example>',
                inReplyTo: $inboundMessage->messageId, references: $inboundMessage->messageId,
                ownerId: $ownerId, source: 'manual', error: null, transport: 'smtp', attempts: 1,
                leaseToken: null, leaseExpiresAt: null, sentAt: $now, receivedAt: null, createdAt: $now, updatedAt: $now
            );
            $this->app->saleSailRepo->saveMailMessage($outboundMessage);
            $draftMessage = new SaleSailMailMessageDTO(
                id: Ids::new('sse'), tenantId: $tenantId, threadId: $mailThread->id,
                accountId: $mailAccount?->id, accountEmail: $mailAccount?->email ?? 'sales@northwind.example',
                direction: 'outbound', status: 'draft', fromEmail: $mailAccount?->email ?? 'sales@northwind.example',
                fromName: $mailAccount?->name ?? 'Sale Sail', toEmails: [$contactA->email], ccEmails: [],
                subject: 'Re: Discovery follow-up - Harbour Logistics',
                bodyText: "Hi Priya,\n\nThe information pack is attached. Would Thursday morning work for a short follow-up call?\n\nBest regards",
                messageId: '', inReplyTo: $inboundMessage->messageId, references: $inboundMessage->messageId,
                ownerId: $ownerId, source: 'manual', error: null, transport: null, attempts: 0,
                leaseToken: null, leaseExpiresAt: null, sentAt: null, receivedAt: null, createdAt: $now, updatedAt: $now,
            );
            $this->app->saleSailRepo->saveMailMessage($draftMessage);
            $mailThread->messageCount = 3;
            $mailThread->lastMessageAt = $now;
            $mailThread->updatedAt = $now;
            $this->app->saleSailRepo->saveMailThread($mailThread);
            try {
                $this->app->attachmentService->storeBytes(
                    $this->ctx,
                    'sale_sail_mail_message',
                    $outboundMessage->id,
                    'managed-service-desk-one-pager.txt',
                    "Managed Service Desk one-pager\nOne service desk for every site, faster response and predictable per-user support.\n",
                    'Demo Sale Sail mail attachment'
                );
            } catch (\Throwable) {
            }

            // Prefilled cold-call test table for the demo sales rep: three due leads plus one scheduled callback.
            $coldTable = [
                ['Brightwater Dental', 'Dr Lena Ortiz', 'lena.ortiz@brightwater-dental.example', '+44 20 7946 0311', 'Practice Owner', 'Wants predictable IT support for two clinics', 'Explain managed service desk cover for clinics', 'Shared mailbox and part-time IT helper', 'Practice Manager and Dentists', 'Tue-Thu 09:00-11:00', null],
                ['Kestrel Freight', 'Aisha Rahman', 'aisha.rahman@kestrel-freight.example', '+44 20 7946 0312', 'IT Manager', 'Comparing managed service providers before renewal', 'Offer a quick comparison for their support contract', 'Regional MSP contract due for renewal', 'Procurement and Finance', 'Thu-Fri 10:00-12:00', null],
                ['Orchard & Vale Legal', 'Tom Bennett', 'tom.bennett@orchardvale-legal.example', '+44 20 7946 0313', 'Practice Director', 'Concerned about document and email security', 'Talk through secure managed IT for legal teams', 'Break-fix IT provider', 'Managing Partner', 'Tue 08:30-10:00', null],
                ['Cedar Retail Group', 'Sofia Martins', 'sofia.martins@cedar-retail.example', '+44 20 7946 0314', 'Finance Director', 'Budget planning for next year IT support', 'Share predictable per-user support pricing', 'Ad-hoc support invoices', 'CEO and Store Ops', 'Wed 11:00-13:00', $this->date(1) . 'T10:00:00.000Z'],
            ];
            foreach ($coldTable as $index => $row) {
                $coldCompany = new SaleSailCompanyDTO(Ids::new('ssc'), $tenantId, $row[0], 'https://' . strtolower(str_replace([' ', '&'], ['', ''], $row[0])) . '.example', 'Professional services', '', 'Bristol', 'United Kingdom', 'prospect', 'outbound_call', 'Demo cold-call test contact.', null, null, $now, $now);
                $coldContact = new SaleSailContactDTO(Ids::new('ssp'), $tenantId, $coldCompany->id, $row[1], $row[2], $row[3], $row[4], 'Demo cold-call test contact.', 'outbound_call', null, null, $now, $now);
                $coldCompany->teamId = $salesTeamId;
                $coldContact->teamId = $salesTeamId;
                $this->app->saleSailRepo->saveCompany($coldCompany);
                $this->app->saleSailRepo->saveContact($coldContact);
                $coldChecklist = ['research_company' => true, 'find_decision_maker' => $index % 2 === 0];
                $coldLead = new SaleSailLeadDTO(
                    id: Ids::new('ssl'), tenantId: $tenantId, companyId: $coldCompany->id, contactId: $coldContact->id,
                    companyName: $coldCompany->name, contactName: $coldContact->name, email: $coldContact->email,
                    phone: $coldContact->phone, jobTitle: $coldContact->jobTitle, source: 'outbound_call',
                    status: $index === 0 ? 'new' : 'working', rating: ['warm', 'hot', 'warm', 'hot'][$index] ?? 'warm',
                    ownerId: $ownerId, estimatedValue: [18000.0, 24000.0, 16000.0, 30000.0][$index] ?? 15000.0,
                    currency: 'EUR', notes: 'Sample test contact for cold-call practice.', nextStep: 'Ask about current pain and agree a next step.',
                    checklist: $coldChecklist, createdAt: $now, updatedAt: $now, interest: $row[5], callbackAt: $row[10],
                    callReason: $row[6], timeline: 'Next 1-3 months', budget: '', nextActionAt: $row[10], nextActionType: 'call',
                    callAttempts: 0, bestCallTime: $row[9], doNotCall: false, currentSolution: $row[7], stakeholders: $row[8],
                    campaignId: $campaign->id, companyNotes: 'Demo cold-call test company note.', contactNotes: 'Demo cold-call test contact note.'
                );
                $coldLead->teamId = $salesTeamId;
                $this->app->saleSailRepo->saveLead($coldLead);
            }
        } catch (\Throwable $e) {
            error_log('[tiny-tickets] Sale Sail demo fixture skipped: ' . $e->getMessage());
        }
    }

    /** Standing Governance fixture: one example legal hold and a documented stage-2-ready policy set. */
    private function seedGovernanceLifecycle(): void
    {
        try {
            if ($this->app->archiveHoldService->all($this->tenantId) !== []) {
                return;
            }
            $this->app->dataLifecycleService->createHold($this->ctx, [
                'objectType' => 'all',
                'subjectEmail' => 'demo.hold@northwind.example',
                'subjectName' => 'Demo Retention Subject',
                'reason' => 'Example legal hold: retain matching archive packages until the matter closes.',
                'reference' => 'DEMO-HOLD-001',
            ]);
        } catch (\Throwable $e) {
            error_log('[tiny-tickets] governance hold demo fixture skipped: ' . $e->getMessage());
        }
    }

    /**
     * Standing Governance compliance fixtures: restricted GOV evidence/playbook
     * drawer, derivative ITIL 4/governance pages, a completed assessment with
     * verified manifest/PDF, an overdue cycle, a schedule and a sample finding.
     */
    private function seedGovernanceCompliance(): void
    {
        try {
            $service = $this->services[0] ?? null;
            if ($service === null) {
                return;
            }
            $this->ensureDemoListValue(\TinyTickets\Services\GovernanceComplianceService::OPTION_CLOCK_STAGES, 'Board escalation');
            $managerCtx = $this->roleContext('demo-governance-manager') ?? $this->ctx;
            $riskManagerCtx = $this->roleContext('demo-governance-risk-manager') ?? $managerCtx;
            $reviewerCtx = $this->roleContext('demo-governance-reviewer') ?? $this->ctx;
            $respondentCtx = $this->roleContext('demo-service-owner') ?? $managerCtx;

            // Restricted GOV drawer with derivative ITIL 4/governance playbook pages.
            $drawer = $this->app->drawersRepo->findDrawerByKey($this->tenantId, 'GOV');
            if ($drawer === null) {
                $created = $this->app->drawerService->createDrawer($this->ctx, [
                    'key' => 'GOV',
                    'name' => 'Governance evidence & ITIL 4 playbook',
                    'description' => 'Restricted governance evidence snapshots and derivative ITIL 4/governance playbook. Contains no licensed verbatim source text.',
                    'visibility' => 'restricted',
                ]);
                $drawer = $this->app->drawersRepo->findDrawer($this->tenantId, $created['id']);
            }
            if ($drawer !== null) {
                $this->app->drawerService->ensureGovernanceEvidenceDrawer($this->tenantId, $this->ctx->user->id, $this->ctx->user->name);
                $nodes = $this->app->drawersRepo->nodesForDrawer($this->tenantId, $drawer->id);
                $folder = null;
                foreach ($nodes as $node) {
                    if ($node->type === 'folder' && $node->title === 'ITIL 4 & governance playbook') {
                        $folder = $node;
                        break;
                    }
                }
                if ($folder === null) {
                    $folderRes = $this->app->drawerService->createNode($this->ctx, $drawer->id, ['type' => 'folder', 'title' => 'ITIL 4 & governance playbook']);
                    $folder = $this->app->drawersRepo->findNode($this->tenantId, $folderRes['node']['id']);
                }
                $playbook = $this->app->itsm->get('governance', [])['playbook'] ?? [];
                foreach ((is_array($playbook) ? $playbook : []) as $page) {
                    if (!is_array($page) || !isset($page['title'], $page['markdown'])) {
                        continue;
                    }
                    $title = (string) $page['title'];
                    $existing = null;
                    foreach ($this->app->drawersRepo->nodesForDrawer($this->tenantId, $drawer->id) as $node) {
                        if ($node->type === 'page' && $node->title === $title) {
                            $existing = $node;
                            break;
                        }
                    }
                    if ($existing !== null) {
                        continue;
                    }
                    $parentId = $folder?->id;
                    $group = trim((string) ($page['group'] ?? ''));
                    if ($group !== '' && $folder !== null) {
                        $groupFolder = null;
                        foreach ($this->app->drawersRepo->nodesForDrawer($this->tenantId, $drawer->id) as $node) {
                            if ($node->type === 'folder' && $node->title === $group && $node->parentId === $folder->id) {
                                $groupFolder = $node;
                                break;
                            }
                        }
                        if ($groupFolder === null) {
                            $groupRes = $this->app->drawerService->createNode($this->ctx, $drawer->id, [
                                'type' => 'folder', 'title' => $group, 'parentId' => $folder->id,
                            ]);
                            $groupFolder = $this->app->drawersRepo->findNode($this->tenantId, (string) $groupRes['node']['id']);
                        }
                        $parentId = $groupFolder?->id ?? $parentId;
                    }
                    $createdNode = $this->app->drawerService->createNode($this->ctx, $drawer->id, [
                        'type' => 'page', 'title' => $title, 'parentId' => $parentId,
                        'markdown' => (string) $page['markdown'], 'message' => 'Governance playbook seed',
                    ]);
                    try {
                        $nodeId = $createdNode['node']['id'];
                        $this->app->drawerService->workflow($this->ctx, $nodeId, ['action' => 'submit', 'note' => 'Governance playbook seed']);
                        $this->app->drawerService->workflow($managerCtx, $nodeId, ['action' => 'approve', 'note' => 'Derivative governance playbook approved for demo']);
                        $this->app->drawerService->workflow($managerCtx, $nodeId, ['action' => 'publish', 'note' => 'Published demo playbook']);
                    } catch (\Throwable $e) {
                        error_log('[tiny-tickets] governance playbook publish skipped: ' . $e->getMessage());
                    }
                }
            }

            $existingAssessments = $this->app->governanceComplianceService->allAssessments($this->tenantId);
            $existingSchedules = $this->app->governanceComplianceService->allSchedules($this->tenantId);
            if ($existingAssessments === []) {
                // Completed ITIL 4 service governance review with sealed snapshot + verified manifest/PDF.
                $approved = $this->app->governanceComplianceService->createAssessment($managerCtx, [
                    'templateId' => 'itil4_governance_review', 'subjectType' => 'service', 'subjectId' => $service->id,
                    'assignedUserId' => $respondentCtx->user->id, 'title' => 'Annual ITIL 4 service governance review - ' . $service->name,
                    'dueAt' => $this->date(-5),
                ]);
                $aid = $approved['id'];
                $this->app->governanceComplianceService->saveAnswers($respondentCtx, $aid, ['answers' => [
                    'governing_body' => 4, 'service_owner' => 4, 'value_streams' => 3, 'four_dimensions' => 4, 'kpis' => 3,
                    'incident_problem' => 'implemented', 'change_release' => 'implemented', 'configuration_knowledge' => 'partially_implemented',
                    'supplier_continuity' => 'partially_implemented', 'risk_security' => 'implemented', 'retention_privacy' => 'implemented',
                    'continual_improvement' => 4,
                ]]);
                $this->app->governanceComplianceService->submitAssessment($respondentCtx, $aid);
                $this->app->governanceComplianceService->reviewAssessment($reviewerCtx, $aid, ['action' => 'start_review']);
                $final = $this->app->governanceComplianceService->reviewAssessment($reviewerCtx, $aid, ['action' => 'approve', 'note' => 'Demo approved ITIL 4 governance review']);
                $manifestId = (string) ($final['evidence']['manifestId'] ?? '');
                if ($manifestId !== '') {
                    try {
                        $pdf = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n2 0 obj\n<< /Type /Pages /Kids [3 0 R] /Count 1 >>\nendobj\n3 0 obj\n<< /Type /Page /Parent 2 0 R /MediaBox [0 0 300 144] /Contents 4 0 R >>\nendobj\n4 0 obj\n<< /Length 58 >>\nstream\nBT /F1 12 Tf 20 72 Td (Governance assessment snapshot " . strtoupper(substr($aid, -6)) . ") Tj ET\nendstream\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";
                        $this->app->drawerService->attachManifestPdf($this->ctx, $manifestId, [
                            'pdfBase64' => base64_encode($pdf), 'pdfFilename' => 'governance-assessment-snapshot.pdf',
                        ]);
                    } catch (\Throwable $e) {
                        error_log('[tiny-tickets] governance evidence PDF seed skipped: ' . $e->getMessage());
                    }
                    try {
                        $signedManifest = $this->app->drawerService->showManifest($this->ctx, $manifestId);
                        $manifestHash = (string) ($signedManifest['hash'] ?? '');
                        $signingKey = @openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
                        if ($manifestHash !== '' && $signingKey !== false) {
                            $privatePem = '';
                            @openssl_pkey_export($signingKey, $privatePem);
                            $details = @openssl_pkey_get_details($signingKey);
                            $ec = is_array($details) && is_array($details['ec'] ?? null) ? $details['ec'] : null;
                            $signature = '';
                            if ($ec !== null && isset($ec['x'], $ec['y']) && @openssl_sign($manifestHash, $signature, $privatePem, OPENSSL_ALGO_SHA256)) {
                                $b64url = static fn (string $bytes): string => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
                                $this->app->drawerService->addManifestSignature($this->ctx, $manifestId, [
                                    'algorithm' => 'ES256',
                                    'signatureBase64' => base64_encode($signature),
                                    'publicKeyJwk' => [
                                        'kty' => 'EC', 'crv' => 'P-256',
                                        'x' => $b64url(str_pad((string) $ec['x'], 32, "\0", STR_PAD_LEFT)),
                                        'y' => $b64url(str_pad((string) $ec['y'], 32, "\0", STR_PAD_LEFT)),
                                    ],
                                    'keyLabel' => 'Demo governance signing key',
                                ]);
                            }
                        }
                    } catch (\Throwable $e) {
                        error_log('[tiny-tickets] governance evidence signature seed skipped: ' . $e->getMessage());
                    }
                }

                // Overdue draft screening cycle for service-owner inbox demonstration.
                $this->app->governanceComplianceService->createAssessment($managerCtx, [
                    'templateId' => 'gdpr_pre_pia', 'subjectType' => 'service', 'subjectId' => $service->id,
                    'assignedUserId' => $respondentCtx->user->id, 'title' => 'Quarterly GDPR pre-PIA screening - ' . $service->name,
                    'dueAt' => $this->date(-3),
                ]);
                // Upcoming CIA classification cycle for the yearly service-owner checklist.
                $this->app->governanceComplianceService->createAssessment($managerCtx, [
                    'templateId' => 'gdpr_cia', 'subjectType' => 'service', 'subjectId' => $service->id,
                    'assignedUserId' => $respondentCtx->user->id, 'title' => 'CIA impact classification - ' . $service->name,
                    'dueAt' => $this->date(20),
                ]);
                // Sample remediation finding linked to the approved review.
                $this->app->governanceComplianceService->createFinding($riskManagerCtx, [
                    'assessmentId' => $aid, 'title' => 'Refresh service continuity and DR test evidence',
                    'description' => 'Complete the annual continuity exercise and attach the signed test record to the next governance cycle.',
                    'severity' => 'medium', 'likelihood' => 3, 'impact' => 4, 'treatment' => 'mitigate',
                    'ownerId' => $respondentCtx->user->id, 'dueDate' => $this->date(21),
                ]);
            }
            $existingDemoObligation = false;
            foreach ($this->app->governanceComplianceService->mergedObligationRows($this->tenantId) as $obligation) {
                if (($obligation['title'] ?? '') === 'Demo: service incident notification clock') {
                    $existingDemoObligation = true;
                    break;
                }
            }
            if (!$existingDemoObligation) {
                $this->app->governanceComplianceService->createObligation($riskManagerCtx, [
                    'title' => 'Demo: service incident notification clock',
                    'frameworkId' => 'gdpr',
                    'reference' => 'Demo Art. 33 / NIS2 Art. 23 runbook',
                    'regulator' => 'Demo supervisory authority',
                    'recurrence' => 'event',
                    'evidenceOwnerId' => $managerCtx->user->id,
                    'description' => 'Example tenant-owned obligation applicable only to the demo payments service with editable notification clocks.',
                    'evidence' => 'Incident timeline, decision log and authority notification receipt',
                    'serviceIds' => [$service->id],
                    'notificationClocks' => [
                        ['stage' => 'internal_escalation', 'label' => 'Internal security escalation', 'hours' => 1, 'anchor' => 'awareness', 'recipient' => 'Security on-call', 'notes' => 'Demo internal escalation clock.'],
                        ['stage' => 'supervisory_authority', 'label' => 'Demo authority notification', 'hours' => 48, 'anchor' => 'awareness', 'recipient' => 'Demo supervisory authority', 'notes' => 'Demo tenant-editable 48h clock.'],
                    ],
                    'active' => true,
                ]);
            }
            if ($existingSchedules === []) {
                $this->app->governanceComplianceService->applySchedulePreset($managerCtx, 'service_owner_yearly', [
                    'subjectType' => 'service', 'subjectId' => $service->id, 'subjectName' => $service->name,
                    'assignedUserId' => $respondentCtx->user->id, 'nextDueAt' => $this->date(30),
                ]);
            }
        } catch (\Throwable $e) {
            error_log('[tiny-tickets] governance compliance demo fixture skipped: ' . $e->getMessage());
        }
    }

    /**
     * Stage 1 Skywriter demo fixtures using the deterministic local provider:
     * platform fleet site/cluster/KVM hosts with ILA pointers, host image/config,
     * storage/network/volume/snapshot, VM spec/pool/template/ISO, running and
     * stopped VM shells, a pending high-risk approval/requested operation,
     * metadata-only secret references, usage rollups and quotas. No external
     * infrastructure or secret values are involved.
     */
    private function seedSkywriter(): void
    {
        try {
            if ($this->masterUser === null) {
                return;
            }
            $tenantId = $this->tenantId;
            $this->app->store->mutateTenant($tenantId, 'workspace_plugins.json', static function (array &$doc): void {
                $enabled = is_array($doc['enabled'] ?? null) ? array_values(array_map('strval', $doc['enabled'])) : [];
                foreach (['tiny_tickets', 'work_plaza', 'scope_crepe', 'doc_drawer', 'sale_sail', 'skywriter'] as $id) {
                    if (!in_array($id, $enabled, true)) $enabled[] = $id;
                }
                $doc['version'] = 1;
                $doc['appsVersion'] = 2;
                $doc['enabled'] = array_values(array_unique($enabled));
                $doc['updatedAt'] = Dates::now();
            }, ['version' => 1, 'enabled' => []]);

            $ctx = $this->app->auth->contextForUser($this->masterUser, $tenantId);
            $repo = $this->app->skywriterRepo;
            $svc = $this->app->skywriterService;

            $site = null;
            foreach ($repo->sites() as $row) {
                if ($row->name === 'Northwind Demo London') { $site = $row; break; }
            }
            if ($site === null) {
                $created = $svc->createSite($ctx, [
                    'name' => 'Northwind Demo London', 'location' => 'London, UK',
                    'description' => 'Northwind demo stage 1 Skywriter site (local mock provider).',
                ]);
                $site = $repo->findSite((string) ($created['id'] ?? ''));
            }
            $siteId = $site?->id ?? '';
            if ($siteId === '') return;

            $cluster = null;
            foreach ($repo->clusters() as $row) {
                if ($row->siteId === $siteId && $row->name === 'Northwind Demo Cluster') { $cluster = $row; break; }
            }
            if ($cluster === null) {
                $created = $svc->createCluster($ctx, ['name' => 'Northwind Demo Cluster', 'siteId' => $siteId, 'description' => 'Demo KVM cluster.']);
                $cluster = $repo->findCluster((string) ($created['id'] ?? ''));
            }
            $clusterId = $cluster?->id ?? '';

            $image = null;
            foreach ($repo->hostImages() as $row) {
                if ($row->name === 'Rocky Linux 9 KVM' && $row->version === '9.4') { $image = $row; break; }
            }
            if ($image === null) {
                $created = $svc->createHostImage($ctx, [
                    'name' => 'Rocky Linux 9 KVM', 'version' => '9.4', 'format' => 'qcow2',
                    'sourceUrl' => 'https://images.northwind.example/rocky-9.4.qcow2',
                    'checksum' => 'sha256:demo9kvmimage', 'sizeGiB' => 10,
                    'description' => 'Demo KVM host image metadata (no credentials).',
                ]);
                $image = $repo->findHostImage((string) ($created['id'] ?? ''));
            }
            $imageId = $image?->id ?? '';

            $host1 = null;
            foreach ($repo->hosts() as $row) {
                if ($row->siteId === $siteId && $row->name === 'Northwind Demo KVM 01') { $host1 = $row; break; }
            }
            if ($host1 === null) {
                $created = $svc->createHost($ctx, [
                    'name' => 'Northwind Demo KVM 01', 'siteId' => $siteId, 'clusterId' => $clusterId,
                    'hostname' => 'kvm-01.northwind.example', 'description' => 'Primary demo KVM host.',
                    'cpuCores' => 32, 'memoryGiB' => 256,
                    'ilaRef' => [
                        'id' => 'ila-demo-kvm-01', 'url' => 'https://ila.northwind.example/hosts/ila-demo-kvm-01',
                        'label' => 'Northwind Demo KVM 01',
                    ],
                ]);
                $host1 = $repo->findHost((string) ($created['id'] ?? ''));
            }
            if ($host1 !== null && $host1->state === 'quarantined') {
                $enrolled = $svc->enrollHost($ctx, $host1->id);
                $available = $svc->transitionHost($ctx, $host1->id, ['state' => 'available']);
                $svc->transitionHost($ctx, $host1->id, ['state' => 'ready']);
                $host1 = $repo->findHost($host1->id) ?? $host1;
            }
            $host1Id = $host1?->id ?? '';

            $host2 = null;
            foreach ($repo->hosts() as $row) {
                if ($row->siteId === $siteId && $row->name === 'Northwind Demo KVM 02') { $host2 = $row; break; }
            }
            if ($host2 === null) {
                $created = $svc->createHost($ctx, [
                    'name' => 'Northwind Demo KVM 02', 'siteId' => $siteId, 'clusterId' => $clusterId,
                    'hostname' => 'kvm-02.northwind.example', 'description' => 'Quarantined demo KVM host awaiting enrollment.',
                    'state' => 'quarantined', 'cpuCores' => 16, 'memoryGiB' => 128,
                    'ilaRef' => [
                        'id' => 'ila-demo-kvm-02', 'url' => 'https://ila.northwind.example/hosts/ila-demo-kvm-02',
                        'label' => 'Northwind Demo KVM 02',
                    ],
                ]);
                $host2 = $repo->findHost((string) ($created['id'] ?? ''));
            }
            $host2Id = $host2?->id ?? '';

            $fabric = null;
            foreach ($repo->fabricProfiles() as $row) {
                if ($row->name === 'Northwind Demo OVN Fabric') { $fabric = $row; break; }
            }
            if ($fabric === null) {
                $created = $svc->createFabricProfile($ctx, [
                    'name' => 'Northwind Demo OVN Fabric', 'provider' => 'ovn', 'status' => 'active',
                    'description' => 'Demo overlay fabric profile.',
                ]);
                $fabric = $repo->findFabricProfile((string) ($created['id'] ?? ''));
            }
            $fabricId = $fabric?->id ?? '';

            $config = null;
            foreach ($repo->hostConfigs() as $row) {
                if ($row->name === 'Northwind Demo KVM Profile') { $config = $row; break; }
            }
            if ($config === null) {
                $svc->createHostConfig($ctx, [
                    'name' => 'Northwind Demo KVM Profile', 'siteId' => $siteId, 'clusterId' => $clusterId,
                    'imageId' => $imageId, 'bootMode' => 'pxe', 'cpuCores' => 32, 'memoryGiB' => 256,
                    'numaEnabled' => true, 'networkProfile' => 'Northwind Demo VM Network',
                    'storageProfile' => 'Northwind Demo NVMe', 'description' => 'Demo host configuration profile.',
                ]);
            }

            $storageCluster = null;
            foreach ($repo->storageClusters() as $row) {
                if ($row->siteId === $siteId && $row->name === 'Northwind Demo Ceph') { $storageCluster = $row; break; }
            }
            if ($storageCluster === null) {
                $created = $svc->createStorageCluster($ctx, [
                    'name' => 'Northwind Demo Ceph', 'siteId' => $siteId, 'backend' => 'ceph',
                    'description' => 'Demo Ceph storage cluster.',
                ]);
                $storageCluster = $repo->findStorageCluster((string) ($created['id'] ?? ''));
            }
            $storageClusterId = $storageCluster?->id ?? '';

            $storagePool = null;
            foreach ($repo->storagePools() as $row) {
                if ($row->storageClusterId === $storageClusterId && $row->name === 'Northwind Demo NVMe') { $storagePool = $row; break; }
            }
            if ($storagePool === null) {
                $created = $svc->createStoragePool($ctx, [
                    'name' => 'Northwind Demo NVMe', 'storageClusterId' => $storageClusterId, 'deviceClass' => 'nvme',
                    'replication' => 3, 'capacityGiB' => 4096, 'placementPolicy' => 'NVMe hosts with rack failure domain',
                    'description' => 'Demo NVMe storage pool.',
                ]);
                $storagePool = $repo->findStoragePool((string) ($created['id'] ?? ''));
            }
            $storagePoolId = $storagePool?->id ?? '';

            $network = null;
            foreach ($repo->networks() as $row) {
                if ($row->siteId === $siteId && $row->name === 'Northwind Demo VM Network') { $network = $row; break; }
            }
            if ($network === null) {
                $created = $svc->createNetwork($ctx, [
                    'name' => 'Northwind Demo VM Network', 'siteId' => $siteId, 'fabricProfileId' => $fabricId,
                    'vlan' => 120, 'mtu' => 1500, 'status' => 'active', 'description' => 'Demo VM tenant network.',
                ]);
                $network = $repo->findNetwork((string) ($created['id'] ?? ''));
            }
            $networkId = $network?->id ?? '';

            $subnet = null;
            foreach ($repo->subnets() as $row) {
                if ($row->networkId === $networkId && $row->name === 'Northwind Demo VM Subnet') { $subnet = $row; break; }
            }
            if ($subnet === null) {
                $created = $svc->createSubnet($ctx, [
                    'name' => 'Northwind Demo VM Subnet', 'networkId' => $networkId, 'cidr' => '10.120.0.0/24',
                    'gateway' => '10.120.0.1', 'dnsServers' => ['10.120.0.2'],
                    'allocationStart' => '10.120.0.10', 'allocationEnd' => '10.120.0.200',
                    'dhcpEnabled' => true, 'status' => 'active', 'description' => 'Demo VM subnet.',
                ]);
                $subnet = $repo->findSubnet((string) ($created['id'] ?? ''));
            }
            $subnetId = $subnet?->id ?? '';

            $volume = null;
            foreach ($repo->volumesForTenant($tenantId) as $row) {
                if ($row->name === 'northwind-demo-root-01') { $volume = $row; break; }
            }
            if ($volume === null) {
                $created = $svc->createVolume($ctx, [
                    'name' => 'northwind-demo-root-01', 'storagePoolId' => $storagePoolId, 'sizeGiB' => 40, 'iops' => 5000,
                    'encrypted' => true, 'description' => 'Demo root volume.',
                ]);
                $volume = $repo->findVolume($tenantId, (string) ($created['id'] ?? ''));
            }
            $volumeId = $volume?->id ?? '';

            $snapshot = null;
            foreach ($repo->snapshotsForTenant($tenantId) as $row) {
                if ($row->name === 'northwind-demo-root-01-snap') { $snapshot = $row; break; }
            }
            if ($snapshot === null && $volumeId !== '') {
                $created = $svc->createSnapshot($ctx, [
                    'name' => 'northwind-demo-root-01-snap', 'volumeId' => $volumeId,
                    'description' => 'Demo volume snapshot.',
                ]);
                $snapshot = $repo->findSnapshot($tenantId, (string) ($created['id'] ?? ''));
            }

            // Stage 2 guest image catalog fixtures (#119): tenant and platform curated metadata only.
            $tenantGuestImageId = '';
            foreach ($repo->guestImagesForTenant($tenantId) as $row) {
                if ($row->name === 'Northwind Ubuntu 24.04 Cloud') { $tenantGuestImageId = $row->id; break; }
            }
            if ($tenantGuestImageId === '') {
                try {
                    $created = $svc->createGuestImage($ctx, [
                        'scope' => 'tenant', 'name' => 'Northwind Ubuntu 24.04 Cloud',
                        'description' => 'Curated Ubuntu cloud image metadata for demo cloud-init VMs (no image binary stored).',
                        'distro' => 'ubuntu', 'version' => '24.04', 'release' => 'LTS', 'architecture' => 'x86_64',
                        'format' => 'qcow2', 'sourceType' => 'path',
                        'sourceLocator' => '/var/lib/skywriter/images/northwind-ubuntu-24.04.qcow2',
                        'checksum' => 'sha256:' . hash('sha256', 'northwind-demo-ubuntu-24.04-cloud'),
                        'sizeBytes' => 4 * 1073741824, 'firmwares' => ['bios', 'uefi'],
                        'virtioDrivers' => true, 'cloudInit' => true, 'guestTools' => true,
                        'defaultUser' => 'ubuntu', 'provisioningModes' => ['cloud_init', 'autoinstall'],
                        'status' => 'active', 'metadata' => ['fixture' => 'northwind-demo', 'source' => 'curated'],
                    ]);
                    $tenantGuestImageId = (string) ($created['id'] ?? '');
                } catch (\Throwable $e) {
                    error_log('[tiny-tickets] Skywriter demo tenant guest image skipped: ' . $e->getMessage());
                }
            }
            $platformGuestImageId = '';
            foreach ($repo->platformGuestImages() as $row) {
                if ($row->name === 'Northwind Debian 12 Cloud Base') { $platformGuestImageId = $row->id; break; }
            }
            if ($platformGuestImageId === '') {
                try {
                    $created = $svc->createGuestImage($ctx, [
                        'scope' => 'platform', 'name' => 'Northwind Debian 12 Cloud Base',
                        'description' => 'Shared platform-curated Debian cloud image metadata (read-only to tenants).',
                        'distro' => 'debian', 'version' => '12', 'release' => 'bookworm', 'architecture' => 'x86_64',
                        'format' => 'qcow2', 'sourceType' => 'url',
                        'sourceLocator' => 'https://images.northwind.example/debian-12-genericcloud-amd64.qcow2',
                        'checksum' => 'sha256:' . hash('sha256', 'northwind-demo-debian-12-cloud'),
                        'sizeBytes' => 2 * 1073741824, 'firmwares' => ['bios', 'uefi'],
                        'virtioDrivers' => true, 'cloudInit' => true, 'guestTools' => true,
                        'defaultUser' => 'debian', 'provisioningModes' => ['cloud_init', 'preseed'],
                        'status' => 'active', 'metadata' => ['fixture' => 'northwind-demo', 'shared' => true],
                    ]);
                    $platformGuestImageId = (string) ($created['id'] ?? '');
                } catch (\Throwable $e) {
                    error_log('[tiny-tickets] Skywriter demo platform guest image skipped: ' . $e->getMessage());
                }
            }

            $vmConfig = [
                'siteId' => $siteId, 'clusterId' => $clusterId, 'hostId' => $host1Id !== '' ? $host1Id : null,
                'cpuCores' => 2, 'memoryGiB' => 4, 'numaEnabled' => false, 'firmware' => 'uefi', 'tpmEnabled' => true,
                'bootOrder' => ['disk', 'network'],
                'disks' => [['sizeGiB' => 20, 'storagePoolId' => $storagePoolId, 'bus' => 'virtio']],
                'nics' => [['networkId' => $networkId, 'model' => 'virtio'] + ($subnetId !== '' ? ['subnetId' => $subnetId] : [])],
            ];
            $spec = null;
            foreach ($repo->vmSpecsForTenant($tenantId) as $row) {
                if ($row->name === 'Northwind Demo Small') { $spec = $row; break; }
            }
            if ($spec === null) {
                $created = $svc->createVmSpec($ctx, array_merge($vmConfig, [
                    'name' => 'Northwind Demo Small',
                    'description' => 'Demo 2 vCPU / 4 GiB VM specification.',
                    'hostId' => $host1Id !== '' ? $host1Id : null,
                ]));
                $spec = $repo->findVmSpec($tenantId, (string) ($created['id'] ?? ''));
            }
            $specId = $spec?->id ?? '';

            $pool = null;
            foreach ($repo->vmPoolsForTenant($tenantId) as $row) {
                if ($row->name === 'Northwind Demo Compute Pool') { $pool = $row; break; }
            }
            if ($pool === null) {
                $created = $svc->createVmPool($ctx, [
                    'name' => 'Northwind Demo Compute Pool', 'siteId' => $siteId, 'status' => 'active',
                    'maxVms' => 10, 'vcpuLimit' => 40, 'memoryGiBLimit' => 80,
                    'description' => 'Demo VM capacity pool.',
                ]);
                $pool = $repo->findVmPool($tenantId, (string) ($created['id'] ?? ''));
            }
            $poolId = $pool?->id ?? '';

            $iso = null;
            foreach ($repo->isosForTenant($tenantId) as $row) {
                if ($row->name === 'Rocky Linux 9.4 DVD') { $iso = $row; break; }
            }
            if ($iso === null) {
                $created = $svc->createIso($ctx, [
                    'name' => 'Rocky Linux 9.4 DVD', 'version' => '9.4',
                    'sourceUrl' => 'https://images.northwind.example/rocky-9.4-dvd.iso',
                    'checksum' => 'sha256:demo9isodvd', 'sizeGiB' => 2, 'active' => true,
                    'description' => 'Demo installation ISO metadata.',
                ]);
                $iso = $repo->findIso($tenantId, (string) ($created['id'] ?? ''));
            }

            $template = null;
            foreach ($repo->templatesForTenant($tenantId) as $row) {
                if ($row->name === 'Northwind Demo Web Template') { $template = $row; break; }
            }
            if ($template === null) {
                $created = $svc->createTemplate($ctx, array_merge($vmConfig, [
                    'name' => 'Northwind Demo Web Template', 'description' => 'Demo web server template.', 'status' => 'active',
                ]));
                $template = $repo->findTemplate($tenantId, (string) ($created['id'] ?? ''));
            }

            $vm1 = null;
            foreach ($repo->vmsForTenant($tenantId) as $row) {
                if ($row->name === 'northwind-demo-web-01') { $vm1 = $row; break; }
            }
            if ($vm1 === null && $specId !== '') {
                $created = $svc->createVm($ctx, array_merge($vmConfig, [
                    'name' => 'northwind-demo-web-01', 'description' => 'Running demo web server VM.',
                    'vmSpecId' => $specId, 'vmPoolId' => $poolId,
                ]));
                $vm1 = $repo->findVm($tenantId, (string) ($created['id'] ?? ''));
                if ($vm1 !== null && $volumeId !== '') {
                    $svc->attachVmVolume($ctx, $vm1->id, ['volumeId' => $volumeId]);
                    $vm1 = $repo->findVm($tenantId, $vm1->id) ?? $vm1;
                }
                if ($vm1 !== null) {
                    $svc->startVm($ctx, $vm1->id);
                    $vm1 = $repo->findVm($tenantId, $vm1->id) ?? $vm1;
                }
            }
            if ($vm1 !== null && $vm1->observedState === 'running') {
                $hasConsoleSession = false;
                foreach ($repo->consoleSessionsForTenant($tenantId) as $sessionRow) {
                    if ($sessionRow->vmId === $vm1->id) { $hasConsoleSession = true; break; }
                }
                if (!$hasConsoleSession) {
                    try {
                        $console = $svc->requestConsole($ctx, $vm1->id, ['protocol' => 'vnc']);
                        $consoleToken = (string) ($console['token'] ?? '');
                        $consoleSessionId = (string) ($console['session']['id'] ?? '');
                        if ($consoleToken !== '' && $consoleSessionId !== '') {
                            $svc->startConsoleSession($ctx, $consoleSessionId, ['token' => $consoleToken, 'origin' => 'https://tickets.example']);
                            $svc->endConsoleSession($ctx, $consoleSessionId);
                        }
                    } catch (\Throwable $e) {
                        error_log('[tiny-tickets] Skywriter console demo fixture skipped: ' . $e->getMessage());
                    }
                }
            }

            $vm2 = null;
            foreach ($repo->vmsForTenant($tenantId) as $row) {
                if ($row->name === 'northwind-demo-web-02') { $vm2 = $row; break; }
            }
            if ($vm2 === null && $template !== null) {
                $created = $svc->createVm($ctx, [
                    'name' => 'northwind-demo-web-02', 'description' => 'Stopped demo web server VM.',
                    'templateId' => $template->id, 'vmPoolId' => $poolId,
                ]);
                $vm2 = $repo->findVm($tenantId, (string) ($created['id'] ?? ''));
                if ($vm2 !== null) {
                    $svc->startVm($ctx, $vm2->id);
                    $svc->stopVm($ctx, $vm2->id);
                    $vm2 = $repo->findVm($tenantId, $vm2->id) ?? $vm2;
                }
            }

            // Stage 2 cloud-init VM fixture (#119) using the tenant curated guest image.
            $cloudVm = null;
            foreach ($repo->vmsForTenant($tenantId) as $row) {
                if ($row->name === 'northwind-demo-cloud-01') { $cloudVm = $row; break; }
            }
            if ($cloudVm === null && $tenantGuestImageId !== '' && $specId !== '') {
                try {
                    $created = $svc->createVm($ctx, array_merge($vmConfig, [
                        'name' => 'northwind-demo-cloud-01',
                        'description' => 'Demo cloud-init VM provisioned from the curated Ubuntu guest image.',
                        'vmSpecId' => $specId, 'vmPoolId' => $poolId,
                        'guestImageId' => $tenantGuestImageId, 'firmware' => 'uefi',
                        'hostname' => 'cloud-01.northwind.example',
                        'sshAuthorizedKeys' => ['ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAINorthwindDemoFixturePublicKeyOnly northwind-demo@example'],
                        'enableSerialConsole' => true, 'provisioningMode' => 'cloud_init',
                    ]));
                    $cloudVm = $repo->findVm($tenantId, (string) ($created['id'] ?? ''));
                    if ($cloudVm !== null) {
                        $svc->startVm($ctx, $cloudVm->id);
                        $cloudVm = $repo->findVm($tenantId, $cloudVm->id) ?? $cloudVm;
                    }
                } catch (\Throwable $e) {
                    error_log('[tiny-tickets] Skywriter demo cloud VM skipped: ' . $e->getMessage());
                }
            }

            // Stage 2 CMDB fixtures (#118): host CI link (platform-scoped) and a deliberate CI conflict sample.
            try {
                $hostCi = null;
                foreach ($this->app->assetsRepo->forTenant($tenantId) as $row) {
                    if ($row->name === 'Northwind Demo KVM 01 CI') { $hostCi = $row; break; }
                }
                if ($hostCi === null) {
                    $hostCi = $this->app->assetService->create($ctx, [
                        'name' => 'Northwind Demo KVM 01 CI', 'type' => 'server', 'environment' => 'production',
                        'criticality' => 'high', 'description' => 'Demo CMDB CI linked to the primary KVM host.',
                    ]);
                }
                if ($host1 !== null && $hostCi !== null && $repo->findPlatformCmdbLinkForResource('host', $host1->id) === null) {
                    $this->app->skywriterCmdbCorrelationService->linkResource($ctx, 'host', $host1->id, ['ciId' => $hostCi->id]);
                }
            } catch (\Throwable $e) {
                error_log('[tiny-tickets] Skywriter demo host CMDB fixture skipped: ' . $e->getMessage());
            }
            $conflictVm = null;
            foreach ($repo->vmsForTenant($tenantId) as $row) {
                if ($row->name === 'northwind-demo-cmdb-conflict') { $conflictVm = $row; break; }
            }
            if ($conflictVm === null && $specId !== '') {
                try {
                    $created = $svc->createVm($ctx, array_merge($vmConfig, [
                        'name' => 'northwind-demo-cmdb-conflict',
                        'description' => 'Demo VM with a decommissioned CMDB CI to showcase explicit conflict reconciliation.',
                        'vmSpecId' => $specId, 'vmPoolId' => $poolId,
                    ]));
                    $conflictVm = $repo->findVm($tenantId, (string) ($created['id'] ?? ''));
                } catch (\Throwable $e) {
                    error_log('[tiny-tickets] Skywriter demo CMDB conflict VM skipped: ' . $e->getMessage());
                }
            }
            if ($conflictVm !== null) {
                try {
                    $link = $this->app->skywriterCmdbCorrelationService->linkForResource($ctx, 'virtual_machine', $conflictVm->id);
                    if (!is_array($link) || (($link['status'] ?? '') !== 'conflict')) {
                        if (!is_array($link) || empty($link['ciId'])) {
                            $reconciled = $this->app->skywriterCmdbCorrelationService->reconcileResource($ctx, 'virtual_machine', $conflictVm->id);
                            $link = $reconciled['link'] ?? null;
                        }
                        $ciId = is_array($link) ? (string) ($link['ciId'] ?? '') : '';
                        if ($ciId !== '') {
                            $asset = $this->app->assetsRepo->find($tenantId, $ciId);
                            if ($asset !== null && !$asset->isDecommissioned()) {
                                $this->app->assetService->decommission($ctx, $ciId, ['reason' => 'Demo fixture: manual CMDB retirement produces explicit conflict on reconcile']);
                            }
                            $this->app->skywriterCmdbCorrelationService->reconcileResource($ctx, 'virtual_machine', $conflictVm->id);
                        }
                    }
                } catch (\Throwable $e) {
                    error_log('[tiny-tickets] Skywriter demo CMDB conflict fixture skipped: ' . $e->getMessage());
                }
            }

            // Stage 2 site-cell/snapshot fixture (#102).
            try {
                $demoCell = null;
                foreach ($repo->siteCells() as $row) {
                    if ($row->siteId === $siteId && $row->name === 'Northwind Demo Primary Cell') { $demoCell = $row; break; }
                }
                if ($demoCell === null) {
                    $cell = $this->app->skywriterSiteCellService->createSiteCell($ctx, [
                        'siteId' => $siteId, 'name' => 'Northwind Demo Primary Cell', 'role' => 'primary',
                        'protocol' => 'https_mtls', 'autonomyMode' => 'full', 'maxOfflineSeconds' => 300,
                        'capabilities' => ['plans', 'site_cells'], 'allowedSharedScopes' => ['site_metadata', 'virtual_machines'],
                        'agentVersion' => 'site-cell-demo',
                    ]);
                    $demoCell = $repo->findSiteCell((string) ($cell['id'] ?? ''));
                }
                if ($demoCell !== null && $demoCell->status === 'pending') {
                    $this->app->skywriterSiteCellService->enrollSiteCell($ctx, $demoCell->id, ['agentVersion' => 'site-cell-demo']);
                }
                if ($demoCell !== null) {
                    $this->app->skywriterSiteCellService->heartbeatSiteCell($ctx, $demoCell->id, [
                        'status' => 'online', 'observedAt' => Dates::now(),
                        'lastLocalReconcileAt' => Dates::now(), 'bufferedEvents' => 0,
                        'lastRelayStatus' => 'clear', 'relayLagSeconds' => 0,
                    ]);
                }
                if ($repo->siteSnapshots($siteId) === []) {
                    $snapshotRow = $this->app->skywriterSiteCellService->createSiteSnapshot($ctx, $siteId, ['metadata' => ['fixture' => 'northwind-demo']]);
                    $this->app->skywriterSiteCellService->verifySiteSnapshot($ctx, $siteId, (string) ($snapshotRow['id'] ?? ''));
                }
            } catch (\Throwable $e) {
                error_log('[tiny-tickets] Skywriter demo site-cell/snapshot fixture skipped: ' . $e->getMessage());
            }

            // Stage 2 durable plan fixture (#101): persisted planned sample with no side effects.
            $hasDemoPlan = false;
            foreach ($repo->plansForTenant($tenantId) as $planRow) {
                if (($planRow->input['fixture'] ?? '') === 'northwind-demo-plan') { $hasDemoPlan = true; break; }
            }
            if (!$hasDemoPlan) {
                $planNow = Dates::now();
                $demoStep = new SkywriterPlanStepDTO(
                    id: Ids::new('swstep'), key: 'verify-site', type: 'operation', sequence: 1,
                    resourceType: 'site', resourceId: $siteId, siteId: $siteId,
                    operationType: 'operation.sync', status: 'pending',
                    input: ['reason' => 'Northwind demo verification plan sample'], createdAt: $planNow, updatedAt: $planNow,
                );
                $demoPlan = new SkywriterPlanDTO(
                    id: Ids::new('swplan'), tenantId: $tenantId, type: 'custom', siteId: $siteId,
                    resourceType: 'site', resourceId: $siteId, status: 'planned', desiredGeneration: 1,
                    requestedBy: $ctx->actorId() ?? '', requestedByName: $ctx->actorName(),
                    input: ['fixture' => 'northwind-demo-plan', 'title' => 'Northwind Demo verification plan'],
                    steps: [$demoStep], createdAt: $planNow, updatedAt: $planNow,
                );
                $repo->savePlan($demoPlan);
            }

            // Quotas show current-vs-limit projections; storage is deliberately near its limit.
            $quotaDefs = [
                ['name' => 'Northwind Demo Storage Quota', 'resourceType' => 'storage_gib', 'limitValue' => 100],
                ['name' => 'Northwind Demo vCPU Quota', 'resourceType' => 'vcpu', 'limitValue' => 16],
                ['name' => 'Northwind Demo Memory Quota', 'resourceType' => 'memory_gib', 'limitValue' => 32],
                ['name' => 'Northwind Demo VM Count Quota', 'resourceType' => 'vm_count', 'limitValue' => 10],
            ];
            foreach ($quotaDefs as $quotaDef) {
                $exists = false;
                foreach ($repo->quotasForTenant($tenantId) as $row) {
                    if ($row->name === $quotaDef['name']) { $exists = true; break; }
                }
                if (!$exists) {
                    $svc->createQuota($ctx, $quotaDef + ['siteId' => $siteId, 'status' => 'active']);
                }
            }

            // Tenant self-healing policy fixture (shadow mode by default so demo callbacks never mutate unexpectedly).
            $hasHealingPolicy = false;
            foreach ($repo->healingPoliciesForTenant($tenantId) as $row) {
                if ($row->name === 'Northwind Demo VM restart policy') { $hasHealingPolicy = true; break; }
            }
            if (!$hasHealingPolicy && isset($this->app->skywriterHealingService)) {
                $this->app->skywriterHealingService->createPolicy($ctx, [
                    'name' => 'Northwind Demo VM restart policy',
                    'description' => 'Demo shadow-mode policy for crashed VM auto-restart with cooldown and blast-radius limits.',
                    'scope' => 'tenant', 'mode' => 'shadow', 'enabled' => true,
                    'targetResourceTypes' => ['virtual_machine'],
                    'rules' => [['trigger' => 'vm_crashed', 'action' => 'auto_restart']],
                    'shadowMode' => true, 'dryRun' => false, 'maxAttempts' => 3, 'cooldownSeconds' => 300,
                    'maxActionsPerWindow' => 5, 'windowSeconds' => 3600, 'maxResourcesPerAction' => 2,
                ]);
            }

            // Metadata-only secret references (no values; tenant/host/site scopes).
            $secretDefs = [
                [
                    'name' => 'Northwind Demo Object Store', 'description' => 'Metadata locator for demo object storage credentials.',
                    'provider' => 'openbao', 'purpose' => 'object_store', 'scope' => 'tenant',
                    'path' => 'skywriter/tenants/northwind-demo/object-store', 'key' => 'access_key_locator',
                    'version' => '1', 'rotationPolicyDays' => 90, 'lastRotatedAt' => $this->iso(-20),
                    'lastResolvedAt' => $this->iso(-1), 'metadata' => ['region' => 'eu-west', 'owner' => 'platform-ops'],
                ],
                [
                    'name' => 'Northwind Demo Site Join', 'description' => 'Metadata locator for demo site join token.',
                    'provider' => 'openbao', 'purpose' => 'site_join', 'scope' => 'site', 'siteId' => $siteId,
                    'path' => 'skywriter/sites/northwind-demo/join', 'key' => 'token_locator',
                    'rotationPolicyDays' => 7, 'metadata' => ['owner' => 'platform-ops'],
                ],
                [
                    'name' => 'Northwind Demo BMC KVM 01', 'description' => 'Metadata locator for demo primary KVM BMC credential.',
                    'provider' => 'vault', 'purpose' => 'bmc', 'scope' => 'host', 'hostId' => $host1Id,
                    'path' => 'skywriter/hosts/northwind-kvm-01/bmc', 'key' => 'admin_password_locator',
                    'rotationPolicyDays' => 30, 'metadata' => ['vendor' => 'example'],
                ],
            ];
            foreach ($secretDefs as $secretDef) {
                if (($secretDef['scope'] ?? '') === 'host' && ($secretDef['hostId'] ?? '') === '') continue;
                $exists = false;
                foreach ($repo->secretRefsForTenant($tenantId) as $row) {
                    if ($row->name === $secretDef['name']) { $exists = true; break; }
                }
                if (!$exists) {
                    $svc->createSecretRef($ctx, $secretDef);
                }
            }

            // Stage 1 usage summary fixtures linked to demo resources (idempotent record keys).
            $periodStart = $this->iso(-2);
            $periodEnd = $this->iso(-1);
            $projectId = '';
            foreach ($this->app->projectsRepo->forTenant($tenantId) as $project) { $projectId = $project->id; break; }
            $usageRecords = [];
            $base = [
                'siteId' => $siteId, 'periodStart' => $periodStart, 'periodEnd' => $periodEnd,
                'metadata' => ['fixture' => 'northwind-demo'],
            ];
            if ($projectId !== '') $base['projectId'] = $projectId;
            if ($vm1 !== null) {
                $usageRecords[] = $base + [
                    'resourceType' => 'virtual_machine', 'resourceId' => $vm1->id,
                    'metric' => 'compute.vcpu', 'quantity' => 48.0, 'unit' => 'vcpu_hour', 'source' => 'provider',
                    'idempotencyKey' => 'northwind-demo-vcpu-web-01',
                ];
                $usageRecords[] = $base + [
                    'resourceType' => 'virtual_machine', 'resourceId' => $vm1->id,
                    'metric' => 'console.session', 'quantity' => 25.0, 'unit' => 'minute', 'source' => 'site',
                    'idempotencyKey' => 'northwind-demo-console-web-01',
                ];
            }
            if ($volumeId !== '') {
                $usageRecords[] = $base + [
                    'resourceType' => 'volume', 'resourceId' => $volumeId,
                    'metric' => 'storage.block', 'quantity' => 120.0, 'unit' => 'gib_month', 'source' => 'site',
                    'idempotencyKey' => 'northwind-demo-storage-root-01',
                ];
            }
            if ($networkId !== '') {
                $usageRecords[] = $base + [
                    'resourceType' => 'network', 'resourceId' => $networkId,
                    'metric' => 'network.egress', 'quantity' => 8.5, 'unit' => 'gib', 'source' => 'provider',
                    'idempotencyKey' => 'northwind-demo-egress-vm-network',
                ];
            }
            if ($usageRecords !== [] && $repo->usageRollupsForTenant($tenantId) === []) {
                $svc->ingestUsageRecords($ctx, $usageRecords);
            }

            // Billing showback/chargeback fixtures are seeded directly while billing stays disabled by default.
            $now = Dates::now();
            $rateCardDefs = [
                [
                    'name' => 'Northwind Demo vCPU Card', 'description' => 'Demo currency rate card for vCPU usage.',
                    'resourceClass' => 'virtual_machine', 'metric' => 'compute.vcpu',
                    'pricing' => [['unit' => 'currency', 'amount' => '0.50', 'cadence' => 'monthly', 'perSeat' => false, 'currency' => 'GBP', 'metric' => 'compute.vcpu', 'resourceClass' => 'virtual_machine', 'effectiveFrom' => '2025-01-01T00:00:00.000Z', 'effectiveTo' => '', 'priority' => 10, 'includedQuantity' => '0.000000', 'tiers' => []]],
                ],
                [
                    'name' => 'Northwind Demo Storage Card', 'description' => 'Demo token rate card for block storage usage.',
                    'resourceClass' => 'volume', 'metric' => 'storage.block',
                    'pricing' => [['unit' => 'token', 'amount' => '1.00', 'cadence' => 'monthly', 'perSeat' => false, 'currency' => null, 'metric' => 'storage.block', 'resourceClass' => 'volume', 'effectiveFrom' => '2025-01-01T00:00:00.000Z', 'effectiveTo' => '', 'priority' => 10, 'includedQuantity' => '0.000000', 'tiers' => []]],
                ],
                [
                    'name' => 'Northwind Demo Console Card', 'description' => 'Demo token rate card for console session usage.',
                    'resourceClass' => 'virtual_machine', 'metric' => 'console.session',
                    'pricing' => [['unit' => 'token', 'amount' => '0.05', 'cadence' => 'monthly', 'perSeat' => false, 'currency' => null, 'metric' => 'console.session', 'resourceClass' => 'virtual_machine', 'effectiveFrom' => '2025-01-01T00:00:00.000Z', 'effectiveTo' => '', 'priority' => 10, 'includedQuantity' => '0.000000', 'tiers' => []]],
                ],
                [
                    'name' => 'Northwind Demo Egress Card', 'description' => 'Demo token rate card for network egress usage.',
                    'resourceClass' => 'network', 'metric' => 'network.egress',
                    'pricing' => [['unit' => 'token', 'amount' => '0.02', 'cadence' => 'monthly', 'perSeat' => false, 'currency' => null, 'metric' => 'network.egress', 'resourceClass' => 'network', 'effectiveFrom' => '2025-01-01T00:00:00.000Z', 'effectiveTo' => '', 'priority' => 10, 'includedQuantity' => '0.000000', 'tiers' => []]],
                ],
            ];
            $demoRateCards = [];
            foreach ($rateCardDefs as $def) {
                $card = null;
                foreach ($repo->rateCardsForTenant($tenantId) as $row) {
                    if ($row->name === $def['name']) { $card = $row; break; }
                }
                if ($card === null) {
                    $card = new SkywriterRateCardDTO(
                        id: Ids::new('swrc'), tenantId: $tenantId, name: $def['name'], description: $def['description'],
                        scope: 'tenant', resourceClass: $def['resourceClass'], metric: $def['metric'], pricing: $def['pricing'],
                        active: true, approvalState: 'approved', approvedBy: $ctx->actorId() ?? '',
                        approvedAt: $now, createdBy: $ctx->actorId() ?? '', updatedBy: $ctx->actorId() ?? '',
                        createdAt: $now, updatedAt: $now,
                    );
                    $repo->saveRateCard($card);
                }
                $demoRateCards[$card->metric . '|' . $card->resourceClass] = $card;
            }
            $billingAccount = null;
            foreach ($repo->billingAccountsForTenant($tenantId) as $row) {
                if ($row->name === 'Northwind Demo Billing Account') { $billingAccount = $row; break; }
            }
            if ($billingAccount === null) {
                $billingAccount = new SkywriterBillingAccountDTO(
                    id: Ids::new('swba'), tenantId: $tenantId, name: 'Northwind Demo Billing Account',
                    description: 'Demo showback/chargeback billing account (billing disabled by default; no payment credentials).',
                    projectId: $projectId !== '' ? $projectId : null, costCenter: 'DEMO-CC-100',
                    billingContactRef: 'finance@northwind.example', currency: 'GBP', statementCadence: 'monthly',
                    status: 'active', createdBy: $ctx->actorId() ?? '', updatedBy: $ctx->actorId() ?? '',
                    createdAt: $now, updatedAt: $now,
                );
                $repo->saveBillingAccount($billingAccount);
            }
            if ($billingAccount !== null && $repo->invoiceDraftsForTenant($tenantId) === []) {
                $demoRollups = $repo->usageRollupsForTenant($tenantId);
                $lines = [];
                $sourceIds = [];
                $totals = ['currency|GBP' => FixedDecimal::zero(), 'token|' => FixedDecimal::zero()];
                $lineCounts = ['currency|GBP' => 0, 'token|' => 0];
                foreach ($demoRollups as $rollup) {
                    $card = $demoRateCards[$rollup->metric . '|' . $rollup->resourceType] ?? null;
                    if ($card === null || $card->pricing === []) continue;
                    $priceLine = $card->pricing[0];
                    $unit = (string) ($priceLine['unit'] ?? 'token');
                    $rate = (string) ($priceLine['amount'] ?? '0');
                    $quantity = FixedDecimal::normalize($rollup->quantity, false) ?? FixedDecimal::zero();
                    $amount = FixedDecimal::mul($quantity, $rate);
                    $currency = $unit === 'currency' ? 'GBP' : null;
                    $lines[] = [
                        'metric' => $rollup->metric, 'metricLabel' => $card->metric === 'compute.vcpu' ? 'vCPU allocation' : ($rollup->metric === 'storage.block' ? 'Block storage' : ($rollup->metric === 'network.egress' ? 'Network egress' : 'Console session')),
                        'resourceClass' => $rollup->resourceType, 'resourceType' => $rollup->resourceType,
                        'resourceId' => $rollup->resourceId, 'projectId' => $rollup->projectId, 'siteId' => $rollup->siteId,
                        'quantity' => $quantity, 'usageUnit' => $rollup->unit, 'unit' => $unit, 'currency' => $currency,
                        'rate' => $rate, 'includedQuantity' => FixedDecimal::zero(), 'billableQuantity' => $quantity,
                        'tiers' => [], 'tierBreakdown' => [], 'amount' => $amount, 'rateCardId' => $card->id,
                        'rateCardName' => $card->name, 'rateCardPriority' => 10, 'cadence' => 'monthly',
                        'effectiveFrom' => '2025-01-01T00:00:00.000Z', 'effectiveTo' => '',
                        'credits' => [], 'adjustments' => [], 'taxNotes' => '',
                        'sourceRollupIds' => [$rollup->id], 'periodStart' => $rollup->periodStart,
                        'periodEnd' => $rollup->periodEnd, 'unrated' => false,
                    ];
                    $sourceIds[] = $rollup->id;
                    $key = $unit . '|' . ($currency ?? '');
                    $totals[$key] = FixedDecimal::add($totals[$key] ?? FixedDecimal::zero(), $amount);
                    $lineCounts[$key] = ($lineCounts[$key] ?? 0) + 1;
                }
                if ($lines !== []) {
                    $totalsRows = [];
                    foreach ($totals as $key => $amount) {
                        if (($lineCounts[$key] ?? 0) === 0) continue;
                        [$unit, $currency] = explode('|', $key, 2);
                        $totalsRows[] = [
                            'unit' => $unit, 'currency' => $currency !== '' ? $currency : null,
                            'lineAmount' => $amount, 'credits' => FixedDecimal::zero(),
                            'adjustments' => FixedDecimal::zero(), 'amount' => $amount, 'lineCount' => $lineCounts[$key],
                        ];
                    }
                    $draft = new SkywriterInvoiceDraftDTO(
                        id: Ids::new('swinv'), tenantId: $tenantId, billingAccountId: $billingAccount->id,
                        periodStart: substr($periodStart, 0, 10), periodEnd: substr($periodEnd, 0, 10), status: 'draft',
                        lines: $lines, credits: [], adjustments: [],
                        taxNotes: 'Demo fixture only; no tax calculated in core.', totals: $totalsRows,
                        snapshotHash: hash('sha256', (string) json_encode([$billingAccount->id, substr($periodStart, 0, 10), substr($periodEnd, 0, 10), $lines, $sourceIds], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)),
                        sourceRollupIds: array_values(array_unique($sourceIds)), currency: 'GBP',
                        calculatedAt: $now, createdBy: $ctx->actorId() ?? '', updatedBy: $ctx->actorId() ?? '',
                        createdAt: $now, updatedAt: $now,
                    );
                    $repo->saveInvoiceDraft($draft);
                }
            }

            // Stage 2 observability/DR fixtures (#107/#108): tenant alert rule + open alert, backup policy,
            // verified restore point, recovery plan and non-destructive drill. Local mock only, no secrets.
            try {
                $hasDemoRule = false;
                foreach ($this->app->skywriterObservabilityService->listAlertRules($ctx, ['search' => 'Northwind Demo'])['items'] ?? [] as $row) {
                    if (($row['name'] ?? '') === 'Northwind Demo quota warning') { $hasDemoRule = true; break; }
                }
                if (!$hasDemoRule) {
                    $rule = $this->app->skywriterObservabilityService->createAlertRule($ctx, [
                        'name' => 'Northwind Demo quota warning', 'description' => 'Demo tenant alert rule for quota utilisation.',
                        'scope' => 'tenant', 'scopeId' => '', 'siteId' => $siteId,
                        'metric' => 'quota_usage_percent', 'comparator' => 'gte', 'threshold' => 1,
                        'durationSeconds' => 0, 'severity' => 'warning', 'enabled' => true,
                        'suppressDuringMaintenance' => true, 'createIncident' => false, 'createTask' => false,
                        'notificationRoles' => [],
                    ]);
                    if ($rule !== null) {
                        $this->app->skywriterObservabilityService->evaluate($ctx, ['siteId' => $siteId]);
                    }
                }
            } catch (\Throwable $e) {
                error_log('[tiny-tickets] Skywriter demo alert fixture skipped: ' . $e->getMessage());
            }
            try {
                $demoBackup = null;
                foreach ($repo->backupPoliciesForTenant($tenantId) as $row) {
                    if ($row->name === 'Northwind Demo Backup Policy') { $demoBackup = $row; break; }
                }
                if ($demoBackup === null) {
                    $created = $this->app->skywriterRecoveryService->createBackupPolicy($ctx, [
                        'name' => 'Northwind Demo Backup Policy', 'description' => 'Demo metadata-only daily backup policy (local mock destination).',
                        'scope' => 'tenant', 'scopeId' => '', 'siteId' => $siteId,
                        'resourceTypes' => ['virtual_machines', 'volumes'], 'schedule' => 'daily', 'retentionDays' => 14,
                        'destinationProvider' => 'local_mock', 'destinationRef' => 'northwind-demo/' . $tenantId,
                        'encryptionKeyRef' => 'northwind-demo-key-ref', 'immutable' => true, 'offsite' => false, 'active' => true,
                    ]);
                    $demoBackup = $repo->findBackupPolicy($tenantId, (string) ($created['id'] ?? ''));
                }
                if ($demoBackup !== null) {
                    $points = array_values(array_filter($repo->restorePointsForTenant($tenantId), static fn ($p): bool => $p->backupPolicyId === $demoBackup->id));
                    $point = $points[0] ?? null;
                    if ($point === null) {
                        $run = $this->app->skywriterRecoveryService->runBackupPolicy($ctx, $demoBackup->id, []);
                        $pointId = (string) ($run['restorePoint']['id'] ?? '');
                        if ($pointId !== '') {
                            $this->app->skywriterRecoveryService->verifyRestorePoint($ctx, $pointId, []);
                            $point = $repo->findRestorePoint($tenantId, $pointId);
                        }
                    }
                    if ($point !== null) {
                        $hasPlan = false;
                        foreach ($repo->recoveryPlansForTenant($tenantId) as $plan) {
                            if ($plan->name === 'Northwind Demo Tenant Restore Plan') { $hasPlan = true; break; }
                        }
                        if (!$hasPlan) {
                            $plan = $this->app->skywriterRecoveryService->createRecoveryPlan($ctx, [
                                'name' => 'Northwind Demo Tenant Restore Plan', 'description' => 'Demo non-destructive restore drill plan.',
                                'scope' => 'tenant', 'scopeId' => '', 'planType' => 'system_restore',
                                'sourceSiteId' => $siteId, 'restorePointId' => $point->id, 'backupPolicyId' => $demoBackup->id,
                                'objectiveRpoSeconds' => 900, 'objectiveRtoSeconds' => 3600,
                                'preconditions' => ['Confirm restore point verification'], 'checks' => ['Tenant records readable after drill'],
                            ]);
                            $this->app->skywriterRecoveryService->drillRecoveryPlan($ctx, (string) ($plan['id'] ?? ''), []);
                        }
                    }
                }
                $drSite = null;
                foreach ($repo->sites() as $row) {
                    if ($row->name === 'Northwind Demo Leeds DR') { $drSite = $row; break; }
                }
                if ($drSite === null) {
                    $created = $svc->createSite($ctx, [
                        'name' => 'Northwind Demo Leeds DR', 'location' => 'Leeds, UK',
                        'description' => 'Demo one-way replication target site (metadata only).',
                    ]);
                    $drSite = $repo->findSite((string) ($created['id'] ?? ''));
                }
                $demoReplication = null;
                foreach ($repo->replicationPoliciesForTenant($tenantId) as $row) {
                    if ($row->name === 'Northwind Demo Replication Policy') { $demoReplication = $row; break; }
                }
                if ($demoReplication === null && $drSite !== null) {
                    $created = $this->app->skywriterRecoveryService->createReplicationPolicy($ctx, [
                        'name' => 'Northwind Demo Replication Policy',
                        'description' => 'Demo one-way replication policy to the Leeds DR site (metadata only).',
                        'scope' => 'tenant', 'scopeId' => '', 'sourceSiteId' => $siteId, 'targetSiteIds' => [$drSite->id],
                        'resourceTypes' => ['virtual_machines', 'volumes'], 'mode' => 'async', 'direction' => 'one_way',
                        'rpoSeconds' => 900, 'batchSize' => 10, 'maxConcurrent' => 2, 'active' => true,
                    ]);
                    $demoReplication = $repo->findReplicationPolicy($tenantId, (string) ($created['id'] ?? ''));
                }
                if ($demoReplication !== null && $demoReplication->lastSyncAt === '') {
                    $this->app->skywriterRecoveryService->syncReplicationPolicy($ctx, $demoReplication->id, []);
                }
            } catch (\Throwable $e) {
                error_log('[tiny-tickets] Skywriter demo recovery fixture skipped: ' . $e->getMessage());
            }

            // Pending shared-approval example for a high-risk VM delete (no deletion occurs).
            if ($vm2 !== null) {
                $gatedData = $this->app->itsm->all();
                $gatedData['skywriter']['vmGates']['delete']['requireApproval'] = true;
                $gatedService = new SkywriterService(
                    $repo,
                    new LocalSkywriterProvider(),
                    new \TinyTickets\Support\ItsmConfig($gatedData),
                    $this->app->workspacePlugins,
                    $this->app->appSettings,
                    $this->app->authorization,
                    $this->app->domainEvents,
                    $this->app->domainAuditService,
                    false,
                    null,
                    $this->app->appGrants,
                    $this->app->approvalService,
                    fn (string $tid, string $pid): bool => $this->app->projectsRepo->find($tid, $pid) !== null
                );
                $hasPending = false;
                foreach ($repo->operationsForTenant($tenantId) as $operation) {
                    if ($operation->status === 'requested' && $operation->approvalId !== '') { $hasPending = true; break; }
                }
                if (!$hasPending) {
                    try {
                        $gatedService->deleteVm($ctx, $vm2->id);
                    } catch (HttpException $e) {
                        if (($e->errorCode ?? '') !== 'approval_required') {
                            throw $e;
                        }
                    }
                }
            }
        } catch (\Throwable $e) {
            error_log('[tiny-tickets] Skywriter demo fixtures skipped: ' . $e->getMessage());
        }
    }

    /** Standing fixture: a Work Plaza service-principal credential bound to an API-only demo service account. */
    private function seedAppCredentials(): void
    {
        try {
            if ($this->app->appCredentials->credentialsForTenant($this->tenantId, 'work_plaza') !== []) {
                return;
            }
            $email = $this->uniqueEmail('svc-work-plaza@northwind.example');
            $serviceUser = $this->app->usersRepo->findByTenantEmail($this->tenantId, $email);
            if ($serviceUser === null) {
                $serviceUser = $this->app->userService->create($this->ctx, [
                    'name' => 'Work Plaza Service Principal',
                    'email' => $email,
                    'title' => 'Work Plaza API service account',
                    'roles' => ['app:tiny_tickets:service_request_manager'],
                    'accountType' => 'service',
                    'active' => true,
                    'groupIds' => [],
                ]);
            }
            $this->app->appCredentials->create($this->ctx, 'work_plaza', [
                'providerApp' => 'tiny_tickets',
                'name' => 'Demo Work Plaza service principal',
                'serviceUserId' => $serviceUser->id,
                'scopes' => ['service_catalog:read', 'service_requests:read', 'service_requests:write', 'approvals:read', 'knowledge:read'],
            ]);
        } catch (\Throwable $e) {
            error_log('[tiny-tickets] app credential verification fixture skipped: ' . $e->getMessage());
        }
    }

    /** @return array<string, mixed> */
    private function summary(string $tenantName, string $tenantSlug): array
    {
        return [
            'tenantId' => $this->tenantId,
            'tenantName' => $tenantName,
            'tenantSlug' => $tenantSlug,
            'login' => ['email' => $this->demoEmail, 'password' => 'demo'],
            'accounts' => [
                'demo-tenant-admin@northwind.example' => 'Tenant Administrator',
                'demo-user@northwind.example' => 'Service Requester',
                'demo-agent@northwind.example' => 'Support Agent (queue-scoped incidents and service requests)',
                'demo-service-owner@northwind.example' => 'Configuration Manager + Incident Coordinator',
                'demo-project-owner@northwind.example' => 'Project Manager + Product Owner (Scope Crepe)',
                'demo-drawer-owner@northwind.example' => 'Drawer Admin (Doc Drawer)',
                'demo-data-admin@northwind.example' => 'Data Administrator (submits changes)',
                'demo-data-manager@northwind.example' => 'Data Manager (approves changes)',
                'demo-governance-manager@northwind.example' => 'Governance Manager (lifecycle, compliance assessments and evidence)',
                'demo-governance-risk-manager@northwind.example' => 'Governance Risk Manager (risk assessments, findings, obligation register and clocks)',
                'demo-governance-board@northwind.example' => 'Governance Board (approvals, risk acceptance and oversight)',
                'demo-governance-reviewer@northwind.example' => 'Governance Reviewer (review queue and evidence verification)',
                'demo-governance-auditor@northwind.example' => 'Governance Auditor (read-only approved evidence)',
                'demo-sales-rep@northwind.example' => 'Sales Representative (Sale Sail)',
                'demo-sales-manager@northwind.example' => 'Sales Manager (Sale Sail transfers and reports)',
                'demo-skywriter-operator@northwind.example' => 'Skywriter Tenant Operator (operations and usage summaries)',
                'demo-skywriter-approver@northwind.example' => 'Skywriter Approver (pending high-risk operation approvals)',
                'demo-skywriter-billing-admin@northwind.example' => 'Skywriter Billing Administrator (rate cards, billing accounts, invoice drafts)',
                'demo-skywriter-billing-approver@northwind.example' => 'Skywriter Billing Approver (rate card and invoice-draft approval/export/void)',
            ],
            'servers' => count($this->servers),
            'services' => count($this->services),
            'assets' => count($this->app->assetsRepo->forTenant($this->tenantId)),
            'incidents' => count($this->app->ticketsRepo->search(new \TinyTickets\Dto\TicketFilterDTO(tenantId: $this->tenantId, scope: 'all'), 0, 1_000_000)->items),
            'problems' => count($this->app->problemsRepo->forTenant($this->tenantId)),
            'changes' => count($this->app->changesRepo->forTenant($this->tenantId)),
            'slaCalendars' => count($this->app->slaCalendarsRepo->forTenant($this->tenantId)),
            'releases' => count($this->app->releasesRepo->forTenant($this->tenantId)),
            'serviceRequests' => count($this->app->serviceRequestsRepo->forTenant($this->tenantId)),
            'knowledgeArticles' => count($this->app->knowledgeRepo->forTenant($this->tenantId)),
            'attachments' => count($this->app->attachmentsRepo->forTenant($this->tenantId)),
            'customerOrganisations' => count($this->app->customerOrganisationsRepo->forTenant($this->tenantId)),
            'customerContacts' => count($this->app->customerContactsRepo->forTenant($this->tenantId)),
            'customerSites' => count($this->app->customerSitesRepo->forTenant($this->tenantId)),
            'customerContracts' => count($this->app->contractsRepo->forTenant($this->tenantId)),
            'routingRules' => count($this->app->rulesRepo->forTenant($this->tenantId)),
            'vulnerabilities' => $this->app->vulnerabilityService->countForTenant($this->tenantId),
            'feedback' => count($this->app->feedbackRepo->forTenant($this->tenantId)),
            'pirs' => count($this->app->pirRepo->forTenant($this->tenantId)),
            'improvementActions' => count($this->app->improvementActionsRepo->forTenant($this->tenantId)),
            'projects' => count($this->app->projectsRepo->forTenant($this->tenantId)),
            'workItems' => count($this->app->workItemsRepo->forTenant($this->tenantId)),
            'drawers' => count($this->app->drawersRepo->drawersForTenant($this->tenantId)),
            'appCredentials' => count($this->app->appCredentials->credentialsForTenant($this->tenantId, 'work_plaza')),
            'skywriter' => [
                'sites' => count($this->app->skywriterRepo->sites()),
                'clusters' => count($this->app->skywriterRepo->clusters()),
                'hosts' => count($this->app->skywriterRepo->hosts()),
                'hostImages' => count($this->app->skywriterRepo->hostImages()),
                'hostConfigs' => count($this->app->skywriterRepo->hostConfigs()),
                'storagePools' => count($this->app->skywriterRepo->storagePools()),
                'networks' => count($this->app->skywriterRepo->networks()),
                'subnets' => count($this->app->skywriterRepo->subnets()),
                'volumes' => count($this->app->skywriterRepo->volumesForTenant($this->tenantId)),
                'snapshots' => count($this->app->skywriterRepo->snapshotsForTenant($this->tenantId)),
                'virtualMachines' => count($this->app->skywriterRepo->vmsForTenant($this->tenantId)),
                'templates' => count($this->app->skywriterRepo->templatesForTenant($this->tenantId)),
                'specs' => count($this->app->skywriterRepo->vmSpecsForTenant($this->tenantId)),
                'isos' => count($this->app->skywriterRepo->isosForTenant($this->tenantId)),
                'quotas' => count($this->app->skywriterRepo->quotasForTenant($this->tenantId)),
                'secretRefs' => count($this->app->skywriterRepo->secretRefsForTenant($this->tenantId)),
                'usageRollups' => count($this->app->skywriterRepo->usageRollupsForTenant($this->tenantId)),
                'rateCards' => count($this->app->skywriterRepo->rateCardsForTenant($this->tenantId)),
                'billingAccounts' => count($this->app->skywriterRepo->billingAccountsForTenant($this->tenantId)),
                'invoiceDrafts' => count($this->app->skywriterRepo->invoiceDraftsForTenant($this->tenantId)),
                'guestImages' => count($this->app->skywriterRepo->guestImagesForTenant($this->tenantId)) + count($this->app->skywriterRepo->platformGuestImages()),
                'cmdbLinks' => count($this->app->skywriterRepo->cmdbLinksForTenant($this->tenantId)),
                'alertRules' => count($this->app->skywriterRepo->alertRulesForTenant($this->tenantId)),
                'backupPolicies' => count($this->app->skywriterRepo->backupPoliciesForTenant($this->tenantId)),
                'replicationPolicies' => count($this->app->skywriterRepo->replicationPoliciesForTenant($this->tenantId)),
                'plans' => count($this->app->skywriterRepo->plansForTenant($this->tenantId)),
                'operations' => count($this->app->skywriterRepo->operationsForTenant($this->tenantId)),
                'pendingApprovals' => count(array_filter($this->app->skywriterRepo->operationsForTenant($this->tenantId), static fn ($op): bool => $op->status === 'requested' && $op->approvalId !== '')),
            ],
        ];
    }

    private function roleContext(string $key): AuthContextDTO
    {
        $user = $this->users[$key] ?? null;
        if ($user === null) {
            $id = $this->userId($key);
            $user = $id !== null ? $this->app->usersRepo->findById($id) : null;
        }
        return $user !== null ? $this->app->auth->contextForUser($user) : $this->ctx;
    }

    private function uniqueEmail(string $preferred): string
    {
        $preferred = strtolower(trim($preferred));
        $slug = $this->tenantSlug !== '' ? $this->tenantSlug : 'demo';
        $candidates = [];
        if (str_contains($preferred, '@')) {
            [$local, $domain] = explode('@', $preferred, 2);
            $candidates[] = $preferred;
            $candidates[] = $local . '+' . $slug . '@' . $domain;
        } else {
            $candidates[] = $preferred . '@northwind.example';
            $candidates[] = $preferred . '+' . $slug . '@northwind.example';
        }
        foreach ($candidates as $candidate) {
            if (!$this->emailInUse($candidate)) {
                return $candidate;
            }
        }
        $base = $candidates[count($candidates) - 1];
        [$local, $domain] = explode('@', $base, 2);
        $n = 2;
        while ($this->emailInUse($local . $n . '@' . $domain)) {
            $n++;
        }
        return $local . $n . '@' . $domain;
    }

    private function emailInUse(string $email): bool
    {
        if ($this->app->usersRepo->findByTenantEmail($this->tenantId, $email) !== null) {
            return true;
        }
        foreach ($this->app->usersRepo->findAllByEmail($email) as $existing) {
            if ($existing->tenantId === null) {
                return true;
            }
        }
        return false;
    }

    private function createUser(string $name, string $email, string $title, array $roles, array $groupIds): UserDTO
    {
        $now = Dates::now();
        $assignments = [];
        foreach (array_values(array_unique($roles)) as $role) {
            $assignments[] = new RoleAssignmentDTO($role, RoleAssignmentDTO::SCOPE_TENANT, null);
        }
        $user = new UserDTO(
            id: Ids::new('usr'),
            tenantId: $this->tenantId,
            name: $name,
            email: $this->uniqueEmail($email),
            title: $title,
            passwordHash: password_hash('demo', PASSWORD_DEFAULT),
            roles: $roles,
            groupIds: $groupIds,
            active: true,
            createdAt: $now,
            updatedAt: $now,
            lastLoginAt: null,
            assignments: $assignments,
        );
        $this->app->usersRepo->save($user);
        return $this->app->usersRepo->findById($user->id) ?? $user;
    }

    private function iso(int $offsetDays = 0, int $offsetHours = 0): string
    {
        return gmdate('Y-m-d\TH:i:s.000\Z', $this->nowTs + $offsetDays * 86400 + $offsetHours * 3600);
    }

    private function date(int $offsetDays): string
    {
        return gmdate('Y-m-d', $this->nowTs + $offsetDays * 86400);
    }

    private function userId(string $key): ?string
    {
        return $this->users[$key]->id ?? null;
    }

    private function groupId(string $key): ?string
    {
        return $this->groups[$key]['id'] ?? null;
    }

    /** @return string[] */
    private function staffIds(bool $ticketAgentsOnly = false): array
    {
        $ids = [];
        foreach ($this->users as $key => $user) {
            if ($ticketAgentsOnly && !in_array($key, ['demo', 'alex', 'priya', 'tom', 'maya', 'oliver', 'sofia', 'liam', 'hannah', 'noah', 'emma', 'lucas'], true)) {
                continue;
            }
            $ids[] = $user->id;
        }
        return $ids;
    }

    private function ensureDemoListValue(string $listKey, mixed $value): mixed
    {
        if (!is_string($value) || trim($value) === '') {
            return $value;
        }
        if ($this->app->dataListService->isValid($this->tenantId, $listKey, $value)) {
            return $value;
        }
        if (isset($this->demoListValueIds[$listKey][$value])) {
            return $this->demoListValueIds[$listKey][$value];
        }
        foreach ($this->app->dataListService->listFor($this->ctx, $listKey) as $entry) {
            if (($entry['label'] ?? '') === $value) {
                return $this->demoListValueIds[$listKey][$value] = (string) $entry['id'];
            }
        }
        $created = $this->app->dataListService->create($this->ctx, [
            'listKey' => $listKey,
            'label' => $value,
            'description' => 'Demo tenant fixture value',
        ]);
        $this->demoListValueIds[$listKey][$value] = $created->id;
        return $created->id;
    }

    private function createAsset(array $input): AssetDTO
    {
        if (array_key_exists('location', $input)) {
            $input['location'] = $this->ensureDemoListValue('asset_locations', $input['location']);
        }
        if (array_key_exists('operatingSystem', $input)) {
            $input['operatingSystem'] = $this->ensureDemoListValue('asset_operating_systems', $input['operatingSystem']);
        }
        return $this->app->assetService->create($this->ctx, $input);
    }

    /** Standing SLA fixtures: a default UK business-hours calendar with a holiday and a persisted tenant policy. */
    private function seedSla(): void
    {
        try {
            $existing = $this->app->slaCalendarsRepo->forTenant($this->tenantId);
            if ($existing === []) {
                $this->app->slaCalendarService->create($this->ctx, [
                    'name' => 'Northwind UK business hours',
                    'timezone' => 'Europe/London',
                    'is24x7' => false,
                    'intervals' => [
                        ['day' => 1, 'start' => '08:00', 'end' => '18:00'],
                        ['day' => 2, 'start' => '08:00', 'end' => '18:00'],
                        ['day' => 3, 'start' => '08:00', 'end' => '18:00'],
                        ['day' => 4, 'start' => '08:00', 'end' => '18:00'],
                        ['day' => 5, 'start' => '08:00', 'end' => '18:00'],
                    ],
                    'holidays' => [['date' => '2026-12-25', 'label' => 'Christmas Day'], ['date' => '2027-01-01', 'label' => 'New Year\'s Day']],
                    'supportGroupIds' => array_values(array_filter([$this->groupId('servicedesk')])),
                    'assetIds' => [],
                    'contractIds' => [],
                    'isDefault' => true,
                    'active' => true,
                ]);
            }
            $defaults = $this->app->slaPolicyService->defaults($this->tenantId);
            $this->app->slaPolicyService->update($this->ctx, [
                'incidentPauseStatuses' => $defaults->incidentPauseStatuses,
                'requestResponseMinutes' => $defaults->requestResponseMinutes,
                'requestFulfilmentMinutes' => $defaults->requestFulfilmentMinutes,
                'changeImplementationMinutes' => $defaults->changeImplementationMinutes,
                'requestPauseStatuses' => $defaults->requestPauseStatuses,
                'changePauseStatuses' => $defaults->changePauseStatuses,
                'nearBreachPercent' => $defaults->nearBreachPercent,
            ]);
        } catch (\Throwable $e) {
            error_log('[tiny-tickets] SLA verification fixtures skipped: ' . $e->getMessage());
        }
    }

    private function seedInfrastructure(): void
    {
        $ownerInfra = $this->userId('noah');
        $ownerNet = $this->userId('maya');
        $ownerApps = $this->userId('lucas');

        $rooms = [];
        foreach ([
            ['London DC1', 12, 'London DC1', 'Primary production data hall with 12 rack positions.'],
            ['Manchester DC2', 8, 'Manchester DC2', 'Disaster recovery and staging data hall with 8 rack positions.'],
        ] as [$name, $capacity, $location, $description]) {
            $rooms[] = $this->createAsset([
                'name' => $name, 'type' => 'room', 'description' => $description,
                'criticality' => 'high', 'environment' => 'production', 'ownerId' => $ownerInfra,
                'supportGroupId' => $this->groupId('infrastructure'), 'location' => $location, 'country' => 'United Kingdom',
                'category' => 'facility', 'rackCapacity' => $capacity,
                'goLiveDate' => $this->date(-1460), 'refreshDate' => $this->date(120),
                'lastVerifiedAt' => $this->date(-14), 'notes' => $description,
            ]);
        }

        $networkDefs = [
            ['PROD-APP', 'Production application network', '10.20.0.0/24 - VLAN 120', 'production', 'critical'],
            ['PROD-DB', 'Production database network', '10.21.0.0/24 - VLAN 121', 'production', 'critical'],
            ['PROD-MGMT', 'Production management network', '10.22.0.0/24 - VLAN 122', 'production', 'high'],
            ['PROD-DMZ', 'Production DMZ / edge network', '10.23.0.0/24 - VLAN 123', 'production', 'critical'],
            ['PROD-STORAGE', 'Production storage / backup network', '10.24.0.0/24 - VLAN 124', 'production', 'high'],
            ['DR-APP', 'Disaster recovery application network', '10.30.0.0/24 - VLAN 220', 'disaster_recovery', 'high'],
            ['STAGING', 'Staging / pre-production network', '10.40.0.0/24 - VLAN 320', 'staging', 'medium'],
            ['TEST-DEV', 'Test and development network', '10.50.0.0/24 - VLAN 420', 'test', 'medium'],
            ['CORP-MGMT', 'Corporate management network', '10.60.0.0/24 - VLAN 520', 'production', 'high'],
            ['CLOUD-VPC', 'Cloud VPC transit network', '10.70.0.0/16 - VPC shared services', 'production', 'high'],
        ];
        foreach ($networkDefs as $i => [$name, $description, $notes, $env, $crit]) {
            $this->networks[] = $this->createAsset([
                'name' => $name, 'type' => 'network', 'description' => $description,
                'criticality' => $crit, 'environment' => $env, 'ownerId' => $ownerNet,
                'supportGroupId' => $this->groupId('network'), 'location' => $env === 'disaster_recovery' ? 'Manchester DC2' : 'London DC1',
                'category' => 'network', 'vendor' => 'Cisco', 'notes' => $notes,
                'goLiveDate' => $this->date(-1200), 'refreshDate' => $this->date(60 + ($i % 5) * 20),
                'lastVerifiedAt' => $this->date(-30), 'complianceStatus' => 'compliant',
                'complianceExpiry' => $this->date(180), 'customFields' => ['vlan' => (string) (120 + $i * 10), 'subnet' => $notes],
            ]);
        }

        $rackDefs = [];
        for ($i = 1; $i <= 8; $i++) {
            $rackDefs[] = ['LDN-A' . str_pad((string) $i, 2, '0', STR_PAD_LEFT), $rooms[0]->id, 'London DC1', 'production'];
        }
        for ($i = 1; $i <= 6; $i++) {
            $rackDefs[] = ['MAN-B' . str_pad((string) $i, 2, '0', STR_PAD_LEFT), $rooms[1]->id, 'Manchester DC2', $i <= 3 ? 'disaster_recovery' : 'staging'];
        }
        $racks = [];
        foreach ($rackDefs as $idx => [$name, $roomId, $location, $env]) {
            $rack = $this->createAsset([
                'name' => $name, 'type' => 'rack', 'description' => '42U cabinet ' . $name . ' in ' . $location,
                'criticality' => 'high', 'environment' => $env, 'ownerId' => $ownerInfra,
                'supportGroupId' => $this->groupId('infrastructure'), 'location' => $location,
                'category' => 'facility', 'roomId' => $roomId, 'rackCapacityU' => 42,
                'goLiveDate' => $this->date(-1100), 'refreshDate' => $this->date(150),
                'lastVerifiedAt' => $this->date(-21), 'customFields' => ['powerFeed' => ($idx % 2 === 0 ? 'A+B' : 'B'), 'pdu' => 'APC AP8853'],
            ]);
            $racks[] = $rack;
            $network = $this->networks[$env === 'disaster_recovery' ? 5 : ($idx % 5)];
            $switchName = 'sw-' . strtolower($name);
            $switch = $this->createAsset([
                'name' => $switchName, 'type' => 'switch', 'description' => 'Top-of-rack access switch for ' . $name,
                'criticality' => 'high', 'environment' => $env, 'ownerId' => $ownerNet,
                'supportGroupId' => $this->groupId('network'), 'location' => $location,
                'category' => 'network', 'vendor' => 'Cisco', 'model' => 'Catalyst 9300-48P',
                'serialNumber' => 'FCW' . str_pad((string) (2300 + $idx), 4, '0', STR_PAD_LEFT) . 'XYZ',
                'assetTag' => 'SW-' . strtoupper($name), 'hostname' => $switchName . '.corp.example',
                'ipAddress' => '10.22.0.' . (20 + $idx), 'operatingSystem' => 'Cisco IOS-XE',
                'rackId' => $rack->id, 'rackPositionU' => 42, 'heightU' => 1, 'powerDrawWatts' => 120,
                'portCount' => 48, 'networkId' => $network->id,
                'goLiveDate' => $this->date(-1000), 'endOfSupportDate' => $this->date(500 + $idx * 20),
                'refreshDate' => $this->date(90), 'vendorSupportEndDate' => $this->date(400),
                'lastVerifiedAt' => $this->date(-10), 'complianceStatus' => 'compliant', 'complianceExpiry' => $this->date(240),
                'customFields' => ['iosVersion' => '17.9.4a', 'uplink' => 'Te1/1/1, Te1/1/2'],
            ]);
            $this->switches[] = $switch;
        }

        // 60 physical rack servers + 40 virtual/cloud servers = exactly 100 servers.
        $roles = ['app', 'web', 'db', 'cache', 'mq', 'file', 'backup', 'dc', 'k8s', 'mon'];
        $osChoices = ['Windows Server 2022', 'Ubuntu 24.04 LTS', 'Ubuntu 22.04 LTS', 'RHEL 9', 'VMware ESXi 8'];
        $vendors = ['Dell', 'HPE'];
        $models = ['PowerEdge R660', 'PowerEdge R760', 'ProLiant DL380 Gen11', 'ProLiant DL360 Gen11'];
        $envs = ['production', 'production', 'production', 'staging', 'disaster_recovery'];
        $crittys = ['critical', 'high', 'high', 'medium', 'low'];
        $owners = [$ownerInfra, $ownerApps, $ownerNet, $this->userId('priya'), $this->userId('oliver')];
        $groups = ['infrastructure', 'applications', 'network'];
        $pointer = array_fill(0, count($racks), 1);
        for ($i = 0; $i < 60; $i++) {
            $rackIdx = $i % count($racks);
            $rack = $racks[$rackIdx];
            $height = [1, 2, 1, 1, 2, 1, 1, 2, 1, 1][$i % 10];
            $pos = $pointer[$rackIdx];
            $pointer[$rackIdx] += $height;
            $env = $envs[$i % count($envs)];
            $role = $roles[$i % count($roles)];
            $name = sprintf('%s-%s-%02d', $role, $env === 'production' ? 'prd' : ($env === 'staging' ? 'stg' : 'dr'), $i + 1);
            $location = $rackIdx < 8 ? 'London DC1' : 'Manchester DC2';
            $network = $this->networks[$rackIdx < 8 ? ($rackIdx % 5) : 5];
            $switch = $this->switches[$rackIdx];
            $ownersId = $owners[$i % count($owners)];
            $groupKey = $groups[$i % count($groups)];
            $refreshDays = $i % 11 === 0 ? -20 : 90 + ($i % 4) * 45;
            $supportDays = $i % 13 === 0 ? -10 : 200 + ($i % 6) * 60;
            $compliance = $i % 17 === 0 ? 'non_compliant' : ($i % 7 === 0 ? 'pending' : 'compliant');
            $server = $this->createAsset([
                'name' => $name,
                'type' => 'server',
                'description' => sprintf('%s server hosting %s workload in %s.', ucfirst($env), $role, strtolower($location)),
                'criticality' => $crittys[$i % count($crittys)],
                'environment' => $env,
                'ownerId' => $ownersId,
                'supportGroupId' => $this->groupId($groupKey),
                'location' => $location,
                'category' => 'compute',
                'vendor' => $vendors[$i % count($vendors)],
                'model' => $models[$i % count($models)],
                'serialNumber' => 'SRV' . str_pad((string) ($i + 1), 5, '0', STR_PAD_LEFT) . 'NW',
                'assetTag' => 'SRV-' . str_pad((string) ($i + 1), 4, '0', STR_PAD_LEFT),
                'hostname' => $name . '.corp.example',
                'ipAddress' => sprintf('10.%d.%d.%d', 20 + ($rackIdx % 5), $rackIdx, 10 + $i),
                'operatingSystem' => $osChoices[$i % count($osChoices)],
                'rackId' => $rack->id,
                'rackPositionU' => $pos,
                'heightU' => $height,
                'powerDrawWatts' => $height === 2 ? 420 + ($i % 5) * 30 : 180 + ($i % 6) * 20,
                'networkId' => $network->id,
                'dependsOnIds' => [$switch->id, $network->id],
                'networkInterfaces' => [[
                    'name' => 'eth0',
                    'mac' => sprintf('00:1b:44:%02x:%02x:%02x', $rackIdx + 1, ($i >> 4) & 0xff, $i & 0xff),
                    'ipAddress' => sprintf('10.%d.%d.%d', 20 + ($rackIdx % 5), $rackIdx, 10 + $i),
                    'speedMbps' => $i % 4 === 0 ? 10000 : 1000,
                    'connectedSwitchId' => $switch->id,
                    'switchPort' => 'Gi1/0/' . (($i % 44) + 1),
                ]],
                'goLiveDate' => $this->date(-900 + ($i * 7) % 300),
                'endOfSupportDate' => $this->date(180 + ($i % 12) * 90),
                'vendorSupportEndDate' => $this->date($supportDays),
                'refreshDate' => $this->date($refreshDays),
                'lastVerifiedAt' => $this->date(-60 + ($i % 40)),
                'complianceStatus' => $compliance,
                'complianceExpiry' => $this->date($compliance === 'non_compliant' ? -15 : 30 + ($i % 8) * 30),
                'customFields' => [
                    'costCentre' => 'CC' . (100 + ($i % 9)),
                    'assetCustodian' => $this->users[['noah', 'priya', 'lucas', 'oliver', 'maya'][$i % 5]]->name,
                    'backupTier' => $i % 5 === 0 ? 'Tier 1' : ($i % 3 === 0 ? 'Tier 2' : 'Tier 3'),
                    'patchGroup' => 'WG-' . (1 + ($i % 6)),
                ],
            ]);
            $server->customFields = $server->customFields;
            $this->servers[] = $server;
        }
        // 40 virtual / cloud servers
        for ($i = 0; $i < 40; $i++) {
            $env = ['production', 'production', 'staging', 'test', 'development'][$i % 5];
            $role = $roles[$i % count($roles)];
            $name = sprintf('%s-%02d', $role === 'db' ? 'vm-db' : 'vm-' . $role, $i + 1);
            $network = $this->networks[$env === 'production' ? 9 : ($env === 'staging' ? 6 : 7)];
            $server = $this->createAsset([
                'name' => $name,
                'type' => 'server',
                'description' => sprintf('Virtual %s server in the %s cloud/VM platform.', $role, $env),
                'criticality' => $crittys[($i + 2) % count($crittys)],
                'environment' => $env,
                'ownerId' => $owners[$i % count($owners)],
                'supportGroupId' => $this->groupId($groups[$i % count($groups)]),
                'location' => $i % 2 === 0 ? 'Cloud / EU-West' : 'Cloud / UK-South',
                'category' => 'compute',
                'vendor' => $i % 2 === 0 ? 'Microsoft' : 'VMware',
                'model' => $i % 2 === 0 ? 'Azure Standard_D4s_v5' : 'VMware vSphere VM',
                'serialNumber' => 'VM' . str_pad((string) (2000 + $i), 5, '0', STR_PAD_LEFT) . 'NW',
                'assetTag' => 'VM-' . str_pad((string) ($i + 1), 4, '0', STR_PAD_LEFT),
                'hostname' => $name . '.cloud.example',
                'ipAddress' => sprintf('10.%d.%d.%d', 70 + ($i % 3), 10 + ($i % 8), 20 + $i),
                'operatingSystem' => $osChoices[$i % 4],
                'networkId' => $network->id,
                'dependsOnIds' => [$network->id],
                'networkInterfaces' => [[
                    'name' => 'ens192',
                    'mac' => sprintf('00:50:56:%02x:%02x:%02x', 10 + ($i % 5), ($i >> 3) & 0xff, $i & 0xff),
                    'ipAddress' => sprintf('10.%d.%d.%d', 70 + ($i % 3), 10 + ($i % 8), 20 + $i),
                    'speedMbps' => 10000,
                    'connectedSwitchId' => null,
                    'switchPort' => '',
                ]],
                'goLiveDate' => $this->date(-650 + ($i * 11) % 260),
                'endOfSupportDate' => $this->date(365 + ($i % 8) * 60),
                'vendorSupportEndDate' => $this->date(250 + ($i % 6) * 70),
                'refreshDate' => $this->date($i % 9 === 0 ? -12 : 60 + ($i % 5) * 30),
                'lastVerifiedAt' => $this->date(-45 + ($i % 30)),
                'complianceStatus' => $i % 13 === 0 ? 'pending' : 'compliant',
                'complianceExpiry' => $this->date(90 + ($i % 6) * 40),
                'customFields' => [
                    'costCentre' => 'CC' . (100 + ($i % 9)),
                    'assetCustodian' => $this->users[['lucas', 'oliver', 'priya'][$i % 3]]->name,
                    'backupTier' => $i % 4 === 0 ? 'Tier 1' : 'Tier 3',
                    'patchGroup' => 'WG-' . (1 + ($i % 6)),
                ],
            ]);
            $this->servers[] = $server;
        }

        // Software/application products
        $softwareDefs = [
            ['Microsoft 365', 'Microsoft', '2026.1', 'saas', 350], ['SAP S/4HANA', 'SAP', '2025 FPS2', 'commercial', 250],
            ['Salesforce CRM', 'Salesforce', 'Winter 26', 'saas', 180], ['ServiceNow ITSM', 'ServiceNow', 'Washington DC', 'saas', 80],
            ['Jira Service Management', 'Atlassian', '10.4', 'saas', 300], ['Confluence', 'Atlassian', '9.2', 'saas', 300],
            ['GitHub Enterprise', 'GitHub', '3.14', 'saas', 220], ['Azure DevOps', 'Microsoft', '2026', 'saas', 150],
            ['Oracle E-Business Suite', 'Oracle', '12.2.14', 'commercial', 120], ['Workday HR', 'Workday', '2026.1', 'saas', 400],
            ['Okta Identity Cloud', 'Okta', '2026.1', 'saas', 350], ['Slack', 'Salesforce', '2026', 'saas', 350],
            ['Zoom Workplace', 'Zoom', '2026', 'saas', 350], ['CrowdStrike Falcon', 'CrowdStrike', '2026', 'saas', 420],
            ['Splunk Enterprise', 'Splunk', '9.3', 'commercial', 40], ['Tableau Server', 'Salesforce', '2025.3', 'commercial', 60],
            ['DocuSign', 'DocuSign', '2026', 'saas', 100], ['Zendesk Support', 'Zendesk', '2026', 'saas', 45],
        ];
        foreach ($softwareDefs as $i => [$name, $vendor, $version, $licenseType, $count]) {
            $compliance = $i % 9 === 0 ? 'pending' : 'compliant';
            $this->software[] = $this->createAsset([
                'name' => $name, 'type' => 'software', 'description' => $name . ' enterprise application platform.',
                'criticality' => $crittys[($i + 1) % count($crittys)], 'environment' => $i % 6 === 5 ? 'staging' : 'production',
                'ownerId' => $owners[$i % count($owners)], 'supportGroupId' => $this->groupId('applications'),
                'location' => 'Cloud / EU-West', 'category' => 'application',
                'vendor' => in_array($vendor, ['Microsoft', 'Dell', 'HPE', 'Cisco', 'VMware', 'Oracle', 'IBM', 'Red Hat', 'in-house'], true) ? $vendor : 'Other / third party',
                'version' => $version, 'licenseType' => $licenseType, 'licenseCount' => $count,
                'licenseExpiry' => $this->date(60 + ($i % 8) * 45),
                'goLiveDate' => $this->date(-800 + $i * 15), 'endOfSupportDate' => $this->date(400 + ($i % 7) * 90),
                'refreshDate' => $this->date($i % 8 === 0 ? -5 : 90 + ($i % 4) * 30),
                'vendorSupportEndDate' => $this->date(300 + ($i % 6) * 60),
                'lastVerifiedAt' => $this->date(-30 + ($i % 20)), 'complianceStatus' => $compliance,
                'complianceExpiry' => $this->date(120 + ($i % 5) * 50),
                'customFields' => ['costCentre' => 'CC' . (200 + ($i % 5)), 'contractOwner' => 'Procurement', 'licenseModel' => $licenseType],
            ]);
        }
        // Databases
        $dbDefs = [['db-payroll-prod', 'Payroll database', 'critical'], ['db-hr-prod', 'HR database', 'high'], ['db-crm-prod', 'CRM database', 'high'], ['db-finance-prod', 'Finance database', 'critical'], ['db-warehouse-prod', 'Data warehouse', 'high'], ['db-identity-prod', 'Identity database', 'critical'], ['db-app-staging', 'Staging application database', 'medium'], ['db-archive-prod', 'Archive database', 'low']];
        foreach ($dbDefs as $i => [$name, $description, $crit]) {
            $env = str_contains($name, 'staging') ? 'staging' : 'production';
            $this->databases[] = $this->createAsset([
                'name' => $name, 'type' => 'database', 'description' => $description . ' hosting transactional data.',
                'criticality' => $crit, 'environment' => $env, 'ownerId' => $this->userId('oliver'),
                'supportGroupId' => $this->groupId('applications'), 'location' => $env === 'staging' ? 'Manchester DC2' : 'London DC1',
                'category' => 'storage', 'networkId' => $this->networks[$env === 'staging' ? 6 : 1]->id,
                'dependsOnIds' => [$this->servers[10 + $i]->id, $this->networks[$env === 'staging' ? 6 : 1]->id],
                'goLiveDate' => $this->date(-700 + $i * 20), 'endOfSupportDate' => $this->date(500 + ($i % 4) * 100),
                'refreshDate' => $this->date(90), 'vendorSupportEndDate' => $this->date(350),
                'lastVerifiedAt' => $this->date(-20), 'complianceStatus' => $i === 6 ? 'pending' : 'compliant',
                'complianceExpiry' => $this->date(150), 'notes' => 'RMAN backup to tape/object storage; quarterly restore test.',
                'customFields' => ['engine' => $i % 2 === 0 ? 'PostgreSQL 16' : 'SQL Server 2022', 'backupPolicy' => 'Daily incremental, weekly full', 'dataClass' => $crit === 'critical' ? 'Confidential' : 'Internal'],
            ]);
        }
        // Logical applications
        $appDefs = [['Payments API', 'critical'], ['Customer Portal', 'critical'], ['Identity Provider', 'critical'], ['Data Integration Hub', 'high'], ['Backup Console', 'high'], ['Monitoring Stack', 'high'], ['CI/CD Pipeline', 'high'], ['Email Gateway', 'high'], ['Service Desk Portal', 'medium'], ['Analytics Platform', 'medium']];
        foreach ($appDefs as $i => [$name, $crit]) {
            $this->applications[] = $this->createAsset([
                'name' => $name, 'type' => 'application', 'description' => $name . ' workload and service tier.',
                'criticality' => $crit, 'environment' => 'production', 'ownerId' => $owners[$i % count($owners)],
                'supportGroupId' => $this->groupId('applications'), 'location' => 'Cloud / EU-West',
                'category' => 'application', 'networkId' => $this->networks[$i % 5 === 4 ? 9 : 0]->id,
                'dependsOnIds' => [$this->servers[5 + $i]->id, $this->databases[$i % count($this->databases)]->id, $this->networks[0]->id],
                'goLiveDate' => $this->date(-600 + $i * 15), 'endOfSupportDate' => $this->date(600),
                'refreshDate' => $this->date($i % 6 === 0 ? -25 : 120), 'vendorSupportEndDate' => $this->date(450),
                'lastVerifiedAt' => $this->date(-25), 'complianceStatus' => 'compliant', 'complianceExpiry' => $this->date(200),
                'customFields' => ['ownerTeam' => 'Applications & Data', 'tier' => $crit, 'runbook' => 'KB linked'],
            ]);
        }
    }

    private function seedCustomers(): void
    {
        $tag = strtoupper(substr(bin2hex(random_bytes(2)), 0, 4));
        $specs = [
            'internal' => [
                'name' => $this->tenantName,
                'code' => 'NORTHWIND',
                'description' => 'Internal IT and shared services - the tenant organisation is also its own customer.',
                'manager' => 'demo',
                'sites' => [
                    ['London HQ', 'United Kingdom', 'London', '1 Northwind Way, London', 'Europe/London', 'Mon-Fri 08:00-18:00'],
                    ['Manchester Office', 'United Kingdom', 'Manchester', '20 Deansgate, Manchester', 'Europe/London', 'Mon-Fri 08:00-18:00'],
                ],
                'contacts' => [
                    ['Dana Demo', 'demo', 'IT Service Manager', '+44 20 7946 0100', 'London HQ', false],
                    ['Sofia Rossi', 'sofia', 'Service Desk Analyst', '+44 20 7946 0101', 'London HQ', false],
                    ['Emma Clarke', 'emma', 'Workplace Engineer', '+44 161 496 0102', 'Manchester Office', false],
                    ['Ben Taylor', 'ben.taylor@northwind.example', 'Finance Systems Analyst', '+44 20 7946 0103', 'London HQ', false],
                    ['Grace Evans', 'grace.evans@northwind.example', 'HR Operations Partner', '+44 20 7946 0104', 'London HQ', false],
                    ['Ryan Murphy', 'ryan.murphy@northwind.example', 'Sales Operations Lead', '+44 161 496 0105', 'Manchester Office', false],
                ],
                'contract' => ['Internal IT Service Agreement', 'NW-IT-2026-' . $tag, '24x7', '99.9% monthly', 60, 480, 'premium'],
                'extraContracts' => [],
            ],
            'contoso' => [
                'name' => 'Contoso Manufacturing',
                'code' => 'CONTOSO',
                'description' => 'Strategic manufacturing customer with a 24x7 managed service agreement.',
                'manager' => 'alex',
                'sites' => [
                    ['Contoso London Plant', 'United Kingdom', 'London', '100 Riverside Industrial Estate, London', 'Europe/London', '24x7'],
                    ['Contoso Leeds Warehouse', 'United Kingdom', 'Leeds', '45 Logistics Park, Leeds', 'Europe/London', 'Mon-Fri 07:00-19:00'],
                ],
                'contacts' => [
                    ['James Wilson', 'james.wilson@contoso.example', 'IT Manager', '+44 20 7946 0200', 'Contoso London Plant', true],
                    ['Daniel Okafor', 'daniel.okafor@contoso.example', 'Finance Systems Lead', '+44 20 7946 0201', 'Contoso London Plant', false],
                    ['Mia Foster', 'mia.foster@contoso.example', 'Plant Operations Director', '+44 113 496 0202', 'Contoso Leeds Warehouse', false],
                ],
                'contract' => ['Contoso Managed Service Agreement', 'CTR-CONTOSO-2026-' . $tag, '24x7', '99.95% monthly', 30, 240, 'premium'],
                'extraContracts' => [
                    ['Project Aurora Transition Plan', 'CTR-CONTOSO-AURORA-' . $tag, 'draft', 'Mon-Fri 08:00-18:00', '99.5% monthly', 120, 960],
                ],
            ],
            'fabrikam' => [
                'name' => 'Fabrikam Retail',
                'code' => 'FABRIKAM',
                'description' => 'Retail customer on business-hours support with seasonal storefront peaks.',
                'manager' => 'sofia',
                'sites' => [
                    ['Fabrikam Bristol HQ', 'United Kingdom', 'Bristol', '5 Harbourside Retail Park, Bristol', 'Europe/London', 'Mon-Fri 08:00-18:00'],
                ],
                'contacts' => [
                    ['Chloe Martin', 'chloe.martin@fabrikam.example', 'Store Operations Manager', '+44 117 496 0300', 'Fabrikam Bristol HQ', true],
                    ['Aisha Khan', 'aisha.khan@fabrikam.example', 'Finance Systems Manager', '+44 117 496 0301', 'Fabrikam Bristol HQ', false],
                ],
                'contract' => ['Fabrikam Business Hours Support', 'CTR-FABRIKAM-2026-' . $tag, 'Mon-Fri 08:00-18:00', '99.5% monthly', 120, 1440, 'standard'],
                'extraContracts' => [
                    ['Fabrikam Legacy Support (expired)', 'CTR-FABRIKAM-2025-' . $tag, 'expired', 'Mon-Fri 09:00-17:30', '95% business hours', 240, 2880],
                ],
            ],
        ];
        foreach ($specs as $key => $spec) {
            $org = $this->app->customerService->createOrganisation($this->ctx, [
                'name' => $spec['name'],
                'code' => $spec['code'],
                'status' => 'active',
                'accountManagerId' => $this->userId($spec['manager']),
                'description' => $spec['description'],
            ]);
            $sites = [];
            foreach ($spec['sites'] as [$name, $country, $location, $address, $timezone, $serviceHours]) {
                $sites[] = $this->app->customerService->createSite($this->ctx, [
                    'organisationId' => $org->id,
                    'name' => $name,
                    'country' => $country,
                    'location' => $location,
                    'address' => $address,
                    'timezone' => $timezone,
                    'serviceHours' => $serviceHours,
                    'active' => true,
                ]);
            }
            $contacts = [];
            foreach ($spec['contacts'] as [$name, $emailOrUser, $jobTitle, $phone, $location, $vip]) {
                if (str_contains($emailOrUser, '@')) {
                    $email = $emailOrUser;
                } else {
                    $loginEmail = $this->users[$emailOrUser]->email ?? '';
                    $email = filter_var($loginEmail, FILTER_VALIDATE_EMAIL) !== false ? $loginEmail : $this->uniqueEmail($emailOrUser);
                }
                $contacts[] = $this->app->customerService->createContact($this->ctx, [
                    'organisationId' => $org->id,
                    'userId' => isset($this->users[$emailOrUser]) ? $this->users[$emailOrUser]->id : null,
                    'name' => $name,
                    'email' => $email,
                    'jobTitle' => $jobTitle,
                    'phone' => $phone,
                    'location' => $location,
                    'preferredContactMethod' => $vip ? 'phone' : 'email',
                    'vip' => $vip,
                    'active' => true,
                ]);
            }
            [$cName, $cRef, $cHours, $cAvail, $cResp, $cRes, $cTier] = $spec['contract'];
            $contract = $this->app->customerService->createContract($this->ctx, [
                'organisationId' => $org->id,
                'name' => $cName,
                'reference' => $cRef,
                'status' => 'active',
                'startDate' => $this->date(-365),
                'endDate' => $this->date(365),
                'serviceHours' => $cHours,
                'availabilityTarget' => $cAvail,
                'incidentResponseMinutes' => $cResp,
                'incidentResolutionMinutes' => $cRes,
                'coveredAssetIds' => [],
                'ownerId' => $this->userId('demo'),
                'notes' => 'Demo ' . $cTier . ' entitlement - incident SLA targets override the priority defaults for linked incidents.',
            ]);
            foreach ($spec['extraContracts'] as [$eName, $eRef, $eStatus, $eHours, $eAvail, $eResp, $eRes]) {
                $this->app->customerService->createContract($this->ctx, [
                    'organisationId' => $org->id,
                    'name' => $eName,
                    'reference' => $eRef,
                    'status' => $eStatus,
                    'startDate' => $eStatus === 'expired' ? $this->date(-730) : $this->date(30),
                    'endDate' => $eStatus === 'expired' ? $this->date(-365) : $this->date(455),
                    'serviceHours' => $eHours,
                    'availabilityTarget' => $eAvail,
                    'incidentResponseMinutes' => $eResp,
                    'incidentResolutionMinutes' => $eRes,
                    'coveredAssetIds' => [],
                    'ownerId' => $this->userId('demo'),
                    'notes' => $eStatus === 'draft' ? 'Draft transition plan for upcoming project onboarding.' : 'Historical expired agreement retained for reporting.',
                ]);
            }
            $this->customerProfiles[$key] = ['org' => $org, 'sites' => $sites, 'contacts' => $contacts, 'contract' => $contract];
        }
    }

    /** @return array{customerOrganisationId:string,customerContactId:string,siteId:string,contractId:string} */
    private function customerLinksFor(string $profileKey, string $requesterEmail, int $index = 0): array
    {
        $profile = $this->customerProfiles[$profileKey] ?? $this->customerProfiles['internal'] ?? null;
        if ($profile === null) {
            return [];
        }
        $contact = null;
        foreach ($profile['contacts'] as $candidate) {
            if (strcasecmp($candidate->email, $requesterEmail) === 0) {
                $contact = $candidate;
                break;
            }
        }
        $contact = $contact ?? $profile['contacts'][0];
        $site = $profile['sites'][$index % max(1, count($profile['sites']))] ?? null;
        return [
            'customerOrganisationId' => $profile['org']->id,
            'customerContactId' => $contact?->id ?? '',
            'siteId' => $site?->id ?? '',
            'contractId' => $profile['contract']->id,
        ];
    }

    /** Standing demo/verification fixtures for tenant-defined service catalogue items. */
    private function seedServiceCatalogue(): void
    {
        try {
            $hasWorkplaceCategory = false;
            foreach ($this->app->dataListService->listFor($this->ctx, \TinyTickets\Services\DataListService::SERVICE_CATALOG_CATEGORIES) as $category) {
                if (($category['id'] ?? '') === 'workplace') { $hasWorkplaceCategory = true; break; }
            }
            if (!$hasWorkplaceCategory) {
                $this->app->dataListService->create($this->ctx, [
                    'listKey' => \TinyTickets\Services\DataListService::SERVICE_CATALOG_CATEGORIES,
                    'id' => 'workplace', 'label' => 'Workplace & onboarding',
                    'description' => 'Onboarding, workplace equipment and end-user services.',
                    'icon' => 'bi-person-plus', 'color' => 'primary', 'sortOrder' => 5,
                ]);
            }
            $this->app->serviceCatalogService->create($this->ctx, [
                'name' => 'New starter onboarding',
                'code' => 'new-starter-onboarding',
                'description' => 'Provision accounts, devices and access for a new joiner.',
                'category' => 'workplace',
                'icon' => 'bi-person-plus',
                'color' => 'primary',
                'visibility' => 'public',
                'sortOrder' => 10,
                'billingModel' => 'one_time',
                'pricing' => [['unit' => 'currency', 'amount' => 1200.0, 'cadence' => 'one_time', 'perSeat' => false, 'currency' => 'GBP']],
                'hooks' => [],
                'active' => true,
                'ownerId' => $this->userId('sofia') ?? $this->userId('demo'),
                'supportGroupId' => $this->groupId('workplace') ?? $this->groupId('servicedesk'),
                'defaultPriority' => 'medium',
                'formFields' => [
                    ['name' => 'title', 'label' => 'Request summary', 'type' => 'text', 'required' => true, 'col' => 12, 'minLength' => 5, 'maxLength' => 160],
                    ['name' => 'description', 'label' => 'Start date and role details', 'type' => 'textarea', 'required' => true, 'col' => 12, 'minLength' => 10, 'maxLength' => 2000, 'rows' => 3],
                    ['name' => 'startDate', 'label' => 'Start date', 'type' => 'date', 'required' => true, 'col' => 6],
                    ['name' => 'equipment', 'label' => 'Equipment', 'type' => 'select', 'required' => true, 'col' => 6, 'default' => 'laptop', 'options' => [
                        ['value' => 'laptop', 'label' => 'Standard laptop'],
                        ['value' => 'desktop', 'label' => 'Desktop workstation'],
                        ['value' => 'none', 'label' => 'No device required'],
                    ]],
                    ['name' => 'accessories', 'label' => 'Accessories', 'type' => 'checkbox-group', 'col' => 12, 'options' => [
                        ['value' => 'dock', 'label' => 'Docking station'],
                        ['value' => 'headset', 'label' => 'Headset'],
                        ['value' => 'phone', 'label' => 'Mobile phone'],
                    ]],
                ],
                'eligibility' => [],
                'entitlement' => ['slaResponseMinutes' => 60, 'slaResolutionMinutes' => 1440],
                'cost' => 1200.0,
                'currency' => 'GBP',
                'approvalRequired' => true,
                'approverType' => 'manager',
                'approvalThresholdCost' => null,
                'fulfilmentChecklist' => ['Create directory account', 'Assign licenses and groups', 'Prepare and ship device', 'Confirm handover with manager'],
                'fulfilmentDurationMinutes' => 480,
            ]);
            $this->app->serviceCatalogService->create($this->ctx, [
                'name' => 'Privileged access review',
                'code' => 'privileged-access-review',
                'description' => 'Time-bound elevated access for infrastructure or security work.',
                'category' => 'access',
                'icon' => 'bi-shield-lock',
                'color' => 'warning',
                'visibility' => 'internal',
                'sortOrder' => 20,
                'active' => true,
                'ownerId' => $this->userId('liam') ?? $this->userId('demo'),
                'supportGroupId' => $this->groupId('security') ?? $this->groupId('servicedesk'),
                'defaultPriority' => 'high',
                'formFields' => [
                    ['name' => 'title', 'label' => 'Request summary', 'type' => 'text', 'required' => true, 'col' => 12, 'minLength' => 5, 'maxLength' => 160],
                    ['name' => 'description', 'label' => 'Business justification', 'type' => 'textarea', 'required' => true, 'col' => 12, 'minLength' => 10, 'maxLength' => 2000, 'rows' => 3],
                    ['name' => 'ciId', 'label' => 'Target system / CI', 'type' => 'ci-select', 'required' => true, 'col' => 6, 'ciTypes' => ['service', 'software', 'server', 'database', 'application']],
                    ['name' => 'expiresOn', 'label' => 'Access expiry date', 'type' => 'date', 'required' => true, 'col' => 6],
                ],
                'eligibility' => ['mode' => 'all', 'roles' => [
                    'app:tiny_tickets:incident_manager', 'app:tiny_tickets:support_agent', 'app:tiny_tickets:configuration_manager',
                    'app:tiny_tickets:security_manager', 'app:tiny_tickets:service_request_manager',
                ]],
                'entitlement' => ['slaResponseMinutes' => 120, 'slaResolutionMinutes' => 480],
                'cost' => null,
                'currency' => null,
                'approvalRequired' => true,
                'approverType' => 'service_request_manager',
                'approvalThresholdCost' => null,
                'fulfilmentChecklist' => ['Verify justification', 'Grant time-bound role', 'Schedule access expiry review'],
                'fulfilmentDurationMinutes' => 240,
                'billingModel' => 'one_time',
                'hooks' => [],
            ]);

            $removalOffering = $this->app->serviceCatalogService->create($this->ctx, [
                'name' => 'Cancel product subscription',
                'code' => 'subscription-removal',
                'description' => 'Unsubscribe from or remove an active Work Plaza product/subscription.',
                'category' => 'service',
                'icon' => 'bi-x-circle',
                'color' => 'secondary',
                'visibility' => 'public',
                'sortOrder' => 900,
                'active' => true,
                'ownerId' => $this->userId('sofia') ?? $this->userId('demo'),
                'supportGroupId' => $this->groupId('servicedesk') ?? $this->groupId('workplace'),
                'defaultPriority' => 'medium',
                'formFields' => [
                    ['name' => 'title', 'label' => 'Request summary', 'type' => 'text', 'required' => true, 'col' => 12, 'minLength' => 5, 'maxLength' => 160, 'default' => 'Cancel subscription'],
                    ['name' => 'description', 'label' => 'Removal details', 'type' => 'textarea', 'required' => true, 'col' => 12, 'minLength' => 10, 'maxLength' => 2000, 'rows' => 3, 'default' => 'Please remove the selected product subscription.'],
                ],
                'eligibility' => [],
                'entitlement' => ['slaResponseMinutes' => 60, 'slaResolutionMinutes' => 480],
                'cost' => null,
                'currency' => null,
                'approvalRequired' => false,
                'approverType' => 'none',
                'approvalThresholdCost' => null,
                'fulfilmentChecklist' => ['Confirm the selected product', 'Remove access or licence from the user', 'Mark the Work Plaza product removed'],
                'fulfilmentDurationMinutes' => 15,
                'billingModel' => 'one_time',
                'hooks' => ['deactivate' => 'work_plaza_inventory'],
            ]);
            $removalOfferingId = $removalOffering->id;

            // Common modern-workplace offerings for end-to-end onboarding/self-service demos.
            // Each item carries its own cost/currency; item owners can choose a different 3-letter currency per offering.
            $workplace = $this->groupId('workplace') ?? $this->groupId('servicedesk');
            $infrastructure = $this->groupId('infrastructure') ?? $this->groupId('servicedesk');
            $security = $this->groupId('security') ?? $this->groupId('servicedesk');
            $common = static fn (string $descriptionLabel = 'Details', string $descriptionPlaceholder = '') => [
                ['name' => 'title', 'label' => 'Request summary', 'type' => 'text', 'required' => true, 'col' => 12, 'minLength' => 5, 'maxLength' => 160],
                ['name' => 'description', 'label' => $descriptionLabel, 'type' => 'textarea', 'required' => true, 'col' => 12, 'minLength' => 10, 'maxLength' => 2000, 'rows' => 3, 'placeholder' => $descriptionPlaceholder],
            ];
            $modernOfferings = [
                [
                    'name' => 'Terminal server access', 'code' => 'terminal-server-access',
                    'description' => 'Request access to a shared terminal server host pool, published application or privileged jump host.',
                    'category' => 'access', 'icon' => 'bi-pc-display', 'color' => 'info', 'sortOrder' => 30,
                    'ownerId' => $this->userId('priya') ?? $this->userId('demo'), 'supportGroupId' => $infrastructure,
                    'defaultPriority' => 'high', 'cost' => 15.0, 'currency' => 'EUR', 'approvalRequired' => true,
                    'formFields' => array_merge($common('Business justification'), [
                        ['name' => 'server', 'label' => 'Terminal server pool', 'type' => 'select', 'required' => true, 'col' => 6, 'options' => [
                            ['value' => 'rdp-pool', 'label' => 'RDP session host pool'],
                            ['value' => 'app-pool', 'label' => 'Published application pool'],
                            ['value' => 'admin-jump', 'label' => 'Privileged jump host'],
                        ]],
                        ['name' => 'duration', 'label' => 'Access duration', 'type' => 'select', 'required' => true, 'col' => 6, 'default' => 'day', 'options' => [
                            ['value' => 'day', 'label' => 'One day'],
                            ['value' => 'week', 'label' => 'One week'],
                            ['value' => 'month', 'label' => 'One month'],
                        ]],
                    ]),
                    'fulfilmentChecklist' => ['Verify justification and host pool', 'Add user to approved access group', 'Set expiry review', 'Confirm connection details with requester'],
                    'fulfilmentDurationMinutes' => 120,
                ],
                [
                    'name' => 'Virtual machine', 'code' => 'virtual-machine',
                    'description' => 'Provision a cloud or virtualisation host for development, testing or a production workload.',
                    'category' => 'hardware', 'icon' => 'bi-hdd-rack', 'color' => 'primary', 'sortOrder' => 40,
                    'ownerId' => $this->userId('lucas') ?? $this->userId('demo'), 'supportGroupId' => $infrastructure,
                    'defaultPriority' => 'high', 'cost' => 180.0, 'currency' => 'EUR', 'approvalRequired' => true,
                    'formFields' => array_merge($common('Workload details'), [
                        ['name' => 'environment', 'label' => 'Environment', 'type' => 'select', 'required' => true, 'col' => 4, 'default' => 'dev', 'options' => [
                            ['value' => 'dev', 'label' => 'Development'],
                            ['value' => 'staging', 'label' => 'Staging'],
                            ['value' => 'production', 'label' => 'Production'],
                        ]],
                        ['name' => 'size', 'label' => 'Size', 'type' => 'select', 'required' => true, 'col' => 4, 'default' => 'small', 'options' => [
                            ['value' => 'small', 'label' => 'Small - 2 vCPU / 4 GB'],
                            ['value' => 'medium', 'label' => 'Medium - 4 vCPU / 16 GB'],
                            ['value' => 'large', 'label' => 'Large - 8 vCPU / 32 GB'],
                        ]],
                        ['name' => 'os', 'label' => 'Operating system', 'type' => 'select', 'required' => true, 'col' => 4, 'default' => 'ubuntu', 'options' => [
                            ['value' => 'ubuntu', 'label' => 'Ubuntu Server'],
                            ['value' => 'windows-server', 'label' => 'Windows Server'],
                            ['value' => 'rhel', 'label' => 'Red Hat Enterprise Linux'],
                        ]],
                    ]),
                    'fulfilmentChecklist' => ['Approve owner and environment tier', 'Provision VM from approved template', 'Register VM in the CMDB', 'Confirm access and handover notes'],
                    'fulfilmentDurationMinutes' => 180,
                ],
                [
                    'name' => 'Storage allocation', 'code' => 'storage-allocation',
                    'description' => 'Request additional block, file or object storage for a team, project or workload.',
                    'category' => 'service', 'icon' => 'bi-hdd-stack', 'color' => 'info', 'sortOrder' => 50,
                    'ownerId' => $this->userId('priya') ?? $this->userId('demo'), 'supportGroupId' => $infrastructure,
                    'defaultPriority' => 'medium', 'cost' => 90.0, 'currency' => 'USD', 'approvalRequired' => true,
                    'formFields' => array_merge($common('Capacity justification'), [
                        ['name' => 'capacityGb', 'label' => 'Capacity (GB)', 'type' => 'number', 'required' => true, 'col' => 6, 'min' => 10, 'max' => 4096, 'default' => 100],
                        ['name' => 'tier', 'label' => 'Storage tier', 'type' => 'select', 'required' => true, 'col' => 6, 'default' => 'standard', 'options' => [
                            ['value' => 'standard', 'label' => 'Standard'],
                            ['value' => 'performance', 'label' => 'High performance'],
                            ['value' => 'archive', 'label' => 'Archive / cold'],
                        ]],
                    ]),
                    'fulfilmentChecklist' => ['Validate capacity and backup tier', 'Allocate storage to requested scope', 'Confirm mount/path details with requester'],
                    'fulfilmentDurationMinutes' => 90,
                ],
                [
                    'name' => 'Office license', 'code' => 'office-license',
                    'description' => 'Assign an office productivity license per seat to a starter or existing employee.',
                    'category' => 'software', 'icon' => 'bi-window-stack', 'color' => 'success', 'sortOrder' => 60,
                    'ownerId' => $this->userId('emma') ?? $this->userId('demo'), 'supportGroupId' => $workplace,
                    'defaultPriority' => 'medium', 'cost' => 18.0, 'currency' => 'GBP', 'approvalRequired' => true,
                    'formFields' => array_merge($common('Who needs the license?'), [
                        ['name' => 'seats', 'label' => 'Seats', 'type' => 'number', 'required' => true, 'col' => 4, 'min' => 1, 'max' => 500, 'default' => 1],
                        ['name' => 'licensePlan', 'label' => 'License plan', 'type' => 'select', 'required' => true, 'col' => 8, 'default' => 'standard', 'options' => [
                            ['value' => 'standard', 'label' => 'Standard office suite'],
                            ['value' => 'premium', 'label' => 'Premium productivity suite'],
                        ]],
                    ]),
                    'fulfilmentChecklist' => ['Confirm user and seat count', 'Assign license in tenant admin centre', 'Record assigned seats against the user', 'Notify requester'],
                    'fulfilmentDurationMinutes' => 30,
                ],
                [
                    'name' => 'Email account', 'code' => 'email-account',
                    'description' => 'Create or update a user mailbox, shared mailbox or room mailbox.',
                    'category' => 'software', 'icon' => 'bi-envelope-at', 'color' => 'info', 'sortOrder' => 70,
                    'ownerId' => $this->userId('emma') ?? $this->userId('demo'), 'supportGroupId' => $workplace,
                    'defaultPriority' => 'medium', 'cost' => 6.0, 'currency' => 'USD', 'approvalRequired' => false,
                    'formFields' => array_merge($common('Mailbox details'), [
                        ['name' => 'mailboxType', 'label' => 'Mailbox type', 'type' => 'select', 'required' => true, 'col' => 6, 'default' => 'user', 'options' => [
                            ['value' => 'user', 'label' => 'User mailbox'],
                            ['value' => 'shared', 'label' => 'Shared mailbox'],
                            ['value' => 'room', 'label' => 'Room / resource mailbox'],
                        ]],
                        ['name' => 'displayName', 'label' => 'Display name', 'type' => 'text', 'required' => true, 'col' => 6, 'maxLength' => 120],
                    ]),
                    'fulfilmentChecklist' => ['Validate mailbox name and owner', 'Create or update mailbox', 'Confirm send/receive test', 'Note account in onboarding record'],
                    'fulfilmentDurationMinutes' => 30,
                ],
                [
                    'name' => 'AD account', 'code' => 'ad-account',
                    'description' => 'Create or update an Active Directory / directory user account for a new starter or contractor.',
                    'category' => 'access', 'icon' => 'bi-person-badge', 'color' => 'warning', 'sortOrder' => 80,
                    'ownerId' => $this->userId('liam') ?? $this->userId('demo'), 'supportGroupId' => $security,
                    'defaultPriority' => 'high', 'cost' => 25.0, 'currency' => 'GBP', 'approvalRequired' => true,
                    'formFields' => array_merge($common('Account details'), [
                        ['name' => 'username', 'label' => 'Directory username', 'type' => 'text', 'required' => true, 'col' => 6, 'maxLength' => 80, 'placeholder' => 'firstname.lastname'],
                        ['name' => 'department', 'label' => 'Department', 'type' => 'text', 'required' => true, 'col' => 6, 'maxLength' => 120],
                    ]),
                    'fulfilmentChecklist' => ['Verify identity and line manager', 'Create directory account and initial groups', 'Record account in user onboarding inventory', 'Confirm sign-in with requester'],
                    'fulfilmentDurationMinutes' => 45,
                ],
            ];
            $pricingMeta = [
                'terminal-server-access' => ['billingModel' => 'one_time', 'pricing' => [['unit' => 'currency', 'amount' => 15.0, 'cadence' => 'one_time', 'perSeat' => false, 'currency' => 'EUR']], 'hooks' => []],
                'virtual-machine' => ['billingModel' => 'subscription', 'pricing' => [['unit' => 'token', 'amount' => 4.0, 'cadence' => 'monthly', 'perSeat' => false, 'currency' => null]], 'productKey' => 'virtual_machine', 'removalCatalogItemId' => $removalOfferingId],
                'storage-allocation' => ['billingModel' => 'subscription', 'pricing' => [['unit' => 'token', 'amount' => 1.0, 'cadence' => 'monthly', 'perSeat' => false, 'currency' => null]], 'productKey' => 'storage_allocation', 'removalCatalogItemId' => $removalOfferingId],
                'office-license' => ['billingModel' => 'subscription', 'pricing' => [['unit' => 'currency', 'amount' => 18.0, 'cadence' => 'monthly', 'perSeat' => true, 'currency' => 'GBP']], 'quantityField' => 'seats', 'productKey' => 'office_license', 'removalCatalogItemId' => $removalOfferingId],
                'email-account' => ['billingModel' => 'subscription', 'pricing' => [['unit' => 'currency', 'amount' => 6.0, 'cadence' => 'monthly', 'perSeat' => false, 'currency' => 'USD']], 'productKey' => 'email_account', 'removalCatalogItemId' => $removalOfferingId],
                'ad-account' => ['billingModel' => 'one_time', 'pricing' => [['unit' => 'currency', 'amount' => 25.0, 'cadence' => 'one_time', 'perSeat' => false, 'currency' => 'GBP']], 'hooks' => []],
            ];
            $emailOffering = null;
            foreach ($modernOfferings as $offering) {
                $created = $this->app->serviceCatalogService->create($this->ctx, array_merge([
                    'visibility' => 'public', 'active' => true,
                    'eligibility' => [],
                    'entitlement' => ['slaResponseMinutes' => 60, 'slaResolutionMinutes' => 1440],
                    'approverType' => $offering['approvalRequired'] ? 'manager' : 'none',
                    'approvalThresholdCost' => null,
                ], $pricingMeta[$offering['code']] ?? [], $offering));
                if ($offering['code'] === 'email-account') {
                    $emailOffering = $created;
                }
            }
            // Standing verification fixture for Work Plaza subscription inventory:
            // a fulfilled email-account request creates an active product line for Emma.
            $fixtureUser = $this->users['emma'] ?? null;
            if ($emailOffering !== null && $fixtureUser !== null) {
                $fixtureCtx = $this->app->auth->contextForUser($fixtureUser);
                $subscriptionRequest = $this->app->serviceRequestService->create($fixtureCtx, [
                    'catalogueItemId' => $emailOffering->id,
                    'formData' => [
                        'title' => 'Work Plaza verification email subscription',
                        'description' => 'Verification fixture subscription for Work Plaza product inventory.',
                        'mailboxType' => 'user',
                        'displayName' => $fixtureUser->name,
                    ],
                ]);
                $this->app->serviceRequestService->action($this->ctx, $subscriptionRequest->id, ['action' => 'start']);
                $this->app->serviceRequestService->action($this->ctx, $subscriptionRequest->id, ['action' => 'fulfill', 'note' => 'Verification fixture mailbox provisioned.']);
            }
        } catch (\Throwable $e) {
            // Keep demo seeding resilient if optional catalogue fixtures conflict.
        }
    }

    private function seedBusinessServices(): void
    {
        $defs = [
            ['Payments & Payroll', 'critical', 'production', 'demo', 'applications', '24x7', '99.99% monthly', 'London DC1', 'Payments processing, payroll runs and finance integrations.', true],
            ['Customer Portal', 'critical', 'production', 'demo', 'applications', '24x7', '99.95% monthly', 'Cloud / EU-West', 'Public customer self-service portal and account management.', true],
            ['Identity & Access', 'critical', 'production', 'demo', 'security', '24x7', '99.99% monthly', 'London DC1', 'Single sign-on, MFA and directory services for all staff and customers.', false],
            ['Email & Collaboration', 'high', 'production', 'demo', 'workplace', 'Mon-Fri 08:00-18:00', '99.9% monthly', 'Cloud / EU-West', 'Corporate email, chat and document collaboration.', true],
            ['Core Network', 'critical', 'production', 'maya', 'network', '24x7', '99.99% monthly', 'London DC1', 'Data centre and WAN connectivity underpinning all services.', false],
            ['Data Platform', 'high', 'production', 'lucas', 'applications', 'Mon-Fri 07:00-19:00', '99.9% monthly', 'London DC1', 'Data warehouse, reporting and analytics pipelines.', false],
            ['Backup & Recovery', 'high', 'production', 'priya', 'infrastructure', '24x7', '99.9% monthly', 'London DC1', 'Backup, replication and disaster recovery for business systems.', false],
            ['HR System', 'high', 'production', 'emma', 'applications', 'Mon-Fri 08:00-18:00', '99.5% monthly', 'Cloud / EU-West', 'Workday HR, absence and onboarding workflows.', false],
            ['Service Desk', 'high', 'production', 'sofia', 'servicedesk', 'Mon-Fri 08:00-18:00', '99.9% business hours', 'Cloud / EU-West', 'Incident, request and knowledge management for the organisation.', false],
            ['E-commerce', 'critical', 'production', 'demo', 'applications', '24x7', '99.95% monthly', 'Cloud / EU-West', 'Online storefront, checkout and fulfilment integrations.', false],
            ['VPN & Remote Access', 'high', 'production', 'maya', 'network', '24x7', '99.9% monthly', 'London DC1', 'Remote access and site-to-site VPN services.', false],
            ['Monitoring & Observability', 'high', 'production', 'priya', 'infrastructure', '24x7', '99.9% monthly', 'London DC1', 'Infrastructure monitoring, log aggregation and alerting.', false],
            ['CI/CD Platform', 'medium', 'production', 'lucas', 'applications', 'Mon-Fri 07:00-19:00', '99.5% monthly', 'Cloud / UK-South', 'Build, test and deployment pipelines for applications.', false],
            ['File & Print Services', 'medium', 'production', 'emma', 'workplace', 'Mon-Fri 08:00-18:00', '99.5% monthly', 'London DC1', 'File shares, document storage and managed print.', false],
            ['Security Operations', 'high', 'production', 'liam', 'security', '24x7', '99.9% monthly', 'London DC1', 'Endpoint protection, SIEM monitoring and vulnerability management.', false],
        ];
        foreach ($defs as $i => [$name, $crit, $env, $ownerKey, $groupKey, $hours, $avail, $location, $description, $isDemoOwned]) {
            $depends = [
                $this->applications[$i % count($this->applications)]->id,
                $this->databases[$i % count($this->databases)]->id,
                $this->servers[20 + $i]->id,
                $this->networks[0]->id,
            ];
            if ($i % 5 === 0) {
                $depends[] = $this->software[$i % count($this->software)]->id;
            }
            $refresh = $i % 5 === 0 ? $this->date(-30) : $this->date(75 + $i * 10);
            $this->services[] = $this->createAsset([
                'name' => $name,
                'type' => 'service',
                'description' => $description,
                'criticality' => $crit,
                'environment' => $env,
                'ownerId' => $this->userId($ownerKey),
                'supportGroupId' => $this->groupId($groupKey),
                'location' => $location,
                'category' => 'business-service',
                'serviceHours' => $hours,
                'availabilityTarget' => $avail,
                'goLiveDate' => $this->date(-1000 + $i * 20),
                'endOfSupportDate' => $i === 0 ? $this->date(-10) : ($i === 1 ? $this->date(30) : $this->date(900)),
                'refreshDate' => $refresh,
                'vendorSupportEndDate' => $i === 0 ? $this->date(-5) : ($i === 1 ? $this->date(45) : $this->date(600)),
                'lastVerifiedAt' => $this->date(-30 + ($i % 5) * 5),
                'complianceStatus' => $i % 7 === 0 ? 'pending' : 'compliant',
                'complianceExpiry' => $this->date($i % 7 === 0 ? 20 : 180 + $i * 10),
                'dependsOnIds' => array_values(array_unique($depends)),
                'notes' => 'Business service owned by ' . ($isDemoOwned ? 'Dana Demo' : $this->users[$ownerKey]->name) . '. Service review aligned to SLA level matrix.',
                'customFields' => ['businessOwner' => $this->users[$ownerKey]->name, 'serviceTier' => $crit, 'reviewCadence' => 'Quarterly', 'costCentre' => 'CC' . (300 + $i)],
                'customerOrganisationId' => $this->customerProfiles['internal']['org']->id ?? null,
                'siteId' => $this->customerProfiles['internal']['sites'][0]->id ?? null,
                'contractId' => $this->customerProfiles['internal']['contract']->id ?? null,
            ]);
        }
    }

    private function seedVulnerabilities(): void
    {
        // Sample NVD API 2.0 shaped feed. Matches demo OS/software/database/network
        // CI properties so the service-owner report shows live vulnerability findings.
        $feed = ['vulnerabilities' => [
            ['cve' => [
                'id' => 'CVE-2026-1001',
                'descriptions' => [['lang' => 'en', 'value' => 'Remote code execution in Windows Server 2022 SMB service allows an authenticated domain user to run arbitrary code.']],
                'published' => $this->iso(-20), 'lastModified' => $this->iso(-5),
                'metrics' => ['cvssMetricV31' => [['cvssData' => ['baseScore' => 9.8, 'baseSeverity' => 'CRITICAL', 'vectorString' => 'CVSS:3.1/AV:N/AC:L/PR:L/UI:N/S:U/C:H/I:H/A:H'], 'baseSeverity' => 'CRITICAL']]],
                'configurations' => [['nodes' => [['cpeMatch' => [['vulnerable' => true, 'criteria' => 'cpe:2.3:o:microsoft:windows_server:2022:*:*:*:*:*:*:*:*']]]]]],
                'references' => [['url' => 'https://nvd.nist.gov/vuln/detail/CVE-2026-1001']],
            ]],
            ['cve' => [
                'id' => 'CVE-2026-1002',
                'descriptions' => [['lang' => 'en', 'value' => 'Use-after-free in the Ubuntu 22.04 OpenSSL package could allow a local attacker to crash a service or escalate privileges.']],
                'published' => $this->iso(-35), 'lastModified' => $this->iso(-8),
                'metrics' => ['cvssMetricV31' => [['cvssData' => ['baseScore' => 8.1, 'baseSeverity' => 'HIGH', 'vectorString' => 'CVSS:3.1/AV:L/AC:H/PR:N/UI:N/S:U/C:H/I:H/A:H'], 'baseSeverity' => 'HIGH']]],
                'configurations' => [['nodes' => [['cpeMatch' => [['vulnerable' => true, 'criteria' => 'cpe:2.3:o:canonical:ubuntu_linux:22.04:*:*:*:*:*:*:*:*']]]]]],
                'references' => [['url' => 'https://nvd.nist.gov/vuln/detail/CVE-2026-1002']],
            ]],
            ['cve' => [
                'id' => 'CVE-2026-1003',
                'descriptions' => [['lang' => 'en', 'value' => 'Confluence Server before 9.2.5 contains an improper access control flaw allowing authenticated users to read restricted pages.']],
                'published' => $this->iso(-14), 'lastModified' => $this->iso(-3),
                'metrics' => ['cvssMetricV31' => [['cvssData' => ['baseScore' => 9.1, 'baseSeverity' => 'CRITICAL', 'vectorString' => 'CVSS:3.1/AV:N/AC:L/PR:L/UI:N/S:C/C:H/I:H/A:N'], 'baseSeverity' => 'CRITICAL']]],
                'configurations' => [['nodes' => [['cpeMatch' => [['vulnerable' => true, 'criteria' => 'cpe:2.3:a:atlassian:confluence:9.2:*:*:*:*:*:*:*:*', 'versionEndExcluding' => '9.2.5']]]]]],
                'references' => [['url' => 'https://nvd.nist.gov/vuln/detail/CVE-2026-1003']],
            ]],
            ['cve' => [
                'id' => 'CVE-2026-1004',
                'descriptions' => [['lang' => 'en', 'value' => 'Splunk Enterprise versions before 9.3.2 could allow a remote user to bypass authentication on a management endpoint.']],
                'published' => $this->iso(-9), 'lastModified' => $this->iso(-2),
                'metrics' => ['cvssMetricV31' => [['cvssData' => ['baseScore' => 8.8, 'baseSeverity' => 'HIGH', 'vectorString' => 'CVSS:3.1/AV:N/AC:L/PR:L/UI:N/S:U/C:H/I:H/A:H'], 'baseSeverity' => 'HIGH']]],
                'configurations' => [['nodes' => [['cpeMatch' => [['vulnerable' => true, 'criteria' => 'cpe:2.3:a:splunk:splunk:9.3:*:*:*:*:*:*:*:*', 'versionEndExcluding' => '9.3.2']]]]]],
                'references' => [['url' => 'https://nvd.nist.gov/vuln/detail/CVE-2026-1004']],
            ]],
            ['cve' => [
                'id' => 'CVE-2026-1005',
                'descriptions' => [['lang' => 'en', 'value' => 'PostgreSQL 16 versions before 16.4 mishandle certain extension scripts, allowing a database user to execute code as the server OS user.']],
                'published' => $this->iso(-27), 'lastModified' => $this->iso(-6),
                'metrics' => ['cvssMetricV31' => [['cvssData' => ['baseScore' => 7.2, 'baseSeverity' => 'HIGH', 'vectorString' => 'CVSS:3.1/AV:N/AC:L/PR:H/UI:N/S:U/C:H/I:H/A:H'], 'baseSeverity' => 'HIGH']]],
                'configurations' => [['nodes' => [['cpeMatch' => [['vulnerable' => true, 'criteria' => 'cpe:2.3:a:postgresql:postgresql:16:*:*:*:*:*:*:*:*', 'versionEndExcluding' => '16.4']]]]]],
                'references' => [['url' => 'https://nvd.nist.gov/vuln/detail/CVE-2026-1005']],
            ]],
            ['cve' => [
                'id' => 'CVE-2026-1006',
                'descriptions' => [['lang' => 'en', 'value' => 'Cisco Catalyst 9300 series switches running vulnerable IOS-XE releases may drop management-plane traffic under a crafted IPv6 packet flood.']],
                'published' => $this->iso(-12), 'lastModified' => $this->iso(-1),
                'metrics' => ['cvssMetricV31' => [['cvssData' => ['baseScore' => 7.5, 'baseSeverity' => 'HIGH', 'vectorString' => 'CVSS:3.1/AV:N/AC:L/PR:N/UI:N/S:U/C:N/I:N/A:H'], 'baseSeverity' => 'HIGH']]],
                'configurations' => [['nodes' => [['cpeMatch' => [['vulnerable' => true, 'criteria' => 'cpe:2.3:h:cisco:catalyst_9300:-:*:*:*:*:*:*:*']]]]]],
                'references' => [['url' => 'https://nvd.nist.gov/vuln/detail/CVE-2026-1006']],
            ]],
            ['cve' => [
                'id' => 'CVE-2026-1007',
                'descriptions' => [['lang' => 'en', 'value' => 'VMware ESXi 8.0 contains an out-of-bounds write in a virtual device that can be triggered by a guest with local administrative privileges.']],
                'published' => $this->iso(-18), 'lastModified' => $this->iso(-4),
                'metrics' => ['cvssMetricV31' => [['cvssData' => ['baseScore' => 7.8, 'baseSeverity' => 'HIGH', 'vectorString' => 'CVSS:3.1/AV:L/AC:L/PR:H/UI:N/S:U/C:H/I:H/A:H'], 'baseSeverity' => 'HIGH']]],
                'configurations' => [['nodes' => [['cpeMatch' => [['vulnerable' => true, 'criteria' => 'cpe:2.3:o:vmware:esxi:8.0:*:*:*:*:*:*:*:*']]]]]],
                'references' => [['url' => 'https://nvd.nist.gov/vuln/detail/CVE-2026-1007']],
            ]],
        ]];
        $this->app->vulnerabilityService->importWithProvider($this->tenantId, new \TinyTickets\Security\NistNvdProvider(), $feed);
    }

    private function seedRoutingRules(): void
    {
        // Ordered demo rules showing every condition/strategy capability:
        // priority/channel/category/keyword conditions, all vs any matching,
        // group_default, round_robin, least_load and queue strategies.
        $rules = [
            [5, 'Critical incidents - Service Desk triage queue', 'All critical incidents (including major incidents) go to the Service Desk queue unassigned so the duty manager can triage and appoint a commander.', 'all', '', 'critical', '', '', 'servicedesk', 'queue'],
            [10, 'Security incidents - Security Operations triage', 'Security category incidents go to Security Operations as a group queue for analyst triage (no automatic assignment).', 'all', 'security', '', '', '', 'security', 'queue'],
            [20, 'VPN, Wi-Fi and connectivity - Network least-busy', 'Any network category incident OR any title/description mentioning VPN/Wi-Fi/router/switch/firewall/connectivity goes to Network Operations using its default least-load strategy.', 'any', 'network', '', '', 'vpn, wifi, wi-fi, router, switch, firewall, connectivity', 'network', 'group_default'],
            [30, 'Phishing and malware alerts - Security queue', 'Any incident mentioning phishing, malware, ransomware or suspicious content is queued for Security Operations regardless of category.', 'all', '', '', '', 'phishing, malware, ransomware, suspicious', 'security', 'queue'],
            [40, 'Email, mailbox and collaboration - Workplace round robin', 'Email category incidents or mailbox/Outlook/Teams/SharePoint keywords route to Workplace Technology and rotate across its analysts.', 'any', 'email', '', '', 'mailbox, outlook, teams, sharepoint, calendar', 'workplace', 'round_robin'],
            [50, 'Software and business applications - least busy', 'Software category incidents go to Applications & Data and are assigned to the least-loaded active analyst.', 'all', 'software', '', '', '', 'applications', 'least_load'],
            [60, 'Walk-in, chat and hardware triage - Service Desk queue', 'Any walk-in or chat contact, hardware category, or laptop/dock/printer/monitor keyword goes to the Service Desk group queue for triage.', 'any', 'hardware', '', 'walk_in', 'laptop, dock, printer, monitor, keyboard, chat', 'servicedesk', 'queue'],
            [70, 'Facilities and other requests - Service Desk round robin', 'Facilities and other/uncategorised incidents rotate across the Service Desk team.', 'any', 'facilities', '', '', '', 'servicedesk', 'round_robin'],
            [999, 'Everything else - Service Desk round robin', 'Wildcard catch-all rule: any incident not matched above is rotated across active Service Desk analysts.', 'all', '', '', '', '', 'servicedesk', 'round_robin'],
        ];
        foreach ($rules as [$order, $name, $description, $match, $category, $priority, $channel, $keywords, $groupKey, $strategy]) {
            try {
                $this->app->routingRuleService->create($this->ctx, [
                    'order' => $order, 'name' => $name, 'description' => $description, 'match' => $match,
                    'category' => $category, 'priority' => $priority, 'channel' => $channel,
                    'keywords' => $keywords, 'groupId' => $this->groupId($groupKey), 'strategy' => $strategy,
                ]);
            } catch (\Throwable) {
                // Routing rule test shape may differ; demo data continues either way.
            }
        }
    }

    private function seedIncidents(): void
    {
        $requesters = [
            ['Emma Clarke', 'emma.clarke@northwind.example', 'internal'], ['James Wilson', 'james.wilson@contoso.example', 'contoso'],
            ['Chloe Martin', 'chloe.martin@fabrikam.example', 'fabrikam'], ['Daniel Okafor', 'daniel.okafor@contoso.example', 'contoso'],
            ['Aisha Khan', 'aisha.khan@fabrikam.example', 'fabrikam'], ['Ben Taylor', 'ben.taylor@northwind.example', 'internal'],
            ['Grace Evans', 'grace.evans@northwind.example', 'internal'], ['Ryan Murphy', 'ryan.murphy@northwind.example', 'internal'],
        ];
        $categories = ['software', 'network', 'hardware', 'access', 'email', 'security', 'facilities', 'other'];
        $channels = ['portal', 'email', 'phone', 'chat', 'walk_in'];
        $issues = [
            'cannot sign in or access the service', 'is running slowly for multiple users', 'returns an error when saving records',
            'shows a blank page after login', 'is unavailable for the whole team', 'has intermittent connection drops',
            'is failing a scheduled overnight job', 'reports a certificate or login prompt error', 'has high response times',
            'is blocking month-end processing', 'is not syncing data to downstream systems', 'has a broken report export',
        ];
        $subjects = ['Multiple users', 'A single team', 'Several offices', 'One user', 'The finance team', 'All staff'];
        $assignees = array_values(array_filter(array_map(fn (string $key): ?string => $this->userId($key), ['demo', 'alex', 'priya', 'tom', 'maya', 'oliver', 'sofia', 'liam', 'hannah', 'noah', 'emma', 'lucas'])));
        $total = 120;
        for ($i = 0; $i < $total; $i++) {
            $service = $this->services[$i % count($this->services)];
            $isOpenBucket = $i < 18;
            $isResolvedBucket = $i >= 18 && $i < 34;
            if ($isOpenBucket) {
                $status = ['new', 'assigned', 'in_progress', 'on_hold'][$i % 4];
                $daysAgo = $i < 8 ? 0 : 1 + ($i % 14);
                if ($i === 17) {
                    $daysAgo = 26;
                }
            } elseif ($isResolvedBucket) {
                $status = 'resolved';
                $daysAgo = 4 + ($i - 18) * 13;
            } else {
                $status = 'closed';
                $daysAgo = 40 + (($i - 34) * 5) % 500;
            }
            $createdTs = $this->nowTs - $daysAgo * 86400 - (($i * 7) % 20) * 3600 - (($i * 13) % 50) * 60;
            $createdIso = gmdate('Y-m-d\TH:i:s.000\Z', $createdTs);
            $requester = $requesters[$i % count($requesters)];
            $category = $categories[$i % count($categories)];
            $impact = ['high', 'medium', 'low'][$i % 3];
            $urgency = ['high', 'medium', 'low'][($i + 1) % 3];
            if ($i % 29 === 0) {
                $impact = 'high';
                $urgency = 'high';
            }
            $major = ($i % 41 === 0);
            $assetIds = [$service->id];
            if ($i % 3 === 0) {
                $assetIds[] = $this->servers[($i * 7) % count($this->servers)]->id;
            }
            $title = sprintf('%s: %s %s', $service->name, $subjects[$i % count($subjects)], $issues[$i % count($issues)]);
            $description = sprintf('User report for %s: %s. Observed at %s. Business impact: %s. Steps to reproduce and screenshots captured in the ticket history.', $service->name, $issues[$i % count($issues)], strtolower($requesters[$i % count($requesters)][0]), $impact);
            $channel = $channels[$i % count($channels)];
            $profileKey = $requester[2] ?? 'internal';
            $links = $this->customerLinksFor($profileKey, $requester[1], $i);
            $created = $this->app->ticketService->create($this->ctx, array_merge([
                'title' => $title,
                'description' => $description,
                'category' => $category,
                'impact' => $impact,
                'urgency' => $urgency,
                'majorIncident' => $major,
                'channel' => $channel,
                'requesterName' => $requester[0],
                'requesterEmail' => $requester[1],
                'notifyRequester' => false,
                'assetIds' => $assetIds,
            ], $links));
            $ticket = $this->app->ticketsRepo->find($this->tenantId, $created['id']);
            if ($ticket === null) {
                continue;
            }
            $ticket->status = $status;
            $ticket->createdAt = $createdIso;
            $ticket->updatedAt = $createdIso;
            $ticket->groupId = null;
            $ticket->assigneeId = null;
            $ticket->resolvedAt = null;
            $ticket->closedAt = null;
            $ticket->resolutionCode = null;
            $ticket->resolutionNotes = null;
            $profile = $this->customerProfiles[$profileKey] ?? $this->customerProfiles['internal'] ?? null;
            $ticket->sla = $this->app->sla->initial($ticket->priority, $createdIso, $profile['contract']->slaOverride() ?? null);
            if ($status !== 'new') {
                $ticket->groupId = $service->supportGroupId;
                $ticket->assigneeId = $assignees[$i % count($assignees)];
            }
            if ($status !== 'new' || $i % 2 === 0) {
                $responseOffset = (int) round($ticket->sla->responseTargetMinutes * ($i % 4 === 0 ? 1.6 : 0.55));
                $ticket->sla->firstResponseAt = Dates::addMinutes($createdIso, $responseOffset);
            }
            if (in_array($status, ['resolved', 'closed'], true)) {
                $resolutionOffset = (int) round($ticket->sla->resolutionTargetMinutes * ($i % 5 === 0 ? 1.45 : 0.7));
                $resolvedIso = Dates::addMinutes($createdIso, $resolutionOffset);
                if ($resolvedIso > $this->iso(-1)) {
                    $resolvedIso = Dates::addMinutes($this->iso(-1), -60 - ($i % 30));
                }
                $ticket->resolvedAt = $resolvedIso;
                $ticket->sla->resolvedAt = $resolvedIso;
                $ticket->resolutionCode = $i % 4 === 0 ? 'workaround' : 'fixed';
                $ticket->resolutionNotes = $i % 4 === 0
                    ? 'Workaround applied and incident monitored; permanent fix tracked under a problem or change record.'
                    : 'Fix verified with the requester and service checks passed. Incident closed after confirmation.';
                $ticket->updatedAt = $resolvedIso;
                if ($status === 'closed') {
                    $closedIso = Dates::addMinutes($resolvedIso, 240 + ($i % 48) * 30);
                    if ($closedIso > $this->iso(-1)) {
                        $closedIso = Dates::addMinutes($this->iso(-1), -30 - ($i % 20));
                    }
                    $ticket->closedAt = $closedIso;
                    $ticket->updatedAt = $closedIso;
                }
            } elseif ($status === 'on_hold') {
                $ticket->sla->pausedAt = Dates::addMinutes($createdIso, 120);
            } else {
                $ticket->updatedAt = Dates::addMinutes($createdIso, 15 + ($i % 60));
            }
            foreach ($ticket->events as $evtIndex => $event) {
                $event->at = $evtIndex === 0 ? $createdIso : ($ticket->updatedAt ?: $createdIso);
            }
            $this->app->ticketsRepo->save($ticket);
            $this->incidentsByService[$service->id][] = $ticket->id;
        }
    }

    private function seedProblems(): void
    {
        $problemCategories = ['infrastructure', 'application', 'network', 'security', 'process', 'other'];
        $defs = [
            ['Recurring VPN disconnects after firmware update', 'Repeated VPN session drops reported across remote users after the latest firewall firmware upgrade.', 'network', 'high', 'maya', 'network', 0, 'known_error', 'Reconnect using the backup VPN gateway or restart the VPN client; permanent firmware fix scheduled.'],
            ['Payroll batch job intermittent failure', 'The overnight payroll batch intermittently fails when a file lock is left behind by the reporting extract.', 'application', 'critical', 'oliver', 'applications', 0, 'investigating', ''],
            ['Intermittent authentication timeouts', 'Identity provider latency spikes every morning between 08:30 and 09:15 affecting SSO logins.', 'application', 'critical', 'lucas', 'applications', 2, 'investigating', ''],
            ['Email delivery delays to external recipients', 'Outbound email queues show delays of 15-30 minutes for external domains during peak hours.', 'infrastructure', 'high', 'alex', 'servicedesk', 3, 'known_error', 'Use the secondary mail flow or resend from the alternate gateway; capacity upgrade planned.'],
            ['Backup job failures on storage nodes', 'Three backup jobs fail nightly on the secondary storage node with a temporary mount error.', 'infrastructure', 'high', 'priya', 'infrastructure', 6, 'known_error', 'Retry the backup job from the backup console and monitor the next window.'],
            ['Customer portal slow response at month end', 'Portal response times exceed the SLO target during month-end invoicing peaks.', 'application', 'high', 'lucas', 'applications', 1, 'identified', ''],
            ['Repeated printer spooler crashes', 'Managed print servers restart the spooler service when large jobs are submitted.', 'infrastructure', 'medium', 'emma', 'workplace', 7, 'identified', ''],
            ['Intermittent DNS resolution failures in DR', 'DR workloads fail to resolve internal names after failover tests.', 'network', 'high', 'maya', 'network', 5, 'investigating', ''],
            ['Database deadlocks in finance reporting', 'Finance month-end reports hit deadlocks on a shared reporting table.', 'application', 'medium', 'oliver', 'applications', 4, 'resolved', 'Concurrent report scheduling and missing index caused lock escalation.', 'Index added and report windows staggered; verified with month-end test run.'],
            ['Security alerts from legacy endpoint agents', 'Older endpoint agents raise repeated false-positive alerts after a policy update.', 'security', 'medium', 'liam', 'security', 8, 'resolved', 'Legacy agent version incompatible with the new detection policy.', 'Agents upgraded in waves and legacy policies retired.'],
            ['Storage capacity pressure on backup target', 'Backup target volume is above 85% capacity because retention did not expire old snapshots.', 'infrastructure', 'high', 'priya', 'infrastructure', 9, 'closed', 'Retention policy misconfiguration after the storage migration.', 'Retention rule corrected, expired snapshots purged and capacity restored to 62%.'],
            ['Duplicate notifications from monitoring stack', 'Alertmanager sends duplicate alerts for the same service due to misconfigured grouping rules.', 'application', 'low', 'priya', 'infrastructure', 10, 'resolved', 'Alert grouping key missing the service label.', 'Configuration updated and duplicate alerts stopped in test and production.'],
            ['Slow file share access from Manchester office', 'Users in Manchester report slow file share browsing after a WAN routing change.', 'network', 'medium', 'maya', 'network', 11, 'closed', 'Traffic took a suboptimal WAN path after the route policy update.', 'Route preference corrected and file share latency verified below target.'],
            ['Purchase order workflow approval stuck', 'Approval requests remain pending when the approver has delegate rights only.', 'application', 'medium', 'alex', 'applications', 12, 'investigating', ''],
        ];
        foreach ($defs as $i => [$title, $description, $category, $priority, $ownerKey, $groupKey, $serviceIdx, $targetStatus, $workaround]) {
            $service = $this->services[$serviceIdx % count($this->services)];
            $incidentIds = array_slice($this->incidentsByService[$service->id] ?? [], 0, 3);
            $problem = $this->app->problemService->create($this->ctx, [
                'title' => $title, 'description' => $description,
                'category' => $problemCategories[$i % count($problemCategories)],
                'priority' => $priority, 'ownerId' => $this->userId($ownerKey),
                'supportGroupId' => $this->groupId($groupKey), 'assetIds' => [$service->id],
                'incidentIds' => $incidentIds, 'symptoms' => $description,
                'workaround' => $workaround,
                'rootCause' => '', 'resolutionNotes' => '',
            ]);
            if (in_array($targetStatus, ['investigating', 'known_error', 'resolved', 'closed'], true)) {
                $problem = $this->app->problemService->transition($this->ctx, $problem->id, ['action' => 'investigate']);
            }
            if ($targetStatus === 'known_error') {
                $problem = $this->app->problemService->transition($this->ctx, $problem->id, ['action' => 'known_error', 'workaround' => $workaround]);
            } elseif (in_array($targetStatus, ['resolved', 'closed'], true)) {
                $root = $targetStatus === 'resolved' || $targetStatus === 'closed'
                    ? ($i === 9 ? 'Legacy endpoint agent version incompatible with the new detection policy.' : ($i === 10 ? 'Retention policy misconfiguration after the storage migration.' : ($i === 11 ? 'Alert grouping key missing the service label.' : ($i === 12 ? 'Traffic took a suboptimal WAN path after the route policy update.' : 'Underlying configuration defect identified and corrected.'))))
                    : '';
                $problem = $this->app->problemService->transition($this->ctx, $problem->id, [
                    'action' => 'resolve',
                    'rootCause' => $root,
                    'resolutionNotes' => 'Permanent fix implemented, validated in the affected environment and agreed with the service owner.',
                ]);
            }
            if ($targetStatus === 'closed') {
                $problem = $this->app->problemService->transition($this->ctx, $problem->id, ['action' => 'close']);
            }
            // Backdate the problem so the timeline looks lived-in.
            $stored = $this->app->problemsRepo->find($this->tenantId, $problem->id);
            if ($stored !== null) {
                $daysAgo = 60 - $i * 4;
                $createdIso = $this->iso(-$daysAgo, -($i % 5));
                $stored->createdAt = $createdIso;
                $stored->updatedAt = $stored->closedAt ?? $stored->resolvedAt ?? $stored->knownErrorAt ?? $this->iso(-max(3, $daysAgo - 5));
                if ($stored->knownErrorAt !== null) {
                    $stored->knownErrorAt = $this->iso(-max(2, $daysAgo - 3));
                }
                if ($stored->resolvedAt !== null) {
                    $stored->resolvedAt = $this->iso(-max(1, $daysAgo - 6));
                }
                if ($stored->closedAt !== null) {
                    $stored->closedAt = $this->iso(-max(0, $daysAgo - 9));
                }
                foreach ($stored->events as $idx => $event) {
                    $event->at = $idx === 0 ? $stored->createdAt : ($stored->updatedAt ?: $stored->createdAt);
                }
                $this->app->problemsRepo->save($stored);
            }
        }
    }

    private function seedChanges(): void
    {
        $categories = ['infrastructure', 'network', 'application', 'database', 'security', 'service', 'other'];
        $titles = [
            ['Upgrade payroll database minor version', 'Apply the latest database patch bundle to the payroll database.', 'database', 'infrastructure', 'approved'],
            ['Renew TLS certificate for customer portal', 'Replace the expiring wildcard TLS certificate on the customer portal load balancers.', 'application', 'network', 'approved'],
            ['Replace failed disk in London rack A03', 'Swap a predictive-failure disk in server srv-app-prd-06.', 'infrastructure', 'infrastructure', 'approved'],
            ['Firewall firmware maintenance', 'Upgrade edge firewall firmware to the vendor-recommended release.', 'network', 'network', 'approved'],
            ['Increase email gateway memory', 'Add memory to email gateway nodes ahead of peak volume.', 'infrastructure', 'infrastructure', 'approved'],
            ['Deploy SSO configuration update', 'Update OIDC claims and session lifetimes for the identity provider.', 'application', 'application', 'approved'],
            ['Rotate backup encryption keys', 'Rotate the backup encryption key and update the key vault reference.', 'security', 'infrastructure', 'approved'],
            ['Deploy customer portal release 2026.12', 'Release the December customer portal build with accessibility fixes.', 'application', 'application', 'completed'],
            ['Database index maintenance window', 'Rebuild fragmented indexes on the finance reporting database.', 'database', 'database', 'completed'],
            ['Network switch firmware batch 1', 'Upgrade access switches in London DC1 to IOS-XE 17.9.5.', 'network', 'network', 'completed'],
            ['Storage array controller failover test', 'Controlled failover test of the primary storage controller.', 'infrastructure', 'infrastructure', 'completed'],
            ['Endpoint agent upgrade wave 2', 'Roll out the new endpoint security agent to workplace laptops.', 'security', 'security', 'completed'],
            ['Increase VPN concentrator capacity', 'Add a new VPN concentrator node and update DNS.', 'network', 'network', 'in_progress'],
            ['Apply critical security patch to CRM', 'Install the latest security patch on the CRM application servers.', 'security', 'application', 'in_progress'],
            ['Migrate archive database storage', 'Move archive database files to the new storage tier.', 'database', 'database', 'in_progress'],
            ['Update monitoring dashboards', 'Deploy refreshed service health dashboards for the NOC.', 'service', 'infrastructure', 'in_progress'],
            ['Add new application server to CRM pool', 'Provision and add a new application server to the CRM load-balancer pool.', 'infrastructure', 'infrastructure', 'submitted'],
            ['Upgrade Kubernetes nodes', 'Rolling upgrade of the production Kubernetes worker nodes.', 'infrastructure', 'infrastructure', 'submitted'],
            ['Change password policy for service accounts', 'Shorten service account credential rotation to 90 days.', 'security', 'security', 'submitted'],
            ['Enable new backup schedule for HR', 'Add an additional weekly full backup for the HR database.', 'database', 'database', 'submitted'],
            ['Replace switch in Manchester B02', 'Replace a failing top-of-rack switch in the DR data hall.', 'network', 'network', 'submitted'],
            ['Update customer portal load balancer rules', 'Add a health check and adjust timeout on portal load balancers.', 'application', 'network', 'submitted'],
            ['Pilot new knowledge base template', 'Introduce a revised KCS article template for the service desk.', 'service', 'service', 'draft'],
            ['Add second mail relay to queue', 'Add a secondary mail relay for outbound notification traffic.', 'infrastructure', 'infrastructure', 'draft'],
            ['Adjust storage retention policy', 'Revise backup snapshot retention from 30 to 45 days.', 'infrastructure', 'infrastructure', 'draft'],
            ['Update identity provider signing certificate', 'Prepare the next signing certificate rotation for SSO.', 'security', 'application', 'draft'],
            ['Upgrade finance reporting database', 'Planned major version upgrade for the finance reporting database.', 'database', 'database', 'rejected'],
            ['Replace office print server', 'Replace the end-of-support print server with a managed print appliance.', 'infrastructure', 'infrastructure', 'rejected'],
            ['Emergency firewall rule rollback', 'Rollback a firewall policy change that disrupted partner traffic.', 'network', 'network', 'cancelled'],
            ['Complete network switch firmware batch 2', 'Second batch of access switch upgrades; deferred to next window.', 'network', 'network', 'cancelled'],
        ];
        $pastIndex = 0;
        $futureIndex = 0;
        foreach ($titles as $i => [$title, $description, $category, $groupKey, $desired]) {
            $service = $this->services[($i * 2 + 3) % count($this->services)];
            $assetIds = [$service->id];
            if ($i % 4 === 0) {
                $assetIds[] = $this->servers[($i * 5) % count($this->servers)]->id;
            }
            if (in_array($desired, ['completed', 'failed'], true)) {
                $startTs = $this->nowTs - (90 - $pastIndex * 6) * 86400 + 22 * 3600;
                $pastIndex++;
                $endTs = $startTs + 3 * 3600;
            } elseif ($desired === 'in_progress') {
                $startTs = $this->nowTs - 2 * 3600;
                $endTs = $this->nowTs + 4 * 3600;
            } else {
                $offsetDays = 2 + $futureIndex * 2;
                $futureIndex++;
                $startTs = $this->nowTs + $offsetDays * 86400 + 22 * 3600;
                $endTs = $startTs + 3 * 3600;
                if ($startTs <= $this->nowTs) {
                    $startTs = $this->nowTs + 86400;
                    $endTs = $startTs + 3 * 3600;
                }
            }
            $plannedStart = gmdate('Y-m-d\TH:i:s.000\Z', $startTs);
            $plannedEnd = gmdate('Y-m-d\TH:i:s.000\Z', $endTs);
            $payload = [
                'title' => $title,
                'description' => $description,
                'reason' => 'Planned maintenance to reduce risk, address vendor support or deliver an approved service improvement.',
                'type' => in_array($desired, ['in_progress'], true) ? 'emergency' : ($i % 3 === 0 ? 'standard' : 'normal'),
                'risk' => ['low', 'medium', 'medium', 'high'][$i % 4],
                'impact' => ['low', 'medium', 'medium', 'high'][$i % 4],
                'category' => $categories[$i % count($categories)],
                'plannedStart' => $plannedStart,
                'plannedEnd' => $plannedEnd,
                'assetIds' => array_values(array_unique($assetIds)),
                'implementationPlan' => 'Take configuration backup, apply the change during the approved window, run post-change verification and update the CMDB.',
                'rollbackPlan' => 'Restore the captured configuration backup or fail over to the secondary node, then confirm service health with the monitoring dashboard.',
                'testPlan' => 'Run smoke tests with the service owner, verify monitoring alerts are green and confirm user sign-in and core transactions.',
            ];
            $change = $this->app->changeService->create($this->changeCoordinatorCtx, $payload);
            if ($desired === 'draft') {
                continue;
            }
            $change = $this->app->changeService->submit($this->changeCoordinatorCtx, $change->id);
            if ($desired === 'submitted') {
                continue;
            }
            if ($desired === 'rejected') {
                $this->app->changeService->reject($this->ctx, $change->id, ['reason' => 'Please attach the updated test plan and confirm the maintenance window with the service owner.']);
                continue;
            }
            if ($desired === 'cancelled') {
                $this->app->changeService->cancel($this->changeCoordinatorCtx, $change->id, ['reason' => 'Deferred to the next maintenance window due to operational priorities.']);
                continue;
            }
            $change = $this->app->changeService->approve($this->ctx, $change->id, ['note' => 'Approved for the planned maintenance window; rollback plan reviewed.']);
            if ($desired === 'approved') {
                continue;
            }
            $change = $this->app->changeService->start($this->changeCoordinatorCtx, $change->id);
            if ($desired === 'in_progress') {
                continue;
            }
            $this->app->changeService->complete($this->changeCoordinatorCtx, $change->id, [
                'outcome' => $desired === 'failed' ? 'failed' : 'completed',
                'implementationNotes' => $desired === 'failed' ? 'Implementation hit an unexpected dependency issue; rollback plan executed successfully.' : 'Change implemented successfully and verified with the service owner.',
            ]);
        }
    }

    /**
     * Standing release/deployment verification fixtures: a planned release
     * grouping approved changes with an incomplete go/no-go checklist, a ready
     * release with completed checks, and a rolled-back release linked to an
     * incident, PIR and improvement action.
     */
    private function seedReleases(): void
    {
        try {
            $approved = array_values(array_filter(
                $this->app->changesRepo->forTenant($this->tenantId),
                static fn ($change): bool => $change->status === 'approved'
            ));
            if (count($approved) < 3) {
                return;
            }
            usort($approved, static fn ($a, $b): int => [$a->plannedStart, $a->id] <=> [$b->plannedStart, $b->id]);
            $tomId = $this->userId('tom');
            $infraGroup = $this->groupId('infrastructure');
            $window = static function (array $changes): array {
                $starts = array_map(static fn ($c): string => $c->plannedStart, $changes);
                $ends = array_map(static fn ($c): string => $c->plannedEnd, $changes);
                return [min($starts), max($ends)];
            };

            $plannedChanges = [$approved[0], $approved[1]];
            [$start, $end] = $window($plannedChanges);
            $this->app->releaseService->create($this->ctx, [
                'name' => 'December payroll & portal service pack',
                'description' => 'Grouped approved payroll database and customer portal changes for the December deployment window.',
                'version' => '2026.12',
                'ownerId' => $tomId,
                'supportGroupId' => $infraGroup,
                'plannedStart' => $start,
                'plannedEnd' => $end,
                'changeIds' => array_map(static fn ($c): string => $c->id, $plannedChanges),
                'goNoGo' => [
                    ['label' => 'Release notes and rollback plan reviewed', 'done' => true],
                    ['label' => 'Change owners confirmed implementation readiness', 'done' => true],
                    ['label' => 'Go/no-go meeting complete', 'done' => false],
                ],
            ]);

            $readyChanges = [$approved[2]];
            [$start, $end] = $window($readyChanges);
            $ready = $this->app->releaseService->create($this->ctx, [
                'name' => 'January infrastructure readiness release',
                'description' => 'Approved infrastructure change with all go/no-go checks complete and ready to deploy.',
                'version' => '2027.01',
                'ownerId' => $tomId,
                'supportGroupId' => $infraGroup,
                'plannedStart' => $start,
                'plannedEnd' => $end,
                'changeIds' => array_map(static fn ($c): string => $c->id, $readyChanges),
                'goNoGo' => [
                    ['label' => 'Backup and rollback verified', 'done' => true],
                    ['label' => 'Service owner sign-off recorded', 'done' => true],
                ],
            ]);
            $this->app->releaseService->markReady($this->ctx, $ready->id);

            $rollbackChange = $approved[3];
            [$start, $end] = $window([$rollbackChange]);
            $rolled = $this->app->releaseService->create($this->ctx, [
                'name' => 'Emergency firewall recovery release',
                'description' => 'Rollback of a failed network deployment with linked incident, PIR and improvement action.',
                'version' => '2026.11-hotfix',
                'ownerId' => $tomId,
                'supportGroupId' => $this->groupId('network') ?? $infraGroup,
                'plannedStart' => $start,
                'plannedEnd' => $end,
                'changeIds' => [$rollbackChange->id],
                'goNoGo' => [
                    ['label' => 'Emergency change approved', 'done' => true],
                    ['label' => 'Rollback procedure confirmed', 'done' => true],
                ],
            ]);
            $this->app->releaseService->markReady($this->ctx, $rolled->id);
            $this->app->releaseService->start($this->ctx, $rolled->id);
            $incidentId = null;
            $incident = null;
            $candidates = $this->app->ticketsRepo->search(new \TinyTickets\Dto\TicketFilterDTO(tenantId: $this->tenantId, scope: 'all'), 0, 200)->items;
            foreach ($candidates as $ticket) {
                if (!in_array($ticket->status, ['resolved', 'closed'], true)) {
                    continue;
                }
                if ($this->app->pirRepo->findForTicket($this->tenantId, $ticket->id) !== null) {
                    continue;
                }
                $incident = $ticket;
                $incidentId = $ticket->id;
                break;
            }
            $rolled = $this->app->releaseService->recordOutcome($this->ctx, $rolled->id, [
                'outcome' => 'failed',
                'outcomeNotes' => 'Deployment failed validation; rollback plan executed and service restored.',
                'rollbackReason' => 'Post-deployment connectivity checks failed for remote users.',
                'verificationResult' => 'failed',
                'incidentIds' => $incidentId !== null ? [$incidentId] : [],
            ]);
            if ($incident !== null) {
                try {
                    $this->app->pirService->create($this->ctx, [
                        'ticketId' => $incident->id,
                        'releaseId' => $rolled->id,
                        'changeId' => $rollbackChange->id,
                        'title' => 'Post-incident review - ' . $rolled->name,
                        'status' => 'draft',
                        'summary' => 'Release rollback caused a short connectivity outage; review go/no-go checks and rollback timing.',
                        'rootCause' => 'Validation step did not cover remote-user connectivity after firewall rollback.',
                        'lessonsLearned' => 'Add a remote-access connectivity check to the release go/no-go checklist.',
                        'facilitatorId' => $this->userId('tom'),
                    ]);
                } catch (\Throwable) {
                }
            }
            try {
                $this->app->improvementActionService->create($this->ctx, [
                    'title' => 'Add remote-access connectivity check to release go/no-go',
                    'description' => 'Verify remote-access connectivity after network release deployments and rollback rehearsals.',
                    'sourceType' => 'release_failure',
                    'sourceId' => $rolled->id,
                    'sourceLabel' => $rolled->reference,
                    'priority' => 'high',
                    'status' => 'open',
                    'ownerId' => $tomId,
                    'dueDate' => $this->date(14),
                    'benefit' => 'Reduce rollback risk for network and firewall releases.',
                ]);
            } catch (\Throwable) {
            }
        } catch (\Throwable $e) {
            error_log('[tiny-tickets] release verification fixtures skipped: ' . $e->getMessage());
        }
    }

    private function seedServiceRequests(): void
    {
        $approverCtx = $this->roleContext('alex');
        $catalogIds = ['access-request', 'new-laptop', 'software-install', 'new-starter', 'standard-change', 'other'];
        $categories = ['access', 'hardware', 'software', 'service', 'change', 'information', 'other'];
        $requesters = [
            ['Emma Clarke', 'emma.clarke@northwind.example', 'internal'], ['James Wilson', 'james.wilson@contoso.example', 'contoso'],
            ['Chloe Martin', 'chloe.martin@fabrikam.example', 'fabrikam'], ['Daniel Okafor', 'daniel.okafor@contoso.example', 'contoso'],
            ['Aisha Khan', 'aisha.khan@fabrikam.example', 'fabrikam'], ['Ben Taylor', 'ben.taylor@northwind.example', 'internal'],
        ];
        $defs = [
            ['New starter onboarding for finance team', 'Please provision accounts, a laptop and access to the finance systems for a new starter joining Monday.'],
            ['Access request for CRM reporting', 'Request read-only access to the CRM reporting workspace for the sales operations analyst.'],
            ['Software installation: Tableau Desktop', 'Install Tableau Desktop on the analyst workstation for the quarterly reporting pack.'],
            ['New laptop for design team', 'Standard 14-inch laptop with design dock and external monitor for a new designer.'],
            ['Shared mailbox for customer success', 'Create a shared mailbox and distribution list for the customer success team.'],
            ['Access to production monitoring dashboards', 'Read-only dashboard access for an on-call engineer joining the rota.'],
            ['New mobile phone for account manager', 'Upgrade the account manager mobile handset and transfer the number.'],
            ['Software licence for Adobe Acrobat', 'Purchase and assign one Acrobat Pro licence for the legal team.'],
            ['VPN access for contractor', 'Time-limited VPN account and MFA token for a three-month contractor engagement.'],
            ['New starter onboarding for engineering', 'Set up accounts, Git access and a development laptop for a new engineer.'],
            ['Additional storage for project share', 'Increase the project file share quota by 250 GB for the migration programme.'],
            ['Access request for finance reporting', 'Grant finance analyst access to the month-end reporting folder.'],
            ['Standard change: install approved browser extension', 'Deploy the approved accessibility browser extension to the workplace laptop group.'],
            ['Replacement keyboard and dock', 'Replace a faulty USB-C dock and keyboard at the London office hot desk.'],
            ['Create service account for integration', 'Create an API-only service account for the new data integration hub.'],
            ['Software installation: GitHub Copilot', 'Enable GitHub Copilot for the application development team.'],
            ['Meeting room AV configuration', 'Configure the new meeting room AV system and calendar panel.'],
            ['Access to knowledge base editor role', 'Grant knowledge contributor access to two service desk analysts.'],
            ['Archive mailbox for leaver', 'Convert the leaver mailbox to a shared archive mailbox with manager access.'],
            ['Database access for new developer', 'Read-only database access for a developer joining the data platform team.'],
            ['New monitor for finance workstation', 'Provide a second 27-inch monitor for the finance analyst.'],
            ['Security exception for approved tool', 'Record an approved security exception for the legacy reporting exporter.'],
            ['Onboarding for Manchester office starter', 'Provision desk phone, laptop and building access for the Manchester starter.'],
            ['Password reset for shared team device', 'Reset the local password on the shared kiosk device in reception.'],
        ];
        $statusPlan = array_merge(array_fill(0, 5, 'new'), array_fill(0, 4, 'approved'), array_fill(0, 4, 'in_progress'), array_fill(0, 8, 'fulfilled'), array_fill(0, 2, 'rejected'), array_fill(0, 1, 'cancelled'));
        foreach ($defs as $i => [$title, $description]) {
            $requester = $requesters[$i % count($requesters)];
            $catalog = $catalogIds[$i % count($catalogIds)];
            $profileKey = $requester[2] ?? 'internal';
            $links = $this->customerLinksFor($profileKey, $requester[1], $i);
            $request = $this->app->serviceRequestService->create($this->ctx, array_merge([
                'title' => $title, 'description' => $description,
                'catalogItem' => $catalog, 'category' => $categories[$i % count($categories)],
                'priority' => ['low', 'medium', 'medium', 'high'][$i % 4],
                'supportGroupId' => $this->groupId($i % 2 === 0 ? 'servicedesk' : 'workplace'),
                'assetIds' => $i % 3 === 0 ? [$this->services[$i % count($this->services)]->id] : [],
                'requesterName' => $requester[0], 'requesterEmail' => $requester[1],
            ], $links));
            $desired = $statusPlan[$i % count($statusPlan)];
            try {
                if ($desired === 'approved') {
                    $this->app->serviceRequestService->action($approverCtx, $request->id, ['action' => 'approve', 'note' => 'Approved; fulfilment team to proceed.']);
                } elseif ($desired === 'rejected') {
                    $this->app->serviceRequestService->action($approverCtx, $request->id, ['action' => 'reject', 'reason' => 'This request is not covered by the current service catalogue; please contact the service desk for options.']);
                } elseif ($desired === 'cancelled') {
                    $this->app->serviceRequestService->action($this->ctx, $request->id, ['action' => 'cancel', 'reason' => 'Raised in error; duplicate of an existing request.']);
                } elseif (in_array($desired, ['in_progress', 'fulfilled'], true)) {
                    $this->app->serviceRequestService->action($approverCtx, $request->id, ['action' => 'approve', 'note' => 'Approved for fulfilment.']);
                    $this->app->serviceRequestService->action($this->ctx, $request->id, ['action' => 'start', 'assigneeId' => $this->userId($i % 2 === 0 ? 'sofia' : 'emma')]);
                    if ($desired === 'fulfilled') {
                        $this->app->serviceRequestService->action($this->ctx, $request->id, ['action' => 'fulfill', 'note' => 'Completed and confirmed with the requester.']);
                    }
                }
            } catch (\Throwable) {
                // Keep the seeded request even if an action edge case occurs.
            }
            $stored = $this->app->serviceRequestsRepo->find($this->tenantId, $request->id);
            if ($stored !== null) {
                $createdIso = $this->iso(-(5 + $i * 11), -($i % 6));
                $stored->createdAt = $createdIso;
                $stored->updatedAt = $this->iso(-(2 + $i * 8), 2);
                if ($stored->fulfilledAt !== null) {
                    $stored->fulfilledAt = $this->iso(-(1 + $i * 7), 3);
                }
                if ($stored->cancelledAt !== null) {
                    $stored->cancelledAt = $this->iso(-(1 + $i * 7), 3);
                }
                $this->app->serviceRequestsRepo->save($stored);
            }
        }
    }

    private function seedKnowledge(): void
    {
        $defs = [
            ['Payroll service month-end runbook', 'Operational runbook for the monthly payroll processing window.', 'howto', 0, 'published', 'internal'],
            ['Recovering the customer portal after a failed deployment', 'Troubleshooting steps for portal 502 errors after a release.', 'troubleshooting', 1, 'published', 'internal'],
            ['VPN reconnect fails after firmware update', 'Known error workaround for recurring VPN disconnects.', 'known-error', 4, 'published', 'end_user'],
            ['Identity provider sign-in latency troubleshooting', 'Diagnose SSO latency and token validation timeouts.', 'troubleshooting', 2, 'published', 'internal'],
            ['Backup job failure triage', 'How to check and retry failed backup jobs in the console.', 'howto', 6, 'published', 'internal'],
            ['Email delivery delay checklist', 'Check mail queue backlog, DNS and connector health.', 'troubleshooting', 3, 'published', 'internal'],
            ['New starter account provisioning guide', 'Checklist for creating accounts, groups and devices for joiners.', 'howto', 8, 'published', 'internal'],
            ['Service desk priority and SLA guide', 'How impact and urgency derive priority and SLA targets.', 'policy', 8, 'published', 'internal'],
            ['Database deadlock investigation', 'Capture blocking sessions and identify long-running reporting queries.', 'troubleshooting', 5, 'published', 'internal'],
            ['Security alert false-positive review process', 'How to assess and document endpoint security alert exceptions.', 'policy', 14, 'published', 'internal'],
            ['E-commerce checkout rollback procedure', 'Steps to roll back a failed storefront deployment safely.', 'howto', 5, 'published', 'internal'],
            ['Monitoring duplicate alert cleanup', 'Fix duplicate alert groups in the monitoring stack.', 'troubleshooting', 11, 'published', 'internal'],
            ['DNS troubleshooting in the DR data hall', 'Validate resolver configuration after a failover test.', 'troubleshooting', 4, 'in_review', 'internal'],
            ['File share access performance checklist', 'Check WAN path, client latency and DFS referrals.', 'howto', 13, 'in_review', 'internal'],
            ['Knowledge article style guide (KCS)', 'How to write searchable, reusable KCS articles.', 'policy', 8, 'draft', 'internal'],
            ['CI onboarding checklist for asset managers', 'Register new CIs with owner, support group, dates and custom fields.', 'howto', 6, 'draft', 'internal'],
            ['Old print server retirement note', 'Historical note for the retired print service.', 'faq', 13, 'archived', 'internal'],
            ['Legacy VPN client setup', 'Superseded instructions for the old VPN client.', 'howto', 10, 'archived', 'internal'],
            ['Self-service password reset and MFA setup', 'Reset your password and register a new MFA method from your account settings.', 'faq', 2, 'published', 'end_user'],
            ['How to request new starter equipment', 'Managers guide to choosing and requesting a laptop, dock and accessories in Work Plaza.', 'howto', 8, 'published', 'end_user'],
        ];
        // Deliberately leave some services without published coverage (e.g. E-commerce, CI/CD Platform) so coverage reporting shows gaps.
        foreach ($defs as $i => [$title, $summary, $category, $serviceIdx, $status, $audience]) {
            $service = $this->services[$serviceIdx % count($this->services)];
            $body = $audience === 'end_user'
                ? "Purpose\n" . $summary . "\n\nWhat to do\n1. Follow the steps described in this article from your device or Work Plaza account.\n2. Note any error message or reference shown on screen.\n3. If the problem continues, raise an incident or contact the service desk and include the steps you already tried.\n\nNeed help?\nThe service desk can review your request, confirm your identity and escalate to the owning team when needed."
                : "Purpose\n" . $summary . "\n\nSteps\n1. Confirm the affected service and current impact in the monitoring dashboard.\n2. Follow the documented checks and capture the result in the ticket timeline.\n3. If the issue persists, escalate to the owning support group and link related incidents or problems.\n4. Update this article after resolution so the next engineer can reuse the fix.\n\nValidation\nConfirm the service is healthy, the requester agrees, and monitoring shows no active alerts.";
            $article = $this->app->knowledgeService->create($this->ctx, [
                'title' => $title, 'summary' => $summary, 'body' => $body,
                'category' => $category, 'audience' => $audience, 'assetIds' => [$service->id],
                'tags' => ['demo', 'kcs', strtolower($category)],
            ]);
            if ($status === 'in_review') {
                $article = $this->app->knowledgeService->action($this->ctx, $article->id, ['action' => 'submit_review']);
            } elseif ($status === 'published' || $status === 'archived') {
                $article = $this->app->knowledgeService->action($this->ctx, $article->id, ['action' => 'publish']);
                if ($status === 'archived') {
                    $article = $this->app->knowledgeService->action($this->ctx, $article->id, ['action' => 'archive']);
                }
            }
            $stored = $this->app->knowledgeRepo->find($this->tenantId, $article->id);
            if ($stored !== null) {
                $stored->createdAt = $this->iso(-(90 - $i * 4), -2);
                $stored->updatedAt = $this->iso(-(30 - ($i % 10) * 2), 1);
                $owner = $this->users['hannah'] ?? $this->users['alex'] ?? null;
                if ($owner !== null) {
                    $stored->ownerId = $owner->id;
                }
                $stored->reviewIntervalDays = 90;
                if ($stored->publishedAt !== null) {
                    $stored->publishedAt = $this->iso(-(40 - ($i % 8) * 3), -1);
                    $stored->lastReviewedAt = $stored->publishedAt;
                    $stored->reviewDueAt = $i % 7 === 0 ? $this->iso(-6) : ($i % 7 === 1 ? $this->iso(5) : $this->iso(60));
                }
                if ($stored->archivedAt !== null) {
                    $stored->archivedAt = $this->iso(-10, 2);
                }
                $this->app->knowledgeRepo->save($stored);
                if ($stored->status === 'published' && $i < 4) {
                    foreach ([
                        [$this->users['hannah'] ?? null, true, 'Clear steps, used during the last shift.'],
                        [$this->users['priya'] ?? null, $i % 2 === 0, $i % 2 === 0 ? 'Validated during a recent incident.' : 'Could use a newer screenshot.'],
                    ] as $voteIndex => [$voter, $helpful, $comment]) {
                        if ($voter === null) { continue; }
                        $this->app->knowledgeFeedbackRepo->save(new KnowledgeFeedbackDTO(
                            Ids::new('kbf'),
                            $this->tenantId,
                            $stored->id,
                            'staff',
                            $helpful,
                            $comment,
                            $voter->id,
                            $voter->name,
                            $voter->primaryRole(),
                            null,
                            $this->iso(-4 + $voteIndex, 1),
                        ));
                    }
                }
            }
        }
    }

    private function seedContinualImprovement(): void
    {
        $tickets = $this->app->ticketsRepo->forTenant($this->tenantId);
        $closed = array_values(array_filter($tickets, static fn ($t): bool => in_array($t->status, ['resolved', 'closed'], true)));
        usort($closed, static fn ($a, $b): int => strcmp((string) ($b->resolvedAt ?? $b->closedAt ?? $b->updatedAt), (string) ($a->resolvedAt ?? $a->closedAt ?? $a->updatedAt)));
        if ($closed === []) {
            return;
        }

        // --- Post-closure CSAT: submitted responses across services plus pending invitations ---
        $used = [];
        $reservedPending = array_slice($closed, 0, 4);
        foreach ($reservedPending as $ticket) {
            $base = $ticket->resolvedAt ?? $ticket->closedAt ?? $ticket->updatedAt;
            $created = $base !== '' ? $base : $this->iso(-5);
            $this->app->feedbackRepo->save(new FeedbackDTO(
                id: Ids::new('fbk'),
                tenantId: $this->tenantId,
                ticketId: $ticket->id,
                ticketNumber: $ticket->number,
                ticketTitle: $ticket->title,
                status: 'pending',
                score: null,
                resolved: null,
                comment: null,
                consentContact: false,
                expiresAt: Dates::addMinutes($created, 30 * 24 * 60),
                submittedAt: null,
                createdAt: $created,
                updatedAt: $created,
            ));
            $used[$ticket->id] = true;
        }
        $byService = [];
        foreach ($closed as $ticket) {
            $serviceId = $ticket->assetIds[0] ?? 'unknown';
            $byService[$serviceId][] = $ticket;
        }
        $scores = [5, 5, 4, 5, 4, 3, 5, 4, 5, 2, 5, 4, 5, 4, 5, 5, 3, 4, 5, 4, 5, 5, 4, 3, 5, 4, 5, 5, 2, 4];
        $positiveComments = [
            'Quick response and a clear explanation of the fix - back to work in no time.',
            'The engineer kept me updated throughout and confirmed everything was working before closing.',
            'Sorted on the first call. The workaround was easy to follow.',
            'Good communication and the service was restored much faster than expected.',
            'Helpful team, clear resolution notes and proactive follow-up.',
            'Very smooth experience; the root cause was explained clearly.',
        ];
        $mixedComments = [
            'Resolved eventually, but it took longer than expected to get an initial update.',
            'The fix worked, though I had to chase for a progress update.',
            'Service was restored after a couple of attempts; clearer status updates would help.',
        ];
        $negativeComments = [
            'Took too long to resolve and updates were sparse; please improve the escalation.',
            'Repeated the same issue after the first fix; needs a permanent root-cause fix.',
        ];
        $index = 0;
        foreach ($byService as $serviceTickets) {
            foreach (array_slice($serviceTickets, 0, 2) as $ticket) {
                if (isset($used[$ticket->id])) {
                    continue;
                }
                $score = $scores[$index % count($scores)];
                $base = $ticket->resolvedAt ?? $ticket->closedAt ?? $ticket->updatedAt;
                $created = $base !== '' ? $base : $this->iso(-20);
                $submitted = Dates::addMinutes($created, 35 + ($index * 17) % 420);
                if (strcmp($submitted, $this->iso(-1)) > 0) {
                    $submitted = $this->iso(-1);
                }
                $expires = Dates::addMinutes($created, 30 * 24 * 60);
                $comment = $score >= 4
                    ? $positiveComments[$index % count($positiveComments)]
                    : ($score === 3 ? $mixedComments[$index % count($mixedComments)] : $negativeComments[$index % count($negativeComments)]);
                $this->app->feedbackRepo->save(new FeedbackDTO(
                    id: Ids::new('fbk'),
                    tenantId: $this->tenantId,
                    ticketId: $ticket->id,
                    ticketNumber: $ticket->number,
                    ticketTitle: $ticket->title,
                    status: 'submitted',
                    score: $score,
                    resolved: $score >= 4,
                    comment: $comment,
                    consentContact: $index % 6 === 0,
                    expiresAt: $expires,
                    submittedAt: $submitted,
                    createdAt: $created,
                    updatedAt: $submitted,
                ));
                $used[$ticket->id] = true;
                $index++;
            }
        }
        // --- Post-incident reviews (PIRs): major incidents first, then recent resolved/closed ---
        $candidates = $closed;
        usort($candidates, static function ($a, $b): int {
            $majorCmp = ((int) $b->majorIncident) <=> ((int) $a->majorIncident);
            if ($majorCmp !== 0) {
                return $majorCmp;
            }
            return strcmp((string) ($b->resolvedAt ?? $b->closedAt ?? $b->updatedAt), (string) ($a->resolvedAt ?? $a->closedAt ?? $a->updatedAt));
        });
        $pirDefs = [
            ['published', 'alex', 28, 'Major incident review: service outage and recovery', 'Major incident command, stakeholder updates and recovery went well; a faster automated failover would shorten future outages.', 'Declared major incident, assigned commander and comms lead, posted stakeholder updates every 30 minutes and restored service after rollback.', 'Primary node failed after an unverified configuration change; health checks did not detect the dependency outage before release.', 'Clear commander role and timely updates; rollback plan worked as tested.', 'Monitoring gap delayed initial detection and the first stakeholder summary was slightly late.', 'Add dependency health checks to the change checklist and automate the first stakeholder notification.'],
            ['published', 'oliver', 46, 'Database deadlock and month-end reporting review', 'Reporting jobs overlapped and caused lock escalation during month-end processing.', 'Staggered reporting windows and added a missing index; verified with the month-end test run.', 'Concurrent report scheduling plus a missing index on the reporting table.', 'Good collaboration between applications and database teams.', 'No pre-production load test for month-end report concurrency.', 'Include report concurrency in release test plans and review new indexes quarterly.'],
            ['in_review', 'maya', 12, 'VPN firmware regression review', 'Firmware upgrade introduced recurring VPN session drops for remote users.', 'Rolled back the firmware on one concentrator, kept the backup gateway available and scheduled a vendor fix.', 'Vendor firmware regression after the latest edge firewall update.', 'Fast workaround and clear user communications.', 'Upgrade was not piloted on a small user group first.', 'Require a pilot group for edge firmware and document the backup gateway workaround.'],
            ['closed', 'liam', 60, 'Security alert false-positive review', 'Legacy endpoint agents raised repeated false positives after a policy update.', 'Agents were upgraded in waves and legacy policies retired; alert volume returned to normal.', 'Legacy agent version incompatible with the new detection policy.', 'Security and workplace teams coordinated the rollout well.', 'Inventory of legacy agents was incomplete before the policy change.', 'Keep agent version inventory current and review policy compatibility before rollout.'],
            ['draft', 'priya', 3, 'Backup target capacity incident review', 'Backup target reached 85% capacity after retention did not expire old snapshots.', 'Corrected retention policy, purged expired snapshots and restored capacity to 62%.', 'Retention policy misconfiguration after the storage migration.', 'Quick detection from capacity monitoring.', 'Change did not include a post-migration validation of retention expiry.', 'Add retention expiry validation to the storage migration checklist.'],
        ];
        $pirIds = [];
        foreach ($pirDefs as $i => [$status, $facilitator, $daysAgo, $title, $summary, $timeline, $rootCause, $well, $poorly, $lessons]) {
            $ticket = array_shift($candidates);
            if ($ticket === null) {
                break;
            }
            try {
                $pir = $this->app->pirService->create($this->ctx, [
                    'ticketId' => $ticket->id,
                    'title' => $title,
                    'status' => $status,
                    'summary' => $summary,
                    'timelineNotes' => $timeline,
                    'rootCause' => $rootCause,
                    'whatWentWell' => $well,
                    'whatWentPoorly' => $poorly,
                    'lessonsLearned' => $lessons,
                    'facilitatorId' => $this->userId($facilitator),
                ]);
            } catch (\Throwable) {
                continue;
            }
            $stored = $this->app->pirRepo->find($this->tenantId, $pir->id);
            if ($stored !== null) {
                $stored->createdAt = $this->iso(-$daysAgo, -2);
                $stored->updatedAt = $this->iso(-max(0, $daysAgo - 2), 1);
                if ($stored->status === 'published' || $stored->status === 'closed') {
                    $stored->publishedAt = $this->iso(-max(1, $daysAgo - 4), 3);
                }
                $this->app->pirRepo->save($stored);
            }
            $pirIds[] = $pir->id;
        }

        // --- Improvement register actions from PIRs, problems, feedback, failed changes and audits ---
        $problems = $this->app->problemsRepo->forTenant($this->tenantId);
        $problemId = $problems[0]->id ?? null;
        $pirId = $pirIds[0] ?? null;
        $actionDefs = [
            ['Automate VPN gateway failover health check', 'Add an active probe and automatic failover for remote-access concentrators.', 'pir', $pirId, 'PIR: VPN firmware regression', 'high', 'in_progress', 'maya', $this->date(12), 'Reduce remote-access outage duration from minutes to seconds.', 'Probe design agreed; implementation scheduled in the next network maintenance window.'],
            ['Add payroll batch file-lock alert', 'Alert the payroll support group when the overnight batch leaves a stale lock file.', 'problem', $problemId, 'Problem: Payroll batch job intermittent failure', 'high', 'open', 'oliver', $this->date(-8), 'Prevent repeat month-end payroll delays by detecting stuck batches early.', 'Awaiting reporting team confirmation of the lock-file path.'],
            ['Refresh KCS article for VPN reconnect workaround', 'Update the published VPN workaround with the backup gateway steps and current client version.', 'feedback', $ticketNumber = ($closed[0]->number ?? null), 'Customer feedback: VPN reconnect', 'medium', 'done', 'hannah', $this->date(-20), 'Give the service desk a current self-service workaround that reduces repeat contacts.', 'Article updated and published; linked to the VPN problem record.'],
            ['Follow up low CSAT response on portal performance', 'Contact the requester of the low satisfaction response and review the portal slow-response incident.', 'feedback', $ticketNumber, 'Low CSAT response: customer portal', 'high', 'open', 'alex', $this->date(-2), 'Recover customer confidence and identify service improvement actions.', 'Follow-up call scheduled with the account manager.'],
            ['Complete CMDB refresh evidence for core services', 'Update verification dates and compliance evidence for the critical production services.', 'audit', null, 'CMDB audit: refresh and compliance evidence', 'medium', 'in_progress', 'noah', $this->date(25), 'Keep service-owner reporting and compliance evidence current.', 'Refreshing service verification records with the owners.'],
            ['Retire legacy endpoint agent policy', 'Remove obsolete detection policies and keep the agent version inventory current.', 'problem', $problems[1]->id ?? $problemId, 'Problem: Legacy endpoint agent alerts', 'medium', 'done', 'liam', $this->date(-30), 'Eliminate false-positive security alerts and simplify policy management.', 'Legacy policies retired after the upgrade wave.'],
            ['Add rollback rehearsal to standard change template', 'Require a documented rollback rehearsal or dry run for standard change templates affecting network or database services.', 'change_failure', null, 'Change review: network and database templates', 'medium', 'open', 'tom', $this->date(18), 'Reduce failed-change risk and improve rollback confidence.', 'Drafting template guidance with the change advisory process owner.'],
            ['Share major-incident lessons with the service desk', 'Run a short knowledge-sharing session and link the published PIR lessons to the relevant KCS articles.', 'pir', $pirIds[1] ?? $pirId, 'PIR: Major incident command review', 'low', 'open', 'hannah', $this->date(7), 'Embed lessons learned into day-to-day service desk practice.', 'Session planned for the next service desk team meeting.'],
        ];
        foreach ($actionDefs as $i => [$title, $description, $sourceType, $sourceId, $sourceLabel, $priority, $status, $ownerKey, $dueDate, $benefit, $notes]) {
            try {
                $action = $this->app->improvementActionService->create($this->ctx, [
                    'title' => $title,
                    'description' => $description,
                    'sourceType' => $sourceType,
                    'sourceId' => is_string($sourceId) ? $sourceId : '',
                    'sourceLabel' => $sourceLabel,
                    'priority' => $priority,
                    'status' => $status,
                    'ownerId' => $this->userId($ownerKey),
                    'dueDate' => $dueDate,
                    'benefit' => $benefit,
                    'progressNotes' => $notes,
                ]);
            } catch (\Throwable) {
                continue;
            }
            $stored = $this->app->improvementActionsRepo->find($this->tenantId, $action->id);
            if ($stored !== null) {
                $stored->createdAt = $this->iso(-(45 - $i * 4), 1);
                $stored->updatedAt = $this->iso(-max(0, 20 - $i * 3), 2);
                $this->app->improvementActionsRepo->save($stored);
            }
        }
    }

    private function seedAttachments(): void
    {
        $firstIncidentId = null;
        foreach ($this->incidentsByService as $ids) {
            if (($ids[0] ?? null) !== null) {
                $firstIncidentId = $ids[0];
                break;
            }
        }
        $uploads = [];
        if ($firstIncidentId !== null) {
            $uploads[] = ['ticket', $firstIncidentId, 'incident-triage-notes.txt', "Triage notes\nObservation: service unavailable for multiple users.\nWorkaround: restart the worker pool and monitor queue depth.\nNext update: service owner to confirm after the next health check.\n"];
        }
        if (($this->services[0] ?? null) !== null) {
            $uploads[] = ['asset', $this->services[0]->id, 'service-review-notes.txt', "Service review checklist\n- Availability target confirmed with the service owner.\n- Disaster recovery test signed off last quarter.\n- Knowledge coverage reviewed; create an article if a gap is found.\n"];
        }
        foreach ($uploads as [$entityType, $entityId, $filename, $contents]) {
            $tmp = tempnam(sys_get_temp_dir(), 'tt-demo-att-');
            if ($tmp === false) {
                continue;
            }
            file_put_contents($tmp, $contents);
            try {
                $this->app->attachmentService->upload($this->ctx, $entityType, $entityId, [
                    'name' => $filename, 'type' => 'text/plain', 'tmp_name' => $tmp,
                    'error' => UPLOAD_ERR_OK, 'size' => strlen($contents),
                ], 'Seeded demo attachment for attachment workflow demonstration.');
            } catch (\Throwable) {
                // Attachments are optional for demo content; keep seeding if an edge case fails.
            } finally {
                @unlink($tmp);
            }
        }
    }
}
