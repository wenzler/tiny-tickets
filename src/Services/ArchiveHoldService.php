<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\Input;

/** Tenant legal/retention hold register blocking archive stage moves, expiry and erasure. */
final class ArchiveHoldService
{
    public const FILE = 'governance_archive_holds.json';
    private const DEFAULT_DOC = ['version' => 1, 'items' => []];

    public function __construct(private readonly StorageInterface $store)
    {
    }

    /** @return array<int, array<string, mixed>> */
    public function activeFor(string $tenantId): array
    {
        $rows = [];
        foreach ($this->all($tenantId) as $row) {
            if (($row['releasedAt'] ?? null) === null || ($row['releasedAt'] ?? '') === '') {
                $rows[] = $row;
            }
        }
        usort($rows, static fn (array $a, array $b): int => strcmp((string) ($b['createdAt'] ?? ''), (string) ($a['createdAt'] ?? '')));
        return $rows;
    }

    /** @return array<int, array<string, mixed>> */
    public function all(string $tenantId): array
    {
        if (!$this->store->tenantFileExists($tenantId, self::FILE)) {
            return [];
        }
        $doc = $this->store->readTenant($tenantId, self::FILE, self::DEFAULT_DOC);
        $out = [];
        foreach (($doc['items'] ?? []) as $row) {
            if (is_array($row) && ($row['tenantId'] ?? $tenantId) === $tenantId) {
                $out[] = $row;
            }
        }
        return $out;
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function create(AuthContextDTO $ctx, array $input): array
    {
        $tenantId = $ctx->tenant->id;
        $objectType = trim((string) ($input['objectType'] ?? 'all'));
        $objectId = trim((string) ($input['objectId'] ?? ''));
        $subjectEmail = Input::normalizeEmail((string) ($input['subjectEmail'] ?? ''));
        $subjectName = trim((string) ($input['subjectName'] ?? ''));
        $reason = trim((string) ($input['reason'] ?? ''));
        $reference = trim((string) ($input['reference'] ?? ''));
        $errors = [];
        if ($objectType === '') {
            $errors['objectType'] = 'Select a record type or all record types.';
        }
        if (mb_strlen($reason) < 3) {
            $errors['reason'] = 'Enter a hold reason of at least 3 characters.';
        }
        if ($subjectEmail !== '' && !Input::isEmail($subjectEmail)) {
            $errors['subjectEmail'] = 'Enter a valid subject email or leave blank.';
        }
        if (mb_strlen($objectId) > 120) {
            $errors['objectId'] = 'Record id must be 120 characters or fewer.';
        }
        if (mb_strlen($subjectName) > 200) {
            $errors['subjectName'] = 'Subject name must be 200 characters or fewer.';
        }
        if (mb_strlen($reference) > 160) {
            $errors['reference'] = 'Reference must be 160 characters or fewer.';
        }
        if (mb_strlen($reason) > 2000) {
            $errors['reason'] = 'Hold reason must be 2000 characters or fewer.';
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $row = [
            'id' => Ids::new('ahl'),
            'tenantId' => $tenantId,
            'objectType' => $objectType,
            'objectId' => $objectId,
            'subjectEmail' => $subjectEmail,
            'subjectName' => $subjectName,
            'reason' => $reason,
            'reference' => $reference,
            'createdBy' => $ctx->user->id,
            'createdByName' => $ctx->user->name,
            'createdAt' => Dates::now(),
            'releasedAt' => null,
            'releasedBy' => null,
            'releasedByName' => null,
            'releaseReason' => null,
        ];
        $this->store->mutateTenant($tenantId, self::FILE, static function (array &$doc) use ($row): void {
            $doc['version'] = 1;
            $doc['items'] = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            $doc['items'][] = $row;
        }, self::DEFAULT_DOC);
        return $row;
    }

    /** @return array<string, mixed> */
    public function release(AuthContextDTO $ctx, string $holdId, string $reason): array
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 3) {
            throw HttpException::validation(['reason' => 'Enter a release reason of at least 3 characters.']);
        }
        if (mb_strlen($reason) > 2000) {
            throw HttpException::validation(['reason' => 'Release reason must be 2000 characters or fewer.']);
        }
        $tenantId = $ctx->tenant->id;
        $found = null;
        $this->store->mutateTenant($tenantId, self::FILE, static function (array &$doc) use ($tenantId, $holdId, $ctx, $reason, &$found): void {
            $doc['items'] = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            foreach ($doc['items'] as $index => $row) {
                if (!is_array($row) || ($row['id'] ?? '') !== $holdId || ($row['tenantId'] ?? '') !== $tenantId) {
                    continue;
                }
                if (($row['releasedAt'] ?? null) !== null && $row['releasedAt'] !== '') {
                    throw HttpException::conflict('This hold has already been released.', 'archive_hold_already_released');
                }
                $row['releasedAt'] = Dates::now();
                $row['releasedBy'] = $ctx->user->id;
                $row['releasedByName'] = $ctx->user->name;
                $row['releaseReason'] = $reason;
                $doc['items'][$index] = $row;
                $found = $row;
                return;
            }
        }, self::DEFAULT_DOC);
        if ($found === null) {
            throw HttpException::notFound('Archive hold not found.', 'archive_hold_not_found');
        }
        return $found;
    }

