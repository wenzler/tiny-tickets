<?php

declare(strict_types=1);

namespace TinyTickets\Apps;

/**
 * Declarative Work Plaza AppModel: portal catalogue offerings, product
 * inventory/subscriptions, service-request portal projections, approval inbox,
 * incidents, feedback, help, capabilities, app-owned role pack, context
 * provider declarations, screens/custom slots and generated routes.
 */
final class WorkPlazaAppModel
{
    /** @param callable(string,string,string): mixed $handler */
    public static function definition(callable $handler): array
    {
        $scopes = ['tenant', 'team', 'team_subtree', 'owner', 'consuming_team'];
        $actors = ['user', 'service_account', 'delegated_app'];
        $field = static function (string $name, string $type = 'string', array $meta = []): array {
            if (!isset($meta['label'])) {
                $meta['label'] = ucfirst(trim((string) preg_replace('/[^A-Za-z0-9]+/', ' ', preg_replace('/([a-z0-9])([A-Z])/', '$1 $2', $name) ?? $name)));
            }
            return ['name' => $name, 'type' => $type, 'metadata' => $meta];
        };
        $fields = static function (array $list) use ($field): array {
            $out = [];
            foreach ($list as $key => $value) {
                if (is_int($key)) {
                    if (is_array($value)) {
                        $name = (string) ($value['name'] ?? '');
                        unset($value['name']);
                        $out[] = $field($name, (string) ($value['type'] ?? 'string'), is_array($value['metadata'] ?? null) ? $value['metadata'] : array_diff_key($value, ['type' => true]));
                    } else {
                        $out[] = $field((string) $value);
                    }
                } elseif (is_string($value)) {
                    $out[] = $field((string) $key, $value);
                } elseif (is_array($value)) {
                    $out[] = $field((string) $key, (string) ($value['type'] ?? 'string'), is_array($value['metadata'] ?? null) ? $value['metadata'] : array_diff_key($value, ['type' => true]));
                }
            }
            return $out;
        };
        $query = static function (array $filters = [], array $search = [], array $sorts = [], ?string $defaultSort = null, string $defaultOrder = 'desc', int $defaultLimit = 50) use ($scopes): array {
            $cleanFilters = [];
            foreach ($filters as $name => $field) {
                $cleanFilters[$name] = is_array($field) ? $field : ['field' => (string) $field, 'operators' => ['eq', 'in']];
            }
            return [
                'filters' => $cleanFilters,
                'search' => array_values($search),
                'sorts' => array_values($sorts),
                'defaultSort' => $defaultSort,
                'defaultOrder' => $defaultOrder,
                'defaultLimit' => $defaultLimit,
                'maxLimit' => 100,
                'scopeKinds' => $scopes,
            ];
        };
        $method = static function (string $objectId, string $operation, string $httpMethod, string $path, string $capability, string $kind, array $extra = []) use ($handler, $scopes): array {
            $base = [
                'operation' => $operation,
                'httpMethod' => $httpMethod,
                'path' => $path,
                'handler' => $handler($objectId, $operation, $kind),
                'capability' => $capability,
                'scopeKinds' => $scopes,
            ];
            return array_merge($base, $extra);
        };
        $objectId = static fn (string $name): string => 'app:work_plaza:' . $name;
        $providerTarget = ['metadata' => ['target' => 'provider']];

        $overviewFields = $fields([
            'id', 'tenantId', 'portal' => ['type' => 'json'], 'permissions' => ['type' => 'json'],
            'access' => ['type' => 'json'], 'counts' => ['type' => 'json'], 'integration' => ['type' => 'json'],
        ]);
        $offeringFields = $fields([
            'id', 'tenantId', 'name', 'code', 'description', 'category', 'icon', 'color',
            'sortOrder' => ['type' => 'integer'], 'version' => ['type' => 'integer'],
            'formFields' => ['type' => 'json'], 'cost' => ['type' => 'number'], 'currency',
            'billingModel', 'pricing' => ['type' => 'json'], 'quantityField', 'productKey',
            'approvalRequired' => ['type' => 'boolean'], 'approverType',
            'fulfilmentDurationMinutes' => ['type' => 'integer'], 'access' => ['type' => 'json'],
            'categories' => ['type' => 'json'], 'ciReferences' => ['type' => 'json'],
            'ciNumber', 'type', 'typeLabel', 'label', 'total' => ['type' => 'integer'],
            'limit' => ['type' => 'integer'], 'offset' => ['type' => 'integer'],
        ]);
        $productFields = $fields([
            'id', 'tenantId', 'ownerId' => ['type' => 'reference'], 'ownerTeamId' => ['type' => 'reference'],
            'sharedWith' => ['type' => 'json'], 'userId' => ['type' => 'reference'], 'userEmail', 'userName',
            'offeringId' => ['type' => 'reference'], 'offeringName', 'productKey', 'status', 'scope',
            'quantity' => ['type' => 'integer'], 'pricing' => ['type' => 'json'], 'billingModel',
            'sourceRequestId' => ['type' => 'reference'], 'sourceRequestReference',
            'lastRequestId' => ['type' => 'reference'], 'removalRequestId' => ['type' => 'reference'],
            'removalRequestReference', 'removalCatalogItemId' => ['type' => 'reference'],
            'activatedAt' => ['type' => 'datetime'], 'updatedAt' => ['type' => 'datetime'],
            'removedAt' => ['type' => 'datetime'], 'events' => ['type' => 'json'],
            'canRemove' => ['type' => 'boolean'], 'removalOffering' => ['type' => 'json'],
            'access' => ['type' => 'json'], 'counts' => ['type' => 'json'],
            'permissions' => ['type' => 'json'],
        ]);
        $requestFields = $fields([
            'id', 'tenantId', 'reference', 'title', 'description', 'status', 'priority',
            'catalogueItemId' => ['type' => 'reference'], 'catalogueItemName', 'estimatedCost' => ['type' => 'number'],
            'currency', 'pricing' => ['type' => 'json'], 'billingModel', 'quantity' => ['type' => 'integer'],
            'productKey', 'productId' => ['type' => 'reference'], 'productAction', 'requesterName', 'requesterEmail',
            'approvalPending' => ['type' => 'boolean'], 'approvalStatus', 'approvalRequired' => ['type' => 'boolean'],
            'decisionNote', 'formData' => ['type' => 'json'], 'events' => ['type' => 'json'],
            'permissions' => ['type' => 'json'], 'access' => ['type' => 'json'], 'counts' => ['type' => 'json'],
            'createdAt' => ['type' => 'datetime'], 'updatedAt' => ['type' => 'datetime'],
            'fulfilledAt' => ['type' => 'datetime'], 'cancelledAt' => ['type' => 'datetime'],
            'archived' => ['type' => 'boolean'],
        ]);
        $approvalFields = $fields([
            'id', 'tenantId', 'status', 'parentStatus', 'parentArchived' => ['type' => 'boolean'],
            'approval' => ['type' => 'json'], 'request' => ['type' => 'json'], 'access' => ['type' => 'json'],
            'counts' => ['type' => 'json'], 'createdAt' => ['type' => 'datetime'], 'updatedAt' => ['type' => 'datetime'],
        ]);
        $incidentFields = $fields([
            'id', 'tenantId', 'number', 'title', 'description', 'status', 'priority',
            'createdAt' => ['type' => 'datetime'], 'updatedAt' => ['type' => 'datetime'],
            'resolvedAt' => ['type' => 'datetime'], 'closedAt' => ['type' => 'datetime'],
            'expectedResponseAt' => ['type' => 'datetime'], 'expectedResolutionAt' => ['type' => 'datetime'],
            'replyReopens' => ['type' => 'boolean'], 'requesterName', 'requesterEmail',
            'timeline' => ['type' => 'json'], 'permissions' => ['type' => 'json'],
            'feedback' => ['type' => 'json'], 'access' => ['type' => 'json'], 'counts' => ['type' => 'json'],
        ]);
        $feedbackFields = $fields([
            'id', 'tenantId', 'ticketId' => ['type' => 'reference'], 'ticketNumber', 'ticketTitle', 'status',
            'score' => ['type' => 'integer'], 'resolved' => ['type' => 'boolean'], 'comment',
            'submittedAt' => ['type' => 'datetime'], 'expiresAt' => ['type' => 'datetime'],
            'expired' => ['type' => 'boolean'], 'url', 'createdAt' => ['type' => 'datetime'],
            'access' => ['type' => 'json'], 'counts' => ['type' => 'json'],
        ]);
        $helpFields = $fields([
            'id', 'tenantId', 'reference', 'title', 'summary', 'category', 'audience',
            'tags' => ['type' => 'json'], 'publishedAt' => ['type' => 'datetime'],
            'updatedAt' => ['type' => 'datetime'], 'body', 'access' => ['type' => 'json'],
            'counts' => ['type' => 'json'],
        ]);
        $categoryFields = $fields([
            'id', 'label', 'description', 'icon', 'color', 'sortOrder' => ['type' => 'integer'],
            'active' => ['type' => 'boolean'],
        ]);
        $ciFields = $fields([
            'id', 'ciNumber', 'name', 'type', 'typeLabel', 'label',
        ]);

        $objects = [
            [
                'id' => $objectId('overview'), 'label' => 'Work Plaza overview', 'icon' => 'bi-shop-window',
                'scope' => 'tenant', 'fields' => $overviewFields,
                'methods' => [
                    $method($objectId('overview'), 'read', 'GET', '/api/plaza/overview', 'app:work_plaza:portal.read', 'overview.read', $providerTarget),
                ],
            ],
            [
                'id' => $objectId('offering'), 'label' => 'Catalogue offering', 'icon' => 'bi-grid-3x3-gap',
                'scope' => 'tenant', 'fields' => $offeringFields, 'metadata' => ['target' => 'provider'],
                'methods' => [
                    $method($objectId('offering'), 'list', 'GET', '/api/plaza/catalogue', 'app:work_plaza:portal.read', 'offering.list', [
                        'query' => $query([
                            'category' => ['field' => 'category', 'operators' => ['eq', 'in']],
                        ], ['name', 'description', 'category'], ['sortOrder', 'name'], 'sortOrder', 'asc'),
                    ]),
                    $method($objectId('offering'), 'read', 'GET', '/api/plaza/catalogue/{id}', 'app:work_plaza:portal.read', 'offering.read', $providerTarget),
                    $method($objectId('offering'), 'categories', 'GET', '/api/plaza/categories', 'app:work_plaza:portal.read', 'offering.categories', $providerTarget),
                    $method($objectId('offering'), 'ci_references', 'GET', '/api/plaza/cis', 'app:work_plaza:portal.read', 'offering.ci_references', [
                        'query' => $query([
                            'type' => ['field' => 'type', 'operators' => ['eq', 'in']],
                        ], ['name', 'ciNumber'], ['ciNumber', 'name'], 'name', 'asc', 100),
                    ]),
                ],
            ],
            [
                'id' => $objectId('request'), 'label' => 'Service request', 'icon' => 'bi-cart-check',
                'scope' => 'tenant', 'fields' => $requestFields, 'metadata' => ['target' => 'provider'],
                'methods' => [
                    $method($objectId('request'), 'list', 'GET', '/api/plaza/requests', 'app:work_plaza:portal.read', 'request.list', [
                        'query' => $query([], [], ['updatedAt'], 'updatedAt', 'desc'),
                    ]),
                    $method($objectId('request'), 'create', 'POST', '/api/plaza/requests', 'app:work_plaza:request.submit', 'request.create', [
                        'action' => ['placement' => 'global', 'label' => 'Submit request'],
                    ]),
                    $method($objectId('request'), 'read', 'GET', '/api/plaza/requests/{id}', 'app:work_plaza:portal.read', 'request.read', $providerTarget),
                    $method($objectId('request'), 'action', 'POST', '/api/plaza/requests/{id}/action', 'app:work_plaza:request.manage', 'request.action', $providerTarget),
                    $method($objectId('request'), 'message', 'POST', '/api/plaza/requests/{id}/messages', 'app:work_plaza:request.manage', 'request.message', $providerTarget),
                ],
            ],
            [
                'id' => $objectId('product'), 'label' => 'Product subscription', 'icon' => 'bi-box-seam',
                'scope' => 'tenant', 'fields' => $productFields,
                'ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith'],
                'storage' => 'work_plaza_products.json',
                'methods' => [
                    $method($objectId('product'), 'list', 'GET', '/api/plaza/products', 'app:work_plaza:portal.read', 'product.list', [
                        'query' => $query([
                            'scope' => ['field' => 'scope', 'operators' => ['eq', 'in']],
                        ], ['offeringName', 'productKey', 'userName', 'userEmail'], ['updatedAt', 'offeringName'], 'updatedAt', 'desc'),
                    ]),
                    $method($objectId('product'), 'manage_list', 'GET', '/api/plaza/admin/products', 'app:work_plaza:products.manage', 'product.manage_list', [
                        'ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith'],
                        'query' => $query([
                            'scope' => ['field' => 'scope', 'operators' => ['eq', 'in']],
                        ], ['offeringName', 'productKey', 'userName', 'userEmail'], ['updatedAt', 'offeringName'], 'updatedAt', 'desc'),
                    ]),
                    $method($objectId('product'), 'remove', 'POST', '/api/plaza/products/{id}/removal', 'app:work_plaza:products.remove', 'product.remove', [
                        'ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith'],
                        'action' => ['placement' => 'detail', 'label' => 'Request removal'],
                    ]),
                    $method($objectId('product'), 'update', 'PATCH', '/api/plaza/products/{id}', 'app:work_plaza:products.manage', 'product.update', [
                        'ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith'],
                        'action' => ['placement' => 'row', 'label' => 'Update product inventory'],
                    ]),
                ],
            ],
            [
                'id' => $objectId('incident'), 'label' => 'Portal incident', 'icon' => 'bi-ticket-perforated',
                'scope' => 'tenant', 'fields' => $incidentFields, 'metadata' => ['target' => 'provider'],
                'methods' => [
                    $method($objectId('incident'), 'list', 'GET', '/api/plaza/incidents', 'app:work_plaza:portal.read', 'incident.list', [
                        'query' => $query([], [], ['updatedAt'], 'updatedAt', 'desc'),
                    ]),
                    $method($objectId('incident'), 'read', 'GET', '/api/plaza/incidents/{id}', 'app:work_plaza:portal.read', 'incident.read', $providerTarget),
                    $method($objectId('incident'), 'reply', 'POST', '/api/plaza/incidents/{id}/replies', 'app:work_plaza:incidents.reply', 'incident.reply', $providerTarget),
                ],
            ],
            [
                'id' => $objectId('approval'), 'label' => 'Approval decision', 'icon' => 'bi-check2-square',
                'scope' => 'tenant', 'fields' => $approvalFields, 'metadata' => ['target' => 'provider'],
                'methods' => [
                    $method($objectId('approval'), 'list', 'GET', '/api/plaza/approvals', 'app:work_plaza:approvals.view', 'approval.list', [
                        'query' => $query([], [], ['updatedAt'], null, 'desc'),
                    ]),
                    $method($objectId('approval'), 'decide', 'POST', '/api/plaza/approvals/{id}/decision', 'app:work_plaza:approvals.decide', 'approval.decide', [
                        'metadata' => ['target' => 'provider'],
                        'obligations' => [['type' => 'four_eyes']],
                    ]),
                ],
            ],
            [
                'id' => $objectId('feedback'), 'label' => 'Closure feedback', 'icon' => 'bi-chat-heart',
                'scope' => 'tenant', 'fields' => $feedbackFields, 'metadata' => ['target' => 'provider'],
                'methods' => [
                    $method($objectId('feedback'), 'list', 'GET', '/api/plaza/feedback', 'app:work_plaza:portal.read', 'feedback.list', [
                        'query' => $query([], [], ['createdAt'], 'createdAt', 'desc'),
                    ]),
                ],
            ],
            [
                'id' => $objectId('help'), 'label' => 'Help article', 'icon' => 'bi-question-circle',
                'scope' => 'tenant', 'fields' => $helpFields, 'metadata' => ['target' => 'provider'],
                'methods' => [
                    $method($objectId('help'), 'list', 'GET', '/api/plaza/help', 'app:work_plaza:portal.read', 'help.list', [
                        'query' => $query([], ['title', 'summary', 'body', 'tags'], ['updatedAt'], 'updatedAt', 'desc'),
                    ]),
                    $method($objectId('help'), 'read', 'GET', '/api/plaza/help/{id}', 'app:work_plaza:portal.read', 'help.read', $providerTarget),
                ],
            ],
        ];

        $capability = static fn (string $id, string $label, string $description = '', array $capScopes = null, array $capActors = null): array => [
            'id' => $id, 'label' => $label, 'description' => $description, 'family' => 'object', 'source' => 'declared',
            'scopeKinds' => $capScopes ?? $scopes,
            'actorKinds' => $capActors ?? $actors,
        ];
        $capabilities = [
            $capability('app:work_plaza:portal.read', 'View Work Plaza portal', 'Read the portal overview, catalogue, own requests/incidents/feedback, products, help and published content.'),
            $capability('app:work_plaza:request.submit', 'Submit Work Plaza requests', 'Submit catalogue offerings through the portal request forms.'),
            $capability('app:work_plaza:request.manage', 'Manage own Work Plaza requests', 'Add follow-up messages, cancel and reopen own requests.'),
            $capability('app:work_plaza:incidents.reply', 'Reply to own portal incidents', 'Reply publicly to own incidents from Work Plaza.'),
            $capability('app:work_plaza:approvals.view', 'View Work Plaza approval inbox', 'View pending service-request approvals assigned to the actor.'),
            $capability('app:work_plaza:approvals.decide', 'Decide Work Plaza approvals', 'Approve, reject or delegate assigned service-request approval steps.'),
            $capability('app:work_plaza:products.remove', 'Request product removal', 'Submit removal requests for own active product subscriptions.'),
            $capability('app:work_plaza:products.manage', 'Manage Work Plaza product inventory', 'Review and correct product/subscription inventory entries within scope.'),
            $capability('app:work_plaza:catalogue.manageOwn', 'Manage owned catalogue offerings', 'Maintain catalogue offerings owned by the actor through the shared service catalogue.'),
            $capability('app:work_plaza:catalogue.manage', 'Manage catalogue offerings', 'Manage tenant catalogue offerings and categories through the shared service catalogue.'),
        ];

        $mappedApproverRoles = [
            'app:tiny_tickets:service_request_manager', 'app:tiny_tickets:service_request_coordinator',
            'app:tiny_tickets:incident_manager', 'app:tiny_tickets:incident_coordinator',
            'app:tiny_tickets:support_agent', 'app:tiny_tickets:data_manager',
            'app:tiny_tickets:change_manager', 'app:tiny_tickets:change_coordinator',
            'app:tiny_tickets:problem_manager', 'app:tiny_tickets:problem_coordinator',
            'app:tiny_tickets:configuration_manager', 'app:tiny_tickets:knowledge_manager',
            'app:tiny_tickets:knowledge_coordinator', 'app:tiny_tickets:knowledge_user',
            'app:tiny_tickets:problem_user', 'app:tiny_tickets:security_manager',
        ];
        $mappings = [
            'core:master_administrator' => ['roleId' => 'app:work_plaza:tenant_admin', 'scopeType' => 'tenant'],
            'core:tenant_administrator' => ['roleId' => 'app:work_plaza:tenant_admin', 'scopeType' => 'tenant'],
            'core:platform_administrator' => ['roleId' => 'app:work_plaza:tenant_admin', 'scopeType' => 'tenant'],
            'app:tiny_tickets:service_requester' => ['roleId' => 'app:work_plaza:portal_requester', 'scopeType' => 'tenant'],
        ];
        foreach ($mappedApproverRoles as $roleId) {
            $mappings[$roleId] = ['roleId' => 'app:work_plaza:portal_approver', 'scopeType' => 'tenant'];
        }
        $rolePacks = [[
            'id' => 'app:work_plaza:role_pack.core',
            'label' => 'Work Plaza portal roles',
            'version' => '2026.12',
            'description' => 'App-owned portal requester/approver/product-manager/offering-owner capability roles with tenant/team/owner/consuming scopes.',
            'metadata' => [
                'capabilityRoleMappings' => $mappings,
                'defaultRoleMapping' => ['roleId' => 'app:work_plaza:portal_viewer', 'scopeType' => 'tenant'],
            ],
            'roles' => [
                'app:work_plaza:portal_viewer' => [
                    'id' => 'app:work_plaza:portal_viewer', 'label' => 'Work Plaza Portal Viewer',
                    'description' => 'Default self-service read access to eligible offerings, own portal records and published help; request/approval actions still require role capabilities.',
                    'capabilities' => ['app:work_plaza:portal.read'],
                    'allowedScopes' => $scopes, 'allowedActorKinds' => $actors,
                    'metadata' => ['rank' => 12, 'color' => 'secondary'],
                ],
                'app:work_plaza:portal_requester' => [
                    'id' => 'app:work_plaza:portal_requester', 'label' => 'Work Plaza Portal Requester',
                    'description' => 'Uses the self-service portal: browses eligible offerings, submits and follows own requests, products, incidents, feedback and help.',
                    'capabilities' => ['app:work_plaza:portal.read', 'app:work_plaza:request.submit', 'app:work_plaza:request.manage', 'app:work_plaza:incidents.reply', 'app:work_plaza:products.remove'],
                    'allowedScopes' => $scopes, 'allowedActorKinds' => $actors,
                    'metadata' => [
                        'rank' => 18, 'color' => 'secondary',
                        'authContextPermissions' => [
                            'app:tiny_tickets:tickets.create',
                            'app:tiny_tickets:service_requests.create',
                            'app:tiny_tickets:service_requests.viewOwn',
                        ],
                    ],
                ],
                'app:work_plaza:portal_approver' => [
                    'id' => 'app:work_plaza:portal_approver', 'label' => 'Work Plaza Portal Approver',
                    'description' => 'Uses the portal and decides assigned service-request approval steps from the Work Plaza approval inbox.',
                    'capabilities' => ['app:work_plaza:portal.read', 'app:work_plaza:request.submit', 'app:work_plaza:request.manage', 'app:work_plaza:incidents.reply', 'app:work_plaza:products.remove', 'app:work_plaza:approvals.view', 'app:work_plaza:approvals.decide'],
                    'allowedScopes' => $scopes, 'allowedActorKinds' => $actors,
                    'metadata' => [
                        'rank' => 32, 'color' => 'primary',
                        'authContextPermissions' => [
                            'app:tiny_tickets:tickets.create',
                            'app:tiny_tickets:tickets.update',
                            'app:tiny_tickets:service_requests.create',
                            'app:tiny_tickets:service_requests.viewOwn',
                            'app:tiny_tickets:approvals.view',
                            'app:tiny_tickets:approvals.decide',
                            'app:tiny_tickets:service_requests.approve',
                        ],
                    ],
                ],
                'app:work_plaza:product_manager' => [
                    'id' => 'app:work_plaza:product_manager', 'label' => 'Work Plaza Product Inventory Manager',
                    'description' => 'Reviews and corrects Work Plaza user product/subscription inventory entries within assigned tenant/team/owner/consuming scope, including quantities and stale or ghost entries.',
                    'capabilities' => ['app:work_plaza:portal.read', 'app:work_plaza:products.manage', 'app:work_plaza:products.remove'],
                    'allowedScopes' => $scopes, 'allowedActorKinds' => $actors,
                    'metadata' => ['rank' => 25, 'color' => 'info'],
                ],
                'app:work_plaza:offering_owner' => [
                    'id' => 'app:work_plaza:offering_owner', 'label' => 'Work Plaza Offering Owner',
                    'description' => 'Maintains the Work Plaza catalogue offerings they own: forms, pricing lines, billing cadence, removal mapping and lifecycle; cannot manage others offerings or reassign ownership.',
                    'capabilities' => ['app:work_plaza:portal.read', 'app:work_plaza:catalogue.manageOwn'],
                    'allowedScopes' => $scopes, 'allowedActorKinds' => $actors,
                    'metadata' => [
                        'rank' => 29, 'color' => 'primary',
                        'authContextPermissions' => ['app:tiny_tickets:service_catalog.manageOwn'],
                    ],
                ],
                'app:work_plaza:tenant_admin' => [
                    'id' => 'app:work_plaza:tenant_admin', 'label' => 'Work Plaza tenant administrator',
                    'description' => 'Derived administrator binding for tenant administrators; not directly assignable.',
                    'capabilities' => array_column($capabilities, 'id'),
                    'allowedScopes' => ['tenant', 'all_tenants', 'platform', 'global'],
                    'allowedActorKinds' => ['user', 'service_account'],
                    'metadata' => ['assignable' => false, 'rank' => 50, 'color' => 'primary'],
                ],
            ],
        ]];

        $attributes = [
            ['id' => 'app:work_plaza:attr.actor.team_ids', 'label' => 'Work Plaza actor teams', 'namespace' => 'team', 'type' => 'string_list', 'source' => 'context'],
            ['id' => 'app:work_plaza:attr.actor.member_teams', 'label' => 'Work Plaza member teams', 'namespace' => 'team', 'type' => 'string_list', 'source' => 'context'],
            ['id' => 'app:work_plaza:attr.actor.manager_teams', 'label' => 'Work Plaza managed teams', 'namespace' => 'team', 'type' => 'string_list', 'source' => 'context'],
            ['id' => 'app:work_plaza:attr.catalogue.category', 'label' => 'Active catalogue category', 'namespace' => 'environment', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:work_plaza:attr.catalogue.offering_id', 'label' => 'Active catalogue offering', 'namespace' => 'resource', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:work_plaza:attr.workspace.type', 'label' => 'Active portal workspace type', 'namespace' => 'environment', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:work_plaza:attr.workspace.id', 'label' => 'Active portal workspace id', 'namespace' => 'environment', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:work_plaza:attr.requester.email', 'label' => 'Portal requester email', 'namespace' => 'subject', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:work_plaza:attr.approval.step_status', 'label' => 'Approval step status', 'namespace' => 'workflow', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:work_plaza:attr.approval.parent_status', 'label' => 'Approval parent status', 'namespace' => 'workflow', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:work_plaza:attr.product.owner_id', 'label' => 'Product owner id', 'namespace' => 'resource', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:work_plaza:attr.product.owner_team_id', 'label' => 'Product owner team id', 'namespace' => 'resource', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:work_plaza:attr.product.shared_team_ids', 'label' => 'Product shared teams', 'namespace' => 'resource', 'type' => 'string_list', 'source' => 'context'],
        ];
        $relations = [
            ['id' => 'app:work_plaza:rel.manager_teams', 'label' => 'Manager teams', 'fromType' => 'principal', 'toType' => 'team', 'scopeKind' => 'team', 'traversal' => 'direct', 'resolver' => 'membership', 'maxDepth' => 1],
            ['id' => 'app:work_plaza:rel.member_teams', 'label' => 'Member teams', 'fromType' => 'principal', 'toType' => 'team', 'scopeKind' => 'team', 'traversal' => 'direct', 'resolver' => 'membership', 'maxDepth' => 1],
            ['id' => 'app:work_plaza:rel.owner_teams', 'label' => 'Product owner teams', 'fromType' => '*', 'toType' => 'team', 'scopeKind' => 'owner', 'traversal' => 'direct', 'resolver' => 'ownership', 'maxDepth' => 1],
            ['id' => 'app:work_plaza:rel.shared_teams', 'label' => 'Product shared teams', 'fromType' => '*', 'toType' => 'team', 'scopeKind' => 'consuming_team', 'traversal' => 'direct', 'resolver' => 'sharing', 'maxDepth' => 1],
        ];
        $contextProviders = [[
            'id' => 'app:work_plaza:context.portal', 'label' => 'Work Plaza portal/catalogue/approval context', 'source' => 'app',
            'description' => 'Supplies active catalogue/workspace/requester/approval-step and product ownership/team context.',
            'attributes' => array_column($attributes, 'id'),
            'relations' => array_column($relations, 'id'),
        ]];

        $screen = static function (string $id, string $object, string $kind, string $title, array $metadata, array $extra = []): array {
            return array_merge(['id' => 'app:work_plaza:screen.' . $id, 'object' => $object, 'kind' => $kind, 'title' => $title, 'metadata' => $metadata], $extra);
        };
        $nav = static fn (string $group, string $key, string $label, string $icon, int $order): array => [
            'group' => $group, 'key' => $key, 'label' => $label, 'icon' => $icon, 'order' => $order,
        ];
        $slot = static fn (string $id, string $region, string $component, string $label, array $metadata = []): array => [
            'id' => $id, 'region' => $region, 'component' => $component, 'kind' => 'custom', 'label' => $label, 'metadata' => $metadata,
        ];
        $screens = [
            $screen('offerings', $objectId('offering'), 'custom', 'Work Plaza', [
                'route' => '/plaza', 'operation' => 'list',
                'nav' => $nav('portal', 'offerings', 'Offerings', 'bi-shop-window', 10),
            ], ['slots' => [$slot('offerings_portal', 'main', 'work-plaza-offerings', 'Work Plaza offerings')]]),
            $screen('requests', $objectId('request'), 'custom', 'My requests', [
                'route' => '/plaza/requests', 'operation' => 'list',
                'nav' => $nav('portal', 'requests', 'My requests', 'bi-cart-check', 20),
            ], ['slots' => [$slot('requests_portal', 'main', 'work-plaza-requests', 'My requests')]]),
            $screen('products', $objectId('product'), 'custom', 'My products', [
                'route' => '/plaza/products', 'operation' => 'list',
                'nav' => $nav('portal', 'products', 'My products', 'bi-box-seam', 30),
            ], ['slots' => [$slot('products_portal', 'main', 'work-plaza-products', 'My products')]]),
            $screen('incidents', $objectId('incident'), 'custom', 'My incidents', [
                'route' => '/plaza/incidents', 'operation' => 'list',
                'nav' => $nav('portal', 'incidents', 'My incidents', 'bi-ticket-perforated', 40),
            ], ['slots' => [$slot('incidents_portal', 'main', 'work-plaza-incidents', 'My incidents')]]),
            $screen('approvals', $objectId('approval'), 'custom', 'Approvals', [
                'route' => '/plaza/approvals', 'operation' => 'list',
                'nav' => $nav('portal', 'approvals', 'Approvals', 'bi-check2-square', 50),
            ], ['slots' => [$slot('approvals_portal', 'main', 'work-plaza-approvals', 'Approvals')]]),
            $screen('feedback', $objectId('feedback'), 'custom', 'Feedback', [
                'route' => '/plaza/feedback', 'operation' => 'list',
                'nav' => $nav('portal', 'feedback', 'Feedback', 'bi-chat-heart', 60),
            ], ['slots' => [$slot('feedback_portal', 'main', 'work-plaza-feedback', 'Feedback')]]),
            $screen('help', $objectId('help'), 'custom', 'Help', [
                'route' => '/plaza/help', 'operation' => 'list',
                'nav' => $nav('portal', 'help', 'Help', 'bi-question-circle', 70),
            ], ['slots' => [$slot('help_portal', 'main', 'work-plaza-help', 'Help')]]),
            $screen('product_inventory', $objectId('product'), 'list', 'Product inventory', [
                'route' => '/plaza/admin/products', 'operation' => 'manage_list',
                'nav' => $nav('administration', 'product-inventory', 'Product inventory', 'bi-boxes', 80),
            ]),
        ];

        return [
            'appId' => 'work_plaza',
            'schemaVersion' => 1,
            'modelVersion' => '2026.12',
            'objects' => $objects,
            'capabilities' => $capabilities,
            'rolePacks' => $rolePacks,
            'roleSlots' => [],
            'attributes' => $attributes,
            'relations' => $relations,
            'contextProviders' => $contextProviders,
            'screens' => $screens,
            'routes' => [],
            'metadata' => [
                'apiPrefix' => '/api/plaza',
                'landing' => 'app:work_plaza:screen.offerings',
                'navigationGroups' => [
                    ['id' => 'portal', 'label' => 'Self-service', 'icon' => 'bi-compass', 'order' => 10],
                    ['id' => 'administration', 'label' => 'Administration', 'icon' => 'bi-gear', 'order' => 20],
                ],
            ],
        ];
    }
}
