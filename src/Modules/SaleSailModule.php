<?php

declare(strict_types=1);

namespace TinyTickets\Modules;

use TinyTickets\Contracts\AppModuleInterface;
use TinyTickets\App;
use TinyTickets\Controllers\SaleSailController;
use TinyTickets\Core\Request;
use TinyTickets\Core\Router;
use TinyTickets\Contracts\AuthorizationPolicyContributorInterface;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\SaleSailActivityDTO;
use TinyTickets\Dto\SaleSailCompanyDTO;
use TinyTickets\Dto\SaleSailContactDTO;
use TinyTickets\Dto\SaleSailLeadDTO;
use TinyTickets\Dto\SaleSailOpportunityDTO;
use TinyTickets\Services\SaleSailPolicies;

/** Sale Sail CRM app: leads, isolated companies/contacts, opportunities, activities, reports and inbound mail. */
final class SaleSailModule implements ModuleInterface, AuthorizationPolicyContributorInterface, AppModuleInterface
{
    use AppModuleContractTrait;

    public function id(): string
    {
        return 'sale_sail';
    }

    public function registerRoutes(Router $router, App $app): void
    {
        $controller = new SaleSailController($app->saleSailService, $app->saleSailMailService, $app->auth);
        $router->get('/api/sale-sail/overview', fn (Request $r, array $p = []) => $controller->overview($r));
        $router->get('/api/sale-sail/checklist', fn (Request $r, array $p = []) => $controller->checklist($r));

        $router->get('/api/sale-sail/campaigns', fn (Request $r, array $p = []) => $controller->campaigns($r));
        $router->post('/api/sale-sail/campaigns', fn (Request $r, array $p = []) => $controller->createCampaign($r));
        $router->patch('/api/sale-sail/campaigns/{id}', fn (Request $r, array $p) => $controller->updateCampaign($r, $p));
        $router->delete('/api/sale-sail/campaigns/{id}', fn (Request $r, array $p) => $controller->deleteCampaign($r, $p));

        $router->get('/api/sale-sail/leads', fn (Request $r, array $p = []) => $controller->leads($r));
        $router->post('/api/sale-sail/leads', fn (Request $r, array $p = []) => $controller->createLead($r));
        $router->get('/api/sale-sail/leads/{id}', fn (Request $r, array $p) => $controller->showLead($r, $p));
        $router->patch('/api/sale-sail/leads/{id}', fn (Request $r, array $p) => $controller->updateLead($r, $p));
        $router->delete('/api/sale-sail/leads/{id}', fn (Request $r, array $p) => $controller->deleteLead($r, $p));
        $router->post('/api/sale-sail/leads/{id}/checklist/{itemId}', fn (Request $r, array $p) => $controller->leadChecklist($r, $p));
        $router->post('/api/sale-sail/leads/{id}/transfer', fn (Request $r, array $p) => $controller->transferLead($r, $p));
        $router->post('/api/sale-sail/leads/{id}/claim', fn (Request $r, array $p) => $controller->claimLead($r, $p));
        $router->post('/api/sale-sail/leads/{id}/assign', fn (Request $r, array $p) => $controller->assignLead($r, $p));

        $router->get('/api/sale-sail/opportunities', fn (Request $r, array $p = []) => $controller->opportunities($r));
        $router->post('/api/sale-sail/opportunities', fn (Request $r, array $p = []) => $controller->createOpportunity($r));
        $router->get('/api/sale-sail/opportunities/{id}', fn (Request $r, array $p) => $controller->showOpportunity($r, $p));
        $router->patch('/api/sale-sail/opportunities/{id}', fn (Request $r, array $p) => $controller->updateOpportunity($r, $p));
        $router->delete('/api/sale-sail/opportunities/{id}', fn (Request $r, array $p) => $controller->deleteOpportunity($r, $p));
        $router->post('/api/sale-sail/opportunities/{id}/checklist/{itemId}', fn (Request $r, array $p) => $controller->opportunityChecklist($r, $p));
        $router->post('/api/sale-sail/opportunities/{id}/transfer', fn (Request $r, array $p) => $controller->transferOpportunity($r, $p));
        $router->post('/api/sale-sail/opportunities/{id}/claim', fn (Request $r, array $p) => $controller->claimOpportunity($r, $p));
        $router->post('/api/sale-sail/opportunities/{id}/assign', fn (Request $r, array $p) => $controller->assignOpportunity($r, $p));

        $router->get('/api/sale-sail/offers', fn (Request $r, array $p = []) => $controller->offers($r));
        $router->post('/api/sale-sail/offers', fn (Request $r, array $p = []) => $controller->createOffer($r));
        $router->patch('/api/sale-sail/offers/{id}', fn (Request $r, array $p) => $controller->updateOffer($r, $p));
        $router->delete('/api/sale-sail/offers/{id}', fn (Request $r, array $p) => $controller->deleteOffer($r, $p));
        $router->post('/api/sale-sail/offers/{id}/submit', fn (Request $r, array $p) => $controller->submitOffer($r, $p));
        $router->post('/api/sale-sail/offers/{id}/approve', fn (Request $r, array $p) => $controller->approveOffer($r, $p));
        $router->post('/api/sale-sail/offers/{id}/send', fn (Request $r, array $p) => $controller->sendOffer($r, $p));
        $router->post('/api/sale-sail/offers/{id}/request-changes', fn (Request $r, array $p) => $controller->requestChangesOffer($r, $p));

        $router->get('/api/sale-sail/companies', fn (Request $r, array $p = []) => $controller->companies($r));
        $router->post('/api/sale-sail/companies', fn (Request $r, array $p = []) => $controller->createCompany($r));
        $router->patch('/api/sale-sail/companies/{id}', fn (Request $r, array $p) => $controller->updateCompany($r, $p));
        $router->delete('/api/sale-sail/companies/{id}', fn (Request $r, array $p) => $controller->deleteCompany($r, $p));

        $router->get('/api/sale-sail/contacts', fn (Request $r, array $p = []) => $controller->contacts($r));
        $router->post('/api/sale-sail/contacts', fn (Request $r, array $p = []) => $controller->createContact($r));
        $router->patch('/api/sale-sail/contacts/{id}', fn (Request $r, array $p) => $controller->updateContact($r, $p));
        $router->delete('/api/sale-sail/contacts/{id}', fn (Request $r, array $p) => $controller->deleteContact($r, $p));

        $router->get('/api/sale-sail/activities', fn (Request $r, array $p = []) => $controller->activities($r));
        $router->post('/api/sale-sail/activities', fn (Request $r, array $p = []) => $controller->createActivity($r));
        $router->post('/api/sale-sail/activities/{id}/complete', fn (Request $r, array $p) => $controller->completeActivity($r, $p));
        $router->delete('/api/sale-sail/activities/{id}', fn (Request $r, array $p) => $controller->deleteActivity($r, $p));

        $router->get('/api/sale-sail/cold-calling', fn (Request $r, array $p = []) => $controller->coldCallingQueue($r));
        $router->post('/api/sale-sail/cold-calling/import', fn (Request $r, array $p = []) => $controller->importColdCalling($r));
        $router->get('/api/sale-sail/cold-calling/leads/{id}', fn (Request $r, array $p) => $controller->coldCallingLead($r, $p));
        $router->post('/api/sale-sail/cold-calling/leads/{id}/outcome', fn (Request $r, array $p) => $controller->coldCallingOutcome($r, $p));
        $router->post('/api/sale-sail/cold-calling/leads/{id}/refer', fn (Request $r, array $p) => $controller->referColdCall($r, $p));
        $router->get('/api/sale-sail/follow-ups', fn (Request $r, array $p = []) => $controller->followUps($r));
        $router->get('/api/sale-sail/customers', fn (Request $r, array $p = []) => $controller->linkedCustomers($r));
        $router->get('/api/sale-sail/reports', fn (Request $r, array $p = []) => $controller->reports($r));
        $router->post('/api/sale-sail/inbound', fn (Request $r, array $p = []) => $controller->inbound($r));
        $router->get('/api/sale-sail/inbound-policy', fn (Request $r, array $p = []) => $controller->inboundPolicy($r));
        $router->get('/api/sale-sail/mail/settings', fn (Request $r, array $p = []) => $controller->mailSettings($r));
        $router->patch('/api/sale-sail/mail/settings', fn (Request $r, array $p = []) => $controller->saveMailSettings($r));
        $router->get('/api/sale-sail/mail/threads', fn (Request $r, array $p = []) => $controller->mailThreads($r));
        $router->get('/api/sale-sail/mail/threads/{id}', fn (Request $r, array $p) => $controller->showMailThread($r, $p));
        $router->post('/api/sale-sail/mail/messages', fn (Request $r, array $p = []) => $controller->createMailDraft($r));
        $router->patch('/api/sale-sail/mail/messages/{id}', fn (Request $r, array $p) => $controller->updateMailDraft($r, $p));
        $router->post('/api/sale-sail/mail/messages/{id}/send', fn (Request $r, array $p) => $controller->sendMailMessage($r, $p));
        $router->post('/api/sale-sail/mail/messages/{id}/retry', fn (Request $r, array $p) => $controller->retryMailMessage($r, $p));
        $router->get('/api/sale-sail/agent/mail/queues', fn (Request $r, array $p = []) => $controller->mailAgentQueues($r));
        $router->post('/api/sale-sail/agent/mail/lease', fn (Request $r, array $p = []) => $controller->leaseMail($r));
        $router->post('/api/sale-sail/agent/mail/messages/{id}/ack', fn (Request $r, array $p) => $controller->ackMail($r, $p));
        $router->post('/api/sale-sail/agent/mail/messages/{id}/fail', fn (Request $r, array $p) => $controller->failMail($r, $p));
        $router->post('/api/sale-sail/agent/mail/bounce', fn (Request $r, array $p = []) => $controller->bounceMail($r));
        $router->post('/api/sale-sail/agent/mail/heartbeat', fn (Request $r, array $p = []) => $controller->heartbeatMail($r));
    }

