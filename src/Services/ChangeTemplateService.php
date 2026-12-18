<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use DateTimeImmutable;
use DateTimeZone;
use TinyTickets\Contracts\ChangeTemplateRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\ChangeTemplateDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\Input;
use TinyTickets\Support\ItsmConfig;

/**
 * Tenant-defined change templates and standard change models. Templates
 * prefill change fields, can provide a recurring UTC schedule pattern and may
 * mark standard changes as pre-approved. Management requires changes.manage.
 */
final class ChangeTemplateService
{
    public function __construct(
        private readonly ChangeTemplateRepositoryInterface $repo,
        private readonly ItsmConfig $config,
        private readonly ?CategoryService $categories = null,
    ) {
    }

    /** @return ChangeTemplateDTO[] */
    public function allForTenant(string $tenantId, bool $includeInactive = false): array
    {
        return array_values(array_filter(
            $this->repo->forTenant($tenantId),
            static fn (ChangeTemplateDTO $t): bool => $includeInactive || $t->active
        ));
    }

    public function find(string $tenantId, string $id): ?ChangeTemplateDTO
    {
        return $this->repo->find($tenantId, $id);
    }

    public function requireActive(string $tenantId, string $id): ChangeTemplateDTO
    {
        $template = $this->repo->find($tenantId, $id);
        if ($template === null || !$template->active) {
            throw HttpException::validation(['templateId' => 'Select an active change template.']);
        }
        return $template;
    }

    /** @return array<string, mixed> */
    public function toApi(ChangeTemplateDTO $t): array
    {
        $data = $t->toArray();
        $data['changeTypeLabel'] = $this->config->changeTypeLabel($t->changeType);
        $data['riskLabel'] = $this->config->changeRiskLabel($t->risk);
        $data['impactLabel'] = $this->config->changeImpactLabel($t->impact);
        $data['categoryLabel'] = $this->categories !== null
            ? $this->categories->labelFor($t->tenantId, 'change', $t->category)
            : $this->config->changeCategoryLabel($t->category);
        $data['scheduleLabel'] = $this->scheduleLabel($t);
        return $data;
    }

    /** @return array<int, array<string, mixed>> */
    public function listApi(AuthContextDTO $ctx, bool $includeInactive = false): array
    {
        if (!$ctx->can('app:tiny_tickets:changes.viewAll') && !$ctx->can('app:tiny_tickets:changes.manage')) {
            throw HttpException::forbidden('You do not have permission to view change templates.');
        }
        return array_map(fn (ChangeTemplateDTO $t): array => $this->toApi($t), $this->allForTenant($ctx->tenant->id, $includeInactive && $ctx->can('app:tiny_tickets:changes.manage')));
    }

    public function create(AuthContextDTO $ctx, array $input): ChangeTemplateDTO
    {
        $this->requireManage($ctx);
        $now = Dates::now();
        $clean = $this->validate($ctx, $input, null);
        $template = new ChangeTemplateDTO(
            id: Ids::new('ctpl'),
            tenantId: $ctx->tenant->id,
            name: $clean['name'],
            description: $clean['description'],
            changeType: $clean['changeType'],
            risk: $clean['risk'],
            impact: $clean['impact'],
            category: $clean['category'],
            titleTemplate: $clean['titleTemplate'],
            descriptionTemplate: $clean['descriptionTemplate'],
            reasonTemplate: $clean['reasonTemplate'],
            implementationPlan: $clean['implementationPlan'],
            rollbackPlan: $clean['rollbackPlan'],
            testPlan: $clean['testPlan'],
            scheduleDay: $clean['scheduleDay'],
            scheduleStartTime: $clean['scheduleStartTime'],
            scheduleDurationMinutes: $clean['scheduleDurationMinutes'],
            preApproved: $clean['preApproved'],
            active: true,
            version: 1,
            createdById: $ctx->user->id,
            updatedById: $ctx->user->id,
            createdAt: $now,
            updatedAt: $now,
        );
        $this->repo->save($template);
        return $template;
    }

    public function update(AuthContextDTO $ctx, string $id, array $input): ChangeTemplateDTO
    {
        $this->requireManage($ctx);
        $existing = $this->repo->find($ctx->tenant->id, $id);
        if ($existing === null) {
            throw HttpException::notFound('Change template not found.', 'change_template_not_found');
        }
        $raw = array_merge($existing->toArray(), $input);
        $clean = $this->validate($ctx, $raw, $existing);
        if (Input::has($input, 'active')) {
            $clean['active'] = Input::bool($input['active'], $existing->active);
        }
        $now = Dates::now();
        $template = new ChangeTemplateDTO(
            id: $existing->id,
            tenantId: $existing->tenantId,
            name: $clean['name'],
            description: $clean['description'],
            changeType: $clean['changeType'],
            risk: $clean['risk'],
            impact: $clean['impact'],
            category: $clean['category'],
            titleTemplate: $clean['titleTemplate'],
            descriptionTemplate: $clean['descriptionTemplate'],
            reasonTemplate: $clean['reasonTemplate'],
            implementationPlan: $clean['implementationPlan'],
            rollbackPlan: $clean['rollbackPlan'],
            testPlan: $clean['testPlan'],
            scheduleDay: $clean['scheduleDay'],
            scheduleStartTime: $clean['scheduleStartTime'],
            scheduleDurationMinutes: $clean['scheduleDurationMinutes'],
            preApproved: $clean['preApproved'],
            active: $clean['active'] ?? $existing->active,
            version: $existing->version + 1,
            createdById: $existing->createdById,
            updatedById: $ctx->user->id,
            createdAt: $existing->createdAt,
            updatedAt: $now,
        );
        $this->repo->save($template);
        return $template;
    }

