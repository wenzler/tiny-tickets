<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/**
 * Tenant-defined change template / standard change model. Templates prefill
 * change fields and can mark repeatable low-risk standard changes as
 * pre-approved. Created changes keep a snapshot of the template name/version
 * so later template edits never rewrite history.
 */
final class ChangeTemplateDTO
{
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $name,
        public string $description,
        public string $changeType,
        public string $risk,
        public string $impact,
        public string $category,
        public string $titleTemplate,
        public string $descriptionTemplate,
        public string $reasonTemplate,
        public string $implementationPlan,
        public string $rollbackPlan,
        public string $testPlan,
        public ?int $scheduleDay,
        public ?string $scheduleStartTime,
        public ?int $scheduleDurationMinutes,
        public bool $preApproved,
        public bool $active,
        public int $version,
        public string $createdById,
        public string $updatedById,
        public string $createdAt,
        public string $updatedAt,
    ) {
    }

    public static function fromArray(array $data): self
    {
        return new self(
            (string) ($data['id'] ?? ''),
            (string) ($data['tenantId'] ?? ''),
            (string) ($data['name'] ?? ''),
            (string) ($data['description'] ?? ''),
            (string) ($data['changeType'] ?? 'standard'),
            (string) ($data['risk'] ?? 'low'),
            (string) ($data['impact'] ?? 'low'),
            (string) ($data['category'] ?? 'other'),
            (string) ($data['titleTemplate'] ?? ''),
            (string) ($data['descriptionTemplate'] ?? ''),
            (string) ($data['reasonTemplate'] ?? ''),
            (string) ($data['implementationPlan'] ?? ''),
            (string) ($data['rollbackPlan'] ?? ''),
            (string) ($data['testPlan'] ?? ''),
            isset($data['scheduleDay']) && $data['scheduleDay'] !== '' && $data['scheduleDay'] !== null ? (int) $data['scheduleDay'] : null,
            isset($data['scheduleStartTime']) && $data['scheduleStartTime'] !== '' ? (string) $data['scheduleStartTime'] : null,
            isset($data['scheduleDurationMinutes']) && $data['scheduleDurationMinutes'] !== '' && $data['scheduleDurationMinutes'] !== null ? (int) $data['scheduleDurationMinutes'] : null,
            (bool) ($data['preApproved'] ?? false),
            (bool) ($data['active'] ?? true),
            max(1, (int) ($data['version'] ?? 1)),
            (string) ($data['createdById'] ?? ''),
            (string) ($data['updatedById'] ?? ''),
            (string) ($data['createdAt'] ?? ''),
            (string) ($data['updatedAt'] ?? ''),
        );
    }

    /** @param array<string, string> $vars */
    public function replacePlaceholders(string $text, array $vars): string
    {
        $replacements = [];
        foreach ($vars as $key => $value) {
            $replacements['${' . $key . '}'] = (string) $value;
        }
        return strtr($text, $replacements);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'tenantId' => $this->tenantId,
            'name' => $this->name,
            'description' => $this->description,
            'changeType' => $this->changeType,
            'risk' => $this->risk,
            'impact' => $this->impact,
            'category' => $this->category,
            'titleTemplate' => $this->titleTemplate,
            'descriptionTemplate' => $this->descriptionTemplate,
            'reasonTemplate' => $this->reasonTemplate,
            'implementationPlan' => $this->implementationPlan,
            'rollbackPlan' => $this->rollbackPlan,
            'testPlan' => $this->testPlan,
            'scheduleDay' => $this->scheduleDay,
            'scheduleStartTime' => $this->scheduleStartTime,
            'scheduleDurationMinutes' => $this->scheduleDurationMinutes,
            'preApproved' => $this->preApproved,
            'active' => $this->active,
            'version' => $this->version,
            'createdById' => $this->createdById,
            'updatedById' => $this->updatedById,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
        ];
    }
}
