<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\AttachmentRepositoryInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Support\AttachmentStorage;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\ItsmConfig;

/**
 * Focused retention/anonymisation CLI service for terminal records, outbox,
 * feedback, embedded comments, PIRs/actions and attachments. Active records
 * and legal holds are never touched; archive/read-only semantics stay intact.
 */
final class RetentionService
{
    public const RUNS_FILE = 'retention_runs.json';
    private const TYPES = ['tickets', 'changes', 'problems', 'service_requests', 'outbox', 'feedback', 'comments', 'pirs', 'improvement_actions', 'attachments'];
    private const FILES = [
        'tickets' => 'tickets.json',
        'changes' => 'changes.json',
        'problems' => 'problems.json',
        'service_requests' => 'service_requests.json',
        'outbox' => 'outbox.json',
        'feedback' => 'feedback.json',
        'pirs' => 'pirs.json',
        'improvement_actions' => 'improvement_actions.json',
    ];
    private const TERMINAL = [
        'tickets' => ['closed', 'cancelled'],
        'changes' => ['completed', 'failed', 'cancelled'],
        'problems' => ['closed', 'cancelled'],
        'service_requests' => ['fulfilled', 'rejected', 'cancelled'],
        'outbox' => ['sent', 'failed'],
        'feedback' => ['submitted', 'expired'],
        'pirs' => ['published', 'closed', 'cancelled'],
        'improvement_actions' => ['done', 'cancelled'],
    ];
    private const DATE_FIELDS = [
        'tickets' => ['closedAt', 'cancelledAt', 'resolvedAt', 'updatedAt', 'createdAt'],
        'changes' => ['actualEndAt', 'cancelledAt', 'updatedAt', 'createdAt'],
        'problems' => ['closedAt', 'cancelledAt', 'resolvedAt', 'updatedAt', 'createdAt'],
        'service_requests' => ['fulfilledAt', 'cancelledAt', 'updatedAt', 'createdAt'],
        'outbox' => ['createdAt', 'updatedAt', 'sentAt'],
        'feedback' => ['submittedAt', 'updatedAt', 'createdAt'],
        'pirs' => ['publishedAt', 'updatedAt', 'createdAt'],
        'improvement_actions' => ['completedAt', 'updatedAt', 'createdAt'],
        'attachments' => ['uploadedAt'],
    ];

    public function __construct(
        private readonly StorageInterface $store,
        private readonly ArchiveHoldService $holds,
        private readonly AttachmentRepositoryInterface $attachments,
        private readonly AttachmentStorage $attachmentStorage,
        private readonly ?AttachmentAuditService $audit = null,
        private readonly ?ItsmConfig $config = null,
    ) {
    }

    /** @return array<string,int> */
    public function defaultAges(): array
    {
        $cfg = $this->config?->get('retention', []);
        $ages = is_array($cfg) && is_array($cfg['objectAgesDays'] ?? null) ? $cfg['objectAgesDays'] : [];
        $out = [];
        foreach (self::TYPES as $type) {
            $out[$type] = max(1, (int) ($ages[$type] ?? 365));
        }
        return $out;
    }

    /** @return array<string,mixed> */
    public function run(?string $tenantId, array $options = []): array
    {
        $dryRun = (bool) ($options['dryRun'] ?? false);
        $mode = strtolower(trim((string) ($options['mode'] ?? 'anonymize')));
        if (!in_array($mode, ['anonymize', 'delete'], true)) {
            throw new \InvalidArgumentException('Retention mode must be anonymize or delete.');
        }
        if (!$dryRun && $this->store->isReadOnly()) {
            throw new \RuntimeException('The data store is read-only; retention mutations cannot run.');
        }
        $ages = $this->defaultAges();
        if (isset($options['olderThanDays']) && is_numeric($options['olderThanDays'])) {
            $days = max(1, (int) $options['olderThanDays']);
            foreach (array_keys($ages) as $type) {
                $ages[$type] = $days;
            }
        }
        $typeFilter = isset($options['types']) && is_array($options['types']) && $options['types'] !== []
            ? array_values(array_intersect(self::TYPES, array_map('strval', $options['types'])))
            : self::TYPES;
        $tenantIds = $tenantId !== null && $tenantId !== '' ? [$tenantId] : $this->store->tenantIds();
        $now = time();
        $summary = ['mode' => $mode, 'dryRun' => $dryRun, 'agesDays' => $ages, 'typesSelected' => $typeFilter, 'tenants' => []];
        foreach ($tenantIds as $tid) {
            $tenantSummary = [];
            foreach ($typeFilter as $type) {
                $cutoff = $now - $ages[$type] * 86400;
                $tenantSummary[$type] = match ($type) {
                    'attachments' => $this->runAttachments($tid, $cutoff, $mode, $dryRun),
                    'comments' => $this->runComments($tid, $cutoff, $mode, $dryRun),
                    default => $this->runRecords($tid, $type, $cutoff, $mode, $dryRun),
                };
            }
            $totals = ['anonymised' => 0, 'deleted' => 0, 'skippedHolds' => 0];
            foreach ($tenantSummary as $row) {
                $totals['anonymised'] += (int) ($row['anonymised'] ?? 0);
                $totals['deleted'] += (int) ($row['deleted'] ?? 0);
                $totals['skippedHolds'] += (int) ($row['skippedHolds'] ?? 0);
            }
            $tenantSummary['_totals'] = $totals;
            $summary['tenants'][$tid] = $tenantSummary;
            if (!$this->store->isReadOnly()) {
                $this->logRun($tid, $mode, $dryRun, $typeFilter, $totals);
            }
        }
        return $summary;
    }

