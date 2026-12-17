<?php
declare(strict_types=1);
namespace TinyTickets\Dto;
final class CategoryDTO
{
    public function __construct(
        public string $id, public string $tenantId, public string $objectType,
        public string $label, public string $description, public bool $active,
        public bool $base, public string $createdAt, public string $updatedAt,
    ) {}
    public static function fromArray(array $d): self {
        return new self((string)($d['id']??''),(string)($d['tenantId']??''),(string)($d['objectType']??''),(string)($d['label']??''),(string)($d['description']??''),(bool)($d['active']??true),(bool)($d['base']??false),(string)($d['createdAt']??''),(string)($d['updatedAt']??''));
    }
    public function toArray(): array {
        return ['id'=>$this->id,'tenantId'=>$this->tenantId,'objectType'=>$this->objectType,'label'=>$this->label,'description'=>$this->description,'active'=>$this->active,'base'=>$this->base,'createdAt'=>$this->createdAt,'updatedAt'=>$this->updatedAt];
    }
}
