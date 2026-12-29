<?php

declare(strict_types=1);

namespace TinyTickets\Services\Context;

use TinyTickets\Contracts\ContextProviderInterface;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\EvaluationContextRequestDTO;
use TinyTickets\Services\WorkspacePluginService;

/** Standard app enablement/workspace context provider. */
final class AppEnablementContextProvider implements ContextProviderInterface
{
    public function __construct(private readonly WorkspacePluginService $plugins)
    {
    }

    public function id(): string { return 'core:context.app'; }
    public function appId(): string { return 'core'; }

    public function attributes(): array
    {
        return [
            'core.attr.environment.app_id',
            'core.attr.environment.app_enabled',
            'core.attr.environment.workspace_id',
            'core.attr.environment.workspace_type',
        ];
    }

    public function relations(): array { return []; }

    public function provide(EvaluationContextRequestDTO $request, AuthContextDTO $ctx, array $base): array
    {
        unset($base);
        $appId = trim((string) ($request->appId ?? ''));
        $enabled = $appId === '' || $appId === 'core' ? true : $this->plugins->isEnabled($ctx->tenant->id, $appId);
        $workspaceId = $request->workspaceId !== null && trim($request->workspaceId) !== '' ? trim($request->workspaceId) : null;
        $workspaceType = $request->workspaceType;
        if ($workspaceType === null && isset($request->context['workspaceType']) && is_string($request->context['workspaceType'])) {
            $workspaceType = trim($request->context['workspaceType']);
        }
        if ($workspaceType === null && isset($request->context['workspace_type']) && is_string($request->context['workspace_type'])) {
            $workspaceType = trim($request->context['workspace_type']);
        }
        $app = [
            'app_id' => $appId !== '' ? $appId : null,
            'enabled' => $enabled,
            'workspace_id' => $workspaceId,
            'workspace_type' => $workspaceType !== '' ? $workspaceType : null,
            'root_object_type' => isset($request->context['rootObjectType']) && is_string($request->context['rootObjectType']) ? trim($request->context['rootObjectType']) : null,
            'root_object_id' => isset($request->context['rootObjectId']) && is_string($request->context['rootObjectId']) ? trim($request->context['rootObjectId']) : null,
            'object_path' => array_values(array_map('strval', $request->objectPath)),
        ];
        $attributes = ['core.attr.environment.app_enabled' => $enabled];
        if ($appId !== '') {
            $attributes['core.attr.environment.app_id'] = $appId;
        }
        if ($workspaceId !== null) {
            $attributes['core.attr.environment.workspace_id'] = $workspaceId;
        }
        if (is_string($workspaceType) && $workspaceType !== '') {
            $attributes['core.attr.environment.workspace_type'] = $workspaceType;
        }
        return ['app' => $app, 'attributes' => $attributes];
    }
}
