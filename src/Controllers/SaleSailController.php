<?php

declare(strict_types=1);

namespace TinyTickets\Controllers;

use TinyTickets\Core\HttpException;
use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Services\AuthService;
use TinyTickets\Services\SaleSailMailService;
use TinyTickets\Services\SaleSailService;

/** Sale Sail CRM app API facade (thin HTTP layer over SaleSailService). */
final class SaleSailController
{
    public function __construct(
        private readonly SaleSailService $saleSail,
        private readonly SaleSailMailService $mail,
        private readonly AuthService $auth,
    ) {
    }

    public function overview(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->saleSail->overview($ctx, $this->query($request, ['ownerId', 'owner']))]);
    }

    public function checklist(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        if (!$ctx->can('app:sale_sail:view')) {
            throw HttpException::forbidden('You do not have permission to view Sale Sail records.', 'sale_sail_view_forbidden');
        }
        return Response::json(['data' => ['items' => $this->saleSail->checklistTemplate()]]);
    }

    public function campaigns(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->saleSail->campaigns($ctx, $this->query($request, ['search', 'q']))]);
    }

    public function createCampaign(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->saleSail->createCampaign($ctx, $request->json())], 201);
    }

    public function updateCampaign(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->saleSail->updateCampaign($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function deleteCampaign(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->saleSail->deleteCampaign($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function leads(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->saleSail->leads($ctx, $this->query($request, ['status', 'search', 'q', 'reminder', 'ownerId', 'owner']))]);
    }

    public function createLead(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->saleSail->createLead($ctx, $request->json())], 201);
    }

    public function showLead(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->saleSail->leadShow($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function updateLead(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->saleSail->updateLead($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function deleteLead(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->saleSail->deleteLead($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function leadChecklist(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->saleSail->leadChecklist($ctx, (string) ($params['id'] ?? ''), (string) ($params['itemId'] ?? ''), $request->json())]);
    }

    public function transferLead(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->saleSail->transferLead($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function opportunities(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->saleSail->opportunities($ctx, $this->query($request, ['stage', 'search', 'q', 'ownerId', 'owner']))]);
    }

    public function createOpportunity(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->saleSail->createOpportunity($ctx, $request->json())], 201);
    }

    public function showOpportunity(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->saleSail->opportunityShow($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function updateOpportunity(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->saleSail->updateOpportunity($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function deleteOpportunity(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->saleSail->deleteOpportunity($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function opportunityChecklist(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->saleSail->opportunityChecklist($ctx, (string) ($params['id'] ?? ''), (string) ($params['itemId'] ?? ''), $request->json())]);
    }

    public function transferOpportunity(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->saleSail->transferOpportunity($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function offers(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->saleSail->offers($ctx, $this->query($request, ['leadId', 'opportunityId']))]);
    }

    public function createOffer(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->saleSail->createOffer($ctx, $request->json())], 201);
    }

    public function updateOffer(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->saleSail->updateOffer($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function deleteOffer(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->saleSail->deleteOffer($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function submitOffer(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->saleSail->submitOffer($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function approveOffer(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->saleSail->approveOffer($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function requestChangesOffer(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->saleSail->requestChangesOffer($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function claimLead(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->saleSail->claimLead($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function assignLead(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->saleSail->assignLead($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function claimOpportunity(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->saleSail->claimOpportunity($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function assignOpportunity(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->saleSail->assignOpportunity($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function companies(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->saleSail->companies($ctx, $this->query($request, ['search', 'q']))]);
    }

    public function createCompany(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->saleSail->createCompany($ctx, $request->json())], 201);
    }

    public function updateCompany(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->saleSail->updateCompany($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function deleteCompany(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->saleSail->deleteCompany($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function contacts(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->saleSail->contacts($ctx, $this->query($request, ['search', 'q']))]);
    }

    public function createContact(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->saleSail->createContact($ctx, $request->json())], 201);
    }

    public function updateContact(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->saleSail->updateContact($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function deleteContact(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->saleSail->deleteContact($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function activities(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->saleSail->activities($ctx, $this->query($request, ['leadId', 'opportunityId', 'type']))]);
    }

    public function createActivity(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->saleSail->createActivity($ctx, $request->json())], 201);
    }

    public function completeActivity(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->saleSail->completeActivity($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function deleteActivity(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->saleSail->deleteActivity($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function followUps(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->saleSail->followUpCalendar($ctx, $this->query($request, ['days']))]);
    }

    public function linkedCustomers(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->saleSail->linkedCustomers($ctx)]);
    }

    public function reports(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->saleSail->reports($ctx, $this->query($request, ['ownerId', 'owner']))]);
    }

    public function inbound(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->saleSail->inbound($ctx, $request->json())]);
    }

    public function inboundPolicy(Request $request): Response
    {
        return Response::json(['data' => $this->mail->inboundPolicy($this->auth->requireContext())]);
    }

    public function mailSettings(Request $request): Response
    {
        return Response::json(['data' => $this->mail->settings($this->auth->requireContext())]);
    }

    public function saveMailSettings(Request $request): Response
    {
        return Response::json(['data' => $this->mail->saveSettings($this->auth->requireContext(), $request->json())]);
    }

    public function mailThreads(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->mail->threads($ctx, $this->query($request, ['leadId', 'opportunityId', 'companyId', 'contactId', 'status', 'ownerId', 'owner']))]);
    }

    public function showMailThread(Request $request, array $params): Response
    {
        return Response::json(['data' => $this->mail->threadShow($this->auth->requireContext(), (string) ($params['id'] ?? ''))]);
    }

    public function createMailDraft(Request $request): Response
    {
        return Response::json(['data' => $this->mail->createDraft($this->auth->requireContext(), $request->json())], 201);
    }

    public function updateMailDraft(Request $request, array $params): Response
    {
        return Response::json(['data' => $this->mail->updateDraft($this->auth->requireContext(), (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function sendMailMessage(Request $request, array $params): Response
    {
        return Response::json(['data' => $this->mail->sendMessage($this->auth->requireContext(), (string) ($params['id'] ?? ''))]);
    }

    public function retryMailMessage(Request $request, array $params): Response
    {
        return Response::json(['data' => $this->mail->retryMessage($this->auth->requireContext(), (string) ($params['id'] ?? ''))]);
    }

    public function submitMailMessage(Request $request, array $params): Response
    {
        return Response::json(['data' => $this->mail->submitMessage($this->auth->requireContext(), (string) ($params['id'] ?? ''))]);
    }

    public function approveMailMessage(Request $request, array $params): Response
    {
        return Response::json(['data' => $this->mail->approveMessage($this->auth->requireContext(), (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function requestChangesMailMessage(Request $request, array $params): Response
    {
        return Response::json(['data' => $this->mail->requestChangesMessage($this->auth->requireContext(), (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function mailAgentQueues(Request $request): Response
    {
        return Response::json(['data' => ['queues' => $this->mail->agentQueues($this->auth->requireContext())]]);
    }

    public function leaseMail(Request $request): Response
    {
        return Response::json(['data' => $this->mail->lease($this->auth->requireContext(), $request->json())]);
    }

    public function ackMail(Request $request, array $params): Response
    {
        return Response::json(['data' => $this->mail->ack($this->auth->requireContext(), (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function failMail(Request $request, array $params): Response
    {
        return Response::json(['data' => $this->mail->fail($this->auth->requireContext(), (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function bounceMail(Request $request): Response
    {
        return Response::json(['data' => $this->mail->bounce($this->auth->requireContext(), $request->json())]);
    }

    public function heartbeatMail(Request $request): Response
    {
        return Response::json(['data' => $this->mail->heartbeat($this->auth->requireContext(), $request->json())]);
    }

    public function coldCallingQueue(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->saleSail->coldCallingQueue($ctx)]);
    }

    public function coldCallingLead(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->saleSail->coldCallingLead($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function referColdCall(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->saleSail->referColdCall($ctx, (string) ($params['id'] ?? ''), $request->json())], 201);
    }

    public function coldCallingOutcome(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->saleSail->coldCallingOutcome($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function importColdCalling(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        $file = $request->file('file');
        if ($file === null) {
            throw HttpException::validation(['file' => 'Choose a CSV, JSON or vCard file to import.']);
        }
        return Response::json(['data' => $this->saleSail->importContacts($ctx, $file)]);
    }

    /**
     * @param string[] $keys
     * @return array<string, string>
     */
    private function query(Request $request, array $keys): array
    {
        $out = [];
        foreach ($keys as $key) {
            $value = $request->queryString($key, '');
            if ($value !== null) {
                $out[$key] = $value;
            }
        }
        return $out;
    }
}
