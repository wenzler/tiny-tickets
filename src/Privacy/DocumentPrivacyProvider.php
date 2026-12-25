<?php

declare(strict_types=1);

namespace TinyTickets\Privacy;

use TinyTickets\Contracts\PrivacySubjectProviderInterface;
use TinyTickets\Dto\AuthContextDTO;

/**
 * Reusable document-backed privacy provider.
 *
 * Ordinary app collections can participate in subject lookup/export/erase/
 * rectify without each app writing the same traversal and redaction loops.
 * Specialized behavior (blob deletion, cross-record matching, custom field
 * normalization) is supplied through per-collection hooks.
 */
class DocumentPrivacyProvider implements PrivacySubjectProviderInterface
{
    /**
     * @param array<int, array{
     *   count_key:string,
     *   preview_type:string,
     *   preview_label:callable(array<string,mixed>):string,
     *   preview_fields?:callable(array<string,mixed>):array<string,mixed>,
     *   export_section:string,
     *   export_key:string,
     *   export_count_key?:string,
     *   load:callable(string):array<int,array<string,mixed>>,
     *   save:callable(array<string,mixed>):void,
     *   match:callable(array<string,mixed>, PrivacySubject):bool,
     *   erase?:callable(array<string,mixed>, PrivacySubject, string, array<string,mixed>):array<string,mixed>|null,
     *   rectify?:callable(array<string,mixed>, PrivacySubject, array<string,string>, string, array<string,mixed>):array<string,mixed>|null,
     *   identity_keys?:array{name?:string,email?:string}
     * }> $collections
     */
    public function __construct(
        private readonly string $id,
        private readonly string $label,
        private readonly array $collections,
        private readonly array $capabilities = ['lookup', 'export', 'erase', 'rectify'],
    ) {
    }

    public function id(): string
    {
        return $this->id;
    }

    public function label(): string
    {
        return $this->label;
    }

    public function capabilities(): array
    {
        return $this->capabilities;
    }

    public function preview(PrivacySubject $subject): array
    {
        $counts = [];
        $items = [];
        foreach ($this->collections as $collection) {
            $matched = $this->matched($collection, $subject);
            $counts[$collection['count_key']] = count($matched);
            foreach ($matched as $row) {
                $item = [
                    'type' => $collection['preview_type'],
                    'id' => (string) ($row['id'] ?? ''),
                    'label' => (string) ($collection['preview_label'])($row),
                ];
                if (isset($collection['preview_fields'])) {
                    $item = array_merge($item, ($collection['preview_fields'])($row));
                }
                $items[] = $item;
            }
        }
        return ['counts' => $counts, 'items' => $items, 'holds' => [], 'links' => []];
    }

    public function export(PrivacySubject $subject, bool $includeInternal): array
    {
        $counts = [];
        $summary = [];
        $sections = [];
        foreach ($this->collections as $collection) {
            $matched = $this->matched($collection, $subject);
            $counts[$collection['count_key']] = count($matched);
            $summary[$collection['count_key']] = count($matched);
            $sectionName = $collection['export_section'];
            $sections[$sectionName] ??= ['counts' => []];
            $sections[$sectionName][$collection['export_key']] = array_values($matched);
            $sectionCountKey = $collection['export_count_key'] ?? $collection['count_key'];
            $sections[$sectionName]['counts'][$sectionCountKey] = count($matched);
        }
        return ['counts' => $counts, 'summary' => $summary, 'sections' => $sections];
    }

    public function erase(AuthContextDTO $ctx, PrivacySubject $subject, array $options = []): array
    {
        $now = \TinyTickets\Support\Dates::now();
        $counts = [];
        foreach ($this->collections as $collection) {
            $matched = $this->matched($collection, $subject);
            $count = 0;
            foreach ($matched as $row) {
                if (isset($collection['erase'])) {
                    $next = ($collection['erase'])($row, $subject, $now, $options);
                    if ($next === null) {
                        continue;
                    }
                } else {
                    $next = $row;
                    PrivacyPayload::redact($next, $subject->name, $subject->email);
                    PrivacyPayload::blankIds($next, $subject->userIds);
                    $next['updatedAt'] = $now;
                }
                ($collection['save'])($next);
                $count++;
            }
            $counts[$collection['count_key']] = ($counts[$collection['count_key']] ?? 0) + $count;
        }
        return ['counts' => $counts];
    }

    public function rectify(AuthContextDTO $ctx, PrivacySubject $subject, array $changes, array $options = []): array
    {
        $now = \TinyTickets\Support\Dates::now();
        $counts = [];
        $before = [];
        $after = [];
        foreach ($this->collections as $collection) {
            $matched = $this->matched($collection, $subject);
            $count = 0;
            foreach ($matched as $row) {
                $identity = $collection['identity_keys'] ?? ['name' => 'name', 'email' => 'email'];
                $nameKey = (string) ($identity['name'] ?? 'name');
                $emailKey = (string) ($identity['email'] ?? 'email');
                if ($before === []) {
                    $before = ['name' => $row[$nameKey] ?? null, 'email' => $row[$emailKey] ?? null];
                }
                if (isset($collection['rectify'])) {
                    $next = ($collection['rectify'])($row, $subject, $changes, $now, $options);
                    if ($next === null) {
                        continue;
                    }
                } else {
                    $next = $row;
                    PrivacyPayload::rectify($next, $subject->name, $subject->email, $changes);
                    if (isset($changes['name'])) {
                        $next[$nameKey] = $changes['name'];
                    }
                    if (isset($changes['email'])) {
                        $next[$emailKey] = strtolower($changes['email']);
                    }
                    $next['updatedAt'] = $now;
                }
                ($collection['save'])($next);
                if ($after === []) {
                    $after = ['name' => $next[$nameKey] ?? null, 'email' => $next[$emailKey] ?? null];
                }
                $count++;
            }
            $counts[$collection['count_key']] = ($counts[$collection['count_key']] ?? 0) + $count;
        }
        return ['counts' => $counts, 'before' => $before, 'after' => $after];
    }

    public function restrict(AuthContextDTO $ctx, PrivacySubject $subject, bool $restricted, string $reference = '', array $options = []): array
    {
        return ['counts' => []];
    }

    public function withdrawConsent(AuthContextDTO $ctx, PrivacySubject $subject, string $reference = '', array $options = []): array
    {
        return ['counts' => []];
    }

    /**
     * @param array<string,mixed> $collection
     * @return array<int,array<string,mixed>>
     */
    private function matched(array $collection, PrivacySubject $subject): array
    {
        $matched = [];
        foreach (($collection['load'])($subject->tenantId) as $row) {
            if (!is_array($row)) {
                continue;
            }
            if (($collection['match'])($row, $subject)) {
                $matched[] = $row;
            }
        }
        return $matched;
    }
}
