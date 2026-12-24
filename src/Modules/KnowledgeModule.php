<?php

declare(strict_types=1);

namespace TinyTickets\Modules;

use TinyTickets\Contracts\AppModuleInterface;
use TinyTickets\App;
use TinyTickets\Controllers\KnowledgeController;
use TinyTickets\Core\Request;
use TinyTickets\Core\Router;
use TinyTickets\Contracts\AuthorizationPolicyContributorInterface;
use TinyTickets\Dto\AuthContextDTO;

/** Knowledge management / KCS articles, feedback loop, review lifecycle and resolution suggestions. */
final class KnowledgeModule implements ModuleInterface, AuthorizationPolicyContributorInterface, AppModuleInterface
{
    use AppModuleContractTrait;

    public function id(): string
    {
        return 'knowledge';
    }

    public function registerRoutes(Router $router, App $app): void
    {
        $controller = new KnowledgeController($app->knowledgeService, $app->auth);
        $router->get('/api/knowledge', fn (Request $r, array $p = []) => $controller->index($r));
        $router->post('/api/knowledge', fn (Request $r, array $p = []) => $controller->create($r));
        $router->get('/api/knowledge/suggestions', fn (Request $r, array $p = []) => $controller->suggestions($r));
        $router->get('/api/public/knowledge-feedback/{token}', fn (Request $r, array $p) => $controller->publicFeedbackView($r, $p));
        $router->post('/api/public/knowledge-feedback/{token}', fn (Request $r, array $p) => $controller->publicFeedbackSubmit($r, $p));
        $router->get('/api/knowledge/{id}', fn (Request $r, array $p) => $controller->show($r, $p));
        $router->patch('/api/knowledge/{id}', fn (Request $r, array $p) => $controller->update($r, $p));
        $router->post('/api/knowledge/{id}/action', fn (Request $r, array $p) => $controller->action($r, $p));
        $router->get('/api/knowledge/{id}/feedback', fn (Request $r, array $p) => $controller->feedback($r, $p));
        $router->post('/api/knowledge/{id}/feedback', fn (Request $r, array $p) => $controller->feedback($r, $p));
        $router->get('/api/knowledge/{id}/versions', fn (Request $r, array $p) => $controller->versions($r, $p));
        $router->post('/api/knowledge/{id}/versions/{version}/restore', fn (Request $r, array $p) => $controller->restoreVersion($r, $p));
    }

    public function contributeMeta(AuthContextDTO $ctx, array $meta, App $app): array
    {
        if (!$ctx->canAny([
            'app:tiny_tickets:knowledge.viewAll',
            'app:tiny_tickets:knowledge.viewPublished',
            'app:tiny_tickets:knowledge.create',
            'app:tiny_tickets:knowledge.manage',
        ])) {
            return $meta;
        }
        $articles = [];
        foreach ($app->knowledgeRepo->forTenant($ctx->tenant->id) as $article) {
            if ($article->status !== 'published' || $article->archivedAt !== null) {
                continue;
            }
            if (!$app->authorization->isVisible($ctx, 'knowledge_article', \TinyTickets\Services\KnowledgePolicies::articleObject($article), 'read')) {
                continue;
            }
            $articles[] = [
                'id' => $article->id,
                'reference' => $article->reference,
                'title' => $article->title,
                'audience' => $article->audience,
                'category' => $article->category,
            ];
        }
        usort($articles, static fn (array $a, array $b): int => strnatcasecmp($a['reference'], $b['reference']));
        $meta['knowledgeArticles'] = $articles;
        return $meta;
    }

    public function authorizationPolicy(): array
    {
        return \TinyTickets\Services\KnowledgePolicies::knowledgePolicy();
    }
}
