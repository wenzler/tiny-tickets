<?php

declare(strict_types=1);

namespace TinyTickets\Apps;

use TinyTickets\App;
use TinyTickets\Controllers\AccessGrantController;
use TinyTickets\Controllers\AuthController;
use TinyTickets\Controllers\CategoryController;
use TinyTickets\Controllers\ControlController;
use TinyTickets\Controllers\DataAdminController;
use TinyTickets\Controllers\DataChangeController;
use TinyTickets\Controllers\DataListController;
use TinyTickets\Controllers\FederationController;
use TinyTickets\Controllers\GroupController;
use TinyTickets\Controllers\I18nController;
use TinyTickets\Controllers\IdentityFederationController;
use TinyTickets\Controllers\MailAgentController;
use TinyTickets\Controllers\MailAgentSetupController;
use TinyTickets\Controllers\MailQueueController;
use TinyTickets\Controllers\MetaController;
use TinyTickets\Controllers\NotificationController;
use TinyTickets\Controllers\NotificationSettingsController;
use TinyTickets\Controllers\PlatformController;
use TinyTickets\Controllers\ScimController;
use TinyTickets\Controllers\SetupController;
use TinyTickets\Controllers\StandaloneController;
use TinyTickets\Controllers\TenantController;
use TinyTickets\Controllers\TenantDirectoryController;
use TinyTickets\Controllers\TenantQuotaController;
use TinyTickets\Controllers\TenantTransferController;
use TinyTickets\Controllers\UserController;
use TinyTickets\Controllers\UserNotificationController;
use TinyTickets\Controllers\WebhookController;
use TinyTickets\Controllers\WorkspacePluginController;
use TinyTickets\Core\HttpException;
use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Services\I18nCatalogService;
use TinyTickets\Support\Dates;
use TinyTickets\Transformers\GroupTransformer;
use TinyTickets\Transformers\OutboxTransformer;
use TinyTickets\Transformers\TenantTransformer;
use TinyTickets\Transformers\UserTransformer;

/** AppModel handler bindings for the core identity/admin/platform/integration port (#150). */
final class CoreDispatcher
{
    public function __construct(private readonly App $app)
    {
    }

