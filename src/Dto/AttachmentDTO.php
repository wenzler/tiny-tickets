<?php
declare(strict_types=1);
namespace TinyTickets\Dto;

final class AttachmentDTO
{
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $entityType,
        public string $entityId,
        public string $filename,
        public string $mime,
        public string $extension,
        public int $sizeBytes,
        public string $sha256,
        public string $description,
        public string $uploadedById,
        public string $uploadedByName,
        public string $uploadedAt,
        public ?string $scanStatus = null,
        public ?string $scanError = null,
    ) {}

    /** @param array<string,mixed> $d */
    public static function fromArray(array $d): self
    {
        return new self(
            (string)($d['id']??''),
            (string)($d['tenantId']??''),
            (string)($d['entityType']??''),
            (string)($d['entityId']??''),
            (string)($d['filename']??''),
            (string)($d['mime']??'application/octet-stream'),
            (string)($d['extension']??''),
            (int)($d['sizeBytes']??0),
            (string)($d['sha256']??''),
            (string)($d['description']??''),
            (string)($d['uploadedById']??''),
            (string)($d['uploadedByName']??''),
            (string)($d['uploadedAt']??''),
            isset($d['scanStatus']) && $d['scanStatus'] !== '' ? (string)$d['scanStatus'] : null,
            isset($d['scanError']) && $d['scanError'] !== '' ? (string)$d['scanError'] : null,
        );
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'id'=>$this->id,'tenantId'=>$this->tenantId,'entityType'=>$this->entityType,'entityId'=>$this->entityId,
            'filename'=>$this->filename,'mime'=>$this->mime,'extension'=>$this->extension,'sizeBytes'=>$this->sizeBytes,
            'sha256'=>$this->sha256,'description'=>$this->description,'uploadedById'=>$this->uploadedById,'uploadedByName'=>$this->uploadedByName,'uploadedAt'=>$this->uploadedAt,'scanStatus'=>$this->scanStatus,'scanError'=>$this->scanError,
        ];
    }
}
