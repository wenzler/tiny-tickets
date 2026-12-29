<?php

declare(strict_types=1);

namespace TinyTickets\Services;

/**
 * Central description of route authentication mode and core authorization
 * metadata. Module route registration remains the source of truth for active
 * paths (bin/openapi.php scans it and fails on drift); this catalog maps each
 * method/path pair to its owning policy object type and operations where the
 * route delegates to a core policy, or records an explicit public/auth/dynamic
 * classification so route coverage can be audited automatically.
 */
final class RoutePolicyCatalog
{
    private const PUBLIC_ROUTES = [
        'GET /api/health',
        'GET /api/health/live',
        'GET /api/health/ready',
        'GET /api/setup/status',
        'POST /api/setup/complete',
        'GET /api/auth/session',
        'GET /api/auth/tenants',
        'POST /api/auth/login',
        'POST /api/auth/password/forgot',
        'POST /api/auth/password/reset',
        'POST /api/auth/invite/accept',
        'POST /api/auth/mfa/verify',
        'GET /api/auth/oidc/start',
        'GET /api/auth/oidc/callback',
        'GET /api/standalone/apps/{appId}/bootstrap',
        'GET /api/standalone/apps/{appId}/health',
        'GET /api/auth/standalone/start',
        'POST /api/auth/standalone/token',
        'POST /api/auth/standalone/refresh',
        'POST /api/auth/standalone/revoke',
        'GET /api/auth/identity/providers',
        'POST /api/auth/identity/exchange',
        'GET /api/meta/forms/{name}',
        'POST /api/platform/app-tokens/client-credentials',
    ];

    private const PUBLIC_PRIVACY_PREFIXES = [
        '/api/privacy/unsubscribe',
        '/api/privacy/request-options',
        '/api/privacy/requests',
        '/api/privacy/requests/status',
        '/api/privacy/requests/verify',
        '/api/privacy/requests/export',
    ];

    private const AUTH_ROUTES = [
        'GET /api/auth/context',
        'GET /api/auth/access',
        'GET /api/auth/effective-access',
        'POST /api/auth/logout',
        'GET /api/auth/mfa/status',
        'POST /api/auth/mfa/begin',
        'POST /api/auth/mfa/confirm',
        'POST /api/auth/mfa/disable',
        'GET /api/auth/sessions',
        'POST /api/auth/sessions/revoke-others',
        'DELETE /api/auth/sessions/{id}',
    ];

    public function __construct(
        private readonly AuthorizationPolicyRegistry $registry,
        private readonly ?AppModelRouteCompiler $appModels = null,
    ) {
    }

    /**
     * @return array{
     *   mode:string, security:array<int, array<string, array<int, string>>>,
     *   appScopes:string[], description:string, coverage:string, coverageNote:string
     * }
     */
    public function auth(string $method, string $path): array
    {
        $method = strtoupper($method);
        $key = $method . ' ' . $path;
        if (in_array($key, self::PUBLIC_ROUTES, true)) {
            return $this->authEntry('public', [], [], 'Public setup, health, login, form metadata or client-credentials endpoint.', 'public', 'Unauthenticated by contract.');
        }
        foreach (self::PUBLIC_PRIVACY_PREFIXES as $prefix) {
            if ($path === $prefix || str_starts_with($path, $prefix . '/')) {
                return $this->authEntry('public', [], [], 'Public trust-centre or signed-token privacy endpoint.', 'public', 'Signed-token or public intake route.');
            }
        }
        if (preg_match('#^/api/feedback/\{[^/]+\}$#', $path) === 1 && $method === 'POST') {
            return $this->authEntry('public', [], [], 'Public closure feedback link endpoint.', 'public', 'Signed feedback token route.');
        }
        if (str_starts_with($path, '/api/public/knowledge-feedback/')) {
            return $this->authEntry('public', [], [], 'Public tokenised knowledge article helpfulness feedback endpoint.', 'public', 'Signed knowledge feedback token route.');
        }
        if (in_array($key, self::AUTH_ROUTES, true)) {
            return $this->authEntry('bearer-or-session', [['bearerAuth' => []], ['cookieAuth' => []]], [], 'Authentication bootstrap/context endpoint for interactive or bearer actors.', 'auth', 'Authenticated actor context; no object-level operation.');
        }
        if (str_starts_with($path, '/api/provider/')) {
            return $this->authEntry(
                'delegated-app-bearer',
                [['bearerAuth' => []]],
                [],
                'Versioned provider API v1 delegated app token (ttapp_...) for a declared provider operation; peer-bound tokens also carry install-peer trust claims.',
                'policy',
                'ProviderOperationController enforces API version negotiation, delegated token audience, peer trust/scope ceiling, plugin enablement, tenant grants, actorless operation metadata and gateway idempotency.'
            );
        }
        if (str_starts_with($path, '/api/apps/')) {
            return $this->authEntry(
                'delegated-app-bearer',
                [['bearerAuth' => []]],
                [],
                'Delegated app token (ttapp_...) for a declared provider operation; operation metadata defines scopes, actorless allowance and HTTP method.',
                'policy',
                'ProviderOperationDispatcher checks audience, plugin enablement, tenant grant, token scope subset, actorless operation metadata and actor permissions.'
            );
        }
        if (str_starts_with($path, '/api/tiny-tickets/v1/portal')) {
            $scopesByPath = [
                '/overview' => [], '/categories' => ['service_catalog:read'], '/cis' => ['cmdb:reference'],
                '/catalogue' => ['service_catalog:read'], '/requests' => ['service_requests:read'],
                '/incidents' => ['incidents:read'], '/feedback' => ['feedback:read'], '/approvals' => ['approvals:read'],
                '/help' => ['knowledge:read'],
            ];
            $scopes = [];
            $tail = substr($path, strlen('/api/tiny-tickets/v1/portal'));
            foreach ($scopesByPath as $prefix => $required) {
                if ($tail === $prefix || str_starts_with($tail, $prefix . '/')) {
                    $scopes = $required;
                    break;
                }
            }
            if ($method === 'POST' && str_starts_with($tail, '/requests')) {
                $scopes = str_contains($tail, '/action') || str_contains($tail, '/messages')
                    ? ['service_requests:write']
                    : ['service_catalog:read', 'service_requests:write'];
            } elseif ($method === 'POST' && str_starts_with($tail, '/incidents')) {
                $scopes = ['incidents:write'];
            } elseif ($method === 'POST' && str_starts_with($tail, '/approvals')) {
                $scopes = ['approvals:write'];
            }
            return $this->authEntry(
                'delegated-app-bearer',
                [['bearerAuth' => []]],
                $scopes,
                'Delegated app token (ttapp_...) or API-only tenant actor bearer token with tenant grant scopes and actor permissions.',
                'policy',
                'Delegated app call checks core_app_call and then actor permissions.'
            );
        }
        if (str_starts_with($path, '/api/scim/')) {
            return $this->authEntry('bearer', [['bearerAuth' => []]], [], 'Tenant-scoped API token for a SCIM provisioner service account (core:scim.provision).', 'policy', 'API-only provisioner token bound to one tenant.');
        }
        if (str_starts_with($path, '/api/agent/mail') || str_starts_with($path, '/api/mail-agents') || str_starts_with($path, '/api/mail-agent/setup')) {
            return $this->authEntry('bearer', [['bearerAuth' => []]], [], 'Bearer API token for an API-only service account or admin token with the required mail-agent/admin role.', 'policy', 'API-only service actor bearer token.');
        }
        if (str_starts_with($path, '/api/sale-sail/agent') || str_starts_with($path, '/api/sale-sail/inbound')) {
            return $this->authEntry('bearer', [['bearerAuth' => []]], [], 'Bearer API token for an API-only Sale Sail mail/inbound service account.', 'policy', 'API-only service actor bearer token.');
        }
        if ($method === 'POST' && str_starts_with($path, '/api/skywriter/provider/')) {
            return $this->authEntry(
                'delegated-app-bearer',
                [['bearerAuth' => []]],
                [],
                'Short-lived actorless Skywriter provider callback token (ttapp_...) issued by core client credentials for the declared provider callback operation.',
                'policy',
                'ProviderOperationController and AppGrantService enforce token audience, actorless declaration, current tenant grants, scope subset, plugin enablement, payload limits and idempotency.'
            );
        }
        return $this->authEntry(
            'bearer-or-session',
            [['bearerAuth' => []], ['cookieAuth' => []]],
            [],
            'Session cookie plus X-CSRF-Token for browser mutations, or Authorization: Bearer tt_... API token (API-only service/bot accounts use bearer tokens only).',
            'policy',
            'Actor capability/scope/object policy decision in the service layer.'
        );
    }

    /** @return array{mode:string,security:array<int, array<string, array<int, string>>>,appScopes:string[],description:string,coverage:string,coverageNote:string} */
    private function authEntry(string $mode, array $security, array $scopes, string $description, string $coverage, string $note): array
    {
        return ['mode' => $mode, 'security' => $security, 'appScopes' => $scopes, 'description' => $description, 'coverage' => $coverage, 'coverageNote' => $note];
    }

