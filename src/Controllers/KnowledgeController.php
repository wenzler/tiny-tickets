<?php
declare(strict_types=1);
namespace TinyTickets\Controllers;

use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Services\AuthService;
use TinyTickets\Services\KnowledgeService;

final class KnowledgeController
{
    public function __construct(private readonly KnowledgeService $articles, private readonly AuthService $auth) {}

    public function index(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        $params = [];
        foreach (['search', 'status', 'category', 'audience', 'tag', 'assetId', 'reviewStatus', 'mine'] as $key) {
            $value = $request->queryString($key, '');
            if ($value !== null && $value !== '') {
                $params[$key] = $value;
            }
        }
        return Response::json(['data' => $this->articles->overview($ctx, $params)]);
    }

    public function show(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->articles->show($ctx, (string) $params['id'])]);
    }

    public function create(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        $article = $this->articles->create($ctx, $request->json());
        return Response::json(['data' => $this->articles->show($ctx, $article->id)], 201);
    }

    public function update(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $article = $this->articles->update($ctx, (string) $params['id'], $request->json());
        return Response::json(['data' => $this->articles->show($ctx, $article->id)]);
    }

    public function action(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $article = $this->articles->action($ctx, (string) $params['id'], $request->json());
        return Response::json(['data' => $this->articles->show($ctx, $article->id)]);
    }

    public function versions(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->articles->versions($ctx, (string) $params['id'])]);
    }

    public function restoreVersion(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $article = $this->articles->restoreVersion($ctx, (string) $params['id'], (int) ($params['version'] ?? 0));
        return Response::json(['data' => $this->articles->show($ctx, $article->id)]);
    }

    public function feedback(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $id = (string) ($params['id'] ?? '');
        if ($request->method === 'GET') {
            return Response::json(['data' => $this->articles->feedbackSummaryForArticle($ctx, $id)]);
        }
        return Response::json(['data' => $this->articles->submitFeedback($ctx, $id, $request->json())], 201);
    }

    public function suggestions(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        $params = [];
        foreach (['query', 'title', 'description', 'category', 'subcategory', 'ticketId', 'limit'] as $key) {
            $value = $request->queryString($key, '');
            if ($value !== null && $value !== '') {
                $params[$key] = $value;
            }
        }
        $assetIds = $request->queryString('assetIds', '');
        if ($assetIds !== null && $assetIds !== '') {
            $params['assetIds'] = array_values(array_filter(array_map('trim', explode(',', $assetIds))));
        }
        $tags = $request->queryString('tags', '');
        if ($tags !== null && $tags !== '') {
            $params['tags'] = array_values(array_filter(array_map('trim', explode(',', $tags))));
        }
        return Response::json(['data' => $this->articles->suggestions($ctx, $params)]);
    }

    public function publicFeedbackView(Request $request, array $params): Response
    {
        return Response::json(['data' => $this->articles->publicFeedbackView((string) ($params['token'] ?? ''))]);
    }

    public function publicFeedbackSubmit(Request $request, array $params): Response
    {
        return Response::json(['data' => $this->articles->submitPublicFeedback((string) ($params['token'] ?? ''), $request->json())], 201);
    }
}
