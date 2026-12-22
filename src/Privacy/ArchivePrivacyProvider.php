<?php

declare(strict_types=1);

namespace TinyTickets\Privacy;

use TinyTickets\Contracts\PrivacySubjectProviderInterface;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Services\DataLifecycleService;

/** Stage-1/stage-2 archive privacy provider over the lifecycle engine. */
final class ArchivePrivacyProvider implements PrivacySubjectProviderInterface
{
    public function __construct(private readonly DataLifecycleService $lifecycle)
    {
    }

    public function id(): string
    {
        return 'archive_stages';
    }

    public function label(): string
    {
        return 'Archive stages (near-line & long-term)';
    }

    public function capabilities(): array
    {
        return ['lookup', 'export', 'erase', 'rectify', 'restrict'];
    }

    public function preview(PrivacySubject $subject): array
    {
        $summary = $this->lifecycle->archiveSubjectSummary($subject->tenantId, $subject->email, $subject->name);
        return [
            'counts' => $summary['counts'] ?? [],
            'items' => [],
            'holds' => is_array($summary['holds'] ?? null) ? $summary['holds'] : [],
            'links' => ['archive' => $summary],
        ];
    }

    public function export(PrivacySubject $subject, bool $includeInternal): array
    {
        $data = $this->lifecycle->exportSubjectArchiveData($subject->tenantId, $subject->email, $subject->name);
        return [
            'counts' => [
                'archiveRecords' => (int) ($data['counts']['records'] ?? 0),
                'archiveStage2Records' => (int) ($data['counts']['stage2Records'] ?? 0),
                'archiveDrawers' => (int) ($data['counts']['drawers'] ?? 0),
                'archiveStage2Drawers' => (int) ($data['counts']['stage2Drawers'] ?? 0),
            ],
            'summary' => ['archive' => $data['counts'] ?? []],
            'sections' => ['archive' => $data],
        ];
    }

    public function erase(AuthContextDTO $ctx, PrivacySubject $subject, array $options = []): array
    {
        $result = $this->lifecycle->eraseArchiveSubject(
            $subject->tenantId,
            $subject->email,
            $subject->name,
            (bool) ($options['overrideLegalHold'] ?? false),
            (string) ($options['overrideReason'] ?? '')
        );
        return ['counts' => is_array($result['counts'] ?? null) ? $result['counts'] : []];
    }

    public function rectify(AuthContextDTO $ctx, PrivacySubject $subject, array $changes, array $options = []): array
    {
        $result = $this->lifecycle->rectifyArchiveSubject($subject->tenantId, $subject->name, $subject->email, $changes);
        return ['counts' => is_array($result['counts'] ?? null) ? $result['counts'] : []];
    }

    public function restrict(AuthContextDTO $ctx, PrivacySubject $subject, bool $restricted, string $reference = '', array $options = []): array
    {
        $result = $this->lifecycle->setArchiveRestriction($subject->tenantId, $subject->email, $subject->name, $restricted, $reference);
        return ['counts' => is_array($result['counts'] ?? null) ? $result['counts'] : []];
    }

    public function withdrawConsent(AuthContextDTO $ctx, PrivacySubject $subject, string $reference = '', array $options = []): array
    {
        return ['counts' => []];
    }
}
