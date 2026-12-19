<?php

declare(strict_types=1);

namespace TinyTickets\Controllers;

use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Services\AuthService;
use TinyTickets\Services\Prince2Service;
use TinyTickets\Services\WorkspacePluginService;

/** Thin HTTP translation for PRINCE2 v7 governance on Scope Crepe projects. */
final class Prince2Controller
{
    public function __construct(
        private readonly Prince2Service $prince2,
        private readonly AuthService $auth,
        private readonly ?WorkspacePluginService $plugins = null,
    ) {
    }

    public function workspace(Request $r, array $p): Response
    {
        $ctx = $this->context();
        return Response::json(['data' => $this->prince2->workspace($ctx, (string) $p['id'])]);
    }

    public function updateSettings(Request $r, array $p): Response
    {
        $ctx = $this->context();
        return Response::json(['data' => $this->prince2->updateSettings($ctx, (string) $p['id'], $r->json())]);
    }

    public function createProduct(Request $r, array $p): Response
    {
        $ctx = $this->context();
        return Response::json(['data' => $this->prince2->createProduct($ctx, (string) $p['id'], $r->json())], 201);
    }

    public function updateProduct(Request $r, array $p): Response
    {
        $ctx = $this->context();
        return Response::json(['data' => $this->prince2->updateProduct($ctx, (string) $p['id'], (string) $p['productId'], $r->json())]);
    }

    public function deleteProduct(Request $r, array $p): Response
    {
        $ctx = $this->context();
        return Response::json(['data' => $this->prince2->deleteProduct($ctx, (string) $p['id'], (string) $p['productId'])]);
    }

    public function createRegisterEntry(Request $r, array $p): Response
    {
        $ctx = $this->context();
        return Response::json(['data' => $this->prince2->createRegisterEntry($ctx, (string) $p['id'], $r->json())], 201);
    }

    public function updateRegisterEntry(Request $r, array $p): Response
    {
        $ctx = $this->context();
        return Response::json(['data' => $this->prince2->updateRegisterEntry($ctx, (string) $p['id'], (string) $p['registerId'], $r->json())]);
    }

    public function deleteRegisterEntry(Request $r, array $p): Response
    {
        $ctx = $this->context();
        return Response::json(['data' => $this->prince2->deleteRegisterEntry($ctx, (string) $p['id'], (string) $p['registerId'])]);
    }

    public function createDecision(Request $r, array $p): Response
    {
        $ctx = $this->context();
        return Response::json(['data' => $this->prince2->createDecision($ctx, (string) $p['id'], $r->json())], 201);
    }

    public function decideDecision(Request $r, array $p): Response
    {
        $ctx = $this->context();
        return Response::json(['data' => $this->prince2->decideDecision($ctx, (string) $p['id'], (string) $p['decisionId'], $r->json())]);
    }

    private function context(): \TinyTickets\Dto\AuthContextDTO
    {
        $ctx = $this->auth->requireContext();
        if ($this->plugins !== null) {
            $this->plugins->requireEnabled($ctx, WorkspacePluginService::PROJECTS);
        }
        return $ctx;
    }
}
