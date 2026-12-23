<?php

declare(strict_types=1);

namespace TinyTickets\Modules;

use TinyTickets\Contracts\AppModuleInterface;
use TinyTickets\App;
use TinyTickets\Contracts\DataAdminContributorInterface;
use TinyTickets\Controllers\CustomerController;
use TinyTickets\Core\Request;
use TinyTickets\Core\Router;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Services\CustomerPolicies;
use TinyTickets\Contracts\AuthorizationPolicyContributorInterface;

/** Customer organisations, contacts, sites and contracts/entitlements. */
final class CustomerModule implements ModuleInterface, DataAdminContributorInterface, AuthorizationPolicyContributorInterface, AppModuleInterface
{
    use AppModuleContractTrait;

    public function id(): string
    {
        return 'customers';
    }

    public function registerRoutes(Router $router, App $app): void
    {
        $controller = new CustomerController($app->customerService, $app->auth);
        $router->get('/api/customers/organisations', fn (Request $r, array $p = []) => $controller->organisations($r));
        $router->post('/api/customers/organisations', fn (Request $r, array $p = []) => $controller->createOrganisation($r));
        $router->patch('/api/customers/organisations/{id}', fn (Request $r, array $p) => $controller->updateOrganisation($r, $p));
        $router->get('/api/customers/contacts', fn (Request $r, array $p = []) => $controller->contacts($r));
        $router->post('/api/customers/contacts', fn (Request $r, array $p = []) => $controller->createContact($r));
        $router->patch('/api/customers/contacts/{id}', fn (Request $r, array $p) => $controller->updateContact($r, $p));
        $router->get('/api/customers/sites', fn (Request $r, array $p = []) => $controller->sites($r));
        $router->post('/api/customers/sites', fn (Request $r, array $p = []) => $controller->createSite($r));
        $router->patch('/api/customers/sites/{id}', fn (Request $r, array $p) => $controller->updateSite($r, $p));
        $router->get('/api/customers/contracts', fn (Request $r, array $p = []) => $controller->contracts($r));
        $router->post('/api/customers/contracts', fn (Request $r, array $p = []) => $controller->createContract($r));
        $router->patch('/api/customers/contracts/{id}', fn (Request $r, array $p) => $controller->updateContract($r, $p));
    }

    public function contributeMeta(AuthContextDTO $ctx, array $meta, App $app): array
    {
        $tenantId = $ctx->tenant->id;
        $options = static function (string $type, array $rows, callable $object, callable $label) use ($app, $ctx): array {
            $out = [];
            foreach ($rows as $row) {
                $payload = $object($row);
                if ($app->authorization->isVisible($ctx, $type, $payload, 'reference')) {
                    $out[] = $label($row) + [
                        'access' => $app->authorization->accessMap($ctx, $type, $payload, CustomerPolicies::ACCESS_OPERATIONS),
                    ];
                }
            }
            return $out;
        };
        $meta['customerOrganisations'] = $options(
            'customer_organisation',
            $app->customerService->organisations($tenantId, true),
            static fn ($o): array => CustomerPolicies::organisationObject($o),
            static fn ($o): array => ['id' => $o->id, 'label' => $o->name . ($o->code !== '' ? ' (' . $o->code . ')' : '')]
        );
        $meta['customerContacts'] = $options(
            'customer_contact',
            $app->customerService->contacts($tenantId, true),
            static fn ($c): array => CustomerPolicies::contactObject($c),
            static fn ($c): array => ['id' => $c->id, 'label' => $c->name . ' - ' . $c->email]
        );
        $meta['customerSites'] = $options(
            'customer_site',
            $app->customerService->sites($tenantId, true),
            static fn ($s): array => CustomerPolicies::siteObject($s),
            static fn ($s): array => ['id' => $s->id, 'label' => $s->name . (($s->location ?? '') !== '' ? ' - ' . $s->location : '')]
        );
        $meta['contracts'] = $options(
            'contract',
            $app->customerService->contracts($tenantId, false),
            static fn ($c): array => CustomerPolicies::contractObject($c),
            static fn ($c): array => ['id' => $c->id, 'label' => $c->reference . ' - ' . $c->name . ' (' . $c->status . ')']
        );
        return $meta;
    }

    public function contributeDataAdmin(App $app): array
    {
        return [
            'resources' => [[
                'id' => 'customers',
                'label' => 'Customers & contracts',
                'description' => 'Customer organisations, contacts, sites and contracts/entitlements.',
                'group' => 'Tiny Tickets',
                'area' => 'customers',
                'areaPrefixes' => [
                    '/api/customers/organisations' => 'customers.organisations',
                    '/api/customers/contacts' => 'customers.contacts',
                    '/api/customers/sites' => 'customers.sites',
                    '/api/customers/contracts' => 'customers.contracts',
                ],
                'actions' => [
                    'list' => ['method' => 'GET', 'path' => '/api/customers/{section}'],
                    'create' => ['method' => 'POST', 'path' => '/api/customers/{section}'],
                    'update' => ['method' => 'PATCH', 'path' => '/api/customers/{section}/{id}'],
                ],
                'route' => '/customers',
                'approval' => true,
            ]],
        ];
    }

    public function authorizationPolicy(): array
    {
        return \TinyTickets\Services\CustomerPolicies::customerPolicy();
    }
}
