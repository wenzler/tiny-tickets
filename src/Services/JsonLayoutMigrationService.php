<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use RuntimeException;

/**
 * Offline migration from JSON layout generation 1 (flat all-tenant files in
 * data/) to generation 2 (tenants/<tenantId>/... data tree with per-tenant
 * archives and counters). App code only reads generation 2; run this script
 * with the application stopped. Supports dry-run, separate source/target and
 * in-place cleanup of legacy tenant files.
 */
final class JsonLayoutMigrationService
{
    /** Legacy tenant-scoped item files and their generation-2 location inside tenants/<tenantId>/. */
    public const TENANT_FILES = [
        'groups.json', 'assets.json', 'tickets.json', 'changes.json', 'problems.json',
        'service_requests.json', 'knowledge.json', 'knowledge_feedback.json', 'knowledge_versions.json', 'attachments.json', 'routing_rules.json',
        'outbox.json', 'mail_queues.json', 'tenant_directories.json', 'tenant_categories.json',
        'tenant_value_lists.json', 'sla_levels.json', 'sla_calendars.json', 'sla_policies.json', 'sla_alerts.json', 'mail_agents.json', 'change_templates.json',
        'change_calendar_windows.json', 'releases.json', 'feedback.json', 'pirs.json', 'improvement_actions.json',
        'customer_organisations.json', 'customer_contacts.json', 'customer_sites.json',
        'customer_contracts.json', 'vulnerabilities.json', 'views.json', 'view_preferences.json', 'platform_preferences.json', 'notification_settings.json', 'data_changes.json', 'data_management_log.json', 'governance_lifecycle_policies.json', 'governance_lifecycle_ledger.json', 'governance_obligations.json', 'service_catalog_items.json', 'work_plaza_products.json', 'reporting_read_model.json', 'major_incident_updates.json', 'app_grants.json', 'app_grant_audit.json', 'app_credentials.json', 'sale_sail_campaigns.json', 'sale_sail_companies.json', 'sale_sail_contacts.json', 'sale_sail_leads.json', 'sale_sail_opportunities.json', 'sale_sail_offers.json', 'sale_sail_activities.json', 'sale_sail_mail_threads.json', 'sale_sail_mail_messages.json', 'sale_sail_mail_settings.json', 'sale_sail_mail_agents.json',
    ];

    /** Files kept at the installation root (global metadata/users). */
    public const GLOBAL_FILES = ['tenants.json', 'secrets.json', 'rate_limits.json'];

    private const COUNTER_BUCKETS = [
        'ticketCounters', 'assetCounters', 'changeCounters',
        'problemCounters', 'serviceRequestCounters', 'knowledgeCounters', 'releaseCounters',
    ];