    public function objectType(string $method, string $path): ?string
    {
        $method = strtoupper($method);
        if (str_starts_with($path, '/api/attachments')) {
            return null;
        }
        if (str_starts_with($path, '/api/health') || str_starts_with($path, '/api/meta/')) {
            return null;
        }
        if (str_starts_with($path, '/api/standalone/') || str_starts_with($path, '/api/auth/standalone/') || str_starts_with($path, '/api/auth/identity/')) {
            return null;
        }
        if (str_starts_with($path, '/api/public/knowledge-feedback/')) {
            return null;
        }
        if (in_array($method . ' ' . $path, self::AUTH_ROUTES, true)) {
            return null;
        }

        $types = $this->registry->objectTypes();
        $has = static fn (string $type): bool => isset($types[$type]);
        $pick = static function (array $candidates) use ($has): ?string {
            foreach ($candidates as $candidate) {
                if ($has($candidate)) {
                    return $candidate;
                }
            }
            return null;
        };

        $candidates = [];
        if (str_starts_with($path, '/api/scim/')) {
            $candidates = ['core_scim'];
        } elseif (str_starts_with($path, '/api/me/notifications')) {
            $candidates = ['core_user_notification'];
        } elseif (str_starts_with($path, '/api/auth/events')) {
            $candidates = ['core_security_audit'];
        } elseif (preg_match('#^/api/tenants/\{[^/]+\}/quotas$#', $path) === 1) {
            $candidates = ['core_quota'];
        } elseif (preg_match('#^/api/tenants/\{[^/]+\}/auth-config$#', $path) === 1) {
            $candidates = ['core_directory'];
        } elseif (str_starts_with($path, '/api/tickets')) {
            $candidates = [str_contains($path, '/major-incident') ? 'major_incident' : 'incident'];
        } elseif (str_starts_with($path, '/api/approvals')) {
            $candidates = ['approval'];
        } elseif (str_starts_with($path, '/api/tasks')) {
            $candidates = ['task'];
        } elseif (str_starts_with($path, '/api/service-requests')) {
            $candidates = ['service_request'];
        } elseif (str_starts_with($path, '/api/changes')) {
            $candidates = ['change'];
        } elseif (str_starts_with($path, '/api/change-templates')) {
            $candidates = ['change_template'];
        } elseif (str_starts_with($path, '/api/change-calendar')) {
            $candidates = ['change_calendar_window'];
        } elseif (str_starts_with($path, '/api/releases')) {
            $candidates = ['release'];
        } elseif (str_starts_with($path, '/api/problems')) {
            $candidates = ['problem'];
        } elseif (str_starts_with($path, '/api/knowledge')) {
            $candidates = ['knowledge_article'];
        } elseif (str_starts_with($path, '/api/customers/organisations')) {
            $candidates = ['customer_organisation'];
        } elseif (str_starts_with($path, '/api/customers/contacts')) {
            $candidates = ['customer_contact'];
        } elseif (str_starts_with($path, '/api/customers/sites')) {
            $candidates = ['customer_site'];
        } elseif (str_starts_with($path, '/api/customers/contracts')) {
            $candidates = ['contract'];
        } elseif (str_starts_with($path, '/api/customers')) {
            $candidates = ['customer_organisation'];
        } elseif (str_starts_with($path, '/api/assets') || str_starts_with($path, '/api/services')) {
            $candidates = ['asset'];
        } elseif (str_starts_with($path, '/api/feedback')) {
            $candidates = ['feedback'];
        } elseif (str_starts_with($path, '/api/pirs')) {
            $candidates = ['pir'];
        } elseif (str_starts_with($path, '/api/improvement-actions')) {
            $candidates = ['improvement_action'];
        } elseif (str_starts_with($path, '/api/views')) {
            $candidates = ['saved_view'];
        } elseif (str_starts_with($path, '/api/sprints')) {
            $candidates = ['sprint'];
        } elseif (str_starts_with($path, '/api/work-items')) {
            $candidates = ['work_item'];
        } elseif (str_starts_with($path, '/api/projects')) {
            if (str_contains($path, '/prince2/products')) {
                $candidates = ['prince2_product'];
            } elseif (str_contains($path, '/prince2/registers')) {
                $candidates = ['prince2_register'];
            } elseif (str_contains($path, '/prince2/decisions')) {
                $candidates = ['prince2_decision'];
            } elseif (str_contains($path, '/prince2')) {
                $candidates = ['prince2_governance'];
            } elseif (str_contains($path, '/standup/order')) {
                $candidates = ['standup'];
            } elseif (str_contains($path, '/standup/session')) {
                $candidates = ['standup_session', 'standup'];
            } elseif (str_contains($path, '/standup')) {
                $candidates = ['standup'];
            } elseif (str_contains($path, '/ceremonies/records')) {
                $candidates = ['ceremony_record', 'ceremony'];
            } elseif (str_contains($path, '/ceremonies')) {
                $candidates = ['ceremony'];
            } elseif (str_contains($path, '/sprints')) {
                $candidates = ['sprint'];
            } elseif (str_contains($path, '/work-items')) {
                $candidates = ['work_item'];
            } elseif (str_contains($path, '/access')) {
                $candidates = ['project_access_preview'];
            } elseif (str_contains($path, '/roadmap')) {
                $candidates = ['portfolio_roadmap', 'project'];
            } elseif (str_contains($path, '/report')) {
                $candidates = ['portfolio_report', 'project'];
            } else {
                $candidates = ['project'];
            }
        } elseif (str_starts_with($path, '/api/reports/subscriptions') || str_starts_with($path, '/api/reports/runs')) {
            $candidates = ['report_subscription'];
        } elseif (str_starts_with($path, '/api/operations') || str_starts_with($path, '/api/reports')) {
            $candidates = ['report'];
        } elseif (str_starts_with($path, '/api/governance/compliance/assessments')) {
            $candidates = ['governance_compliance_assessment'];
        } elseif (str_starts_with($path, '/api/governance/compliance/findings')) {
            $candidates = ['governance_compliance_finding'];
        } elseif (str_starts_with($path, '/api/governance/compliance/obligations')) {
            $candidates = ['governance_compliance_obligation'];
        } elseif (str_starts_with($path, '/api/governance/compliance/schedules')) {
            $candidates = ['governance_compliance_schedule'];
        } elseif (str_starts_with($path, '/api/governance/compliance/templates')) {
            $candidates = ['governance_compliance_template'];
        } elseif (str_starts_with($path, '/api/governance/compliance/services')) {
            $candidates = ['governance_service_dossier'];
        } elseif (str_starts_with($path, '/api/governance/compliance/evidence')) {
            $candidates = ['governance_evidence'];
        } elseif (str_starts_with($path, '/api/governance/compliance/audit')) {
            $candidates = ['governance_compliance_audit'];
        } elseif (str_starts_with($path, '/api/governance/compliance')) {
            $candidates = ['governance_compliance'];
        } elseif (str_starts_with($path, '/api/governance/lifecycle/policies')) {
            $candidates = ['governance_lifecycle_policy'];
        } elseif (str_starts_with($path, '/api/governance/lifecycle/approvals')) {
            $candidates = ['governance_lifecycle_approval'];
        } elseif (str_starts_with($path, '/api/governance/lifecycle/holds')) {
            $candidates = ['governance_lifecycle_hold'];
        } elseif (str_starts_with($path, '/api/governance/lifecycle/stage1')) {
            $candidates = ['governance_lifecycle_stage1'];
        } elseif (str_starts_with($path, '/api/governance/lifecycle/stage2')) {
            $candidates = ['governance_lifecycle_stage2'];
        } elseif (str_starts_with($path, '/api/governance/lifecycle/run')) {
            $candidates = ['governance_lifecycle_run'];
        } elseif (str_starts_with($path, '/api/governance/lifecycle')) {
            $candidates = ['governance_lifecycle'];
        } elseif (str_starts_with($path, '/api/governance/privacy')) {
            $candidates = ['governance_privacy_request'];
        } elseif (str_starts_with($path, '/api/governance/audit')) {
            $candidates = ['governance_audit_ledger'];
        } elseif (str_starts_with($path, '/api/governance')) {
            $candidates = ['governance_lifecycle'];
        } elseif (str_starts_with($path, '/api/drawer')) {
            if (str_contains($path, '/nodes')) {
                $candidates = ['drawer_node'];
            } elseif (str_contains($path, '/files')) {
                $candidates = ['drawer_file'];
            } elseif (str_contains($path, '/comments')) {
                $candidates = ['drawer_comment'];
            } elseif (str_contains($path, '/manifests')) {
                $candidates = ['drawer_manifest'];
            } elseif (str_contains($path, '/connectors')) {
                $candidates = ['drawer_connector'];
            } elseif (str_contains($path, '/archive')) {
                $candidates = ['drawer_archive_package'];
            } else {
                $candidates = ['drawer'];
            }
        } elseif (str_starts_with($path, '/api/skywriter')) {
            if (str_starts_with($path, '/api/skywriter/alert-rules')) {
                $candidates = ['skywriter_alert_rule'];
            } elseif (str_starts_with($path, '/api/skywriter/alerts')) {
                $candidates = ['skywriter_alert'];
            } elseif (str_starts_with($path, '/api/skywriter/health')) {
                $candidates = ['skywriter_health'];
            } elseif (str_starts_with($path, '/api/skywriter/backup-policies')) {
                $candidates = ['skywriter_backup_policy'];
            } elseif (str_starts_with($path, '/api/skywriter/replication-policies')) {
                $candidates = ['skywriter_replication_policy'];
            } elseif (str_starts_with($path, '/api/skywriter/restore-points')) {
                $candidates = ['skywriter_restore_point'];
            } elseif (str_starts_with($path, '/api/skywriter/recovery-plans')) {
                $candidates = ['skywriter_recovery_plan'];
            } elseif (str_starts_with($path, '/api/skywriter/recovery-runs')) {
                $candidates = ['skywriter_recovery_run'];
            } elseif (str_starts_with($path, '/api/skywriter/rollouts') || str_contains($path, '/rollouts')) {
                $candidates = ['skywriter_rollout'];
            } elseif (str_starts_with($path, '/api/skywriter/healing-actions')) {
                $candidates = ['skywriter_healing_action'];
            } elseif (str_starts_with($path, '/api/skywriter/healing') || str_starts_with($path, '/api/skywriter/healing-policies')) {
                $candidates = ['skywriter_healing_policy'];
            } elseif (str_starts_with($path, '/api/skywriter/control-plane')) {
                $candidates = ['skywriter_control_plane'];
            } elseif (str_starts_with($path, '/api/skywriter/enrollments')) {
                $candidates = ['skywriter_enrollment'];
            } elseif (str_starts_with($path, '/api/skywriter/identity-credentials')) {
                $candidates = ['skywriter_identity_credential'];
            } elseif (str_starts_with($path, '/api/skywriter/console-signing-key')) {
                $candidates = ['skywriter_console_signing_key'];
            } elseif (str_starts_with($path, '/api/skywriter/production-readiness')) {
                $candidates = ['skywriter_production_readiness'];
            } elseif (str_starts_with($path, '/api/skywriter/cmdb-links')) {
                $candidates = ['skywriter_cmdb_link'];
            } elseif ((str_starts_with($path, '/api/skywriter/hosts') || str_starts_with($path, '/api/skywriter/virtual-machines')) && (str_contains($path, '/cmdb-link') || str_contains($path, '/cmdb-reconcile'))) {
                $candidates = ['skywriter_cmdb_link'];
            } elseif ((str_starts_with($path, '/api/skywriter/site-cells') || str_starts_with($path, '/api/skywriter/hosts')) && (str_contains($path, '/rotate-credential') || str_contains($path, '/revoke-credential'))) {
                $candidates = ['skywriter_identity_credential'];
            } elseif (str_starts_with($path, '/api/skywriter/site-cells')) {
                $candidates = ['skywriter_site_cell'];
            } elseif (str_starts_with($path, '/api/skywriter/sites') && str_contains($path, '/snapshots')) {
                $candidates = ['skywriter_site_snapshot'];
            } elseif (str_starts_with($path, '/api/skywriter/sites')) {
                $candidates = ['skywriter_site'];
            } elseif (str_starts_with($path, '/api/skywriter/clusters')) {
                $candidates = ['skywriter_cluster'];
            } elseif (str_starts_with($path, '/api/skywriter/hosts')) {
                $candidates = ['skywriter_kvm_host'];
            } elseif (str_starts_with($path, '/api/skywriter/host-images')) {
                $candidates = ['skywriter_host_image'];
            } elseif (str_starts_with($path, '/api/skywriter/host-configs')) {
                $candidates = ['skywriter_host_config'];
            } elseif (str_starts_with($path, '/api/skywriter/storage-clusters')) {
                $candidates = ['skywriter_storage_cluster'];
            } elseif (str_starts_with($path, '/api/skywriter/storage-pools')) {
                $candidates = ['skywriter_storage_pool'];
            } elseif (str_starts_with($path, '/api/skywriter/fabric-profiles')) {
                $candidates = ['skywriter_fabric_profile'];
            } elseif (str_starts_with($path, '/api/skywriter/networks')) {
                $candidates = ['skywriter_network'];
            } elseif (str_starts_with($path, '/api/skywriter/subnets')) {
                $candidates = ['skywriter_subnet'];
            } elseif (str_starts_with($path, '/api/skywriter/volumes')) {
                $candidates = ['skywriter_volume'];
            } elseif (str_starts_with($path, '/api/skywriter/snapshots')) {
                $candidates = ['skywriter_snapshot'];
            } elseif (str_starts_with($path, '/api/skywriter/quotas')) {
                $candidates = ['skywriter_quota'];
            } elseif (str_starts_with($path, '/api/skywriter/ip-allocations')) {
                $candidates = ['skywriter_ip_allocation'];
            } elseif (str_starts_with($path, '/api/skywriter/network-acls')) {
                $candidates = ['skywriter_network_acl'];
            } elseif (str_starts_with($path, '/api/skywriter/vm-specs')) {
                $candidates = ['skywriter_vm_spec'];
            } elseif (str_starts_with($path, '/api/skywriter/vm-pools')) {
                $candidates = ['skywriter_vm_pool'];
            } elseif (str_starts_with($path, '/api/skywriter/virtual-machines')) {
                $candidates = ['skywriter_virtual_machine'];
            } elseif (str_starts_with($path, '/api/skywriter/templates')) {
                $candidates = ['skywriter_template'];
            } elseif (str_starts_with($path, '/api/skywriter/isos')) {
                $candidates = ['skywriter_iso'];
            } elseif (str_starts_with($path, '/api/skywriter/guest-images')) {
                $candidates = ['skywriter_guest_image'];
            } elseif (str_starts_with($path, '/api/skywriter/cloud-init/preview')) {
                $candidates = ['skywriter_guest_image'];
            } elseif (str_starts_with($path, '/api/skywriter/console-sessions')) {
                $candidates = ['skywriter_console_session'];
            } elseif (str_starts_with($path, '/api/skywriter/leases')) {
                $candidates = ['skywriter_lease'];
            } elseif (str_starts_with($path, '/api/skywriter/secret-refs')) {
                $candidates = ['skywriter_secret_ref'];
            } elseif (str_starts_with($path, '/api/skywriter/rate-cards')) {
                $candidates = ['skywriter_rate_card'];
            } elseif (str_starts_with($path, '/api/skywriter/billing-accounts')) {
                $candidates = ['skywriter_billing_account'];
            } elseif (str_starts_with($path, '/api/skywriter/invoice-drafts')) {
                $candidates = ['skywriter_invoice_draft'];
            } elseif (str_starts_with($path, '/api/skywriter/billing/showback')) {
                $candidates = ['skywriter_billing_report'];
            } elseif (str_starts_with($path, '/api/skywriter/usage')) {
                $candidates = ['skywriter_usage'];
            } elseif (str_starts_with($path, '/api/skywriter/operations')) {
                $candidates = ['skywriter_operation'];
            } elseif (str_starts_with($path, '/api/skywriter/plans')) {
                $candidates = ['skywriter_plan'];
            } elseif (str_starts_with($path, '/api/skywriter/observations')) {
                $candidates = ['skywriter_observation'];
            } elseif (str_starts_with($path, '/api/skywriter/audit-log')) {
                $candidates = ['skywriter_audit_log'];
            } elseif (str_starts_with($path, '/api/skywriter/settings')) {
                $candidates = ['skywriter_settings'];
            } elseif (str_starts_with($path, '/api/skywriter/provider')) {
                $candidates = ['skywriter_provider'];
            } else {
                $candidates = ['skywriter'];
            }
        } elseif (str_starts_with($path, '/api/sale-sail')) {
            $map = [
                '/leads' => 'sale_sail_lead', '/opportunities' => 'sale_sail_opportunity', '/offers' => 'sale_sail_offer',
                '/companies' => 'sale_sail_company', '/contacts' => 'sale_sail_contact', '/activities' => 'sale_sail_activity',
                '/campaigns' => 'sale_sail_campaign', '/reports' => 'sale_sail_report', '/cold-calling' => 'sale_sail_cold_calling_queue',
                '/onboarding' => 'sale_sail_onboarding_task', '/agent' => 'sale_sail_mail_agent', '/inbound' => 'sale_sail_inbound',
            ];
            $matched = false;
            foreach ($map as $needle => $type) {
                if (str_starts_with($path, '/api/sale-sail' . $needle)) {
                    $candidates = [$type];
                    $matched = true;
                    break;
                }
            }
            if (!$matched && str_starts_with($path, '/api/sale-sail/mail')) {
                if (str_contains($path, '/messages')) {
                    $candidates = ['sale_sail_mail_message'];
                } elseif (str_contains($path, '/attachments')) {
                    $candidates = ['sale_sail_mail_attachment'];
                } elseif (str_contains($path, '/settings')) {
                    $candidates = ['sale_sail_mail_settings'];
                } else {
                    $candidates = ['sale_sail_mail_thread'];
                }
            } elseif (!$matched) {
                $candidates = ['sale_sail'];
            }
        } elseif (str_starts_with($path, '/api/plaza')) {
            if (str_contains($path, '/products')) {
                $candidates = ['work_plaza_product'];
            } elseif (str_contains($path, '/requests')) {
                $candidates = ['work_plaza_request'];
            } elseif (str_contains($path, '/incidents')) {
                $candidates = ['work_plaza_incident'];
            } elseif (str_contains($path, '/approvals')) {
                $candidates = ['work_plaza_approval'];
            } elseif (str_contains($path, '/feedback')) {
                $candidates = ['work_plaza_feedback'];
            } elseif (str_contains($path, '/help')) {
                $candidates = ['work_plaza_help'];
            } elseif (str_contains($path, '/categories')) {
                $candidates = ['work_plaza_category'];
            } elseif (str_contains($path, '/admin')) {
                $candidates = ['work_plaza_admin'];
            } elseif (str_contains($path, '/catalogue') || str_contains($path, '/offerings')) {
                $candidates = ['work_plaza_offering'];
            } else {
                $candidates = ['work_plaza_overview'];
            }
        } elseif (str_starts_with($path, '/api/data-admin')) {
            $candidates = ['data_admin_catalog'];
        } elseif (str_starts_with($path, '/api/data-changes')) {
            $candidates = ['data_admin_change'];
        } elseif (str_starts_with($path, '/api/data-management-log')) {
            $candidates = ['data_admin_audit'];
        } elseif (str_starts_with($path, '/api/lists')) {
            $candidates = ['data_admin_option_list'];
        } elseif (str_starts_with($path, '/api/access-grants')) {
            $candidates = ['core_access_grant'];
        } elseif (str_starts_with($path, '/api/admin/i18n')) {
            $candidates = ['core_i18n'];
        } elseif (str_starts_with($path, '/api/control')) {
            $candidates = ['core_tenant'];
        } elseif (str_starts_with($path, '/api/setup')) {
            $candidates = ['core_setup'];
        } elseif (str_starts_with($path, '/api/auth/switch-tenant')) {
            $candidates = ['core_tenant'];
        } elseif (str_starts_with($path, '/api/platform/apps/') && str_contains($path, '/grants')) {
            $candidates = ['core_app_grant'];
        } elseif (str_starts_with($path, '/api/platform/apps/') && str_contains($path, '/credentials')) {
            $candidates = ['core_app_credential'];
        } elseif (str_starts_with($path, '/api/federation/peers') || $path === '/api/federation/identity') {
            $candidates = ['core_federation_peer'];
        } elseif (str_starts_with($path, '/api/federation/external-references')) {
            $candidates = ['core_federation_reference'];
        } elseif (str_starts_with($path, '/api/platform/app-tokens')) {
            $candidates = ['core_app_token'];
        } elseif (str_starts_with($path, '/api/platform')) {
            $candidates = ['core_platform'];
        } elseif (str_starts_with($path, '/api/workspace/plugins')) {
            $candidates = ['core_platform'];
        } elseif (str_starts_with($path, '/api/mail-agent/setup')) {
            $candidates = ['core_mail_agent_setup'];
        } elseif (str_starts_with($path, '/api/mail-agent') || str_starts_with($path, '/api/mail-agents') || str_starts_with($path, '/api/agent/mail')) {
            $candidates = ['core_mail_agent'];
        } elseif (str_starts_with($path, '/api/mail-queues') || str_starts_with($path, '/api/mail-accounts')) {
            $candidates = ['core_mail_account'];
        } elseif (str_starts_with($path, '/api/webhooks/events')) {
            $candidates = ['core_webhook_event'];
        } elseif (str_starts_with($path, '/api/webhooks/deliveries')) {
            $candidates = ['core_webhook_delivery'];
        } elseif (str_starts_with($path, '/api/webhooks')) {
            $candidates = ['core_webhook_subscription'];
        } elseif (str_starts_with($path, '/api/notifications/settings')) {
            $candidates = ['core_notification_settings'];
        } elseif (str_starts_with($path, '/api/notifications')) {
            $candidates = ['core_outbox'];
        } elseif (str_starts_with($path, '/api/users')) {
            $candidates = ['core_user'];
        } elseif (str_starts_with($path, '/api/groups')) {
            $candidates = ['core_group'];
        } elseif (str_starts_with($path, '/api/tenants') && str_contains($path, '/directory')) {
            $candidates = ['core_directory'];
        } elseif (str_starts_with($path, '/api/tenants')) {
            $candidates = ['core_tenant'];
        } elseif (str_starts_with($path, '/api/directory')) {
            $candidates = ['core_directory'];
        } elseif (str_starts_with($path, '/api/privacy')) {
            $candidates = ['governance_privacy_route'];
        } elseif (str_starts_with($path, '/api/auth')) {
            $candidates = ['core_platform'];
        } elseif (str_starts_with($path, '/api/tiny-tickets/v1/portal') || str_starts_with($path, '/api/apps/') || str_starts_with($path, '/api/provider/')) {
            $candidates = ['core_app_call'];
        } elseif (str_starts_with($path, '/api/sla-alerts')) {
            $candidates = ['data_admin_resource'];
        } elseif (str_starts_with($path, '/api/vulnerabilities')) {
            $candidates = ['data_admin_resource'];
        } elseif (str_starts_with($path, '/api/sla-levels') || str_starts_with($path, '/api/sla-calendars') || str_starts_with($path, '/api/sla-policy')
            || str_starts_with($path, '/api/routing-rules') || str_starts_with($path, '/api/support-queues') || str_starts_with($path, '/api/service-catalog')
            || str_starts_with($path, '/api/categories')) {
            $candidates = ['data_admin_resource', 'data_admin_option_list'];
        }
        return $pick($candidates);
    }

