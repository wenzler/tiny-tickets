<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use DateTimeImmutable;
use Throwable;
use TinyTickets\Model\DependencyDefinition;
use TinyTickets\Model\EvaluationContext;
use TinyTickets\Model\PolicyCondition;

/**
 * Bounded declarative condition evaluator over typed EvaluationContext
 * attributes and relations. Supports context reference operands ($actor.id,
 * $teams.team_ids, $object.owner_team_id, $workflow.requester_id,
 * $environment.now, ...) without a general policy language.
 */
final class PolicyConditionEvaluator
{
    public function __construct(private readonly AttributeRegistry $attributes)
    {
    }

    /** @param PolicyCondition[] $conditions */
    public function evaluateAll(array $conditions, EvaluationContext $context): bool
    {
        foreach ($conditions as $condition) {
            if (!$condition instanceof PolicyCondition || !$this->evaluate($condition, $context)) {
                return false;
            }
        }
        return true;
    }

    public function evaluate(PolicyCondition $condition, EvaluationContext $context): bool
    {
        if ($condition->type === 'all') {
            foreach ($condition->conditions as $child) {
                if (!$this->evaluate($child, $context)) {
                    return false;
                }
            }
            return true;
        }
        if ($condition->type === 'any') {
            foreach ($condition->conditions as $child) {
                if ($this->evaluate($child, $context)) {
                    return true;
                }
            }
            return false;
        }
        if ($condition->type === 'not') {
            foreach ($condition->conditions as $child) {
                if (!$this->evaluate($child, $context)) {
                    return true;
                }
            }
            return false;
        }
        $operator = strtolower(trim((string) ($condition->operator ?? '')));
        if ($operator === '') {
            $operator = $condition->type === 'relation' ? 'related' : 'eq';
        }
        if ($condition->type === 'attribute') {
            return $this->evaluateAttribute((string) $condition->attribute, $operator, $condition->value, $context);
        }
        if ($condition->type === 'relation') {
            return $this->evaluateRelation((string) $condition->relation, $operator, $condition->value, $context);
        }
        return false;
    }

    /** @return DependencyDefinition[] */
    public function dependencies(PolicyCondition $condition): array
    {
        $out = [];
        $this->collectDependencies($condition, $out);
        $unique = [];
        foreach ($out as $dep) {
            $unique[$dep->type . ':' . $dep->key] = $dep;
        }
        return array_values($unique);
    }

    private function evaluateAttribute(string $attributeId, string $operator, mixed $expectedRaw, EvaluationContext $context): bool
    {
        if (!$this->attributes->has($attributeId)) {
            return false;
        }
        $exists = $context->hasAttribute($attributeId);
        $actual = $exists ? $context->attribute($attributeId) : null;
        return $this->evaluateOperator($actual, $exists, $operator, $expectedRaw, $context);
    }

    private function evaluateRelation(string $relationId, string $operator, mixed $expectedRaw, EvaluationContext $context): bool
    {
        $actual = $context->relation($relationId);
        $exists = $actual !== [];
        if ($operator === 'related') {
            if (!$exists) {
                return false;
            }
            $expected = $this->resolveOperand($expectedRaw, $context);
            if ($expected === null || $expected === '' || $expected === []) {
                return true;
            }
            $targets = is_array($expected) ? $this->normalizeList($expected) : [trim((string) $expected)];
            if ($targets === []) {
                return true;
            }
            return array_intersect($actual, $targets) !== [];
        }
        return $this->evaluateOperator($actual, $exists, $operator, $expectedRaw, $context);
    }

    private function evaluateOperator(mixed $actual, bool $exists, string $operator, mixed $expectedRaw, EvaluationContext $context): bool
    {
        $expected = $this->resolveOperand($expectedRaw, $context);
        if ($operator === 'exists') {
            $wanted = $expected === null ? true : (bool) $expected;
            return $exists === $wanted;
        }
        if (!$exists) {
            return $operator === 'neq' && false;
        }
        return match ($operator) {
            'eq' => $this->equalValues($actual, $expected),
            'neq' => !$this->equalValues($actual, $expected),
            'in' => is_array($expected) && $this->valueIn($actual, $expected),
            'not_in' => is_array($expected) && !$this->valueIn($actual, $expected),
            'includes_all' => is_array($actual) && is_array($expected) && $this->includesAll($actual, $expected),
            'includes_any' => is_array($actual) && is_array($expected) && $this->includesAny($actual, $expected),
            'gt' => ($cmp = $this->compareOrder($actual, $expected)) !== null && $cmp > 0,
            'gte' => ($cmp = $this->compareOrder($actual, $expected)) !== null && $cmp >= 0,
            'lt' => ($cmp = $this->compareOrder($actual, $expected)) !== null && $cmp < 0,
            'lte' => ($cmp = $this->compareOrder($actual, $expected)) !== null && $cmp <= 0,
            'matches' => is_string($expected) && $expected !== '' && @preg_match($expected, is_scalar($actual) ? (string) $actual : '') === 1,
            'related' => is_array($actual) && is_array($expected)
                ? array_intersect($this->normalizeList($actual), $this->normalizeList($expected)) !== []
                : false,
            default => false,
        };
    }

