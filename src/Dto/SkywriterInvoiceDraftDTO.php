<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/** Tenant-scoped calculated invoice draft; no payment or tax engine runs in core. */
final class SkywriterInvoiceDraftDTO
{
    public const STATUSES = ['draft', 'pending_approval', 'approved', 'exported', 'void'];

    /**
     * @param array<int, array<string, mixed>> $lines
     * @param array<int, array<string, mixed>> $credits
     * @param array<int, array<string, mixed>> $adjustments
     * @param array<int, array<string, mixed>> $totals
     * @param string[] $sourceRollupIds
     */
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $billingAccountId,
        public string $periodStart,
        public string $periodEnd,
        public string $status = 'draft',
        public array $lines = [],
        public array $credits = [],
        public array $adjustments = [],
        public string $taxNotes = '',
        public array $totals = [],
        public string $snapshotHash = '',
        public array $sourceRollupIds = [],
        public string $currency = '',
        public string $approvalId = '',
        public string $approvedBy = '',
        public string $approvedAt = '',
        public string $exportedBy = '',
        public string $exportedAt = '',
        public string $exportFormat = '',
        public string $externalRef = '',
        public string $voidedBy = '',
        public string $voidedAt = '',
        public string $voidReason = '',
        public string $regeneratedFrom = '',
        public string $calculatedAt = '',
        public string $createdBy = '',
        public string $updatedBy = '',
        public string $createdAt = '',
        public string $updatedAt = '',
    ) {
    }

    public static function fromArray(array $data): self
    {
        $status = (string) ($data['status'] ?? 'draft');
        if (!in_array($status, self::STATUSES, true)) $status = 'draft';
        $listOfArrays = static function (mixed $raw): array {
            $out = [];
            foreach ((is_array($raw) ? $raw : []) as $row) {
                if (is_array($row)) $out[] = $row;
            }
            return $out;
        };
        $strings = static function (mixed $raw): array {
            $out = [];
            foreach ((is_array($raw) ? $raw : []) as $item) {
                if (is_scalar($item) && trim((string) $item) !== '' && !in_array(trim((string) $item), $out, true)) $out[] = trim((string) $item);
            }
            return $out;
        };
        return new self(
            (string) ($data['id'] ?? ''), (string) ($data['tenantId'] ?? ''),
            (string) ($data['billingAccountId'] ?? ''), (string) ($data['periodStart'] ?? ''),
            (string) ($data['periodEnd'] ?? ''), $status, $listOfArrays($data['lines'] ?? []),
            $listOfArrays($data['credits'] ?? []), $listOfArrays($data['adjustments'] ?? []),
            (string) ($data['taxNotes'] ?? ''), $listOfArrays($data['totals'] ?? []),
            (string) ($data['snapshotHash'] ?? ''), $strings($data['sourceRollupIds'] ?? []),
            strtoupper((string) ($data['currency'] ?? '')), (string) ($data['approvalId'] ?? ''),
            (string) ($data['approvedBy'] ?? ''), (string) ($data['approvedAt'] ?? ''),
            (string) ($data['exportedBy'] ?? ''), (string) ($data['exportedAt'] ?? ''),
            (string) ($data['exportFormat'] ?? ''), (string) ($data['externalRef'] ?? ''),
            (string) ($data['voidedBy'] ?? ''), (string) ($data['voidedAt'] ?? ''),
            (string) ($data['voidReason'] ?? ''), (string) ($data['regeneratedFrom'] ?? ''),
            (string) ($data['calculatedAt'] ?? ''), (string) ($data['createdBy'] ?? ''),
            (string) ($data['updatedBy'] ?? ''), (string) ($data['createdAt'] ?? ''),
            (string) ($data['updatedAt'] ?? ''),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id, 'tenantId' => $this->tenantId, 'billingAccountId' => $this->billingAccountId,
            'periodStart' => $this->periodStart, 'periodEnd' => $this->periodEnd, 'status' => $this->status,
            'lines' => array_values($this->lines), 'credits' => array_values($this->credits),
            'adjustments' => array_values($this->adjustments), 'taxNotes' => $this->taxNotes,
            'totals' => array_values($this->totals), 'snapshotHash' => $this->snapshotHash,
            'sourceRollupIds' => array_values($this->sourceRollupIds), 'currency' => $this->currency,
            'approvalId' => $this->approvalId, 'approvedBy' => $this->approvedBy, 'approvedAt' => $this->approvedAt,
            'exportedBy' => $this->exportedBy, 'exportedAt' => $this->exportedAt,
            'exportFormat' => $this->exportFormat, 'externalRef' => $this->externalRef,
            'voidedBy' => $this->voidedBy, 'voidedAt' => $this->voidedAt, 'voidReason' => $this->voidReason,
            'regeneratedFrom' => $this->regeneratedFrom, 'calculatedAt' => $this->calculatedAt,
            'createdBy' => $this->createdBy, 'updatedBy' => $this->updatedBy,
            'createdAt' => $this->createdAt, 'updatedAt' => $this->updatedAt,
        ];
    }
}