    /** Active holds matching a payload's object target or subject email/name text. @return array<int,array<string,mixed>> */
    public function blocksPayload(string $tenantId, string $objectType, string $objectId, mixed $payload): array
    {
        $matches = [];
        foreach ($this->activeFor($tenantId) as $hold) {
            $holdType = (string) ($hold['objectType'] ?? 'all');
            if ($holdType !== 'all' && $holdType !== '*' && $holdType !== $objectType) {
                continue;
            }
            $holdObjectId = trim((string) ($hold['objectId'] ?? ''));
            if ($holdObjectId !== '' && $holdObjectId !== $objectId) {
                continue;
            }
            $holdEmail = strtolower(trim((string) ($hold['subjectEmail'] ?? '')));
            if ($holdEmail !== '' && !$this->payloadContainsString($payload, $holdEmail)) {
                continue;
            }
            $holdName = strtolower(trim((string) ($hold['subjectName'] ?? '')));
            if ($holdName !== '' && !$this->payloadContainsString($payload, $holdName)) {
                continue;
            }
            $matches[] = $hold;
        }
        return $matches;
    }

    /** @return array<int,array<string,mixed>> */
    public function subjectHolds(string $tenantId, string $email, string $name): array
    {
        $email = strtolower(trim($email));
        $name = strtolower(trim($name));
        $matches = [];
        foreach ($this->activeFor($tenantId) as $hold) {
            $holdEmail = strtolower(trim((string) ($hold['subjectEmail'] ?? '')));
            $holdName = strtolower(trim((string) ($hold['subjectName'] ?? '')));
            if (($holdEmail !== '' && ($holdEmail === $email || ($email !== '' && str_contains($email, $holdEmail))))
                || ($holdName !== '' && ($holdName === $name || ($name !== '' && str_contains($name, $holdName))))) {
                $matches[] = $hold;
            }
        }
        return $matches;
    }

    private function payloadContainsString(mixed $payload, string $needle): bool
    {
        if ($needle === '') {
            return false;
        }
        if (is_string($payload)) {
            return stripos($payload, $needle) !== false;
        }
        if (is_array($payload)) {
            foreach ($payload as $value) {
                if ($this->payloadContainsString($value, $needle)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Active holds matching an archive target/subject. Empty hold constraints
     * are wildcards; all non-empty hold constraints must match.
     *
     * @param string[] $subjectEmails
     * @param string[] $subjectNames
     * @return array<int, array<string, mixed>>
     */
    public function blocks(string $tenantId, string $objectType, string $objectId, array $subjectEmails = [], array $subjectNames = []): array
    {
        $emails = array_values(array_unique(array_map(static fn (string $v): string => strtolower(trim($v)), array_filter($subjectEmails))));
        $names = array_values(array_unique(array_map(static fn (string $v): string => strtolower(trim($v)), array_filter($subjectNames))));
        $matches = [];
        foreach ($this->activeFor($tenantId) as $hold) {
            $holdType = (string) ($hold['objectType'] ?? 'all');
            if ($holdType !== 'all' && $holdType !== '*' && $holdType !== $objectType) {
                continue;
            }
            $holdObjectId = trim((string) ($hold['objectId'] ?? ''));
            if ($holdObjectId !== '' && $holdObjectId !== $objectId) {
                continue;
            }
            $holdEmail = strtolower(trim((string) ($hold['subjectEmail'] ?? '')));
            if ($holdEmail !== '' && !in_array($holdEmail, $emails, true)) {
                continue;
            }
            $holdName = strtolower(trim((string) ($hold['subjectName'] ?? '')));
            if ($holdName !== '' && !in_array($holdName, $names, true)) {
                continue;
            }
            $matches[] = $hold;
        }
        return $matches;
    }
}