    private function resolveOperand(mixed $value, EvaluationContext $context): mixed
    {
        if (is_string($value) && str_starts_with($value, '$')) {
            return $context->reference($value, null);
        }
        if (is_array($value)) {
            $out = [];
            foreach ($value as $key => $item) {
                $out[$key] = $this->resolveOperand($item, $context);
            }
            return $out;
        }
        return $value;
    }

    /** @param array<mixed> $haystack */
    private function valueIn(mixed $actual, array $haystack): bool
    {
        foreach ($haystack as $candidate) {
            if ($this->equalValues($actual, $candidate)) {
                return true;
            }
        }
        return false;
    }

    /** @param array<mixed> $actual @param array<mixed> $expected */
    private function includesAll(array $actual, array $expected): bool
    {
        $list = $this->normalizeList($actual);
        foreach ($expected as $candidate) {
            if (is_scalar($candidate) && !in_array((string) $candidate, $list, true)) {
                return false;
            }
        }
        return true;
    }

    /** @param array<mixed> $actual @param array<mixed> $expected */
    private function includesAny(array $actual, array $expected): bool
    {
        $list = $this->normalizeList($actual);
        foreach ($expected as $candidate) {
            if (is_scalar($candidate) && in_array((string) $candidate, $list, true)) {
                return true;
            }
        }
        return false;
    }

    private function equalValues(mixed $left, mixed $right): bool
    {
        if (is_array($left) || is_array($right)) {
            if (!is_array($left) || !is_array($right)) {
                return false;
            }
            return $this->normalizeList($left) === $this->normalizeList($right);
        }
        if (is_bool($left) || is_bool($right)) {
            return (bool) $left === (bool) $right && is_bool($left) === is_bool($right);
        }
        if (is_numeric($left) && is_numeric($right)) {
            return (float) $left === (float) $right;
        }
        if ($left === null || $right === null) {
            return $left === $right;
        }
        return is_scalar($left) && is_scalar($right) && trim((string) $left) === trim((string) $right);
    }

    private function compareOrder(mixed $left, mixed $right): ?int
    {
        if ($left === null || $right === null) {
            return null;
        }
        if (is_numeric($left) && is_numeric($right)) {
            return (float) $left <=> (float) $right;
        }
        if (is_string($left) && is_string($right)) {
            if ($this->looksDateTime($left) && $this->looksDateTime($right)) {
                try {
                    return (new DateTimeImmutable($left)) <=> (new DateTimeImmutable($right));
                } catch (Throwable) {
                    return null;
                }
            }
            return strcmp($left, $right);
        }
        return null;
    }

    private function looksDateTime(string $value): bool
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}/', $value) === 1;
    }

    /** @param array<mixed> $value @return string[] */
    private function normalizeList(array $value): array
    {
        $out = [];
        foreach ($value as $item) {
            if (is_scalar($item)) {
                $out[] = trim((string) $item);
            }
        }
        $out = array_values(array_unique($out));
        sort($out, SORT_STRING);
        return $out;
    }

    /** @param DependencyDefinition[] $out */
    private function collectDependencies(PolicyCondition $condition, array &$out): void
    {
        if (in_array($condition->type, ['all', 'any', 'not'], true)) {
            foreach ($condition->conditions as $child) {
                $this->collectDependencies($child, $out);
            }
            return;
        }
        if ($condition->type === 'attribute' && $condition->attribute !== null) {
            $out[] = new DependencyDefinition('attribute', $condition->attribute);
            return;
        }
        if ($condition->type === 'relation' && $condition->relation !== null) {
            $out[] = new DependencyDefinition('relation', $condition->relation);
        }
    }
}
