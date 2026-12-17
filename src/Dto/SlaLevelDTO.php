<?php
declare(strict_types=1);
namespace TinyTickets\Dto;
final class SlaLevelDTO
{
    public function __construct(
        public string $id, public string $tenantId, public string $name,
        public string $criticality, public string $environment,
        public int $responseMinutes, public int $resolutionMinutes,
        public ?string $availabilityTarget, public string $createdAt, public string $updatedAt,
    ) {}
    public static function fromArray(array $d): self {
        return new self((string)($d['id']??''),(string)($d['tenantId']??''),(string)($d['name']??''),(string)($d['criticality']??'medium'),(string)($d['environment']??'production'),(int)($d['responseMinutes']??120),(int)($d['resolutionMinutes']??1440),isset($d['availabilityTarget'])&&$d['availabilityTarget']!==''?(string)$d['availabilityTarget']:null,(string)($d['createdAt']??''),(string)($d['updatedAt']??''));
    }
    public function toArray(): array {
        return ['id'=>$this->id,'tenantId'=>$this->tenantId,'name'=>$this->name,'criticality'=>$this->criticality,'environment'=>$this->environment,'responseMinutes'=>$this->responseMinutes,'resolutionMinutes'=>$this->resolutionMinutes,'availabilityTarget'=>$this->availabilityTarget,'createdAt'=>$this->createdAt,'updatedAt'=>$this->updatedAt];
    }
}
