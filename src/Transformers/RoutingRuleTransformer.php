<?php

declare(strict_types=1);

namespace TinyTickets\Transformers;

use TinyTickets\Dto\GroupDTO;
use TinyTickets\Dto\RoutingRuleDTO;
use TinyTickets\Support\ItsmConfig;

final class RoutingRuleTransformer
{
    public function __construct(private readonly ItsmConfig $config)
    {
    }

    /**
     * @param array<string, GroupDTO> $groupsById
     * @return array<string, mixed>
     */
    public function toApi(RoutingRuleDTO $rule, array $groupsById = []): array
    {
        $group = $groupsById[$rule->groupId] ?? null;
        return [
            'id' => $rule->id,
            'tenantId' => $rule->tenantId,
            'name' => $rule->name,
            'description' => $rule->description,
            'order' => $rule->order,
            'active' => $rule->active,
            'match' => $rule->match,
            'category' => $rule->category,
            'priority' => $rule->priority,
            'channel' => $rule->channel,
            'keywords' => array_values($rule->keywords),
            'groupId' => $rule->groupId,
            'groupName' => $group?->name,
            'groupActive' => $group?->active ?? false,
            'strategy' => $rule->strategy,
            'createdById' => $rule->createdById,
            'createdAt' => $rule->createdAt,
            'updatedAt' => $rule->updatedAt,
        ];
    }
}