    public function deactivate(AuthContextDTO $ctx, string $id): ChangeTemplateDTO
    {
        return $this->update($ctx, $id, ['active' => false]);
    }

    /**
     * Build prefilled change values from a template. Empty input fields are
     * filled; placeholders resolve against the supplied variables.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function prefill(ChangeTemplateDTO $template, array $input = [], array $vars = []): array
    {
        $vars = array_merge([
            'date' => Dates::day(Dates::now()),
            'service' => '',
            'title' => (string) ($input['title'] ?? ''),
        ], $vars);
        $value = static function (mixed $candidate): string {
            if (is_string($candidate)) {
                return trim($candidate);
            }
            return is_int($candidate) || is_float($candidate) ? trim((string) $candidate) : '';
        };
        $put = static function (array &$target, string $key, mixed $raw) use ($value, $template, $vars): void {
            if ($value($target[$key] ?? '') !== '') {
                return;
            }
            $text = $value($raw);
            if ($text === '') {
                return;
            }
            $target[$key] = $template->replacePlaceholders($text, $vars);
        };
        $out = $input;
        $put($out, 'title', $template->titleTemplate);
        $put($out, 'description', $template->descriptionTemplate);
        $put($out, 'reason', $template->reasonTemplate);
        $put($out, 'implementationPlan', $template->implementationPlan);
        $put($out, 'rollbackPlan', $template->rollbackPlan);
        $put($out, 'testPlan', $template->testPlan);
        foreach (['type' => 'changeType', 'risk' => 'risk', 'impact' => 'impact', 'category' => 'category'] as $target => $source) {
            if ($value($out[$target] ?? '') === '') {
                $out[$target] = $template->{$source};
            }
        }
        return $out;
    }

    /**
     * Next occurrence of the template's weekly UTC schedule from $now.
     *
     * @return array{start:string,end:string}|null
     */
    public function nextWindow(ChangeTemplateDTO $template, ?string $now = null): ?array
    {
        if ($template->scheduleDay === null || $template->scheduleStartTime === null || $template->scheduleDurationMinutes === null) {
            return null;
        }
        $now = $now ?? Dates::now();
        try {
            $zone = new DateTimeZone('UTC');
            $base = new DateTimeImmutable($now, $zone);
            [$hour, $minute] = array_map('intval', explode(':', $template->scheduleStartTime));
            $candidate = $base->setTime($hour, $minute, 0);
            $currentDow = (int) $base->format('w');
            $delta = ($template->scheduleDay - $currentDow + 7) % 7;
            if ($delta === 0 && $candidate <= $base) {
                $delta = 7;
            }
            $candidate = $candidate->modify(sprintf('+%d days', $delta));
            $start = $candidate->format('Y-m-d\TH:i:s.v\Z');
            $end = $candidate->modify(sprintf('+%d minutes', $template->scheduleDurationMinutes))->format('Y-m-d\TH:i:s.v\Z');
            return ['start' => $start, 'end' => $end];
        } catch (\Throwable) {
            return null;
        }
    }

    public function scheduleLabel(ChangeTemplateDTO $template): string
    {
        if ($template->scheduleDay === null || $template->scheduleStartTime === null || $template->scheduleDurationMinutes === null) {
            return 'No recurring window';
        }
        $days = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
        $hours = intdiv($template->scheduleDurationMinutes, 60);
        $mins = $template->scheduleDurationMinutes % 60;
        $duration = trim(($hours > 0 ? $hours . 'h' : '') . ($mins > 0 ? ' ' . $mins . 'm' : ''));
        return sprintf('%s %s UTC · %s', $days[$template->scheduleDay] ?? '?', $template->scheduleStartTime, $duration);
    }

    private function requireManage(AuthContextDTO $ctx): void
    {
        if (!$ctx->can('app:tiny_tickets:changes.manage')) {
            throw HttpException::forbidden('You do not have permission to manage change templates.');
        }
    }