    public function dispatchMethod(string $kind, Request $request, array $params): Response
    {
        $app = $this->app;
        $id = (string) ($params['id'] ?? '');
        $tokenId = (string) ($params['tokenId'] ?? '');
        $listKey = (string) ($params['listKey'] ?? '');
        $locale = (string) ($params['locale'] ?? '');
        $credentialId = (string) ($params['credentialId'] ?? '');
        $endpointId = (string) ($params['endpointId'] ?? '');
        $eventId = (string) ($params['eventId'] ?? '');
        $appId = (string) ($params['id'] ?? '');
        $name = (string) ($params['name'] ?? '');
        $auth = $this->authController();
        $users = $this->userController();
        $groups = $this->groupController();
        $tenants = $this->tenantController();
        $transfer = new TenantTransferController($app->tenantTransferService, $app->auth);
        $directory = $this->directoryController();
        $quotas = new TenantQuotaController($app->tenantQuotas, $app->tenantsRepo, $app->auth);
        $mail = new MailQueueController($app->mailQueueService, $app->auth);
        $agents = new MailAgentController($app->mailAgentService, $app->auth);
        $outbox = new NotificationController($app->outboxRepo, $app->notifications, new OutboxTransformer(), $app->auth, $app->authorization);
        $platform = new PlatformController($app->platformService, $app->auth, $app->appTokens);
        $control = new ControlController($app->tenantService, $app->tenantStorageService, new TenantTransformer(), $app->auth, $app->tenantBackupService);
        $federation = new FederationController($app->federationPeers, $app->externalReferences, $app->auth);
        $webhooks = new WebhookController($app->webhooks, $app->auth);
        $dataAdmin = new DataAdminController($app->dataAdminRegistry, $app->auth, $app->pluginCatalog);
        $lists = new DataListController($app->dataListService, $app->auth);
        $changes = new DataChangeController($app->dataChangeService, $app->auth, $app);
        $categories = new CategoryController($app->categoryService, $app->auth);
        $notifications = new NotificationSettingsController($app->notificationSettingsService, $app->auth);
        $userNotifications = new UserNotificationController($app->userNotificationService, $app->auth);
        $scim = new ScimController($app->scimService, $app->auth);

        return match ($kind) {
            // Users, tokens and contacts.
            'user.browse' => $users->index($request),
            'user.lookup' => $users->lookup($request),
            'user.contact' => $users->contact($request, $params),
            'user.create' => $users->create($request),
            'user.invite' => $users->invite($request, $params),
            'user.update' => $users->update($request, $params),
            'user.deactivate' => $users->deactivate($request, $params),
            'user.tokens' => $users->tokens($request, $params),
            'user.create_token' => $users->createToken($request, $params),
            'user.revoke_token' => $users->revokeToken($request, $params),

            // Teams/groups.
            'group.browse' => $groups->index($request),
            'group.create' => $groups->create($request),
            'group.update' => $groups->update($request, $params),
            'group.deactivate' => $groups->deactivate($request, $params),

            // Access grants.
            'access_grant.browse' => $this->accessGrantController()->index($request),
            'access_grant.create' => $this->accessGrantController()->create($request),
            'access_grant.read' => $this->accessGrantController()->show($request, $params),
            'access_grant.update' => $this->accessGrantController()->update($request, $params),
            'access_grant.delete' => $this->accessGrantController()->delete($request, $params),

            // Tenants, control plane, storage and backups.
            'tenant.browse' => $tenants->index($request),
            'tenant.create' => $tenants->create($request),
            'tenant.create_demo' => $tenants->createDemo($request),
            'tenant.clone' => $transfer->cloneTenant($request),
            'tenant.export' => $transfer->export($request, $params),
            'tenant.import' => $transfer->import($request, $params),
            'tenant.delete' => $tenants->delete($request, $params),
            'tenant.update' => $tenants->update($request, $params),
            'tenant.backup' => $control->backup($request, $params),
            'tenant.restore' => $control->restore($request),
            'tenant.storage' => $control->storage($request, $params),
            'tenant.configure_storage' => $control->configureStorage($request, $params),
            'tenant.test_storage' => $control->testStorage($request, $params),
            'control.tenants' => $control->index($request),
            'control.create_tenant' => $control->create($request),
            'control.update_tenant' => $control->update($request, $params),
            'control.delete_tenant' => $control->delete($request, $params),
            'control.backup_tenant' => $control->backup($request, $params),
            'control.storage' => $control->storage($request, $params),
            'control.configure_storage' => $control->configureStorage($request, $params),
            'control.test_storage' => $control->testStorage($request, $params),
            'quota.show' => $quotas->show($request, $params),
            'quota.save' => $quotas->save($request, $params),

            // Authentication config, directory and quotas.
            'auth_config.show' => $directory->authConfig($request, $params),
            'auth_config.save' => $directory->saveAuthConfig($request, $params),
            'directory.show' => $directory->show($request, $params),
            'directory.save' => $directory->save($request, $params),
            'directory.role_mappings' => $directory->roleMappings($request, $params),
            'directory.backend' => $directory->backend($request, $params),
            'directory.test' => $directory->test($request, $params),
            'directory.sync_groups' => $directory->syncGroups($request, $params),
            'directory.lookup' => $directory->lookup($request),

            // Personal auth/session/MFA/access context.
            'auth.mfa_status' => $auth->mfaStatus($request),
            'auth.mfa_begin' => $auth->mfaBegin($request),
            'auth.mfa_confirm' => $auth->mfaConfirm($request),
            'auth.mfa_disable' => $auth->mfaDisable($request),
            'auth.sessions' => $auth->sessions($request),
            'auth.revoke_session' => $auth->revokeSession($request, $params),
            'auth.revoke_others' => $auth->revokeOtherSessions($request),
            'auth.events' => $auth->events($request),
            'auth.context' => $auth->context($request),
            'auth.access' => $auth->access($request),
            'auth.effective_access' => $auth->effectiveAccess($request),
            'auth.switch_tenant' => $auth->switchTenant($request),

            // Platform overview, apps/plugins, grants, credentials, endpoints.
            'platform.overview' => $platform->overview($request),
            'platform.main_app' => $platform->mainApp($request),
            'platform.update_main_app' => $platform->updateMainApp($request),
            'platform.update_grants' => $platform->updateAppGrants($request, $params),
            'platform.create_credential' => $platform->createAppCredential($request, $params),
            'platform.rotate_credential' => $platform->rotateAppCredential($request, $params),
            'platform.revoke_credential' => $platform->revokeAppCredential($request, $params),
            'platform.create_endpoint' => $platform->createProviderEndpoint($request, $params),
            'platform.update_endpoint' => $platform->updateProviderEndpoint($request, $params),
            'platform.delete_endpoint' => $platform->deleteProviderEndpoint($request, $params),
            'platform.exchange_token' => $platform->exchangeAppToken($request),
            'plugin.index' => $this->pluginController()->index($request),
            'plugin.update' => $this->pluginController()->update($request, $params),

            // Translation catalogs and forms.
            'i18n.browse' => $this->i18nController()->index($request),
            'i18n.update' => $this->i18nController()->update($request, $params),
            'meta.form' => $this->metaController()->form($request, $params),

            // Data administration and categories.
            'data_admin.catalog' => $dataAdmin->catalog($request),
            'data_list.browse' => $lists->index($request),
            'data_list.create' => $lists->create($request),
            'data_list.update' => $lists->update($request, $params),
            'data_list.deactivate' => $lists->deactivate($request, $params),
            'data_change.browse' => $changes->index($request),
            'data_change.log' => $changes->log($request),
            'data_change.approve' => $changes->approve($request, $params),
            'data_change.reject' => $changes->reject($request, $params),
            'category.browse' => $categories->index($request),
            'category.create' => $categories->create($request),
            'category.update' => $categories->update($request, $params),
            'category.deactivate' => $categories->deactivate($request, $params),

            // Mail accounts and agents.
            'mail_account.browse' => $mail->index($request),
            'mail_account.create' => $mail->create($request),
            'mail_account.update' => $mail->update($request, $params),
            'mail_account.export' => $mail->export($request),
            'mail_account.import' => $mail->import($request),
            'mail_agent.agents' => $agents->agents($request),
            'mail_agent.setup' => (new MailAgentSetupController($app->mailAgentSetupService, $app->auth))->show($request),
            'mail_agent.queues' => $agents->queues($request),
            'mail_agent.lease' => $agents->lease($request),
            'mail_agent.ack' => $agents->ack($request, $params),
            'mail_agent.fail' => $agents->fail($request, $params),
            'mail_agent.bounce' => $agents->bounce($request),
            'mail_agent.heartbeat' => $agents->heartbeat($request),
            'mail_agent.inbound' => $agents->inbound($request),

            // Outbox, notification bindings and personal notifications.
            'outbox.browse' => $outbox->index($request),
            'outbox.retry' => $outbox->retry($request, $params),
            'notification_settings.show' => $notifications->show($request),
            'notification_settings.update' => $notifications->update($request),
            'user_notification.browse' => $userNotifications->index($request),
            'user_notification.read_all' => $userNotifications->markAllRead($request),
            'user_notification.read' => $userNotifications->markRead($request, $params),

            // Webhooks and events.
            'webhook.overview' => $webhooks->overview($request),
            'webhook.subscriptions' => $webhooks->subscriptions($request),
            'webhook.create' => $webhooks->createSubscription($request),
            'webhook.show' => $webhooks->showSubscription($request, $params),
            'webhook.update' => $webhooks->updateSubscription($request, $params),
            'webhook.delete' => $webhooks->deleteSubscription($request, $params),
            'webhook.test' => $webhooks->testSubscription($request, $params),
            'webhook.deliveries' => $webhooks->deliveries($request),
            'webhook.retry' => $webhooks->retryDelivery($request, $params),
            'webhook.events' => $webhooks->events($request),
            'webhook.replay' => $webhooks->replayEvent($request, $params),

            // SCIM.
            'scim.users' => $scim->listUsers($request),
            'scim.create_user' => $scim->createUser($request),
            'scim.get_user' => $scim->getUser($request, $params),
            'scim.replace_user' => $scim->replaceUser($request, $params),
            'scim.patch_user' => $scim->patchUser($request, $params),
            'scim.delete_user' => $scim->deleteUser($request, $params),
            'scim.groups' => $scim->listGroups($request),
            'scim.create_group' => $scim->createGroup($request),
            'scim.get_group' => $scim->getGroup($request, $params),
            'scim.replace_group' => $scim->replaceGroup($request, $params),
            'scim.patch_group' => $scim->patchGroup($request, $params),
            'scim.delete_group' => $scim->deleteGroup($request, $params),

            // Federation peers and external references.
            'federation.identity' => $federation->identity($request),
            'federation.peers' => $federation->peers($request),
            'federation.create_peer' => $federation->createPeer($request),
            'federation.show_peer' => $federation->showPeer($request, $params),
            'federation.update_peer' => $federation->updatePeer($request, $params),
            'federation.delete_peer' => $federation->deletePeer($request, $params),
            'federation.handshake' => $federation->handshakePeer($request, $params),
            'federation.rotate_credential' => $federation->rotateCredential($request, $params),
            'federation.revoke_credential' => $federation->revokeCredential($request, $params),
            'federation.call_peer' => $federation->callPeer($request, $params),
            'external_reference.browse' => $federation->references($request),
            'external_reference.create' => $federation->createReference($request),
            'external_reference.read' => $federation->showReference($request, $params),
            'external_reference.delete' => $federation->deleteReference($request, $params),
            'external_reference.refresh' => $federation->refreshReference($request, $params),

            default => throw new \RuntimeException('Unknown core AppModel method: ' . $kind),
        };
    }