    public function contributeMeta(AuthContextDTO $ctx, array $meta, App $app): array
    {
        $meta['saleSail'] = $app->itsm->get('saleSail', []);
        $meta['saleSailCurrencies'] = $app->saleSailService->currencyOptions();
        $meta['saleSailOfferTypes'] = $app->saleSailService->offerTypeOptions();
        $meta['saleSailDefaultOfferType'] = $app->saleSailService->defaultOfferType();
        if (!$app->saleSailService->canView($ctx)) {
            return $meta;
        }
        $tenantId = $ctx->tenant->id;
        $owners = [];
        foreach ($app->usersRepo->forTenant($tenantId) as $user) {
            if ($user->active && $app->saleSailService->isSalesUser($user)) {
                $owners[] = ['id' => $user->id, 'label' => $user->name];
            }
        }
        $meta['saleSailOwners'] = $owners;
        $options = $app->saleSailService->metadataOptions($ctx);
        $meta['saleSailCompanies'] = array_map(
            static fn (SaleSailCompanyDTO $c): array => ['id' => $c->id, 'name' => $c->name, 'label' => $c->name],
            $options['companies']
        );
        $meta['saleSailContacts'] = array_map(
            static fn (SaleSailContactDTO $c): array => ['id' => $c->id, 'name' => $c->name, 'label' => $c->name . ($c->email !== '' ? ' - ' . $c->email : '')],
            $options['contacts']
        );
        $meta['saleSailCampaigns'] = array_map(
            static fn (\TinyTickets\Dto\SaleSailCampaignDTO $c): array => ['id' => $c->id, 'name' => $c->name, 'label' => $c->name . ($c->product !== '' ? ' - ' . $c->product : '')],
            $options['campaigns']
        );
        $meta['saleSailLeads'] = array_map(
            static fn (SaleSailLeadDTO $l): array => ['id' => $l->id, 'name' => $l->contactName, 'label' => $l->companyName . ' - ' . $l->contactName],
            $options['leads']
        );
        $meta['saleSailOpportunities'] = array_map(
            static fn (SaleSailOpportunityDTO $o): array => ['id' => $o->id, 'name' => $o->name, 'label' => $o->name],
            $options['opportunities']
        );
        $meta['saleSailActivities'] = array_map(
            static fn (SaleSailActivityDTO $a): array => ['id' => $a->id, 'label' => $a->subject],
            $options['activities']
        );
        $meta['saleSailPermissions'] = [
            'accessMap' => [
                'view' => $app->saleSailService->canView($ctx),
                'manage' => $ctx->can('app:sale_sail:manage'),
                'transfer' => $ctx->can('app:sale_sail:transfer'),
                'reports_read' => $ctx->can('app:sale_sail:reports.view'),
                'approve' => $ctx->can('app:sale_sail:offers.approve'),
            ],
        ];
        return $meta;
    }

    public function authorizationPolicy(): array
    {
        return SaleSailPolicies::policy();
    }
}
