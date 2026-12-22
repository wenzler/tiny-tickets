<?php

declare(strict_types=1);

namespace TinyTickets\Privacy;

use TinyTickets\Contracts\UserRepositoryInterface;

/** Shared matching, redaction and rectification helpers for privacy providers. */
final class PrivacyPayload
{
    /** @return string[] */
    public static function subjectUserIds(UserRepositoryInterface $users, string $tenantId, string $email): array
    {
        $email = strtolower(trim($email));
        $ids = [];
        foreach ($users->forTenant($tenantId) as $user) {
            if ($email !== '' && strtolower($user->email) === $email) {
                $ids[] = $user->id;
            }
        }
        return array_values(array_unique(array_filter($ids)));
    }

    public static function contains(mixed $payload, string $name, string $email): bool
    {
        $name = trim($name);
        $email = strtolower(trim($email));
        if (is_string($payload)) {
            if ($email !== '' && stripos($payload, $email) !== false) {
                return true;
            }
            return mb_strlen($name) >= 2 && stripos($payload, $name) !== false;
        }
        if (is_array($payload)) {
            foreach ($payload as $value) {
                if (self::contains($value, $name, $email)) {
                    return true;
                }
            }
        }
        return false;
    }

    public static function redactString(string $text, string $name, string $email, string $replacementName = 'Deleted person', ?string $replacementEmail = null): string
    {
        if ($text === '') {
            return $text;
        }
        $search = [];
        $replace = [];
        $name = trim($name);
        $email = strtolower(trim($email));
        if ($name !== '' && mb_strlen($name) >= 2) {
            $search[] = $name;
            $replace[] = $replacementName;
        }
        if ($email !== '') {
            $search[] = $email;
            $replace[] = $replacementEmail ?? 'deleted@redacted.invalid';
        }
        return $search === [] ? $text : str_ireplace($search, $replace, $text);
    }

    public static function redact(mixed &$payload, string $name, string $email, string $replacementName = 'Deleted person', ?string $replacementEmail = null): int
    {
        if (is_string($payload)) {
            $before = $payload;
            $payload = self::redactString($payload, $name, $email, $replacementName, $replacementEmail);
            return $before === $payload ? 0 : 1;
        }
        if (is_array($payload)) {
            $hits = 0;
            foreach ($payload as &$value) {
                $hits += self::redact($value, $name, $email, $replacementName, $replacementEmail);
            }
            unset($value);
            return $hits;
        }
        return 0;
    }

    /**
     * Replace exact subject user ids in nested record payloads with a blank
     * string (for example comment authors, assignees and project members).
     *
     * @param string[] $ids
     */
    public static function blankIds(mixed &$payload, array $ids, string $replacement = ''): int
    {
        if ($ids === []) {
            return 0;
        }
        $lookup = array_fill_keys($ids, true);
        if (is_string($payload)) {
            if (isset($lookup[$payload])) {
                $payload = $replacement;
                return 1;
            }
            return 0;
        }
        if (is_array($payload)) {
            $hits = 0;
            foreach ($payload as &$value) {
                $hits += self::blankIds($value, $ids, $replacement);
            }
            unset($value);
            return $hits;
        }
        return 0;
    }

    /** @param array<string,string> $changes */
    public static function rectify(mixed &$payload, string $oldName, string $oldEmail, array $changes): int
    {
        $newName = $changes['name'] ?? $oldName;
        $newEmail = strtolower($changes['email'] ?? $oldEmail);
        $oldName = trim($oldName);
        $oldEmail = strtolower(trim($oldEmail));
        if (is_string($payload)) {
            $search = [];
            $replace = [];
            if ($oldName !== '' && mb_strlen($oldName) >= 2 && $oldName !== $newName) {
                $search[] = $oldName;
                $replace[] = $newName;
            }
            if ($oldEmail !== '' && $oldEmail !== $newEmail) {
                $search[] = $oldEmail;
                $replace[] = $newEmail;
            }
            if ($search === []) {
                return 0;
            }
            $count = 0;
            $payload = str_ireplace($search, $replace, $payload, $count);
            return (int) $count;
        }
        if (is_array($payload)) {
            $hits = 0;
            foreach ($payload as &$value) {
                $hits += self::rectify($value, $oldName, $oldEmail, $changes);
            }
            unset($value);
            return $hits;
        }
        return 0;
    }

    /** @param array<string,int> ...$counts @return array<string,int> */
    public static function mergeCounts(array ...$counts): array
    {
        $out = [];
        foreach ($counts as $group) {
            foreach ($group as $key => $value) {
                $out[(string) $key] = ($out[(string) $key] ?? 0) + (int) $value;
            }
        }
        return $out;
    }

    public static function deletedEmail(string $id, string $prefix = 'deleted'): string
    {
        $suffix = preg_replace('/[^A-Za-z0-9]/', '', substr($id, -8)) ?: substr(hash('sha256', $id), 0, 8);
        return $prefix . '-' . strtolower($suffix) . '@redacted.invalid';
    }
}