    /** @return array<string,int> */
    private function runRecords(string $tenantId, string $type, int $cutoffTs, string $mode, bool $dryRun): array
    {
        $file = self::FILES[$type];
        $result = ['scanned' => 0, 'eligible' => 0, 'anonymised' => 0, 'deleted' => 0, 'skippedHolds' => 0];
        if (!$this->store->tenantFileExists($tenantId, $file)) {
            return $result;
        }
        $doc = $this->store->readTenant($tenantId, $file, ['version' => 1, 'items' => []]);
        $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
        $changed = false;
        $kept = [];
        $nowIso = Dates::now();
        foreach ($items as $item) {
            if (!is_array($item)) {
                $kept[] = $item;
                continue;
            }
            $result['scanned']++;
            if (($item['archived'] ?? false) === true) {
                $kept[] = $item;
                continue;
            }
            $status = (string) ($item['status'] ?? '');
            if (!in_array($status, self::TERMINAL[$type] ?? [], true)) {
                $kept[] = $item;
                continue;
            }
            $date = $this->recordDate($type, $item);
            if ($date === null || $date >= $cutoffTs) {
                $kept[] = $item;
                continue;
            }
            $result['eligible']++;
            $id = (string) ($item['id'] ?? '');
            $holds = $this->holds->blocksPayload($tenantId, $type, $id, $item);
            $holdObject = $type === 'outbox' ? 'outbox' : ($type === 'feedback' ? 'feedback' : $type);
            if ($holds === [] && $holdObject !== $type) {
                $holds = $this->holds->blocksPayload($tenantId, $holdObject, $id, $item);
            }
            if ($holds !== []) {
                $result['skippedHolds']++;
                $kept[] = $item;
                continue;
            }
            $changed = true;
            if ($mode === 'delete') {
                $result['deleted']++;
                if (!$dryRun) {
                    $this->deleteEntityAttachments($tenantId, $type, $id);
                }
                continue;
            }
            $kept[] = $this->anonymiseItem($type, $item, $id, $nowIso);
            $result['anonymised']++;
        }
        if ($changed && !$dryRun) {
            $this->store->mutateTenant($tenantId, $file, static function (array &$target) use ($kept): void {
                $target['version'] = 1;
                $target['items'] = array_values($kept);
            }, ['version' => 1, 'items' => []]);
        }
        return $result;
    }