    public function dispatchExplicit(string $id, Request $request, array $params): Response
    {
        $app = $this->app;
        $auth = $this->authController();
        if (str_starts_with($id, 'provider_operation_') || str_starts_with($id, 'app_operation_')) {
            return str_starts_with($id, 'provider_operation_')
                ? $app->providerOperationController->dispatchVersioned($request, $params)
                : $app->providerOperationController->dispatch($request, $params);
        }
        $standalone = new StandaloneController($app->standaloneDeployments, $app->standaloneAuth, $app->tenantResolver);
        return match ($id) {
            'health' => Response::json(['data' => [
                'status' => 'ok',
                'app' => $app->itsm->appName(),
                'version' => $app->itsm->appVersion(),
                'time' => Dates::now(),
                'storage' => $app->storageCapabilities->toArray(),
                'ha' => $app->haRuntime->healthSummary(),
            ]]),
            'health_live' => Response::json(['data' => $app->haRuntime->liveness()]),
            'health_ready' => (static function () use ($app): Response {
                $readiness = $app->haRuntime->readiness();
                return Response::json(['data' => $readiness], !empty($readiness['ready']) ? 200 : 503);
            })(),
            'setup_status' => $this->setupController()->status($request),
            'setup_complete' => $this->setupController()->complete($request),
            'auth_session' => $auth->session($request),
            'auth_tenants' => $auth->publicTenants($request),
            'auth_login' => $auth->login($request),
            'auth_logout' => $auth->logout($request),
            'auth_forgot' => $auth->forgotPassword($request),
            'auth_reset', 'auth_invite' => $auth->resetPassword($request),
            'auth_mfa_verify' => $auth->mfaVerify($request),
            'auth_oidc_start' => $auth->oidcStart($request),
            'auth_oidc_callback' => $auth->oidcCallback($request),
            'identity_providers' => (new IdentityFederationController($app->identityFederation, $app->tenantResolver))->providers($request),
            'identity_exchange' => (new IdentityFederationController($app->identityFederation, $app->tenantResolver))->exchange($request),
            'standalone_bootstrap' => $standalone->bootstrap($request, $params),
            'standalone_health' => $standalone->health($request, $params),
            'standalone_start' => $standalone->authStart($request),
            'standalone_token' => $standalone->authToken($request),
            'standalone_refresh' => $standalone->authRefresh($request),
            'standalone_revoke' => $standalone->authRevoke($request),
            'app_token_client_credentials' => (new PlatformController($app->platformService, $app->auth, $app->appTokens))->clientCredentialsToken($request),
            'provider_handshake' => $app->providerOperationController->handshake($request, $params),
            default => throw new HttpException(404, 'endpoint_not_found', 'Unknown core AppModel route: ' . $id),
        };
    }

