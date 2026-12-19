<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\JobHandlerInterface;
use TinyTickets\Dto\JobDTO;

/** Core durable job consumer for yearly closed-record archiving. */
final class ArchiveRecordsJobHandler implements JobHandlerInterface
{
    public function __construct(private readonly ArchiveService $archive)
    {
    }

    public function type(): string
    {
        return 'archive_records';
    }

    public function handle(JobDTO $job): array
    {
        $days = $job->payload['olderThanDays'] ?? 90;
        $days = max(0, min(3650, is_numeric($days) ? (int) $days : 90));
        $dryRun = filter_var($job->payload['dryRun'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $summary = $this->archive->run($days, $dryRun);
        return [
            'dryRun' => $dryRun,
            'olderThanDays' => $days,
            'moved' => $summary['moved'],
            'archivedYears' => $summary['archivedYears'],
        ];
    }
}
