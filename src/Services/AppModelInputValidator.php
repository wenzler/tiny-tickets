<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use DateTimeImmutable;
use Throwable;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Forms\FormRegistry;
use TinyTickets\Model\FieldDefinition;
use TinyTickets\Model\MethodDefinition;
use TinyTickets\Model\ObjectDefinition;

/**
 * Shared server-side input normalizer/validator for generic AppModel method
 * handlers. Enforces declared fields, form required rules, typed field values
 * and field write facets; UI/API/CLI callers all go through this path.
 */
final class AppModelInputValidator
{
    public function __construct(
        private readonly FormRegistry $forms,
        private readonly FieldAccessService $fieldAccess,
    ) {
    }

    /**
     * @param array<string,mixed> $input
     * @return array<string,mixed> normalized values
     */
    public function validate(ObjectDefinition $object, MethodDefinition $method, AuthContextDTO $ctx, array $input, bool $isCreate): array
    {
        $declaredInputFields = array_values(array_filter(array_map('strval', is_array($method->input['fields'] ?? null) ? $method->input['fields'] : []), static fn (string $f): bool => $f !== ''));
        $systemFields = ['id', 'tenantId', 'version', 'createdAt', 'updatedAt'];
        $allowedFields = [];
        if ($declaredInputFields !== []) {
            foreach ($declaredInputFields as $field) {
                if (isset($object->fields[$field])) {
                    $allowedFields[] = $field;
                }
            }
        } else {
            foreach (array_keys($object->fields) as $field) {
                if (!in_array($field, $systemFields, true)) {
                    $allowedFields[] = $field;
                }
            }
        }
        $allowedFields = array_values(array_unique($allowedFields));

        $formFields = [];
        $formName = isset($method->input['form']) && is_string($method->input['form']) ? trim($method->input['form']) : '';
        if ($formName !== '' && $this->forms->has($formName)) {
            $form = $this->forms->get($formName);
            foreach (is_array($form['fields'] ?? null) ? $form['fields'] : [] as $field) {
                if (is_array($field) && is_string($field['name'] ?? null) && trim($field['name']) !== '') {
                    $formFields[trim($field['name'])] = $field;
                }
            }
        }

        $errors = [];
        $controlFields = ['version', 'expectedVersion'];
        foreach (array_keys($input) as $key) {
            if (is_string($key) && in_array($key, $controlFields, true)) {
                continue;
            }
            if (!is_string($key) || !in_array($key, $allowedFields, true)) {
                $errors[(string) $key] = 'Field is not allowed for this method.';
            }
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }

        $this->enforceWriteFacets($ctx, $input);
        $data = [];
        foreach ($allowedFields as $fieldName) {
            $definition = $object->fields[$fieldName];
            $has = array_key_exists($fieldName, $input);
            $formField = $formFields[$fieldName] ?? null;
            $required = $isCreate && (
                (bool) ($formField['required'] ?? false)
                || (bool) ($definition->metadata['required'] ?? false)
                || (bool) ($method->input['required'][$fieldName] ?? false)
            );
            if ($required) {
                $value = $input[$fieldName] ?? null;
                if ($value === null || $value === '' || $value === []) {
                    $errors[$fieldName] = 'This field is required.';
                    continue;
                }
            }
            if (!$has) {
                continue;
            }
            $value = $input[$fieldName];
            if ($value === null || $value === '') {
                if ($definition->type === 'string_list') {
                    $data[$fieldName] = [];
                } else {
                    $data[$fieldName] = null;
                }
                continue;
            }
            $normalized = $this->normalizeValue($definition, $formField, $value, $error);
            if ($error !== null) {
                $errors[$fieldName] = $error;
                continue;
            }
            $data[$fieldName] = $normalized;
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        return $data;
    }

    /** @param array<string,mixed> $input */
    private function enforceWriteFacets(AuthContextDTO $ctx, array $input): void
    {
        if ($input === []) {
            return;
        }
        foreach ($this->fieldAccess->facets() as $facetId => $definition) {
            $facetFields = is_array($definition['fields'] ?? null) ? array_map('strval', $definition['fields']) : [];
            foreach ($input as $field => $unused) {
                if (!is_string($field) || !in_array($field, $facetFields, true)) {
                    continue;
                }
                if (!$this->fieldAccess->canWrite($ctx, (string) $facetId)) {
                    throw new HttpException(
                        403,
                        'forbidden',
                        'You do not have permission to change field ' . $field . '.',
                        ['fields' => [$field => 'Field write is not permitted in this context.']]
                    );
                }
            }
        }
    }

    /** @param array<string,mixed>|null $formField */
    private function normalizeValue(FieldDefinition $definition, ?array $formField, mixed $value, ?string &$error): mixed
    {
        $error = null;
        if ($formField !== null && is_array($formField['options'] ?? null) && in_array($definition->type, ['string', 'enum', 'reference'], true)) {
            $allowed = [];
            foreach ($formField['options'] as $option) {
                if (is_scalar($option)) {
                    $allowed[] = (string) $option;
                } elseif (is_array($option) && isset($option['value'])) {
                    $allowed[] = (string) $option['value'];
                } elseif (is_array($option) && isset($option['id'])) {
                    $allowed[] = (string) $option['id'];
                }
            }
            if ($allowed !== [] && is_scalar($value) && !in_array((string) $value, $allowed, true)) {
                $error = 'Select a valid option.';
                return null;
            }
        }
        switch ($definition->type) {
            case 'string':
            case 'reference':
                if (!is_scalar($value)) {
                    $error = 'Enter a text value.';
                    return null;
                }
                $text = trim((string) $value);
                if ($definition->type === 'reference' && $text === '') {
                    $error = 'Select a valid reference.';
                    return null;
                }
                if (isset($definition->metadata['maxLength']) && is_numeric($definition->metadata['maxLength']) && mb_strlen($text) > (int) $definition->metadata['maxLength']) {
                    $error = 'Value is too long.';
                    return null;
                }
                return $text;
            case 'integer':
                if (is_int($value)) {
                    return $value;
                }
                if (is_string($value) && preg_match('/^-?\d+$/', trim($value)) === 1) {
                    return (int) trim($value);
                }
                $error = 'Enter a whole number.';
                return null;
            case 'number':
                if (is_int($value) || is_float($value)) {
                    return $value;
                }
                if (is_string($value) && is_numeric(trim($value))) {
                    return str_contains(trim($value), '.') ? (float) trim($value) : (int) trim($value);
                }
                $error = 'Enter a number.';
                return null;
            case 'boolean':
                if (is_bool($value)) {
                    return $value;
                }
                $parsed = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                if ($parsed === null) {
                    $error = 'Value must be true or false.';
                    return null;
                }
                return $parsed;
            case 'datetime':
                if (!is_string($value) || trim($value) === '') {
                    $error = 'Enter a valid date/time.';
                    return null;
                }
                try {
                    new DateTimeImmutable(trim($value));
                } catch (Throwable) {
                    $error = 'Enter a valid date/time.';
                    return null;
                }
                return trim($value);
            case 'enum':
                if (!is_string($value) && !is_int($value)) {
                    $error = 'Select a valid option.';
                    return null;
                }
                $text = trim((string) $value);
                $allowed = isset($definition->metadata['enum']) && is_array($definition->metadata['enum'])
                    ? array_map('strval', $definition->metadata['enum'])
                    : [];
                if ($allowed !== [] && !in_array($text, $allowed, true)) {
                    $error = 'Select a valid option.';
                    return null;
                }
                return $text;
            case 'string_list':
                if (is_array($value)) {
                    $items = $value;
                } elseif (is_string($value)) {
                    $items = explode(',', $value);
                } else {
                    $error = 'Enter a list of values.';
                    return null;
                }
                $out = [];
                foreach ($items as $item) {
                    if (!is_scalar($item)) {
                        $error = 'List values must be text.';
                        return null;
                    }
                    $text = trim((string) $item);
                    if ($text !== '' && !in_array($text, $out, true)) {
                        $out[] = $text;
                    }
                }
                return $out;
            case 'json':
                if (is_array($value)) {
                    return $value;
                }
                if (is_string($value)) {
                    try {
                        $decoded = json_decode($value, true, 32, JSON_THROW_ON_ERROR);
                        if (is_array($decoded)) {
                            return $decoded;
                        }
                    } catch (Throwable) {
                        // fall through to validation error
                    }
                }
                $error = 'Enter valid JSON.';
                return null;
            default:
                $error = 'Unsupported field type.';
                return null;
        }
    }
}