    /** @return array<string,int> */
    private function runComments(string $tenantId, int $cutoffTs, string $mode, bool $dryRun): array
    {
        $result = ['scanned' => 0, 'eligible' => 0, 'anonymised' => 0, 'deleted' => 0, 'skippedHolds' => 0];
        $nowIso = Dates::now();
        foreach (['tickets', 'changes', 'problems', 'service_requests'] as $type) {
            $file = self::FILES[$type];
            if (!$this->store->tenantFileExists($tenantId, $file)) {
                continue;
            }
            $doc = $this->store->readTenant($tenantId, $file, ['version' => 1, 'items' => []]);
            $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            $changed = false;
            foreach ($items as $index => $item) {
                if (!is_array($item) || !is_array($item['comments'] ?? null)) {
                    continue;
                }
                $keptComments = [];
                foreach ($item['comments'] as $comment) {
                    if (!is_array($comment)) {
                        $keptComments[] = $comment;
                        continue;
                    }
                    $result['scanned']++;
                    $ts = strtotime((string) ($comment['createdAt'] ?? $comment['at'] ?? ''));
                    if ($ts === false || $ts >= $cutoffTs) {
                        $keptComments[] = $comment;
                        continue;
                    }
                    $result['eligible']++;
                    $parentHolds = $this->holds->blocksPayload($tenantId, $type, (string) ($item['id'] ?? ''), $item);
                    $commentHolds = $this->holds->blocksPayload($tenantId, 'comments', (string) ($comment['id'] ?? ''), $comment);
                    if ($parentHolds !== [] || $commentHolds !== []) {
                        $result['skippedHolds']++;
                        $keptComments[] = $comment;
                        continue;
                    }
                    $changed = true;
                    if ($mode === 'delete') {
                        $result['deleted']++;
                        continue;
                    }
                    $comment['authorId'] = null;
                    $comment['authorName'] = 'Anonymised user';
                    $comment['body'] = '[anonymised]';
                    $comment['anonymisedAt'] = $nowIso;
                    $result['anonymised']++;
                    $keptComments[] = $comment;
                }
                if ($changed) {
                    $items[$index]['comments'] = array_values($keptComments);
                }
            }
            if ($changed && !$dryRun) {
                $this->store->mutateTenant($tenantId, $file, static function (array &$target) use ($items): void {
                    $target['version'] = 1;
                    $target['items'] = array_values($items);
                }, ['version' => 1, 'items' => []]);
            }
        }
        return $result;
    }

    /** @return array<string,int> */
    private function runAttachments(string $tenantId, int $cutoffTs, string $mode, bool $dryRun): array
    {
        $result = ['scanned' => 0, 'eligible' => 0, 'anonymised' => 0, 'deleted' => 0, 'skippedHolds' => 0];
        $rows = $this->attachments->forTenant($tenantId);
        foreach ($rows as $attachment) {
            $result['scanned']++;
            $ts = strtotime($attachment->uploadedAt);
            if ($ts === false || $ts >= $cutoffTs) {
                continue;
            }
            $payload = [
                'id' => $attachment->id, 'entityType' => $attachment->entityType, 'entityId' => $attachment->entityId,
                'filename' => $attachment->filename, 'uploadedById' => $attachment->uploadedById,
            ];
            $holds = $this->holds->blocksPayload($tenantId, 'attachments', $attachment->id, $payload);
            if ($holds !== []) {
                $result['skippedHolds']++;
                continue;
            }
            $result['eligible']++;
            $result['deleted']++;
            if (!$dryRun) {
                $this->attachments->delete($tenantId, $attachment->id);
                $this->attachmentStorage->delete($attachment->id, $tenantId, AttachmentStorage::appForEntityType($attachment->entityType));
                $this->audit?->record($tenantId, 'retention_deleted', $attachment->id, null, [
                    'filename' => $attachment->filename, 'mode' => $mode, 'entityType' => $attachment->entityType,
                ]);
            }
        }
        return $result;
    }

