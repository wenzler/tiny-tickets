<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Privacy\PrivacySubject;

/**
 * Cross-app data-subject privacy hook. Business apps contribute concrete
 * providers; Governance PrivacyRequestService composes lookup/preview,
 * export, erasure, rectification, restriction and consent withdrawal across
 * all registered providers without knowing app repositories.
 *
 * Implementations must stay tenant-scoped, return the documented keys even
 * when empty, and must never include password hashes or API tokens in exports.
 */
interface PrivacySubjectProviderInterface
{
    public function id(): string;

    public function label(): string;

    /** @return string[] supported hooks: lookup, export, erase, rectify, restrict, consent */
    public function capabilities(): array;

    /**
     * @return array{
     *   counts:array<string,int>,
     *   items:array<int,array<string,mixed>>,
     *   holds:array<int,array<string,mixed>>,
     *   links:array<string,mixed>
     * }
     */
    public function preview(PrivacySubject $subject): array;

    /**
     * @return array{
     *   counts:array<string,int>,
     *   summary:array<string,mixed>,
     *   sections:array<string,mixed>
     * }
     */
    public function export(PrivacySubject $subject, bool $includeInternal): array;

    /**
     * @param array{reference?:string,overrideLegalHold?:bool,overrideReason?:string} $options
     * @return array{counts:array<string,int>}
     */
    public function erase(AuthContextDTO $ctx, PrivacySubject $subject, array $options = []): array;

    /**
     * @param array<string,string> $changes
     * @return array{counts:array<string,int>,before?:array<string,mixed>,after?:array<string,mixed>}
     */
    public function rectify(AuthContextDTO $ctx, PrivacySubject $subject, array $changes, array $options = []): array;

    /** @return array{counts:array<string,int>} */
    public function restrict(AuthContextDTO $ctx, PrivacySubject $subject, bool $restricted, string $reference = '', array $options = []): array;

    /** @return array{counts:array<string,int>} */
    public function withdrawConsent(AuthContextDTO $ctx, PrivacySubject $subject, string $reference = '', array $options = []): array;
}
