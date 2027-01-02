<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use DateTimeImmutable;
use RuntimeException;
use Throwable;
use TinyTickets\Model\AppModelDefinition;
use TinyTickets\Model\AttributeDefinition;
use TinyTickets\Support\ItsmConfig;

/**
 * Global typed attribute catalogue for EvaluationContext providers and
 * declarative policy conditions. Core attributes are loaded from
 * config/itsm/attributes.json; AppModels may atomically register app-namespaced
 * attributes. Values are validated against declared types/enums before hooks
 * or conditions see them.
 */
final class AttributeRegistry
{
    public const SCHEMA = 'tiny-tickets-attribute-catalog-v1';
    public const SCHEMA_VERSION = 1;

    /** @var array<string,AttributeDefinition> */
    private array $definitions = [];
    private ?string $snapshotVersionCache = null;

    public function __construct(?ItsmConfig $config = null)
    {
        $data = [];
        if ($config !== null) {
            $data = is_array($config->get('attributes', [])) ? $config->get('attributes', []) : [];
        } else {
            $path = dirname(__DIR__, 2) . '/config/itsm/attributes.json';
            if (is_file($path)) {
                $decoded = json_decode((string) file_get_contents($path), true);
                $data = is_array($decoded['attributes'] ?? null) ? $decoded['attributes'] : [];
            }
        }
        foreach (is_array($data) ? $data : [] as $raw) {
            if (!is_array($raw)) {
                throw new RuntimeException('Core attribute descriptor must be an object.');
            }
            $attribute = AttributeDefinition::fromArray($raw);
            if (!str_starts_with($attribute->id, 'core.attr.')) {
                throw new RuntimeException('Core attribute id must use core.attr. namespace: ' . $attribute->id);
            }
            $this->registerAttribute($attribute, 'core');
        }
        if ($this->definitions === []) {
            throw new RuntimeException('Attribute registry requires core attributes.');
        }
    }

    public function registerAttribute(AttributeDefinition $attribute, string $source = 'descriptor'): void
    {
        $this->validateSingle($attribute, $source);
        $this->definitions[$attribute->id] = $attribute;
        $this->snapshotVersionCache = null;
    }

    public function validateModelAttributes(AppModelDefinition $model, string $source = 'descriptor'): void
    {
        foreach ($model->attributes as $attribute) {
            if (isset($this->definitions[$attribute->id])) {
                throw new RuntimeException(sprintf('Duplicate attribute id "%s" in %s (%s).', $attribute->id, $source, $model->appId));
            }
            $this->validateSingle($attribute, $source . ' (' . $model->appId . ')', $model->appId);
        }
    }

    public function registerModelAttributes(AppModelDefinition $model, string $source = 'descriptor'): void
    {
        $this->validateModelAttributes($model, $source);
        foreach ($model->attributes as $attribute) {
            $this->definitions[$attribute->id] = $attribute;
        }
        $this->snapshotVersionCache = null;
    }

    /** @return array<string,AttributeDefinition> */
    public function definitions(): array
    {
        return $this->definitions;
    }

    public function has(string $attributeId): bool
    {
        return isset($this->definitions[trim($attributeId)]);
    }

    public function get(string $attributeId): ?AttributeDefinition
    {
        return $this->definitions[trim($attributeId)] ?? null;
    }

    public function validateValue(string $attributeId, mixed $value): bool
    {
        $definition = $this->get($attributeId);
        if ($definition === null) {
            return false;
        }
        return match ($definition->type) {
            'string', 'reference' => is_string($value) && ($definition->type !== 'reference' || trim($value) !== ''),
            'integer' => is_int($value),
            'number' => is_int($value) || is_float($value),
            'boolean' => is_bool($value),
            'datetime' => $this->isDateTime($value),
            'enum' => is_string($value) && in_array($value, $definition->enum, true),
            'string_list' => is_array($value) && array_is_list($value) && array_reduce(
                $value,
                static fn (bool $ok, mixed $item): bool => $ok && is_string($item),
                true
            ),
            default => false,
        };
    }

    public function assertValue(string $attributeId, mixed $value): void
    {
        if (!$this->has($attributeId)) {
            throw new RuntimeException('Unknown EvaluationContext attribute: ' . $attributeId);
        }
        if (!$this->validateValue($attributeId, $value)) {
            throw new RuntimeException('Invalid value for EvaluationContext attribute: ' . $attributeId);
        }
    }

    public function snapshotVersion(): string
    {
        if ($this->snapshotVersionCache !== null) {
            return $this->snapshotVersionCache;
        }
        return $this->snapshotVersionCache = hash('sha256', (string) json_encode($this->catalogMetadata(), JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR));
    }

    /** @return array<string,mixed> */
    public function catalogMetadata(): array
    {
        return [
            'schema' => self::SCHEMA,
            'schemaVersion' => self::SCHEMA_VERSION,
            'attributes' => array_map(static fn (AttributeDefinition $a): array => $a->toArray(), array_values($this->definitions)),
        ];
    }

    private function validateSingle(AttributeDefinition $attribute, string $source, ?string $appId = null): void
    {
        if (trim($attribute->id) === '') {
            throw new RuntimeException('Attribute id is required in ' . $source);
        }
        if ($appId === 'core' && !str_starts_with($attribute->id, 'core.attr.')) {
            throw new RuntimeException(sprintf('Core attribute id "%s" in %s must use core.attr. namespace.', $attribute->id, $source));
        }
        if ($appId !== null && $appId !== 'core' && !str_starts_with($attribute->id, 'app:' . $appId . ':')) {
            throw new RuntimeException(sprintf('Attribute id "%s" in %s must be namespaced under app:%s:.', $attribute->id, $source, $appId));
        }
        if ($attribute->type === 'enum' && $attribute->enum === []) {
            throw new RuntimeException(sprintf('Enum attribute "%s" requires values in %s.', $attribute->id, $source));
        }
        if ($attribute->relation !== null && trim($attribute->relation) === '') {
            throw new RuntimeException(sprintf('Attribute "%s" has an empty relation reference in %s.', $attribute->id, $source));
        }
    }

    private function isDateTime(mixed $value): bool
    {
        if (!is_string($value) || trim($value) === '') {
            return false;
        }
        try {
            new DateTimeImmutable($value);
            return true;
        } catch (Throwable) {
            return false;
        }
    }
}
