<?php

declare(strict_types=1);

namespace TinyTickets\Services;

/**
 * Result of an app-owned transfer export phase: section payloads plus warnings
 * surfaced to the tenant bundle composer.
 */
final class AppTransferExport
{
    /**
     * @param array<string, mixed> $sections
     * @param string[] $warnings
     */
    public function __construct(
        public readonly array $sections = [],
        public readonly array $warnings = [],
    ) {
    }
}
