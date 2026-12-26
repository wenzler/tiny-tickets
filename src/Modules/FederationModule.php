<?php

declare(strict_types=1);

namespace TinyTickets\Modules;

use TinyTickets\App;
use TinyTickets\Controllers\FederationController;
use TinyTickets\Core\Request;
use TinyTickets\Core\Router;

/** Connected installation peer registry and cross-install external-reference API. */
final class FederationModule implements ModuleInterface
{
    use NullMetaTrait;

    public function id(): string
    {
        return 'federation';
    }

    public function registerRoutes(Router $router, App $app): void
    {
        $controller = new FederationController($app->federationPeers, $app->externalReferences, $app->auth);
        $router->get('/api/federation/identity', fn (Request $r, array $p = []) => $controller->identity($r));
        $router->get('/api/federation/peers', fn (Request $r, array $p = []) => $controller->peers($r));
        $router->post('/api/federation/peers', fn (Request $r, array $p = []) => $controller->createPeer($r));
        $router->get('/api/federation/peers/{id}', fn (Request $r, array $p) => $controller->showPeer($r, $p));
        $router->patch('/api/federation/peers/{id}', fn (Request $r, array $p) => $controller->updatePeer($r, $p));
        $router->delete('/api/federation/peers/{id}', fn (Request $r, array $p) => $controller->deletePeer($r, $p));
        $router->post('/api/federation/peers/{id}/handshake', fn (Request $r, array $p) => $controller->handshakePeer($r, $p));
        $router->post('/api/federation/peers/{id}/rotate-credential', fn (Request $r, array $p) => $controller->rotateCredential($r, $p));
        $router->post('/api/federation/peers/{id}/revoke-credential', fn (Request $r, array $p) => $controller->revokeCredential($r, $p));
        $router->post('/api/federation/peers/{id}/call', fn (Request $r, array $p) => $controller->callPeer($r, $p));
        $router->get('/api/federation/external-references', fn (Request $r, array $p = []) => $controller->references($r));
        $router->post('/api/federation/external-references', fn (Request $r, array $p = []) => $controller->createReference($r));
        $router->get('/api/federation/external-references/{id}', fn (Request $r, array $p) => $controller->showReference($r, $p));
        $router->delete('/api/federation/external-references/{id}', fn (Request $r, array $p) => $controller->deleteReference($r, $p));
        $router->post('/api/federation/external-references/{id}/refresh', fn (Request $r, array $p) => $controller->refreshReference($r, $p));
    }
}