    /** @return string[] */
    private function operationCandidates(string $method, string $path, string $objectType): array
    {
        $method = strtoupper($method);
        if ($objectType === 'core_app_call') {
            return ['invoke'];
        }
        $specific = [
            'POST /api/approvals' => ['request'],
            'POST /api/governance/lifecycle/approvals' => ['request'],
            'POST /api/auth/switch-tenant' => ['switch'],
            'POST /api/platform/app-tokens/client-credentials' => ['client_credentials'],
            'GET /api/federation/identity' => ['read'],
            'GET /api/federation/peers' => ['read'],
            'POST /api/federation/peers' => ['create'],
            'GET /api/federation/peers/{id}' => ['read'],
            'PATCH /api/federation/peers/{id}' => ['update', 'manage'],
            'DELETE /api/federation/peers/{id}' => ['delete', 'manage'],
            'POST /api/federation/peers/{id}/handshake' => ['handshake', 'manage'],
            'POST /api/federation/peers/{id}/rotate-credential' => ['rotate', 'manage'],
            'POST /api/federation/peers/{id}/revoke-credential' => ['revoke', 'manage'],
            'POST /api/federation/peers/{id}/call' => ['call', 'manage'],
            'GET /api/federation/external-references' => ['read'],
            'POST /api/federation/external-references' => ['link', 'manage'],
            'GET /api/federation/external-references/{id}' => ['read'],
            'DELETE /api/federation/external-references/{id}' => ['unlink', 'manage'],
            'POST /api/federation/external-references/{id}/refresh' => ['refresh', 'manage'],
            'GET /api/platform/overview' => ['overview'],
            'GET /api/platform/main-app' => ['main_app'],
            'PATCH /api/platform/main-app' => ['main_app'],
            'GET /api/workspace/plugins' => ['overview', 'manage_plugins'],
            'PATCH /api/workspace/plugins/{id}' => ['manage_plugins'],
            'GET /api/reports/subscriptions' => ['read'],
            'POST /api/reports/subscriptions' => ['create'],
            'GET /api/reports/subscriptions/{id}' => ['read'],
            'PATCH /api/reports/subscriptions/{id}' => ['update'],
            'DELETE /api/reports/subscriptions/{id}' => ['delete'],
            'POST /api/reports/subscriptions/{id}/run' => ['run'],
            'GET /api/reports/runs' => ['read_log', 'read'],
            'GET /api/notifications' => ['read'],
            'POST /api/notifications/{id}/retry' => ['retry'],
            'GET /api/me/notifications' => ['read'],
            'POST /api/me/notifications/read-all' => ['mark_all_read'],
            'POST /api/me/notifications/{id}/read' => ['mark_read'],
            'GET /api/webhooks' => ['read'],
            'GET /api/webhooks/subscriptions' => ['read'],
            'POST /api/webhooks/subscriptions' => ['create', 'manage'],
            'GET /api/webhooks/subscriptions/{id}' => ['read'],
            'PATCH /api/webhooks/subscriptions/{id}' => ['update', 'manage'],
            'DELETE /api/webhooks/subscriptions/{id}' => ['delete', 'manage'],
            'POST /api/webhooks/subscriptions/{id}/test' => ['test', 'manage'],
            'GET /api/webhooks/deliveries' => ['read'],
            'POST /api/webhooks/deliveries/{id}/retry' => ['retry', 'manage'],
            'GET /api/webhooks/events' => ['read'],
            'POST /api/webhooks/events/{eventId}/replay' => ['replay', 'manage'],
            'GET /api/data-changes' => ['list'],
            'POST /api/tenants/{id}/delete' => ['delete'],
            'POST /api/control/tenants/{id}/delete' => ['delete'],
            'POST /api/control/tenants/{id}/backup' => ['export'],
            'POST /api/tenants/{id}/backup' => ['export'],
            'POST /api/control/tenants/restore' => ['create', 'import'],
            'GET /api/control/tenants/{id}/storage' => ['read'],
            'PUT /api/control/tenants/{id}/storage' => ['update'],
            'POST /api/control/tenants/{id}/storage/test' => ['update'],
            'GET /api/tenants/{id}/storage' => ['read'],
            'PUT /api/tenants/{id}/storage' => ['update'],
            'POST /api/tenants/{id}/storage/test' => ['update'],
            'POST /api/tenants/clone' => ['clone'],
            'POST /api/tenants/demo' => ['create', 'import'],
            'POST /api/tenants/{id}/import' => ['import'],
            'GET /api/tenants/{id}/export' => ['export'],
            'POST /api/releases/{id}/ready' => ['mark_ready'],
            'POST /api/releases/{id}/outcome' => ['record_outcome'],
            'POST /api/tickets/{id}/major-incident/updates' => ['post_update', 'post_internal'],
            'POST /api/tickets/{id}/major-incident/declare' => ['manage'],
            'POST /api/tickets/{id}/major-incident/undeclare' => ['manage'],
            'PATCH /api/tickets/{id}/major-incident' => ['manage', 'post_update'],
            'POST /api/tickets/{id}/major-incident/children' => ['manage'],
            'DELETE /api/tickets/{id}/major-incident/children/{childId}' => ['manage'],
            'PATCH /api/tickets/{id}' => ['update', 'assign'],
            'POST /api/tickets/{id}/comments' => ['comment', 'comment_internal'],
            'POST /api/tickets/{id}/major-incident/children' => ['manage'],
            'POST /api/sale-sail/inbound' => ['receive'],
            'GET /api/sale-sail/inbound-policy' => ['inbound_policy'],
            'POST /api/sale-sail/agent/mail/bounce' => ['bounce'],
            'POST /api/sale-sail/agent/mail/lease' => ['lease'],
            'POST /api/sale-sail/agent/mail/heartbeat' => ['heartbeat'],
            'GET /api/sale-sail/agent/mail/queues' => ['queue'],
            'POST /api/sale-sail/agent/mail/messages/{id}/ack' => ['ack'],
            'POST /api/sale-sail/agent/mail/messages/{id}/fail' => ['fail'],
            'POST /api/plaza/incidents/{id}/replies' => ['reply'],
            'POST /api/plaza/approvals/{id}/decision' => ['decide'],
            'POST /api/plaza/requests/{id}/action' => ['cancel', 'reopen', 'create', 'message'],
            'POST /api/plaza/requests/{id}/messages' => ['message'],
            'POST /api/plaza/products/{id}/removal' => ['remove', 'manage'],
            'PATCH /api/plaza/products/{id}' => ['update', 'manage'],
            'POST /api/projects/{id}/standup' => ['prepare'],
            'POST /api/projects/{id}/standup/order' => ['set_order'],
            'POST /api/projects/{id}/standup/session' => ['moderate'],
            'POST /api/projects/{id}/archive' => ['archive', 'manage'],
            'POST /api/projects/{id}/restore' => ['restore', 'manage'],
            'GET /api/projects/{id}/access' => ['read'],
            'PATCH /api/projects/{id}/access' => ['manage'],
            'GET /api/projects/{id}/powers' => ['manage'],
            'GET /api/governance/compliance/obligations/{id}/clocks' => ['clocks', 'read'],
            'POST /api/governance/compliance/obligations/{id}/acknowledge' => ['acknowledge'],
            'POST /api/governance/compliance/assessments/{id}/upload-evidence' => ['upload_evidence', 'update', 'manage'],
            'POST /api/governance/compliance/assessments/{id}/review' => ['review', 'approve'],
            'POST /api/governance/compliance/assessments/{id}/submit' => ['submit'],
            'POST /api/governance/compliance/assessments/{id}/withdraw' => ['withdraw'],
            'POST /api/governance/compliance/schedules/{id}/run' => ['run'],
            'POST /api/governance/compliance/schedules/run' => ['run'],
            'POST /api/governance/lifecycle/holds/{id}/release' => ['release'],
            'POST /api/governance/lifecycle/run' => ['run'],
            'GET /api/governance/compliance/audit' => ['read'],
            'GET /api/feedback/{token}' => ['read'],
            'POST /api/feedback/{token}' => ['read'],
            'GET /api/knowledge/suggestions' => ['read'],
            'POST /api/knowledge/{id}/feedback' => ['feedback'],
            'GET /api/knowledge/{id}/feedback' => ['feedback', 'read'],
            'GET /api/knowledge/{id}/versions' => ['view_versions', 'read'],
            'POST /api/knowledge/{id}/versions/{version}/restore' => ['restore_version', 'manage'],
            'POST /api/knowledge/{id}/action' => ['manage', 'publish', 'archive', 'reopen', 'mark_reviewed'],
            'GET /api/auth/events' => ['read'],
            'GET /api/tenants/{id}/quotas' => ['read'],
            'PUT /api/tenants/{id}/quotas' => ['configure'],
            'GET /api/tenants/{id}/auth-config' => ['read'],
            'PUT /api/tenants/{id}/auth-config' => ['configure'],
            'POST /api/users/{id}/invite' => ['manage', 'update'],
            'GET /api/setup/status' => ['status'],
            'POST /api/setup/complete' => ['complete'],
            'GET /api/privacy/request-options' => ['public_intake'],
            'GET /api/privacy/requests/status' => ['status'],
            'POST /api/privacy/requests' => ['public_intake'],
            'POST /api/privacy/requests/verify' => ['verify'],
            'GET /api/privacy/requests/export' => ['download'],
            'POST /api/privacy/unsubscribe' => ['public_intake'],
            'GET /api/privacy/requests/{id}' => ['read'],
            'POST /api/privacy/requests/{id}/verify' => ['verify'],
            'POST /api/privacy/requests/{id}/export' => ['export_prepare'],
            'GET /api/privacy/requests/{id}/export' => ['export_download'],
            'POST /api/privacy/requests/{id}/export/release' => ['export_release'],
            'POST /api/privacy/requests/{id}/erasure-preview' => ['erasure_preview'],
            'POST /api/privacy/requests/{id}/erase' => ['erasure_execute'],
            'GET /api/privacy/requests/{id}/links' => ['links'],
            'POST /api/privacy/requests/{id}/rectification' => ['rectification_apply'],
            'POST /api/privacy/requests/{id}/restriction' => ['restriction_apply'],
            'POST /api/privacy/requests/{id}/restriction/lift' => ['restriction_lift'],
            'POST /api/privacy/requests/{id}/consent-withdraw' => ['consent_withdraw'],
            'POST /api/privacy/requests/{id}/notes' => ['note'],
            'POST /api/privacy/requests/{id}/extend' => ['extend'],
            'POST /api/privacy/requests/{id}/clock/stop' => ['clock_stop'],
            'POST /api/privacy/requests/{id}/clock/resume' => ['clock_resume'],
            'GET /api/sla-alerts' => ['read'],
            'GET /api/vulnerabilities' => ['read'],
            'POST /api/vulnerabilities/import' => ['manage'],
            'GET /api/skywriter/overview' => ['read'],
            'GET /api/skywriter/sites' => ['read'],
            'POST /api/skywriter/sites' => ['create'],
            'GET /api/skywriter/sites/{id}' => ['read'],
            'PATCH /api/skywriter/sites/{id}' => ['update'],
            'DELETE /api/skywriter/sites/{id}' => ['delete'],
            'POST /api/skywriter/sites/{id}/fence' => ['fence'],
            'POST /api/skywriter/sites/{id}/unfence' => ['unfence'],
            'GET /api/skywriter/clusters' => ['read'],
            'POST /api/skywriter/clusters' => ['create'],
            'GET /api/skywriter/clusters/{id}' => ['read'],
            'PATCH /api/skywriter/clusters/{id}' => ['update'],
            'DELETE /api/skywriter/clusters/{id}' => ['delete'],
            'POST /api/skywriter/clusters/{id}/rebalance' => ['rebalance'],
            'GET /api/skywriter/hosts' => ['read'],
            'POST /api/skywriter/hosts' => ['create'],
            'GET /api/skywriter/hosts/{id}' => ['read'],
            'PATCH /api/skywriter/hosts/{id}' => ['update'],
            'DELETE /api/skywriter/hosts/{id}' => ['delete'],
            'POST /api/skywriter/hosts/{id}/transition' => ['transition'],
            'POST /api/skywriter/hosts/{id}/enroll' => ['enroll'],
            'POST /api/skywriter/hosts/{id}/reimage' => ['reimage'],
            'POST /api/skywriter/hosts/{id}/retire' => ['retire'],
            'POST /api/skywriter/hosts/{id}/drain' => ['drain'],
            'POST /api/skywriter/hosts/{id}/evacuate' => ['evacuate'],
            'POST /api/skywriter/hosts/{id}/resume' => ['resume'],
            'POST /api/skywriter/hosts/{id}/replace' => ['replace'],
            'POST /api/skywriter/hosts/{id}/fence' => ['fence'],
            'POST /api/skywriter/hosts/{id}/unfence' => ['unfence'],
            'GET /api/skywriter/control-plane' => ['read'],
            'POST /api/skywriter/control-plane/refresh' => ['refresh'],
            'POST /api/skywriter/control-plane/failover' => ['failover'],
            'POST /api/skywriter/control-plane/fence' => ['fence'],
            'POST /api/skywriter/control-plane/unfence' => ['unfence'],
            'GET /api/skywriter/host-images' => ['read'],
            'POST /api/skywriter/host-images' => ['create'],
            'GET /api/skywriter/host-images/{id}' => ['read'],
            'PATCH /api/skywriter/host-images/{id}' => ['update'],
            'DELETE /api/skywriter/host-images/{id}' => ['delete'],
            'GET /api/skywriter/host-configs' => ['read'],
            'POST /api/skywriter/host-configs' => ['create'],
            'GET /api/skywriter/host-configs/{id}' => ['read'],
            'PATCH /api/skywriter/host-configs/{id}' => ['update'],
            'DELETE /api/skywriter/host-configs/{id}' => ['delete'],
            'GET /api/skywriter/storage-clusters' => ['read'],
            'POST /api/skywriter/storage-clusters' => ['create'],
            'GET /api/skywriter/storage-clusters/{id}' => ['read'],
            'PATCH /api/skywriter/storage-clusters/{id}' => ['update'],
            'DELETE /api/skywriter/storage-clusters/{id}' => ['delete'],
            'GET /api/skywriter/storage-pools' => ['read'],
            'POST /api/skywriter/storage-pools' => ['create'],
            'GET /api/skywriter/storage-pools/{id}' => ['read'],
            'PATCH /api/skywriter/storage-pools/{id}' => ['update'],
            'DELETE /api/skywriter/storage-pools/{id}' => ['delete'],
            'GET /api/skywriter/fabric-profiles' => ['read'],
            'POST /api/skywriter/fabric-profiles' => ['create'],
            'GET /api/skywriter/fabric-profiles/{id}' => ['read'],
            'PATCH /api/skywriter/fabric-profiles/{id}' => ['update'],
            'DELETE /api/skywriter/fabric-profiles/{id}' => ['delete'],
            'GET /api/skywriter/networks' => ['read'],
            'POST /api/skywriter/networks' => ['create'],
            'GET /api/skywriter/networks/{id}' => ['read'],
            'PATCH /api/skywriter/networks/{id}' => ['update'],
            'DELETE /api/skywriter/networks/{id}' => ['delete'],
            'GET /api/skywriter/subnets' => ['read'],
            'POST /api/skywriter/subnets' => ['create'],
            'GET /api/skywriter/subnets/{id}' => ['read'],
            'PATCH /api/skywriter/subnets/{id}' => ['update'],
            'DELETE /api/skywriter/subnets/{id}' => ['delete'],
            'GET /api/skywriter/volumes' => ['read'],
            'POST /api/skywriter/volumes' => ['create'],
            'GET /api/skywriter/volumes/{id}' => ['read'],
            'PATCH /api/skywriter/volumes/{id}' => ['update'],
            'DELETE /api/skywriter/volumes/{id}' => ['delete'],
            'POST /api/skywriter/volumes/{id}/clone' => ['clone'],
            'GET /api/skywriter/snapshots' => ['read'],
            'POST /api/skywriter/snapshots' => ['create'],
            'GET /api/skywriter/snapshots/{id}' => ['read'],
            'DELETE /api/skywriter/snapshots/{id}' => ['delete'],
            'GET /api/skywriter/quotas' => ['read'],
            'POST /api/skywriter/quotas' => ['create'],
            'GET /api/skywriter/quotas/{id}' => ['read'],
            'PATCH /api/skywriter/quotas/{id}' => ['update'],
            'DELETE /api/skywriter/quotas/{id}' => ['delete'],
            'POST /api/skywriter/quotas/{id}/evaluate' => ['evaluate'],
            'GET /api/skywriter/ip-allocations' => ['read'],
            'POST /api/skywriter/ip-allocations' => ['create'],
            'GET /api/skywriter/ip-allocations/{id}' => ['read'],
            'DELETE /api/skywriter/ip-allocations/{id}' => ['delete'],
            'POST /api/skywriter/ip-allocations/{id}/release' => ['release'],
            'GET /api/skywriter/network-acls' => ['read'],
            'POST /api/skywriter/network-acls' => ['create'],
            'GET /api/skywriter/network-acls/{id}' => ['read'],
            'PATCH /api/skywriter/network-acls/{id}' => ['update'],
            'DELETE /api/skywriter/network-acls/{id}' => ['delete'],
            'GET /api/skywriter/vm-specs' => ['read'],
            'POST /api/skywriter/vm-specs' => ['create'],
            'GET /api/skywriter/vm-specs/{id}' => ['read'],
            'PATCH /api/skywriter/vm-specs/{id}' => ['update'],
            'DELETE /api/skywriter/vm-specs/{id}' => ['delete'],
            'GET /api/skywriter/vm-pools' => ['read'],
            'POST /api/skywriter/vm-pools' => ['create'],
            'GET /api/skywriter/vm-pools/{id}' => ['read'],
            'PATCH /api/skywriter/vm-pools/{id}' => ['update'],
            'DELETE /api/skywriter/vm-pools/{id}' => ['delete'],
            'GET /api/skywriter/isos' => ['read'],
            'POST /api/skywriter/isos' => ['create'],
            'GET /api/skywriter/isos/{id}' => ['read'],
            'PATCH /api/skywriter/isos/{id}' => ['update'],
            'DELETE /api/skywriter/isos/{id}' => ['delete'],
            'GET /api/skywriter/guest-images' => ['read'],
            'POST /api/skywriter/guest-images' => ['create'],
            'GET /api/skywriter/guest-images/{id}' => ['read'],
            'PATCH /api/skywriter/guest-images/{id}' => ['update'],
            'DELETE /api/skywriter/guest-images/{id}' => ['delete'],
            'POST /api/skywriter/cloud-init/preview' => ['read'],
            'GET /api/skywriter/templates' => ['read'],
            'POST /api/skywriter/templates' => ['create'],
            'GET /api/skywriter/templates/{id}' => ['read'],
            'PATCH /api/skywriter/templates/{id}' => ['update'],
            'DELETE /api/skywriter/templates/{id}' => ['delete'],
            'POST /api/skywriter/templates/{id}/clone' => ['clone'],
            'GET /api/skywriter/virtual-machines' => ['read'],
            'POST /api/skywriter/virtual-machines/{id}/migrate' => ['migrate'],
            'POST /api/skywriter/virtual-machines/{id}/evacuate' => ['evacuate'],
            'POST /api/skywriter/virtual-machines' => ['create'],
            'GET /api/skywriter/virtual-machines/{id}' => ['read'],
            'PATCH /api/skywriter/virtual-machines/{id}' => ['update'],
            'DELETE /api/skywriter/virtual-machines/{id}' => ['delete'],
            'POST /api/skywriter/virtual-machines/{id}/start' => ['start'],
            'POST /api/skywriter/virtual-machines/{id}/stop' => ['stop'],
            'POST /api/skywriter/virtual-machines/{id}/restart' => ['restart'],
            'POST /api/skywriter/virtual-machines/{id}/clone' => ['clone'],
            'POST /api/skywriter/virtual-machines/{id}/snapshot' => ['snapshot'],
            'POST /api/skywriter/virtual-machines/{id}/console' => ['console'],
            'POST /api/skywriter/virtual-machines/{id}/template' => ['convert'],
            'POST /api/skywriter/virtual-machines/{id}/volumes' => ['attach_volume'],
            'DELETE /api/skywriter/virtual-machines/{id}/volumes/{volumeId}' => ['detach_volume'],
            'POST /api/skywriter/virtual-machines/{id}/networks' => ['attach_network'],
            'DELETE /api/skywriter/virtual-machines/{id}/networks/{networkId}' => ['detach_network'],
            'GET /api/skywriter/console-sessions' => ['read'],
            'GET /api/skywriter/console-sessions/{id}' => ['read'],
            'POST /api/skywriter/console-sessions/{id}/start' => ['start'],
            'POST /api/skywriter/console-sessions/{id}/end' => ['end'],
            'GET /api/skywriter/operations' => ['read'],
            'POST /api/skywriter/operations' => ['create'],
            'GET /api/skywriter/operations/{id}' => ['read'],
            'POST /api/skywriter/operations/{id}/cancel' => ['cancel'],
            'POST /api/skywriter/operations/{id}/retry' => ['retry'],
            'POST /api/skywriter/operations/{id}/approval' => ['manage'],
            'POST /api/skywriter/operations/{id}/lease' => ['acquire'],
            'GET /api/skywriter/leases' => ['read'],
            'GET /api/skywriter/leases/{id}' => ['read'],
            'POST /api/skywriter/leases/{id}/renew' => ['renew'],
            'POST /api/skywriter/leases/{id}/release' => ['release'],
            'GET /api/skywriter/secret-refs' => ['read'],
            'POST /api/skywriter/secret-refs' => ['create'],
            'GET /api/skywriter/secret-refs/{id}' => ['read'],
            'PATCH /api/skywriter/secret-refs/{id}' => ['update'],
            'DELETE /api/skywriter/secret-refs/{id}' => ['deactivate'],
            'GET /api/skywriter/usage' => ['read'],
            'GET /api/skywriter/usage/{id}' => ['read'],
            'GET /api/skywriter/alert-rules' => ['read'],
            'POST /api/skywriter/alert-rules' => ['create'],
            'GET /api/skywriter/alert-rules/{id}' => ['read'],
            'PATCH /api/skywriter/alert-rules/{id}' => ['update'],
            'DELETE /api/skywriter/alert-rules/{id}' => ['delete'],
            'GET /api/skywriter/alerts' => ['read'],
            'GET /api/skywriter/alerts/{id}' => ['read'],
            'POST /api/skywriter/alerts/{id}/acknowledge' => ['acknowledge'],
            'POST /api/skywriter/alerts/{id}/resolve' => ['resolve'],
            'POST /api/skywriter/alerts/{id}/suppress' => ['suppress'],
            'GET /api/skywriter/health' => ['read'],
            'POST /api/skywriter/health/evaluate' => ['evaluate'],
            'POST /api/skywriter/health/scan' => ['scan'],
            'GET /api/skywriter/backup-policies' => ['read'],
            'POST /api/skywriter/backup-policies' => ['create'],
            'GET /api/skywriter/backup-policies/{id}' => ['read'],
            'PATCH /api/skywriter/backup-policies/{id}' => ['update'],
            'DELETE /api/skywriter/backup-policies/{id}' => ['delete'],
            'POST /api/skywriter/backup-policies/{id}/backup' => ['backup'],
            'GET /api/skywriter/replication-policies' => ['read'],
            'POST /api/skywriter/replication-policies' => ['create'],
            'GET /api/skywriter/replication-policies/{id}' => ['read'],
            'PATCH /api/skywriter/replication-policies/{id}' => ['update'],
            'DELETE /api/skywriter/replication-policies/{id}' => ['delete'],
            'POST /api/skywriter/replication-policies/{id}/sync' => ['sync'],
            'GET /api/skywriter/restore-points' => ['read'],
            'GET /api/skywriter/restore-points/{id}' => ['read'],
            'DELETE /api/skywriter/restore-points/{id}' => ['delete'],
            'POST /api/skywriter/restore-points/{id}/verify' => ['verify'],
            'GET /api/skywriter/recovery-plans' => ['read'],
            'POST /api/skywriter/recovery-plans' => ['create'],
            'GET /api/skywriter/recovery-plans/{id}' => ['read'],
            'PATCH /api/skywriter/recovery-plans/{id}' => ['update'],
            'DELETE /api/skywriter/recovery-plans/{id}' => ['delete'],
            'POST /api/skywriter/recovery-plans/{id}/drill' => ['drill'],
            'POST /api/skywriter/recovery-plans/{id}/failover' => ['failover'],
            'POST /api/skywriter/recovery-plans/{id}/failback' => ['failback'],
            'POST /api/skywriter/recovery-plans/{id}/execute' => ['execute'],
            'POST /api/skywriter/recovery-plans/{id}/approve' => ['approve'],
            'GET /api/skywriter/recovery-runs' => ['read'],
            'GET /api/skywriter/recovery-runs/{id}' => ['read'],
            'GET /api/skywriter/rollouts' => ['read'],
            'GET /api/skywriter/rollouts/{id}' => ['read'],
            'POST /api/skywriter/rollouts/{id}/pause' => ['pause'],
            'POST /api/skywriter/rollouts/{id}/resume' => ['resume'],
            'POST /api/skywriter/rollouts/{id}/approve' => ['approve'],
            'POST /api/skywriter/rollouts/{id}/abort' => ['abort'],
            'POST /api/skywriter/rollouts/{id}/rollback' => ['rollback'],
            'DELETE /api/skywriter/rollouts/{id}' => ['delete'],
            'POST /api/skywriter/host-images/{id}/rollouts/preview' => ['create'],
            'POST /api/skywriter/host-configs/{id}/rollouts/preview' => ['create'],
            'POST /api/skywriter/host-images/{id}/rollouts' => ['create'],
            'POST /api/skywriter/host-configs/{id}/rollouts' => ['create'],
            'GET /api/skywriter/healing/status' => ['read'],
            'POST /api/skywriter/healing/kill-switch' => ['kill_switch'],
            'POST /api/skywriter/healing/evaluate' => ['evaluate'],
            'GET /api/skywriter/healing-policies' => ['read'],
            'POST /api/skywriter/healing-policies' => ['create'],
            'GET /api/skywriter/healing-policies/{id}' => ['read'],
            'PATCH /api/skywriter/healing-policies/{id}' => ['update'],
            'DELETE /api/skywriter/healing-policies/{id}' => ['delete'],
            'POST /api/skywriter/healing-policies/{id}/pause' => ['pause'],
            'POST /api/skywriter/healing-policies/{id}/resume' => ['resume'],
            'GET /api/skywriter/healing-actions' => ['read'],
            'GET /api/skywriter/healing-actions/{id}' => ['read'],
            'GET /api/skywriter/observations' => ['read'],
            'GET /api/skywriter/observations/{id}' => ['read'],
            'GET /api/skywriter/audit-log' => ['read'],
            'GET /api/skywriter/provider/health' => ['health'],
            'GET /api/skywriter/provider/capabilities' => ['capabilities'],
            'POST /api/skywriter/provider/observed' => ['observed'],
            'POST /api/skywriter/provider/operations' => ['operations'],
            'POST /api/skywriter/provider/usage' => ['usage'],
            'POST /api/skywriter/provider/heartbeat' => ['heartbeat'],
            'GET /api/skywriter/enrollments' => ['read'],
            'POST /api/skywriter/enrollments' => ['issue'],
            'POST /api/skywriter/enrollments/claim' => ['claim'],
            'GET /api/skywriter/enrollments/{id}' => ['read'],
            'POST /api/skywriter/enrollments/{id}/claim' => ['claim'],
            'POST /api/skywriter/enrollments/{id}/rotate' => ['rotate'],
            'POST /api/skywriter/enrollments/{id}/revoke' => ['revoke'],
            'DELETE /api/skywriter/enrollments/{id}' => ['delete'],
            'GET /api/skywriter/identity-credentials' => ['read'],
            'GET /api/skywriter/identity-credentials/{id}' => ['read'],
            'POST /api/skywriter/site-cells/{id}/rotate-credential' => ['rotate'],
            'POST /api/skywriter/site-cells/{id}/revoke-credential' => ['revoke'],
            'POST /api/skywriter/hosts/{id}/rotate-credential' => ['rotate'],
            'POST /api/skywriter/hosts/{id}/revoke-credential' => ['revoke'],
            'GET /api/skywriter/console-signing-key' => ['read'],
            'POST /api/skywriter/console-signing-key/rotate' => ['rotate'],
            'POST /api/skywriter/console-signing-key/revoke' => ['revoke'],
            'GET /api/skywriter/production-readiness' => ['read'],
            'GET /api/skywriter/cmdb-links' => ['read'],
            'POST /api/skywriter/hosts/{id}/cmdb-link' => ['link'],
            'DELETE /api/skywriter/hosts/{id}/cmdb-link' => ['unlink'],
            'POST /api/skywriter/hosts/{id}/cmdb-reconcile' => ['reconcile'],
            'POST /api/skywriter/virtual-machines/{id}/cmdb-link' => ['link'],
            'DELETE /api/skywriter/virtual-machines/{id}/cmdb-link' => ['unlink'],
            'POST /api/skywriter/virtual-machines/{id}/cmdb-reconcile' => ['reconcile'],
            'GET /api/skywriter/settings' => ['read'],
            'PATCH /api/skywriter/settings' => ['manage'],
            'POST /api/skywriter/rate-cards/{id}/approval' => ['approve'],
            'POST /api/skywriter/invoice-drafts/{id}/approval' => ['approve'],
            'POST /api/skywriter/invoice-drafts/{id}/export' => ['export'],
            'POST /api/skywriter/invoice-drafts/{id}/void' => ['void'],
            'GET /api/skywriter/billing/showback' => ['read', 'export'],
        ];
        $key = $method . ' ' . $path;
        if (isset($specific[$key])) {
            return $specific[$key];
        }
        if ($objectType === 'change' && $method === 'GET') {
            return ['read_full', 'read_basic'];
        }
        if ($objectType === 'drawer_comment' && ($method === 'POST') && (str_ends_with($path, '/reopen') || str_ends_with($path, '/resolve'))) {
            return ['resolve'];
        }
        if ($objectType === 'drawer_manifest' && str_contains($path, '/signatures')) {
            return [str_ends_with($path, '/revoke') ? 'manifest_revoke' : 'manifest_sign', 'sign', 'revoke'];
        }
        if ($objectType === 'drawer_manifest' && str_ends_with($path, '/pdf')) {
            return ['manifest_sign', 'download'];
        }
        if ($objectType === 'drawer_manifest' && str_ends_with($path, '/verify')) {
            return ['manifest_verify', 'view'];
        }
        if ($objectType === 'governance_lifecycle_stage1' || $objectType === 'governance_lifecycle_stage2') {
            $last = basename($path);
            if (in_array($last, ['restore', 'expire', 'anonymise', 'review'], true)) {
                return [$last];
            }
        }
        if (preg_match('#^/api/service-requests/\{[^/]+\}/action$#', $path) === 1 && $method === 'POST') {
            return ['approve', 'reject', 'start', 'fulfill', 'cancel', 'reopen', 'manage'];
        }
        if (preg_match('#^/api/data-changes/\{[^/]+\}/approve$#', $path) === 1) {
            return ['approve'];
        }
        if (preg_match('#^/api/data-changes/\{[^/]+\}/reject$#', $path) === 1) {
            return ['reject'];
        }
        if (preg_match('#^/api/governance/lifecycle/approvals/\{[^/]+\}/decision$#', $path) === 1) {
            return ['decide'];
        }
        if (preg_match('#^/api/users/\{[^/]+\}/tokens(?:/\{[^/]+\})?$#', $path) === 1) {
            return $method === 'GET' ? ['read', 'manage_tokens'] : ['manage_tokens', 'self_tokens'];
        }
        if (preg_match('#^/api/access-grants/\{[^/]+\}$#', $path) === 1 && $method === 'PATCH') {
            return ['update', 'replace'];
        }
        if (str_contains($path, '/export')) {
            return $method === 'GET' ? ['export', 'read', 'download'] : ['manage'];
        }
        if (str_contains($path, '/download') || str_contains($path, '/pdf') || str_contains($path, '/bundle')) {
            return ['download', 'export', 'read', 'review_pack'];
        }
        if (str_contains($path, '/preview')) {
            return ['preview', 'read', 'erasure_preview'];
        }
        if ($method === 'GET') {
            return ['read', 'view', 'read_full', 'read_basic'];
        }
        if ($method === 'DELETE') {
            return ['delete', 'deactivate', 'remove', 'manage'];
        }
        if ($method === 'PATCH' || $method === 'PUT') {
            return ['update', 'edit', 'manage'];
        }
        if ($method === 'POST') {
            $segments = array_values(array_filter(explode('/', $path)));
            $last = (string) end($segments);
            $last = preg_replace('/\{[^}]+\}/', '', $last) ?? $last;
            $last = strtolower(trim($last));
            $actionOps = [
                'approve' => ['approve'], 'reject' => ['reject'], 'submit' => ['submit', 'create'],
                'start' => ['start'], 'complete' => ['complete'], 'cancel' => ['cancel'], 'assign' => ['assign', 'update'],
                'restore' => ['restore', 'manage'], 'run' => ['run', 'manage'], 'preview' => ['preview', 'read'],
                'decide' => ['decide'], 'decision' => ['decide'], 'verify' => ['verify', 'read'],
                'upload' => ['upload_evidence', 'update', 'manage'], 'evidence' => ['upload_evidence', 'update', 'manage'],
                'resolve' => ['update', 'resolve', 'manage'], 'close' => ['close', 'complete', 'update', 'manage'],
                'publish' => ['publish', 'manage'], 'archive' => ['archive', 'manage'],
                'grant' => ['manage'], 'grants' => ['manage'], 'credentials' => ['create', 'manage'],
                'rotate' => ['rotate', 'manage'], 'revoke' => ['revoke', 'delete', 'manage'],
                'exchange' => ['exchange'], 'deploy' => ['update', 'manage'],
                'ack' => ['ack', 'operate'], 'lease' => ['lease', 'operate'], 'fail' => ['fail', 'operate'], 'bounce' => ['bounce', 'operate'],
                'heartbeat' => ['heartbeat', 'operate'], 'inbound' => ['receive', 'inbound', 'operate', 'manage'],
                'decommission' => ['decommission'], 'reactivate' => ['reactivate'],
                'declare' => ['manage'], 'undeclare' => ['manage'], 'updates' => ['post_update', 'post_internal'],
                'comments' => ['comment', 'comment_internal'], 'replies' => ['reply'],
                'messages' => ['message', 'create'], 'removal' => ['remove', 'manage'],
                'inspect' => ['verify', 'read'], 'reopen' => ['reopen'], 'acknowledge' => ['acknowledge'],
                'release' => ['release', 'manage'], 'order' => ['set_order'], 'session' => ['moderate', 'manage'],
            ];
            if (isset($actionOps[$last])) {
                return $actionOps[$last];
            }
            foreach ($actionOps as $needle => $ops) {
                if ($last !== '' && str_contains($last, $needle)) {
                    return $ops;
                }
            }
            return ['create', 'manage'];
        }
        return ['read'];
    }