    /** @return array<string, mixed> */
    private function validate(AuthContextDTO $ctx, array $input, ?ChangeTemplateDTO $existing): array
    {
        $errors = [];
        $name = Input::str($input, 'name', '') ?? '';
        if (mb_strlen($name) < 3 || mb_strlen($name) > 120) {
            $errors['name'] = 'Template name must be between 3 and 120 characters.';
        } elseif ($this->nameTaken($ctx->tenant->id, $name, $existing?->id)) {
            $errors['name'] = 'A change template with this name already exists.';
        }
        $description = Input::str($input, 'description', '') ?? '';
        if (mb_strlen($description) > 500) {
            $errors['description'] = 'Description must be 500 characters or fewer.';
        }
        $changeType = Input::str($input, 'changeType', 'standard') ?? 'standard';
        if (!in_array($changeType, $this->config->changeTypeIds(), true)) {
            $errors['changeType'] = 'Select a valid change type.';
        }
        $risk = Input::str($input, 'risk', 'low') ?? 'low';
        if (!in_array($risk, $this->config->changeRiskIds(), true)) {
            $errors['risk'] = 'Select a valid risk level.';
        }
        $impact = Input::str($input, 'impact', 'low') ?? 'low';
        if (!in_array($impact, $this->config->changeImpactIds(), true)) {
            $errors['impact'] = 'Select a valid impact level.';
        }
        $category = Input::str($input, 'category', 'other') ?? 'other';
        $validCategory = $this->categories !== null
            ? $this->categories->isValid($ctx->tenant->id, 'change', $category)
            : in_array($category, $this->config->changeCategoryIds(), true);
        if (!$validCategory) {
            $errors['category'] = 'Select a valid change category.';
        }

        $texts = [];
        $limits = [
            'titleTemplate' => ['Title template', 5, 160],
            'descriptionTemplate' => ['Description template', 10, 5000],
            'reasonTemplate' => ['Reason template', 5, 2000],
            'implementationPlan' => ['Implementation plan', 10, 5000],
            'rollbackPlan' => ['Rollback plan', 10, 5000],
            'testPlan' => ['Test plan', 10, 5000],
        ];
        foreach ($limits as $key => [$label, $min, $max]) {
            $text = Input::str($input, $key, '') ?? '';
            if (trim($text) === '') {
                $errors[$key] = $label . ' is required.';
            } elseif (mb_strlen($text) < $min) {
                $errors[$key] = sprintf('%s must be at least %d characters.', $label, $min);
            } elseif (mb_strlen($text) > $max) {
                $errors[$key] = sprintf('%s must be %d characters or fewer.', $label, $max);
            }
            $texts[$key] = trim($text);
        }

        $dayRaw = $input['scheduleDay'] ?? null;
        $timeRaw = trim((string) ($input['scheduleStartTime'] ?? ''));
        $durationRaw = $input['scheduleDurationMinutes'] ?? null;
        $hasDay = $dayRaw !== null && $dayRaw !== '';
        $hasTime = $timeRaw !== '';
        $hasDuration = $durationRaw !== null && $durationRaw !== '';
        $scheduleDay = null;
        $scheduleStartTime = null;
        $scheduleDurationMinutes = null;
        if ($hasDay || $hasTime || $hasDuration) {
            if (!$hasDay || !$hasTime || !$hasDuration) {
                $errors['scheduleStartTime'] = 'Set weekday, start time and duration together, or leave all blank.';
            } else {
                $day = Input::int($dayRaw);
                if ($day === null || $day < 0 || $day > 6) {
                    $errors['scheduleDay'] = 'Select a weekday.';
                }
                if (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $timeRaw) !== 1) {
                    $errors['scheduleStartTime'] = 'Enter a UTC start time as HH:MM.';
                }
                $duration = Input::int($durationRaw);
                if ($duration === null || $duration < 15 || $duration > 10080) {
                    $errors['scheduleDurationMinutes'] = 'Duration must be between 15 minutes and 7 days.';
                }
                $scheduleDay = $day;
                $scheduleStartTime = $timeRaw;
                $scheduleDurationMinutes = $duration;
            }
        }
        $preApproved = Input::bool($input['preApproved'] ?? false, false);
        if ($preApproved && $changeType !== 'standard') {
            $errors['preApproved'] = 'Only standard changes can be pre-approved by a template.';
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        return [
            'name' => $name,
            'description' => trim($description),
            'changeType' => $changeType,
            'risk' => $risk,
            'impact' => $impact,
            'category' => $category,
            'titleTemplate' => $texts['titleTemplate'],
            'descriptionTemplate' => $texts['descriptionTemplate'],
            'reasonTemplate' => $texts['reasonTemplate'],
            'implementationPlan' => $texts['implementationPlan'],
            'rollbackPlan' => $texts['rollbackPlan'],
            'testPlan' => $texts['testPlan'],
            'scheduleDay' => $scheduleDay,
            'scheduleStartTime' => $scheduleStartTime,
            'scheduleDurationMinutes' => $scheduleDurationMinutes,
            'preApproved' => $preApproved,
        ];
    }

    private function nameTaken(string $tenantId, string $name, ?string $exceptId): bool
    {
        foreach ($this->repo->forTenant($tenantId) as $t) {
            if ($t->id !== $exceptId && mb_strtolower($t->name) === mb_strtolower($name)) {
                return true;
            }
        }
        return false;
    }
}
