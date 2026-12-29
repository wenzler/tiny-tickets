<?php

declare(strict_types=1);

namespace TinyTickets\Apps;

/**
 * Declarative Sale Sail AppModel: objects, capabilities, app-owned role pack,
 * ownership/manager context providers, queries, screens and routes. Runtime
 * method/route handlers are bound by SaleSailAppProvider.
 */
final class SaleSailAppModel
{
    /** @param callable(string,string,string): mixed $handler @param callable(string): mixed $routeHandler */
    public static function definition(callable $handler, callable $routeHandler): array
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
        $query = static function (array $filters, array $search = [], array $sorts = [], string $defaultSort = 'updatedAt', string $defaultOrder = 'desc') use ($scopes): array {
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
                'defaultLimit' => 25,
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
        $objectId = static fn (string $name): string => 'app:sale_sail:' . $name;
        $recordFields = static function (array $specific, array $list = []) use ($fields): array {
            return array_merge([
                'id', 'tenantId', 'ownerId', 'ownerTeamId' => ['type' => 'reference'], 'sharedWith' => ['type' => 'json'],
                'createdAt' => ['type' => 'datetime'], 'updatedAt' => ['type' => 'datetime'],
            ], $fields($specific));
        };
        $ownership = ['ownerId', 'ownerTeamId', 'sharedWith'];

        $leadFields = $recordFields([
            'companyId' => ['type' => 'reference'], 'contactId' => ['type' => 'reference'],
            'companyName', 'contactName', 'email', 'phone', 'jobTitle',
            'source' => ['type' => 'enum', 'metadata' => ['enum' => ['outbound_call', 'inbound_email', 'referral', 'web', 'event', 'manual', 'existing_customer']]],
            'status' => ['type' => 'enum', 'metadata' => ['enum' => ['new', 'working', 'qualified', 'converted', 'disqualified']]],
            'rating' => ['type' => 'enum', 'metadata' => ['enum' => ['hot', 'warm', 'cold']]],
            'estimatedValue' => ['type' => 'number'], 'currency', 'notes', 'nextStep', 'checklist' => ['type' => 'json'],
            'convertedOrganisationId' => ['type' => 'reference'], 'convertedContactId' => ['type' => 'reference'],
            'convertedContractId' => ['type' => 'reference'], 'convertedOpportunityId' => ['type' => 'reference'],
            'convertedAt' => ['type' => 'datetime'], 'lastContactAt' => ['type' => 'datetime'],
            'interest', 'callbackAt' => ['type' => 'datetime'], 'callReason', 'timeline', 'budget',
            'nextActionAt' => ['type' => 'datetime'], 'nextActionType', 'callAttempts' => ['type' => 'integer'],
            'bestCallTime', 'doNotCall' => ['type' => 'boolean'], 'currentSolution', 'stakeholders',
            'campaignId' => ['type' => 'reference'], 'companyNotes', 'contactNotes', 'callScriptOverride',
            'employees', 'annualTurnover', 'profitTrend', 'keyPeople', 'referrerName', 'referrerEmail',
            'referrerPhone', 'referredFromLeadId' => ['type' => 'reference'], 'teamName', 'ownerName',
            'checklistDone' => ['type' => 'integer'], 'checklistTotal' => ['type' => 'integer'],
            'checklistComplete' => ['type' => 'boolean'], 'transferReady' => ['type' => 'boolean'],
            'checklistState' => ['type' => 'json'], 'assistantPrompt', 'assistantPromptState' => ['type' => 'json'],
            'activities' => ['type' => 'json'], 'opportunities' => ['type' => 'json'], 'offers' => ['type' => 'json'],
            'permissions' => ['type' => 'json'], 'access' => ['type' => 'json'], 'ownership' => ['type' => 'json'],
            'company' => ['type' => 'json'], 'contact' => ['type' => 'json'], 'onboarding' => ['type' => 'json'],
            'nextActionOverdue' => ['type' => 'boolean'], 'stale' => ['type' => 'boolean'], 'staleDays' => ['type' => 'integer'],
        ]);
        $opportunityFields = $recordFields([
            'leadId' => ['type' => 'reference'], 'name', 'companyName', 'contactName', 'email',
            'stage' => ['type' => 'enum', 'metadata' => ['enum' => ['prospecting', 'qualification', 'proposal', 'negotiation', 'won', 'lost']]],
            'amount' => ['type' => 'number'], 'currency', 'probability' => ['type' => 'integer'],
            'expectedCloseDate' => ['type' => 'datetime'], 'nextStep', 'notes', 'lostReason', 'winReason',
            'checklist' => ['type' => 'json'], 'closedAt' => ['type' => 'datetime'],
            'convertedOrganisationId' => ['type' => 'reference'], 'convertedContactId' => ['type' => 'reference'],
            'convertedContractId' => ['type' => 'reference'], 'convertedAt' => ['type' => 'datetime'],
            'weightedAmount' => ['type' => 'number'], 'conversionReady' => ['type' => 'boolean'],
            'converted' => ['type' => 'boolean'], 'teamName', 'ownerName', 'lead' => ['type' => 'json'],
            'activities' => ['type' => 'json'], 'offers' => ['type' => 'json'], 'onboarding' => ['type' => 'json'],
            'checklistState' => ['type' => 'json'], 'assistantPrompt', 'assistantPromptState' => ['type' => 'json'],
            'permissions' => ['type' => 'json'], 'access' => ['type' => 'json'], 'ownership' => ['type' => 'json'],
        ]);
        $offerFields = $recordFields([
            'leadId' => ['type' => 'reference'], 'opportunityId' => ['type' => 'reference'], 'title',
            'amount' => ['type' => 'number'], 'currency',
            'status' => ['type' => 'enum', 'metadata' => ['enum' => ['draft', 'pending_approval', 'changes_requested', 'prepared', 'sent', 'accepted', 'declined', 'superseded']]],
            'notes', 'bodyText', 'offerType' => ['type' => 'enum', 'metadata' => ['enum' => ['preliminary', 'formal']]],
            'offerTypeRequiresPdf' => ['type' => 'boolean'], 'submittedById' => ['type' => 'reference'],
            'submittedAt' => ['type' => 'datetime'], 'decidedById' => ['type' => 'reference'],
            'decidedAt' => ['type' => 'datetime'], 'decisionNote', 'sentAt' => ['type' => 'datetime'],
            'sentById' => ['type' => 'reference'], 'sentMailMessageId' => ['type' => 'reference'],
            'sentMailThreadId' => ['type' => 'reference'], 'mailStatus', 'mailError', 'selfApproved' => ['type' => 'boolean'],
            'submittedByName', 'decidedByName', 'sentByName', 'opportunityName', 'recipientEmail',
            'ownerName', 'attachments' => ['type' => 'json'], 'permissions' => ['type' => 'json'],
            'access' => ['type' => 'json'], 'ownerTeamId' => ['type' => 'reference'],
        ]);
        $companyFields = $recordFields([
            'name', 'website', 'industry', 'phone', 'city', 'country',
            'status' => ['type' => 'enum', 'metadata' => ['enum' => ['prospect', 'active', 'dormant']]],
            'source', 'description', 'convertedOrganisationId' => ['type' => 'reference'],
            'convertedAt' => ['type' => 'datetime'], 'teamName', 'contactCount' => ['type' => 'integer'],
            'leadCount' => ['type' => 'integer'], 'primaryOwnerName', 'collision' => ['type' => 'json'],
            'converted' => ['type' => 'boolean'], 'access' => ['type' => 'json'], 'ownership' => ['type' => 'json'],
        ]);
        $contactFields = $recordFields([
            'companyId' => ['type' => 'reference'], 'name', 'email', 'phone', 'jobTitle', 'notes', 'source',
            'convertedContactId' => ['type' => 'reference'], 'convertedAt' => ['type' => 'datetime'],
            'companyName', 'teamName', 'primaryOwnerName', 'collision' => ['type' => 'json'],
            'converted' => ['type' => 'boolean'], 'access' => ['type' => 'json'], 'ownership' => ['type' => 'json'],
        ]);
        $activityFields = $recordFields([
            'leadId' => ['type' => 'reference'], 'opportunityId' => ['type' => 'reference'], 'type', 'direction',
            'subject', 'body', 'dueAt' => ['type' => 'datetime'], 'done' => ['type' => 'boolean'],
            'completedAt' => ['type' => 'datetime'], 'source', 'externalId', 'ownerName', 'leadLabel',
            'opportunityLabel', 'activityLabel', 'access' => ['type' => 'json'], 'permissions' => ['type' => 'json'],
        ]);
        $campaignFields = $recordFields([
            'name', 'product', 'context', 'keyMessages', 'objectionHandling', 'callScript', 'materials' => ['type' => 'json'],
            'infoPackageSubject', 'infoPackageBody', 'leadCount' => ['type' => 'integer'],
            'openLeadCount' => ['type' => 'integer'], 'access' => ['type' => 'json'],
        ]);
        $threadFields = $recordFields([
            'subject', 'leadId' => ['type' => 'reference'], 'opportunityId' => ['type' => 'reference'],
            'companyId' => ['type' => 'reference'], 'contactId' => ['type' => 'reference'],
            'lastMessageAt' => ['type' => 'datetime'], 'messageCount' => ['type' => 'integer'],
            'messages' => ['type' => 'json'], 'ownerName', 'teamName', 'sharingMode',
            'ownership' => ['type' => 'json'], 'permissions' => ['type' => 'json'], 'access' => ['type' => 'json'],
        ]);
        $messageFields = $recordFields([
            'threadId' => ['type' => 'reference'], 'subject', 'bodyText', 'htmlBody', 'direction', 'status',
            'toEmails' => ['type' => 'json'], 'ccEmails' => ['type' => 'json'], 'fromEmail', 'fromName',
            'messageId', 'inReplyTo', 'references' => ['type' => 'json'], 'accountId' => ['type' => 'reference'],
            'sentAt' => ['type' => 'datetime'], 'queuedAt' => ['type' => 'datetime'], 'error',
            'attempts' => ['type' => 'integer'], 'transport', 'leaseToken', 'leaseExpiresAt' => ['type' => 'datetime'],
            'attachments' => ['type' => 'json'], 'permissions' => ['type' => 'json'], 'access' => ['type' => 'json'],
        ]);
        $settingsFields = $fields([
            'id', 'tenantId', 'defaultAccountId', 'allowedDomains' => ['type' => 'json'],
            'unknownSenderPolicy', 'sharingMode', 'freeMailDomains' => ['type' => 'json'],
            'knownDomains' => ['type' => 'json'], 'accounts' => ['type' => 'json'],
            'outboundAccounts' => ['type' => 'json'], 'agents' => ['type' => 'json'],
            'permissions' => ['type' => 'json'], 'access' => ['type' => 'json'],
        ]);
        $reportFields = $fields([
            'id', 'tenantId', 'leads' => ['type' => 'json'], 'opportunities' => ['type' => 'json'],
            'activities' => ['type' => 'json'], 'pipeline' => ['type' => 'json'], 'byOwner' => ['type' => 'json'],
            'byTeam' => ['type' => 'json'], 'forecast' => ['type' => 'json'], 'checklist' => ['type' => 'json'],
            'ownerFilter', 'teamFilter', 'generatedAt' => ['type' => 'datetime'], 'access' => ['type' => 'json'],
        ]);
        $queueFields = $fields([
            'id', 'tenantId', 'ownerId' => ['type' => 'reference'], 'items' => ['type' => 'json'],
            'contacts' => ['type' => 'json'], 'waitUntil' => ['type' => 'datetime'],
            'scheduledCount' => ['type' => 'integer'], 'completedCount' => ['type' => 'integer'],
            'serverNow' => ['type' => 'datetime'], 'permissions' => ['type' => 'json'], 'access' => ['type' => 'json'],
        ]);
        $overviewFields = $fields([
            'id', 'tenantId', 'counts' => ['type' => 'json'], 'pipeline' => ['type' => 'json'],
            'checklist' => ['type' => 'json'], 'recentLeads' => ['type' => 'json'],
            'recentActivities' => ['type' => 'json'], 'template' => ['type' => 'json'],
            'permissions' => ['type' => 'json'], 'access' => ['type' => 'json'],
        ]);

        $objects = [
            [
                'id' => $objectId('overview'), 'label' => 'Sale Sail overview', 'icon' => 'bi-speedometer2',
                'fields' => $overviewFields, 'methods' => [
                    $method($objectId('overview'), 'summary', 'GET', '/api/sale-sail/overview', 'app:sale_sail:view', 'overview'),
                    $method($objectId('overview'), 'customers', 'GET', '/api/sale-sail/customers', 'app:sale_sail:view', 'customers'),
                ],
            ],
            [
                'id' => $objectId('lead'), 'label' => 'Lead', 'icon' => 'bi-person-lines-fill',
                'scope' => 'tenant', 'fields' => $leadFields, 'ownershipFields' => $ownership,
                'forms' => ['create' => 'sale_sail_lead', 'edit' => 'sale_sail_lead'],
                'storage' => 'sale_sail_leads.json',
                'lifecycle' => ['delete' => true],
                'methods' => [
                    $method($objectId('lead'), 'list', 'GET', '/api/sale-sail/leads', 'app:sale_sail:view', 'lead.list', [
                        'ownershipFields' => $ownership,
                        'query' => $query([
                            'status' => ['field' => 'status', 'operators' => ['eq', 'in']],
                            'search' => ['field' => 'companyName', 'operators' => ['eq', 'like', 'prefix']],
                            'q' => ['field' => 'companyName', 'operators' => ['eq', 'like', 'prefix']],
                            'reminder' => ['field' => 'status', 'operators' => ['eq', 'in']],
                            'ownerId' => ['field' => 'ownerId', 'operators' => ['eq', 'in']],
                            'owner' => ['field' => 'ownerId', 'operators' => ['eq', 'in']],
                            'ownerTeamId' => ['field' => 'ownerTeamId', 'operators' => ['eq', 'in']],
                            'teamId' => ['field' => 'ownerTeamId', 'operators' => ['eq', 'in']],
                        ], ['companyName', 'contactName', 'email'], ['updatedAt', 'createdAt', 'status', 'companyName']),
                    ]),
                    $method($objectId('lead'), 'create', 'POST', '/api/sale-sail/leads', 'app:sale_sail:manage', 'lead.create', [
                        'ownershipFields' => $ownership, 'input' => ['form' => 'sale_sail_lead'],
                        'action' => ['placement' => 'global', 'label' => 'New lead', 'icon' => 'bi-plus-lg'],
                    ]),
                    $method($objectId('lead'), 'read', 'GET', '/api/sale-sail/leads/{id}', 'app:sale_sail:view', 'lead.read', ['ownershipFields' => $ownership]),
                    $method($objectId('lead'), 'update', 'PATCH', '/api/sale-sail/leads/{id}', 'app:sale_sail:manage', 'lead.update', [
                        'ownershipFields' => $ownership, 'input' => ['form' => 'sale_sail_lead'],
                        'action' => ['placement' => 'detail', 'label' => 'Edit lead'],
                    ]),
                    $method($objectId('lead'), 'delete', 'DELETE', '/api/sale-sail/leads/{id}', 'app:sale_sail:manage', 'lead.delete', [
                        'ownershipFields' => $ownership, 'action' => ['placement' => 'row', 'label' => 'Delete lead', 'confirmation' => 'Delete this lead?'],
                    ]),
                    $method($objectId('lead'), 'checklist', 'POST', '/api/sale-sail/leads/{id}/checklist/{itemId}', 'app:sale_sail:manage', 'lead.checklist', ['ownershipFields' => $ownership, 'action' => ['placement' => 'detail', 'label' => 'Update checklist']]),
                    $method($objectId('lead'), 'claim', 'POST', '/api/sale-sail/leads/{id}/claim', 'app:sale_sail:manage', 'lead.claim', ['ownershipFields' => $ownership, 'action' => ['placement' => 'row', 'label' => 'Claim lead']]),
                    $method($objectId('lead'), 'assign', 'POST', '/api/sale-sail/leads/{id}/assign', 'app:sale_sail:manage', 'lead.assign', ['ownershipFields' => $ownership, 'action' => ['placement' => 'detail', 'label' => 'Assign lead']]),
                    $method($objectId('lead'), 'transfer', 'POST', '/api/sale-sail/leads/{id}/transfer', 'app:sale_sail:transfer', 'lead.transfer', [
                        'ownershipFields' => $ownership, 'input' => ['form' => 'sale_sail_transfer'],
                        'action' => ['placement' => 'detail', 'label' => 'Transfer lead', 'confirmation' => 'Convert this lead into a Tiny Tickets customer?'],
                    ]),
                    $method($objectId('lead'), 'checklist_template', 'GET', '/api/sale-sail/checklist', 'app:sale_sail:view', 'checklist.template'),
                    $method($objectId('lead'), 'cold_calling_lead', 'GET', '/api/sale-sail/cold-calling/leads/{id}', 'app:sale_sail:view', 'lead.cold_calling_lead', ['ownershipFields' => $ownership]),
                    $method($objectId('lead'), 'cold_calling_outcome', 'POST', '/api/sale-sail/cold-calling/leads/{id}/outcome', 'app:sale_sail:manage', 'lead.cold_calling_outcome', ['ownershipFields' => $ownership]),
                    $method($objectId('lead'), 'refer_cold_call', 'POST', '/api/sale-sail/cold-calling/leads/{id}/refer', 'app:sale_sail:manage', 'lead.refer_cold_call', ['ownershipFields' => $ownership, 'input' => ['form' => 'sale_sail_referral']]),
                ],
            ],
            [
                'id' => $objectId('opportunity'), 'label' => 'Opportunity', 'icon' => 'bi-graph-up-arrow',
                'scope' => 'tenant', 'fields' => $opportunityFields, 'ownershipFields' => $ownership,
                'forms' => ['create' => 'sale_sail_opportunity', 'edit' => 'sale_sail_opportunity'],
                'storage' => 'sale_sail_opportunities.json',
                'lifecycle' => ['delete' => true],
                'methods' => [
                    $method($objectId('opportunity'), 'list', 'GET', '/api/sale-sail/opportunities', 'app:sale_sail:view', 'opportunity.list', [
                        'ownershipFields' => $ownership,
                        'query' => $query([
                            'stage' => ['field' => 'stage', 'operators' => ['eq', 'in']],
                            'search' => ['field' => 'name', 'operators' => ['eq', 'like', 'prefix']],
                            'q' => ['field' => 'name', 'operators' => ['eq', 'like', 'prefix']],
                            'ownerId' => ['field' => 'ownerId', 'operators' => ['eq', 'in']],
                            'owner' => ['field' => 'ownerId', 'operators' => ['eq', 'in']],
                            'ownerTeamId' => ['field' => 'ownerTeamId', 'operators' => ['eq', 'in']],
                            'teamId' => ['field' => 'ownerTeamId', 'operators' => ['eq', 'in']],
                        ], ['name', 'companyName', 'contactName', 'email'], ['updatedAt', 'createdAt', 'stage', 'amount', 'name']),
                    ]),
                    $method($objectId('opportunity'), 'create', 'POST', '/api/sale-sail/opportunities', 'app:sale_sail:manage', 'opportunity.create', [
                        'ownershipFields' => $ownership, 'input' => ['form' => 'sale_sail_opportunity'],
                        'action' => ['placement' => 'global', 'label' => 'New opportunity', 'icon' => 'bi-plus-lg'],
                    ]),
                    $method($objectId('opportunity'), 'read', 'GET', '/api/sale-sail/opportunities/{id}', 'app:sale_sail:view', 'opportunity.read', ['ownershipFields' => $ownership]),
                    $method($objectId('opportunity'), 'update', 'PATCH', '/api/sale-sail/opportunities/{id}', 'app:sale_sail:manage', 'opportunity.update', [
                        'ownershipFields' => $ownership, 'input' => ['form' => 'sale_sail_opportunity'],
                        'action' => ['placement' => 'detail', 'label' => 'Edit opportunity'],
                    ]),
                    $method($objectId('opportunity'), 'delete', 'DELETE', '/api/sale-sail/opportunities/{id}', 'app:sale_sail:manage', 'opportunity.delete', [
                        'ownershipFields' => $ownership, 'action' => ['placement' => 'row', 'label' => 'Delete opportunity', 'confirmation' => 'Delete this opportunity?'],
                    ]),
                    $method($objectId('opportunity'), 'checklist', 'POST', '/api/sale-sail/opportunities/{id}/checklist/{itemId}', 'app:sale_sail:manage', 'opportunity.checklist', ['ownershipFields' => $ownership]),
                    $method($objectId('opportunity'), 'claim', 'POST', '/api/sale-sail/opportunities/{id}/claim', 'app:sale_sail:manage', 'opportunity.claim', ['ownershipFields' => $ownership, 'action' => ['placement' => 'row', 'label' => 'Claim opportunity']]),
                    $method($objectId('opportunity'), 'assign', 'POST', '/api/sale-sail/opportunities/{id}/assign', 'app:sale_sail:manage', 'opportunity.assign', ['ownershipFields' => $ownership, 'action' => ['placement' => 'detail', 'label' => 'Assign opportunity']]),
                    $method($objectId('opportunity'), 'transfer', 'POST', '/api/sale-sail/opportunities/{id}/transfer', 'app:sale_sail:transfer', 'opportunity.transfer', [
                        'ownershipFields' => $ownership, 'input' => ['form' => 'sale_sail_transfer'],
                        'action' => ['placement' => 'detail', 'label' => 'Convert opportunity'],
                    ]),
                ],
            ],
            [
                'id' => $objectId('offer'), 'label' => 'Offer', 'icon' => 'bi-file-earmark-text',
                'scope' => 'tenant', 'fields' => $offerFields, 'ownershipFields' => ['ownerId', 'ownerTeamId'],
                'forms' => ['create' => 'sale_sail_offer', 'edit' => 'sale_sail_offer'],
                'storage' => 'sale_sail_offers.json',
                'lifecycle' => ['delete' => true],
                'methods' => [
                    $method($objectId('offer'), 'list', 'GET', '/api/sale-sail/offers', 'app:sale_sail:view', 'offer.list', [
                        'ownershipFields' => ['ownerId', 'ownerTeamId'],
                        'query' => $query([
                            'leadId' => ['field' => 'leadId', 'operators' => ['eq', 'in']],
                            'opportunityId' => ['field' => 'opportunityId', 'operators' => ['eq', 'in']],
                            'status' => ['field' => 'status', 'operators' => ['eq', 'in']],
                        ], [], ['createdAt', 'updatedAt', 'amount', 'status'], 'createdAt', 'desc'),
                    ]),
                    $method($objectId('offer'), 'create', 'POST', '/api/sale-sail/offers', 'app:sale_sail:manage', 'offer.create', [
                        'ownershipFields' => ['ownerId', 'ownerTeamId'], 'input' => ['form' => 'sale_sail_offer'],
                        'action' => ['placement' => 'global', 'label' => 'New offer', 'icon' => 'bi-plus-lg'],
                    ]),
                    $method($objectId('offer'), 'read', 'GET', '/api/sale-sail/offers/{id}', 'app:sale_sail:view', 'offer.read', ['ownershipFields' => ['ownerId', 'ownerTeamId']]),
                    $method($objectId('offer'), 'update', 'PATCH', '/api/sale-sail/offers/{id}', 'app:sale_sail:manage', 'offer.update', [
                        'ownershipFields' => ['ownerId', 'ownerTeamId'], 'input' => ['form' => 'sale_sail_offer'],
                        'action' => ['placement' => 'detail', 'label' => 'Edit offer'],
                    ]),
                    $method($objectId('offer'), 'delete', 'DELETE', '/api/sale-sail/offers/{id}', 'app:sale_sail:manage', 'offer.delete', [
                        'ownershipFields' => ['ownerId', 'ownerTeamId'], 'action' => ['placement' => 'row', 'label' => 'Delete offer', 'confirmation' => 'Delete this offer?'],
                    ]),
                    $method($objectId('offer'), 'submit', 'POST', '/api/sale-sail/offers/{id}/submit', 'app:sale_sail:manage', 'offer.submit', ['ownershipFields' => ['ownerId', 'ownerTeamId'], 'action' => ['placement' => 'detail', 'label' => 'Submit offer']]),
                    $method($objectId('offer'), 'approve', 'POST', '/api/sale-sail/offers/{id}/approve', 'app:sale_sail:offers.approve', 'offer.approve', [
                        'ownershipFields' => ['ownerId', 'ownerTeamId'],
                        'obligations' => [['type' => 'four_eyes']],
                        'input' => ['form' => 'sale_sail_reason'], 'action' => ['placement' => 'detail', 'label' => 'Approve offer'],
                    ]),
                    $method($objectId('offer'), 'request_changes', 'POST', '/api/sale-sail/offers/{id}/request-changes', 'app:sale_sail:offers.approve', 'offer.request_changes', [
                        'ownershipFields' => ['ownerId', 'ownerTeamId'],
                        'obligations' => [['type' => 'four_eyes']],
                        'input' => ['form' => 'sale_sail_reason'], 'action' => ['placement' => 'detail', 'label' => 'Request changes'],
                    ]),
                    $method($objectId('offer'), 'send', 'POST', '/api/sale-sail/offers/{id}/send', 'app:sale_sail:manage', 'offer.send', ['ownershipFields' => ['ownerId', 'ownerTeamId'], 'action' => ['placement' => 'detail', 'label' => 'Send offer']]),
                ],
            ],
            [
                'id' => $objectId('company'), 'label' => 'Prospect company', 'icon' => 'bi-buildings',
                'scope' => 'tenant', 'fields' => $companyFields, 'ownershipFields' => ['ownerTeamId', 'sharedWith'],
                'forms' => ['create' => 'sale_sail_company', 'edit' => 'sale_sail_company'],
                'storage' => 'sale_sail_companies.json',
                'methods' => [
                    $method($objectId('company'), 'list', 'GET', '/api/sale-sail/companies', 'app:sale_sail:view', 'company.list', [
                        'ownershipFields' => ['ownerTeamId', 'sharedWith'],
                        'query' => $query([
                            'search' => ['field' => 'name', 'operators' => ['eq', 'like', 'prefix']],
                            'q' => ['field' => 'name', 'operators' => ['eq', 'like', 'prefix']],
                            'ownerTeamId' => ['field' => 'ownerTeamId', 'operators' => ['eq', 'in']],
                            'teamId' => ['field' => 'ownerTeamId', 'operators' => ['eq', 'in']],
                        ], ['name', 'website', 'industry'], ['updatedAt', 'name']),
                    ]),
                    $method($objectId('company'), 'create', 'POST', '/api/sale-sail/companies', 'app:sale_sail:manage', 'company.create', ['ownershipFields' => ['ownerTeamId', 'sharedWith'], 'input' => ['form' => 'sale_sail_company'], 'action' => ['placement' => 'global', 'label' => 'New company', 'icon' => 'bi-plus-lg']]),
                    $method($objectId('company'), 'read', 'GET', '/api/sale-sail/companies/{id}', 'app:sale_sail:view', 'company.read', ['ownershipFields' => ['ownerTeamId', 'sharedWith']]),
                    $method($objectId('company'), 'update', 'PATCH', '/api/sale-sail/companies/{id}', 'app:sale_sail:manage', 'company.update', ['ownershipFields' => ['ownerTeamId', 'sharedWith'], 'input' => ['form' => 'sale_sail_company'], 'action' => ['placement' => 'detail', 'label' => 'Edit company']]),
                    $method($objectId('company'), 'delete', 'DELETE', '/api/sale-sail/companies/{id}', 'app:sale_sail:manage', 'company.delete', ['ownershipFields' => ['ownerTeamId', 'sharedWith'], 'action' => ['placement' => 'row', 'label' => 'Delete company', 'confirmation' => 'Delete this company?']]),
                ],
            ],
            [
                'id' => $objectId('contact'), 'label' => 'Prospect contact', 'icon' => 'bi-person-lines-fill',
                'scope' => 'tenant', 'fields' => $contactFields, 'ownershipFields' => ['ownerTeamId', 'sharedWith'],
                'forms' => ['create' => 'sale_sail_contact', 'edit' => 'sale_sail_contact'],
                'storage' => 'sale_sail_contacts.json',
                'methods' => [
                    $method($objectId('contact'), 'list', 'GET', '/api/sale-sail/contacts', 'app:sale_sail:view', 'contact.list', [
                        'ownershipFields' => ['ownerTeamId', 'sharedWith'],
                        'query' => $query([
                            'search' => ['field' => 'name', 'operators' => ['eq', 'like', 'prefix']],
                            'q' => ['field' => 'name', 'operators' => ['eq', 'like', 'prefix']],
                            'ownerTeamId' => ['field' => 'ownerTeamId', 'operators' => ['eq', 'in']],
                            'teamId' => ['field' => 'ownerTeamId', 'operators' => ['eq', 'in']],
                        ], ['name', 'email', 'jobTitle'], ['updatedAt', 'name']),
                    ]),
                    $method($objectId('contact'), 'create', 'POST', '/api/sale-sail/contacts', 'app:sale_sail:manage', 'contact.create', ['ownershipFields' => ['ownerTeamId', 'sharedWith'], 'input' => ['form' => 'sale_sail_contact'], 'action' => ['placement' => 'global', 'label' => 'New contact', 'icon' => 'bi-plus-lg']]),
                    $method($objectId('contact'), 'read', 'GET', '/api/sale-sail/contacts/{id}', 'app:sale_sail:view', 'contact.read', ['ownershipFields' => ['ownerTeamId', 'sharedWith']]),
                    $method($objectId('contact'), 'update', 'PATCH', '/api/sale-sail/contacts/{id}', 'app:sale_sail:manage', 'contact.update', ['ownershipFields' => ['ownerTeamId', 'sharedWith'], 'input' => ['form' => 'sale_sail_contact'], 'action' => ['placement' => 'detail', 'label' => 'Edit contact']]),
                    $method($objectId('contact'), 'delete', 'DELETE', '/api/sale-sail/contacts/{id}', 'app:sale_sail:manage', 'contact.delete', ['ownershipFields' => ['ownerTeamId', 'sharedWith'], 'action' => ['placement' => 'row', 'label' => 'Delete contact', 'confirmation' => 'Delete this contact?']]),
                ],
            ],
            [
                'id' => $objectId('activity'), 'label' => 'Activity', 'icon' => 'bi-activity',
                'scope' => 'tenant', 'fields' => $activityFields, 'ownershipFields' => ['ownerId', 'ownerTeamId'],
                'forms' => ['create' => 'sale_sail_activity', 'edit' => 'sale_sail_activity'],
                'storage' => 'sale_sail_activities.json',
                'methods' => [
                    $method($objectId('activity'), 'list', 'GET', '/api/sale-sail/activities', 'app:sale_sail:view', 'activity.list', [
                        'ownershipFields' => ['ownerId', 'ownerTeamId'],
                        'query' => $query([
                            'leadId' => ['field' => 'leadId', 'operators' => ['eq', 'in']],
                            'opportunityId' => ['field' => 'opportunityId', 'operators' => ['eq', 'in']],
                            'type' => ['field' => 'type', 'operators' => ['eq', 'in']],
                        ], [], ['createdAt', 'dueAt', 'subject'], 'createdAt', 'desc'),
                    ]),
                    $method($objectId('activity'), 'create', 'POST', '/api/sale-sail/activities', 'app:sale_sail:manage', 'activity.create', ['ownershipFields' => ['ownerId', 'ownerTeamId'], 'input' => ['form' => 'sale_sail_activity'], 'action' => ['placement' => 'global', 'label' => 'Log activity', 'icon' => 'bi-plus-lg']]),
                    $method($objectId('activity'), 'read', 'GET', '/api/sale-sail/activities/{id}', 'app:sale_sail:view', 'activity.read', ['ownershipFields' => ['ownerId', 'ownerTeamId']]),
                    $method($objectId('activity'), 'complete', 'POST', '/api/sale-sail/activities/{id}/complete', 'app:sale_sail:manage', 'activity.complete', ['ownershipFields' => ['ownerId', 'ownerTeamId'], 'action' => ['placement' => 'row', 'label' => 'Complete activity']]),
                    $method($objectId('activity'), 'delete', 'DELETE', '/api/sale-sail/activities/{id}', 'app:sale_sail:manage', 'activity.delete', ['ownershipFields' => ['ownerId', 'ownerTeamId'], 'action' => ['placement' => 'row', 'label' => 'Delete activity']]),
                    $method($objectId('activity'), 'follow_ups', 'GET', '/api/sale-sail/follow-ups', 'app:sale_sail:view', 'activity.follow_ups'),
                ],
            ],
            [
                'id' => $objectId('campaign'), 'label' => 'Campaign', 'icon' => 'bi-megaphone',
                'scope' => 'tenant', 'fields' => $campaignFields,
                'forms' => ['create' => 'sale_sail_campaign', 'edit' => 'sale_sail_campaign'],
                'storage' => 'sale_sail_campaigns.json',
                'methods' => [
                    $method($objectId('campaign'), 'list', 'GET', '/api/sale-sail/campaigns', 'app:sale_sail:view', 'campaign.list', [
                        'query' => $query([
                            'search' => ['field' => 'name', 'operators' => ['eq', 'like', 'prefix']],
                            'q' => ['field' => 'name', 'operators' => ['eq', 'like', 'prefix']],
                        ], ['name', 'product', 'context'], ['updatedAt', 'name'], 'name', 'asc'),
                    ]),
                    $method($objectId('campaign'), 'create', 'POST', '/api/sale-sail/campaigns', 'app:sale_sail:manage', 'campaign.create', ['input' => ['form' => 'sale_sail_campaign'], 'action' => ['placement' => 'global', 'label' => 'New campaign', 'icon' => 'bi-plus-lg']]),
                    $method($objectId('campaign'), 'read', 'GET', '/api/sale-sail/campaigns/{id}', 'app:sale_sail:view', 'campaign.read'),
                    $method($objectId('campaign'), 'update', 'PATCH', '/api/sale-sail/campaigns/{id}', 'app:sale_sail:manage', 'campaign.update', ['input' => ['form' => 'sale_sail_campaign'], 'action' => ['placement' => 'detail', 'label' => 'Edit campaign']]),
                    $method($objectId('campaign'), 'delete', 'DELETE', '/api/sale-sail/campaigns/{id}', 'app:sale_sail:manage', 'campaign.delete', ['action' => ['placement' => 'row', 'label' => 'Delete campaign']]),
                ],
            ],
            [
                'id' => $objectId('mail_thread'), 'label' => 'Mail thread', 'icon' => 'bi-envelope-paper',
                'scope' => 'tenant', 'fields' => $threadFields, 'ownershipFields' => $ownership,
                'storage' => 'sale_sail_mail_threads.json',
                'methods' => [
                    $method($objectId('mail_thread'), 'list', 'GET', '/api/sale-sail/mail/threads', 'app:sale_sail:view', 'mail_thread.list', [
                        'ownershipFields' => $ownership,
                        'query' => $query([
                            'leadId' => ['field' => 'leadId', 'operators' => ['eq', 'in']],
                            'opportunityId' => ['field' => 'opportunityId', 'operators' => ['eq', 'in']],
                            'companyId' => ['field' => 'companyId', 'operators' => ['eq', 'in']],
                            'contactId' => ['field' => 'contactId', 'operators' => ['eq', 'in']],
                            'status' => ['field' => 'sharingMode', 'operators' => ['eq', 'in']],
                            'ownerId' => ['field' => 'ownerId', 'operators' => ['eq', 'in']],
                            'owner' => ['field' => 'ownerId', 'operators' => ['eq', 'in']],
                            'ownerTeamId' => ['field' => 'ownerTeamId', 'operators' => ['eq', 'in']],
                            'teamId' => ['field' => 'ownerTeamId', 'operators' => ['eq', 'in']],
                        ], [], ['updatedAt', 'lastMessageAt', 'subject'], 'updatedAt', 'desc'),
                    ]),
                    $method($objectId('mail_thread'), 'read', 'GET', '/api/sale-sail/mail/threads/{id}', 'app:sale_sail:view', 'mail_thread.read', ['ownershipFields' => $ownership]),
                ],
            ],
            [
                'id' => $objectId('mail_message'), 'label' => 'Mail message', 'icon' => 'bi-envelope',
                'parent' => $objectId('mail_thread'), 'scope' => 'tenant', 'fields' => $messageFields,
                'ownershipFields' => ['ownerId'],
                'storage' => 'sale_sail_mail_messages.json',
                'methods' => [
                    $method($objectId('mail_message'), 'create', 'POST', '/api/sale-sail/mail/messages', 'app:sale_sail:mail.use', 'mail_message.create', ['ownershipFields' => ['ownerId']]),
                    $method($objectId('mail_message'), 'update', 'PATCH', '/api/sale-sail/mail/messages/{id}', 'app:sale_sail:mail.use', 'mail_message.update', ['ownershipFields' => ['ownerId'], 'action' => ['placement' => 'detail', 'label' => 'Update draft']]),
                    $method($objectId('mail_message'), 'send', 'POST', '/api/sale-sail/mail/messages/{id}/send', 'app:sale_sail:mail.use', 'mail_message.send', ['ownershipFields' => ['ownerId'], 'action' => ['placement' => 'detail', 'label' => 'Send mail']]),
                    $method($objectId('mail_message'), 'retry', 'POST', '/api/sale-sail/mail/messages/{id}/retry', 'app:sale_sail:mail.use', 'mail_message.retry', ['ownershipFields' => ['ownerId'], 'action' => ['placement' => 'detail', 'label' => 'Retry mail']]),
                ],
            ],
            [
                'id' => $objectId('mail_settings'), 'label' => 'Sale Sail mail settings', 'icon' => 'bi-sliders',
                'scope' => 'tenant', 'fields' => $settingsFields,
                'methods' => [
                    $method($objectId('mail_settings'), 'read', 'GET', '/api/sale-sail/mail/settings', 'app:sale_sail:view', 'mail_settings.read'),
                    $method($objectId('mail_settings'), 'update', 'PATCH', '/api/sale-sail/mail/settings', 'app:sale_sail:mail.manage', 'mail_settings.update', ['scopeKinds' => ['tenant']]),
                ],
            ],
            [
                'id' => $objectId('report'), 'label' => 'Sale Sail report', 'icon' => 'bi-clipboard-data',
                'scope' => 'tenant', 'fields' => $reportFields,
                'methods' => [
                    $method($objectId('report'), 'read', 'GET', '/api/sale-sail/reports', 'app:sale_sail:reports.view', 'report.read', [
                        'query' => $query([
                            'ownerId' => ['field' => 'ownerFilter', 'operators' => ['eq', 'in']],
                            'owner' => ['field' => 'ownerFilter', 'operators' => ['eq', 'in']],
                            'ownerTeamId' => ['field' => 'teamFilter', 'operators' => ['eq', 'in']],
                            'teamId' => ['field' => 'teamFilter', 'operators' => ['eq', 'in']],
                        ], [], ['generatedAt'], 'generatedAt', 'desc'),
                    ]),
                ],
            ],
            [
                'id' => $objectId('cold_calling_queue'), 'label' => 'Cold calling queue', 'icon' => 'bi-telephone-outbound-fill',
                'scope' => 'tenant', 'fields' => $queueFields,
                'methods' => [
                    $method($objectId('cold_calling_queue'), 'queue', 'GET', '/api/sale-sail/cold-calling', 'app:sale_sail:view', 'cold_calling.queue'),
                    $method($objectId('cold_calling_queue'), 'import', 'POST', '/api/sale-sail/cold-calling/import', 'app:sale_sail:manage', 'cold_calling.import'),
                ],
            ],
        ];

        $capability = static fn (string $id, string $label, string $description = '', array $capScopes = null, array $capActors = null): array => [
            'id' => $id, 'label' => $label, 'description' => $description, 'family' => 'object', 'source' => 'declared',
            'scopeKinds' => $capScopes ?? $scopes,
            'actorKinds' => $capActors ?? $actors,
        ];
        $capabilities = [
            $capability('app:sale_sail:view', 'View Sale Sail records', 'Read CRM, mail and report views within scope.'),
            $capability('app:sale_sail:manage', 'Manage Sale Sail records', 'Create, edit, claim, assign and work Sale Sail records within scope.'),
            $capability('app:sale_sail:viewAll', 'View all Sale Sail records', 'Tenant or team manager oversight across Sale Sail records.'),
            $capability('app:sale_sail:assign', 'Assign Sale Sail records', 'Reassign Sale Sail records to another sales owner.'),
            $capability('app:sale_sail:transfer', 'Transfer Sale Sail records', 'Convert qualified leads/opportunities into Tiny Tickets customers.'),
            $capability('app:sale_sail:reports.view', 'View Sale Sail reports', 'Access owner/team pipeline, conversion and forecast reports.'),
            $capability('app:sale_sail:offers.approve', 'Approve Sale Sail offers', 'Approve or request changes on submitted offers with four-eyes protection.'),
            $capability('app:sale_sail:mail.use', 'Use Sale Sail mail', 'Compose, send and work CRM mail threads and messages.'),
            $capability('app:sale_sail:mail.manage', 'Manage Sale Sail mail settings', 'Configure sender account, inbound policy, allowed domains and sharing mode.', ['tenant']),
            $capability('app:sale_sail:mail.agent', 'Run Sale Sail mail gateway', 'Lease, acknowledge, fail, bounce and heartbeat outbound CRM messages.', ['tenant'], ['user', 'service_account', 'delegated_app']),
            $capability('app:sale_sail:inbound.receive', 'Receive Sale Sail inbound mail', 'Post captured inbound CRM email into Sale Sail.', ['tenant'], ['user', 'service_account', 'delegated_app']),
        ];

        $rolePacks = [[
            'id' => 'app:sale_sail:role_pack.core',
            'label' => 'Sale Sail roles',
            'version' => '2026.12',
            'description' => 'App-owned Sale Sail capability roles with tenant/team/owner/consuming scopes.',
            'metadata' => [
                'capabilityRoleMappings' => [
                    'core:master_administrator' => ['roleId' => 'app:sale_sail:tenant_admin', 'scopeType' => 'tenant'],
                    'core:tenant_administrator' => ['roleId' => 'app:sale_sail:tenant_admin', 'scopeType' => 'tenant'],
                ],
            ],
            'roles' => [
                'app:sale_sail:sales_rep' => [
                    'id' => 'app:sale_sail:sales_rep', 'label' => 'Sales Representative',
                    'description' => 'Works their own leads, opportunities, offers and CRM mail plus the unassigned pool.',
                    'capabilities' => ['app:sale_sail:view', 'app:sale_sail:manage', 'app:sale_sail:mail.use'],
                    'allowedScopes' => $scopes, 'allowedActorKinds' => $actors,
                    'metadata' => ['rank' => 29, 'color' => 'success', 'authContextPermissions' => ['app:tiny_tickets:customers.sale_sail.read']],
                ],
                'app:sale_sail:sales_manager' => [
                    'id' => 'app:sale_sail:sales_manager', 'label' => 'Sales Manager',
                    'description' => 'Owns the team pipeline view: sees and assigns records, approves offers, reviews reports and transfers customers.',
                    'capabilities' => ['app:sale_sail:view', 'app:sale_sail:manage', 'app:sale_sail:viewAll', 'app:sale_sail:assign', 'app:sale_sail:transfer', 'app:sale_sail:reports.view', 'app:sale_sail:offers.approve', 'app:sale_sail:mail.use', 'app:sale_sail:mail.manage'],
                    'allowedScopes' => $scopes, 'allowedActorKinds' => $actors,
                    'metadata' => ['rank' => 40, 'color' => 'primary', 'authContextPermissions' => ['app:tiny_tickets:customers.sale_sail.read', 'app:tiny_tickets:customers.sale_sail.transfer']],
                ],
                'app:sale_sail:inbound_agent' => [
                    'id' => 'app:sale_sail:inbound_agent', 'label' => 'Sale Sail inbound agent',
                    'description' => 'Application principal for posting inbound mail into Sale Sail.',
                    'capabilities' => ['app:sale_sail:inbound.receive'],
                    'allowedScopes' => ['tenant'], 'allowedActorKinds' => ['user', 'service_account', 'delegated_app'],
                    'metadata' => ['rank' => 22, 'color' => 'info'],
                ],
                'app:sale_sail:mail_agent' => [
                    'id' => 'app:sale_sail:mail_agent', 'label' => 'Sale Sail mail agent',
                    'description' => 'Application principal for leasing and reporting Sale Sail outbound plain-text mail.',
                    'capabilities' => ['app:sale_sail:mail.agent'],
                    'allowedScopes' => ['tenant'], 'allowedActorKinds' => ['user', 'service_account', 'delegated_app'],
                    'metadata' => ['rank' => 22, 'color' => 'info'],
                ],
                'app:sale_sail:tenant_admin' => [
                    'id' => 'app:sale_sail:tenant_admin', 'label' => 'Sale Sail tenant administrator',
                    'description' => 'Derived administrator binding for tenant administrators; not directly assignable.',
                    'capabilities' => array_column($capabilities, 'id'),
                    'allowedScopes' => ['tenant', 'all_tenants', 'platform', 'global'],
                    'allowedActorKinds' => ['user', 'service_account'],
                    'metadata' => ['assignable' => false, 'rank' => 50, 'color' => 'primary'],
                ],
            ],
        ]];

        $attributes = [
            ['id' => 'app:sale_sail:attr.actor.manager_teams', 'label' => 'Managed Sale Sail teams', 'namespace' => 'subject', 'type' => 'string_list', 'source' => 'context'],
            ['id' => 'app:sale_sail:attr.actor.member_teams', 'label' => 'Member Sale Sail teams', 'namespace' => 'subject', 'type' => 'string_list', 'source' => 'context'],
            ['id' => 'app:sale_sail:attr.actor.team_ids', 'label' => 'Sale Sail actor teams', 'namespace' => 'subject', 'type' => 'string_list', 'source' => 'context'],
            ['id' => 'app:sale_sail:attr.actor.is_manager', 'label' => 'Sale Sail team manager', 'namespace' => 'subject', 'type' => 'boolean', 'source' => 'context'],
            ['id' => 'app:sale_sail:attr.record.owner_id', 'label' => 'Sale Sail record owner', 'namespace' => 'resource', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:sale_sail:attr.record.owner_team_id', 'label' => 'Sale Sail record owner team', 'namespace' => 'resource', 'type' => 'reference', 'source' => 'context'],
            ['id' => 'app:sale_sail:attr.record.shared_team_ids', 'label' => 'Sale Sail record shared teams', 'namespace' => 'resource', 'type' => 'string_list', 'source' => 'context'],
        ];
        $relations = [
            ['id' => 'app:sale_sail:rel.manager_teams', 'label' => 'Manager teams', 'fromType' => 'principal', 'toType' => 'team', 'scopeKind' => 'team', 'traversal' => 'direct', 'resolver' => 'membership', 'maxDepth' => 1],
            ['id' => 'app:sale_sail:rel.member_teams', 'label' => 'Member teams', 'fromType' => 'principal', 'toType' => 'team', 'scopeKind' => 'team', 'traversal' => 'direct', 'resolver' => 'membership', 'maxDepth' => 1],
            ['id' => 'app:sale_sail:rel.owner_teams', 'label' => 'Record owner teams', 'fromType' => '*', 'toType' => 'team', 'scopeKind' => 'owner', 'traversal' => 'direct', 'resolver' => 'ownership', 'maxDepth' => 1],
            ['id' => 'app:sale_sail:rel.shared_teams', 'label' => 'Record shared teams', 'fromType' => '*', 'toType' => 'team', 'scopeKind' => 'consuming_team', 'traversal' => 'direct', 'resolver' => 'sharing', 'maxDepth' => 1],
        ];
        $contextProviders = [[
            'id' => 'app:sale_sail:context.ownership', 'label' => 'Sale Sail manager/owner/team context', 'source' => 'app',
            'description' => 'Supplies Sale Sail manager/member teams and target ownership/sharing context.',
            'attributes' => array_column($attributes, 'id'),
            'relations' => array_column($relations, 'id'),
        ]];

        $screen = static function (string $id, string $object, string $kind, string $title, array $metadata, array $extra = []): array {
            return array_merge(['id' => 'app:sale_sail:screen.' . $id, 'object' => $object, 'kind' => $kind, 'title' => $title, 'metadata' => $metadata], $extra);
        };
        $nav = static fn (string $group, string $key, string $label, string $icon, int $order): array => [
            'group' => $group, 'key' => $key, 'label' => $label, 'icon' => $icon, 'order' => $order,
        ];
        $slot = static fn (string $id, string $region, string $component, string $label, array $metadata = []): array => [
            'id' => $id, 'region' => $region, 'component' => $component, 'kind' => 'custom', 'label' => $label, 'metadata' => $metadata,
        ];
        $screens = [
            $screen('overview', $objectId('overview'), 'custom', 'Sale Sail', [
                'route' => '/sale-sail', 'operation' => 'summary',
                'nav' => $nav('workspace', 'overview', 'Overview', 'bi-speedometer2', 10),
            ], ['slots' => [$slot('overview_dashboard', 'main', 'sale-sail-overview', 'Sale Sail overview')]]),
            $screen('leads', $objectId('lead'), 'list', 'Leads', [
                'route' => '/sale-sail/leads', 'operation' => 'list',
                'nav' => $nav('workspace', 'leads', 'Leads', 'bi-person-lines-fill', 20),
            ], ['form' => 'sale_sail_lead']),
            $screen('lead_detail', $objectId('lead'), 'detail', 'Lead', [
                'route' => '/sale-sail/leads/:id', 'operation' => 'read',
            ], ['form' => 'sale_sail_lead', 'slots' => [$slot('lead_workspace', 'main', 'sale-sail-lead-workspace', 'Lead workspace')]]),
            $screen('lead_create', $objectId('lead'), 'create', 'New lead', ['route' => '/sale-sail/leads/new', 'operation' => 'create'], ['form' => 'sale_sail_lead']),
            $screen('lead_edit', $objectId('lead'), 'edit', 'Edit lead', ['route' => '/sale-sail/leads/:id/edit', 'operation' => 'update'], ['form' => 'sale_sail_lead']),
            $screen('opportunities', $objectId('opportunity'), 'list', 'Opportunities', [
                'route' => '/sale-sail/pipeline', 'operation' => 'list',
                'nav' => $nav('workspace', 'pipeline', 'Opportunities', 'bi-graph-up-arrow', 30),
            ], ['form' => 'sale_sail_opportunity']),
            $screen('opportunity_detail', $objectId('opportunity'), 'detail', 'Opportunity', [
                'route' => '/sale-sail/opportunities/:id', 'operation' => 'read',
            ], ['form' => 'sale_sail_opportunity', 'slots' => [$slot('opportunity_workspace', 'main', 'sale-sail-opportunity-workspace', 'Opportunity workspace')]]),
            $screen('opportunity_create', $objectId('opportunity'), 'create', 'New opportunity', ['route' => '/sale-sail/opportunities/new', 'operation' => 'create'], ['form' => 'sale_sail_opportunity']),
            $screen('opportunity_edit', $objectId('opportunity'), 'edit', 'Edit opportunity', ['route' => '/sale-sail/opportunities/:id/edit', 'operation' => 'update'], ['form' => 'sale_sail_opportunity']),
            $screen('campaigns', $objectId('campaign'), 'list', 'Campaigns', [
                'route' => '/sale-sail/campaigns', 'operation' => 'list',
                'nav' => $nav('workspace', 'campaigns', 'Campaigns', 'bi-megaphone', 15),
            ], ['form' => 'sale_sail_campaign']),
            $screen('campaign_create', $objectId('campaign'), 'create', 'New campaign', ['route' => '/sale-sail/campaigns/new', 'operation' => 'create'], ['form' => 'sale_sail_campaign']),
            $screen('campaign_edit', $objectId('campaign'), 'edit', 'Edit campaign', ['route' => '/sale-sail/campaigns/:id/edit', 'operation' => 'update'], ['form' => 'sale_sail_campaign']),
            $screen('companies', $objectId('company'), 'list', 'Companies', [
                'route' => '/sale-sail/companies', 'operation' => 'list',
                'nav' => $nav('workspace', 'companies', 'Companies', 'bi-buildings', 40),
            ], ['form' => 'sale_sail_company']),
            $screen('company_create', $objectId('company'), 'create', 'New company', ['route' => '/sale-sail/companies/new', 'operation' => 'create'], ['form' => 'sale_sail_company']),
            $screen('company_edit', $objectId('company'), 'edit', 'Edit company', ['route' => '/sale-sail/companies/:id/edit', 'operation' => 'update'], ['form' => 'sale_sail_company']),
            $screen('contacts', $objectId('contact'), 'list', 'Contacts', [
                'route' => '/sale-sail/contacts', 'operation' => 'list',
                'nav' => $nav('workspace', 'contacts', 'Contacts', 'bi-person-rolodex', 45),
            ], ['form' => 'sale_sail_contact']),
            $screen('contact_create', $objectId('contact'), 'create', 'New contact', ['route' => '/sale-sail/contacts/new', 'operation' => 'create'], ['form' => 'sale_sail_contact']),
            $screen('contact_edit', $objectId('contact'), 'edit', 'Edit contact', ['route' => '/sale-sail/contacts/:id/edit', 'operation' => 'update'], ['form' => 'sale_sail_contact']),
            $screen('activities', $objectId('activity'), 'list', 'Activities', [
                'route' => '/sale-sail/activities', 'operation' => 'list',
                'nav' => $nav('workspace', 'activities', 'Activities', 'bi-activity', 50),
            ], ['form' => 'sale_sail_activity']),
            $screen('activity_create', $objectId('activity'), 'create', 'Log activity', ['route' => '/sale-sail/activities/new', 'operation' => 'create'], ['form' => 'sale_sail_activity']),
            $screen('offers', $objectId('offer'), 'list', 'Offers', ['route' => '/sale-sail/offers', 'operation' => 'list'], ['form' => 'sale_sail_offer']),
            $screen('offer_detail', $objectId('offer'), 'detail', 'Offer', ['route' => '/sale-sail/offers/:id', 'operation' => 'read'], ['form' => 'sale_sail_offer']),
            $screen('offer_create', $objectId('offer'), 'create', 'New offer', ['route' => '/sale-sail/offers/new', 'operation' => 'create'], ['form' => 'sale_sail_offer']),
            $screen('offer_edit', $objectId('offer'), 'edit', 'Edit offer', ['route' => '/sale-sail/offers/:id/edit', 'operation' => 'update'], ['form' => 'sale_sail_offer']),
            $screen('approvals', $objectId('offer'), 'custom', 'Offer approvals', [
                'route' => '/sale-sail/approvals', 'operation' => 'list',
                'nav' => $nav('workspace', 'approvals', 'Approvals', 'bi-check2-square', 55),
            ], ['slots' => [$slot('approvals_queue', 'main', 'sale-sail-approvals', 'Offer approval queue')]]),
            $screen('mail', $objectId('mail_thread'), 'custom', 'Mail', [
                'route' => '/sale-sail/mail', 'operation' => 'list',
                'nav' => $nav('mail', 'mail', 'Mail', 'bi-envelope-paper', 10),
            ], ['slots' => [$slot('mail_mailbox', 'main', 'sale-sail-mailbox', 'Sale Sail mailbox')]]),
            $screen('mail_settings', $objectId('mail_settings'), 'custom', 'Sale Sail mail settings', [
                'route' => '/admin/sale-sail/mail', 'operation' => 'read',
            ], ['slots' => [$slot('mail_settings_form', 'main', 'sale-sail-mail-settings', 'Sale Sail mail settings')]]),
            $screen('cold_calling', $objectId('cold_calling_queue'), 'custom', 'Cold calling', [
                'route' => '/sale-sail/cold-calling', 'operation' => 'queue',
                'nav' => $nav('workspace', 'cold-calling', 'Cold calling', 'bi-telephone-outbound-fill', 22),
            ], ['slots' => [$slot('cold_calling_workspace', 'main', 'sale-sail-cold-calling', 'Cold calling workbench')]]),
            $screen('follow_ups', $objectId('activity'), 'custom', 'Follow-ups', [
                'route' => '/sale-sail/follow-ups', 'operation' => 'follow_ups',
                'nav' => $nav('workspace', 'follow-ups', 'Follow-ups', 'bi-calendar-week', 25),
            ], ['slots' => [$slot('follow_ups_calendar', 'main', 'sale-sail-follow-ups', 'Follow-up calendar')]]),
            $screen('customers', $objectId('overview'), 'custom', 'Tiny Tickets customers', [
                'route' => '/sale-sail/customers', 'operation' => 'customers',
                'nav' => $nav('insights', 'customers', 'Tiny Tickets customers', 'bi-people-fill', 10),
            ], ['slots' => [$slot('linked_customers', 'main', 'sale-sail-customers', 'Linked Tiny Tickets customers')]]),
            $screen('reports', $objectId('report'), 'custom', 'Reports', [
                'route' => '/sale-sail/reports', 'operation' => 'read',
                'nav' => $nav('insights', 'reports', 'Reports', 'bi-clipboard-data', 20),
            ], ['slots' => [$slot('sale_sail_reports', 'main', 'sale-sail-reports', 'Sale Sail reports')]]),
        ];

        $routes = [];
        $route = static function (string $id, string $httpMethod, string $path, callable $handler) use (&$routes, $routeHandler): void {
            $routes[] = [
                'id' => 'app:sale_sail:route.' . $id,
                'httpMethod' => $httpMethod,
                'path' => $path,
                'classification' => 'auth',
                'handler' => $routeHandler($id),
                'description' => 'Sale Sail provider/gateway route; authenticated actor with token/role boundary enforced by the service.',
            ];
        };
        $route('inbound', 'POST', '/api/sale-sail/inbound', static fn (string $id): mixed => $handler('inbound', 'inbound', 'route.' . $id));
        $route('inbound_policy', 'GET', '/api/sale-sail/inbound-policy', static fn (string $id): mixed => $handler('inbound', 'inbound_policy', 'route.' . $id));
        $route('agent_queues', 'GET', '/api/sale-sail/agent/mail/queues', static fn (string $id): mixed => $handler('inbound', 'agent_queues', 'route.' . $id));
        $route('agent_lease', 'POST', '/api/sale-sail/agent/mail/lease', static fn (string $id): mixed => $handler('inbound', 'agent_lease', 'route.' . $id));
        $route('agent_ack', 'POST', '/api/sale-sail/agent/mail/messages/{id}/ack', static fn (string $id): mixed => $handler('inbound', 'agent_ack', 'route.' . $id));
        $route('agent_fail', 'POST', '/api/sale-sail/agent/mail/messages/{id}/fail', static fn (string $id): mixed => $handler('inbound', 'agent_fail', 'route.' . $id));
        $route('agent_bounce', 'POST', '/api/sale-sail/agent/mail/bounce', static fn (string $id): mixed => $handler('inbound', 'agent_bounce', 'route.' . $id));
        $route('agent_heartbeat', 'POST', '/api/sale-sail/agent/mail/heartbeat', static fn (string $id): mixed => $handler('inbound', 'agent_heartbeat', 'route.' . $id));

        return [
            'appId' => 'sale_sail',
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
            'routes' => $routes,
            'metadata' => [
                'apiPrefix' => '/api/sale-sail',
                'landing' => 'app:sale_sail:screen.overview',
                'navigationGroups' => [
                    ['id' => 'workspace', 'label' => 'CRM workspace', 'icon' => 'bi-briefcase', 'order' => 10],
                    ['id' => 'mail', 'label' => 'Mail', 'icon' => 'bi-envelope-paper', 'order' => 20],
                    ['id' => 'insights', 'label' => 'Insights', 'icon' => 'bi-clipboard-data', 'order' => 30],
                ],
            ],
        ];
    }
}
