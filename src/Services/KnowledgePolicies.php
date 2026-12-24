<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Dto\KnowledgeArticleDTO;

/** Core policy descriptors for knowledge articles and audience rules. */
final class KnowledgePolicies
{
    public const ACCESS_OPERATIONS = [
        'read',
        'manage',
        'update',
        'submit_review',
        'publish',
        'archive',
        'reopen',
        'upload_attachment',
        'delete_attachment',
        'feedback',
        'view_versions',
        'restore_version',
        'mark_reviewed',
    ];

    /** @return array<string, mixed> */
    public static function articleObject(KnowledgeArticleDTO $article): array
    {
        return [
            'id' => $article->id,
            'tenantId' => $article->tenantId,
            'status' => $article->status,
            'audience' => $article->audience,
            'authorId' => $article->authorId,
            'ownerId' => $article->ownerId,
            'archivedAt' => $article->archivedAt,
        ];
    }

    /** @return array<string, mixed> */
    public static function knowledgePolicy(): array
    {
        $capability = static fn (array $permissions): array => [
            'permissions' => $permissions,
            'capabilityOnly' => true,
        ];
        $manage = $capability(['app:tiny_tickets:knowledge.manage']);
        $manage['skipTokenCheck'] = true;
        $authorManager = static fn ($ctx, $obj): bool => is_array($obj)
            && $ctx->can('app:tiny_tickets:knowledge.create')
            && (string) ($obj['authorId'] ?? '') === (string) ($ctx->user->id ?? '')
            && in_array((string) ($obj['status'] ?? ''), ['draft', 'in_review'], true);
        $publishCapability = $capability(['app:tiny_tickets:knowledge.publish']);
        $archiveCapability = $capability(['app:tiny_tickets:knowledge.archive']);
        $readCapability = $capability([
            'app:tiny_tickets:knowledge.viewAll',
            'app:tiny_tickets:knowledge.viewPublished',
            'app:tiny_tickets:knowledge.create',
            'app:tiny_tickets:knowledge.manage',
        ]);
        $versionRead = $capability([
            'app:tiny_tickets:knowledge.viewAll',
            'app:tiny_tickets:knowledge.manage',
            'app:tiny_tickets:knowledge.publish',
            'app:tiny_tickets:knowledge.archive',
        ]);

        return [
            'appId' => 'tiny_tickets',
            'objectTypes' => [
                'knowledge_article' => [
                    'label' => 'Knowledge article',
                    'allowMasterOverride' => true,
                    'operations' => [
                        'read' => $readCapability,
                        'feedback' => $readCapability,
                        'create' => $capability(['app:tiny_tickets:knowledge.create', 'app:tiny_tickets:knowledge.manage']),
                        'manage' => $manage,
                        'update' => $manage,
                        'submit_review' => $manage,
                        'reopen' => $manage,
                        'mark_reviewed' => $manage,
                        'view_versions' => $versionRead,
                        'restore_version' => $manage,
                        'publish_capability' => $publishCapability,
                        'publish' => $publishCapability,
                        'archive_capability' => $archiveCapability,
                        'archive' => $archiveCapability,
                        'upload_attachment' => $capability(['app:tiny_tickets:knowledge.manage', 'app:tiny_tickets:knowledge.create']),
                        'delete_attachment' => $capability(['app:tiny_tickets:knowledge.manage']),
                    ],
                    'ownership' => [
                        [
                            'operations' => ['manage', 'update', 'submit_review', 'reopen'],
                            'matches' => $authorManager,
                        ],
                    ],
                    'constraints' => [
                        [
                            'operations' => ['read'],
                            'check' => static function ($ctx, $obj) {
                                if (!is_array($obj)) {
                                    return false;
                                }
                                $ok = $ctx->can('app:tiny_tickets:knowledge.viewAll')
                                    || (string) ($obj['status'] ?? '') === 'published'
                                    || (string) ($obj['authorId'] ?? '') === (string) ($ctx->user->id ?? '');
                                return $ok ? null : false;
                            },
                        ],
                        [
                            'operations' => ['update'],
                            'check' => static function ($ctx, $obj) {
                                if (!is_array($obj)) {
                                    return null;
                                }
                                return (string) ($obj['status'] ?? '') !== 'archived' ? null : false;
                            },
                        ],
                        [
                            'operations' => ['submit_review'],
                            'check' => static function ($ctx, $obj) {
                                if (!is_array($obj)) {
                                    return null;
                                }
                                return in_array((string) ($obj['status'] ?? ''), ['draft', 'in_review'], true) ? null : false;
                            },
                        ],
                        [
                            'operations' => ['reopen'],
                            'check' => static function ($ctx, $obj) {
                                if (!is_array($obj)) {
                                    return null;
                                }
                                return (string) ($obj['status'] ?? '') === 'archived' ? null : false;
                            },
                        ],
                        [
                            'operations' => ['publish'],
                            'check' => static function ($ctx, $obj) {
                                if (!is_array($obj)) {
                                    return null;
                                }
                                return in_array((string) ($obj['status'] ?? ''), ['draft', 'in_review'], true) ? null : false;
                            },
                        ],
                        [
                            'operations' => ['archive'],
                            'check' => static function ($ctx, $obj) {
                                if (!is_array($obj)) {
                                    return null;
                                }
                                return (string) ($obj['status'] ?? '') !== 'archived' ? null : false;
                            },
                        ],
                    ],
                ],
            ],
        ];
    }
}
