<?php

declare(strict_types=1);

namespace TinyTickets\Support;

/**
 * Converts common server validation messages into stable browser message
 * codes and structured params. The original prose stays in `details.fields`
 * as a fallback for rules that are not described yet; new validation rules
 * should ideally emit structured codes directly in the future.
 */
final class ValidationFieldErrors
{
    /**
     * @param array<string, mixed> $fields
     * @return array<string, array{code:string,params:array<string,mixed>}>
     */
    public static function describeFields(array $fields): array
    {
        $described = [];
        foreach ($fields as $field => $message) {
            if (!is_string($message) || $message === '') {
                continue;
            }
            $entry = self::describe($message);
            if ($entry !== null) {
                $described[(string) $field] = $entry;
            }
        }
        return $described;
    }

    /** @return array{code:string,params:array<string,mixed>}|null */
    public static function describe(string $message): ?array
    {
        $message = trim($message);
        if ($message === '') {
            return null;
        }

        if ($message === 'This field is required.') {
            return ['code' => 'validation.required', 'params' => []];
        }
        if (preg_match('/^Field (.+?) needs a label\.$/', $message, $m)) {
            return ['code' => 'validation.fieldLabelRequired', 'params' => ['field' => $m[1]]];
        }
        if (preg_match('/^Field (.+?) needs at least one option\.$/', $message, $m)) {
            return ['code' => 'validation.fieldNeedsOption', 'params' => ['field' => $m[1]]];
        }
        if (preg_match('/^Field (.+?) has an unsupported type\.$/', $message, $m)) {
            return ['code' => 'validation.fieldUnsupportedType', 'params' => ['field' => $m[1]]];
        }
        if (preg_match('/^Field (.+?) has duplicate option value: (.+?)\.$/', $message, $m)) {
            return ['code' => 'validation.duplicateOptionValue', 'params' => ['field' => $m[1], 'value' => $m[2]]];
        }
        if (preg_match('/^Duplicate form field name: (.+?)\.$/', $message, $m)) {
            return ['code' => 'validation.duplicateFieldName', 'params' => ['field' => $m[1]]];
        }
        if (preg_match('/^Field (.+?) has an invalid (.+?) translation\.$/', $message, $m)) {
            return ['code' => 'validation.invalidTranslation', 'params' => ['field' => $m[1], 'key' => $m[2]]];
        }
        if (preg_match('/^Field (.+?) (?:is invalid|is not valid)\.$/', $message, $m)) {
            return ['code' => 'validation.fieldInvalid', 'params' => ['field' => $m[1]]];
        }
        if ($message === 'Enter a valid email address.') {
            return ['code' => 'validation.email', 'params' => []];
        }
        if (preg_match('/^One or more .+ do not exist in this tenant\.$/', $message)) {
            return ['code' => 'validation.missingTenantReference', 'params' => []];
        }
        if (preg_match('/^The selected .+ does not belong to the selected .+\.$/', $message)) {
            return ['code' => 'validation.selectionMismatch', 'params' => []];
        }
        if (preg_match('/^Select at least one .+\.$/', $message)) {
            return ['code' => 'validation.selectAtLeastOne', 'params' => []];
        }
        if (preg_match('/^Select (?:a|an) .+ from this tenant\.$/', $message)) {
            return ['code' => 'validation.selectTenant', 'params' => []];
        }
        if (preg_match('/^Select (?:a|an) active .+\.$/', $message)) {
            return ['code' => 'validation.selectActive', 'params' => []];
        }
        if (preg_match('/^Select (?:an? )?existing .+\.$/', $message)) {
            return ['code' => 'validation.selectExisting', 'params' => []];
        }
        if (preg_match('/^Select a valid .+\.$/', $message)) {
            return ['code' => 'validation.selectValid', 'params' => []];
        }
        if (preg_match('/^Choose .+\.$/', $message)) {
            return ['code' => 'validation.chooseValid', 'params' => []];
        }
        if (preg_match('/^(?:Add|Provide|Assign) at least one .+\.$/', $message)) {
            return ['code' => 'validation.addAtLeastOne', 'params' => []];
        }
        if (preg_match('/^.+ (?:is already (?:used|registered|in use)|already (?:exists(?: .+)?|uses this .+))\.$/', $message)) {
            return ['code' => 'validation.alreadyInUse', 'params' => []];
        }
        if (preg_match('/^.+ cannot be (?:before|after) .+\.$/', $message)) {
            return ['code' => 'validation.dateOrder', 'params' => []];
        }
        if (preg_match('/^.+ (?:is too large|cannot be longer than|exceeds the (?:size|character) limit).*$/', $message)) {
            return ['code' => 'validation.tooLarge', 'params' => []];
        }
        if (preg_match('/^.+ is not allowed.*$/', $message)) {
            return ['code' => 'validation.notAllowed', 'params' => []];
        }
        if (preg_match('/^.+ can no longer .+\.$/', $message)) {
            return ['code' => 'validation.actionNotAllowed', 'params' => []];
        }
        if (preg_match('/^Must be between (\d+) and (\d+) characters\.$/', $message, $m)) {
            return ['code' => 'validation.between', 'params' => ['min' => (int) $m[1], 'max' => (int) $m[2]]];
        }
        if (preg_match('/^Must be at least (\d+) characters(?: long)?\.$/', $message, $m)) {
            return ['code' => 'validation.minLength', 'params' => ['min' => (int) $m[1]]];
        }
        if (preg_match('/^Must be (\d+) characters or fewer\.$/', $message, $m)) {
            return ['code' => 'validation.maxLength', 'params' => ['max' => (int) $m[1]]];
        }
        if (preg_match('/^(.+?) must be between (\d+) and (\d+) characters\.$/', $message, $m)) {
            return ['code' => 'validation.betweenField', 'params' => ['field' => $m[1], 'min' => (int) $m[2], 'max' => (int) $m[3]]];
        }
        if (preg_match('/^(.+?) must be at least (\d+) characters(?: long)?\.$/', $message, $m)) {
            return ['code' => 'validation.minLengthField', 'params' => ['field' => $m[1], 'min' => (int) $m[2]]];
        }
        if (preg_match('/^(.+?) must be (\d+) characters or fewer\.$/', $message, $m)) {
            return ['code' => 'validation.maxLengthField', 'params' => ['field' => $m[1], 'max' => (int) $m[2]]];
        }
        if (preg_match('/^(.+?) is required\.$/', $message, $m)) {
            return ['code' => 'validation.requiredField', 'params' => ['field' => $m[1]]];
        }
        if (preg_match('/^Enter a valid .+\.$/', $message)) {
            return ['code' => 'validation.invalidValue', 'params' => []];
        }
        if (preg_match('/^Enter .+\.$/', $message)) {
            return ['code' => 'validation.required', 'params' => []];
        }
        if (preg_match('/^(.+?) must be (?:a )?(?:non-negative |positive |whole )*number(?: between .+)?\.$/', $message, $m)) {
            return ['code' => 'validation.number', 'params' => ['field' => $m[1]]];
        }
        if (preg_match('/^(.+?) must be .+\.$/', $message, $m)) {
            return ['code' => 'validation.invalidField', 'params' => ['field' => $m[1]]];
        }
        if (preg_match('/^Select .+\.$/', $message)) {
            return ['code' => 'validation.selectValid', 'params' => []];
        }
        return null;
    }
}
