<?php

declare(strict_types=1);

namespace TinyTickets\Modules;

use TinyTickets\Contracts\AppModuleInterface;
use TinyTickets\App;
use TinyTickets\Controllers\FeedbackController;
use TinyTickets\Controllers\ImprovementActionController;
use TinyTickets\Controllers\PirController;
use TinyTickets\Core\Request;
use TinyTickets\Core\Router;
use TinyTickets\Contracts\AuthorizationPolicyContributorInterface;

/** Post-closure feedback, post-incident reviews and continual improvement actions. */
final class ImprovementModule implements ModuleInterface, AuthorizationPolicyContributorInterface, AppModuleInterface
{
    use AppModuleContractTrait;

    use NullMetaTrait;

    public function id(): string
    {
        return 'improvement';
    }

    public function registerRoutes(Router $router, App $app): void
    {
        $feedback = new FeedbackController($app->feedbackService, $app->auth);
        $router->get('/api/feedback', fn (Request $r, array $p = []) => $feedback->index($r));
        $router->get('/api/feedback/{token}', fn (Request $r, array $p) => $feedback->show($r, $p));
        $router->post('/api/feedback/{token}', fn (Request $r, array $p) => $feedback->submit($r, $p));

        $pirs = new PirController($app->pirService, $app->auth);
        $router->get('/api/pirs', fn (Request $r, array $p = []) => $pirs->index($r));
        $router->post('/api/pirs', fn (Request $r, array $p = []) => $pirs->create($r));
        $router->get('/api/pirs/{id}', fn (Request $r, array $p) => $pirs->show($r, $p));
        $router->patch('/api/pirs/{id}', fn (Request $r, array $p) => $pirs->update($r, $p));

        $actions = new ImprovementActionController($app->improvementActionService, $app->auth);
        $router->get('/api/improvement-actions', fn (Request $r, array $p = []) => $actions->index($r));
        $router->post('/api/improvement-actions', fn (Request $r, array $p = []) => $actions->create($r));
        $router->patch('/api/improvement-actions/{id}', fn (Request $r, array $p) => $actions->update($r, $p));
        $router->delete('/api/improvement-actions/{id}', fn (Request $r, array $p) => $actions->delete($r, $p));
    }

    public function authorizationPolicy(): array
    {
        return \TinyTickets\Services\ImprovementPolicies::improvementPolicy();
    }
}