    /** @return array<string, mixed> */
    public function metadata(string $method, string $path): array
    {
        $method = strtoupper($method);
        if ($this->appModels !== null) {
            $generated = $this->appModels->metadata($method, $path);
            if ($generated !== null) {
                return $generated;
            }
        }
        $auth = $this->auth($method, $path);
        $objectType = $this->objectType($method, $path);
        if ($objectType === 'data_admin_resource' && str_starts_with($path, '/api/vulnerabilities')) {
            $objectType = 'data_admin_resource';
        }
        $operations = [];
        $policies = [];
        if ($objectType !== null) {
            $policy = $this->registry->objectType($objectType);
            if (is_array($policy)) {
                $available = [];
                foreach (($policy['operations'] ?? []) as $name => $definition) {
                    $permission = $definition['permissions'] ?? [];
                    $scopeTypes = $definition['scopeTypes'] ?? [];
                    $available[(string) $name] = [
                        'permissions' => array_values(array_map('strval', is_array($permission) ? $permission : [])),
                        'scopeTypes' => array_values(array_map('strval', is_array($scopeTypes) ? $scopeTypes : [])),
                        'capabilityOnly' => (bool) ($definition['capabilityOnly'] ?? false),
                        'overrideRoles' => array_values(array_map('strval', is_array($definition['overrideRoles'] ?? null) ? $definition['overrideRoles'] : [])),
                    ];
                }
                foreach ($this->operationCandidates($method, $path, $objectType) as $candidate) {
                    if (isset($available[$candidate]) && !in_array($candidate, $operations, true)) {
                        $operations[] = $candidate;
                        $policies[$candidate] = $available[$candidate];
                    }
                }
                if ($operations === [] && $available !== []) {
                    $fallback = $this->fallbackOperation($method, $objectType, array_keys($available));
                    if ($fallback !== null) {
                        $operations[] = $fallback;
                        $policies[$fallback] = $available[$fallback];
                    }
                }
            }
        }
        $permissions = [];
        $scopeTypes = [];
        $capabilityOnly = false;
        $overrideRoles = [];
        foreach ($policies as $policy) {
            foreach (($policy['permissions'] ?? []) as $permission) {
                $permissions[] = (string) $permission;
            }
            foreach (($policy['scopeTypes'] ?? []) as $scope) {
                $scopeTypes[] = (string) $scope;
            }
            $capabilityOnly = $capabilityOnly || (bool) ($policy['capabilityOnly'] ?? false);
            foreach (($policy['overrideRoles'] ?? []) as $role) {
                $overrideRoles[] = (string) $role;
            }
        }
        $coverage = $auth['coverage'];
        $coverageNote = $auth['coverageNote'];
        if (str_starts_with($path, '/api/attachments')) {
            $coverage = 'dynamic';
            $coverageNote = 'AttachmentService evaluates the owning entity policy (incident/change/problem/request/knowledge/asset/Sale Sail/Work Plaza) before upload/download/delete.';
        }
        if ($objectType === null && in_array($coverage, ['policy', 'auth', 'public'], true) && !in_array($method . ' ' . $path, self::AUTH_ROUTES, true) && !in_array($method . ' ' . $path, self::PUBLIC_ROUTES, true) && $coverage !== 'public') {
            $coverage = 'dynamic';
            $coverageNote = 'Route uses domain/coarse authorization checks outside object policy metadata.';
        }
        return [
            'objectType' => $objectType,
            'operations' => array_values(array_unique($operations)),
            'permissions' => array_values(array_unique($permissions)),
            'operationPolicies' => $policies,
            'scopeTypes' => array_values(array_unique($scopeTypes)),
            'capabilityOnly' => $capabilityOnly,
            'overrideRoles' => array_values(array_unique($overrideRoles)),
            'authMode' => $auth['mode'],
            'security' => $auth['security'],
            'appScopes' => $auth['appScopes'],
            'authNote' => $auth['description'],
            'coverage' => $coverage,
            'coverageNote' => $coverageNote,
        ];
    }

