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
