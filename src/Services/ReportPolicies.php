<?php

declare(strict_types=1);

namespace TinyTickets\Services;

/** Core policy descriptors for service-owner and KPI reporting access. */
final class ReportPolicies
{
    /** @return array<string, mixed> */
    public static function reportPolicy(): array
    {
        $reportsView = [
            'permissions' => ['app:tiny_tickets:reports.view'],
            'capabilityOnly' => true,
        ];

        return [
            'appId' => 'tiny_tickets',
            'objectTypes' => [
                'report_subscription' => [
                    'label' => 'Scheduled report subscription',
                    'allowMasterOverride' => true,
                    'operations' => [
                        'read' => $reportsView,
                        'read_log' => $reportsView,
                        'create' => $reportsView,
                        'update' => $reportsView,
                        'delete' => $reportsView,
                        'run' => $reportsView,
                    ],
                    'constraints' => [
                        [
                            'operations' => ['read', 'read_log', 'create', 'update', 'delete', 'run'],
                            'check' => static function ($ctx, $obj): ?bool {
                                if (!is_array($obj)) {
                                    return false;
                                }
                                $tenantId = (string) ($obj['targetTenantId'] ?? $obj['tenantId'] ?? '');
                                return $tenantId === '' || $tenantId === (string) ($ctx->tenant->id ?? '') ? null : false;
                            },
                        ],
                    ],
                ],
                'report' => [
                    'label' => 'Service and KPI report',
                    'allowMasterOverride' => true,
                    'operations' => [
                        'read' => $reportsView,
                        'export' => $reportsView,
                        'kpi_read' => $reportsView,
                        'service_owner_all' => $reportsView,
                        'service_owner' => [
                            'permissions' => [],
                            'skipTokenCheck' => true,
                        ],
                    ],
                    'constraints' => [
                        [
                            'operations' => ['service_owner'],
                            'check' => static fn ($ctx, $obj): bool => is_array($obj)
                                && (string) ($obj['tenantId'] ?? '') === (string) ($ctx->tenant->id ?? ''),
                        ],
                    ],
                ],
            ],
        ];
    }
}