    /** @return array<string,mixed> */
    private function anonymiseItem(string $type, array $item, string $id, string $now): array
    {
        $placeholder = '[anonymised]';
        $deletedEmail = 'anonymised+' . substr(hash('sha256', $id), 0, 12) . '@deleted.invalid';
        switch ($type) {
            case 'tickets':
                if (is_array($item['requester'] ?? null)) {
                    $item['requester']['name'] = 'Anonymised requester';
                    $item['requester']['email'] = $deletedEmail;
                    $item['requester']['phone'] = null;
                    $item['requester']['location'] = null;
                    $item['requester']['jobTitle'] = null;
                    $item['requester']['notifyRequester'] = false;
                }
                $item['description'] = $placeholder;
                $item['resolutionNotes'] = $item['resolutionNotes'] ?? null;
                break;
            case 'changes':
                foreach (['description', 'reason', 'implementationPlan', 'rollbackPlan', 'testPlan', 'implementationNotes', 'decisionNote', 'cancelReason'] as $field) {
                    if (array_key_exists($field, $item) && $item[$field] !== null && $item[$field] !== '') {
                        $item[$field] = $placeholder;
                    }
                }
                break;
            case 'problems':
                foreach (['description', 'symptoms', 'workaround', 'rootCause', 'resolutionNotes'] as $field) {
                    if (array_key_exists($field, $item) && $item[$field] !== null && $item[$field] !== '') {
                        $item[$field] = $placeholder;
                    }
                }
                break;
            case 'service_requests':
                $item['requesterName'] = 'Anonymised requester';
                $item['requesterEmail'] = $deletedEmail;
                $item['requesterPhone'] = null;
                $item['requesterLocation'] = null;
                $item['requesterJobTitle'] = null;
                $item['description'] = $placeholder;
                $item['formData'] = [];
                break;
            case 'pirs':
                foreach (['title', 'summary', 'timelineNotes', 'rootCause', 'whatWentWell', 'whatWentPoorly', 'lessonsLearned'] as $field) {
                    if (array_key_exists($field, $item) && $item[$field] !== null && $item[$field] !== '') {
                        $item[$field] = $placeholder;
                    }
                }
                break;
            case 'improvement_actions':
                foreach (['title', 'description', 'benefit', 'progressNotes', 'sourceLabel'] as $field) {
                    if (array_key_exists($field, $item) && $item[$field] !== null && $item[$field] !== '') {
                        $item[$field] = $placeholder;
                    }
                }
                break;
            case 'outbox':
                $item['toEmail'] = $deletedEmail;
                $item['toName'] = '';
                $item['subject'] = $placeholder;
                $item['textBody'] = $placeholder;
                $item['htmlBody'] = '<p>' . $placeholder . '</p>';
                $item['error'] = null;
                break;
            case 'feedback':
                $item['comment'] = null;
                $item['consentContact'] = false;
                break;
        }
        if (isset($item['comments']) && is_array($item['comments'])) {
            foreach ($item['comments'] as $i => $comment) {
                if (is_array($comment)) {
                    $item['comments'][$i]['authorId'] = null;
                    $item['comments'][$i]['authorName'] = 'Anonymised user';
                    $item['comments'][$i]['body'] = $placeholder;
                }
            }
        }
        if (isset($item['events']) && is_array($item['events'])) {
            foreach ($item['events'] as $i => $event) {
                if (is_array($event)) {
                    $item['events'][$i]['message'] = $placeholder;
                    $item['events'][$i]['meta'] = [];
                }
            }
        }
        $item['anonymisedAt'] = $now;
        return $item;
    }

    private function deleteEntityAttachments(string $tenantId, string $type, string $id): void
    {
        $entityType = match ($type) {
            'tickets' => 'ticket',
            'changes' => 'change',
            'problems' => 'problem',
            'service_requests' => 'service_request',
            default => null,
        };
        if ($entityType === null) {
            return;
        }
        foreach ($this->attachments->forEntity($tenantId, $entityType, $id) as $attachment) {
            $this->attachments->delete($tenantId, $attachment->id);
            $this->attachmentStorage->delete($attachment->id, $tenantId, AttachmentStorage::appForEntityType($attachment->entityType));
            $this->audit?->record($tenantId, 'retention_deleted', $attachment->id, null, [
                'filename' => $attachment->filename, 'entityType' => $attachment->entityType, 'entityId' => $attachment->entityId,
            ]);
        }
    }

    private function recordDate(string $type, array $item): ?int
    {
        foreach (self::DATE_FIELDS[$type] ?? ['updatedAt', 'createdAt'] as $field) {
            $value = $item[$field] ?? null;
            if (is_string($value) && $value !== '') {
                $ts = strtotime($value);
                if ($ts !== false) {
                    return $ts;
                }
            }
        }
        return null;
    }

    /** @param string[] $types @param array<string,int> $totals */
    private function logRun(string $tenantId, string $mode, bool $dryRun, array $types, array $totals): void
    {
        $entry = [
            'id' => Ids::new('retrun'),
            'tenantId' => $tenantId,
            'runAt' => Dates::now(),
            'mode' => $mode,
            'dryRun' => $dryRun,
            'types' => $types,
            'totals' => $totals,
        ];
        try {
            $this->store->mutateTenant($tenantId, self::RUNS_FILE, static function (array &$doc) use ($entry): void {
                $doc['version'] = 1;
                $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
                $items[] = $entry;
                if (count($items) > 100) {
                    $items = array_slice($items, -100);
                }
                $doc['items'] = array_values($items);
            }, ['version' => 1, 'items' => []]);
        } catch (\Throwable) {
            // Retention summary remains usable if the operational run log cannot be written.
        }
    }
}
