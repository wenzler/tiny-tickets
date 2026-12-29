<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/** Input envelope for EvaluationContext resolution (base request + target operation). */
final class EvaluationContextRequestDTO
{
    /**
     * @param array<string,mixed>|null $object loaded target object, if already available
     * @param array<string,mixed> $workflow workflow/approval/role-slot/four-eyes/time hints
     * @param array<string,mixed> $environment request environment hints (features, provider feature ids)
     * @param array<string,mixed> $input operation input keys/values
     * @param array<string,mixed> $query validated query intent
     * @param string[] $fields requested fields
     * @param string[] $objectPath object tree/workspace path ids
     * @param array<string,mixed> $context extra request hints (scopeType/scopeId, workspaceType, etc.)
     */
    public function __construct(
        public readonly AuthContextDTO $auth,
        public readonly string $operation = 'read',
        public readonly ?string $capability = null,
        public readonly ?string $appId = null,
        public readonly ?string $workspaceId = null,
        public readonly ?string $workspaceType = null,
        public readonly ?string $activeTeamId = null,
        public readonly ?string $objectType = null,
        public readonly ?string $objectId = null,
        public readonly ?array $object = null,
        public readonly array $workflow = [],
        public readonly array $environment = [],
        public readonly array $input = [],
        public readonly array $query = [],
        public readonly array $fields = [],
        public readonly array $objectPath = [],
        public readonly array $context = [],
        public readonly ?string $httpMethod = null,
    ) {
    }

    public function operationName(): string
    {
        $operation = strtolower(trim($this->operation));
        return $operation !== '' ? $operation : 'read';
    }
}
