<?php

declare(strict_types=1);

namespace TinyTickets\Controllers;

use TinyTickets\Core\HttpException;
use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Services\AuthService;
use TinyTickets\Services\DataAdminRegistry;
use TinyTickets\Services\PluginCatalog;
use TinyTickets\Support\Input;

/** Shared core Data administration catalogue endpoint. */
final class DataAdminController
{
    public function __construct(
        private readonly DataAdminRegistry $registry,
        private readonly AuthService $auth,
        private readonly ?PluginCatalog $plugins = null,
    ) {
    }

    public function catalog(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        if (!$this->registry->canViewCatalog($ctx)) {
            throw HttpException::forbidden('You do not have permission to view data administration resources.');
        }
        $rawApp = $request->query['app'] ?? '';
        if (is_array($rawApp) || is_object($rawApp)) {
            throw HttpException::validation(['app' => 'Select a valid app.']);
        }
        $appId = trim((string) $rawApp);
        if ($appId !== '') {
            $known = $this->plugins !== null ? $this->plugins->find($appId) !== null : $this->registry->hasAppContributions($appId);
            if (preg_match('/^[a-z0-9_]+$/', $appId) !== 1 || !$known) {
                throw HttpException::validation(['app' => 'Select a valid app.']);
            }
        }
        $includeShared = Input::bool($request->query['includeShared'] ?? false, false);
        return Response::json(['data' => $this->registry->catalogForContext($ctx, $appId !== '' ? $appId : null, $includeShared)]);
    }
}
