<?php

declare(strict_types=1);

namespace TinyTickets\Modules;

use TinyTickets\App;
use TinyTickets\Controllers\WebhookController;
use TinyTickets\Core\Request;
use TinyTickets\Core\Router;
use TinyTickets\Dto\AuthContextDTO;

/** Core outbound integrations: signed webhook subscriptions, event stream and delivery log. */
final class IntegrationModule implements ModuleInterface
{
    public function id(): string
    {
        return 'integrations';
    }

    public function registerRoutes(Router $router, App $app): void
    {
        $controller = new WebhookController($app->webhooks, $app->auth);
        $router->get('/api/webhooks', fn (Request $r, array $p = []) => $controller->overview($r));
        $router->get('/api/webhooks/subscriptions', fn (Request $r, array $p = []) => $controller->subscriptions($r));
        $router->post('/api/webhooks/subscriptions', fn (Request $r, array $p = []) => $controller->createSubscription($r));
        $router->get('/api/webhooks/subscriptions/{id}', fn (Request $r, array $p) => $controller->showSubscription($r, $p));
        $router->patch('/api/webhooks/subscriptions/{id}', fn (Request $r, array $p) => $controller->updateSubscription($r, $p));
        $router->delete('/api/webhooks/subscriptions/{id}', fn (Request $r, array $p) => $controller->deleteSubscription($r, $p));
        $router->post('/api/webhooks/subscriptions/{id}/test', fn (Request $r, array $p) => $controller->testSubscription($r, $p));
        $router->get('/api/webhooks/deliveries', fn (Request $r, array $p = []) => $controller->deliveries($r));
        $router->post('/api/webhooks/deliveries/{id}/retry', fn (Request $r, array $p) => $controller->retryDelivery($r, $p));
        $router->get('/api/webhooks/events', fn (Request $r, array $p = []) => $controller->events($r));
        $router->post('/api/webhooks/events/{eventId}/replay', fn (Request $r, array $p) => $controller->replayEvent($r, $p));
    }

    public function contributeMeta(AuthContextDTO $ctx, array $meta, App $app): array
    {
        $events = [['id' => '*', 'label' => 'All events (*)']];
        foreach ($app->webhooks->eventCatalog() as $entry) {
            $events[] = ['id' => $entry['id'], 'label' => $entry['id']];
        }
        $meta['webhookEvents'] = $events;
        return $meta;
    }
}