    private function authController(): AuthController
    {
        $app = $this->app;
        return new AuthController(
            $app->auth,
            $app->setup,
            $app->tenantService,
            $app->metaService,
            new UserTransformer($app->itsm),
            new TenantTransformer(),
            $app->session,
            $app->storageCapabilities,
            $app->workspacePlugins,
            $app->pluginCatalog,
            $app->authorization,
            $app->tenantResolver,
            $app->store,
            $app->authSecurity,
            $app->oidc,
            $app->standaloneAuth,
            $app->effectiveAccess,
        );
    }

    private function setupController(): SetupController
    {
        $app = $this->app;
        return new SetupController($app->setup, $app->auth, $app->session, new UserTransformer($app->itsm), new TenantTransformer(), $app->demoSeeder);
    }

    private function userController(): UserController
    {
        $app = $this->app;
        return new UserController($app->userService, $app->groupsRepo, new UserTransformer($app->itsm), $app->auth, $app->authSecurity, $app->fieldAccess);
    }

    private function groupController(): GroupController
    {
        $app = $this->app;
        return new GroupController($app->groupService, $app->usersRepo, new GroupTransformer($app->itsm), $app->auth, $app->groupsRepo);
    }

    private function tenantController(): TenantController
    {
        $app = $this->app;
        return new TenantController($app->tenantService, new TenantTransformer(), $app->auth, $app->demoSeeder);
    }

    private function directoryController(): TenantDirectoryController
    {
        $app = $this->app;
        return new TenantDirectoryController($app->directoryService, $app->userDirectories, $app->tenantsRepo, $app->auth, $app->directoryProvisioning, $app->authSecurity);
    }

    private function accessGrantController(): AccessGrantController
    {
        return new AccessGrantController($this->app->accessGrants, $this->app->auth);
    }

    private function pluginController(): WorkspacePluginController
    {
        return new WorkspacePluginController($this->app->workspacePlugins, $this->app->auth);
    }

    private function metaController(): MetaController
    {
        $app = $this->app;
        return new MetaController($app->auth, $app->setup, $app->forms);
    }

    private function i18nController(): I18nController
    {
        return new I18nController(new I18nCatalogService(null, $this->app->authorization), $this->app->auth);
    }
}
