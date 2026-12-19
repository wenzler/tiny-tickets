<?php
declare(strict_types=1);
namespace TinyTickets\Dto;
final class DataListEntryDTO
{
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $listKey,
        public string $label,
        public string $description,
        public bool $active,
        public bool $base = false,
        public string $createdAt = '',
        public string $updatedAt = '',
        public string $icon = '',
        public string $color = '',
        public int $sortOrder = 100,
    ) {}
    /** @param array<string,mixed> $d */
    public static function fromArray(array $d): self
    {
        return new self(
            (string)($d['id']??''),
            (string)($d['tenantId']??''),
            (string)($d['listKey']??''),
            (string)($d['label']??''),
            (string)($d['description']??''),
            (bool)($d['active']??true),
            false,
            (string)($d['createdAt']??''),
            (string)($d['updatedAt']??''),
            (string)($d['icon']??''),
            (string)($d['color']??''),
            max(0, (int)($d['sortOrder']??100)),
        );
    }
    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'id'=>$this->id,'tenantId'=>$this->tenantId,'listKey'=>$this->listKey,
            'label'=>$this->label,'description'=>$this->description,'active'=>$this->active,
            'icon'=>$this->icon,'color'=>$this->color,'sortOrder'=>$this->sortOrder,
            'createdAt'=>$this->createdAt,'updatedAt'=>$this->updatedAt,
        ];
    }
    /** @return array<string,mixed> */
    public function toPublicArray(): array
    {
        return $this->toArray() + ['base'=>$this->base];
    }
}
