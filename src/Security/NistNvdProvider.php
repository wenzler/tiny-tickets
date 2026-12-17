<?php

declare(strict_types=1);

namespace TinyTickets\Security;

use TinyTickets\Contracts\VulnerabilityProviderInterface;

/**
 * Example provider adapter for NIST NVD API 2.0 JSON payloads. It only maps
 * NVD CVE records into the generic Tiny Tickets vulnerability shape; fetching,
 * pagination, API keys, scheduling and retries are external concerns.
 */
final class NistNvdProvider implements VulnerabilityProviderInterface
{
    public function name(): string
    {
        return 'nist_nvd';
    }

    /** @return array<int, array<string, mixed>> */
    public function parse(mixed $payload): array
    {
        if (is_string($payload)) {
            $decoded = json_decode($payload, true);
            $payload = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($payload)) {
            return [];
        }
        $rows = is_array($payload['vulnerabilities'] ?? null) ? $payload['vulnerabilities'] : (array_is_list($payload) ? $payload : []);
        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $parsed = $this->parseRow($row);
            if ($parsed !== null) {
                $out[] = $parsed;
            }
        }
        return $out;
    }

    /** @return array<string,mixed>|null */
    private function parseRow(array $row): ?array
    {
        $cve = is_array($row['cve'] ?? null) ? $row['cve'] : $row;
        $cveId = trim((string) ($cve['id'] ?? $cve['cveId'] ?? $cve['cve_id'] ?? ''));
        if ($cveId === '') {
            return null;
        }
        $description = '';
        if (is_array($cve['descriptions'] ?? null)) {
            foreach ($cve['descriptions'] as $d) {
                if (is_array($d) && str_starts_with(strtolower((string) ($d['lang'] ?? '')), 'en')) {
                    $description = trim((string) ($d['value'] ?? ''));
                    break;
                }
            }
        }
        $description = $description !== '' ? $description : trim((string) ($cve['description'] ?? $row['description'] ?? ''));
        $title = trim((string) ($row['title'] ?? $cve['title'] ?? ''));
        if ($title === '') {
            $title = mb_substr($description !== '' ? $description : $cveId, 0, 140);
        }
        $severity = strtolower(trim((string) ($row['severity'] ?? '')));
        $score = isset($row['cvssScore']) && is_numeric($row['cvssScore']) ? (float) $row['cvssScore'] : null;
        $vector = isset($row['cvssVector']) && is_scalar($row['cvssVector']) ? (string) $row['cvssVector'] : null;
        if (is_array($cve['metrics'] ?? null)) {
            foreach (['cvssMetricV31', 'cvssMetricV30', 'cvssMetricV2'] as $metricKey) {
                $metric = $cve['metrics'][$metricKey][0] ?? null;
                if (!is_array($metric)) {
                    continue;
                }
                $data = is_array($metric['cvssData'] ?? null) ? $metric['cvssData'] : [];
                if ($score === null && isset($data['baseScore']) && is_numeric($data['baseScore'])) {
                    $score = (float) $data['baseScore'];
                }
                if ($severity === '') {
                    $severity = strtolower((string) ($metric['baseSeverity'] ?? $data['baseSeverity'] ?? ''));
                }
                if ($vector === null && isset($data['vectorString'])) {
                    $vector = (string) $data['vectorString'];
                }
                break;
            }
        }
        if (!in_array($severity, ['critical', 'high', 'medium', 'low', 'unknown'], true)) {
            $severity = $score !== null ? ($score >= 9.0 ? 'critical' : ($score >= 7.0 ? 'high' : ($score >= 4.0 ? 'medium' : 'low'))) : 'unknown';
        }
        $affected = [];
        if (is_array($row['affectedProducts'] ?? null)) {
            foreach ($row['affectedProducts'] as $p) {
                if (!is_array($p)) {
                    continue;
                }
                if (!isset($p['product']) && isset($p['criteria'])) {
                    $parsedCpe = $this->parseCpe((string) $p['criteria']);
                    if ($parsedCpe === null) {
                        continue;
                    }
                    $p = array_merge($parsedCpe, $p);
                }
                if (is_string($p['product'] ?? null) && $p['product'] !== '') {
                    $affected[] = [
                        'vendor' => (string) ($p['vendor'] ?? ''), 'product' => (string) $p['product'],
                        'criteria' => (string) ($p['criteria'] ?? ''), 'version' => (string) ($p['version'] ?? '*'),
                        'versionStartIncluding' => $p['versionStartIncluding'] ?? null,
                        'versionStartExcluding' => $p['versionStartExcluding'] ?? null,
                        'versionEndIncluding' => $p['versionEndIncluding'] ?? null,
                        'versionEndExcluding' => $p['versionEndExcluding'] ?? null,
                    ];
                }
            }
        } elseif (is_array($cve['configurations'] ?? null)) {
            foreach ($cve['configurations'] as $config) {
                if (is_array($config)) {
                    $affected = array_merge($affected, $this->collectCpeMatches($config));
                }
            }
        }
        if ($affected === []) {
            return null;
        }
        $refs = [];
        if (is_array($cve['references'] ?? null)) {
            foreach ($cve['references'] as $ref) {
                if (is_array($ref) && isset($ref['url']) && is_string($ref['url']) && count($refs) < 10) {
                    $refs[] = $ref['url'];
                }
            }
        }
        return [
            'cveId' => $cveId,
            'title' => $title,
            'description' => $description,
            'severity' => $severity,
            'cvssScore' => $score,
            'cvssVector' => $vector,
            'publishedAt' => isset($cve['published']) && is_string($cve['published']) ? $cve['published'] : null,
            'modifiedAt' => isset($cve['lastModified']) && is_string($cve['lastModified']) ? $cve['lastModified'] : (isset($cve['modified']) && is_string($cve['modified']) ? $cve['modified'] : null),
            'affectedProducts' => $affected,
            'references' => $refs,
            'source' => 'nist_nvd',
        ];
    }

    /** @return array<int,array<string,mixed>> */
    private function collectCpeMatches(array $node): array
    {
        $out = [];
        if (is_array($node['cpeMatch'] ?? null)) {
            foreach ($node['cpeMatch'] as $match) {
                if (!is_array($match) || ($match['vulnerable'] ?? true) === false) {
                    continue;
                }
                $cpe = $this->parseCpe((string) ($match['criteria'] ?? ''));
                if ($cpe === null) {
                    continue;
                }
                $out[] = array_merge($cpe, [
                    'criteria' => (string) ($match['criteria'] ?? ''),
                    'versionStartIncluding' => $match['versionStartIncluding'] ?? null,
                    'versionStartExcluding' => $match['versionStartExcluding'] ?? null,
                    'versionEndIncluding' => $match['versionEndIncluding'] ?? null,
                    'versionEndExcluding' => $match['versionEndExcluding'] ?? null,
                ]);
            }
        }
        foreach (['nodes', 'children'] as $childKey) {
            foreach (($node[$childKey] ?? []) as $child) {
                if (is_array($child)) {
                    $out = array_merge($out, $this->collectCpeMatches($child));
                }
            }
        }
        return $out;
    }

    /** @return array{vendor:string,product:string,version:string}|null */
    private function parseCpe(string $criteria): ?array
    {
        $parts = explode(':', $criteria);
        if (count($parts) < 6 || $parts[0] !== 'cpe' || $parts[1] !== '2.3') {
            return null;
        }
        $clean = static fn (string $v): string => strtolower(str_replace(['\\', '%5f', '%2d'], ['', '_', '-'], $v));
        $vendor = $clean($parts[3] ?? '');
        $product = $clean($parts[4] ?? '');
        $version = $clean($parts[5] ?? '*');
        if ($product === '' || in_array($product, ['*', '-'], true)) {
            return null;
        }
        return ['vendor' => $vendor, 'product' => $product, 'version' => $version];
    }
}
