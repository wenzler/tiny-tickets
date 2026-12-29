<?php

declare(strict_types=1);

namespace TinyTickets\Services\Context;

use TinyTickets\Contracts\ContextProviderInterface;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\EvaluationContextRequestDTO;
use TinyTickets\Services\CapabilityRbacService;

/** Standard actor/principal/token context provider (sanitized, no secrets). */
final class PrincipalContextProvider implements ContextProviderInterface
{
    public function __construct(private readonly CapabilityRbacService $rbac)
    {
    }

    public function id(): string { return 'core:context.principal'; }
    public function appId(): string { return 'core'; }

    public function attributes(): array
    {
        return [
            'core.attr.actor.id',
            'core.attr.actor.kind',
            'core.attr.actor.actorless',
            'core.attr.actor.token_restricted',
            'core.attr.actor.calling_app',
            'core.attr.actor.credential_id',
            'core.attr.actor.roles',
            'core.attr.actor.on_behalf_of',
        ];
    }

    public function relations(): array { return []; }

    public function provide(EvaluationContextRequestDTO $request, AuthContextDTO $ctx, array $base): array
    {
        unset($request, $base);
        $id = $this->rbac->actorIdentity($ctx);
        $kind = $this->rbac->principalKind($ctx);
        $onBehalf = null;
        if ($ctx->user !== null && in_array($kind, ['delegated_app'], true)) {
            $onBehalf = $ctx->user->id;
        }
        $roles = $ctx->user?->roles ?? [];
        $actor = [
            'id' => $id,
            'user_id' => $ctx->user?->id,
            'kind' => $kind,
            'actor_type' => $ctx->actorType,
            'actorless' => $ctx->isActorless(),
            'token_restricted' => $ctx->tokenAbilities !== null,
            'token_abilities' => $ctx->tokenAbilities,
            'calling_app' => $ctx->callingApp,
            'app_scopes' => $ctx->appScopes,
            'credential_id' => $ctx->credentialId,
            'on_behalf_of' => $onBehalf,
            'roles' => array_values(array_unique(array_map('strval', is_array($roles) ? $roles : []))),
            'peer_id' => $ctx->peerId,
            'peer_install_id' => $ctx->peerInstallId,
        ];
        $attributes = [
            'core.attr.actor.id' => $id,
            'core.attr.actor.kind' => $kind,
            'core.attr.actor.actorless' => $ctx->isActorless(),
            'core.attr.actor.token_restricted' => $ctx->tokenAbilities !== null,
            'core.attr.actor.roles' => $actor['roles'],
        ];
        if (is_string($ctx->callingApp) && $ctx->callingApp !== '') {
            $attributes['core.attr.actor.calling_app'] = $ctx->callingApp;
        }
        if (is_string($ctx->credentialId) && $ctx->credentialId !== '') {
            $attributes['core.attr.actor.credential_id'] = $ctx->credentialId;
        }
        if ($onBehalf !== null) {
            $attributes['core.attr.actor.on_behalf_of'] = $onBehalf;
        }
        return ['actor' => $actor, 'attributes' => $attributes];
    }
}
