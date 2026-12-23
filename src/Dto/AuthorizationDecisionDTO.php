<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/**
 * Result of one core authorization decision. Reasons are stable machine
 * readable codes safe to return to API/UI/audit layers; no hidden ACL details
 * are included.
 */
final class AuthorizationDecisionDTO
{
    public const ALLOWED_TENANT_CAPABILITY = 'allowed_tenant_capability';
    public const ALLOWED_SCOPED_ASSIGNMENT = 'allowed_scoped_assignment';
    public const ALLOWED_ACL = 'allowed_acl';
    public const ALLOWED_OWNERSHIP = 'allowed_ownership';
    public const ALLOWED_DOMAIN_CONSTRAINT = 'allowed_domain_constraint';
    public const ALLOWED_ADMIN_OVERRIDE = 'allowed_admin_override';
    public const DENIED_TOKEN_ABILITY = 'denied_token_ability';
    public const DENIED_APP_SCOPE = 'denied_app_scope';
    public const DENIED_APP_GRANT = 'denied_app_grant';
    public const DENIED_APP_AUDIENCE = 'denied_app_audience';
    public const DENIED_TENANT_MISMATCH = 'denied_tenant_mismatch';
    public const DENIED_UNKNOWN_OBJECT_TYPE = 'denied_unknown_object_type';
    public const DENIED_UNKNOWN_OPERATION = 'denied_unknown_operation';
    public const DENIED_DOMAIN_CONSTRAINT = 'denied_domain_constraint';
    public const DENIED_DEFAULT = 'denied_default';

    /** @var string[] */
    public const REASON_CODES = [
        self::ALLOWED_TENANT_CAPABILITY,
        self::ALLOWED_SCOPED_ASSIGNMENT,
        self::ALLOWED_ACL,
        self::ALLOWED_OWNERSHIP,
        self::ALLOWED_DOMAIN_CONSTRAINT,
        self::ALLOWED_ADMIN_OVERRIDE,
        self::DENIED_TOKEN_ABILITY,
        self::DENIED_APP_SCOPE,
        self::DENIED_APP_GRANT,
        self::DENIED_APP_AUDIENCE,
        self::DENIED_TENANT_MISMATCH,
        self::DENIED_UNKNOWN_OBJECT_TYPE,
        self::DENIED_UNKNOWN_OPERATION,
        self::DENIED_DOMAIN_CONSTRAINT,
        self::DENIED_DEFAULT,
    ];

    public function __construct(
        public readonly bool $allowed,
        public readonly string $reason,
        public readonly string $objectType,
        public readonly string $operation,
        public readonly ?string $objectId = null,
    ) {
    }

    /** @return array{allowed:bool,reason:string,objectType:string,operation:string,objectId:?string} */
    public function toArray(): array
    {
        return [
            'allowed' => $this->allowed,
            'reason' => $this->reason,
            'objectType' => $this->objectType,
            'operation' => $this->operation,
            'objectId' => $this->objectId,
        ];
    }
}