    /** @param string[] $available @return string|null */
    private function fallbackOperation(string $method, string $objectType, array $available): ?string
    {
        $preferences = match ($method) {
            'GET' => ['read', 'view', 'read_full', 'read_basic', 'overview', 'list'],
            'DELETE' => ['delete', 'deactivate', 'remove', 'manage', 'update'],
            'PATCH', 'PUT' => ['update', 'edit', 'manage'],
            'POST' => ['create', 'manage', 'update', 'request'],
            default => ['read', 'view', 'manage'],
        };
        foreach ($preferences as $candidate) {
            if (in_array($candidate, $available, true)) {
                return $candidate;
            }
        }
        return $available[0] ?? null;
    }

    /**
     * @param array<int, array{method:string,path:string}> $routes
     * @return array<string, mixed>
     */
    public function coverageReport(array $routes): array
    {
        $byCoverage = [];
        $uncovered = [];
        $missingOperations = [];
        $mappedObjectTypes = [];
        foreach ($routes as $route) {
            $method = strtoupper((string) $route['method']);
            $path = (string) $route['path'];
            $meta = $this->metadata($method, $path);
            $coverage = (string) $meta['coverage'];
            $byCoverage[$coverage] = ($byCoverage[$coverage] ?? 0) + 1;
            if ($meta['objectType'] !== null) {
                $mappedObjectTypes[(string) $meta['objectType']] = true;
                if ($meta['operations'] === [] && $coverage === 'policy') {
                    $missingOperations[] = $method . ' ' . $path . ' (' . $meta['objectType'] . ')';
                }
            } elseif (!in_array($coverage, ['public', 'auth', 'dynamic', 'appmodel', 'provider'], true)) {
                $uncovered[] = $method . ' ' . $path;
            }
            if ($coverage === 'policy' && !in_array($meta['authMode'], ['public', 'auth'], true) && $meta['objectType'] === null) {
                $uncovered[] = $method . ' ' . $path;
            }
        }
        ksort($byCoverage);
        ksort($mappedObjectTypes);
        return [
            'totalRoutes' => count($routes),
            'byCoverage' => $byCoverage,
            'policyMappedRoutes' => array_sum(array_diff_key($byCoverage, ['public' => true, 'auth' => true, 'dynamic' => true, 'provider' => true])),
            'mappedObjectTypes' => array_keys($mappedObjectTypes),
            'uncoveredRoutes' => array_values(array_unique($uncovered)),
            'routesMissingOperations' => array_values(array_unique($missingOperations)),
        ];
    }
}
