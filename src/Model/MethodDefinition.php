<?php

declare(strict_types=1);

namespace TinyTickets\Model;

use InvalidArgumentException;

/** One AppModel endpoint/operation bound to an object; runtime enforcement lands in #137. */
final class MethodDefinition
{
    public const HTTP_METHODS = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'];
    public const PLACEMENTS = ['row', 'detail', 'global', 'bulk'];

    /** @param string[] $scopeKinds @param string[] $ownershipFields @param PolicyCondition[] $conditions @param PolicyObligation[] $obligations @param DependencyDefinition[] $dependencies @param array<string,mixed> $input @param array<string,mixed> $output @param array<string,mixed> $approval @param array<string,mixed> $action @param array<string,mixed> $metadata */
    public function __construct(
        public readonly string $operation,
        public readonly string $httpMethod,
        public readonly string $path,
        public readonly mixed $handler,
        public readonly string $capability,
        public readonly array $scopeKinds = ['tenant'],
        public readonly array $ownershipFields = [],
        public readonly ?QueryContractDefinition $query = null,
        public readonly array $input = [],
        public readonly array $output = [],
        public readonly array $conditions = [],
        public readonly array $obligations = [],
        public readonly array $dependencies = [],
        public readonly ?array $policy = null,
        public readonly ?string $audit = null,
        public readonly ?string $domainEvent = null,
        public readonly array $approval = [],
        public readonly ?array $action = null,
        public readonly array $metadata = [],
    ) {
        if (preg_match('/^[a-z][a-z0-9_]*$/', $operation) !== 1) {
            throw new InvalidArgumentException('Invalid AppModel method operation: ' . $operation);
        }
        if (!in_array($httpMethod, self::HTTP_METHODS, true)) {
            throw new InvalidArgumentException('Invalid AppModel method HTTP verb for ' . $operation . ': ' . $httpMethod);
        }
        if (trim($path) === '' || !str_starts_with($path, '/') || preg_match('/\s/', $path) === 1) {
            throw new InvalidArgumentException('Invalid AppModel method path for ' . $operation . ': ' . $path);
        }
        if ((!is_string($handler) || trim($handler) === '') && !is_callable($handler)) {
            throw new InvalidArgumentException('AppModel method ' . $operation . ' requires a handler binding.');
        }
        if (trim($capability) === '') {
            throw new InvalidArgumentException('AppModel method ' . $operation . ' requires a capability.');
        }
        foreach ($conditions as $condition) {
            if (!$condition instanceof PolicyCondition) {
                throw new InvalidArgumentException('Method ' . $operation . ' contains an invalid condition.');
            }
        }
        foreach ($obligations as $obligation) {
            if (!$obligation instanceof PolicyObligation) {
                throw new InvalidArgumentException('Method ' . $operation . ' contains an invalid obligation.');
            }
        }
        foreach ($dependencies as $dependency) {
            if (!$dependency instanceof DependencyDefinition) {
                throw new InvalidArgumentException('Method ' . $operation . ' contains an invalid dependency.');
            }
        }
        if ($action !== null && isset($action['placement']) && !in_array($action['placement'], self::PLACEMENTS, true)) {
            throw new InvalidArgumentException('Invalid method action placement for ' . $operation);
        }
    }

    public static function fromArray(array $data): self
    {
        $list = static function (mixed $value): array {
            $out = [];
            foreach (is_array($value) ? $value : [] as $item) {
                if (is_string($item) && trim($item) !== '') {
                    $out[] = trim($item);
                }
            }
            return array_values(array_unique($out));
        };
        $conditions = [];
        foreach (is_array($data['conditions'] ?? null) ? $data['conditions'] : [] as $condition) {
            $conditions[] = $condition instanceof PolicyCondition ? $condition : PolicyCondition::fromArray($condition);
        }
        $obligations = [];
        foreach (is_array($data['obligations'] ?? null) ? $data['obligations'] : [] as $obligation) {
            $obligations[] = $obligation instanceof PolicyObligation ? $obligation : PolicyObligation::fromArray($obligation);
        }
        $dependencies = [];
        foreach (is_array($data['dependencies'] ?? null) ? $data['dependencies'] : [] as $dependency) {
            $dependencies[] = $dependency instanceof DependencyDefinition ? $dependency : DependencyDefinition::fromArray($dependency);
        }
        $query = null;
        if (isset($data['query']) && is_array($data['query'])) {
            $query = QueryContractDefinition::fromArray($data['query']);
        } elseif (isset($data['query']) && $data['query'] instanceof QueryContractDefinition) {
            $query = $data['query'];
        }
        $policy = null;
        if (isset($data['policy']) && is_array($data['policy'])) {
            $objectType = trim((string) ($data['policy']['objectType'] ?? $data['policy']['object'] ?? ''));
            $policyOperation = trim((string) ($data['policy']['operation'] ?? $data['policy']['op'] ?? ''));
            $policy = [
                'objectType' => $objectType,
                'operation' => $policyOperation,
                'version' => isset($data['policy']['version']) && is_scalar($data['policy']['version']) ? (string) $data['policy']['version'] : null,
            ];
        }
        return new self(
            operation: trim((string) ($data['operation'] ?? '')),
            httpMethod: strtoupper(trim((string) ($data['httpMethod'] ?? $data['method'] ?? 'GET'))),
            path: trim((string) ($data['path'] ?? '')),
            handler: $data['handler'] ?? null,
            capability: trim((string) ($data['capability'] ?? '')),
            scopeKinds: $list($data['scopeKinds'] ?? ['tenant']),
            ownershipFields: $list($data['ownershipFields'] ?? []),
            query: $query,
            input: is_array($data['input'] ?? null) ? $data['input'] : [],
            output: is_array($data['output'] ?? null) ? $data['output'] : [],
            conditions: $conditions,
            obligations: $obligations,
            dependencies: $dependencies,
            policy: $policy,
            audit: isset($data['audit']) && is_string($data['audit']) && trim($data['audit']) !== '' ? trim($data['audit']) : null,
            domainEvent: isset($data['domainEvent']) && is_string($data['domainEvent']) && trim($data['domainEvent']) !== '' ? trim($data['domainEvent']) : null,
            approval: is_array($data['approval'] ?? null) ? $data['approval'] : [],
            action: is_array($data['action'] ?? null) ? $data['action'] : null,
            metadata: is_array($data['metadata'] ?? null) ? $data['metadata'] : [],
        );
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'operation' => $this->operation,
            'httpMethod' => $this->httpMethod,
            'path' => $this->path,
            'handler' => is_string($this->handler) ? $this->handler : 'callable',
            'capability' => $this->capability,
            'scopeKinds' => $this->scopeKinds,
            'ownershipFields' => $this->ownershipFields,
            'query' => $this->query?->toArray(),
            'input' => $this->input,
            'output' => $this->output,
            'conditions' => array_map(static fn (PolicyCondition $c): array => $c->toArray(), $this->conditions),
            'obligations' => array_map(static fn (PolicyObligation $o): array => $o->toArray(), $this->obligations),
            'dependencies' => array_map(static fn (DependencyDefinition $d): array => $d->toArray(), $this->dependencies),
            'policy' => $this->policy,
            'audit' => $this->audit,
            'domainEvent' => $this->domainEvent,
            'approval' => $this->approval,
            'action' => $this->action,
            'metadata' => $this->metadata,
        ];
    }
}
