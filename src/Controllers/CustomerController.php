<?php

declare(strict_types=1);

namespace TinyTickets\Controllers;

use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Services\AuthService;
use TinyTickets\Services\CustomerService;

final class CustomerController
{
    public function __construct(private readonly CustomerService $customers, private readonly AuthService $auth)
    {
    }

    public function organisations(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->customers->organisationsApi($ctx)]);
    }

    public function createOrganisation(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        $org = $this->customers->createOrganisation($ctx, $request->json());
        return Response::json(['data' => $org->toArray() + ['access' => $this->customers->organisationAccess($ctx, $org)]], 201);
    }

    public function updateOrganisation(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $org = $this->customers->updateOrganisation($ctx, (string) $params['id'], $request->json());
        return Response::json(['data' => $org->toArray() + ['access' => $this->customers->organisationAccess($ctx, $org)]]);
    }

    public function contacts(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->customers->contactsApi($ctx)]);
    }

    public function createContact(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        $contact = $this->customers->createContact($ctx, $request->json());
        return Response::json(['data' => $contact->toArray() + ['access' => $this->customers->contactAccess($ctx, $contact)]], 201);
    }

    public function updateContact(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $contact = $this->customers->updateContact($ctx, (string) $params['id'], $request->json());
        return Response::json(['data' => $contact->toArray() + ['access' => $this->customers->contactAccess($ctx, $contact)]]);
    }

    public function sites(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->customers->sitesApi($ctx)]);
    }

    public function createSite(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        $site = $this->customers->createSite($ctx, $request->json());
        return Response::json(['data' => $site->toArray() + ['access' => $this->customers->siteAccess($ctx, $site)]], 201);
    }

    public function updateSite(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $site = $this->customers->updateSite($ctx, (string) $params['id'], $request->json());
        return Response::json(['data' => $site->toArray() + ['access' => $this->customers->siteAccess($ctx, $site)]]);
    }

    public function contracts(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->customers->contractsApi($ctx)]);
    }

    public function createContract(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        $contract = $this->customers->createContract($ctx, $request->json());
        return Response::json(['data' => $contract->toArray() + ['access' => $this->customers->contractAccess($ctx, $contract)]], 201);
    }

    public function updateContract(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $contract = $this->customers->updateContract($ctx, (string) $params['id'], $request->json());
        return Response::json(['data' => $contract->toArray() + ['access' => $this->customers->contractAccess($ctx, $contract)]]);
    }
}
