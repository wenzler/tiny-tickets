<?php
declare(strict_types=1);
namespace TinyTickets\Dto;

/** Immutable Markdown revision of a Doc Drawer page. */
final class DrawerRevisionDTO
{
    /** @param array<int, array<string, mixed>> $attachments */
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $drawerId,
        public string $nodeId,
        public int $revisionNumber,
        public ?string $parentRevisionId,
        public string $hash,
        public string $title,
        public string $markdown,
        public string $message,
        public array $attachments,
        public string $authorId,
        public string $authorName,
        public string $createdAt,
        public string $status = 'draft',
        /** @var array<int, array<string, mixed>> */
        public array $workflow = [],
        /** @var array<int, array<string, mixed>> */
        public array $connectorSnapshots = [],
    ) {
    }

    public static function fromArray(array $d): self
    {
        $attachments = [];
        foreach (($d['attachments'] ?? []) as $row) {
            if (is_array($row)) {
                $attachments[] = $row;
            }
        }
        $workflow = [];
        if (is_array($d['workflow'] ?? null)) {
            foreach ($d['workflow'] as $entry) {
                if (is_array($entry)) {
                    $workflow[] = $entry;
                }
            }
        }
        $connectorSnapshots = [];
        if (is_array($d['connectorSnapshots'] ?? null)) {
            foreach ($d['connectorSnapshots'] as $entry) {
                if (is_array($entry)) {
                    $connectorSnapshots[] = $entry;
                }
            }
        }
        return new self(
            (string) ($d['id'] ?? ''), (string) ($d['tenantId'] ?? ''), (string) ($d['drawerId'] ?? ''),
            (string) ($d['nodeId'] ?? ''), max(1, (int) ($d['revisionNumber'] ?? 1)),
            isset($d['parentRevisionId']) && $d['parentRevisionId'] !== '' ? (string) $d['parentRevisionId'] : null,
            (string) ($d['hash'] ?? ''), (string) ($d['title'] ?? ''), (string) ($d['markdown'] ?? ''),
            (string) ($d['message'] ?? ''), $attachments, (string) ($d['authorId'] ?? ''),
            (string) ($d['authorName'] ?? ''), (string) ($d['createdAt'] ?? ''),
            (string) ($d['status'] ?? 'draft'), $workflow, $connectorSnapshots,
        );
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id, 'tenantId' => $this->tenantId, 'drawerId' => $this->drawerId,
            'nodeId' => $this->nodeId, 'revisionNumber' => $this->revisionNumber,
            'parentRevisionId' => $this->parentRevisionId, 'hash' => $this->hash,
            'title' => $this->title, 'markdown' => $this->markdown, 'message' => $this->message,
            'attachments' => array_values($this->attachments), 'authorId' => $this->authorId,
            'authorName' => $this->authorName, 'createdAt' => $this->createdAt, 'status' => $this->status,
            'workflow' => array_values($this->workflow),
            'connectorSnapshots' => array_values($this->connectorSnapshots),
        ];
    }
}
