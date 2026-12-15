<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\GroupRepositoryInterface;
use TinyTickets\Contracts\RoutingRuleRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\RoutingRuleDTO;
use TinyTickets\Routing\RoutingEngine;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\Input;
use TinyTickets\Support\ItsmConfig;

/**
 * Application service for managing routing rules (admin pages) and previewing
 * routing decisions. Ticket-time routing lives in RoutingEngine.
 */
final class RoutingRuleService
{
    public function __construct(
        private readonly RoutingRuleRepositoryInterface $rules,
        private readonly GroupRepositoryInterface $groups,
        private readonly ItsmConfig $config,
        private readonly RoutingEngine $engine,
    ) {
    }

    /** @return RoutingRuleDTO[] */
    public function list(AuthContextDTO $ctx): array
    {
        return $this->rules->forTenant($ctx->tenant->id);
    }

    public function create(AuthContextDTO $ctx, array $input): RoutingRuleDTO
    {
        return $this->save($ctx, $input, null);
    }

    public function update(AuthContextDTO $ctx, string $id, array $input): RoutingRuleDTO
    {
        $existing = $this->rules->find($ctx->tenant->id, $id);
        if ($existing === null) {
            throw HttpException::notFound('Routing rule not found.', 'routing_rule_not_found');
        }
        return $this->save($ctx, $input, $existing);
    }

    public function delete(AuthContextDTO $ctx, string $id): void
    {
        $existing = $this->rules->find($ctx->tenant->id, $id);
        if ($existing === null) {
            throw HttpException::notFound('Routing rule not found.', 'routing_rule_not_found');
        }
        $this->rules->delete($ctx->tenant->id, $id);
    }

    /** @return array<string, mixed> */
    public function test(AuthContextDTO $ctx, array $input): array
    {
        $keywords = $this->normalizeKeywords($input['keywords'] ?? '');
        $title = Input::str($input, 'title', '') ?? '';
        $description = Input::str($input, 'description', '') ?? '';
        if ($title === '' && $description === '') {
            $title = implode(' ', $keywords);
        }
        return $this->engine->preview($ctx, [
            'title' => $title,
            'description' => $description,
            'category' => Input::str($input, 'category', 'other') ?: 'other',
            'priority' => Input::str($input, 'priority', 'medium') ?: 'medium',
            'channel' => Input::str($input, 'channel', 'portal') ?: 'portal',
        ]);
    }

    private function save(AuthContextDTO $ctx, array $input, ?RoutingRuleDTO $existing): RoutingRuleDTO
    {
        $isCreate = $existing === null;
        $now = Dates::now();
        $errors = [];

        $name = Input::has($input, 'name') || $isCreate ? (Input::str($input, 'name', '') ?? '') : $existing->name;
        if (mb_strlen($name) < 2 || mb_strlen($name) > 100) {
            $errors['name'] = 'Rule name must be between 2 and 100 characters.';
        }

        $description = Input::has($input, 'description') || $isCreate
            ? (Input::str($input, 'description', '') ?? '')
            : $existing->description;
        if (mb_strlen($description) > 500) {
            $errors['description'] = 'Description must be 500 characters or fewer.';
        }

        $order = $existing?->order ?? 100;
        if (Input::has($input, 'order') || $isCreate) {
            $parsed = Input::int($input['order'] ?? null);
            if ($parsed === null || $parsed < 0 || $parsed > 9999) {
                $errors['order'] = 'Evaluation order must be a whole number between 0 and 9999.';
            } else {
                $order = $parsed;
            }
        }

        $active = $existing?->active ?? true;
        if (Input::has($input, 'active')) {
            $active = Input::bool($input['active'], $active);
        }

        $match = $existing?->match ?? 'all';
        if (Input::has($input, 'match')) {
            $candidate = Input::str($input, 'match', 'all') ?? 'all';
            if (!in_array($candidate, ['all', 'any'], true)) {
                $errors['match'] = 'Condition matching must be "all" or "any".';
            } else {
                $match = $candidate;
            }
        }

        $category = $this->optionalEnum($input, 'category', $existing?->category, $this->config->categoryIds(), 'Category', $errors);
        $priority = $this->optionalEnum($input, 'priority', $existing?->priority, $this->config->priorityIds(), 'Priority', $errors);
        $channel = $this->optionalEnum($input, 'channel', $existing?->channel, $this->config->channelIds(), 'Channel', $errors);

        $keywords = $existing?->keywords ?? [];
        if (Input::has($input, 'keywords')) {
            $keywords = $this->normalizeKeywords($input['keywords']);
            if (count($keywords) > 20) {
                $errors['keywords'] = 'Use at most 20 keywords.';
            }
            foreach ($keywords as $keyword) {
                if (mb_strlen($keyword) < 1 || mb_strlen($keyword) > 50) {
                    $errors['keywords'] = 'Each keyword must be between 1 and 50 characters.';
                    break;
                }
            }
        }

        $groupId = $existing?->groupId ?? '';
        if (Input::has($input, 'groupId') || $isCreate) {
            $groupId = Input::str($input, 'groupId', '') ?? '';
        }
        $group = $groupId !== '' ? $this->groups->find($ctx->tenant->id, $groupId) : null;
        if ($group === null) {
            $errors['groupId'] = 'Select an existing support group.';
        } elseif (($isCreate || $groupId !== $existing?->groupId) && !$group->active) {
            $errors['groupId'] = 'Select an active support group.';
        }

        $strategy = $existing?->strategy ?? 'group_default';
        if (Input::has($input, 'strategy')) {
            $candidate = Input::str($input, 'strategy', '') ?? '';
            if ($this->config->routingStrategy($candidate) === null) {
                $errors['strategy'] = 'Select a valid assignment strategy.';
            } else {
                $strategy = $candidate;
            }
        }

        if ($errors !== []) {
            throw HttpException::validation($errors);
        }

        $rule = new RoutingRuleDTO(
            id: $existing?->id ?? Ids::new('rule'),
            tenantId: $ctx->tenant->id,
            name: $name,
            description: $description,
            order: $order,
            active: $active,
            match: $match,
            category: $category,
            priority: $priority,
            channel: $channel,
            keywords: array_values($keywords),
            groupId: $groupId,
            strategy: $strategy,
            createdById: $existing?->createdById ?? $ctx->user->id,
            createdAt: $existing?->createdAt ?? $now,
            updatedAt: $now,
        );
        $this->rules->save($rule);
        return $rule;
    }

    /**
     * @param string[] $allowed
     * @param array<string, string> $errors
     */
    private function optionalEnum(array $input, string $key, ?string $current, array $allowed, string $label, array &$errors): ?string
    {
        if (!Input::has($input, $key)) {
            return $current;
        }
        $value = Input::str($input, $key, '') ?? '';
        if ($value === '' || $value === 'any') {
            return null;
        }
        if (!in_array($value, $allowed, true)) {
            $errors[$key] = sprintf('%s is not valid.', $label);
            return $current;
        }
        return $value;
    }

    /** @return string[] */
    private function normalizeKeywords(mixed $value): array
    {
        $raw = [];
        if (is_string($value)) {
            $raw = explode(',', $value);
        } elseif (is_array($value)) {
            $raw = $value;
        }
        $out = [];
        foreach ($raw as $keyword) {
            if (!is_string($keyword) && !is_int($keyword) && !is_float($keyword)) {
                continue;
            }
            $keyword = trim((string) $keyword);
            if ($keyword === '') {
                continue;
            }
            $lower = mb_strtolower($keyword);
            if (!array_key_exists($lower, $out)) {
                $out[$lower] = $keyword;
            }
        }
        return array_values($out);
    }
}