    /**
     * @return array{dryRun:bool,source:string,target:string,alreadyMigrated:bool,tenants:array<string,array<string,int>>,files:int,records:int,checksum:string,warnings:string[],removedLegacy:string[]}
     */
    public function migrate(string $source, string $target, bool $dryRun = false, bool $force = false, bool $keepOld = false): array
    {
        $source = rtrim($source, '/');
        $target = rtrim($target, '/');
        if (!is_dir($source)) {
            throw new RuntimeException('Source data directory does not exist: ' . $source);
        }
        $inPlace = realpath($source) !== false && realpath($target) !== false && realpath($source) === realpath($target);
        if (!$inPlace && !$dryRun) {
            $this->ensureDir($target);
        }

        $legacyFiles = [];
        foreach (self::TENANT_FILES as $file) {
            if (is_file($source . '/' . $file)) {
                $legacyFiles[] = $file;
            }
        }
        $hasLegacyCounters = is_file($source . '/counters.json');
        $hasLegacyArchive = is_dir($source . '/archive');
        $hasTenantTree = is_dir($target . '/tenants');

        if ($legacyFiles === [] && !$hasLegacyCounters && !$hasLegacyArchive) {
            if (is_dir($source . '/tenants') && $this->directoryHasFiles($source . '/tenants')) {
                return [
                    'dryRun' => $dryRun, 'source' => $source, 'target' => $target, 'alreadyMigrated' => true,
                    'tenants' => [], 'files' => 0, 'records' => 0, 'checksum' => '', 'warnings' => ['Data directory is already in generation 2 layout; nothing to do.'], 'removedLegacy' => [],
                ];
            }
            throw new RuntimeException('No JSON data files found in ' . $source . ' (empty data directory or only empty folders). Seed demo data or complete setup first.');
        }

        // Refuse to merge into an existing tenant tree unless explicitly forced.
        if ($hasTenantTree && $this->directoryHasFiles($target . '/tenants') && !$force) {
            throw new RuntimeException('Target already contains a tenants/ data tree. Use --force to overwrite matching tenant documents or choose an empty target directory.');
        }

        $warnings = [];
        $tenantIds = $this->knownTenantIds($source);
        // Planned target documents: relative path => document array.
        $planned = [];
        $counts = [];
        $totalRecords = 0;

        foreach ($legacyFiles as $file) {
            $doc = $this->readJsonObject($source . '/' . $file, 'legacy file ' . $file);
            $items = $doc['items'] ?? [];
            if (!is_array($items) || !array_is_list($items)) {
                throw new RuntimeException('Legacy file ' . $file . ' does not contain a list in items.');
            }
            $byTenant = [];
            foreach ($items as $index => $item) {
                if (!is_array($item)) {
                    throw new RuntimeException('Legacy file ' . $file . ' item ' . $index . ' is not an object.');
                }
                $tenantId = $this->requireTenantId($item['tenantId'] ?? null, $file, $index);
                $tenantIds[$tenantId] = true;
                $byTenant[$tenantId][] = $item;
            }
            foreach ($byTenant as $tenantId => $rows) {
                $planned['tenants/' . $tenantId . '/' . $file] = ['version' => 1, 'items' => $rows];
                $counts[$tenantId][$file] = count($rows);
                $totalRecords += count($rows);
            }
        }

        if ($hasLegacyCounters) {
            $doc = $this->readJsonObject($source . '/counters.json', 'counters.json');
            $byTenant = [];
            foreach (self::COUNTER_BUCKETS as $bucket) {
                if (!is_array($doc[$bucket] ?? null)) {
                    continue;
                }
                foreach ($doc[$bucket] as $tenantId => $value) {
                    $tenantId = $this->requireTenantId((string) $tenantId, 'counters.json', 0);
                    if (!is_int($value) && !is_numeric($value)) {
                        throw new RuntimeException('Invalid counter value for ' . $tenantId . ' in counters.json.');
                    }
                    $tenantIds[$tenantId] = true;
                    $byTenant[$tenantId][$bucket][$tenantId] = (int) $value;
                }
            }
            foreach ($byTenant as $tenantId => $buckets) {
                $rows = ['version' => 1];
                foreach (self::COUNTER_BUCKETS as $bucket) {
                    $rows[$bucket] = $buckets[$bucket] ?? [];
                }
                $planned['tenants/' . $tenantId . '/counters.json'] = $rows;
                $counts[$tenantId]['counters.json'] = 1;
                $totalRecords++;
            }
        }

        if ($hasLegacyArchive) {
            foreach (scandir($source . '/archive') ?: [] as $year) {
                if (preg_match('/^\d{4}$/', $year) !== 1 || !is_dir($source . '/archive/' . $year)) {
                    continue;
                }
                foreach (glob($source . '/archive/' . $year . '/*.json') ?: [] as $archivePath) {
                    $type = basename($archivePath, '.json');
                    if (preg_match('/^[a-z_]+$/', $type) !== 1) {
                        $warnings[] = 'Skipped unknown archive file: archive/' . $year . '/' . $type . '.json';
                        continue;
                    }
                    $rel = 'archive/' . $year . '/' . $type . '.json';
                    $doc = $this->readJsonObject($archivePath, 'legacy archive ' . $rel);
                    $items = $doc['items'] ?? [];
                    if (!is_array($items) || !array_is_list($items)) {
                        throw new RuntimeException('Legacy archive ' . $rel . ' does not contain a list in items.');
                    }
                    $byTenant = [];
                    foreach ($items as $index => $item) {
                        if (!is_array($item)) {
                            throw new RuntimeException('Legacy archive ' . $rel . ' item ' . $index . ' is not an object.');
                        }
                        $tenantId = $this->requireTenantId($item['tenantId'] ?? null, $rel, $index);
                        $tenantIds[$tenantId] = true;
                        $byTenant[$tenantId][] = $item;
                    }
                    foreach ($byTenant as $tenantId => $rows) {
                        $planned['tenants/' . $tenantId . '/' . $rel] = [
                            'version' => 1, 'year' => (int) $year, 'type' => $type, 'items' => $rows,
                        ];
                        $counts[$tenantId]['archive/' . $rel] = count($rows);
                        $totalRecords += count($rows);
                    }
                }
            }
        }

        // Check source tenant metadata exists; report tenants only present in records.
        $known = $this->knownTenantIds($source);
        foreach (array_keys($tenantIds) as $tenantId) {
            if (!isset($known[$tenantId])) {
                $warnings[] = 'Tenant ' . $tenantId . ' has data but no row in tenants.json.';
            }
        }

        ksort($planned, SORT_STRING);
        $checksum = $this->checksumDocuments($planned);
        $tenantSummary = [];
        foreach ($counts as $tenantId => $files) {
            ksort($files, SORT_STRING);
            $tenantSummary[$tenantId] = $files;
        }
        ksort($tenantSummary, SORT_STRING);

        $removedLegacy = [];
        if (!$dryRun) {
            foreach ($planned as $rel => $doc) {
                $this->writeJsonAtomic($target . '/' . $rel, $doc);
            }
            if (!$inPlace) {
                foreach (self::GLOBAL_FILES as $file) {
                    if (is_file($source . '/' . $file)) {
                        $this->copyFilePreservingMode($source . '/' . $file, $target . '/' . $file);
                    }
                }
                foreach (['.htaccess', '.gitkeep'] as $marker) {
                    if (is_file($source . '/' . $marker) && !is_file($target . '/' . $marker)) {
                        $this->copyFilePreservingMode($source . '/' . $marker, $target . '/' . $marker);
                    }
                }
                $this->copyDirectory($source . '/attachments', $target . '/attachments');
            } else {
                // In-place cutover: remove legacy tenant-scoped files after all tenant documents are written.
                if (!$keepOld) {
                    foreach ($legacyFiles as $file) {
                        if (@unlink($source . '/' . $file)) {
                            $removedLegacy[] = $file;
                        }
                    }
                    if ($hasLegacyCounters && @unlink($source . '/counters.json')) {
                        $removedLegacy[] = 'counters.json';
                    }
                    if ($hasLegacyArchive) {
                        foreach (scandir($source . '/archive') ?: [] as $year) {
                            if (preg_match('/^\d{4}$/', $year) !== 1 || !is_dir($source . '/archive/' . $year)) {
                                continue;
                            }
                            foreach (glob($source . '/archive/' . $year . '/*.json') ?: [] as $archivePath) {
                                @unlink($archivePath);
                            }
                            @rmdir($source . '/archive/' . $year);
                        }
                        @rmdir($source . '/archive');
                        $removedLegacy[] = 'archive/';
                    }
                }
            }
        }

        return [
            'dryRun' => $dryRun,
            'source' => $source,
            'target' => $target,
            'alreadyMigrated' => false,
            'tenants' => $tenantSummary,
            'files' => count($planned),
            'records' => $totalRecords,
            'checksum' => $checksum,
            'warnings' => array_values(array_unique($warnings)),
            'removedLegacy' => $removedLegacy,
        ];
    }

