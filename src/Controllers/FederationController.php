<?php

declare(strict_types=1);

namespace TinyTickets\Controllers;

use TinyTickets\Core\HttpException;
use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Services\AuthService;
use TinyTickets\Services\ExternalReferenceService;
use TinyTickets\Services\FederationPeerService;

/** Tenant administration API for connected installations and external references. */
final class FederationController
{
    public function __construct(
        private readonly FederationPeerService $peers,
        private readonly ExternalReferenceService $references,
        private readonly AuthService $auth,
    ) {
    }

    public function identity(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        $this->requireAdmin($ctx);
        $config = $this->peers->config();
        return Response::json(['data' => [
            'install' => $this->peers->localIdentity(),
            'apiVersion' => $config['apiVersion'],
            'supportedVersions' => $config['supportedVersions'],
            'mediaType' => $config['mediaType'],
            'apiVersionHeader' => $config['apiVersionHeader'],
            'authModes' => $config['authModes'],
            'legacyPaths' => $config['legacyPaths'],
            'deprecationPolicy' => $config['deprecationPolicy'],
        ]]);
    }

    public function peers(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        $filters = [
            'direction' => (string) $request->query('direction', ''),
            'installId' => (string) $request->query('installId', ''),
            'providerApp' => (string) $request->query('providerApp', ''),
        ];
        if ($request->query('active') !== null && $request->query('active') !== '') {
            $filters['active'] = in_array(strtolower((string) $request->query('active')), ['1', 'true', 'yes'], true);
        }
        return Response::json(['data' => $this->peers->listPeers($ctx, $filters)]);
    }

    public function createPeer(Request $request): Response
    {
        return Response::json(['data' => $this->peers->createPeer($this->auth->requireContext(), $request->json())], 201);
    }

    public function showPeer(Request $request, array $params): Response
    {
        return Response::json(['data' => $this->peers->showPeer($this->auth->requireContext(), (string) ($params['id'] ?? ''))]);
    }

    public function updatePeer(Request $request, array $params): Response
    {
        return Response::json(['data' => $this->peers->updatePeer($this->auth->requireContext(), (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function deletePeer(Request $request, array $params): Response
    {
        return Response::json(['data' => $this->peers->deletePeer($this->auth->requireContext(), (string) ($params['id'] ?? ''))]);
    }

    public function handshakePeer(Request $request, array $params): Response
    {
        return Response::json(['data' => $this->peers->handshakePeer($this->auth->requireContext(), (string) ($params['id'] ?? ''))]);
    }

    public function rotateCredential(Request $request, array $params): Response
    {
        return Response::json(['data' => $this->peers->rotateCredential(
            $this->auth->requireContext(),
            (string) ($params['id'] ?? ''),
            $request->json()
        )]);
    }

    public function revokeCredential(Request $request, array $params): Response
    {
        return Response::json(['data' => $this->peers->revokeCredential(
            $this->auth->requireContext(),
            (string) ($params['id'] ?? '')
        )]);
    }

    public function callPeer(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $body = $request->json();
        $operation = trim((string) ($body['operation'] ?? ''));
        if ($operation === '') {
            throw HttpException::validation(['operation' => 'Enter a provider operation name.']);
        }
        $callParams = is_array($body['params'] ?? null) ? $body['params'] : [];
        $correlation = trim((string) ($request->header('x-correlation-id') ?? ''));
        if ($correlation !== '' && !isset($callParams['_correlationId'])) {
            $callParams['_correlationId'] = $correlation;
        }
        $idempotency = trim((string) ($request->header('x-idempotency-key') ?? ''));
        if ($idempotency !== '' && !isset($callParams['_idempotencyKey'])) {
            $callParams['_idempotencyKey'] = $idempotency;
        }
        $result = $this->peers->callPeer($ctx, (string) ($params['id'] ?? ''), $operation, $callParams);
        return Response::json(['data' => ['result' => $result, 'apiVersion' => 'v1']]);
    }

    public function references(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->references->listReferences($ctx, [
            'ownerType' => (string) $request->query('ownerType', ''),
            'ownerId' => (string) $request->query('ownerId', ''),
            'installId' => (string) $request->query('installId', ''),
            'objectType' => (string) $request->query('objectType', ''),
            'objectId' => (string) $request->query('objectId', ''),
        ])]);
    }

    public function createReference(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        $body = $request->json();
        $ownerType = trim((string) ($body['ownerType'] ?? ''));
        $ownerId = trim((string) ($body['ownerId'] ?? ''));
        $remote = is_array($body['remote'] ?? null) ? $body['remote'] : $body;
        if (isset($body['idempotencyKey']) && is_string($body['idempotencyKey']) && !isset($remote['idempotencyKey'])) {
            $remote['idempotencyKey'] = $body['idempotencyKey'];
        }
        $result = $this->references->link($ctx, $ownerType, $ownerId, $remote);
        return Response::json(['data' => $result], 201);
    }

    public function showReference(Request $request, array $params): Response
    {
        return Response::json(['data' => $this->references->showReference($this->auth->requireContext(), (string) ($params['id'] ?? ''))]);
    }

    public function deleteReference(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $id = (string) ($params['id'] ?? '');
        $ref = $this->references->showReference($ctx, $id);
        $result = $this->references->unlink($ctx, (string) ($ref['ownerType'] ?? ''), (string) ($ref['ownerId'] ?? ''), ['referenceId' => $id]);
        return Response::json(['data' => $result]);
    }

    public function refreshReference(Request $request, array $params): Response
    {
        return Response::json(['data' => $this->references->refreshReference($this->auth->requireContext(), (string) ($params['id'] ?? ''))]);
    }

    private function requireAdmin(AuthContextDTO $ctx): void
    {
        if ($ctx->isMasterAdmin() || $ctx->can('core:federation.manage')) {
            return;
        }
        throw HttpException::forbidden('Only tenant administrators with federation management authority may view federation identity.');
    }
}