    /** @return array<string,true> */
    private function knownTenantIds(string $source): array
    {
        $ids = [];
        if (is_file($source . '/tenants.json')) {
            $doc = $this->readJsonObject($source . '/tenants.json', 'tenants.json');
            foreach (($doc['items'] ?? []) as $item) {
                if (is_array($item) && is_string($item['id'] ?? null) && $item['id'] !== '') {
                    if (preg_match('/^[A-Za-z0-9_-]{1,80}$/', $item['id']) !== 1) {
                        throw new RuntimeException('Invalid tenant id in tenants.json: ' . $item['id']);
                    }
                    $ids[$item['id']] = true;
                }
            }
        }
        return $ids;
    }

    private function requireTenantId(mixed $value, string $file, int $index): string
    {
        if (!is_string($value) || preg_match('/^[A-Za-z0-9_-]{1,80}$/', $value) !== 1) {
            throw new RuntimeException('Missing or invalid tenantId in ' . $file . ' item ' . $index . '.');
        }
        return $value;
    }

    /** @return array<string,mixed> */
    private function readJsonObject(string $path, string $label): array
    {
        $raw = @file_get_contents($path);
        if ($raw === false) {
            throw new RuntimeException('Unable to read ' . $label . '.');
        }
        if (trim($raw) === '') {
            return [];
        }
        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new RuntimeException($label . ' is not valid JSON: ' . $e->getMessage());
        }
        if (!is_array($decoded)) {
            throw new RuntimeException($label . ' does not contain a JSON object.');
        }
        return $decoded;
    }

    /** @param array<string,array<string,mixed>> $documents */
    private function checksumDocuments(array $documents): string
    {
        $ctx = hash_init('sha256');
        foreach ($documents as $rel => $doc) {
            hash_update($ctx, $rel . "\n");
            hash_update($ctx, json_encode($doc, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");
        }
        return hash_final($ctx);
    }

    /** @param array<string,mixed> $doc */
    private function writeJsonAtomic(string $path, array $doc): void
    {
        $this->ensureDir(dirname($path));
        $json = json_encode($doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
        $tmp = $path . '.tmp.' . bin2hex(random_bytes(5));
        if (file_put_contents($tmp, $json, LOCK_EX) === false) {
            throw new RuntimeException('Unable to write temporary migration file: ' . basename($path));
        }
        @chmod($tmp, 0660);
        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            throw new RuntimeException('Unable to replace migration file: ' . basename($path));
        }
    }

    private function ensureDir(string $dir): void
    {
        if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) {
            throw new RuntimeException('Unable to create directory: ' . $dir);
        }
    }

    private function directoryHasFiles(string $dir): bool
    {
        if (!is_dir($dir)) {
            return false;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            if (is_file($dir . '/' . $entry) || $this->directoryHasFiles($dir . '/' . $entry)) {
                return true;
            }
        }
        return false;
    }

    private function copyFilePreservingMode(string $from, string $to): void
    {
        $this->ensureDir(dirname($to));
        if (!@copy($from, $to)) {
            throw new RuntimeException('Unable to copy ' . basename($from) . ' to target data directory.');
        }
        $mode = @fileperms($from);
        if ($mode !== false) {
            @chmod($to, $mode & 0777);
        }
    }

    private function copyDirectory(string $from, string $to): void
    {
        if (!is_dir($from)) {
            return;
        }
        $this->ensureDir($to);
        foreach (scandir($from) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $src = $from . '/' . $entry;
            $dst = $to . '/' . $entry;
            if (is_dir($src)) {
                $this->copyDirectory($src, $dst);
            } elseif (is_file($src)) {
                $this->copyFilePreservingMode($src, $dst);
            }
        }
    }
}
