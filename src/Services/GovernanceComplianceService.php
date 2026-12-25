<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use Throwable;
use TinyTickets\Contracts\AssetRepositoryInterface;
use TinyTickets\Contracts\DrawerEvidenceContractInterface;
use TinyTickets\Contracts\ContractRepositoryInterface;
use TinyTickets\Contracts\CustomerOrganisationRepositoryInterface;
use TinyTickets\Contracts\ProjectRepositoryInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Contracts\TenantRepositoryInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AssetDTO;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\Input;
use TinyTickets\Support\ItsmConfig;

/**
 * Governance compliance assessments, framework library, service compliance
 * dossier, findings, schedules and audit-safe Doc Drawer evidence snapshots.
 *
 * Framework/template definitions are data-driven from config/itsm/governance.json
 * plus immutable tenant custom template versions. Submitted answers are sealed
 * into the restricted Doc Drawer GOV evidence drawer; approved responses create
 * a verified snapshot manifest. Sensitive answers are never exposed to
 * unrelated tenant users.
 */
final class GovernanceComplianceService
{
    public const ASSESSMENT_FILE = 'governance_assessments.json';
    public const TEMPLATE_FILE = 'governance_assessment_templates.json';
    public const SCHEDULE_FILE = 'governance_schedules.json';
    public const FINDING_FILE = 'governance_findings.json';
    public const SETTINGS_FILE = 'governance_settings.json';
    public const OBLIGATION_FILE = 'governance_obligations.json';
    public const AUDIT_FILE = 'governance_audit.json';
    public const OPTION_SUBJECT_TYPES = 'governance_subject_types';
    public const OPTION_QUESTION_TYPES = 'governance_question_types';
    public const OPTION_CONTROL_STATUSES = 'governance_control_statuses';
    public const OPTION_INTERVALS = 'governance_intervals';
    public const OPTION_TEMPLATE_TYPES = 'governance_template_types';
    public const OPTION_OBLIGATION_RECURRENCES = 'governance_obligation_recurrences';
    public const OPTION_CLOCK_ANCHORS = 'governance_clock_anchors';
    public const OPTION_CLOCK_STAGES = 'governance_clock_stages';
    public const OPTION_EVIDENCE_STATUSES = 'governance_obligation_evidence_statuses';
    public const OPTION_FOLLOW_UP_STATUSES = 'governance_follow_up_statuses';
    private const OPTION_LIST_KEYS = [
        'subjectTypes' => self::OPTION_SUBJECT_TYPES,
        'questionTypes' => self::OPTION_QUESTION_TYPES,
        'controlStatusOptions' => self::OPTION_CONTROL_STATUSES,
        'intervals' => self::OPTION_INTERVALS,
        'templateTypes' => self::OPTION_TEMPLATE_TYPES,
        'obligationRecurrences' => self::OPTION_OBLIGATION_RECURRENCES,
        'clockAnchors' => self::OPTION_CLOCK_ANCHORS,
        'clockStages' => self::OPTION_CLOCK_STAGES,
        'obligationEvidenceStatuses' => self::OPTION_EVIDENCE_STATUSES,
        'followUpStatuses' => self::OPTION_FOLLOW_UP_STATUSES,
    ];
    private const ITEM_DOC = ['version' => 1, 'items' => []];
    private const SETTINGS_DOC = ['version' => 1, 'enabledOptionalFrameworks' => []];
    private const MAX_ASSESSMENTS = 2000;
    private const MAX_OBLIGATIONS = 500;
    private const MAX_FINDINGS = 2000;
    private const MAX_SCHEDULES = 500;
    private const MAX_TEMPLATES = 200;
    private const MAX_AUDIT = 2000;
    private const MAX_EVENTS = 500;
    private const STATUSES = ['draft', 'submitted', 'in_review', 'changes_requested', 'approved', 'rejected', 'expired', 'withdrawn'];

    public function __construct(
        private readonly StorageInterface $store,
        private readonly ItsmConfig $config,
        private readonly AssetRepositoryInterface $assets,
        private readonly UserRepositoryInterface $users,
        private readonly WorkspacePluginService $plugins,
        private readonly DrawerEvidenceContractInterface $drawers,
        private readonly ServiceProfileService $profiles,
        private readonly ?TenantRepositoryInterface $tenants = null,
        private readonly ?NotificationService $notifications = null,
        private readonly ?ImprovementActionService $improvements = null,
        private readonly ?TaskService $tasks = null,
        private readonly ?ApprovalService $approvalService = null,
        private readonly ?ApprovalPolicyService $approvalPolicy = null,
        private readonly ?CustomerOrganisationRepositoryInterface $customers = null,
        private readonly ?ContractRepositoryInterface $contracts = null,
        private readonly ?ProjectRepositoryInterface $projects = null,
        private readonly ?DataListService $lists = null,
        private readonly ?AuthorizationService $authorization = null,
        private readonly ?AppSettingsService $appSettings = null,
    ) {
    }

    public function authorization(): AuthorizationService
    {
        if ($this->authorization === null) {
            throw new \RuntimeException('Governance authorization service is not configured.');
        }
        return $this->authorization;
    }

    /** @return array<string, mixed> */
    private function governanceConfig(): array
    {
        $cfg = $this->config->get('governance', []);
        return is_array($cfg) ? $cfg : [];
    }

    public function canView(AuthContextDTO $ctx): bool
    {
        return $this->authorization()->can($ctx, 'governance_compliance', 'read');
    }

    public function canManage(AuthContextDTO $ctx): bool
    {
        return $this->authorization()->can($ctx, 'governance_compliance', 'manage');
    }

    public function canManageRisk(AuthContextDTO $ctx): bool
    {
        return $this->authorization()->can($ctx, 'governance_compliance', 'manage_risk');
    }

    public function canRespond(AuthContextDTO $ctx): bool
    {
        return $this->authorization()->can($ctx, 'governance_compliance', 'respond');
    }

    /** Whether a non-staff user actually has scoped governance respondent work (owned CI, assigned assessment or subject owner snapshot). */
    public function hasScopedRespondentWork(AuthContextDTO $ctx): bool
    {
        if ($this->canManage($ctx) || $this->canReview($ctx) || $this->canManageRisk($ctx)) {
            return true;
        }
        if (!$this->canRespond($ctx)) {
            return false;
        }
        $tenantId = $ctx->tenant->id;
        $userId = $ctx->user->id;
        foreach ($this->assets->forTenant($tenantId) as $asset) {
            if ($asset->ownerId === $userId && in_array($asset->type, ['service', 'application', 'asset'], true)) {
                return true;
            }
        }
        foreach ($this->allAssessments($tenantId) as $assessment) {
            if ((string) ($assessment['assignedToId'] ?? '') === $userId) {
                return true;
            }
            if ((string) ($assessment['owner']['id'] ?? '') === $userId) {
                return true;
            }
            if ((string) ($assessment['subject']['ownerId'] ?? '') === $userId) {
                return true;
            }
        }
        return false;
    }

    public function canReview(AuthContextDTO $ctx): bool
    {
        return $this->authorization()->can($ctx, 'governance_compliance', 'review');
    }

    public function canApprove(AuthContextDTO $ctx): bool
    {
        return $this->authorization()->can($ctx, 'governance_compliance', 'approve');
    }

    public function canAudit(AuthContextDTO $ctx): bool
    {
        return $this->authorization()->can($ctx, 'governance_compliance', 'audit');
    }

    /** @return array<string, bool> */
    public function accessPayload(AuthContextDTO $ctx): array
    {
        return $this->authorization()->accessMap($ctx, 'governance_compliance', ['id' => 'compliance', 'tenantId' => $ctx->tenant->id]);
    }

    public function requireView(AuthContextDTO $ctx): void
    {
        if (!$this->canView($ctx)) {
            throw HttpException::forbidden('You do not have permission to view governance compliance data.');
        }
    }

    public function requireManage(AuthContextDTO $ctx): void
    {
        if (!$this->canManage($ctx)) {
            throw HttpException::forbidden('You do not have permission to manage governance compliance settings and templates.');
        }
    }

    public function requireManageRisk(AuthContextDTO $ctx): void
    {
        if (!$this->canManageRisk($ctx)) {
            throw HttpException::forbidden('You do not have permission to manage governance risks, findings and obligations.');
        }
    }

    public function requireReview(AuthContextDTO $ctx): void
    {
        if (!$this->canReview($ctx)) {
            throw HttpException::forbidden('You do not have permission to review governance assessments.');
        }
    }

    /** @return array<int, array<string, mixed>> */
    public function frameworks(string $tenantId): array
    {
        $settings = $this->settings($tenantId);
        $enabledOptional = $settings['enabledOptionalFrameworks'];
        $obligations = $this->mergedObligationRows($tenantId, true);
        $out = [];
        foreach (($this->governanceConfig()['frameworks'] ?? []) as $row) {
            if (!is_array($row) || !isset($row['id'])) {
                continue;
            }
            $row['optional'] = (bool) ($row['optional'] ?? false);
            $row['active'] = !$row['optional'] || in_array((string) $row['id'], $enabledOptional, true);
            $row['obligations'] = array_values(array_filter(
                $obligations,
                static fn (array $obligation): bool => (string) ($obligation['frameworkId'] ?? '') === (string) $row['id']
            ));
            $out[] = $row;
        }
        return $out;
    }

    /** @return array<string, mixed>|null */
    public function framework(string $tenantId, string $frameworkId): ?array
    {
        foreach ($this->frameworks($tenantId) as $row) {
            if ((string) ($row['id'] ?? '') === $frameworkId) {
                return $row;
            }
        }
        return null;
    }

    /**
     * Cross-framework mappings from config/itsm/governance.json. Mappings are
     * exposed with source/target active flags so optional packs are visible
     * without silently blending them into baseline results.
     *
     * @return array<int,array<string,mixed>>
     */
    public function mappings(string $tenantId, ?string $frameworkId = null, ?string $ref = null): array
    {
        $active = [];
        foreach ($this->frameworks($tenantId) as $framework) {
            $active[(string) $framework['id']] = (bool) ($framework['active'] ?? false);
        }
        $rows = [];
        foreach ((is_array($this->governanceConfig()['mappings'] ?? null) ? $this->governanceConfig()['mappings'] : []) as $row) {
            if (!is_array($row) || !isset($row['sourceFramework'], $row['targetFramework'])) {
                continue;
            }
            $source = (string) $row['sourceFramework'];
            $target = (string) $row['targetFramework'];
            if (!array_key_exists($source, $active) || !array_key_exists($target, $active)) {
                continue;
            }
            if ($frameworkId !== null && $frameworkId !== '' && $source !== $frameworkId && $target !== $frameworkId) {
                continue;
            }
            if ($ref !== null && $ref !== '' && (string) ($row['sourceRef'] ?? '') !== $ref && (string) ($row['targetRef'] ?? '') !== $ref) {
                continue;
            }
            $row['sourceFrameworkActive'] = $active[$source];
            $row['targetFrameworkActive'] = $active[$target];
            $rows[] = $row;
        }
        return $rows;
    }

    /** @return array{enabledOptionalFrameworks:array<int,string>,updatedAt:?string,updatedByName:?string} */
    public function settings(string $tenantId): array
    {
        if ($this->appSettings !== null) {
            $read = $this->appSettings->read($tenantId, 'governance_settings');
            return [
                'enabledOptionalFrameworks' => array_values(array_map('strval', is_array($read['enabledOptionalFrameworks'] ?? null) ? $read['enabledOptionalFrameworks'] : [])),
                'updatedAt' => isset($read['updatedAt']) ? (string) $read['updatedAt'] : null,
                'updatedByName' => isset($read['updatedByName']) ? (string) $read['updatedByName'] : null,
            ];
        }
        if (!$this->store->tenantFileExists($tenantId, self::SETTINGS_FILE)) {
            return ['enabledOptionalFrameworks' => [], 'updatedAt' => null, 'updatedByName' => null];
        }
        $doc = $this->store->readTenant($tenantId, self::SETTINGS_FILE, self::SETTINGS_DOC);
        return [
            'enabledOptionalFrameworks' => array_values(array_map('strval', is_array($doc['enabledOptionalFrameworks'] ?? null) ? $doc['enabledOptionalFrameworks'] : [])),
            'updatedAt' => isset($doc['updatedAt']) ? (string) $doc['updatedAt'] : null,
            'updatedByName' => isset($doc['updatedByName']) ? (string) $doc['updatedByName'] : null,
        ];
    }

    /** @param array<string,mixed> $input @return array<string,mixed> */
    public function updateSettings(AuthContextDTO $ctx, array $input): array
    {
        $this->requireManage($ctx);
        $optionalIds = [];
        foreach ($this->governanceConfig()['frameworks'] ?? [] as $row) {
            if (is_array($row) && ($row['optional'] ?? false) === true && isset($row['id'])) {
                $optionalIds[] = (string) $row['id'];
            }
        }
        $requested = $input['enabledOptionalFrameworks'] ?? [];
        if (!is_array($requested)) {
            throw HttpException::validation(['enabledOptionalFrameworks' => 'Optional frameworks must be a list.']);
        }
        $clean = [];
        foreach (array_map('strval', $requested) as $id) {
            if (!in_array($id, $optionalIds, true)) {
                throw HttpException::validation(['enabledOptionalFrameworks' => 'Unknown optional framework: ' . $id]);
            }
            if (!in_array($id, $clean, true)) {
                $clean[] = $id;
            }
        }
        $tenantId = $ctx->tenant->id;
        $now = Dates::now();
        if ($this->appSettings !== null) {
            $this->appSettings->save($ctx, 'governance_settings', ['enabledOptionalFrameworks' => $clean]);
        } else {
            $this->store->mutateTenant($tenantId, self::SETTINGS_FILE, static function (array &$doc) use ($clean, $now, $ctx): void {
                $doc['version'] = 1;
                $doc['enabledOptionalFrameworks'] = $clean;
                $doc['updatedAt'] = $now;
                $doc['updatedBy'] = $ctx->user->id;
                $doc['updatedByName'] = $ctx->user->name;
            }, self::SETTINGS_DOC);
        }
        $this->appendAudit($tenantId, $ctx->user->id, $ctx->user->name, 'settings_updated', 'settings', 'framework', ['enabledOptionalFrameworks' => $clean]);
        return [
            'settings' => $this->settings($tenantId),
            'frameworks' => $this->frameworks($tenantId),
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private function baselineObligations(): array
    {
        $rows = [];
        $frameworks = [];
        foreach (($this->governanceConfig()['frameworks'] ?? []) as $framework) {
            if (is_array($framework) && isset($framework['id'])) {
                $frameworks[(string) $framework['id']] = $framework;
            }
        }
        $source = is_array($this->governanceConfig()['obligations'] ?? null) ? $this->governanceConfig()['obligations'] : [];
        if ($source === []) {
            foreach ($frameworks as $framework) {
                foreach ((is_array($framework['obligations'] ?? null) ? $framework['obligations'] : []) as $obligation) {
                    if (is_array($obligation) && isset($obligation['id'])) {
                        $source[] = $obligation + ['frameworkId' => (string) $framework['id']];
                    }
                }
            }
        }
        foreach ($source as $row) {
            if (!is_array($row) || !isset($row['id'])) {
                continue;
            }
            $id = (string) $row['id'];
            $frameworkId = (string) ($row['frameworkId'] ?? '');
            $framework = $frameworks[$frameworkId] ?? null;
            $rows[$id] = [
                'id' => $id,
                'title' => (string) ($row['title'] ?? $id),
                'reference' => (string) ($row['reference'] ?? ''),
                'description' => (string) ($row['description'] ?? ''),
                'frameworkId' => $frameworkId,
                'frameworkVersion' => (string) ($row['frameworkVersion'] ?? ($framework['version'] ?? '')),
                'regulator' => (string) ($row['regulator'] ?? ''),
                'recurrence' => (string) ($row['recurrence'] ?? 'annual'),
                'evidence' => (string) ($row['evidence'] ?? ''),
                'evidenceOwnerId' => isset($row['evidenceOwnerId']) && $row['evidenceOwnerId'] !== '' ? (string) $row['evidenceOwnerId'] : null,
                'serviceIds' => array_values(array_map('strval', is_array($row['serviceIds'] ?? null) ? $row['serviceIds'] : [])),
                'notificationClocks' => array_values(is_array($row['notificationClocks'] ?? null) ? $row['notificationClocks'] : []),
                'active' => (bool) ($row['active'] ?? true),
                'evidenceStatus' => (string) ($row['evidenceStatus'] ?? 'pending'),
                'evidenceNotes' => (string) ($row['evidenceNotes'] ?? ''),
                'lastAcknowledgedAt' => $row['lastAcknowledgedAt'] ?? null,
                'lastAcknowledgedBy' => $row['lastAcknowledgedBy'] ?? null,
                'lastAcknowledgedByName' => $row['lastAcknowledgedByName'] ?? null,
            ];
        }
        return array_values($rows);
    }

    /** @return array<string,array<string,mixed>> */
    private function tenantObligationMap(string $tenantId): array
    {
        if (!$this->store->tenantFileExists($tenantId, self::OBLIGATION_FILE)) {
            return [];
        }
        $doc = $this->store->readTenant($tenantId, self::OBLIGATION_FILE, self::ITEM_DOC);
        $map = [];
        foreach ((is_array($doc['items'] ?? null) ? $doc['items'] : []) as $row) {
            if (is_array($row) && ($row['tenantId'] ?? null) === $tenantId && isset($row['id'])) {
                $map[(string) $row['id']] = $row;
            }
        }
        return $map;
    }

    /**
     * Merge config baseline obligations with tenant overrides/custom entries and
     * decorate them with framework, service and evidence-owner labels.
     *
     * @return array<int,array<string,mixed>>
     */
    public function mergedObligationRows(string $tenantId, bool $activeOnly = false): array
    {
        $baseline = $this->baselineObligations();
        $baselineById = [];
        foreach ($baseline as $row) {
            $baselineById[(string) $row['id']] = $row;
        }
        $tenantMap = $this->tenantObligationMap($tenantId);
        $raw = [];
        foreach ($baseline as $base) {
            $id = (string) $base['id'];
            if (isset($tenantMap[$id])) {
                $raw[] = ['row' => array_merge($base, $tenantMap[$id]), 'builtIn' => true, 'overridden' => true];
            } else {
                $raw[] = ['row' => $base, 'builtIn' => true, 'overridden' => false];
            }
        }
        foreach ($tenantMap as $id => $row) {
            if (isset($baselineById[$id])) {
                continue;
            }
            $raw[] = ['row' => array_merge([
                'id' => $id, 'title' => $id, 'reference' => '', 'description' => '', 'frameworkId' => '',
                'frameworkVersion' => '', 'regulator' => '', 'recurrence' => 'annual', 'evidence' => '',
                'evidenceOwnerId' => null, 'serviceIds' => [], 'notificationClocks' => [], 'active' => true,
            ], $row), 'builtIn' => false, 'overridden' => false];
        }
        $frameworkMap = [];
        foreach (($this->governanceConfig()['frameworks'] ?? []) as $framework) {
            if (is_array($framework) && isset($framework['id'])) {
                $frameworkMap[(string) $framework['id']] = $framework;
            }
        }
        $enabledOptional = $this->settings($tenantId)['enabledOptionalFrameworks'];
        $assets = [];
        foreach ($this->assets->forTenant($tenantId) as $asset) {
            if (in_array($asset->type, ['service', 'application', 'asset'], true)) {
                $assets[$asset->id] = $asset;
            }
        }
        $out = [];
        foreach ($raw as $entry) {
            $row = $entry['row'];
            $frameworkId = (string) ($row['frameworkId'] ?? '');
            $framework = $frameworkMap[$frameworkId] ?? null;
            $row['frameworkId'] = $frameworkId;
            $row['frameworkLabel'] = (string) ($framework['label'] ?? $frameworkId);
            $row['frameworkVersion'] = (string) ($row['frameworkVersion'] ?? ($framework['version'] ?? ''));
            $row['frameworkActive'] = $framework !== null && (!($framework['optional'] ?? false) || in_array($frameworkId, $enabledOptional, true));
            $row['builtIn'] = $entry['builtIn'];
            $row['overridden'] = $entry['overridden'];
            $row['title'] = (string) ($row['title'] ?? $row['id']);
            $row['reference'] = (string) ($row['reference'] ?? '');
            $row['description'] = (string) ($row['description'] ?? '');
            $row['regulator'] = (string) ($row['regulator'] ?? '');
            $row['recurrence'] = (string) ($row['recurrence'] ?? 'annual');
            $row['evidence'] = (string) ($row['evidence'] ?? '');
            $row['active'] = (bool) ($row['active'] ?? true);
            $row['serviceIds'] = array_values(array_map('strval', is_array($row['serviceIds'] ?? null) ? $row['serviceIds'] : []));
            $serviceNames = [];
            foreach ($row['serviceIds'] as $serviceId) {
                if (isset($assets[$serviceId])) {
                    $serviceNames[] = $assets[$serviceId]->name;
                }
            }
            $row['serviceNames'] = $serviceNames;
            $ownerId = isset($row['evidenceOwnerId']) && is_string($row['evidenceOwnerId']) && $row['evidenceOwnerId'] !== '' ? $row['evidenceOwnerId'] : null;
            $owner = $ownerId !== null ? $this->users->findById($ownerId) : null;
            $row['evidenceOwnerId'] = $owner?->id;
            $row['evidenceOwnerName'] = $owner?->name;
            $row['evidenceOwnerEmail'] = $owner?->email;
            $clocks = [];
            foreach ((is_array($row['notificationClocks'] ?? null) ? $row['notificationClocks'] : []) as $clock) {
                if (is_array($clock)) {
                    $clocks[] = $clock;
                }
            }
            $row['notificationClocks'] = $clocks;
            $row['clockCount'] = count($clocks);
            $row['evidenceStatus'] = (string) ($row['evidenceStatus'] ?? 'pending');
            $row['evidenceNotes'] = (string) ($row['evidenceNotes'] ?? '');
            $row['lastAcknowledgedAt'] = isset($row['lastAcknowledgedAt']) && $row['lastAcknowledgedAt'] !== '' ? (string) $row['lastAcknowledgedAt'] : null;
            $row['lastAcknowledgedBy'] = isset($row['lastAcknowledgedBy']) && $row['lastAcknowledgedBy'] !== '' ? (string) $row['lastAcknowledgedBy'] : null;
            $row['lastAcknowledgedByName'] = isset($row['lastAcknowledgedByName']) && $row['lastAcknowledgedByName'] !== '' ? (string) $row['lastAcknowledgedByName'] : null;
            if ($activeOnly && !$row['active']) {
                continue;
            }
            $out[] = $row;
        }
        return $out;
    }

    /** @return array<string,string> */
    /** @return array<int, array{id:string,label:string,description:string}> */
    private function optionRows(string $tenantId, string $configKey, array $fallback = []): array
    {
        $listKey = self::OPTION_LIST_KEYS[$configKey] ?? null;
        if ($listKey !== null && $this->lists !== null) {
            $out = [];
            foreach ($this->lists->optionsFor($tenantId, $listKey) as $row) {
                $id = (string) ($row['id'] ?? '');
                if ($id === '') {
                    continue;
                }
                $out[] = [
                    'id' => $id,
                    'label' => (string) ($row['label'] ?? $id),
                    'description' => (string) ($row['description'] ?? ''),
                ];
            }
            if ($out !== []) {
                return $out;
            }
        }
        $out = [];
        $rows = $this->governanceConfig()[$configKey] ?? null;
        if (is_array($rows)) {
            foreach ($rows as $row) {
                if (is_array($row) && isset($row['id'])) {
                    $out[] = [
                        'id' => (string) $row['id'],
                        'label' => (string) ($row['label'] ?? $row['id']),
                        'description' => (string) ($row['description'] ?? ''),
                    ];
                } elseif (is_string($row) && $row !== '') {
                    $out[] = ['id' => $row, 'label' => $row, 'description' => ''];
                }
            }
        }
        if ($out === []) {
            foreach ($fallback as $id) {
                $out[] = ['id' => (string) $id, 'label' => (string) $id, 'description' => ''];
            }
        }
        return $out;
    }

    /** @return array<string,string> */
    private function optionIds(string $tenantId, string $configKey, array $fallback = []): array
    {
        $out = [];
        foreach ($this->optionRows($tenantId, $configKey, $fallback) as $row) {
            $out[$row['id']] = $row['label'];
        }
        return $out;
    }

    /** @return array{0:array<string,mixed>,1:array<string,string>} */
    private function validateObligationInput(string $tenantId, array $input, ?array $existing = null, bool $validateReferences = true): array
    {
        $base = $existing ?? [];
        $value = static function (string $key, mixed $default = null) use ($input, $base): mixed {
            if (array_key_exists($key, $input)) {
                return $input[$key];
            }
            return $base[$key] ?? $default;
        };
        $errors = [];
        $frameworks = [];
        foreach (($this->governanceConfig()['frameworks'] ?? []) as $framework) {
            if (is_array($framework) && isset($framework['id'])) {
                $frameworks[(string) $framework['id']] = (string) ($framework['label'] ?? $framework['id']);
            }
        }
        $title = trim((string) $value('title', ''));
        if (mb_strlen($title) < 2 || mb_strlen($title) > 240) {
            $errors['title'] = 'Obligation title must be between 2 and 240 characters.';
        }
        $frameworkId = trim((string) $value('frameworkId', ''));
        if ($frameworkId === '' || !isset($frameworks[$frameworkId])) {
            $errors['frameworkId'] = 'Select a valid governance framework.';
        }
        $reference = trim((string) $value('reference', ''));
        if (mb_strlen($reference) > 200) {
            $errors['reference'] = 'Reference must be 200 characters or fewer.';
        }
        $description = trim((string) $value('description', ''));
        if (mb_strlen($description) > 4000) {
            $errors['description'] = 'Description must be 4000 characters or fewer.';
        }
        $regulator = trim((string) $value('regulator', ''));
        if (mb_strlen($regulator) < 2 || mb_strlen($regulator) > 160) {
            $errors['regulator'] = 'Regulator / authority must be between 2 and 160 characters.';
        }
        $recurrence = trim((string) $value('recurrence', 'annual'));
        $recurrences = $this->optionIds($tenantId, 'obligationRecurrences', ['ongoing', 'event', 'monthly', 'quarterly', 'annual', 'annual / change', 'event / annual', 'per processing / change']);
        if (!isset($recurrences[$recurrence])) {
            $errors['recurrence'] = 'Select a valid recurrence option.';
        }
        $evidence = trim((string) $value('evidence', ''));
        if (mb_strlen($evidence) > 1000) {
            $errors['evidence'] = 'Evidence description must be 1000 characters or fewer.';
        }
        $evidenceOwnerId = trim((string) $value('evidenceOwnerId', ''));
        if ($evidenceOwnerId !== '' && $validateReferences) {
            $owner = $this->users->findById($evidenceOwnerId);
            if ($owner === null || $owner->tenantId !== $tenantId || !$owner->active) {
                $errors['evidenceOwnerId'] = 'Select an active user from this tenant as evidence owner.';
            }
        }
        $rawServices = $value('serviceIds', []);
        if (!is_array($rawServices)) {
            $errors['serviceIds'] = 'Applicable services must be a list.';
            $serviceIds = [];
        } else {
            $serviceIds = [];
            foreach ($rawServices as $serviceId) {
                $serviceId = trim((string) $serviceId);
                if ($serviceId !== '' && !in_array($serviceId, $serviceIds, true)) {
                    $serviceIds[] = $serviceId;
                }
            }
            if ($validateReferences) {
                foreach ($serviceIds as $serviceId) {
                    $asset = $this->assets->find($tenantId, $serviceId);
                    if ($asset === null || !in_array($asset->type, ['service', 'application', 'asset'], true)) {
                        $errors['serviceIds'] = 'All applicable services must be active services or applications in this tenant.';
                        break;
                    }
                }
            }
        }
        $stages = $this->optionIds($tenantId, 'clockStages', ['internal_escalation', 'early_warning', 'incident_notification', 'final_report', 'supervisory_authority', 'data_subject_notification', 'custom']);
        $anchors = $this->optionIds($tenantId, 'clockAnchors', ['awareness', 'incident_start', 'confirmation', 'authority_request']);
        $rawClocks = $value('notificationClocks', []);
        $clocks = [];
        if (!is_array($rawClocks)) {
            $errors['notificationClocks'] = 'Notification clocks must be a list.';
        } else {
            if (count($rawClocks) > 20) {
                $errors['notificationClocks'] = 'At most 20 notification clocks can be configured per obligation.';
            }
            $clockIds = [];
            foreach ($rawClocks as $index => $rawClock) {
                if (!is_array($rawClock)) {
                    $errors['notificationClocks'] = 'Each notification clock must be an object.';
                    continue;
                }
                $stage = trim((string) ($rawClock['stage'] ?? 'custom'));
                if (!isset($stages[$stage])) {
                    $errors['notificationClocks'] = 'Each clock must select a valid stage.';
                }
                $label = trim((string) ($rawClock['label'] ?? ''));
                if (mb_strlen($label) < 2 || mb_strlen($label) > 160) {
                    $errors['notificationClocks'] = 'Each notification clock needs a label between 2 and 160 characters.';
                }
                $hours = Input::int($rawClock['hours'] ?? null);
                if ($hours === null || $hours < 1 || $hours > 8760) {
                    $errors['notificationClocks'] = 'Each notification clock must be a whole number of hours between 1 and 8760.';
                    $hours = 1;
                }
                $anchor = trim((string) ($rawClock['anchor'] ?? 'awareness'));
                if (!isset($anchors[$anchor])) {
                    $errors['notificationClocks'] = 'Each clock must select a valid trigger anchor.';
                }
                $recipient = trim((string) ($rawClock['recipient'] ?? ''));
                if (mb_strlen($recipient) > 200) {
                    $errors['notificationClocks'] = 'Clock recipient must be 200 characters or fewer.';
                }
                $notes = trim((string) ($rawClock['notes'] ?? ''));
                if (mb_strlen($notes) > 500) {
                    $errors['notificationClocks'] = 'Clock notes must be 500 characters or fewer.';
                }
                $clockId = trim((string) ($rawClock['id'] ?? ''));
                if ($clockId === '' || preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,60}$/', $clockId) !== 1 || isset($clockIds[$clockId])) {
                    $clockId = 'clk_' . substr(hash('sha256', $label . '|' . $index . '|' . $hours), 0, 10);
                    $suffix = 1;
                    while (isset($clockIds[$clockId])) {
                        $clockId = 'clk_' . substr(hash('sha256', $label . '|' . $index . '|' . $hours . '|' . $suffix), 0, 10);
                        $suffix++;
                    }
                }
                $clockIds[$clockId] = true;
                $clocks[] = [
                    'id' => $clockId, 'stage' => $stage, 'label' => $label, 'hours' => (int) $hours,
                    'anchor' => $anchor, 'recipient' => $recipient, 'notes' => $notes,
                ];
            }
        }
        $active = Input::bool($value('active', true), true);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        return [[
            'title' => $title,
            'reference' => $reference,
            'description' => $description,
            'frameworkId' => $frameworkId,
            'regulator' => $regulator,
            'recurrence' => $recurrence,
            'evidence' => $evidence,
            'evidenceOwnerId' => $evidenceOwnerId !== '' ? $evidenceOwnerId : null,
            'serviceIds' => $serviceIds,
            'notificationClocks' => $clocks,
            'active' => $active,
        ], $frameworks];
    }

    /** @param array<string,mixed> $row */
    private function saveObligationRow(string $tenantId, array $row): void
    {
        $this->store->mutateTenant($tenantId, self::OBLIGATION_FILE, static function (array &$doc) use ($row, $tenantId): void {
            $doc['version'] = 1;
            $doc['items'] = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            foreach ($doc['items'] as $index => $existing) {
                if (is_array($existing) && ($existing['tenantId'] ?? null) === $tenantId && (string) ($existing['id'] ?? '') === (string) $row['id']) {
                    $doc['items'][$index] = $row;
                    return;
                }
            }
            $doc['items'][] = $row;
            if (count($doc['items']) > self::MAX_OBLIGATIONS) {
                $doc['items'] = array_slice($doc['items'], -self::MAX_OBLIGATIONS);
            }
        }, self::ITEM_DOC);
    }

    private function deleteObligationRow(string $tenantId, string $id): void
    {
        if (!$this->store->tenantFileExists($tenantId, self::OBLIGATION_FILE)) {
            return;
        }
        $this->store->mutateTenant($tenantId, self::OBLIGATION_FILE, static function (array &$doc) use ($tenantId, $id): void {
            $doc['items'] = array_values(array_filter(
                is_array($doc['items'] ?? null) ? $doc['items'] : [],
                static fn (mixed $row): bool => !(is_array($row) && ($row['tenantId'] ?? null) === $tenantId && (string) ($row['id'] ?? '') === $id)
            ));
        }, self::ITEM_DOC);
    }

    /** @return array<string,mixed> */
    private function findObligationRow(string $tenantId, string $id): array
    {
        foreach ($this->mergedObligationRows($tenantId) as $row) {
            if ((string) ($row['id'] ?? '') === $id) {
                return $row;
            }
        }
        throw HttpException::notFound('Governance obligation not found.', 'governance_obligation_not_found');
    }

    /** @param array<string,mixed> $params @return array<string,mixed> */
    public function listObligations(AuthContextDTO $ctx, array $params = []): array
    {
        $tenantId = $ctx->tenant->id;
        $canViewAll = $this->canView($ctx) || $this->canManageRisk($ctx);
        if (!$canViewAll && !$this->canRespond($ctx)) {
            throw HttpException::forbidden('You do not have permission to view governance obligations.');
        }
        $frameworkFilter = trim((string) ($params['frameworkId'] ?? ''));
        $serviceFilter = trim((string) ($params['serviceId'] ?? ''));
        $search = mb_strtolower(trim((string) ($params['search'] ?? '')));
        $activeFilter = array_key_exists('active', $params) ? Input::bool($params['active'], true) : null;
        $rows = [];
        foreach ($this->mergedObligationRows($tenantId, false) as $row) {
            if (!$canViewAll && (string) ($row['evidenceOwnerId'] ?? '') !== $ctx->user->id) {
                continue;
            }
            if ($frameworkFilter !== '' && ($row['frameworkId'] ?? '') !== $frameworkFilter) {
                continue;
            }
            if ($serviceFilter !== '' && !empty($row['serviceIds']) && !in_array($serviceFilter, $row['serviceIds'], true)) {
                continue;
            }
            if ($activeFilter !== null && (bool) ($row['active'] ?? true) !== $activeFilter) {
                continue;
            }
            if ($search !== '') {
                $haystack = mb_strtolower(implode(' ', [(string) ($row['title'] ?? ''), (string) ($row['reference'] ?? ''), (string) ($row['regulator'] ?? ''), (string) ($row['frameworkLabel'] ?? ''), (string) ($row['evidence'] ?? '')]));
                if (!str_contains($haystack, $search)) {
                    continue;
                }
            }
            $rows[] = $row;
        }
        $rows = array_map(function (array $row) use ($ctx): array {
            $row['access'] = $this->authorization()->accessMap($ctx, 'governance_compliance_obligation', GovernancePolicies::obligationObject($row));
            return $row;
        }, $rows);
        return ['items' => array_values($rows), 'total' => count($rows), 'permissions' => $this->permissionPayload($ctx), 'access' => $this->accessPayload($ctx)];
    }

    /** @param array<string,mixed> $input @return array<string,mixed> */
    public function createObligation(AuthContextDTO $ctx, array $input): array
    {
        $this->requireManageRisk($ctx);
        $tenantId = $ctx->tenant->id;
        [$clean] = $this->validateObligationInput($tenantId, $input, null);
        $id = Ids::new('gob');
        $now = Dates::now();
        $row = $clean + [
            'id' => $id, 'tenantId' => $tenantId, 'source' => 'tenant',
            'createdBy' => $ctx->user->id, 'createdByName' => $ctx->user->name,
            'updatedBy' => $ctx->user->id, 'updatedByName' => $ctx->user->name,
            'createdAt' => $now, 'updatedAt' => $now,
            'evidenceStatus' => 'pending', 'evidenceNotes' => '',
            'lastAcknowledgedAt' => null, 'lastAcknowledgedBy' => null, 'lastAcknowledgedByName' => null,
        ];
        $this->saveObligationRow($tenantId, $row);
        $this->appendAudit($tenantId, $ctx->user->id, $ctx->user->name, 'obligation_created', 'obligation', $id, [
            'title' => $clean['title'], 'frameworkId' => $clean['frameworkId'], 'clocks' => count($clean['notificationClocks']),
        ]);
        return ['obligation' => $this->findObligationRow($tenantId, $id), 'obligations' => $this->mergedObligationRows($tenantId)];
    }

    /** @param array<string,mixed> $input @return array<string,mixed> */
    public function updateObligation(AuthContextDTO $ctx, string $id, array $input): array
    {
        $this->requireManageRisk($ctx);
        $tenantId = $ctx->tenant->id;
        $existingMerged = $this->findObligationRow($tenantId, $id);
        [$clean] = $this->validateObligationInput($tenantId, $input, $existingMerged);
        $existingRow = $this->tenantObligationMap($tenantId)[$id] ?? null;
        $now = Dates::now();
        $row = $clean + [
            'id' => $id, 'tenantId' => $tenantId, 'source' => 'tenant',
            'createdBy' => $existingRow['createdBy'] ?? $ctx->user->id,
            'createdByName' => $existingRow['createdByName'] ?? $ctx->user->name,
            'updatedBy' => $ctx->user->id, 'updatedByName' => $ctx->user->name,
            'createdAt' => $existingRow['createdAt'] ?? $now, 'updatedAt' => $now,
            'evidenceStatus' => $existingRow['evidenceStatus'] ?? ($existingMerged['evidenceStatus'] ?? 'pending'),
            'evidenceNotes' => $existingRow['evidenceNotes'] ?? ($existingMerged['evidenceNotes'] ?? ''),
            'lastAcknowledgedAt' => $existingRow['lastAcknowledgedAt'] ?? ($existingMerged['lastAcknowledgedAt'] ?? null),
            'lastAcknowledgedBy' => $existingRow['lastAcknowledgedBy'] ?? ($existingMerged['lastAcknowledgedBy'] ?? null),
            'lastAcknowledgedByName' => $existingRow['lastAcknowledgedByName'] ?? ($existingMerged['lastAcknowledgedByName'] ?? null),
        ];
        $this->saveObligationRow($tenantId, $row);
        $this->appendAudit($tenantId, $ctx->user->id, $ctx->user->name, 'obligation_updated', 'obligation', $id, [
            'title' => $clean['title'], 'frameworkId' => $clean['frameworkId'], 'clocks' => count($clean['notificationClocks']),
            'builtInOverride' => (bool) ($existingMerged['builtIn'] ?? false),
        ]);
        return ['obligation' => $this->findObligationRow($tenantId, $id), 'obligations' => $this->mergedObligationRows($tenantId)];
    }

    /** @return array<string,mixed> */
    public function deleteObligation(AuthContextDTO $ctx, string $id): array
    {
        $this->requireManageRisk($ctx);
        $tenantId = $ctx->tenant->id;
        $baselineIds = array_map(static fn (array $row): string => (string) $row['id'], $this->baselineObligations());
        $hasBaseline = in_array($id, $baselineIds, true);
        $stored = $this->tenantObligationMap($tenantId)[$id] ?? null;
        if (!$hasBaseline && $stored === null) {
            throw HttpException::notFound('Governance obligation not found.', 'governance_obligation_not_found');
        }
        $this->deleteObligationRow($tenantId, $id);
        $this->appendAudit($tenantId, $ctx->user->id, $ctx->user->name, $hasBaseline ? 'obligation_reset' : 'obligation_deleted', 'obligation', $id, []);
        return [
            'deleted' => !$hasBaseline,
            'reset' => $hasBaseline,
            'obligation' => $hasBaseline ? $this->findObligationRow($tenantId, $id) : null,
            'obligations' => $this->mergedObligationRows($tenantId),
        ];
    }

    /** @param array<string,mixed> $input @return array<string,mixed> */
    public function acknowledgeObligation(AuthContextDTO $ctx, string $id, array $input): array
    {
        $tenantId = $ctx->tenant->id;
        $existingMerged = $this->findObligationRow($tenantId, $id);
        if (!$this->authorization()->can($ctx, 'governance_compliance_obligation', 'acknowledge', GovernancePolicies::obligationObject($existingMerged))) {
            throw HttpException::forbidden('Only the assigned evidence owner or a risk/governance manager can update obligation evidence.');
        }
        $statuses = $this->optionIds($tenantId, 'obligationEvidenceStatuses', ['pending', 'in_progress', 'provided', 'verified', 'rejected', 'not_applicable']);
        $status = trim((string) ($input['evidenceStatus'] ?? ($existingMerged['evidenceStatus'] ?? 'pending')));
        if (!isset($statuses[$status])) {
            throw HttpException::validation(['evidenceStatus' => 'Select a valid obligation evidence status.']);
        }
        $notes = trim((string) ($input['evidenceNotes'] ?? ($existingMerged['evidenceNotes'] ?? '')));
        if (mb_strlen($notes) > 2000) {
            throw HttpException::validation(['evidenceNotes' => 'Evidence notes must be 2000 characters or fewer.']);
        }
        [$clean] = $this->validateObligationInput($tenantId, [], $existingMerged);
        $existingRow = $this->tenantObligationMap($tenantId)[$id] ?? null;
        $now = Dates::now();
        $row = $clean + [
            'id' => $id, 'tenantId' => $tenantId, 'source' => 'tenant',
            'createdBy' => $existingRow['createdBy'] ?? $ctx->user->id,
            'createdByName' => $existingRow['createdByName'] ?? $ctx->user->name,
            'updatedBy' => $ctx->user->id, 'updatedByName' => $ctx->user->name,
            'createdAt' => $existingRow['createdAt'] ?? $now, 'updatedAt' => $now,
            'evidenceStatus' => $status, 'evidenceNotes' => $notes,
            'lastAcknowledgedAt' => $now, 'lastAcknowledgedBy' => $ctx->user->id, 'lastAcknowledgedByName' => $ctx->user->name,
        ];
        $this->saveObligationRow($tenantId, $row);
        $this->appendAudit($tenantId, $ctx->user->id, $ctx->user->name, 'obligation_evidence_acknowledged', 'obligation', $id, [
            'evidenceStatus' => $status, 'evidenceOwnerId' => $existingMerged['evidenceOwnerId'] ?? null,
        ]);
        return ['obligation' => $this->findObligationRow($tenantId, $id), 'obligations' => $this->listObligations($ctx)['items'] ?? []];
    }

    /** @param array<string,mixed> $params @return array<string,mixed> */
    public function obligationClockPlan(AuthContextDTO $ctx, string $id, array $params = []): array
    {
        $this->requireView($ctx);
        $tenantId = $ctx->tenant->id;
        $row = $this->findObligationRow($tenantId, $id);
        $detectedRaw = trim((string) ($params['detectedAt'] ?? $params['detected_at'] ?? ''));
        if ($detectedRaw === '') {
            $detectedRaw = Dates::now();
        }
        $ts = strtotime($detectedRaw);
        if ($ts === false) {
            throw HttpException::validation(['detectedAt' => 'Enter a valid detection timestamp.']);
        }
        $detectedAt = gmdate('Y-m-d\TH:i:s\Z', $ts);
        $nowTs = time();
        $clocks = [];
        foreach ((is_array($row['notificationClocks'] ?? null) ? $row['notificationClocks'] : []) as $clock) {
            if (!is_array($clock)) {
                continue;
            }
            $hours = max(1, (int) ($clock['hours'] ?? 1));
            $dueTs = $ts + $hours * 3600;
            $clocks[] = [
                'id' => (string) ($clock['id'] ?? ''),
                'stage' => (string) ($clock['stage'] ?? 'custom'),
                'label' => (string) ($clock['label'] ?? ''),
                'hours' => $hours,
                'anchor' => (string) ($clock['anchor'] ?? 'awareness'),
                'recipient' => (string) ($clock['recipient'] ?? ''),
                'notes' => (string) ($clock['notes'] ?? ''),
                'dueAt' => gmdate('Y-m-d\TH:i:s\Z', $dueTs),
                'overdue' => $dueTs < $nowTs,
            ];
        }
        return [
            'obligation' => [
                'id' => $row['id'], 'title' => $row['title'], 'reference' => $row['reference'],
                'frameworkId' => $row['frameworkId'], 'frameworkLabel' => $row['frameworkLabel'],
                'regulator' => $row['regulator'], 'recurrence' => $row['recurrence'],
                'serviceIds' => $row['serviceIds'], 'active' => $row['active'],
            ],
            'detectedAt' => $detectedAt,
            'clocks' => $clocks,
            'permissions' => $this->permissionPayload($ctx),
            'access' => $this->accessPayload($ctx),
        ];
    }

    /** @return array<int,array<string,mixed>> */
    public function exportObligationsForTenant(string $tenantId): array
    {
        $out = [];
        foreach (array_values($this->tenantObligationMap($tenantId)) as $row) {
            $copy = $row;
            unset($copy['tenantId']);
            $out[] = $copy;
        }
        return $out;
    }

    /** @param array<int,array<string,mixed>> $rows @return int */
    public function importObligations(string $tenantId, array $rows, bool $dry = false): int
    {
        $baselineById = [];
        foreach ($this->baselineObligations() as $row) {
            $baselineById[(string) $row['id']] = $row;
        }
        $count = 0;
        foreach ($rows as $raw) {
            if (!is_array($raw)) {
                continue;
            }
            $id = trim((string) ($raw['id'] ?? ''));
            if ($id === '') {
                continue;
            }
            $baseline = $baselineById[$id] ?? null;
            if ($baseline === null && preg_match('/^[A-Za-z0-9_-]{2,100}$/', $id) !== 1) {
                continue;
            }
            try {
                [$clean] = $this->validateObligationInput($tenantId, $raw, $baseline, !$dry);
            } catch (HttpException) {
                continue;
            }
            $count++;
            if ($dry) {
                continue;
            }
            $now = Dates::now();
            $row = $clean + [
                'id' => $id, 'tenantId' => $tenantId, 'source' => 'tenant',
                'createdBy' => (string) ($raw['createdBy'] ?? 'import'),
                'createdByName' => (string) ($raw['createdByName'] ?? 'Tenant import'),
                'updatedBy' => 'import', 'updatedByName' => 'Tenant import',
                'createdAt' => (string) ($raw['createdAt'] ?? $now), 'updatedAt' => $now,
            ];
            $this->saveObligationRow($tenantId, $row);
        }
        return $count;
    }

    /** @return array<int, array<string, mixed>> */
    private function customTemplates(string $tenantId): array
    {
        if (!$this->store->tenantFileExists($tenantId, self::TEMPLATE_FILE)) {
            return [];
        }
        $doc = $this->store->readTenant($tenantId, self::TEMPLATE_FILE, self::ITEM_DOC);
        $rows = [];
        foreach (($doc['items'] ?? []) as $row) {
            if (is_array($row) && ($row['tenantId'] ?? null) === $tenantId && isset($row['id'], $row['version'])) {
                $rows[] = $row;
            }
        }
        return $rows;
    }

    /** @return array<int, array<string, mixed>> */
    private function builtInTemplates(): array
    {
        $out = [];
        foreach (($this->governanceConfig()['templates'] ?? []) as $row) {
            if (!is_array($row) || !isset($row['id'])) {
                continue;
            }
            $row['version'] = max(1, (int) ($row['version'] ?? 1));
            $row['builtIn'] = true;
            $row['status'] = 'published';
            $out[] = $row;
        }
        return $out;
    }

    /** @return array<int, array<string, mixed>> */
    public function templates(AuthContextDTO $ctx, array $params = []): array
    {
        $tenantId = $ctx->tenant->id;
        $all = $this->builtInTemplates();
        $byId = [];
        foreach ($this->customTemplates($tenantId) as $row) {
            $id = (string) ($row['id'] ?? '');
            $version = (int) ($row['version'] ?? 1);
            if ($id === '') {
                continue;
            }
            if (!isset($byId[$id]) || $version > (int) ($byId[$id]['version'] ?? 0)) {
                $byId[$id] = $row + ['builtIn' => false];
            }
        }
        foreach ($byId as $row) {
            $all[] = $row;
        }
        $templates = [];
        $frameworkMap = [];
        foreach ($this->frameworks($tenantId) as $framework) {
            $frameworkMap[(string) $framework['id']] = $framework;
        }
        $frameworkFilter = trim((string) ($params['frameworkId'] ?? ''));
        foreach ($all as $row) {
            $frameworkId = (string) ($row['frameworkId'] ?? '');
            $framework = $frameworkMap[$frameworkId] ?? null;
            $active = $framework !== null && ($framework['active'] ?? false);
            if ($frameworkFilter !== '' && $frameworkId !== $frameworkFilter) {
                continue;
            }
            $row['frameworkLabel'] = (string) ($framework['label'] ?? $frameworkId);
            $row['frameworkVersion'] = (string) ($framework['version'] ?? '');
            $row['frameworkActive'] = $active;
            $row['frameworkOptional'] = (bool) ($framework['optional'] ?? false);
            $row['questionCount'] = $this->questionCount($row);
            $row['sectionCount'] = count(is_array($row['sections'] ?? null) ? $row['sections'] : []);
            $templates[] = $row;
        }
        usort($templates, static fn (array $a, array $b): int => strcmp((string) ($a['frameworkId'] ?? ''), (string) ($b['frameworkId'] ?? '')) ?: strnatcasecmp((string) ($a['title'] ?? ''), (string) ($b['title'] ?? '')));
        return $templates;
    }

    /** @return array<int, array<string, mixed>> */
    public function templateVersions(AuthContextDTO $ctx, string $templateId): array
    {
        $tenantId = $ctx->tenant->id;
        $out = [];
        foreach ($this->builtInTemplates() as $row) {
            if ((string) ($row['id'] ?? '') === $templateId) {
                $out[] = $row;
            }
        }
        foreach ($this->customTemplates($tenantId) as $row) {
            if ((string) ($row['id'] ?? '') === $templateId) {
                $out[] = $row + ['builtIn' => false];
            }
        }
        usort($out, static fn (array $a, array $b): int => (int) ($b['version'] ?? 0) <=> (int) ($a['version'] ?? 0));
        return $out;
    }

    /** @return array<string, mixed>|null */
    public function templateDefinition(string $tenantId, string $templateId, ?int $version = null): ?array
    {
        $candidates = [];
        foreach ($this->builtInTemplates() as $row) {
            if ((string) ($row['id'] ?? '') === $templateId) {
                $candidates[] = $row;
            }
        }
        foreach ($this->customTemplates($tenantId) as $row) {
            if ((string) ($row['id'] ?? '') === $templateId) {
                $candidates[] = $row + ['builtIn' => false];
            }
        }
        if ($candidates === []) {
            return null;
        }
        if ($version !== null) {
            foreach ($candidates as $row) {
                if ((int) ($row['version'] ?? 0) === $version) {
                    return $this->normalizeTemplate($row);
                }
            }
            return null;
        }
        usort($candidates, static fn (array $a, array $b): int => (int) ($b['version'] ?? 0) <=> (int) ($a['version'] ?? 0));
        return $this->normalizeTemplate($candidates[0]);
    }

    /** @param array<string,mixed> $input @return array<string,mixed> */
    public function createTemplate(AuthContextDTO $ctx, array $input): array
    {
        $this->requireManage($ctx);
        $clean = $this->validateTemplateInput($ctx->tenant->id, $input, null);
        $tenantId = $ctx->tenant->id;
        $id = Ids::new('ctpl');
        $now = Dates::now();
        $row = $clean + [
            'id' => $id,
            'version' => 1,
            'tenantId' => $tenantId,
            'status' => 'published',
            'createdBy' => $ctx->user->id,
            'createdByName' => $ctx->user->name,
            'createdAt' => $now,
            'updatedAt' => $now,
        ];
        $this->saveTemplateRow($row);
        $this->appendAudit($tenantId, $ctx->user->id, $ctx->user->name, 'template_created', 'template', $id, ['version' => 1, 'frameworkId' => $row['frameworkId']]);
        return ['template' => $this->normalizeTemplate($row + ['builtIn' => false])];
    }

    /** @param array<string,mixed> $input @return array<string,mixed> */
    public function createTemplateVersion(AuthContextDTO $ctx, string $templateId, array $input): array
    {
        $this->requireManage($ctx);
        $tenantId = $ctx->tenant->id;
        $versions = [];
        foreach ($this->customTemplates($tenantId) as $row) {
            if ((string) ($row['id'] ?? '') === $templateId) {
                $versions[] = $row;
            }
        }
        if ($versions === []) {
            if ($this->templateDefinition($tenantId, $templateId) !== null) {
                throw HttpException::conflict('Built-in governance templates are versioned through configuration; create a custom template to tailor it.', 'governance_template_builtin');
            }
            throw HttpException::notFound('Governance assessment template not found.', 'governance_template_not_found');
        }
        usort($versions, static fn (array $a, array $b): int => (int) ($b['version'] ?? 0) <=> (int) ($a['version'] ?? 0));
        $latest = $versions[0];
        $maxVersion = 0;
        foreach ($versions as $row) {
            $maxVersion = max($maxVersion, (int) ($row['version'] ?? 0));
        }
        $merged = array_merge($latest, $input);
        $clean = $this->validateTemplateInput($tenantId, $merged, $latest);
        $now = Dates::now();
        $row = $clean + [
            'id' => $templateId,
            'version' => $maxVersion + 1,
            'tenantId' => $tenantId,
            'status' => 'published',
            'createdBy' => $ctx->user->id,
            'createdByName' => $ctx->user->name,
            'createdAt' => $now,
            'updatedAt' => $now,
        ];
        $this->saveTemplateRow($row);
        $this->appendAudit($tenantId, $ctx->user->id, $ctx->user->name, 'template_version_created', 'template', $templateId, ['version' => $row['version']]);
        return ['template' => $this->normalizeTemplate($row + ['builtIn' => false])];
    }

    /** @param array<string,mixed> $input @param array<string,mixed>|null $existing @return array<string,mixed> */
    private function validateTemplateInput(string $tenantId, array $input, ?array $existing): array
    {
        $errors = [];
        $frameworkId = trim((string) ($input['frameworkId'] ?? ''));
        $frameworkIds = array_map(static fn (array $f): string => (string) $f['id'], $this->governanceConfig()['frameworks'] ?? []);
        if ($frameworkId === '' || !in_array($frameworkId, $frameworkIds, true)) {
            $errors['frameworkId'] = 'Select a valid governance framework.';
        }
        $title = trim((string) ($input['title'] ?? ''));
        if (mb_strlen($title) < 2 || mb_strlen($title) > 200) {
            $errors['title'] = 'Template title must be between 2 and 200 characters.';
        }
        $description = trim((string) ($input['description'] ?? ''));
        if (mb_strlen($description) > 2000) {
            $errors['description'] = 'Template description must be 2000 characters or fewer.';
        }
        $type = trim((string) ($input['type'] ?? 'control_self_assessment'));
        $types = array_keys($this->optionIds($tenantId, 'templateTypes', ['screening', 'impact_assessment', 'risk_assessment', 'control_self_assessment', 'third_party', 'maturity_review', 'attestation']));
        if (!in_array($type, $types, true)) {
            $errors['type'] = 'Select a valid assessment type.';
        }
        $scopeTypes = is_array($input['scopeTypes'] ?? null) ? array_values(array_filter(array_map('strval', $input['scopeTypes']))) : ['service', 'tenant'];
        if ($scopeTypes === []) {
            $scopeTypes = ['tenant'];
        }
        $allowedScopes = array_keys($this->optionIds($tenantId, 'subjectTypes', ['tenant', 'service', 'asset', 'application', 'customer', 'contract', 'supplier', 'project', 'practice', 'custom']));
        foreach ($scopeTypes as $scopeType) {
            if (!in_array($scopeType, $allowedScopes, true)) {
                $errors['scopeTypes'] = 'Scope types must use configured subject types.';
                break;
            }
        }
        $months = Input::int($input['defaultIntervalMonths'] ?? 12);
        if ($months === null || $months < 1 || $months > 120) {
            $errors['defaultIntervalMonths'] = 'Default interval must be between 1 and 120 months.';
        }
        $riskScale = Input::int($input['riskScale'] ?? 5);
        if ($riskScale === null || $riskScale < 2 || $riskScale > 10) {
            $errors['riskScale'] = 'Risk scale must be between 2 and 10.';
        }
        $threshold = Input::int($input['riskBoardThreshold'] ?? 16);
        if ($threshold === null || $threshold < 1 || $threshold > 100) {
            $errors['riskBoardThreshold'] = 'Board risk threshold must be between 1 and 100.';
        }
        $sections = is_array($input['sections'] ?? null) ? $input['sections'] : [];
        if ($sections === []) {
            $errors['sections'] = 'Provide at least one assessment section.';
        }
        $cleanSections = [];
        $questionIds = [];
        $seenSectionIds = [];
        $questionTypes = array_keys($this->optionIds($tenantId, 'questionTypes', ['boolean', 'single_select', 'multi_select', 'text', 'textarea', 'rich_text', 'date', 'number', 'rating', 'risk', 'control_status', 'owner', 'service', 'evidence_link', 'follow_up']));
        $questionTypes[] = 'control_status';
        foreach ($sections as $sIndex => $section) {
            if (!is_array($section)) {
                $errors['sections'] = 'Each section must be an object.';
                continue;
            }
            $sId = trim((string) ($section['id'] ?? ''));
            if ($sId === '' || preg_match('/^[a-zA-Z][a-zA-Z0-9_-]{0,60}$/', $sId) !== 1) {
                $sId = 'section_' . ($sIndex + 1);
            }
            if (isset($seenSectionIds[$sId])) {
                $errors['sections'] = 'Section ids must be unique.';
            }
            $seenSectionIds[$sId] = true;
            $sTitle = trim((string) ($section['title'] ?? ''));
            if (mb_strlen($sTitle) < 1 || mb_strlen($sTitle) > 200) {
                $errors['sections'] = 'Section titles are required (200 characters or fewer).';
            }
            $questions = is_array($section['questions'] ?? null) ? $section['questions'] : [];
            if ($questions === []) {
                $errors['sections'] = 'Sections must contain at least one question.';
            }
            $cleanQuestions = [];
            foreach ($questions as $qIndex => $question) {
                if (!is_array($question)) {
                    $errors['sections'] = 'Each question must be an object.';
                    continue;
                }
                $qId = trim((string) ($question['id'] ?? ''));
                if ($qId === '' || preg_match('/^[a-zA-Z][a-zA-Z0-9_-]{0,80}$/', $qId) !== 1) {
                    $errors['sections'] = 'Question ids must start with a letter and use letters, digits, underscores or dashes.';
                    continue;
                }
                if (isset($questionIds[$qId])) {
                    $errors['sections'] = 'Question ids must be unique: ' . $qId;
                }
                $questionIds[$qId] = true;
                $qLabel = trim((string) ($question['label'] ?? ''));
                if (mb_strlen($qLabel) < 1 || mb_strlen($qLabel) > 500) {
                    $errors['sections'] = 'Question labels are required (500 characters or fewer).';
                    continue;
                }
                $qType = trim((string) ($question['type'] ?? 'text'));
                if (!in_array($qType, $questionTypes, true)) {
                    $errors['sections'] = 'Unsupported question type: ' . $qType;
                }
                $cleanQuestion = [
                    'id' => $qId,
                    'label' => $qLabel,
                    'type' => $qType,
                    'required' => (bool) ($question['required'] ?? false),
                ];
                if (isset($question['help']) && is_string($question['help'])) {
                    $cleanQuestion['help'] = mb_substr($question['help'], 0, 500);
                }
                if (isset($question['reference']) && is_string($question['reference'])) {
                    $cleanQuestion['reference'] = mb_substr($question['reference'], 0, 80);
                }
                if (isset($question['options']) && is_array($question['options'])) {
                    $cleanQuestion['options'] = array_values(array_filter(array_map('strval', $question['options'])));
                }
                foreach (['min', 'max', 'maxLength'] as $numKey) {
                    if (isset($question[$numKey]) && is_numeric($question[$numKey])) {
                        $cleanQuestion[$numKey] = (int) $question[$numKey];
                    }
                }
                $cleanQuestions[] = $cleanQuestion;
            }
            $cleanSections[] = ['id' => $sId, 'title' => $sTitle, 'questions' => $cleanQuestions];
        }
        $branchRules = [];
        foreach ((is_array($input['branchRules'] ?? null) ? $input['branchRules'] : []) as $rule) {
            if (!is_array($rule) || !isset($rule['questionId'], $rule['templateId'])) {
                continue;
            }
            $branchRules[] = [
                'questionId' => (string) $rule['questionId'],
                'equals' => $rule['equals'] ?? true,
                'templateId' => (string) $rule['templateId'],
            ];
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        return [
            'frameworkId' => $frameworkId,
            'title' => $title,
            'description' => $description,
            'type' => $type,
            'scopeTypes' => array_values(array_unique($scopeTypes)),
            'defaultIntervalMonths' => (int) $months,
            'riskScale' => (int) $riskScale,
            'riskBoardThreshold' => (int) $threshold,
            'sections' => $cleanSections,
            'branchRules' => $branchRules,
        ];
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private function normalizeTemplate(array $row): array
    {
        $row['version'] = max(1, (int) ($row['version'] ?? 1));
        $row['sections'] = is_array($row['sections'] ?? null) ? array_values($row['sections']) : [];
        $row['scopeTypes'] = is_array($row['scopeTypes'] ?? null) ? array_values($row['scopeTypes']) : [];
        $row['branchRules'] = is_array($row['branchRules'] ?? null) ? array_values($row['branchRules']) : [];
        $row['builtIn'] = (bool) ($row['builtIn'] ?? false);
        $row['defaultIntervalMonths'] = max(1, (int) ($row['defaultIntervalMonths'] ?? 12));
        $row['riskScale'] = max(2, (int) ($row['riskScale'] ?? 5));
        $row['riskBoardThreshold'] = max(1, (int) ($row['riskBoardThreshold'] ?? 16));
        return $row;
    }

    /** @param array<string,mixed> $template */
    private function questionCount(array $template): int
    {
        $count = 0;
        foreach ((is_array($template['sections'] ?? null) ? $template['sections'] : []) as $section) {
            if (is_array($section) && is_array($section['questions'] ?? null)) {
                $count += count($section['questions']);
            }
        }
        return $count;
    }

    /** @param array<string,mixed> $template @return array<int,array<string,mixed>> */
    private function templateQuestions(array $template): array
    {
        $out = [];
        foreach ((is_array($template['sections'] ?? null) ? $template['sections'] : []) as $section) {
            if (!is_array($section)) {
                continue;
            }
            foreach ((is_array($section['questions'] ?? null) ? $section['questions'] : []) as $question) {
                if (is_array($question) && isset($question['id'])) {
                    $question['sectionId'] = (string) ($section['id'] ?? '');
                    $question['sectionTitle'] = (string) ($section['title'] ?? '');
                    $out[] = $question;
                }
            }
        }
        return $out;
    }

    /** @param array<string,mixed> $row */
    private function saveTemplateRow(array $row): void
    {
        $tenantId = (string) $row['tenantId'];
        $id = (string) $row['id'];
        $version = (int) $row['version'];
        $this->store->mutateTenant($tenantId, self::TEMPLATE_FILE, static function (array &$doc) use ($row, $id, $version): void {
            $doc['version'] = 1;
            $doc['items'] = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            foreach ($doc['items'] as $index => $existing) {
                if (is_array($existing) && ($existing['id'] ?? '') === $id && (int) ($existing['version'] ?? 0) === $version) {
                    $doc['items'][$index] = $row;
                    return;
                }
            }
            $doc['items'][] = $row;
            if (count($doc['items']) > self::MAX_TEMPLATES * 10) {
                $doc['items'] = array_slice($doc['items'], -self::MAX_TEMPLATES * 10);
            }
        }, self::ITEM_DOC);
    }

    /** @return array<int, array<string, mixed>> */
    public function allAssessments(string $tenantId): array
    {
        return $this->tenantItems($tenantId, self::ASSESSMENT_FILE);
    }

    /** @return array<int, array<string, mixed>> */
    public function allFindings(string $tenantId): array
    {
        return $this->tenantItems($tenantId, self::FINDING_FILE);
    }

    /** @return array<int, array<string, mixed>> */
    public function allSchedules(string $tenantId): array
    {
        return $this->tenantItems($tenantId, self::SCHEDULE_FILE);
    }

    /** @return array<int, array<string, mixed>> */
    public function auditLogRows(string $tenantId): array
    {
        return $this->tenantItems($tenantId, self::AUDIT_FILE);
    }

    /** @return array<int, array<string, mixed>> */
    private function tenantItems(string $tenantId, string $file): array
    {
        if (!$this->store->tenantFileExists($tenantId, $file)) {
            return [];
        }
        $doc = $this->store->readTenant($tenantId, $file, self::ITEM_DOC);
        $out = [];
        foreach (($doc['items'] ?? []) as $row) {
            if (is_array($row) && ($row['tenantId'] ?? $tenantId) === $tenantId) {
                $out[] = $row;
            }
        }
        return $out;
    }

    /** @param array<int,array<string,mixed>> $rows */
    private function saveTenantItems(string $tenantId, string $file, array $rows, int $max): void
    {
        $rows = array_values($rows);
        if (count($rows) > $max) {
            $rows = array_slice($rows, -$max);
        }
        $this->store->mutateTenant($tenantId, $file, static function (array &$doc) use ($rows): void {
            $doc['version'] = 1;
            $doc['items'] = $rows;
        }, self::ITEM_DOC);
    }

    /** @param array<string,mixed> $row */
    private function upsertTenantItem(string $tenantId, string $file, array $row, int $max): void
    {
        $id = (string) ($row['id'] ?? '');
        $this->store->mutateTenant($tenantId, $file, static function (array &$doc) use ($row, $id, $max): void {
            $doc['version'] = 1;
            $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            foreach ($items as $index => $existing) {
                if (is_array($existing) && (string) ($existing['id'] ?? '') === $id) {
                    $items[$index] = $row;
                    if (count($items) > $max) {
                        $items = array_slice($items, -$max);
                    }
                    $doc['items'] = array_values($items);
                    return;
                }
            }
            $items[] = $row;
            if (count($items) > $max) {
                $items = array_slice($items, -$max);
            }
            $doc['items'] = array_values($items);
        }, self::ITEM_DOC);
    }

    private function deleteTenantItem(string $tenantId, string $file, string $id): void
    {
        $this->store->mutateTenant($tenantId, $file, static function (array &$doc) use ($id): void {
            $doc['items'] = array_values(array_filter(
                is_array($doc['items'] ?? null) ? $doc['items'] : [],
                static fn (mixed $row): bool => !(is_array($row) && (string) ($row['id'] ?? '') === $id)
            ));
        }, self::ITEM_DOC);
    }

    /** @param array<string,mixed> $details */
    private function appendAudit(string $tenantId, string $actorId, string $actorName, string $action, string $entityType, string $entityId, array $details = []): void
    {
        $row = [
            'id' => Ids::new('gau'),
            'tenantId' => $tenantId,
            'at' => Dates::now(),
            'action' => $action,
            'entityType' => $entityType,
            'entityId' => $entityId,
            'actorId' => $actorId,
            'actorName' => $actorName,
            'details' => $details,
        ];
        $this->upsertTenantItem($tenantId, self::AUDIT_FILE, $row, self::MAX_AUDIT);
    }

    /** @return array<string,mixed> */
    public function overview(AuthContextDTO $ctx): array
    {
        $tenantId = $ctx->tenant->id;
        $canViewCatalogue = $this->canView($ctx);
        $frameworks = $canViewCatalogue ? $this->frameworks($tenantId) : [];
        $templates = $canViewCatalogue ? $this->templates($ctx) : [];
        $assessments = $this->listAssessments($ctx, ['limit' => 500]);
        $findings = $this->listFindings($ctx, ['limit' => 500]);
        $schedules = $canViewCatalogue ? $this->schedulesPayload($ctx, $this->allSchedules($tenantId)) : [];
        $canGovernance = $this->canView($ctx);
        $counts = ['total' => 0, 'overdue' => 0];
        foreach (self::STATUSES as $status) {
            $counts[$status] = 0;
        }
        foreach ($assessments['items'] as $row) {
            $counts['total']++;
            $status = (string) ($row['status'] ?? 'draft');
            $counts[$status] = ($counts[$status] ?? 0) + 1;
            if (!empty($row['overdue'])) {
                $counts['overdue']++;
            }
        }
        $myAssessments = array_values(array_filter($assessments['items'], static fn (array $a): bool => !empty($a['mine']) && in_array((string) ($a['status'] ?? ''), ['draft', 'submitted', 'changes_requested', 'in_review'], true)));
        $reviewQueue = $this->canReview($ctx) || $this->canApprove($ctx)
            ? array_values(array_filter($assessments['items'], static fn (array $a): bool => in_array((string) ($a['status'] ?? ''), ['submitted', 'in_review'], true)))
            : [];
        $findingCounts = ['open' => 0, 'overdue' => 0, 'pending_board' => 0];
        foreach ($findings['items'] as $finding) {
            if (!in_array((string) ($finding['status'] ?? ''), ['closed', 'accepted'], true)) {
                $findingCounts['open']++;
            }
            if (!empty($finding['overdue'])) {
                $findingCounts['overdue']++;
            }
            if (($finding['status'] ?? '') === 'pending_board_approval') {
                $findingCounts['pending_board']++;
            }
        }
        if ($canViewCatalogue) {
            $obligations = $this->mergedObligationRows($tenantId);
        } elseif ($this->canRespond($ctx)) {
            $obligations = array_values(array_filter($this->mergedObligationRows($tenantId, false), static fn (array $row): bool => (string) ($row['evidenceOwnerId'] ?? '') === $ctx->user->id));
        } else {
            $obligations = [];
        }
        $obligations = array_map(function (array $row) use ($ctx): array {
            $row['access'] = $this->authorization()->accessMap($ctx, 'governance_compliance_obligation', GovernancePolicies::obligationObject($row));
            return $row;
        }, $obligations);
        $obligationCounts = ['total' => count($obligations), 'active' => 0, 'withClocks' => 0];
        foreach ($obligations as $obligation) {
            if ($obligation['active'] ?? true) {
                $obligationCounts['active']++;
            }
            if (!empty($obligation['notificationClocks'])) {
                $obligationCounts['withClocks']++;
            }
        }
        return [
            'frameworks' => $frameworks,
            'mappings' => $canViewCatalogue ? $this->mappings($tenantId) : [],
            'templates' => $templates,
            'obligations' => $obligations,
            'obligationCounts' => $obligationCounts,
            'settings' => $canViewCatalogue ? $this->settings($tenantId) : ['enabledOptionalFrameworks' => [], 'updatedAt' => null, 'updatedByName' => null],
            'assessments' => $assessments,
            'myAssessments' => array_slice($myAssessments, 0, 20),
            'reviewQueue' => array_slice($reviewQueue, 0, 20),
            'findings' => $findings,
            'schedules' => $schedules,
            'schedulePresets' => $canViewCatalogue ? $this->schedulePresets($tenantId) : [],
            'counts' => $counts,
            'findingCounts' => $findingCounts,
            'serviceDossiers' => $this->serviceDossiers($ctx),
            'permissions' => $this->permissionPayload($ctx),
            'access' => $this->accessPayload($ctx),
            'statuses' => $this->governanceConfig()['assessmentStatuses'] ?? [],
            'subjectTypes' => $this->optionRows($tenantId, 'subjectTypes', ['tenant', 'service', 'asset', 'application', 'customer', 'contract', 'supplier', 'project', 'practice', 'custom']),
            'intervals' => $this->optionRows($tenantId, 'intervals', ['monthly', 'quarterly', 'yearly', 'one_off', 'event_triggered', 'custom']),
            'controlStatusOptions' => array_keys($this->optionIds($tenantId, 'controlStatusOptions', ['implemented', 'partially_implemented', 'not_implemented', 'not_applicable'])),
            'riskScaleMax' => (int) ($this->governanceConfig()['assessment']['riskScaleMax'] ?? 5),
        ];
    }

    /** @return array<string,bool> */
    private function permissionPayload(AuthContextDTO $ctx): array
    {
        return [
            'canView' => $this->canView($ctx),
            'canManage' => $this->canManage($ctx),
            'canManageRisk' => $this->canManageRisk($ctx),
            'canRespond' => $this->canRespond($ctx),
            'canReview' => $this->canReview($ctx),
            'canApprove' => $this->canApprove($ctx),
            'canAudit' => $this->canAudit($ctx),
        ];
    }

    /** @param array<string,mixed> $params @return array<string,mixed> */
    public function listAssessments(AuthContextDTO $ctx, array $params = []): array
    {
        $tenantId = $ctx->tenant->id;
        $now = Dates::now();
        $userId = $ctx->user->id;
        $statusFilter = trim((string) ($params['status'] ?? ''));
        $frameworkFilter = trim((string) ($params['frameworkId'] ?? ''));
        $subjectTypeFilter = trim((string) ($params['subjectType'] ?? ''));
        $subjectIdFilter = trim((string) ($params['subjectId'] ?? ''));
        $search = mb_strtolower(trim((string) ($params['search'] ?? '')));
        $onlyOverdue = Input::bool($params['overdue'] ?? false, false);
        $onlyMine = Input::bool($params['mine'] ?? false, false);
        $limit = max(1, min(500, (int) ($params['limit'] ?? 200)));
        $rows = [];
        foreach ($this->allAssessments($tenantId) as $assessment) {
            if (!$this->assessmentAccessible($ctx, $assessment)) {
                continue;
            }
            $overdue = $this->assessmentOverdue($assessment, $now);
            $mine = $this->isAssessmentRespondent($ctx, $assessment);
            if ($statusFilter !== '' && ($assessment['status'] ?? '') !== $statusFilter) {
                continue;
            }
            if ($frameworkFilter !== '' && ($assessment['frameworkId'] ?? '') !== $frameworkFilter) {
                continue;
            }
            if ($subjectTypeFilter !== '' && ($assessment['subject']['type'] ?? '') !== $subjectTypeFilter) {
                continue;
            }
            if ($subjectIdFilter !== '' && ($assessment['subject']['id'] ?? '') !== $subjectIdFilter) {
                continue;
            }
            if ($onlyOverdue && !$overdue) {
                continue;
            }
            if ($onlyMine && !$mine) {
                continue;
            }
            if ($search !== '') {
                $haystack = mb_strtolower(implode(' ', [
                    (string) ($assessment['reference'] ?? ''),
                    (string) ($assessment['title'] ?? ''),
                    (string) ($assessment['templateTitle'] ?? ''),
                    (string) ($assessment['frameworkLabel'] ?? ''),
                    (string) ($assessment['subject']['name'] ?? ''),
                    (string) ($assessment['assignedToName'] ?? ''),
                ]));
                if (!str_contains($haystack, $search)) {
                    continue;
                }
            }
            $summary = $this->assessmentSummary($assessment, $now, $mine);
            $summary['access'] = $this->assessmentAccessMap($ctx, $assessment);
            $rows[] = $summary;
        }
        usort($rows, static function (array $a, array $b): int {
            $aDue = (string) ($a['dueAt'] ?? '9999');
            $bDue = (string) ($b['dueAt'] ?? '9999');
            return strcmp($aDue, $bDue) ?: strcmp((string) ($b['updatedAt'] ?? ''), (string) ($a['updatedAt'] ?? ''));
        });
        return ['items' => array_slice($rows, 0, $limit), 'total' => count($rows), 'access' => $this->accessPayload($ctx)];
    }

    /** @param array<string,mixed> $assessment @return array<string,mixed> */
    private function assessmentSummary(array $assessment, string $now, bool $mine): array
    {
        $evidence = is_array($assessment['evidence'] ?? null) ? $assessment['evidence'] : [];
        return [
            'id' => (string) ($assessment['id'] ?? ''),
            'reference' => (string) ($assessment['reference'] ?? ''),
            'title' => (string) ($assessment['title'] ?? ''),
            'status' => (string) ($assessment['status'] ?? 'draft'),
            'frameworkId' => (string) ($assessment['frameworkId'] ?? ''),
            'frameworkLabel' => (string) ($assessment['frameworkLabel'] ?? ''),
            'frameworkVersion' => (string) ($assessment['frameworkVersion'] ?? ''),
            'templateId' => (string) ($assessment['templateId'] ?? ''),
            'templateTitle' => (string) ($assessment['templateTitle'] ?? ''),
            'templateVersion' => (int) ($assessment['templateVersion'] ?? 1),
            'subject' => $assessment['subject'] ?? [],
            'owner' => $assessment['owner'] ?? [],
            'assignedToId' => $assessment['assignedToId'] ?? null,
            'assignedToName' => $assessment['assignedToName'] ?? null,
            'createdAt' => (string) ($assessment['createdAt'] ?? ''),
            'updatedAt' => (string) ($assessment['updatedAt'] ?? ''),
            'dueAt' => $assessment['dueAt'] ?? null,
            'submittedAt' => $assessment['submittedAt'] ?? null,
            'approvedAt' => $assessment['approvedAt'] ?? null,
            'overdue' => $this->assessmentOverdue($assessment, $now),
            'mine' => $mine,
            'riskScore' => $assessment['riskScore'] ?? null,
            'riskLevel' => $assessment['riskLevel'] ?? null,
            'requiresBoardApproval' => (bool) ($assessment['requiresBoardApproval'] ?? false),
            'scheduleId' => $assessment['scheduleId'] ?? null,
            'periodKey' => $assessment['periodKey'] ?? null,
            'evidence' => [
                'drawerId' => $evidence['drawerId'] ?? null,
                'drawerKey' => $evidence['drawerKey'] ?? null,
                'drawerLink' => $evidence['drawerLink'] ?? null,
                'nodeId' => $evidence['nodeId'] ?? null,
                'revisionId' => $evidence['revisionId'] ?? null,
                'manifestId' => $evidence['manifestId'] ?? null,
                'manifestHash' => $evidence['manifestHash'] ?? null,
                'verified' => (bool) ($evidence['verified'] ?? false),
            ],
        ];
    }

    /** @param array<string,mixed> $assessment */
    private function assessmentOverdue(array $assessment, string $now): bool
    {
        if (!in_array((string) ($assessment['status'] ?? ''), ['draft', 'submitted', 'in_review', 'changes_requested'], true)) {
            return false;
        }
        $due = (string) ($assessment['dueAt'] ?? '');
        return $due !== '' && Dates::isPast($due, $now);
    }

    /** @return array<string,mixed> */
    public function createAssessment(AuthContextDTO $ctx, array $input): array
    {
        $tenantId = $ctx->tenant->id;
        $errors = [];
        $templateId = trim((string) ($input['templateId'] ?? ''));
        $version = isset($input['templateVersion']) && is_numeric($input['templateVersion']) ? (int) $input['templateVersion'] : null;
        $template = $templateId !== '' ? $this->templateDefinition($tenantId, $templateId, $version) : null;
        $createAllowed = $this->authorization()->can($ctx, 'governance_compliance_assessment', 'create', GovernancePolicies::assessmentCreateObject($template !== null ? (string) ($template['type'] ?? '') : null));
        if (!$createAllowed) {
            if (!$this->canManage($ctx)) {
                if (!$this->canManageRisk($ctx)) {
                    throw HttpException::forbidden('You do not have permission to manage governance assessments.');
                }
                throw HttpException::forbidden('Risk managers can only create risk, control or supplier assessments.');
            }
            throw HttpException::forbidden('You do not have permission to manage governance assessments.');
        }
        if ($template === null) {
            $errors['templateId'] = 'Select a valid governance assessment template.';
        } else {
            $framework = $this->framework($tenantId, (string) $template['frameworkId']);
            if ($framework === null || !($framework['active'] ?? false)) {
                $errors['templateId'] = 'The template framework is not active for this tenant.';
            }
        }
        $subjectType = trim((string) ($input['subjectType'] ?? 'tenant'));
        $subjectId = trim((string) ($input['subjectId'] ?? ''));
        $subjectNameInput = trim((string) ($input['subjectName'] ?? ''));
        $subject = null;
        if ($errors === [] || $template !== null) {
            try {
                $subject = $this->resolveSubject($ctx, $subjectType, $subjectId, $subjectNameInput);
            } catch (HttpException $e) {
                $errors = array_merge($errors, $e->details['fields'] ?? ['subjectId' => $e->getMessage()]);
            }
        }
        $assignedUserId = trim((string) ($input['assignedUserId'] ?? ''));
        $assigned = null;
        if ($assignedUserId !== '') {
            $assigned = $this->users->findById($assignedUserId);
            if ($assigned === null || $assigned->tenantId !== $tenantId || !$assigned->active) {
                $errors['assignedUserId'] = 'Select an active user from this tenant.';
            }
        } elseif ($subject !== null && ($subject['ownerId'] ?? null) !== null) {
            $assigned = $this->users->findById((string) $subject['ownerId']);
        }
        $title = trim((string) ($input['title'] ?? ''));
        if ($title === '' && $template !== null) {
            $title = (string) $template['title'] . ' - ' . (string) ($subject['name'] ?? 'Assessment');
        }
        if (mb_strlen($title) < 2 || mb_strlen($title) > 240) {
            $errors['title'] = 'Title must be between 2 and 240 characters.';
        }
        $dueAt = trim((string) ($input['dueAt'] ?? ''));
        if ($dueAt === '') {
            $dueAt = $this->addDays(Dates::now(), 30);
        } else {
            $ts = strtotime($dueAt);
            if ($ts === false) {
                $errors['dueAt'] = 'Enter a valid due date.';
            } else {
                $dueAt = gmdate('Y-m-d\TH:i:s.000\Z', $ts);
            }
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $now = Dates::now();
        $id = Ids::new('gas');
        $reference = 'GAS-' . strtoupper(substr($id, 4, 8));
        $framework = $this->framework($tenantId, (string) $template['frameworkId']);
        $assessment = [
            'id' => $id,
            'tenantId' => $tenantId,
            'reference' => $reference,
            'title' => $title,
            'status' => 'draft',
            'frameworkId' => (string) $template['frameworkId'],
            'frameworkVersion' => (string) ($framework['version'] ?? ''),
            'frameworkLabel' => (string) ($framework['label'] ?? $template['frameworkId']),
            'templateId' => (string) $template['id'],
            'templateVersion' => (int) $template['version'],
            'templateTitle' => (string) $template['title'],
            'templateType' => (string) ($template['type'] ?? 'control_self_assessment'),
            'subject' => $subject,
            'owner' => [
                'id' => $subject['ownerId'] ?? null,
                'name' => $subject['ownerName'] ?? null,
                'email' => $subject['ownerEmail'] ?? null,
            ],
            'assignedToId' => $assigned?->id,
            'assignedToName' => $assigned?->name,
            'assignedToEmail' => $assigned?->email,
            'scheduleId' => isset($input['scheduleId']) ? (string) $input['scheduleId'] : null,
            'periodKey' => isset($input['periodKey']) ? (string) $input['periodKey'] : null,
            'sourceAssessmentId' => isset($input['sourceAssessmentId']) ? (string) $input['sourceAssessmentId'] : null,
            'approvalId' => null,
            'approvalStatus' => null,
            'branchRule' => $input['branchRule'] ?? null,
            'linkedAssessmentIds' => [],
            'answers' => [],
            'riskScore' => null,
            'riskLevel' => null,
            'requiresBoardApproval' => false,
            'dueAt' => $dueAt,
            'submittedAt' => null,
            'submittedById' => null,
            'submittedByName' => null,
            'reviewedAt' => null,
            'reviewedById' => null,
            'reviewedByName' => null,
            'approvedAt' => null,
            'approvedById' => null,
            'approvedByName' => null,
            'changesRequestedAt' => null,
            'rejectedAt' => null,
            'withdrawnAt' => null,
            'evidence' => null,
            'events' => [[
                'id' => Ids::new('gae'),
                'type' => 'created',
                'at' => $now,
                'byId' => $ctx->user->id,
                'byName' => $ctx->user->name,
                'summary' => 'Assessment cycle created.',
                'meta' => ['dueAt' => $dueAt, 'assignedToId' => $assigned?->id],
            ]],
            'createdById' => $ctx->user->id,
            'createdByName' => $ctx->user->name,
            'createdAt' => $now,
            'updatedAt' => $now,
        ];
        $this->upsertTenantItem($tenantId, self::ASSESSMENT_FILE, $assessment, self::MAX_ASSESSMENTS);
        $this->appendAudit($tenantId, $ctx->user->id, $ctx->user->name, 'assessment_created', 'assessment', $id, ['reference' => $reference, 'templateId' => $template['id'], 'templateVersion' => $template['version'], 'subject' => $subject]);
        return $this->formatAssessment($ctx, $assessment);
    }

    /**
     * Create an ISO/IEC 27001:2022 draft assessment from an ISO/IEC 27001:2013
     * (or 27002:2013) assessment, carrying over control-status answers through
     * the configured 2013->2022 migration mapping pack.
     *
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function migrateAssessmentTo2022(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        $this->requireManage($ctx);
        $tenantId = $ctx->tenant->id;
        $source = $this->findAssessmentOrFail($tenantId, $id);
        $sourceTemplateId = (string) ($source['templateId'] ?? '');
        if (!in_array($sourceTemplateId, ['iso27001_controls', 'iso27001_2013_annex_a_full', 'iso27002_2013_controls'], true)) {
            throw HttpException::validation(['assessmentId' => 'Only ISO/IEC 27001:2013 or ISO/IEC 27002:2013 assessments can be migrated to the 2022 pack.']);
        }
        $targetFramework = $this->framework($tenantId, 'iso27001_2022');
        if ($targetFramework === null || !($targetFramework['active'] ?? false)) {
            throw HttpException::validation(['templateId' => 'Activate the optional ISO/IEC 27001:2022 framework pack before migrating.']);
        }
        $sourceTemplate = $this->templateDefinition($tenantId, $sourceTemplateId, (int) ($source['templateVersion'] ?? 1));
        $targetTemplate = $this->templateDefinition($tenantId, 'iso27001_2022_controls');
        if ($sourceTemplate === null || $targetTemplate === null) {
            throw HttpException::conflict('The ISO/IEC 27001 migration templates are unavailable.', 'governance_template_not_found');
        }
        $statuses = array_keys($this->optionIds($tenantId, 'controlStatusOptions', ['implemented', 'partially_implemented', 'not_implemented', 'not_applicable']));
        $sourceAnswers = is_array($source['answers'] ?? null) ? $source['answers'] : [];
        $exact = [];
        $domain = [];
        foreach ($this->templateQuestions($sourceTemplate) as $question) {
            $qid = (string) ($question['id'] ?? '');
            if ($qid === '' || !array_key_exists($qid, $sourceAnswers)) {
                continue;
            }
            $value = $sourceAnswers[$qid];
            if (!is_string($value) || !in_array($value, $statuses, true)) {
                continue;
            }
            $reference = trim((string) ($question['reference'] ?? ''));
            $reference = preg_replace('/^(?:27002:2013|ISO\/IEC\s*27002:2013)\s*/i', '', $reference) ?? $reference;
            $reference = trim($reference);
            if ($reference === '') {
                continue;
            }
            if (preg_match('/^A\.\d+\.\d+\.\d+$/', $reference) === 1) {
                $exact[$reference] = $value;
            } elseif (preg_match('/^(A\.\d+)$/', $reference, $m) === 1) {
                $domain[$m[1]] = $value;
            }
        }
        $targetByRef = [];
        foreach ($this->templateQuestions($targetTemplate) as $question) {
            $reference = trim((string) ($question['reference'] ?? ''));
            $qid = (string) ($question['id'] ?? '');
            if ($reference !== '' && $qid !== '') {
                $targetByRef[$reference] = $qid;
            }
        }
        $priority = ['not_implemented' => 4, 'partially_implemented' => 3, 'implemented' => 2, 'not_applicable' => 1];
        $mappedByQuestion = [];
        $mappingCount = 0;
        foreach ((is_array($this->governanceConfig()['mappings'] ?? null) ? $this->governanceConfig()['mappings'] : []) as $mapping) {
            if (!is_array($mapping)
                || (string) ($mapping['sourceFramework'] ?? '') !== 'iso27001'
                || (string) ($mapping['targetFramework'] ?? '') !== 'iso27001_2022') {
                continue;
            }
            $sourceRef = trim((string) ($mapping['sourceRef'] ?? ''));
            $targetRef = trim((string) ($mapping['targetRef'] ?? ''));
            if ($sourceRef === '' || !isset($targetByRef[$targetRef])) {
                continue;
            }
            $status = $exact[$sourceRef] ?? null;
            if ($status === null && preg_match('/^(A\.\d+)\./', $sourceRef, $m) === 1) {
                $status = $domain[$m[1]] ?? null;
            }
            if ($status === null) {
                continue;
            }
            $targetQuestionId = $targetByRef[$targetRef];
            if (!isset($mappedByQuestion[$targetQuestionId]) || ($priority[$status] ?? 0) > ($priority[$mappedByQuestion[$targetQuestionId]] ?? 0)) {
                $mappedByQuestion[$targetQuestionId] = $status;
            }
            $mappingCount++;
        }
        $assignedId = trim((string) ($source['assignedToId'] ?? ''));
        if ($assignedId !== '') {
            $assigned = $this->users->findById($assignedId);
            if ($assigned === null || $assigned->tenantId !== $tenantId || !$assigned->active) {
                $assignedId = '';
            }
        }
        $sourceSubject = is_array($source['subject'] ?? null) ? $source['subject'] : [];
        $title = trim((string) ($input['title'] ?? ''));
        if ($title === '') {
            $title = 'ISO/IEC 27001:2022 transition - ' . (string) ($source['reference'] ?? $id) . ' - ' . (string) ($sourceSubject['name'] ?? 'Tenant');
        }
        $created = $this->createAssessment($ctx, [
            'templateId' => 'iso27001_2022_controls',
            'subjectType' => (string) ($sourceSubject['type'] ?? 'tenant'),
            'subjectId' => (string) ($sourceSubject['id'] ?? ''),
            'subjectName' => (string) ($sourceSubject['name'] ?? ''),
            'assignedUserId' => $assignedId,
            'title' => $title,
            'dueAt' => trim((string) ($input['dueAt'] ?? '')),
            'sourceAssessmentId' => (string) $source['id'],
        ]);
        $createdId = (string) $created['id'];
        if ($mappedByQuestion !== []) {
            $this->saveAnswers($ctx, $createdId, ['answers' => $mappedByQuestion]);
        }
        $assessment = $this->findAssessmentOrFail($tenantId, $createdId);
        $assessment['migrationSource'] = [
            'assessmentId' => (string) $source['id'],
            'reference' => (string) ($source['reference'] ?? ''),
            'templateId' => $sourceTemplateId,
            'templateVersion' => (int) ($source['templateVersion'] ?? 1),
            'mappedAnswerCount' => count($mappedByQuestion),
        ];
        $this->appendAssessmentEvent($assessment, 'migrated_from_2013', $ctx, '2022 transition draft created from ' . (string) ($source['reference'] ?? $source['id']) . ' with ' . count($mappedByQuestion) . ' mapped control answer(s).', [
            'sourceAssessmentId' => (string) $source['id'], 'mappedAnswers' => count($mappedByQuestion),
        ]);
        $assessment['updatedAt'] = Dates::now();
        $this->saveAssessment($assessment);
        $this->appendAudit($tenantId, $ctx->user->id, $ctx->user->name, 'assessment_migrated_2022', 'assessment', $createdId, [
            'sourceAssessmentId' => (string) $source['id'], 'mappedAnswers' => count($mappedByQuestion),
        ]);
        $totalTargetQuestions = count($targetByRef);
        return [
            'assessment' => $this->formatAssessment($ctx, $assessment),
            'sourceAssessmentId' => (string) $source['id'],
            'mappedAnswers' => count($mappedByQuestion),
            'mappingLinks' => $mappingCount,
            'unmappedQuestions' => max(0, $totalTargetQuestions - count($mappedByQuestion)),
        ];
    }

    /** @return array{id:string,name:string,ownerId:?string,ownerName:?string,ownerEmail:?string,meta:array<string,mixed>} */
    private function resolveSubject(AuthContextDTO $ctx, string $subjectType, string $subjectId, string $subjectName = ''): array
    {
        $tenantId = $ctx->tenant->id;
        $allowed = array_keys($this->optionIds($tenantId, 'subjectTypes', ['tenant', 'service', 'asset', 'application', 'customer', 'contract', 'supplier', 'project', 'practice', 'custom']));
        if (!in_array($subjectType, $allowed, true)) {
            throw HttpException::validation(['subjectType' => 'Select a valid subject type.']);
        }
        if ($subjectType === 'tenant') {
            return [
                'id' => $tenantId,
                'type' => 'tenant',
                'name' => $ctx->tenant->name,
                'ownerId' => null,
                'ownerName' => null,
                'ownerEmail' => null,
                'meta' => ['slug' => $ctx->tenant->slug],
            ];
        }
        if (in_array($subjectType, ['service', 'asset', 'application'], true)) {
            if ($subjectId === '') {
                throw HttpException::validation(['subjectId' => match ($subjectType) {
                    'service' => 'Select a service.',
                    'application' => 'Select an application.',
                    default => 'Select a configuration item.',
                }]);
            }
            $asset = $this->assets->find($tenantId, $subjectId);
            $typeValid = $asset !== null && match ($subjectType) {
                'service' => $asset->type === 'service',
                'application' => $asset->type === 'application',
                default => true,
            };
            if (!$typeValid) {
                throw HttpException::validation(['subjectId' => match ($subjectType) {
                    'service' => 'Select an existing service in this tenant.',
                    'application' => 'Select an existing application CI in this tenant.',
                    default => 'Select an existing configuration item in this tenant.',
                }]);
            }
            $owner = $asset->ownerId !== null ? $this->users->findById($asset->ownerId) : null;
            return [
                'id' => $asset->id,
                'type' => $subjectType,
                'name' => $asset->name,
                'ownerId' => $owner?->id,
                'ownerName' => $owner?->name,
                'ownerEmail' => $owner?->email,
                'meta' => [
                    'ciNumber' => $asset->ciNumber,
                    'assetType' => $asset->type,
                    'criticality' => $asset->criticality,
                    'environment' => $asset->environment,
                    'lifecycleStatus' => $asset->lifecycleStatus,
                ],
            ];
        }
        if ($subjectType === 'customer') {
            $customer = $subjectId !== '' && $this->customers !== null ? $this->customers->find($tenantId, $subjectId) : null;
            if ($customer === null) {
                throw HttpException::validation(['subjectId' => 'Select an existing customer organisation in this tenant.']);
            }
            $owner = $customer->accountManagerId !== null ? $this->users->findById($customer->accountManagerId) : null;
            return [
                'id' => $customer->id,
                'type' => 'customer',
                'name' => $customer->name,
                'ownerId' => $owner?->id,
                'ownerName' => $owner?->name,
                'ownerEmail' => $owner?->email,
                'meta' => ['code' => $customer->code, 'status' => $customer->status],
            ];
        }
        if ($subjectType === 'contract') {
            $contract = $subjectId !== '' && $this->contracts !== null ? $this->contracts->find($tenantId, $subjectId) : null;
            if ($contract === null) {
                throw HttpException::validation(['subjectId' => 'Select an existing contract in this tenant.']);
            }
            $owner = $contract->ownerId !== null ? $this->users->findById($contract->ownerId) : null;
            return [
                'id' => $contract->id,
                'type' => 'contract',
                'name' => $contract->name !== '' ? $contract->name : $contract->reference,
                'ownerId' => $owner?->id,
                'ownerName' => $owner?->name,
                'ownerEmail' => $owner?->email,
                'meta' => [
                    'reference' => $contract->reference,
                    'status' => $contract->status,
                    'organisationId' => $contract->organisationId,
                    'startDate' => $contract->startDate,
                    'endDate' => $contract->endDate,
                ],
            ];
        }
        if ($subjectType === 'project') {
            $project = $subjectId !== '' && $this->projects !== null ? $this->projects->find($tenantId, $subjectId) : null;
            if ($project === null) {
                throw HttpException::validation(['subjectId' => 'Select an existing project in this tenant.']);
            }
            $owner = $project->leadId !== null ? $this->users->findById($project->leadId) : null;
            return [
                'id' => $project->id,
                'type' => 'project',
                'name' => $project->name,
                'ownerId' => $owner?->id,
                'ownerName' => $owner?->name,
                'ownerEmail' => $owner?->email,
                'meta' => ['key' => $project->key, 'status' => $project->status, 'projectType' => $project->type],
            ];
        }
        if ($subjectType === 'supplier') {
            $validSupplier = $subjectId !== '' && $this->lists !== null && $this->lists->isValid($tenantId, 'asset_vendors', $subjectId);
            if (!$validSupplier) {
                throw HttpException::validation(['subjectId' => 'Select an existing supplier/vendor from the configured list.']);
            }
            $label = $this->lists->labelFor($tenantId, 'asset_vendors', $subjectId);
            return [
                'id' => $subjectId,
                'type' => 'supplier',
                'name' => $label,
                'ownerId' => null,
                'ownerName' => null,
                'ownerEmail' => null,
                'meta' => ['vendorList' => 'asset_vendors'],
            ];
        }
        if ($subjectId === '' && $subjectName === '') {
            throw HttpException::validation(['subjectName' => 'Provide a subject id or name.']);
        }
        $name = $subjectName !== '' ? $subjectName : $subjectId;
        return [
            'id' => $subjectId !== '' ? $subjectId : 'custom_' . substr(hash('sha256', $name), 0, 12),
            'type' => $subjectType,
            'name' => $name,
            'ownerId' => null,
            'ownerName' => null,
            'ownerEmail' => null,
            'meta' => [],
        ];
    }

    /** @return array<string,mixed> */
    public function showAssessment(AuthContextDTO $ctx, string $id): array
    {
        $assessment = $this->findAssessmentOrFail($ctx->tenant->id, $id);
        if (!$this->assessmentAccessible($ctx, $assessment)) {
            throw HttpException::forbidden('You do not have access to this governance assessment.');
        }
        return $this->formatAssessment($ctx, $assessment);
    }

    /** @param array<string,mixed> $assessment @return array<string,mixed> */
    private function formatAssessment(AuthContextDTO $ctx, array $assessment): array
    {
        $tenantId = $ctx->tenant->id;
        $template = $this->templateDefinition($tenantId, (string) $assessment['templateId'], (int) ($assessment['templateVersion'] ?? 1));
        $now = Dates::now();
        $mine = $this->isAssessmentRespondent($ctx, $assessment);
        $editable = in_array((string) ($assessment['status'] ?? ''), ['draft', 'changes_requested'], true)
            && $this->assessmentEditableBy($ctx, $assessment);
        $summary = $this->assessmentSummary($assessment, $now, $mine);
        $summary['template'] = $template;
        $summary['answers'] = $assessment['answers'] ?? [];
        $summary['events'] = $assessment['events'] ?? [];
        $summary['linkedAssessmentIds'] = $assessment['linkedAssessmentIds'] ?? [];
        $summary['branchedFromAssessmentId'] = $assessment['sourceAssessmentId'] ?? null;
        $summary['sourceAssessmentId'] = $assessment['sourceAssessmentId'] ?? null;
        $summary['migrationSource'] = $assessment['migrationSource'] ?? null;
        $summary['approvalId'] = $assessment['approvalId'] ?? null;
        $summary['approvalStatus'] = $assessment['approvalStatus'] ?? null;
        $access = $this->assessmentAccessMap($ctx, $assessment);
        if ($editable !== $access['update']) {
            $access['update'] = $editable;
            $access['submit'] = $editable;
            $access['upload_evidence'] = $editable;
        }
        $summary['access'] = $access;
        $summary['capabilities'] = [
            'canEdit' => $editable,
            'canSubmit' => $editable,
            'canWithdraw' => $access['withdraw'],
            'canReview' => $access['review'],
            'canApprove' => $access['approve'],
            'canExtend' => $access['extend'],
            'canManageFindings' => $access['manage_findings'],
            'canMigrate2022' => $access['migrate'],
            'canManageRisk' => $this->canManageRisk($ctx),
            'requiresBoardApproval' => (bool) ($assessment['requiresBoardApproval'] ?? false),
        ];
        $summary['findings'] = array_values(array_filter(
            $this->allFindings($tenantId),
            static fn (array $f): bool => ($f['assessmentId'] ?? null) === ($assessment['id'] ?? null)
        ));
        return $summary;
    }

    /** @return array<string,mixed> */
    private function findAssessmentOrFail(string $tenantId, string $id): array
    {
        foreach ($this->allAssessments($tenantId) as $row) {
            if ((string) ($row['id'] ?? '') === $id) {
                return $row;
            }
        }
        throw HttpException::notFound('Governance assessment not found.', 'governance_assessment_not_found');
    }

    /** @param array<string,mixed> $assessment */
    private function currentSubjectOwnerId(string $tenantId, array $assessment): ?string
    {
        $subject = is_array($assessment['subject'] ?? null) ? $assessment['subject'] : [];
        if (!in_array((string) ($subject['type'] ?? ''), ['service', 'asset'], true)) {
            return null;
        }
        $asset = $this->assets->find($tenantId, (string) ($subject['id'] ?? ''));
        return $asset !== null ? $asset->ownerId : null;
    }

    /** @param array<string,mixed> $assessment @return array<string,mixed> */
    private function assessmentPolicyObject(AuthContextDTO $ctx, array $assessment): array
    {
        return GovernancePolicies::assessmentObject($assessment, $this->currentSubjectOwnerId($ctx->tenant->id, $assessment));
    }

    /** @param array<string,mixed> $assessment */
    private function isAssessmentRespondent(AuthContextDTO $ctx, array $assessment): bool
    {
        return GovernancePolicies::isAssessmentRespondent($ctx, $this->assessmentPolicyObject($ctx, $assessment));
    }

    /** @param array<string,mixed> $assessment */
    private function isSubjectOwner(AuthContextDTO $ctx, array $assessment): bool
    {
        return GovernancePolicies::isSubjectOwner($ctx, $this->assessmentPolicyObject($ctx, $assessment));
    }

    /** @param array<string,mixed> $assessment */
    private function isCurrentSubjectOwner(AuthContextDTO $ctx, array $assessment): bool
    {
        $current = $this->currentSubjectOwnerId($ctx->tenant->id, $assessment);
        return $current !== null && $current === $ctx->user->id;
    }

    /** @param array<string,mixed> $assessment */
    private function assessmentAccessible(AuthContextDTO $ctx, array $assessment): bool
    {
        return $this->authorization()->can($ctx, 'governance_compliance_assessment', 'read', $this->assessmentPolicyObject($ctx, $assessment));
    }

    /** @param array<string,mixed> $assessment */
    private function assessmentEditableBy(AuthContextDTO $ctx, array $assessment): bool
    {
        return $this->authorization()->can($ctx, 'governance_compliance_assessment', 'update', $this->assessmentPolicyObject($ctx, $assessment));
    }

    /** @param array<string,mixed> $assessment @return array<string,bool> */
    private function assessmentAccessMap(AuthContextDTO $ctx, array $assessment): array
    {
        $object = $this->assessmentPolicyObject($ctx, $assessment);
        $authorization = $this->authorization();
        $status = (string) ($assessment['status'] ?? 'draft');
        $editableStatus = in_array($status, ['draft', 'changes_requested'], true);
        $editable = $editableStatus && $authorization->can($ctx, 'governance_compliance_assessment', 'update', $object);
        $migrationFramework = $this->framework($ctx->tenant->id, 'iso27001_2022');
        $sourceTemplateId = (string) ($assessment['templateId'] ?? '');
        return [
            'read' => $authorization->can($ctx, 'governance_compliance_assessment', 'read', $object),
            'update' => $editable,
            'submit' => $editable,
            'upload_evidence' => $editable,
            'withdraw' => in_array($status, ['draft', 'submitted', 'in_review', 'changes_requested'], true)
                && $authorization->can($ctx, 'governance_compliance_assessment', 'withdraw', $object),
            'review' => in_array($status, ['submitted', 'in_review', 'changes_requested'], true)
                && $authorization->can($ctx, 'governance_compliance_assessment', 'review', $object),
            'approve' => in_array($status, ['submitted', 'in_review'], true)
                && $authorization->can($ctx, 'governance_compliance_assessment', 'approve', $object),
            'extend' => $authorization->can($ctx, 'governance_compliance_assessment', 'extend', $object),
            'assign' => $authorization->can($ctx, 'governance_compliance_assessment', 'assign', $object),
            'migrate' => $authorization->can($ctx, 'governance_compliance_assessment', 'migrate', $object)
                && ($migrationFramework['active'] ?? false)
                && in_array($sourceTemplateId, ['iso27001_controls', 'iso27001_2013_annex_a_full', 'iso27002_2013_controls'], true),
            'manage_findings' => $authorization->can($ctx, 'governance_compliance_assessment', 'manage_findings', $object),
        ];
    }

    /** @param array<string,mixed> $assessment @return array<string,mixed> */
    private function saveAssessment(array $assessment): void
    {
        $assessment['updatedAt'] = Dates::now();
        $this->upsertTenantItem((string) $assessment['tenantId'], self::ASSESSMENT_FILE, $assessment, self::MAX_ASSESSMENTS);
    }

    /** @param array<string,mixed> $assessment @param array<string,mixed> $meta */
    private function appendAssessmentEvent(array &$assessment, string $type, AuthContextDTO $ctx, string $summary, array $meta = []): void
    {
        $assessment['events'][] = [
            'id' => Ids::new('gae'),
            'type' => $type,
            'at' => Dates::now(),
            'byId' => $ctx->user->id,
            'byName' => $ctx->user->name,
            'summary' => $summary,
            'meta' => $meta,
        ];
        if (count($assessment['events']) > self::MAX_EVENTS) {
            $assessment['events'] = array_slice($assessment['events'], -self::MAX_EVENTS);
        }
    }

    /** @param array<string,mixed> $input @return array<string,mixed> */
    public function saveAnswers(AuthContextDTO $ctx, string $id, array $input): array
    {
        $tenantId = $ctx->tenant->id;
        $assessment = $this->findAssessmentOrFail($tenantId, $id);
        if (!$this->assessmentEditableBy($ctx, $assessment)) {
            throw HttpException::forbidden('You do not have permission to answer this governance assessment.');
        }
        if (!in_array((string) ($assessment['status'] ?? ''), ['draft', 'changes_requested'], true)) {
            throw HttpException::conflict('Only draft or changes-requested assessments can be edited.', 'governance_assessment_not_editable');
        }
        $template = $this->templateDefinition($tenantId, (string) $assessment['templateId'], (int) $assessment['templateVersion']);
        if ($template === null) {
            throw HttpException::conflict('The assessment template version is unavailable.', 'governance_template_not_found');
        }
        $answers = is_array($input['answers'] ?? null) ? $input['answers'] : [];
        $merged = is_array($assessment['answers'] ?? null) ? $assessment['answers'] : [];
        foreach ($answers as $key => $value) {
            $merged[(string) $key] = $value;
        }
        $validated = $this->validateAnswers($tenantId, $template, $merged, false);
        $assessment['answers'] = $validated['answers'];
        $this->appendAssessmentEvent($assessment, 'answers_saved', $ctx, 'Draft answers saved.');
        $this->saveAssessment($assessment);
        return $this->formatAssessment($ctx, $assessment);
    }

    /**
     * Normalize and validate assessment answers against the resolved template
     * version. Risk questions compute likelihood x impact; required validation
     * runs only on submission.
     *
     * @param array<string,mixed> $template
     * @param array<string,mixed> $answers
     * @return array{answers:array<string,mixed>,risks:array<int,array<string,mixed>>,riskScore:int,riskLevel:string,requiresBoardApproval:bool}
     */
    private function validateAnswers(string $tenantId, array $template, array $answers, bool $requireAll): array
    {
        $errors = [];
        $clean = [];
        $risks = [];
        $scaleMax = max(2, (int) ($template['riskScale'] ?? 5));
        $controlStatuses = array_keys($this->optionIds($tenantId, 'controlStatusOptions', ['implemented', 'partially_implemented', 'not_implemented', 'not_applicable']));
        $questions = $this->templateQuestions($template);
        foreach ($questions as $question) {
            $qid = (string) $question['id'];
            $type = (string) ($question['type'] ?? 'text');
            $required = (bool) ($question['required'] ?? false);
            $label = (string) ($question['label'] ?? $qid);
            $has = array_key_exists($qid, $answers);
            $raw = $has ? $answers[$qid] : null;
            $blank = $raw === null || $raw === '' || (is_array($raw) && $raw === []);
            if (!$blank && $type === 'follow_up' && is_array($raw)) {
                $rawStatus = trim((string) ($raw['status'] ?? 'open'));
                $blank = trim((string) ($raw['note'] ?? '')) === ''
                    && trim((string) ($raw['ownerId'] ?? '')) === ''
                    && trim((string) ($raw['dueDate'] ?? '')) === ''
                    && in_array($rawStatus, ['', 'open'], true);
            }
            if ($blank) {
                if ($required && $requireAll) {
                    $errors['answers.' . $qid] = $label . ' is required.';
                }
                continue;
            }
            if ($type === 'boolean') {
                if (is_bool($raw)) {
                    $clean[$qid] = $raw;
                } elseif (is_int($raw) || is_float($raw)) {
                    $clean[$qid] = $raw != 0;
                } elseif (is_string($raw)) {
                    $lower = strtolower(trim($raw));
                    if (in_array($lower, ['1', 'true', 'yes', 'on'], true)) {
                        $clean[$qid] = true;
                    } elseif (in_array($lower, ['0', 'false', 'no', 'off'], true)) {
                        $clean[$qid] = false;
                    } else {
                        $errors['answers.' . $qid] = $label . ' must be yes or no.';
                    }
                } else {
                    $errors['answers.' . $qid] = $label . ' must be yes or no.';
                }
            } elseif ($type === 'number' || $type === 'rating') {
                if (!is_numeric($raw)) {
                    $errors['answers.' . $qid] = $label . ' must be a number.';
                } else {
                    $num = $type === 'number' ? (str_contains((string) $raw, '.') ? (float) $raw : (int) $raw) : (int) round((float) $raw);
                    $min = isset($question['min']) ? (int) $question['min'] : 1;
                    $max = isset($question['max']) ? (int) $question['max'] : ($type === 'rating' ? $scaleMax : 1000000);
                    if ($num < $min || $num > $max) {
                        $errors['answers.' . $qid] = sprintf('%s must be between %d and %d.', $label, $min, $max);
                    } else {
                        $clean[$qid] = $num;
                    }
                }
            } elseif ($type === 'single_select' || $type === 'control_status') {
                $value = is_scalar($raw) ? trim((string) $raw) : '';
                $options = $type === 'control_status' ? $controlStatuses : array_values(array_map('strval', is_array($question['options'] ?? null) ? $question['options'] : []));
                if ($options !== [] && !in_array($value, $options, true)) {
                    $errors['answers.' . $qid] = $label . ' must be one of the configured options.';
                } else {
                    $clean[$qid] = $value;
                }
            } elseif ($type === 'multi_select') {
                if (!is_array($raw)) {
                    $errors['answers.' . $qid] = $label . ' must be a list of options.';
                } else {
                    $values = array_values(array_unique(array_filter(array_map('strval', $raw), static fn (string $v): bool => $v !== '')));
                    $options = array_values(array_map('strval', is_array($question['options'] ?? null) ? $question['options'] : []));
                    foreach ($values as $value) {
                        if ($options !== [] && !in_array($value, $options, true)) {
                            $errors['answers.' . $qid] = $label . ' contains an unsupported option.';
                            break;
                        }
                    }
                    $clean[$qid] = $values;
                }
            } elseif ($type === 'risk') {
                $likelihood = is_array($raw) ? ($raw['likelihood'] ?? null) : null;
                $impact = is_array($raw) ? ($raw['impact'] ?? null) : null;
                if (!is_numeric($likelihood) || !is_numeric($impact)) {
                    $errors['answers.' . $qid] = $label . ' requires likelihood and impact between 1 and ' . $scaleMax . '.';
                } else {
                    $l = (int) round((float) $likelihood);
                    $i = (int) round((float) $impact);
                    if ($l < 1 || $l > $scaleMax || $i < 1 || $i > $scaleMax) {
                        $errors['answers.' . $qid] = $label . ' requires likelihood and impact between 1 and ' . $scaleMax . '.';
                    } else {
                        $score = $l * $i;
                        $clean[$qid] = ['likelihood' => $l, 'impact' => $i, 'score' => $score];
                        $risks[] = ['questionId' => $qid, 'label' => $label, 'likelihood' => $l, 'impact' => $i, 'score' => $score];
                    }
                }
            } elseif ($type === 'date') {
                $value = is_scalar($raw) ? trim((string) $raw) : '';
                $ts = strtotime($value);
                if ($ts === false) {
                    $errors['answers.' . $qid] = $label . ' must be a valid date.';
                } else {
                    $clean[$qid] = gmdate('Y-m-d', $ts);
                }
            } elseif ($type === 'rich_text') {
                $value = is_scalar($raw) ? trim((string) $raw) : '';
                $max = isset($question['maxLength']) ? (int) $question['maxLength'] : 16000;
                if (mb_strlen($value) > $max) {
                    $errors['answers.' . $qid] = sprintf('%s must be %d characters or fewer.', $label, $max);
                } else {
                    $clean[$qid] = $value;
                }
            } elseif ($type === 'owner') {
                $value = is_scalar($raw) ? trim((string) $raw) : '';
                $owner = $value !== '' ? $this->users->findById($value) : null;
                if ($owner === null || $owner->tenantId !== $tenantId || !$owner->active) {
                    $errors['answers.' . $qid] = $label . ' must select an active user in this tenant.';
                } else {
                    $clean[$qid] = $owner->id;
                }
            } elseif ($type === 'service') {
                $value = is_scalar($raw) ? trim((string) $raw) : '';
                $asset = $value !== '' ? $this->assets->find($tenantId, $value) : null;
                if ($asset === null || !in_array($asset->type, ['service', 'application', 'asset'], true)) {
                    $errors['answers.' . $qid] = $label . ' must select an existing service or application in this tenant.';
                } else {
                    $clean[$qid] = $asset->id;
                }
            } elseif ($type === 'evidence_link') {
                $value = is_scalar($raw) ? trim((string) $raw) : '';
                $valid = $value !== '' && mb_strlen($value) <= 500 && (
                    str_starts_with($value, '#/drawer')
                    || str_starts_with($value, '/drawer')
                    || str_starts_with($value, '/api/drawer')
                    || str_starts_with($value, 'drawer://')
                    || preg_match('#^https?://#i', $value) === 1
                );
                if (!$valid) {
                    $errors['answers.' . $qid] = $label . ' must be a valid Drawer link or evidence URL.';
                } else {
                    $clean[$qid] = $value;
                }
            } elseif ($type === 'follow_up') {
                if (!is_array($raw)) {
                    $errors['answers.' . $qid] = $label . ' must contain a follow-up note, owner and due date.';
                } else {
                    $note = trim((string) ($raw['note'] ?? ''));
                    $followOwnerId = trim((string) ($raw['ownerId'] ?? ''));
                    $due = trim((string) ($raw['dueDate'] ?? ''));
                    $statusOptions = array_keys($this->optionIds($tenantId, 'followUpStatuses', ['open', 'in_progress', 'done']));
                    $status = trim((string) ($raw['status'] ?? 'open'));
                    $ok = true;
                    if (mb_strlen($note) > 2000) {
                        $errors['answers.' . $qid] = $label . ' follow-up note must be 2000 characters or fewer.';
                        $ok = false;
                    }
                    if ($followOwnerId !== '') {
                        $followOwner = $this->users->findById($followOwnerId);
                        if ($followOwner === null || $followOwner->tenantId !== $tenantId || !$followOwner->active) {
                            $errors['answers.' . $qid] = $label . ' follow-up owner must be an active user in this tenant.';
                            $ok = false;
                        }
                    }
                    $dueClean = null;
                    if ($due !== '') {
                        $ts = strtotime($due);
                        if ($ts === false) {
                            $errors['answers.' . $qid] = $label . ' follow-up due date must be valid.';
                            $ok = false;
                        } else {
                            $dueClean = gmdate('Y-m-d', $ts);
                        }
                    }
                    if (!in_array($status, $statusOptions, true)) {
                        $errors['answers.' . $qid] = $label . ' follow-up status is invalid.';
                        $ok = false;
                    }
                    if ($ok) {
                        $clean[$qid] = ['note' => $note, 'ownerId' => $followOwnerId !== '' ? $followOwnerId : null, 'dueDate' => $dueClean, 'status' => $status];
                    }
                }
            } else {
                $value = is_scalar($raw) ? trim((string) $raw) : '';
                $max = isset($question['maxLength']) ? (int) $question['maxLength'] : ($type === 'textarea' ? 8000 : 2000);
                if (mb_strlen($value) > $max) {
                    $errors['answers.' . $qid] = sprintf('%s must be %d characters or fewer.', $label, $max);
                } else {
                    $clean[$qid] = $value;
                }
            }
        }
        // Pairwise likelihood/impact questions (for example DPIA or ISO risk scenario).
        if (isset($clean['risk_likelihood'], $clean['risk_impact']) && is_numeric($clean['risk_likelihood']) && is_numeric($clean['risk_impact'])) {
            $l = max(1, min($scaleMax, (int) $clean['risk_likelihood']));
            $i = max(1, min($scaleMax, (int) $clean['risk_impact']));
            $risks[] = ['questionId' => 'likelihood_impact', 'label' => 'Inherent risk (likelihood x impact)', 'likelihood' => $l, 'impact' => $i, 'score' => $l * $i];
        } elseif (isset($clean['likelihood'], $clean['impact']) && is_numeric($clean['likelihood']) && is_numeric($clean['impact'])) {
            $l = max(1, min($scaleMax, (int) $clean['likelihood']));
            $i = max(1, min($scaleMax, (int) $clean['impact']));
            $risks[] = ['questionId' => 'likelihood_impact', 'label' => 'Inherent risk (likelihood x impact)', 'likelihood' => $l, 'impact' => $i, 'score' => $l * $i];
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $riskScore = 0;
        foreach ($risks as $risk) {
            $riskScore = max($riskScore, (int) $risk['score']);
        }
        $threshold = max(1, (int) ($template['riskBoardThreshold'] ?? 16));
        $level = $this->riskLevel($riskScore, $threshold);
        foreach ($risks as $index => $risk) {
            $risks[$index]['level'] = $this->riskLevel((int) $risk['score'], $threshold);
        }
        return [
            'answers' => $clean,
            'risks' => $risks,
            'riskScore' => $riskScore,
            'riskLevel' => $level,
            'requiresBoardApproval' => $riskScore >= $threshold,
        ];
    }

    private function riskLevel(int $score, int $threshold): string
    {
        if ($score <= 0) {
            return 'none';
        }
        if ($score >= $threshold) {
            return 'critical';
        }
        if ($score >= (int) ceil($threshold * 0.6)) {
            return 'high';
        }
        if ($score >= (int) ceil($threshold * 0.25)) {
            return 'medium';
        }
        return 'low';
    }

    /** @param array<string,mixed> $assessment @param array<string,mixed> $template @param array<string,mixed> $validated @return array<string,mixed> */
    private function evidenceMarkdown(array $assessment, array $template, array $validated): string
    {
        $lines = [];
        $lines[] = '# Governance assessment evidence: ' . (string) ($assessment['reference'] ?? '');
        $lines[] = '';
        $lines[] = '- **Title:** ' . (string) ($assessment['title'] ?? '');
        $lines[] = '- **Status:** submitted snapshot';
        $lines[] = '- **Framework:** ' . (string) ($assessment['frameworkLabel'] ?? '') . ' (' . (string) ($assessment['frameworkVersion'] ?? '') . ')';
        $lines[] = '- **Template:** ' . (string) ($assessment['templateTitle'] ?? '') . ' v' . (int) ($assessment['templateVersion'] ?? 1);
        $lines[] = '- **Subject:** ' . (string) ($assessment['subject']['name'] ?? '') . ' (' . (string) ($assessment['subject']['type'] ?? '') . ':' . (string) ($assessment['subject']['id'] ?? '') . ')';
        $lines[] = '- **Owner snapshot:** ' . (string) ($assessment['owner']['name'] ?? 'n/a') . (($assessment['owner']['email'] ?? '') !== '' ? ' / ' . (string) $assessment['owner']['email'] : '');
        $lines[] = '- **Assigned respondent:** ' . (string) ($assessment['assignedToName'] ?? 'n/a');
        $lines[] = '- **Due:** ' . (string) ($assessment['dueAt'] ?? '');
        $lines[] = '- **Risk score:** ' . $validated['riskScore'] . ' (' . $validated['riskLevel'] . ')';
        $lines[] = '- **Board approval required:** ' . ($validated['requiresBoardApproval'] ? 'yes' : 'no');
        $lines[] = '';
        $lines[] = '## Answers';
        foreach ((is_array($template['sections'] ?? null) ? $template['sections'] : []) as $section) {
            if (!is_array($section)) {
                continue;
            }
            $lines[] = '';
            $lines[] = '### ' . (string) ($section['title'] ?? '');
            foreach ((is_array($section['questions'] ?? null) ? $section['questions'] : []) as $question) {
                if (!is_array($question) || !isset($question['id'])) {
                    continue;
                }
                $qid = (string) $question['id'];
                if (!array_key_exists($qid, $validated['answers'])) {
                    continue;
                }
                $answer = $validated['answers'][$qid];
                if (is_bool($answer)) {
                    $rendered = $answer ? 'Yes' : 'No';
                } elseif (is_array($answer)) {
                    if (isset($answer['likelihood'], $answer['impact'])) {
                        $rendered = sprintf('%d x %d = %d', (int) $answer['likelihood'], (int) $answer['impact'], (int) ($answer['score'] ?? ((int) $answer['likelihood'] * (int) $answer['impact'])));
                    } elseif (($question['type'] ?? '') === 'follow_up' || array_key_exists('note', $answer)) {
                        $ownerName = isset($answer['ownerId']) && is_string($answer['ownerId']) ? ($this->users->findById($answer['ownerId'])?->name ?? $answer['ownerId']) : 'unassigned';
                        $rendered = sprintf('Status: %s - Owner: %s - Due: %s - %s', (string) ($answer['status'] ?? 'open'), $ownerName, (string) ($answer['dueDate'] ?? 'none'), (string) ($answer['note'] ?? ''));
                    } else {
                        $flat = array_map(static fn (mixed $item): string => is_scalar($item) ? (string) $item : (string) json_encode($item), $answer);
                        $rendered = implode(', ', $flat);
                    }
                } else {
                    $rendered = (string) $answer;
                }
                $ref = isset($question['reference']) ? ' [' . (string) $question['reference'] . ']' : '';
                $lines[] = '#### ' . (string) ($question['label'] ?? $qid) . $ref;
                $lines[] = $rendered !== '' ? $rendered : '_No answer_';
                $lines[] = '';
            }
        }
        $lines[] = '## Computed risks';
        if ($validated['risks'] === []) {
            $lines[] = '- No scored risk questions answered.';
        } else {
            foreach ($validated['risks'] as $risk) {
                $lines[] = sprintf('- %s: likelihood %d x impact %d = %d (%s)', $risk['label'], $risk['likelihood'], $risk['impact'], $risk['score'], $risk['level']);
            }
        }
        $files = is_array($assessment['evidenceFiles'] ?? null) ? $assessment['evidenceFiles'] : [];
        if ($files !== []) {
            $lines[] = '';
            $lines[] = '## Evidence files';
            foreach ($files as $file) {
                if (!is_array($file) || !isset($file['id'])) {
                    continue;
                }
                $lines[] = sprintf('- [%s](drawer-file://%s) - SHA-256 `%s` (%d bytes)', (string) ($file['filename'] ?? 'file'), (string) $file['id'], (string) ($file['sha256'] ?? ''), (int) ($file['sizeBytes'] ?? 0));
            }
        }
        $lines[] = '';
        $lines[] = '## Machine-readable snapshot';
        $payload = [
            'schema' => 'tiny-tickets-governance-assessment-snapshot-v1',
            'assessmentId' => $assessment['id'] ?? '',
            'reference' => $assessment['reference'] ?? '',
            'frameworkId' => $assessment['frameworkId'] ?? '',
            'frameworkVersion' => $assessment['frameworkVersion'] ?? '',
            'templateId' => $assessment['templateId'] ?? '',
            'templateVersion' => $assessment['templateVersion'] ?? 1,
            'subject' => $assessment['subject'] ?? [],
            'owner' => $assessment['owner'] ?? [],
            'assignedToId' => $assessment['assignedToId'] ?? null,
            'answers' => $validated['answers'],
            'risks' => $validated['risks'],
            'riskScore' => $validated['riskScore'],
            'riskLevel' => $validated['riskLevel'],
            'requiresBoardApproval' => $validated['requiresBoardApproval'],
            'evidenceFiles' => $files,
            'submittedAt' => Dates::now(),
            'submittedById' => $assessment['submittedById'] ?? null,
        ];
        $lines[] = '```json';
        $lines[] = (string) json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $lines[] = '```';
        $lines[] = '';
        $lines[] = '> Derivative governance evidence snapshot. Authoritative content is immutable in the restricted GOV Doc Drawer; approved finals are pinned by a verified snapshot manifest.';
        return implode("\n", $lines);
    }

    /** @return array<string,mixed> */
    public function submitAssessment(AuthContextDTO $ctx, string $id): array
    {
        $tenantId = $ctx->tenant->id;
        $assessment = $this->findAssessmentOrFail($tenantId, $id);
        if (!$this->assessmentEditableBy($ctx, $assessment)) {
            throw HttpException::forbidden('You do not have permission to submit this governance assessment.');
        }
        if (!in_array((string) ($assessment['status'] ?? ''), ['draft', 'changes_requested'], true)) {
            throw HttpException::conflict('Only draft or changes-requested assessments can be submitted.', 'governance_assessment_not_submittable');
        }
        $template = $this->templateDefinition($tenantId, (string) $assessment['templateId'], (int) $assessment['templateVersion']);
        if ($template === null) {
            throw HttpException::conflict('The assessment template version is unavailable.', 'governance_template_not_found');
        }
        $validated = $this->validateAnswers($tenantId, $template, is_array($assessment['answers'] ?? null) ? $assessment['answers'] : [], true);
        $maxAnswers = max(10000, (int) ($this->governanceConfig()['assessment']['maxAnswersBytes'] ?? 200000));
        $encodedAnswers = (string) json_encode($validated['answers'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (strlen($encodedAnswers) > $maxAnswers) {
            throw HttpException::validation(['answers' => sprintf('Assessment answers exceed the %d byte limit; move large evidence into Doc Drawer evidence files.', $maxAnswers)]);
        }
        if (!$this->plugins->isEnabled($tenantId, WorkspacePluginService::DOC_DRAWER)) {
            throw HttpException::conflict('Enable Doc Drawer to store the audit-safe governance evidence snapshot before submitting.', 'governance_evidence_unavailable');
        }
        $assessment['answers'] = $validated['answers'];
        $assessment['evidenceFiles'] = is_array($assessment['evidenceFiles'] ?? null) ? $assessment['evidenceFiles'] : [];
        $spec = [
            'nodeId' => $assessment['evidence']['nodeId'] ?? null,
            'assessmentId' => $assessment['id'],
            'reference' => $assessment['reference'],
            'frameworkId' => $assessment['frameworkId'],
            'frameworkVersion' => $assessment['frameworkVersion'],
            'frameworkLabel' => $assessment['frameworkLabel'],
            'templateId' => $assessment['templateId'],
            'templateVersion' => $assessment['templateVersion'],
            'title' => $assessment['title'],
            'periodKey' => gmdate('Y', strtotime((string) ($assessment['dueAt'] ?? 'now')) ?: time()),
            'nodeTitle' => (string) $assessment['reference'] . ' - ' . (string) $assessment['templateTitle'],
            'markdown' => $this->evidenceMarkdown($assessment, $template, $validated),
            'message' => 'Governance assessment submission ' . (string) $assessment['reference'],
        ];
        try {
            $evidence = $this->drawers->writeGovernanceEvidenceSnapshot($tenantId, $spec, $ctx->user->id, $ctx->user->name);
        } catch (Throwable $e) {
            throw HttpException::conflict('The governance evidence snapshot could not be created in Doc Drawer: ' . $e->getMessage(), 'governance_evidence_unavailable');
        }
        $now = Dates::now();
        $assessment['riskScore'] = $validated['riskScore'];
        $assessment['riskLevel'] = $validated['riskLevel'];
        $assessment['requiresBoardApproval'] = $validated['requiresBoardApproval'];
        $assessment['risks'] = $validated['risks'];
        $assessment['status'] = 'submitted';
        $assessment['submittedAt'] = $now;
        $assessment['submittedById'] = $ctx->user->id;
        $assessment['submittedByName'] = $ctx->user->name;
        $assessment['evidence'] = $evidence + ['manifestId' => null, 'manifestHash' => null, 'verified' => false];
        $this->appendAssessmentEvent($assessment, 'submitted', $ctx, 'Assessment submitted and evidence snapshot sealed in Doc Drawer.', [
            'riskScore' => $validated['riskScore'], 'riskLevel' => $validated['riskLevel'],
            'nodeId' => $evidence['nodeId'] ?? null, 'revisionId' => $evidence['revisionId'] ?? null,
            'revisionHash' => $evidence['revisionHash'] ?? null, 'requiresBoardApproval' => $validated['requiresBoardApproval'],
        ]);
        $branchIds = $this->createBranches($ctx, $assessment, $template, $validated);
        if ($branchIds !== []) {
            $assessment['linkedAssessmentIds'] = array_values(array_unique(array_merge(is_array($assessment['linkedAssessmentIds'] ?? null) ? $assessment['linkedAssessmentIds'] : [], $branchIds)));
        }
        $this->saveAssessment($assessment);
        if ($this->approvalService !== null) {
            $chain = is_array($this->governanceConfig()['assessment']['approvalChain'] ?? null) ? $this->governanceConfig()['assessment']['approvalChain'] : [];
            if (($chain['enabled'] ?? false) === true) {
                $steps = [];
                foreach ((is_array($chain['steps'] ?? null) ? $chain['steps'] : []) as $step) {
                    if (!is_array($step)) {
                        continue;
                    }
                    $when = isset($step['when']) ? (string) $step['when'] : null;
                    if ($when !== null && $when !== '' && !($when === 'requiresBoardApproval' && !empty($validated['requiresBoardApproval']))) {
                        continue;
                    }
                    $steps[] = [
                        'name' => (string) ($step['name'] ?? 'Approval'),
                        'approverType' => (string) ($step['approverType'] ?? 'role'),
                        'approverId' => (string) ($step['approverId'] ?? ''),
                    ];
                }
                if ($steps !== []) {
                    try {
                        $approval = $this->approvalService->supersedeForParent($ctx, 'governance_assessment', (string) $assessment['id'], [
                            'chainName' => (string) ($chain['chainName'] ?? 'Governance assessment review'),
                            'title' => 'Assessment approval: ' . (string) $assessment['reference'],
                            'mode' => (string) ($chain['mode'] ?? 'ordered'),
                            'steps' => $steps,
                            'dueAt' => (string) ($assessment['dueAt'] ?? ''),
                        ], true);
                        $assessment['approvalId'] = $approval['approval']['id'] ?? null;
                        $assessment['approvalStatus'] = $approval['approval']['status'] ?? 'pending';
                        $this->appendAssessmentEvent($assessment, 'approval_chain_requested', $ctx, 'Shared approval chain requested for this assessment.', [
                            'approvalId' => $assessment['approvalId'], 'stepCount' => count($steps),
                        ]);
                        $this->saveAssessment($assessment);
                    } catch (Throwable $e) {
                        $this->appendAssessmentEvent($assessment, 'approval_chain_request_failed', $ctx, 'Shared approval chain could not be created: ' . $e->getMessage(), []);
                        $this->saveAssessment($assessment);
                    }
                }
            }
        }
        $this->appendAudit($tenantId, $ctx->user->id, $ctx->user->name, 'assessment_submitted', 'assessment', (string) $assessment['id'], [
            'riskScore' => $validated['riskScore'], 'riskLevel' => $validated['riskLevel'], 'nodeId' => $evidence['nodeId'] ?? null, 'revisionId' => $evidence['revisionId'] ?? null,
            'approvalId' => $assessment['approvalId'] ?? null,
        ]);
        return $this->formatAssessment($ctx, $assessment);
    }

    /** @param array<string,mixed> $assessment @param array<string,mixed> $template @param array<string,mixed> $validated @return string[] */
    private function createBranches(AuthContextDTO $ctx, array $assessment, array $template, array $validated): array
    {
        $created = [];
        $tenantId = $ctx->tenant->id;
        foreach ((is_array($template['branchRules'] ?? null) ? $template['branchRules'] : []) as $rule) {
            if (!is_array($rule) || !isset($rule['questionId'], $rule['templateId'])) {
                continue;
            }
            $qid = (string) $rule['questionId'];
            if (!array_key_exists($qid, $validated['answers'])) {
                continue;
            }
            $actual = $validated['answers'][$qid];
            $expected = $rule['equals'] ?? true;
            $match = is_bool($expected) ? (bool) $actual === $expected : (string) $actual === (string) $expected;
            if (!$match) {
                continue;
            }
            $target = $this->templateDefinition($tenantId, (string) $rule['templateId']);
            if ($target === null) {
                continue;
            }
            $framework = $this->framework($tenantId, (string) $target['frameworkId']);
            if ($framework === null || !($framework['active'] ?? false)) {
                continue;
            }
            $existing = false;
            foreach ($this->allAssessments($tenantId) as $row) {
                if (($row['sourceAssessmentId'] ?? null) === $assessment['id'] && ($row['templateId'] ?? '') === $target['id']) {
                    $existing = true;
                    break;
                }
            }
            if ($existing) {
                continue;
            }
            $now = Dates::now();
            $id = Ids::new('gas');
            $dueAt = $this->addDays($now, 30);
            $branch = [
                'id' => $id,
                'tenantId' => $tenantId,
                'reference' => 'GAS-' . strtoupper(substr($id, 4, 8)),
                'title' => (string) $target['title'] . ' - ' . (string) ($assessment['subject']['name'] ?? 'Assessment'),
                'status' => 'draft',
                'frameworkId' => (string) $target['frameworkId'],
                'frameworkVersion' => (string) ($framework['version'] ?? ''),
                'frameworkLabel' => (string) ($framework['label'] ?? $target['frameworkId']),
                'templateId' => (string) $target['id'],
                'templateVersion' => (int) $target['version'],
                'templateTitle' => (string) $target['title'],
                'templateType' => (string) ($target['type'] ?? 'impact_assessment'),
                'subject' => $assessment['subject'],
                'owner' => $assessment['owner'],
                'assignedToId' => $assessment['assignedToId'] ?? null,
                'assignedToName' => $assessment['assignedToName'] ?? null,
                'assignedToEmail' => $assessment['assignedToEmail'] ?? null,
                'scheduleId' => null,
                'periodKey' => null,
                'sourceAssessmentId' => (string) $assessment['id'],
                'branchRule' => $rule,
                'linkedAssessmentIds' => [],
                'answers' => [],
                'riskScore' => null,
                'riskLevel' => null,
                'requiresBoardApproval' => false,
                'dueAt' => $dueAt,
                'submittedAt' => null, 'submittedById' => null, 'submittedByName' => null,
                'reviewedAt' => null, 'reviewedById' => null, 'reviewedByName' => null,
                'approvedAt' => null, 'approvedById' => null, 'approvedByName' => null,
                'changesRequestedAt' => null, 'rejectedAt' => null, 'withdrawnAt' => null,
                'evidence' => null,
                'events' => [[
                    'id' => Ids::new('gae'), 'type' => 'branched', 'at' => $now,
                    'byId' => $ctx->user->id, 'byName' => $ctx->user->name,
                    'summary' => 'Follow-up assessment created from screening branch rule.',
                    'meta' => ['sourceAssessmentId' => $assessment['id'], 'questionId' => $qid],
                ]],
                'createdById' => $ctx->user->id, 'createdByName' => $ctx->user->name,
                'createdAt' => $now, 'updatedAt' => $now,
            ];
            $this->upsertTenantItem($tenantId, self::ASSESSMENT_FILE, $branch, self::MAX_ASSESSMENTS);
            $this->appendAudit($tenantId, $ctx->user->id, $ctx->user->name, 'assessment_branched', 'assessment', $id, ['sourceAssessmentId' => $assessment['id'], 'templateId' => $target['id']]);
            $created[] = $id;
        }
        return $created;
    }

    /** @param array<string,mixed> $input @return array<string,mixed> */
    public function reviewAssessment(AuthContextDTO $ctx, string $id, array $input): array
    {
        $tenantId = $ctx->tenant->id;
        $assessment = $this->findAssessmentOrFail($tenantId, $id);
        $action = strtolower(trim((string) ($input['action'] ?? '')));
        if ($action === 'approve') {
            if (!$this->canReview($ctx) && !$this->canApprove($ctx)) {
                throw HttpException::forbidden('You do not have permission to approve governance assessments.');
            }
        } else {
            $this->requireReview($ctx);
        }
        $note = trim((string) ($input['note'] ?? ''));
        if (mb_strlen($note) > 2000) {
            throw HttpException::validation(['note' => 'Review note must be 2000 characters or fewer.']);
        }
        $status = (string) ($assessment['status'] ?? 'draft');
        $now = Dates::now();
        if ($action === 'start_review') {
            if ($status !== 'submitted') {
                throw HttpException::conflict('Only submitted assessments can enter review.', 'governance_assessment_invalid_transition');
            }
            $assessment['status'] = 'in_review';
            $assessment['reviewedAt'] = $now;
            $assessment['reviewedById'] = $ctx->user->id;
            $assessment['reviewedByName'] = $ctx->user->name;
            $this->appendAssessmentEvent($assessment, 'review_started', $ctx, 'Review started.');
        } elseif ($action === 'request_changes') {
            if ($status !== 'in_review') {
                throw HttpException::conflict('Only assessments in review can have changes requested.', 'governance_assessment_invalid_transition');
            }
            if (mb_strlen($note) < 3) {
                throw HttpException::validation(['note' => 'Explain what changes are required (at least 3 characters).']);
            }
            $assessment['status'] = 'changes_requested';
            $assessment['changesRequestedAt'] = $now;
            $assessment['reviewedAt'] = $now;
            $assessment['reviewedById'] = $ctx->user->id;
            $assessment['reviewedByName'] = $ctx->user->name;
            $this->appendAssessmentEvent($assessment, 'changes_requested', $ctx, 'Changes requested: ' . $note, ['note' => $note]);
        } elseif ($action === 'reject') {
            if (!in_array($status, ['submitted', 'in_review'], true)) {
                throw HttpException::conflict('Only submitted or in-review assessments can be rejected.', 'governance_assessment_invalid_transition');
            }
            if (mb_strlen($note) < 3) {
                throw HttpException::validation(['note' => 'Enter a rejection reason (at least 3 characters).']);
            }
            $assessment['status'] = 'rejected';
            $assessment['rejectedAt'] = $now;
            $assessment['reviewedAt'] = $now;
            $assessment['reviewedById'] = $ctx->user->id;
            $assessment['reviewedByName'] = $ctx->user->name;
            $this->appendAssessmentEvent($assessment, 'rejected', $ctx, 'Assessment rejected: ' . $note, ['note' => $note]);
        } elseif ($action === 'approve') {
            if (!in_array($status, ['submitted', 'in_review'], true)) {
                throw HttpException::conflict('Only submitted or in-review assessments can be approved.', 'governance_assessment_invalid_transition');
            }
            if (!empty($assessment['requiresBoardApproval']) && !$this->canApprove($ctx)) {
                throw HttpException::forbidden('High residual risk requires governing-body approval.', 'governance_board_approval_required');
            }
            $selfApproved = false;
            if ((string) ($assessment['submittedById'] ?? '') === $ctx->user->id) {
                if ($this->approvalPolicy !== null) {
                    $verdict = $this->approvalPolicy->verdict($ctx, true, 'core:governance.review');
                    if ($verdict['blocked']) {
                        throw HttpException::forbidden($verdict['strict']
                            ? 'Strict four-eyes is enabled; another reviewer must approve this assessment.'
                            : 'Another eligible reviewer exists; four-eyes policy requires a different approver.', 'governance_self_approval_blocked');
                    }
                    $selfApproved = (bool) $verdict['soleApprover'];
                } elseif (($ctx->tenant->strictFourEyes ?? false)) {
                    throw HttpException::forbidden('Strict four-eyes is enabled; another reviewer must approve this assessment.', 'governance_self_approval_blocked');
                }
            }
            $evidence = is_array($assessment['evidence'] ?? null) ? $assessment['evidence'] : [];
            if (($evidence['nodeId'] ?? '') === '' || ($evidence['revisionId'] ?? '') === '') {
                throw HttpException::conflict('The assessment evidence snapshot is missing; resubmission is required.', 'governance_evidence_unavailable');
            }
            try {
                $finalized = $this->drawers->finalizeGovernanceEvidenceSnapshot(
                    $tenantId, (string) $evidence['nodeId'], (string) $evidence['revisionId'],
                    $note !== '' ? $note : 'Approved governance assessment ' . (string) $assessment['reference'],
                    $ctx->user->id, $ctx->user->name
                );
            } catch (Throwable $e) {
                throw HttpException::conflict('The approved evidence manifest could not be verified in Doc Drawer: ' . $e->getMessage(), 'governance_evidence_unavailable');
            }
            $assessment['evidence'] = array_merge($evidence, $finalized, ['verified' => true]);
            $assessment['status'] = 'approved';
            $assessment['approvedAt'] = $now;
            $assessment['approvedById'] = $ctx->user->id;
            $assessment['approvedByName'] = $ctx->user->name;
            $assessment['reviewedAt'] = $now;
            $assessment['reviewedById'] = $ctx->user->id;
            $assessment['reviewedByName'] = $ctx->user->name;
            $this->appendAssessmentEvent($assessment, 'approved', $ctx, 'Assessment approved; evidence manifest registered and verified.', [
                'note' => $note, 'manifestId' => $finalized['manifestId'] ?? null, 'manifestHash' => $finalized['manifestHash'] ?? null,
                'selfApproved' => $selfApproved,
            ]);
        } else {
            throw HttpException::validation(['action' => 'Select start_review, request_changes, reject or approve.']);
        }
        $this->saveAssessment($assessment);
        if ($this->approvalService !== null && !empty($assessment['approvalId'])) {
            $sync = match ($action) {
                'approve' => 'approved',
                'reject' => 'rejected',
                'request_changes' => 'cancelled',
                default => null,
            };
            if ($sync !== null) {
                $this->approvalService->syncExternalDecision($ctx, 'governance_assessment', (string) $assessment['id'], $sync, $note);
                $assessment['approvalStatus'] = $sync;
                $this->saveAssessment($assessment);
            }
        }
        $this->appendAudit($tenantId, $ctx->user->id, $ctx->user->name, 'assessment_' . $action, 'assessment', (string) $assessment['id'], ['status' => $assessment['status'], 'note' => $note]);
        return $this->formatAssessment($ctx, $assessment);
    }

    /** @param array<string,mixed> $input @return array<string,mixed> */
    public function withdrawAssessment(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        $tenantId = $ctx->tenant->id;
        $assessment = $this->findAssessmentOrFail($tenantId, $id);
        if (!in_array((string) ($assessment['status'] ?? ''), ['draft', 'submitted', 'in_review', 'changes_requested'], true)) {
            throw HttpException::conflict('This assessment cannot be withdrawn.', 'governance_assessment_invalid_transition');
        }
        if (!$this->authorization()->can($ctx, 'governance_compliance_assessment', 'withdraw', $this->assessmentPolicyObject($ctx, $assessment))) {
            throw HttpException::forbidden('You do not have permission to withdraw this assessment.');
        }
        $note = trim((string) ($input['note'] ?? ''));
        $assessment['status'] = 'withdrawn';
        $assessment['withdrawnAt'] = Dates::now();
        $this->appendAssessmentEvent($assessment, 'withdrawn', $ctx, 'Assessment withdrawn' . ($note !== '' ? ': ' . $note : '.'), ['note' => $note]);
        $this->saveAssessment($assessment);
        if ($this->approvalService !== null && !empty($assessment['approvalId'])) {
            $this->approvalService->syncExternalDecision($ctx, 'governance_assessment', (string) $assessment['id'], 'cancelled', $note);
            $assessment['approvalStatus'] = 'cancelled';
            $this->saveAssessment($assessment);
        }
        $this->appendAudit($tenantId, $ctx->user->id, $ctx->user->name, 'assessment_withdrawn', 'assessment', (string) $assessment['id'], ['note' => $note]);
        return $this->formatAssessment($ctx, $assessment);
    }

    /** @param array<string,mixed> $input @return array<string,mixed> */
    public function assignAssessment(AuthContextDTO $ctx, string $id, array $input): array
    {
        $tenantId = $ctx->tenant->id;
        $assessment = $this->findAssessmentOrFail($tenantId, $id);
        if (!$this->authorization()->can($ctx, 'governance_compliance_assessment', 'assign', $this->assessmentPolicyObject($ctx, $assessment))) {
            throw HttpException::forbidden('Only governance managers or reviewers can reassign an assessment.');
        }
        $assignedId = trim((string) ($input['assignedUserId'] ?? ''));
        $assigned = null;
        if ($assignedId !== '') {
            $assigned = $this->users->findById($assignedId);
            if ($assigned === null || $assigned->tenantId !== $tenantId || !$assigned->active) {
                throw HttpException::validation(['assignedUserId' => 'Select an active user from this tenant.']);
            }
        }
        $assessment['assignedToId'] = $assigned?->id;
        $assessment['assignedToName'] = $assigned?->name;
        $assessment['assignedToEmail'] = $assigned?->email;
        $this->appendAssessmentEvent($assessment, 'reassigned', $ctx, $assigned !== null ? 'Assessment assigned to ' . $assigned->name . '.' : 'Assessment returned to the unassigned queue.', [
            'assignedToId' => $assigned?->id, 'assignedToName' => $assigned?->name,
        ]);
        $this->saveAssessment($assessment);
        $this->appendAudit($tenantId, $ctx->user->id, $ctx->user->name, 'assessment_reassigned', 'assessment', (string) $assessment['id'], [
            'assignedToId' => $assigned?->id, 'assignedToName' => $assigned?->name,
        ]);
        return $this->formatAssessment($ctx, $assessment);
    }

    /** @param array<string,mixed> $input @return array<string,mixed> */
    public function extendAssessment(AuthContextDTO $ctx, string $id, array $input): array
    {
        $tenantId = $ctx->tenant->id;
        $assessment = $this->findAssessmentOrFail($tenantId, $id);
        if (!$this->authorization()->can($ctx, 'governance_compliance_assessment', 'extend', $this->assessmentPolicyObject($ctx, $assessment))) {
            throw HttpException::forbidden('Only governance managers or reviewers can extend an assessment deadline.');
        }
        $reason = trim((string) ($input['reason'] ?? ''));
        if (mb_strlen($reason) < 3) {
            throw HttpException::validation(['reason' => 'Enter an extension reason of at least 3 characters.']);
        }
        $dueAt = trim((string) ($input['dueAt'] ?? ''));
        $ts = $dueAt !== '' ? strtotime($dueAt) : false;
        if ($ts === false) {
            throw HttpException::validation(['dueAt' => 'Enter a valid new due date.']);
        }
        $assessment['dueAt'] = gmdate('Y-m-d\TH:i:s.000\Z', $ts);
        $this->appendAssessmentEvent($assessment, 'extended', $ctx, 'Deadline extended: ' . $reason, ['reason' => $reason, 'dueAt' => $assessment['dueAt']]);
        $this->saveAssessment($assessment);
        $this->appendAudit($tenantId, $ctx->user->id, $ctx->user->name, 'assessment_extended', 'assessment', (string) $assessment['id'], ['reason' => $reason, 'dueAt' => $assessment['dueAt']]);
        return $this->formatAssessment($ctx, $assessment);
    }

    /**
     * Upload an evidence file into the restricted GOV evidence drawer.
     *
     * @param array{name?:string,type?:string,tmp_name?:string,error?:int,size?:int} $file
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function uploadEvidence(AuthContextDTO $ctx, string $id, array $file, array $input = []): array
    {
        $tenantId = $ctx->tenant->id;
        $assessment = $this->findAssessmentOrFail($tenantId, $id);
        if (!$this->assessmentEditableBy($ctx, $assessment)) {
            throw HttpException::forbidden('You do not have permission to upload evidence for this assessment.');
        }
        if (!$this->plugins->isEnabled($tenantId, WorkspacePluginService::DOC_DRAWER)) {
            throw HttpException::conflict('Enable Doc Drawer to store governance evidence files.', 'governance_evidence_unavailable');
        }
        $title = trim((string) ($input['title'] ?? ''));
        try {
            $stored = $this->drawers->storeGovernanceEvidenceFile($tenantId, $ctx->user->id, $ctx->user->name, $file, $title);
        } catch (HttpException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw HttpException::conflict('The evidence file could not be stored in Doc Drawer: ' . $e->getMessage(), 'governance_evidence_unavailable');
        }
        $files = is_array($assessment['evidenceFiles'] ?? null) ? $assessment['evidenceFiles'] : [];
        $files[] = $stored;
        $assessment['evidenceFiles'] = $files;
        $this->appendAssessmentEvent($assessment, 'evidence_uploaded', $ctx, 'Evidence uploaded: ' . (string) ($stored['filename'] ?? 'file'), ['fileId' => $stored['id'] ?? null, 'sha256' => $stored['sha256'] ?? null]);
        $this->saveAssessment($assessment);
        return ['file' => $stored, 'assessment' => $this->formatAssessment($ctx, $assessment)];
    }

    /** @param array<string,mixed> $params @return array<string,mixed> */
    public function listFindings(AuthContextDTO $ctx, array $params = []): array
    {
        $tenantId = $ctx->tenant->id;
        $now = Dates::now();
        $userId = $ctx->user->id;
        $statusFilter = trim((string) ($params['status'] ?? ''));
        $severityFilter = trim((string) ($params['severity'] ?? ''));
        $search = mb_strtolower(trim((string) ($params['search'] ?? '')));
        $onlyOverdue = Input::bool($params['overdue'] ?? false, false);
        $limit = max(1, min(500, (int) ($params['limit'] ?? 200)));
        $assessmentsById = [];
        foreach ($this->allAssessments($tenantId) as $assessment) {
            $assessmentsById[(string) ($assessment['id'] ?? '')] = $assessment;
        }
        $rows = [];
        foreach ($this->allFindings($tenantId) as $finding) {
            if (!$this->findingAccessible($ctx, $finding, $assessmentsById)) {
                continue;
            }
            $status = (string) ($finding['status'] ?? 'open');
            $overdue = $this->findingOverdue($finding, $now);
            if ($statusFilter !== '' && $status !== $statusFilter) {
                continue;
            }
            if ($severityFilter !== '' && ($finding['severity'] ?? '') !== $severityFilter) {
                continue;
            }
            if ($onlyOverdue && !$overdue) {
                continue;
            }
            if ($search !== '') {
                $haystack = mb_strtolower(implode(' ', [
                    (string) ($finding['title'] ?? ''), (string) ($finding['description'] ?? ''),
                    (string) ($finding['ownerName'] ?? ''), (string) ($finding['subject']['name'] ?? ''),
                ]));
                if (!str_contains($haystack, $search)) {
                    continue;
                }
            }
            $rows[] = $this->findingSummary($finding, $now, $ctx, $assessmentsById);
        }
        usort($rows, static fn (array $a, array $b): int => strcmp((string) ($a['dueDate'] ?? '9999'), (string) ($b['dueDate'] ?? '9999')) ?: strcmp((string) ($b['createdAt'] ?? ''), (string) ($a['createdAt'] ?? '')));
        return ['items' => array_slice($rows, 0, $limit), 'total' => count($rows), 'access' => $this->accessPayload($ctx)];
    }

    /** @param array<string,mixed> $finding @param array<string,array<string,mixed>> $assessmentsById */
    private function findingPolicyObject(AuthContextDTO $ctx, array $finding, array $assessmentsById = []): array
    {
        $assessmentId = (string) ($finding['assessmentId'] ?? '');
        $accessible = $assessmentId !== '' && isset($assessmentsById[$assessmentId])
            && $this->assessmentAccessible($ctx, $assessmentsById[$assessmentId]);
        return GovernancePolicies::findingObject($finding, $accessible);
    }

    /** @param array<string,mixed> $finding @param array<string,array<string,mixed>> $assessmentsById */
    private function findingAccessible(AuthContextDTO $ctx, array $finding, array $assessmentsById): bool
    {
        return $this->authorization()->can($ctx, 'governance_compliance_finding', 'read', $this->findingPolicyObject($ctx, $finding, $assessmentsById));
    }

    /** @param array<string,mixed> $finding @param array<string,array<string,mixed>> $assessmentsById @return array<string,bool> */
    private function findingAccessMap(AuthContextDTO $ctx, array $finding, array $assessmentsById = []): array
    {
        $object = $this->findingPolicyObject($ctx, $finding, $assessmentsById);
        $authorization = $this->authorization();
        $riskEditor = $authorization->can($ctx, 'governance_compliance_finding', 'update', $object);
        return [
            'read' => $authorization->can($ctx, 'governance_compliance_finding', 'read', $object),
            'update' => $riskEditor,
            'accept' => $authorization->can($ctx, 'governance_compliance_finding', 'accept', $object),
            'create_improvement' => $authorization->can($ctx, 'governance_compliance_finding', 'create_improvement', $object),
            'create_task' => $authorization->can($ctx, 'governance_compliance_finding', 'create_task', $object),
        ];
    }

    /** @param array<string,mixed> $finding */
    private function findingOverdue(array $finding, string $now): bool
    {
        if (in_array((string) ($finding['status'] ?? ''), ['closed', 'accepted'], true)) {
            return false;
        }
        $due = (string) ($finding['dueDate'] ?? '');
        if ($due === '') {
            return false;
        }
        $ts = strtotime($due);
        return $ts !== false && $ts < (strtotime($now) ?: time());
    }

    /** @param array<string,mixed> $finding @param array<string,array<string,mixed>> $assessmentsById @return array<string,mixed> */
    private function findingSummary(array $finding, string $now, AuthContextDTO $ctx, array $assessmentsById = []): array
    {
        $access = $this->findingAccessMap($ctx, $finding, $assessmentsById);
        return [
            'id' => (string) ($finding['id'] ?? ''),
            'reference' => (string) ($finding['reference'] ?? ''),
            'title' => (string) ($finding['title'] ?? ''),
            'description' => (string) ($finding['description'] ?? ''),
            'assessmentId' => $finding['assessmentId'] ?? null,
            'subject' => $finding['subject'] ?? [],
            'severity' => (string) ($finding['severity'] ?? 'medium'),
            'likelihood' => $finding['likelihood'] ?? null,
            'impact' => $finding['impact'] ?? null,
            'riskScore' => $finding['riskScore'] ?? null,
            'residualScore' => $finding['residualScore'] ?? null,
            'treatment' => (string) ($finding['treatment'] ?? 'mitigate'),
            'status' => (string) ($finding['status'] ?? 'open'),
            'requiresBoardAcceptance' => (bool) ($finding['requiresBoardAcceptance'] ?? false),
            'approvalId' => $finding['approvalId'] ?? null,
            'approvalStatus' => $finding['approvalStatus'] ?? null,
            'ownerId' => $finding['ownerId'] ?? null,
            'ownerName' => $finding['ownerName'] ?? null,
            'linkedImprovementActionId' => $finding['linkedImprovementActionId'] ?? null,
            'linkedImprovementAction' => $finding['linkedImprovementAction'] ?? null,
            'linkedTaskIds' => is_array($finding['linkedTaskIds'] ?? null) ? array_values($finding['linkedTaskIds']) : [],
            'dueDate' => $finding['dueDate'] ?? null,
            'overdue' => $this->findingOverdue($finding, $now),
            'createdAt' => (string) ($finding['createdAt'] ?? ''),
            'updatedAt' => (string) ($finding['updatedAt'] ?? ''),
            'events' => $finding['events'] ?? [],
            'capabilities' => [
                'canEdit' => $access['update'],
                'canAccept' => $access['accept'],
                'canCreateImprovement' => $access['create_improvement'] && empty($finding['linkedImprovementActionId']),
                'canCreateTask' => $access['create_task'] && $this->tasks !== null,
            ],
            'access' => [
                'read' => $access['read'],
                'update' => $access['update'],
                'accept' => $access['accept'],
                'create_improvement' => $access['create_improvement'] && empty($finding['linkedImprovementActionId']),
                'create_task' => $access['create_task'] && $this->tasks !== null,
            ],
        ];
    }

    /** @param array<string,mixed> $input @return array<string,mixed> */
    public function createFinding(AuthContextDTO $ctx, array $input): array
    {
        $tenantId = $ctx->tenant->id;
        $errors = [];
        $assessment = null;
        $assessmentId = trim((string) ($input['assessmentId'] ?? ''));
        if ($assessmentId !== '') {
            try {
                $assessment = $this->findAssessmentOrFail($tenantId, $assessmentId);
            } catch (HttpException $e) {
                if ($e->status === 404) {
                    $errors['assessmentId'] = 'Select an existing governance assessment.';
                } else {
                    throw $e;
                }
            }
        }
        $assessmentExists = $assessment !== null;
        $assessmentAccessible = $assessmentExists && $this->assessmentAccessible($ctx, $assessment);
        if (!$this->authorization()->can($ctx, 'governance_compliance_finding', 'create', GovernancePolicies::findingCreateObject($assessmentId, $assessmentExists, $assessmentAccessible))) {
            if ($assessmentId !== '' && $assessmentExists) {
                throw HttpException::forbidden('You do not have permission to raise a finding on this assessment.');
            }
            throw HttpException::forbidden('You do not have permission to create governance findings.');
        }
        $title = trim((string) ($input['title'] ?? ''));
        if (mb_strlen($title) < 3 || mb_strlen($title) > 240) {
            $errors['title'] = 'Finding title must be between 3 and 240 characters.';
        }
        $description = trim((string) ($input['description'] ?? ''));
        if (mb_strlen($description) > 4000) {
            $errors['description'] = 'Description must be 4000 characters or fewer.';
        }
        $severity = trim((string) ($input['severity'] ?? 'medium'));
        if (!in_array($severity, ['low', 'medium', 'high', 'critical'], true)) {
            $errors['severity'] = 'Select low, medium, high or critical.';
        }
        $treatment = trim((string) ($input['treatment'] ?? 'mitigate'));
        if (!in_array($treatment, ['mitigate', 'transfer', 'avoid', 'accept', 'other'], true)) {
            $errors['treatment'] = 'Select a valid treatment option.';
        }
        $likelihood = isset($input['likelihood']) && $input['likelihood'] !== '' ? Input::int($input['likelihood']) : null;
        $impact = isset($input['impact']) && $input['impact'] !== '' ? Input::int($input['impact']) : null;
        if ($likelihood !== null && ($likelihood < 1 || $likelihood > 5)) {
            $errors['likelihood'] = 'Likelihood must be between 1 and 5.';
        }
        if ($impact !== null && ($impact < 1 || $impact > 5)) {
            $errors['impact'] = 'Impact must be between 1 and 5.';
        }
        $residualScore = isset($input['residualScore']) && $input['residualScore'] !== '' ? Input::int($input['residualScore']) : null;
        if ($residualScore !== null && ($residualScore < 0 || $residualScore > 100)) {
            $errors['residualScore'] = 'Residual score must be between 0 and 100.';
        }
        $owner = null;
        $ownerId = trim((string) ($input['ownerId'] ?? ''));
        if ($ownerId !== '') {
            $owner = $this->users->findById($ownerId);
            if ($owner === null || $owner->tenantId !== $tenantId || !$owner->active) {
                $errors['ownerId'] = 'Select an active user from this tenant.';
            }
        }
        $dueDate = trim((string) ($input['dueDate'] ?? ''));
        if ($dueDate !== '') {
            $ts = strtotime($dueDate);
            if ($ts === false) {
                $errors['dueDate'] = 'Enter a valid due date.';
            } else {
                $dueDate = gmdate('Y-m-d', $ts);
            }
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $riskScore = ($likelihood !== null && $impact !== null) ? $likelihood * $impact : null;
        $requiresBoard = in_array($severity, ['high', 'critical'], true)
            || ($riskScore !== null && $riskScore >= 16)
            || ($residualScore !== null && $residualScore >= 16);
        $text = mb_strtolower($title . ' ' . $description);
        if ($text !== '' && (str_contains($text, 'exception') || str_contains($text, 'accept'))) {
            $requiresBoard = true;
        }
        if ($assessment !== null) {
            $subject = $assessment['subject'] ?? [];
        } else {
            $subjectType = trim((string) ($input['subjectType'] ?? 'tenant'));
            $subjectId = trim((string) ($input['subjectId'] ?? ''));
            $subjectName = trim((string) ($input['subjectName'] ?? ''));
            try {
                $subject = $this->resolveSubject($ctx, $subjectType, $subjectId, $subjectName);
            } catch (HttpException $e) {
                throw $e;
            }
        }
        $now = Dates::now();
        $id = Ids::new('gof');
        $finding = [
            'id' => $id,
            'tenantId' => $tenantId,
            'reference' => 'FND-' . strtoupper(substr($id, 4, 8)),
            'assessmentId' => ($assessment['id'] ?? null),
            'title' => $title,
            'description' => $description,
            'subject' => $subject,
            'severity' => $severity,
            'likelihood' => $likelihood,
            'impact' => $impact,
            'riskScore' => $riskScore,
            'residualScore' => $residualScore,
            'treatment' => $treatment,
            'status' => 'open',
            'linkedImprovementActionId' => null,
            'linkedImprovementAction' => null,
            'linkedTaskIds' => [],
            'requiresBoardAcceptance' => $requiresBoard,
            'approvalId' => null,
            'approvalStatus' => null,
            'ownerId' => $owner?->id,
            'ownerName' => $owner?->name,
            'dueDate' => $dueDate !== '' ? $dueDate : null,
            'events' => [[
                'id' => Ids::new('gfe'), 'type' => 'created', 'at' => $now,
                'byId' => $ctx->user->id, 'byName' => $ctx->user->name,
                'summary' => 'Governance finding created.', 'meta' => ['assessmentId' => ($assessment['id'] ?? null)],
            ]],
            'createdById' => $ctx->user->id,
            'createdByName' => $ctx->user->name,
            'createdAt' => $now,
            'updatedAt' => $now,
        ];
        $this->upsertTenantItem($tenantId, self::FINDING_FILE, $finding, self::MAX_FINDINGS);
        if ($requiresBoard) {
            $this->ensureFindingApprovalChain($ctx, $finding);
            $this->upsertTenantItem($tenantId, self::FINDING_FILE, $finding, self::MAX_FINDINGS);
        }
        $this->appendAudit($tenantId, $ctx->user->id, $ctx->user->name, 'finding_created', 'finding', $id, [
            'title' => $title, 'severity' => $severity, 'assessmentId' => ($assessment['id'] ?? null),
            'approvalId' => $finding['approvalId'] ?? null,
        ]);
        return $this->findingSummary($finding, $now, $ctx, $assessment !== null ? [(string) ($assessment['id'] ?? '') => $assessment] : []);
    }

    /** @param array<string,mixed> $input @return array<string,mixed> */
    public function updateFinding(AuthContextDTO $ctx, string $id, array $input): array
    {
        $tenantId = $ctx->tenant->id;
        $finding = $this->findFindingOrFail($tenantId, $id);
        $assessmentsById = [];
        foreach ($this->allAssessments($tenantId) as $assessment) {
            $assessmentsById[(string) ($assessment['id'] ?? '')] = $assessment;
        }
        $findingObject = GovernancePolicies::findingObject($finding, false);
        $isRiskEditor = $this->authorization()->can($ctx, 'governance_compliance_finding', 'update', $findingObject);
        $boardOnly = !$isRiskEditor && $this->canApprove($ctx);
        if (!$isRiskEditor && !$boardOnly) {
            throw HttpException::forbidden('You do not have permission to update this finding.');
        }
        if ($boardOnly) {
            $disallowed = array_diff(array_keys($input), ['status', 'note', 'residualScore']);
            if ($disallowed !== []) {
                throw HttpException::forbidden('Governing-body members can only record finding risk acceptance/status decisions.');
            }
        }
        $errors = [];
        $decisionNote = trim((string) ($input['note'] ?? ''));
        if (mb_strlen($decisionNote) > 1000) {
            $errors['note'] = 'Decision note must be 1000 characters or fewer.';
        }
        if (array_key_exists('title', $input)) {
            $title = trim((string) $input['title']);
            if (mb_strlen($title) < 3 || mb_strlen($title) > 240) {
                $errors['title'] = 'Finding title must be between 3 and 240 characters.';
            } else {
                $finding['title'] = $title;
            }
        }
        if (array_key_exists('description', $input)) {
            $description = trim((string) $input['description']);
            if (mb_strlen($description) > 4000) {
                $errors['description'] = 'Description must be 4000 characters or fewer.';
            } else {
                $finding['description'] = $description;
            }
        }
        if (array_key_exists('severity', $input)) {
            $severity = trim((string) $input['severity']);
            if (!in_array($severity, ['low', 'medium', 'high', 'critical'], true)) {
                $errors['severity'] = 'Select low, medium, high or critical.';
            } else {
                $finding['severity'] = $severity;
            }
        }
        if (array_key_exists('treatment', $input)) {
            $treatment = trim((string) $input['treatment']);
            if (!in_array($treatment, ['mitigate', 'transfer', 'avoid', 'accept', 'other'], true)) {
                $errors['treatment'] = 'Select a valid treatment option.';
            } else {
                $finding['treatment'] = $treatment;
            }
        }
        if (array_key_exists('status', $input)) {
            $status = trim((string) $input['status']);
            if (!in_array($status, ['open', 'in_treatment', 'pending_board_approval', 'accepted', 'closed'], true)) {
                $errors['status'] = 'Select a valid finding status.';
            } else {
                if ($status === 'accepted' && !empty($finding['requiresBoardAcceptance']) && !$this->canApprove($ctx)) {
                    throw HttpException::forbidden('High residual risks and exceptions require governing-body approval.', 'governance_board_approval_required');
                }
                $finding['status'] = $status;
            }
        }
        if (array_key_exists('ownerId', $input)) {
            $ownerId = trim((string) $input['ownerId']);
            if ($ownerId === '') {
                $finding['ownerId'] = null;
                $finding['ownerName'] = null;
            } else {
                $owner = $this->users->findById($ownerId);
                if ($owner === null || $owner->tenantId !== $tenantId || !$owner->active) {
                    $errors['ownerId'] = 'Select an active user from this tenant.';
                } else {
                    $finding['ownerId'] = $owner->id;
                    $finding['ownerName'] = $owner->name;
                }
            }
        }
        if (array_key_exists('dueDate', $input)) {
            $dueDate = trim((string) $input['dueDate']);
            if ($dueDate === '') {
                $finding['dueDate'] = null;
            } else {
                $ts = strtotime($dueDate);
                if ($ts === false) {
                    $errors['dueDate'] = 'Enter a valid due date.';
                } else {
                    $finding['dueDate'] = gmdate('Y-m-d', $ts);
                }
            }
        }
        foreach (['likelihood', 'impact'] as $field) {
            if (array_key_exists($field, $input)) {
                if ($input[$field] === '' || $input[$field] === null) {
                    $finding[$field] = null;
                } else {
                    $num = Input::int($input[$field]);
                    if ($num === null || $num < 1 || $num > 5) {
                        $errors[$field] = ucfirst($field) . ' must be between 1 and 5.';
                    } else {
                        $finding[$field] = $num;
                    }
                }
            }
        }
        if (array_key_exists('residualScore', $input)) {
            if ($input['residualScore'] === '' || $input['residualScore'] === null) {
                $finding['residualScore'] = null;
            } else {
                $num = Input::int($input['residualScore']);
                if ($num === null || $num < 0 || $num > 100) {
                    $errors['residualScore'] = 'Residual score must be between 0 and 100.';
                } else {
                    $finding['residualScore'] = $num;
                }
            }
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        if ($finding['likelihood'] !== null && $finding['impact'] !== null) {
            $finding['riskScore'] = (int) $finding['likelihood'] * (int) $finding['impact'];
        }
        $finding['requiresBoardAcceptance'] = in_array((string) $finding['severity'], ['high', 'critical'], true)
            || (($finding['riskScore'] ?? 0) >= 16)
            || (($finding['residualScore'] ?? 0) >= 16)
            || str_contains(mb_strtolower((string) $finding['title'] . ' ' . (string) $finding['description']), 'exception');
        if (($finding['status'] ?? '') === 'accepted' && !empty($finding['requiresBoardAcceptance']) && !$this->canApprove($ctx)) {
            throw HttpException::forbidden('High residual risks and exceptions require governing-body approval.', 'governance_board_approval_required');
        }
        $acceptedNow = ($finding['status'] ?? '') === 'accepted';
        if (!empty($finding['requiresBoardAcceptance']) && ($acceptedNow || empty($finding['approvalId']) || in_array((string) ($finding['approvalStatus'] ?? ''), ['cancelled', 'rejected'], true))) {
            $this->ensureFindingApprovalChain($ctx, $finding);
        }
        if ($acceptedNow && $this->canApprove($ctx) && $this->approvalService !== null && !empty($finding['approvalId'])) {
            $this->approvalService->syncExternalDecision($ctx, 'governance_finding', $id, 'approved', $decisionNote);
            $finding['approvalStatus'] = 'approved';
        }
        $finding['events'][] = [
            'id' => Ids::new('gfe'), 'type' => $boardOnly ? 'board_decision' : 'updated', 'at' => Dates::now(),
            'byId' => $ctx->user->id, 'byName' => $ctx->user->name,
            'summary' => $boardOnly
                ? 'Governing-body finding decision recorded' . ($decisionNote !== '' ? ': ' . $decisionNote : '.')
                : 'Finding updated.',
            'meta' => ['fields' => array_keys($input), 'status' => $finding['status'] ?? 'open', 'note' => $decisionNote !== '' ? $decisionNote : null],
        ];
        if (count($finding['events']) > self::MAX_EVENTS) {
            $finding['events'] = array_slice($finding['events'], -self::MAX_EVENTS);
        }
        $finding['updatedAt'] = Dates::now();
        $this->upsertTenantItem($tenantId, self::FINDING_FILE, $finding, self::MAX_FINDINGS);
        $this->appendAudit($tenantId, $ctx->user->id, $ctx->user->name, 'finding_updated', 'finding', $id, ['fields' => array_keys($input), 'status' => $finding['status'] ?? 'open']);
        return $this->findingSummary($finding, Dates::now(), $ctx, $assessmentsById);
    }

    /** @return array<string,mixed> */
    public function createImprovementFromFinding(AuthContextDTO $ctx, string $findingId): array
    {
        $tenantId = $ctx->tenant->id;
        $finding = $this->findFindingOrFail($tenantId, $findingId);
        if (!$this->authorization()->can($ctx, 'governance_compliance_finding', 'create_improvement', GovernancePolicies::findingObject($finding, false))) {
            throw HttpException::forbidden('Only governance managers, risk managers or reviewers can promote a finding to an improvement action.');
        }
        if (!empty($finding['linkedImprovementActionId'])) {
            return [
                'finding' => $this->findingSummary($finding, Dates::now(), $ctx),
                'improvementAction' => $finding['linkedImprovementAction'] ?? null,
                'alreadyExists' => true,
            ];
        }
        if ($this->improvements === null) {
            throw HttpException::conflict('The continual improvement register is not available.', 'governance_improvement_unavailable');
        }
        $severity = (string) ($finding['severity'] ?? 'medium');
        $priority = in_array($severity, ['high', 'critical'], true) ? 'high' : ($severity === 'low' ? 'low' : 'medium');
        $title = 'Governance finding: ' . (string) ($finding['title'] ?? '');
        if (mb_strlen($title) > 160) {
            $title = mb_substr($title, 0, 160);
        }
        if (mb_strlen($title) < 5) {
            $title = 'Governance finding ' . (string) ($finding['reference'] ?? $findingId);
        }
        $description = trim((string) ($finding['description'] ?? ''));
        $description = trim(($finding['reference'] ?? 'Finding') . ' - ' . (string) ($finding['subject']['name'] ?? 'Governance') . ($description !== '' ? "\n\n" . $description : ''));
        if (mb_strlen($description) > 5000) {
            $description = mb_substr($description, 0, 5000);
        }
        $input = [
            'title' => $title,
            'description' => $description,
            'sourceType' => 'audit',
            'sourceId' => $findingId,
            'sourceLabel' => (string) ($finding['reference'] ?? $findingId),
            'priority' => $priority,
            'status' => 'open',
            'ownerId' => $finding['ownerId'] ?? '',
            'dueDate' => $finding['dueDate'] ?? '',
            'benefit' => '',
            'progressNotes' => '',
        ];
        $action = $this->improvements->createFromGovernance($ctx, $input);
        $data = $action->toArray();
        $data['ownerName'] = $finding['ownerName'] ?? null;
        $finding['linkedImprovementActionId'] = $action->id;
        $finding['linkedImprovementAction'] = [
            'id' => $action->id,
            'title' => $action->title,
            'sourceType' => $action->sourceType,
            'sourceId' => $action->sourceId,
            'status' => $action->status,
            'priority' => $action->priority,
            'ownerId' => $action->ownerId,
            'dueDate' => $action->dueDate,
        ];
        $finding['events'][] = [
            'id' => Ids::new('gfe'), 'type' => 'improvement_action_linked', 'at' => Dates::now(),
            'byId' => $ctx->user->id, 'byName' => $ctx->user->name,
            'summary' => 'Finding promoted to continual improvement action ' . $action->id . '.', 'meta' => ['improvementActionId' => $action->id],
        ];
        $finding['updatedAt'] = Dates::now();
        $this->upsertTenantItem($tenantId, self::FINDING_FILE, $finding, self::MAX_FINDINGS);
        $this->appendAudit($tenantId, $ctx->user->id, $ctx->user->name, 'finding_improvement_linked', 'finding', $findingId, ['improvementActionId' => $action->id]);
        return [
            'finding' => $this->findingSummary($finding, Dates::now(), $ctx),
            'improvementAction' => $data,
            'alreadyExists' => false,
        ];
    }

    /** @param array<string,mixed> $finding */
    private function ensureFindingApprovalChain(AuthContextDTO $ctx, array &$finding): void
    {
        if ($this->approvalService === null) {
            return;
        }
        if ((string) ($finding['approvalStatus'] ?? '') === 'pending' && !empty($finding['approvalId'])) {
            return;
        }
        $chain = is_array($this->governanceConfig()['finding']['approvalChain'] ?? null) ? $this->governanceConfig()['finding']['approvalChain'] : [];
        if (($chain['enabled'] ?? false) !== true) {
            return;
        }
        $steps = [];
        foreach ((is_array($chain['steps'] ?? null) ? $chain['steps'] : []) as $step) {
            if (!is_array($step)) {
                continue;
            }
            $steps[] = [
                'name' => (string) ($step['name'] ?? 'Approval'),
                'approverType' => (string) ($step['approverType'] ?? 'role'),
                'approverId' => (string) ($step['approverId'] ?? ''),
            ];
        }
        if ($steps === []) {
            return;
        }
        try {
            $approval = $this->approvalService->supersedeForParent($ctx, 'governance_finding', (string) $finding['id'], [
                'chainName' => (string) ($chain['chainName'] ?? 'Governing-body risk acceptance'),
                'title' => 'Finding risk acceptance: ' . (string) ($finding['reference'] ?? $finding['id']),
                'mode' => (string) ($chain['mode'] ?? 'single'),
                'steps' => $steps,
                'dueAt' => (string) ($finding['dueDate'] ?? ''),
            ], true);
            $finding['approvalId'] = $approval['approval']['id'] ?? null;
            $finding['approvalStatus'] = $approval['approval']['status'] ?? 'pending';
            $finding['events'][] = [
                'id' => Ids::new('gfe'), 'type' => 'approval_chain_requested', 'at' => Dates::now(),
                'byId' => $ctx->user->id, 'byName' => $ctx->user->name,
                'summary' => 'Shared approval chain requested for governing-body risk acceptance.',
                'meta' => ['approvalId' => $finding['approvalId'], 'stepCount' => count($steps)],
            ];
            if (count($finding['events']) > self::MAX_EVENTS) {
                $finding['events'] = array_slice($finding['events'], -self::MAX_EVENTS);
            }
        } catch (Throwable $e) {
            $finding['events'][] = [
                'id' => Ids::new('gfe'), 'type' => 'approval_chain_request_failed', 'at' => Dates::now(),
                'byId' => $ctx->user->id, 'byName' => $ctx->user->name,
                'summary' => 'Shared approval chain could not be created: ' . $e->getMessage(),
                'meta' => [],
            ];
        }
    }

    /**
     * Apply a final shared-approval-chain decision to a finding (called by
     * ApprovalService when the governing-body chain is approved/rejected).
     *
     * @return array<string,mixed>
     */
    public function applyFindingApprovalDecision(AuthContextDTO $ctx, string $findingId, string $decision, string $note, string $approvalId): array
    {
        $tenantId = $ctx->tenant->id;
        $finding = $this->findFindingOrFail($tenantId, $findingId);
        if (($finding['status'] ?? '') === 'closed') {
            return ['applied' => false, 'reason' => 'finding_closed'];
        }
        $now = Dates::now();
        $finding['approvalStatus'] = $decision === 'approved' ? 'approved' : 'rejected';
        if ($decision === 'approved') {
            $finding['status'] = 'accepted';
            $finding['events'][] = [
                'id' => Ids::new('gfe'), 'type' => 'accepted_via_approval_chain', 'at' => $now,
                'byId' => $ctx->user->id, 'byName' => $ctx->user->name,
                'summary' => 'Governing-body risk acceptance recorded via shared approval chain' . ($note !== '' ? ': ' . $note : '.'),
                'meta' => ['approvalId' => $approvalId, 'note' => $note],
            ];
            $auditAction = 'finding_board_accepted';
            $status = 'accepted';
        } else {
            $finding['status'] = 'open';
            $finding['events'][] = [
                'id' => Ids::new('gfe'), 'type' => 'rejected_via_approval_chain', 'at' => $now,
                'byId' => $ctx->user->id, 'byName' => $ctx->user->name,
                'summary' => 'Governing-body risk acceptance rejected via shared approval chain' . ($note !== '' ? ': ' . $note : '.'),
                'meta' => ['approvalId' => $approvalId, 'note' => $note],
            ];
            $auditAction = 'finding_board_rejected';
            $status = 'open';
        }
        if (count($finding['events']) > self::MAX_EVENTS) {
            $finding['events'] = array_slice($finding['events'], -self::MAX_EVENTS);
        }
        $finding['updatedAt'] = $now;
        $this->upsertTenantItem($tenantId, self::FINDING_FILE, $finding, self::MAX_FINDINGS);
        $this->appendAudit($tenantId, $ctx->user->id, $ctx->user->name, $auditAction, 'finding', $findingId, [
            'note' => $note, 'approvalId' => $approvalId, 'status' => $status,
        ]);
        return ['applied' => true, 'status' => $status, 'finding' => $this->findingSummary($finding, $now, $ctx)];
    }

    /** @return array<string,mixed> */
    public function findingParent(AuthContextDTO $ctx, string $findingId): array
    {
        $tenantId = $ctx->tenant->id;
        $finding = $this->findFindingOrFail($tenantId, $findingId);
        $assessmentsById = [];
        foreach ($this->allAssessments($tenantId) as $assessment) {
            $assessmentsById[(string) ($assessment['id'] ?? '')] = $assessment;
        }
        if (!$this->canView($ctx) && !$this->findingAccessible($ctx, $finding, $assessmentsById)) {
            throw HttpException::forbidden('You do not have access to this governance finding.');
        }
        return [
            'type' => 'governance_finding',
            'id' => $findingId,
            'reference' => (string) ($finding['reference'] ?? ''),
            'title' => (string) ($finding['title'] ?? ''),
            'createdById' => $finding['createdById'] ?? null,
        ];
    }

    /** @return array<string,mixed> */
    public function assessmentParent(AuthContextDTO $ctx, string $assessmentId): array
    {
        $tenantId = $ctx->tenant->id;
        $assessment = $this->findAssessmentOrFail($tenantId, $assessmentId);
        if (!$this->assessmentAccessible($ctx, $assessment)) {
            throw HttpException::forbidden('You do not have access to this governance assessment.');
        }
        return [
            'type' => 'governance_assessment',
            'id' => $assessmentId,
            'reference' => (string) ($assessment['reference'] ?? ''),
            'title' => (string) ($assessment['title'] ?? ''),
            'createdById' => $assessment['createdById'] ?? null,
        ];
    }

    /**
     * Apply a final shared-approval-chain decision to an assessment. Called by
     * ApprovalService when the configured chain reaches approved/rejected.
     *
     * @return array<string,mixed>
     */
    public function applyApprovalChainDecision(AuthContextDTO $ctx, string $assessmentId, string $decision, string $note, string $approvalId): array
    {
        $tenantId = $ctx->tenant->id;
        $assessment = $this->findAssessmentOrFail($tenantId, $assessmentId);
        if (!in_array((string) ($assessment['status'] ?? ''), ['submitted', 'in_review'], true)) {
            return ['applied' => false, 'status' => $assessment['status'] ?? null];
        }
        $now = Dates::now();
        if ($decision === 'rejected') {
            $assessment['status'] = 'rejected';
            $assessment['rejectedAt'] = $now;
            $assessment['reviewedAt'] = $now;
            $assessment['reviewedById'] = $ctx->user->id;
            $assessment['reviewedByName'] = $ctx->user->name;
            $assessment['approvalStatus'] = 'rejected';
            $this->appendAssessmentEvent($assessment, 'rejected_via_approval_chain', $ctx, 'Assessment rejected via shared approval chain: ' . $note, [
                'note' => $note, 'approvalId' => $approvalId,
            ]);
            $this->saveAssessment($assessment);
            $this->appendAudit($tenantId, $ctx->user->id, $ctx->user->name, 'assessment_rejected', 'assessment', $assessmentId, [
                'note' => $note, 'approvalId' => $approvalId,
            ]);
            return ['applied' => true, 'status' => 'rejected'];
        }
        if ($decision !== 'approved') {
            return ['applied' => false, 'reason' => 'unsupported_decision'];
        }
        if (!empty($assessment['requiresBoardApproval']) && !$this->canApprove($ctx)) {
            throw HttpException::forbidden('High residual risk requires governing-body approval.', 'governance_board_approval_required');
        }
        $evidence = is_array($assessment['evidence'] ?? null) ? $assessment['evidence'] : [];
        if (($evidence['nodeId'] ?? '') === '' || ($evidence['revisionId'] ?? '') === '') {
            throw HttpException::conflict('The assessment evidence snapshot is missing; resubmission is required.', 'governance_evidence_unavailable');
        }
        try {
            $finalized = $this->drawers->finalizeGovernanceEvidenceSnapshot(
                $tenantId, (string) $evidence['nodeId'], (string) $evidence['revisionId'],
                $note !== '' ? $note : 'Approved governance assessment ' . (string) $assessment['reference'] . ' via shared approval chain',
                $ctx->user->id, $ctx->user->name
            );
        } catch (Throwable $e) {
            throw HttpException::conflict('The approved evidence manifest could not be verified in Doc Drawer: ' . $e->getMessage(), 'governance_evidence_unavailable');
        }
        $assessment['evidence'] = array_merge($evidence, $finalized, ['verified' => true]);
        $assessment['status'] = 'approved';
        $assessment['approvedAt'] = $now;
        $assessment['approvedById'] = $ctx->user->id;
        $assessment['approvedByName'] = $ctx->user->name;
        $assessment['reviewedAt'] = $now;
        $assessment['reviewedById'] = $ctx->user->id;
        $assessment['reviewedByName'] = $ctx->user->name;
        $assessment['approvalStatus'] = 'approved';
        $this->appendAssessmentEvent($assessment, 'approved_via_approval_chain', $ctx, 'Assessment approved via shared approval chain; evidence manifest registered and verified.', [
            'note' => $note, 'approvalId' => $approvalId,
            'manifestId' => $finalized['manifestId'] ?? null, 'manifestHash' => $finalized['manifestHash'] ?? null,
        ]);
        $this->saveAssessment($assessment);
        $this->appendAudit($tenantId, $ctx->user->id, $ctx->user->name, 'assessment_approve', 'assessment', $assessmentId, [
            'note' => $note, 'approvalId' => $approvalId, 'status' => 'approved',
        ]);
        return ['applied' => true, 'status' => 'approved', 'manifestId' => $finalized['manifestId'] ?? null];
    }

    /** @param array<string,mixed> $input @return array<string,mixed> */
    public function createTaskFromFinding(AuthContextDTO $ctx, string $findingId, array $input = []): array
    {
        $tenantId = $ctx->tenant->id;
        $finding = $this->findFindingOrFail($tenantId, $findingId);
        if (!$this->authorization()->can($ctx, 'governance_compliance_finding', 'create_task', GovernancePolicies::findingObject($finding, false))) {
            throw HttpException::forbidden('Only governance managers, risk managers or reviewers can create remediation tasks for findings.');
        }
        if ($this->tasks === null) {
            throw HttpException::conflict('The workflow task service is not available.', 'governance_task_unavailable');
        }
        $title = trim((string) ($input['title'] ?? ''));
        if ($title === '') {
            $title = 'Remediate: ' . (string) ($finding['title'] ?? '');
        }
        if (mb_strlen($title) > 200) {
            $title = mb_substr($title, 0, 200);
        }
        $description = trim((string) ($input['description'] ?? ''));
        if ($description === '') {
            $description = trim((string) ($finding['reference'] ?? '') . ' - ' . (string) ($finding['description'] ?? ''));
        }
        if (mb_strlen($description) > 4000) {
            $description = mb_substr($description, 0, 4000);
        }
        $assigneeRaw = trim((string) ($input['assigneeId'] ?? ($finding['ownerId'] ?? '')));
        $assigneeId = '';
        if ($assigneeRaw !== '') {
            $owner = $this->users->findById($assigneeRaw);
            if ($owner !== null && $owner->tenantId === $tenantId && $owner->active) {
                $assigneeId = $owner->id;
            }
        }
        $dueAt = trim((string) ($input['dueAt'] ?? ''));
        if ($dueAt === '' && ($finding['dueDate'] ?? null) !== null && ($finding['dueDate'] ?? '') !== '') {
            $dueAt = (string) $finding['dueDate'];
        }
        $payload = [
            'parentType' => 'governance_finding',
            'parentId' => $findingId,
            'title' => $title,
            'description' => $description,
            'status' => 'todo',
            'assigneeId' => $assigneeId !== '' ? $assigneeId : null,
            'groupId' => null,
            'dueAt' => $dueAt !== '' ? $dueAt : null,
            'checklist' => [
                ['label' => 'Review finding evidence and root cause'],
                ['label' => 'Implement remediation and record evidence'],
                ['label' => 'Verify effectiveness and close finding'],
            ],
        ];
        $result = $this->tasks->create($ctx, $payload);
        $task = $result['task'] ?? [];
        $taskId = (string) ($task['id'] ?? '');
        $linked = is_array($finding['linkedTaskIds'] ?? null) ? $finding['linkedTaskIds'] : [];
        if ($taskId !== '' && !in_array($taskId, $linked, true)) {
            $linked[] = $taskId;
        }
        $finding['linkedTaskIds'] = array_values($linked);
        $finding['events'][] = [
            'id' => Ids::new('gfe'), 'type' => 'task_linked', 'at' => Dates::now(),
            'byId' => $ctx->user->id, 'byName' => $ctx->user->name,
            'summary' => 'Remediation task ' . $taskId . ' created.', 'meta' => ['taskId' => $taskId],
        ];
        $finding['updatedAt'] = Dates::now();
        $this->upsertTenantItem($tenantId, self::FINDING_FILE, $finding, self::MAX_FINDINGS);
        $this->appendAudit($tenantId, $ctx->user->id, $ctx->user->name, 'finding_task_linked', 'finding', $findingId, ['taskId' => $taskId]);
        return [
            'finding' => $this->findingSummary($finding, Dates::now(), $ctx),
            'task' => $task,
            'parent' => $result['parent'] ?? null,
        ];
    }

    /** @return array<string,mixed> */
    private function findFindingOrFail(string $tenantId, string $id): array
    {
        foreach ($this->allFindings($tenantId) as $row) {
            if ((string) ($row['id'] ?? '') === $id) {
                return $row;
            }
        }
        throw HttpException::notFound('Governance finding not found.', 'governance_finding_not_found');
    }

    /** @param array<int,array<string,mixed>> $rows @return array<int,array<string,mixed>> */
    private function schedulesPayload(AuthContextDTO $ctx, array $rows): array
    {
        $tenantId = $ctx->tenant->id;
        $now = Dates::now();
        $out = [];
        foreach ($rows as $row) {
            $template = $this->templateDefinition($tenantId, (string) ($row['templateId'] ?? ''));
            $nextDue = (string) ($row['nextDueAt'] ?? '');
            $row['templateTitle'] = $template['title'] ?? (string) ($row['templateId'] ?? '');
            $row['templateDefaultIntervalMonths'] = (int) ($template['defaultIntervalMonths'] ?? 12);
            $row['upcoming'] = ($row['active'] ?? true) && $nextDue !== '' && !Dates::isPast($nextDue, $now);
            $row['overdue'] = ($row['active'] ?? true) && $nextDue !== '' && Dates::isPast($nextDue, $now);
            $row['due'] = $row['upcoming'];
            $row['access'] = $this->authorization()->accessMap($ctx, 'governance_compliance_schedule', GovernancePolicies::scheduleObject($row + ['tenantId' => $tenantId]));
            $out[] = $row;
        }
        usort($out, static fn (array $a, array $b): int => strcmp((string) ($a['nextDueAt'] ?? '9999'), (string) ($b['nextDueAt'] ?? '9999')));
        return $out;
    }

    /**
     * Configured schedule presets (for example the yearly service-owner
     * compliance checklist bundle: pre-PIA screening, CIA classification and
     * ITIL 4 governance review).
     *
     * @return array<int,array<string,mixed>>
     */
    public function schedulePresets(string $tenantId): array
    {
        $out = [];
        $raw = $this->governanceConfig()['assessment']['schedulePresets'] ?? [];
        foreach ((is_array($raw) ? $raw : []) as $preset) {
            if (!is_array($preset) || !isset($preset['id'], $preset['templateIds'])) {
                continue;
            }
            $templates = [];
            foreach ((is_array($preset['templateIds']) ? $preset['templateIds'] : []) as $templateId) {
                $template = $this->templateDefinition($tenantId, (string) $templateId);
                if ($template === null) {
                    continue;
                }
                $framework = $this->framework($tenantId, (string) $template['frameworkId']);
                $templates[] = [
                    'id' => (string) $template['id'],
                    'title' => (string) $template['title'],
                    'version' => (int) $template['version'],
                    'frameworkId' => (string) $template['frameworkId'],
                    'frameworkLabel' => (string) ($framework['label'] ?? $template['frameworkId']),
                    'frameworkActive' => (bool) ($framework['active'] ?? false),
                    'defaultIntervalMonths' => (int) ($template['defaultIntervalMonths'] ?? 12),
                ];
            }
            $out[] = [
                'id' => (string) $preset['id'],
                'label' => (string) ($preset['label'] ?? $preset['id']),
                'description' => (string) ($preset['description'] ?? ''),
                'templateIds' => array_values(array_map('strval', is_array($preset['templateIds']) ? $preset['templateIds'] : [])),
                'templates' => $templates,
                'scopeTypes' => is_array($preset['scopeTypes'] ?? null) ? array_values(array_map('strval', $preset['scopeTypes'])) : ['service'],
                'interval' => (string) ($preset['interval'] ?? 'yearly'),
                'dueInDays' => max(0, (int) ($preset['dueInDays'] ?? 30)),
                'dueTimeLocal' => (string) ($preset['dueTimeLocal'] ?? '09:00'),
            ];
        }
        return $out;
    }

    /** @return array<string,mixed> */
    public function listSchedules(AuthContextDTO $ctx): array
    {
        $this->requireView($ctx);
        $rows = $this->schedulesPayload($ctx, $this->allSchedules($ctx->tenant->id));
        return [
            'items' => $rows,
            'total' => count($rows),
            'presets' => $this->schedulePresets($ctx->tenant->id),
            'permissions' => $this->permissionPayload($ctx),
            'access' => $this->accessPayload($ctx),
        ];
    }

    /** @return array{interval:string,intervalDays:?int} */
    private function intervalForMonths(int $months): array
    {
        $months = max(1, min(120, $months));
        if ($months === 1) {
            return ['interval' => 'monthly', 'intervalDays' => null];
        }
        if ($months === 3) {
            return ['interval' => 'quarterly', 'intervalDays' => null];
        }
        if ($months === 12) {
            return ['interval' => 'yearly', 'intervalDays' => null];
        }
        return ['interval' => 'custom', 'intervalDays' => max(1, min(3650, $months * 30))];
    }

    private function tenantTimezone(AuthContextDTO $ctx): \DateTimeZone
    {
        $name = trim((string) ($ctx->tenant->timezone ?? 'UTC'));
        try {
            return new \DateTimeZone($name !== '' ? $name : 'UTC');
        } catch (Throwable) {
            return new \DateTimeZone('UTC');
        }
    }

    /**
     * Normalize a schedule date. Date-only inputs are interpreted at 09:00 in
     * the tenant timezone and stored as UTC ISO; explicit date-times respect
     * their offset and are converted to UTC.
     */
    private function normalizeScheduleDue(AuthContextDTO $ctx, string $raw): ?string
    {
        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }
        $tz = $this->tenantTimezone($ctx);
        try {
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw) === 1) {
                $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $raw, $tz);
                if ($date === false || $date->format('Y-m-d') !== $raw) {
                    return null;
                }
                return $date->setTime(9, 0, 0)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.000\Z');
            }
            return (new \DateTimeImmutable($raw, $tz))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.000\Z');
        } catch (Throwable) {
            return null;
        }
    }

    private function presetDefaultDue(AuthContextDTO $ctx, int $dueInDays, string $dueTimeLocal): string
    {
        $tz = $this->tenantTimezone($ctx);
        $parts = explode(':', $dueTimeLocal);
        $hour = isset($parts[0]) && is_numeric($parts[0]) ? max(0, min(23, (int) $parts[0])) : 9;
        $minute = isset($parts[1]) && is_numeric($parts[1]) ? max(0, min(59, (int) $parts[1])) : 0;
        $local = (new \DateTimeImmutable('now', $tz))->modify('+' . max(0, $dueInDays) . ' days')->setTime($hour, $minute, 0);
        return $local->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.000\Z');
    }

    /** @param array<string,mixed> $input @return array<string,mixed> */
    public function createSchedule(AuthContextDTO $ctx, array $input): array
    {
        $this->requireManage($ctx);
        $tenantId = $ctx->tenant->id;
        $errors = [];
        $template = $this->templateDefinition($tenantId, trim((string) ($input['templateId'] ?? '')));
        if ($template === null) {
            $errors['templateId'] = 'Select a valid assessment template.';
        } else {
            $framework = $this->framework($tenantId, (string) $template['frameworkId']);
            if ($framework === null || !($framework['active'] ?? false)) {
                $errors['templateId'] = 'The template framework is not active for this tenant.';
            }
        }
        $subject = null;
        try {
            $subject = $this->resolveSubject($ctx, trim((string) ($input['subjectType'] ?? 'tenant')), trim((string) ($input['subjectId'] ?? '')), trim((string) ($input['subjectName'] ?? '')));
        } catch (HttpException $e) {
            $errors = array_merge($errors, $e->details['fields'] ?? ['subjectId' => $e->getMessage()]);
        }
        $defaults = $this->intervalForMonths((int) ($template['defaultIntervalMonths'] ?? 12));
        $interval = trim((string) ($input['interval'] ?? ''));
        $intervalDays = null;
        if ($interval === '') {
            $interval = $defaults['interval'];
            $intervalDays = $defaults['intervalDays'];
        }
        $intervals = array_keys($this->optionIds($tenantId, 'intervals', ['monthly', 'quarterly', 'yearly', 'one_off', 'event_triggered', 'custom']));
        if (!in_array($interval, $intervals, true)) {
            $errors['interval'] = 'Select a valid schedule interval.';
        }
        if ($interval === 'custom') {
            $intervalDays = array_key_exists('intervalDays', $input) && $input['intervalDays'] !== '' && $input['intervalDays'] !== null
                ? Input::int($input['intervalDays'])
                : $intervalDays;
            if ($intervalDays === null || $intervalDays < 1 || $intervalDays > 3650) {
                $errors['intervalDays'] = 'Custom interval must be between 1 and 3650 days.';
            }
        } else {
            $intervalDays = null;
        }
        $nextDueAt = trim((string) ($input['nextDueAt'] ?? ''));
        if ($nextDueAt === '') {
            $nextDueAt = $this->addDays(Dates::now(), 1);
        } else {
            $normalized = $this->normalizeScheduleDue($ctx, $nextDueAt);
            if ($normalized === null) {
                $errors['nextDueAt'] = 'Enter a valid next due date.';
            } else {
                $nextDueAt = $normalized;
            }
        }
        $assignedId = trim((string) ($input['assignedUserId'] ?? ''));
        if ($assignedId === '' && $subject !== null && ($subject['ownerId'] ?? null) !== null) {
            $assignedId = (string) $subject['ownerId'];
        }
        $assigned = null;
        if ($assignedId !== '') {
            $assigned = $this->users->findById($assignedId);
            if ($assigned === null || $assigned->tenantId !== $tenantId || !$assigned->active) {
                $errors['assignedUserId'] = 'Select an active user from this tenant.';
            }
        }
        $title = trim((string) ($input['title'] ?? ''));
        if ($title === '' && $template !== null && $subject !== null) {
            $title = (string) $template['title'] . ' - ' . (string) $subject['name'];
        }
        if (mb_strlen($title) < 2 || mb_strlen($title) > 240) {
            $errors['title'] = 'Schedule title must be between 2 and 240 characters.';
        }
        $presetId = trim((string) ($input['presetId'] ?? ''));
        if (mb_strlen($presetId) > 80) {
            $errors['presetId'] = 'Preset id must be 80 characters or fewer.';
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $now = Dates::now();
        $id = Ids::new('gsc');
        $row = [
            'id' => $id,
            'tenantId' => $tenantId,
            'title' => $title,
            'templateId' => (string) $template['id'],
            'templateVersion' => (int) $template['version'],
            'subject' => $subject,
            'interval' => $interval,
            'intervalDays' => $intervalDays,
            'presetId' => $presetId !== '' ? $presetId : null,
            'assignedUserId' => $assigned?->id,
            'assignedUserName' => $assigned?->name,
            'active' => true,
            'nextDueAt' => $nextDueAt,
            'lastRunAt' => null,
            'lastPeriodKey' => null,
            'createdById' => $ctx->user->id,
            'createdByName' => $ctx->user->name,
            'createdAt' => $now,
            'updatedAt' => $now,
        ];
        $this->upsertTenantItem($tenantId, self::SCHEDULE_FILE, $row, self::MAX_SCHEDULES);
        $this->appendAudit($tenantId, $ctx->user->id, $ctx->user->name, 'schedule_created', 'schedule', $id, [
            'templateId' => $template['id'], 'interval' => $interval, 'nextDueAt' => $nextDueAt, 'presetId' => $row['presetId'],
        ]);
        return ['schedule' => $row, 'schedules' => $this->schedulesPayload($ctx, $this->allSchedules($tenantId))];
    }

    /**
     * Apply a configured schedule preset (for example the yearly service-owner
     * checklist bundle). Idempotent for active schedules already created for
     * the same preset + subject + template.
     *
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function applySchedulePreset(AuthContextDTO $ctx, string $presetId, array $input): array
    {
        $this->requireManage($ctx);
        $tenantId = $ctx->tenant->id;
        $preset = null;
        foreach ($this->schedulePresets($tenantId) as $candidate) {
            if ($candidate['id'] === $presetId) {
                $preset = $candidate;
                break;
            }
        }
        if ($preset === null) {
            throw HttpException::notFound('Governance schedule preset not found.', 'governance_schedule_preset_not_found');
        }
        $errors = [];
        $subjectType = trim((string) ($input['subjectType'] ?? ($preset['scopeTypes'][0] ?? 'service')));
        if ($preset['scopeTypes'] !== [] && !in_array($subjectType, $preset['scopeTypes'], true)) {
            $errors['subjectType'] = 'Select a subject type supported by this preset: ' . implode(', ', $preset['scopeTypes']) . '.';
        }
        $subject = null;
        try {
            $subject = $this->resolveSubject($ctx, $subjectType, trim((string) ($input['subjectId'] ?? '')), trim((string) ($input['subjectName'] ?? '')));
        } catch (HttpException $e) {
            $errors = array_merge($errors, $e->details['fields'] ?? ['subjectId' => $e->getMessage()]);
        }
        $interval = trim((string) ($input['interval'] ?? ''));
        if ($interval === '') {
            $interval = (string) ($preset['interval'] ?? 'yearly');
        }
        $intervals = array_keys($this->optionIds($tenantId, 'intervals', ['monthly', 'quarterly', 'yearly', 'one_off', 'event_triggered', 'custom']));
        if (!in_array($interval, $intervals, true)) {
            $errors['interval'] = 'Select a valid schedule interval.';
        }
        $intervalDays = null;
        if ($interval === 'custom') {
            $intervalDays = Input::int($input['intervalDays'] ?? null);
            if ($intervalDays === null || $intervalDays < 1 || $intervalDays > 3650) {
                $errors['intervalDays'] = 'Custom interval must be between 1 and 3650 days.';
            }
        }
        $nextDueAt = trim((string) ($input['nextDueAt'] ?? ''));
        if ($nextDueAt === '') {
            $nextDueAt = $this->presetDefaultDue($ctx, (int) $preset['dueInDays'], (string) $preset['dueTimeLocal']);
        } else {
            $normalized = $this->normalizeScheduleDue($ctx, $nextDueAt);
            if ($normalized === null) {
                $errors['nextDueAt'] = 'Enter a valid next due date.';
            } else {
                $nextDueAt = $normalized;
            }
        }
        $assignedId = trim((string) ($input['assignedUserId'] ?? ''));
        if ($assignedId === '' && $subject !== null && ($subject['ownerId'] ?? null) !== null) {
            $assignedId = (string) $subject['ownerId'];
        }
        $assigned = null;
        if ($assignedId !== '') {
            $assigned = $this->users->findById($assignedId);
            if ($assigned === null || $assigned->tenantId !== $tenantId || !$assigned->active) {
                $errors['assignedUserId'] = 'Select an active user from this tenant.';
            }
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $activeTemplates = [];
        foreach ($preset['templates'] as $templateInfo) {
            if (!($templateInfo['frameworkActive'] ?? false)) {
                $errors['templateId'] = 'Template framework is not active: ' . $templateInfo['id'];
                continue;
            }
            $activeTemplates[] = $templateInfo;
        }
        if ($activeTemplates === []) {
            throw HttpException::validation(['templateId' => 'No templates are available for this preset.']);
        }
        $existingSchedules = $this->allSchedules($tenantId);
        $created = [];
        $skipped = [];
        foreach ($activeTemplates as $templateInfo) {
            $templateId = (string) $templateInfo['id'];
            $existing = null;
            foreach ($existingSchedules as $schedule) {
                if (($schedule['active'] ?? true)
                    && (string) ($schedule['presetId'] ?? '') === $presetId
                    && (string) ($schedule['templateId'] ?? '') === $templateId
                    && (string) ($schedule['subject']['type'] ?? '') === (string) $subject['type']
                    && (string) ($schedule['subject']['id'] ?? '') === (string) $subject['id']) {
                    $existing = $schedule;
                    break;
                }
            }
            if ($existing !== null) {
                $skipped[] = $existing;
                continue;
            }
            $createdResult = $this->createSchedule($ctx, [
                'templateId' => $templateId,
                'subjectType' => (string) $subject['type'],
                'subjectId' => (string) $subject['id'],
                'subjectName' => (string) $subject['name'],
                'interval' => $interval,
                'intervalDays' => $intervalDays,
                'nextDueAt' => $nextDueAt,
                'assignedUserId' => $assigned?->id ?? '',
                'presetId' => $presetId,
                'title' => (string) $preset['label'] . ' - ' . (string) $templateInfo['title'] . ' - ' . (string) $subject['name'],
            ]);
            $created[] = $createdResult['schedule'];
            $existingSchedules[] = $createdResult['schedule'];
        }
        $this->appendAudit($tenantId, $ctx->user->id, $ctx->user->name, 'schedule_preset_applied', 'schedule', $presetId, [
            'subject' => $subject,
            'created' => array_column($created, 'id'),
            'skipped' => array_column($skipped, 'id'),
            'nextDueAt' => $nextDueAt,
        ]);
        return [
            'preset' => $preset,
            'subject' => $subject,
            'created' => $created,
            'skipped' => $skipped,
            'schedules' => $this->schedulesPayload($ctx, $this->allSchedules($tenantId)),
        ];
    }

    /** @param array<string,mixed> $input @return array<string,mixed> */
    public function updateSchedule(AuthContextDTO $ctx, string $id, array $input): array
    {
        $this->requireManage($ctx);
        $tenantId = $ctx->tenant->id;
        $row = null;
        foreach ($this->allSchedules($tenantId) as $schedule) {
            if ((string) ($schedule['id'] ?? '') === $id) {
                $row = $schedule;
                break;
            }
        }
        if ($row === null) {
            throw HttpException::notFound('Governance assessment schedule not found.', 'governance_schedule_not_found');
        }
        if (array_key_exists('active', $input)) {
            $row['active'] = Input::bool($input['active'], (bool) ($row['active'] ?? true));
        }
        if (array_key_exists('title', $input)) {
            $title = trim((string) $input['title']);
            if (mb_strlen($title) < 2 || mb_strlen($title) > 240) {
                throw HttpException::validation(['title' => 'Schedule title must be between 2 and 240 characters.']);
            }
            $row['title'] = $title;
        }
        if (array_key_exists('nextDueAt', $input)) {
            $ts = strtotime((string) $input['nextDueAt']);
            if ($ts === false) {
                throw HttpException::validation(['nextDueAt' => 'Enter a valid next due date.']);
            }
            $row['nextDueAt'] = gmdate('Y-m-d\TH:i:s.000Z', $ts);
        }
        if (array_key_exists('assignedUserId', $input)) {
            $assignedId = trim((string) $input['assignedUserId']);
            if ($assignedId === '') {
                $row['assignedUserId'] = null;
                $row['assignedUserName'] = null;
            } else {
                $user = $this->users->findById($assignedId);
                if ($user === null || $user->tenantId !== $tenantId || !$user->active) {
                    throw HttpException::validation(['assignedUserId' => 'Select an active user from this tenant.']);
                }
                $row['assignedUserId'] = $user->id;
                $row['assignedUserName'] = $user->name;
            }
        }
        $row['updatedAt'] = Dates::now();
        $this->upsertTenantItem($tenantId, self::SCHEDULE_FILE, $row, self::MAX_SCHEDULES);
        $this->appendAudit($tenantId, $ctx->user->id, $ctx->user->name, 'schedule_updated', 'schedule', $id, ['fields' => array_keys($input)]);
        return ['schedule' => $row, 'schedules' => $this->schedulesPayload($ctx, $this->allSchedules($tenantId))];
    }

    /** @param array<string,mixed> $input @return array<string,mixed> */
    public function runSchedules(AuthContextDTO $ctx, array $input = []): array
    {
        $this->requireManage($ctx);
        $tenantId = $ctx->tenant->id;
        $summary = $this->runSchedulesSystem($tenantId, null);
        $this->appendAudit($tenantId, $ctx->user->id, $ctx->user->name, 'schedules_run', 'schedule', 'all', $summary);
        return $summary;
    }

    /** @return array<string,mixed> */
    public function runSchedulesSystem(string $tenantId, ?string $now = null): array
    {
        $nowIso = $now !== null && strtotime($now) !== false ? gmdate('Y-m-d\TH:i:s.000\Z', (int) strtotime($now)) : Dates::now();
        $nowTs = (int) strtotime($nowIso);
        $created = [];
        $skipped = [];
        foreach ($this->allSchedules($tenantId) as $schedule) {
            if (!($schedule['active'] ?? true)) {
                continue;
            }
            $interval = (string) ($schedule['interval'] ?? 'yearly');
            if ($interval === 'event_triggered') {
                continue;
            }
            $dueAt = (string) ($schedule['nextDueAt'] ?? '');
            $dueTs = $dueAt !== '' ? strtotime($dueAt) : false;
            if ($dueTs === false || $dueTs > $nowTs) {
                continue;
            }
            $periodKey = $this->schedulePeriodKey($interval, $dueAt, (string) $schedule['id']);
            $existing = null;
            foreach ($this->allAssessments($tenantId) as $assessment) {
                if ((string) ($assessment['scheduleId'] ?? '') === (string) $schedule['id'] && (string) ($assessment['periodKey'] ?? '') === $periodKey) {
                    $existing = $assessment;
                    break;
                }
            }
            if ($existing === null) {
                $template = $this->templateDefinition($tenantId, (string) ($schedule['templateId'] ?? ''), (int) ($schedule['templateVersion'] ?? 1));
                if ($template !== null) {
                    $framework = $this->framework($tenantId, (string) $template['frameworkId']);
                    if ($framework !== null && ($framework['active'] ?? false)) {
                        $subject = is_array($schedule['subject'] ?? null) ? $schedule['subject'] : ['id' => $tenantId, 'type' => 'tenant', 'name' => $tenantId, 'ownerId' => null, 'ownerName' => null, 'ownerEmail' => null];
                        $assigned = null;
                        if (($schedule['assignedUserId'] ?? null) !== null) {
                            $assigned = $this->users->findById((string) $schedule['assignedUserId']);
                        } elseif (($subject['ownerId'] ?? null) !== null) {
                            $assigned = $this->users->findById((string) $subject['ownerId']);
                        }
                        $assessment = $this->createScheduledAssessment($tenantId, $schedule, $template, $framework, $subject, $assigned, $periodKey, $nowIso);
                        $this->upsertTenantItem($tenantId, self::ASSESSMENT_FILE, $assessment, self::MAX_ASSESSMENTS);
                        $this->appendAudit($tenantId, 'system', 'Governance scheduler', 'assessment_scheduled', 'assessment', (string) $assessment['id'], ['scheduleId' => $schedule['id'], 'periodKey' => $periodKey]);
                        $created[] = [
                            'assessmentId' => $assessment['id'],
                            'reference' => $assessment['reference'],
                            'scheduleId' => $schedule['id'],
                            'periodKey' => $periodKey,
                            'title' => $assessment['title'],
                        ];
                    }
                }
            } else {
                $skipped[] = ['scheduleId' => $schedule['id'], 'periodKey' => $periodKey, 'reason' => 'already_created'];
            }
            $schedule['lastRunAt'] = $nowIso;
            $schedule['lastPeriodKey'] = $periodKey;
            if ($interval === 'one_off') {
                $schedule['active'] = false;
                $schedule['nextDueAt'] = null;
            } else {
                $schedule['nextDueAt'] = $this->advanceScheduleDue($interval, $dueAt, $schedule['intervalDays'] ?? null);
            }
            $schedule['updatedAt'] = Dates::now();
            $this->upsertTenantItem($tenantId, self::SCHEDULE_FILE, $schedule, self::MAX_SCHEDULES);
        }
        $reminderSummary = $this->processAssessmentReminders($tenantId, $nowIso, $nowTs);
        return [
            'tenantId' => $tenantId,
            'runAt' => $nowIso,
            'created' => $created,
            'createdCount' => count($created),
            'skipped' => $skipped,
            'reminders' => $reminderSummary['reminders'],
            'escalations' => $reminderSummary['escalations'],
        ];
    }

    /**
     * Queue idempotent due-soon reminders and overdue/unassigned escalations
     * through the outbox. References only; no answers or evidence content.
     *
     * @return array{reminders:int,escalations:int}
     */
    private function processAssessmentReminders(string $tenantId, string $nowIso, int $nowTs): array
    {
        $summary = ['reminders' => 0, 'escalations' => 0];
        if ($this->notifications === null) {
            return $summary;
        }
        $tenant = $this->tenants?->find($tenantId);
        if ($tenant === null) {
            return $summary;
        }
        $reminderDays = max(1, (int) ($this->governanceConfig()['assessment']['reminderDaysBefore'] ?? 3));
        $reminderWindow = $reminderDays * 86400;
        $usersById = [];
        $escalationRecipients = [];
        foreach ($this->users->forTenant($tenantId) as $user) {
            $usersById[$user->id] = $user;
            if (!$user->active) {
                continue;
            }
            foreach (['core:governance_manager', 'core:governance_board', 'core:tenant_administrator'] as $role) {
                if (in_array($role, $user->roles, true)) {
                    $escalationRecipients[$user->email] = $user;
                    break;
                }
            }
        }
        $escalationRecipients = array_values($escalationRecipients);
        foreach ($this->allAssessments($tenantId) as $assessment) {
            if (!in_array((string) ($assessment['status'] ?? ''), ['draft', 'submitted', 'in_review', 'changes_requested'], true)) {
                continue;
            }
            $dueAt = (string) ($assessment['dueAt'] ?? '');
            $dueTs = $dueAt !== '' ? strtotime($dueAt) : false;
            if ($dueTs === false) {
                continue;
            }
            $state = is_array($assessment['reminderState'] ?? null) ? $assessment['reminderState'] : [];
            $changed = false;
            $recipient = null;
            $assignedId = (string) ($assessment['assignedToId'] ?? '');
            $ownerId = (string) ($assessment['owner']['id'] ?? '');
            foreach ([$assignedId, $ownerId] as $candidateId) {
                if ($candidateId !== '' && isset($usersById[$candidateId]) && $usersById[$candidateId]->active) {
                    $recipient = $usersById[$candidateId];
                    break;
                }
            }
            $reference = (string) ($assessment['reference'] ?? $assessment['id'] ?? '');
            if ($dueTs < $nowTs) {
                $day = gmdate('Y-m-d', $nowTs);
                $reminderKey = 'overdue_reminder:' . $day;
                if (!isset($state[$reminderKey]) && $recipient !== null) {
                    $sent = $this->notifications->queueGovernanceMessage(
                        $tenant, $recipient->email, $recipient->name, 'governance_assessment_overdue',
                        $reference,
                        'Governance assessment overdue: ' . $reference,
                        sprintf('The assessment "%s" was due on %s and is overdue. Please complete or update it in Governance.', (string) ($assessment['title'] ?? ''), $dueAt),
                        '/governance/compliance', 'Open governance assessments'
                    );
                    if ($sent !== null) {
                        $state[$reminderKey] = $nowIso;
                        $changed = true;
                        $summary['reminders']++;
                    }
                }
                $escalationKey = 'overdue_escalation:' . $day;
                if (!isset($state[$escalationKey]) && $escalationRecipients !== []) {
                    $sentAny = false;
                    foreach ($escalationRecipients as $escalator) {
                        $sent = $this->notifications->queueGovernanceMessage(
                            $tenant, $escalator->email, $escalator->name, 'governance_assessment_escalation',
                            $reference,
                            'Overdue governance assessment escalation: ' . $reference,
                            sprintf('Assessment "%s" (%s) is overdue and needs governance follow-up.', (string) ($assessment['title'] ?? ''), (string) ($assessment['subject']['name'] ?? '')),
                            '/governance/compliance', 'Open governance assessments'
                        );
                        if ($sent !== null) {
                            $sentAny = true;
                            $summary['escalations']++;
                        }
                    }
                    if ($sentAny) {
                        $state[$escalationKey] = $nowIso;
                        $changed = true;
                    }
                }
            } elseif ($dueTs <= $nowTs + $reminderWindow) {
                $dueKey = gmdate('Y-m-d', $dueTs);
                if ($recipient !== null) {
                    $key = 'due_soon_reminder:' . $dueKey;
                    if (!isset($state[$key])) {
                        $sent = $this->notifications->queueGovernanceMessage(
                            $tenant, $recipient->email, $recipient->name, 'governance_assessment_due_soon',
                            $reference,
                            'Governance assessment due soon: ' . $reference,
                            sprintf('Assessment "%s" is due on %s. Submit draft answers and evidence before the deadline.', (string) ($assessment['title'] ?? ''), $dueAt),
                            '/governance/compliance', 'Open governance assessments'
                        );
                        if ($sent !== null) {
                            $state[$key] = $nowIso;
                            $changed = true;
                            $summary['reminders']++;
                        }
                    }
                } else {
                    $key = 'unassigned_due_soon_escalation:' . $dueKey;
                    if (!isset($state[$key]) && $escalationRecipients !== []) {
                        $sentAny = false;
                        foreach ($escalationRecipients as $escalator) {
                            $sent = $this->notifications->queueGovernanceMessage(
                                $tenant, $escalator->email, $escalator->name, 'governance_assessment_unassigned',
                                $reference,
                                'Unowned governance assessment due soon: ' . $reference,
                                sprintf('Assessment "%s" has no active assigned respondent or owner and is due on %s.', (string) ($assessment['title'] ?? ''), $dueAt),
                                '/governance/compliance', 'Open governance assessments'
                            );
                            if ($sent !== null) {
                                $sentAny = true;
                                $summary['escalations']++;
                            }
                        }
                        if ($sentAny) {
                            $state[$key] = $nowIso;
                            $changed = true;
                        }
                    }
                }
            }
            if ($changed) {
                $assessment['reminderState'] = $state;
                $this->saveAssessment($assessment);
            }
        }
        return $summary;
    }

    /** @return array<string,mixed> */
    private function createScheduledAssessment(string $tenantId, array $schedule, array $template, array $framework, array $subject, mixed $assigned, string $periodKey, string $nowIso): array
    {
        $id = Ids::new('gas');
        $dueAt = $this->addDays($nowIso, 30);
        $title = (string) $schedule['title'] . ' - ' . $periodKey;
        if (mb_strlen($title) > 240) {
            $title = mb_substr($title, 0, 240);
        }
        return [
            'id' => $id,
            'tenantId' => $tenantId,
            'reference' => 'GAS-' . strtoupper(substr($id, 4, 8)),
            'title' => $title,
            'status' => 'draft',
            'frameworkId' => (string) $template['frameworkId'],
            'frameworkVersion' => (string) ($framework['version'] ?? ''),
            'frameworkLabel' => (string) ($framework['label'] ?? $template['frameworkId']),
            'templateId' => (string) $template['id'],
            'templateVersion' => (int) $template['version'],
            'templateTitle' => (string) $template['title'],
            'templateType' => (string) ($template['type'] ?? 'control_self_assessment'),
            'subject' => $subject,
            'owner' => [
                'id' => $subject['ownerId'] ?? null,
                'name' => $subject['ownerName'] ?? null,
                'email' => $subject['ownerEmail'] ?? null,
            ],
            'assignedToId' => $assigned?->id,
            'assignedToName' => $assigned?->name,
            'assignedToEmail' => $assigned?->email,
            'scheduleId' => (string) $schedule['id'],
            'periodKey' => $periodKey,
            'sourceAssessmentId' => null,
            'approvalId' => null,
            'approvalStatus' => null,
            'branchRule' => null,
            'linkedAssessmentIds' => [],
            'answers' => [],
            'riskScore' => null,
            'riskLevel' => null,
            'requiresBoardApproval' => false,
            'dueAt' => $dueAt,
            'submittedAt' => null, 'submittedById' => null, 'submittedByName' => null,
            'reviewedAt' => null, 'reviewedById' => null, 'reviewedByName' => null,
            'approvedAt' => null, 'approvedById' => null, 'approvedByName' => null,
            'changesRequestedAt' => null, 'rejectedAt' => null, 'withdrawnAt' => null,
            'evidence' => null,
            'events' => [[
                'id' => Ids::new('gae'), 'type' => 'scheduled', 'at' => Dates::now(),
                'byId' => 'system', 'byName' => 'Governance scheduler',
                'summary' => 'Assessment cycle created from schedule ' . (string) $schedule['title'] . '.',
                'meta' => ['scheduleId' => $schedule['id'], 'periodKey' => $periodKey],
            ]],
            'createdById' => 'system',
            'createdByName' => 'Governance scheduler',
            'createdAt' => Dates::now(),
            'updatedAt' => Dates::now(),
        ];
    }

    private function schedulePeriodKey(string $interval, string $dueAt, string $scheduleId): string
    {
        $ts = strtotime($dueAt) ?: time();
        return match ($interval) {
            'monthly' => gmdate('Y-m', $ts),
            'quarterly' => gmdate('Y', $ts) . '-Q' . ((int) floor(((int) gmdate('n', $ts) - 1) / 3) + 1),
            'yearly' => gmdate('Y', $ts),
            'one_off' => 'once',
            default => 'period-' . gmdate('Y-m-d', $ts),
        };
    }

    private function advanceScheduleDue(string $interval, string $dueAt, mixed $intervalDays = null): string
    {
        $ts = strtotime($dueAt) ?: time();
        try {
            $dt = (new \DateTimeImmutable('@' . $ts))->setTimezone(new \DateTimeZone('UTC'));
            $next = match ($interval) {
                'monthly' => $dt->modify('+1 month'),
                'quarterly' => $dt->modify('+3 months'),
                'yearly' => $dt->modify('+1 year'),
                default => $dt->modify('+' . max(1, (int) ($intervalDays ?? 1)) . ' days'),
            };
            return $next->format('Y-m-d\TH:i:s.000\Z');
        } catch (Throwable) {
            return $this->addDays(gmdate('Y-m-d\TH:i:s.000\Z', $ts), 30);
        }
    }

    /** @return array<string,mixed> */
    public function serviceDossiers(AuthContextDTO $ctx): array
    {
        $tenantId = $ctx->tenant->id;
        $now = Dates::now();
        $users = [];
        foreach ($this->users->forTenant($tenantId) as $user) {
            $users[$user->id] = $user;
        }
        $assessments = $this->allAssessments($tenantId);
        $findings = $this->allFindings($tenantId);
        $allSchedules = $this->allSchedules($tenantId);
        $allObligations = $this->mergedObligationRows($tenantId, true);
        $services = [];
        $exceptions = [];
        foreach ($this->assets->forTenant($tenantId) as $asset) {
            if ($asset->type !== 'service' && $asset->type !== 'application') {
                continue;
            }
            $dossierObject = GovernancePolicies::serviceDossierObject($tenantId, $asset->id, $asset->ownerId);
            if (!$this->authorization()->can($ctx, 'governance_service_dossier', 'read', $dossierObject)) {
                continue;
            }
            $owner = $asset->ownerId !== null ? ($users[$asset->ownerId] ?? null) : null;
            $serviceAssessments = array_values(array_filter($assessments, static fn (array $a): bool => in_array((string) ($a['subject']['type'] ?? ''), ['service', 'asset'], true) && (string) ($a['subject']['id'] ?? '') === $asset->id));
            $serviceFindings = array_values(array_filter($findings, static fn (array $f): bool => in_array((string) ($f['subject']['type'] ?? ''), ['service', 'asset'], true) && (string) ($f['subject']['id'] ?? '') === $asset->id));
            $openAssessments = array_values(array_filter($serviceAssessments, static fn (array $a): bool => in_array((string) ($a['status'] ?? ''), ['draft', 'submitted', 'in_review', 'changes_requested'], true)));
            $overdue = array_values(array_filter($openAssessments, fn (array $a): bool => $this->assessmentOverdue($a, $now)));
            $openFindings = array_values(array_filter($serviceFindings, static fn (array $f): bool => !in_array((string) ($f['status'] ?? ''), ['closed', 'accepted'], true)));
            $serviceSchedules = array_values(array_filter($allSchedules, static fn (array $s): bool => in_array((string) ($s['subject']['type'] ?? ''), ['service', 'asset'], true) && (string) ($s['subject']['id'] ?? '') === $asset->id));
            $serviceObligations = array_values(array_filter($allObligations, static fn (array $o): bool => empty($o['serviceIds']) || in_array($asset->id, $o['serviceIds'], true)));
            $activeSchedules = array_values(array_filter($serviceSchedules, static fn (array $s): bool => ($s['active'] ?? true)));
            $nextScheduleAt = null;
            foreach ($activeSchedules as $s) {
                $due = (string) ($s['nextDueAt'] ?? '');
                if ($due !== '' && ($nextScheduleAt === null || $due < $nextScheduleAt)) {
                    $nextScheduleAt = $due;
                }
            }
            $nextDue = $nextScheduleAt;
            foreach ($openAssessments as $a) {
                $due = (string) ($a['dueAt'] ?? '');
                if ($due !== '' && ($nextDue === null || $due < $nextDue)) {
                    $nextDue = $due;
                }
            }
            $schedulePresetIds = array_values(array_unique(array_filter(array_map(static fn (array $s): string => (string) ($s['presetId'] ?? ''), $activeSchedules))));
            $unowned = $asset->ownerId === null;
            if ($unowned) {
                $exceptions[] = ['type' => 'unowned_service', 'serviceId' => $asset->id, 'serviceName' => $asset->name, 'message' => 'Service has no accountable owner.'];
            }
            if ($overdue !== []) {
                $exceptions[] = ['type' => 'overdue_assessments', 'serviceId' => $asset->id, 'serviceName' => $asset->name, 'count' => count($overdue), 'message' => count($overdue) . ' overdue assessment(s).'];
            }
            $changed = [];
            foreach ($serviceAssessments as $a) {
                if (($a['owner']['id'] ?? null) !== $asset->ownerId) {
                    $changed[] = ['assessmentId' => $a['id'] ?? '', 'reference' => $a['reference'] ?? '', 'snapshotOwnerId' => $a['owner']['id'] ?? null, 'snapshotOwnerName' => $a['owner']['name'] ?? null, 'currentOwnerId' => $asset->ownerId, 'currentOwnerName' => $owner?->name];
                }
            }
            if ($changed !== []) {
                $exceptions[] = ['type' => 'owner_changed', 'serviceId' => $asset->id, 'serviceName' => $asset->name, 'count' => count($changed), 'message' => 'Assessment owner snapshot differs from current service owner.'];
            }
            $services[] = [
                'id' => $asset->id,
                'ciNumber' => $asset->ciNumber,
                'name' => $asset->name,
                'criticality' => $asset->criticality,
                'environment' => $asset->environment,
                'lifecycleStatus' => $asset->lifecycleStatus,
                'ownerId' => $asset->ownerId,
                'ownerName' => $owner?->name,
                'ownerEmail' => $owner?->email,
                'unowned' => $unowned,
                'assessmentCount' => count($serviceAssessments),
                'openAssessmentCount' => count($openAssessments),
                'overdueAssessmentCount' => count($overdue),
                'approvedAssessmentCount' => count(array_filter($serviceAssessments, static fn (array $a): bool => ($a['status'] ?? '') === 'approved')),
                'openFindingCount' => count($openFindings),
                'nextDueAt' => $nextDue,
                'nextScheduleAt' => $nextScheduleAt,
                'scheduleCount' => count($serviceSchedules),
                'activeScheduleCount' => count($activeSchedules),
                'schedulePresetIds' => $schedulePresetIds,
                'obligationCount' => count($serviceObligations),
                'clockObligationCount' => count(array_filter($serviceObligations, static fn (array $o): bool => !empty($o['notificationClocks']))),
                'maxRiskScore' => $this->maxRiskScore($serviceAssessments),
                'ownerChanged' => $changed !== [],
                'access' => $this->authorization()->accessMap($ctx, 'governance_service_dossier', $dossierObject),
            ];
        }
        usort($services, static fn (array $a, array $b): int => strcmp((string) ($b['overdueAssessmentCount'] + $b['openFindingCount'] + ($b['unowned'] ? 1 : 0)), (string) ($a['overdueAssessmentCount'] + $a['openFindingCount'] + ($a['unowned'] ? 1 : 0))) ?: strnatcasecmp((string) $a['name'], (string) $b['name']));
        if (!$this->canView($ctx)) {
            $exceptions = [];
        }
        return [
            'services' => $services,
            'exceptions' => $exceptions,
            'total' => count($services),
            'permissions' => $this->permissionPayload($ctx),
            'access' => $this->accessPayload($ctx),
        ];
    }

    /** @param array<int,array<string,mixed>> $assessments */
    private function maxRiskScore(array $assessments): ?int
    {
        $max = null;
        foreach ($assessments as $assessment) {
            $score = $assessment['riskScore'] ?? null;
            if (is_numeric($score) && ($max === null || (int) $score > $max)) {
                $max = (int) $score;
            }
        }
        return $max;
    }

    /** @return array<string,mixed> */
    public function serviceDossier(AuthContextDTO $ctx, string $serviceId): array
    {
        $tenantId = $ctx->tenant->id;
        $asset = $this->assets->find($tenantId, $serviceId);
        if ($asset === null || !in_array($asset->type, ['service', 'application'], true)) {
            throw HttpException::notFound('Governance service dossier not found.', 'governance_service_not_found');
        }
        $dossierObject = GovernancePolicies::serviceDossierObject($tenantId, $asset->id, $asset->ownerId);
        if (!$this->authorization()->can($ctx, 'governance_service_dossier', 'read', $dossierObject)) {
            throw HttpException::forbidden('You do not have access to this service compliance dossier.');
        }
        $owner = $asset->ownerId !== null ? $this->users->findById($asset->ownerId) : null;
        $snapshot = $this->profiles->snapshot($tenantId);
        $analysis = $this->profiles->analyzeService($asset, $snapshot);
        $assessments = array_values(array_filter($this->allAssessments($tenantId), static fn (array $a): bool => in_array((string) ($a['subject']['type'] ?? ''), ['service', 'asset'], true) && (string) ($a['subject']['id'] ?? '') === $asset->id));
        $assessmentIds = [];
        $assessmentsById = [];
        foreach ($assessments as $assessment) {
            $assessmentId = (string) ($assessment['id'] ?? '');
            $assessmentIds[$assessmentId] = true;
            $assessmentsById[$assessmentId] = $assessment;
        }
        $serviceSchedules = array_values(array_filter($this->allSchedules($tenantId), static fn (array $s): bool => in_array((string) ($s['subject']['type'] ?? ''), ['service', 'asset'], true) && (string) ($s['subject']['id'] ?? '') === $asset->id));
        $scheduleRows = $this->schedulesPayload($ctx, $serviceSchedules);
        $upcomingSchedules = array_values(array_filter($scheduleRows, static fn (array $s): bool => ($s['active'] ?? true)));
        $nextScheduleAt = $upcomingSchedules[0]['nextDueAt'] ?? null;
        $findings = array_values(array_filter($this->allFindings($tenantId), static function (array $f) use ($asset, $assessmentIds): bool {
            if (in_array((string) ($f['subject']['type'] ?? ''), ['service', 'asset'], true) && (string) ($f['subject']['id'] ?? '') === $asset->id) {
                return true;
            }
            return isset($assessmentIds[(string) ($f['assessmentId'] ?? '')]);
        }));
        $now = Dates::now();
        $assessmentRows = array_map(function (array $a) use ($now, $ctx): array {
            $summary = $this->assessmentSummary($a, $now, false);
            $summary['evidence'] = $a['evidence'] ?? null;
            $summary['access'] = $this->assessmentAccessMap($ctx, $a);
            return $summary;
        }, $assessments);
        usort($assessmentRows, static fn (array $a, array $b): int => strcmp((string) ($b['dueAt'] ?? ''), (string) ($a['dueAt'] ?? '')));
        $findingRows = array_map(fn (array $f): array => $this->findingSummary($f, $now, $ctx, $assessmentsById), $findings);
        $evidence = [];
        $ownershipChanged = [];
        foreach ($assessments as $assessment) {
            if (($assessment['evidence']['manifestId'] ?? null) !== null) {
                $manifest = $this->drawers->governanceEvidenceManifest($tenantId, (string) $assessment['evidence']['manifestId']);
                $evidence[] = [
                    'assessmentId' => $assessment['id'],
                    'reference' => $assessment['reference'],
                    'status' => $assessment['status'],
                    'drawerLink' => $assessment['evidence']['drawerLink'] ?? null,
                    'nodeId' => $assessment['evidence']['nodeId'] ?? null,
                    'revisionId' => $assessment['evidence']['revisionId'] ?? null,
                    'manifestId' => $assessment['evidence']['manifestId'],
                    'manifestHash' => $assessment['evidence']['manifestHash'] ?? null,
                    'verified' => (bool) ($manifest['verification']['active'] ?? false),
                    'manifestStatus' => $manifest['status'] ?? 'missing',
                ];
            }
            if (($assessment['owner']['id'] ?? null) !== $asset->ownerId) {
                $ownershipChanged[] = [
                    'assessmentId' => $assessment['id'],
                    'reference' => $assessment['reference'],
                    'status' => $assessment['status'],
                    'snapshotOwnerId' => $assessment['owner']['id'] ?? null,
                    'snapshotOwnerName' => $assessment['owner']['name'] ?? null,
                ];
            }
        }
        $openAssessments = array_values(array_filter($assessmentRows, static fn (array $a): bool => in_array((string) ($a['status'] ?? ''), ['draft', 'submitted', 'in_review', 'changes_requested'], true)));
        $overdueAssessments = array_values(array_filter($openAssessments, static fn (array $a): bool => !empty($a['overdue'])));
        $openFindings = array_values(array_filter($findingRows, static fn (array $f): bool => !in_array((string) ($f['status'] ?? ''), ['closed', 'accepted'], true)));
        $overdueFindings = array_values(array_filter($openFindings, static fn (array $f): bool => !empty($f['overdue'])));
        $applicableObligations = array_values(array_filter(
            $this->mergedObligationRows($tenantId, true),
            static fn (array $o): bool => empty($o['serviceIds']) || in_array($asset->id, $o['serviceIds'], true)
        ));
        $frameworks = [];
        foreach ($this->frameworks($tenantId) as $framework) {
            if ($framework['active'] ?? false) {
                $frameworkObligations = array_values(array_filter(
                    $applicableObligations,
                    static fn (array $o): bool => (string) ($o['frameworkId'] ?? '') === (string) $framework['id']
                ));
                $frameworks[] = [
                    'id' => $framework['id'],
                    'label' => $framework['label'],
                    'version' => $framework['version'],
                    'category' => $framework['category'] ?? '',
                    'baselineNote' => $framework['baselineNote'] ?? '',
                    'obligations' => $frameworkObligations,
                ];
            }
        }
        $history = [];
        foreach ($assessments as $assessment) {
            foreach ((is_array($assessment['events'] ?? null) ? $assessment['events'] : []) as $event) {
                $history[] = [
                    'at' => (string) ($event['at'] ?? ''),
                    'assessmentId' => $assessment['id'] ?? '',
                    'reference' => $assessment['reference'] ?? '',
                    'type' => (string) ($event['type'] ?? 'event'),
                    'byName' => (string) ($event['byName'] ?? ''),
                    'summary' => (string) ($event['summary'] ?? ''),
                ];
            }
        }
        foreach ($this->auditLogRows($tenantId) as $audit) {
            $entityId = (string) ($audit['entityId'] ?? '');
            if ($entityId === $asset->id || isset($assessmentIds[$entityId])) {
                $history[] = [
                    'at' => (string) ($audit['at'] ?? ''),
                    'assessmentId' => isset($assessmentIds[$entityId]) ? $entityId : '',
                    'reference' => '',
                    'type' => (string) ($audit['action'] ?? 'audit'),
                    'byName' => (string) ($audit['actorName'] ?? ''),
                    'summary' => (string) ($audit['action'] ?? 'audit'),
                ];
            }
        }
        usort($history, static fn (array $a, array $b): int => strcmp((string) ($b['at'] ?? ''), (string) ($a['at'] ?? '')));
        $nextDue = $nextScheduleAt;
        foreach ($openAssessments as $a) {
            $due = (string) ($a['dueAt'] ?? '');
            if ($due !== '' && ($nextDue === null || $due < $nextDue)) {
                $nextDue = $due;
            }
        }
        $exceptions = [];
        if ($asset->ownerId === null) {
            $exceptions[] = ['type' => 'unowned_service', 'message' => 'Service has no accountable owner.'];
        }
        if ($overdueAssessments !== []) {
            $exceptions[] = ['type' => 'overdue_assessments', 'count' => count($overdueAssessments), 'message' => count($overdueAssessments) . ' overdue assessment(s).'];
        }
        if ($overdueFindings !== []) {
            $exceptions[] = ['type' => 'overdue_findings', 'count' => count($overdueFindings), 'message' => count($overdueFindings) . ' overdue finding(s).'];
        }
        if ($ownershipChanged !== []) {
            $exceptions[] = ['type' => 'owner_changed', 'count' => count($ownershipChanged), 'message' => 'Assessment owner snapshot differs from current service owner.'];
        }
        $vulnSummary = is_array($analysis['vulnerabilities']['summary'] ?? null) ? $analysis['vulnerabilities']['summary'] : ['total' => 0, 'bySeverity' => []];
        return [
            'service' => [
                'id' => $asset->id,
                'ciNumber' => $asset->ciNumber,
                'name' => $asset->name,
                'description' => $asset->description,
                'type' => $asset->type,
                'criticality' => $asset->criticality,
                'environment' => $asset->environment,
                'lifecycleStatus' => $asset->lifecycleStatus,
                'ownerId' => $asset->ownerId,
                'ownerName' => $owner?->name,
                'ownerEmail' => $owner?->email,
                'unowned' => $asset->ownerId === null,
                'supportGroupId' => $asset->supportGroupId,
                'customerOrganisationId' => $asset->customerOrganisationId,
                'contractId' => $asset->contractId,
                'serviceHours' => $asset->serviceHours,
                'availabilityTarget' => $asset->availabilityTarget,
                'reviewDate' => $asset->reviewDate,
            ],
            'operations' => [
                'openIncidents' => count($analysis['openIncidents'] ?? []),
                'linkedTickets' => count($analysis['linkedTickets'] ?? []),
                'activeChanges' => count($analysis['activeChanges'] ?? []),
                'openProblems' => count($analysis['openProblems'] ?? []),
                'openRequests' => count($analysis['openRequests'] ?? []),
                'publishedKnowledge' => count($analysis['publishedKb'] ?? []),
                'draftKnowledge' => count($analysis['draftKb'] ?? []),
                'vulnerabilities' => $vulnSummary,
                'satisfaction' => $analysis['satisfaction'] ?? [],
                'dependencyCount' => count($analysis['closureIds'] ?? []),
            ],
            'frameworks' => $frameworks,
            'obligations' => $applicableObligations,
            'assessments' => $assessmentRows,
            'openAssessments' => $openAssessments,
            'overdueAssessments' => $overdueAssessments,
            'findings' => $findingRows,
            'openFindings' => $openFindings,
            'overdueFindings' => $overdueFindings,
            'evidence' => $evidence,
            'ownershipChanged' => $ownershipChanged,
            'nextDueAt' => $nextDue,
            'nextScheduleAt' => $nextScheduleAt,
            'schedules' => $scheduleRows,
            'upcomingSchedules' => $upcomingSchedules,
            'schedulePresets' => $this->schedulePresets($tenantId),
            'maxRiskScore' => $this->maxRiskScore($assessments),
            'exceptions' => $exceptions,
            'history' => array_slice($history, 0, 50),
            'permissions' => $this->permissionPayload($ctx),
            'access' => array_merge(
                $this->accessPayload($ctx),
                $this->authorization()->accessMap($ctx, 'governance_service_dossier', $dossierObject)
            ),
            'generatedAt' => $now,
        ];
    }

    /** @return array<string,mixed> */
    public function managementReviewPack(AuthContextDTO $ctx, string $serviceId): array
    {
        $dossier = $this->serviceDossier($ctx, $serviceId);
        $assessments = is_array($dossier['assessments'] ?? null) ? $dossier['assessments'] : [];
        $findings = is_array($dossier['findings'] ?? null) ? $dossier['findings'] : [];
        $evidence = is_array($dossier['evidence'] ?? null) ? $dossier['evidence'] : [];
        $obligations = is_array($dossier['obligations'] ?? null) ? $dossier['obligations'] : [];
        $schedules = is_array($dossier['schedules'] ?? null) ? $dossier['schedules'] : [];
        $exceptions = is_array($dossier['exceptions'] ?? null) ? $dossier['exceptions'] : [];
        $clockCount = 0;
        foreach ($obligations as $obligation) {
            $clockCount += count(is_array($obligation['notificationClocks'] ?? null) ? $obligation['notificationClocks'] : []);
        }
        $pack = [
            'schema' => 'tiny-tickets-governance-management-review-pack-v1',
            'generatedAt' => Dates::now(),
            'generatedById' => $ctx->user->id,
            'generatedByName' => $ctx->user->name,
            'service' => $dossier['service'],
            'summary' => [
                'assessmentCount' => count($assessments),
                'openAssessmentCount' => count($dossier['openAssessments'] ?? []),
                'overdueAssessmentCount' => count($dossier['overdueAssessments'] ?? []),
                'findingCount' => count($findings),
                'openFindingCount' => count($dossier['openFindings'] ?? []),
                'overdueFindingCount' => count($dossier['overdueFindings'] ?? []),
                'obligationCount' => count($obligations),
                'notificationClockCount' => $clockCount,
                'verifiedEvidenceCount' => count(array_filter($evidence, static fn (array $e): bool => !empty($e['verified']))),
                'scheduleCount' => count($schedules),
                'exceptionCount' => count($exceptions),
                'maxRiskScore' => $dossier['maxRiskScore'] ?? null,
                'nextDueAt' => $dossier['nextDueAt'] ?? null,
            ],
            'reviewAgenda' => [
                'Service ownership, scope and current operational health',
                'Applicable regulatory/framework obligations and notification clocks',
                'Assessment cycle status, overdue items and risk decisions',
                'Open findings, risk treatments, exceptions and due dates',
                'Evidence verification status and audit readiness',
                'Decisions, resourcing, actions and management sign-off',
            ],
            'operations' => $dossier['operations'] ?? [],
            'frameworks' => $dossier['frameworks'] ?? [],
            'obligations' => $obligations,
            'assessments' => $assessments,
            'findings' => $findings,
            'evidence' => $evidence,
            'schedules' => $schedules,
            'exceptions' => $exceptions,
            'history' => $dossier['history'] ?? [],
            'reviewRecord' => [
                'reviewDate' => null,
                'chair' => null,
                'attendees' => [],
                'decisions' => [],
                'managementSignOff' => null,
            ],
        ];
        $pack['integrity'] = [
            'algorithm' => 'sha256',
            'contentHash' => hash('sha256', (string) json_encode($pack, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)),
        ];
        return $pack;
    }

    /** @return array{filename:string,bytes:string,pack:array<string,mixed>} */
    public function managementReviewPackPdf(AuthContextDTO $ctx, string $serviceId): array
    {
        $pack = $this->managementReviewPack($ctx, $serviceId);
        $service = is_array($pack['service'] ?? null) ? $pack['service'] : [];
        $summary = is_array($pack['summary'] ?? null) ? $pack['summary'] : [];
        $lines = [];
        $lines[] = '# Management review pack';
        $lines[] = 'Service: ' . (string) ($service['name'] ?? $serviceId) . ' (' . (string) ($service['ciNumber'] ?? '') . ')';
        $lines[] = 'Owner: ' . (string) ($service['ownerName'] ?? 'Unassigned') . ' | Criticality: ' . (string) ($service['criticality'] ?? 'n/a') . ' | Environment: ' . (string) ($service['environment'] ?? 'n/a');
        $lines[] = 'Generated: ' . (string) $pack['generatedAt'] . ' by ' . (string) $pack['generatedByName'];
        $lines[] = 'Content hash: ' . (string) ($pack['integrity']['contentHash'] ?? '');
        $lines[] = '';
        $lines[] = '## Executive summary';
        $summaryLabels = [
            'assessmentCount' => 'Assessments',
            'openAssessmentCount' => 'Open assessments',
            'overdueAssessmentCount' => 'Overdue assessments',
            'findingCount' => 'Findings',
            'openFindingCount' => 'Open findings',
            'overdueFindingCount' => 'Overdue findings',
            'obligationCount' => 'Applicable obligations',
            'notificationClockCount' => 'Notification clocks',
            'verifiedEvidenceCount' => 'Verified evidence items',
            'scheduleCount' => 'Schedules',
            'exceptionCount' => 'Exceptions',
            'maxRiskScore' => 'Maximum risk score',
            'nextDueAt' => 'Next due date',
        ];
        foreach ($summary as $key => $value) {
            $label = $summaryLabels[(string) $key] ?? ucwords(str_replace(['_', 'At'], [' ', ' at'], (string) $key));
            $lines[] = '- ' . $label . ': ' . (is_scalar($value) || $value === null ? (string) ($value ?? 'n/a') : json_encode($value));
        }
        $lines[] = '';
        $lines[] = '## Review agenda';
        foreach (($pack['reviewAgenda'] ?? []) as $index => $item) {
            $lines[] = sprintf('%d. %s', (int) $index + 1, (string) $item);
        }
        $lines[] = '';
        $lines[] = '## Applicable obligations and notification clocks';
        $obligations = is_array($pack['obligations'] ?? null) ? $pack['obligations'] : [];
        if ($obligations === []) {
            $lines[] = '- No obligations are mapped to this service.';
        }
        foreach ($obligations as $obligation) {
            if (!is_array($obligation)) {
                continue;
            }
            $lines[] = '### ' . (string) ($obligation['title'] ?? 'Obligation');
            $lines[] = '- Framework: ' . (string) ($obligation['frameworkLabel'] ?? $obligation['frameworkId'] ?? 'n/a');
            $lines[] = '- Regulator: ' . (string) ($obligation['regulator'] ?? 'n/a') . ' | Recurrence: ' . (string) ($obligation['recurrence'] ?? 'n/a');
            $lines[] = '- Evidence owner: ' . (string) ($obligation['evidenceOwnerName'] ?? 'Unassigned') . ' | Evidence status: ' . (string) ($obligation['evidenceStatus'] ?? 'pending');
            if (($obligation['reference'] ?? '') !== '') {
                $lines[] = '- Reference: ' . (string) $obligation['reference'];
            }
            $clocks = is_array($obligation['notificationClocks'] ?? null) ? $obligation['notificationClocks'] : [];
            if ($clocks === []) {
                $lines[] = '  Notification clocks: none';
            } else {
                $lines[] = '  Notification clocks:';
                foreach ($clocks as $clock) {
                    if (is_array($clock)) {
                        $lines[] = sprintf('    - %s: %dh from %s | Recipient: %s', (string) ($clock['label'] ?? ''), (int) ($clock['hours'] ?? 0), (string) ($clock['anchor'] ?? 'n/a'), (string) ($clock['recipient'] ?? 'n/a'));
                    }
                }
            }
        }
        $lines[] = '';
        $lines[] = '## Assessments';
        $assessments = is_array($pack['assessments'] ?? null) ? $pack['assessments'] : [];
        if ($assessments === []) {
            $lines[] = '- No assessments recorded for this service.';
        }
        foreach ($assessments as $assessment) {
            if (!is_array($assessment)) {
                continue;
            }
            $lines[] = '### ' . trim((string) ($assessment['reference'] ?? '') . ' ' . (string) ($assessment['title'] ?? ''));
            $lines[] = '- Template: ' . (string) ($assessment['templateTitle'] ?? 'n/a') . ' | Status: ' . (string) ($assessment['status'] ?? 'n/a');
            $lines[] = '- Due: ' . (string) ($assessment['dueAt'] ?? 'n/a') . ' | Risk score: ' . (string) ($assessment['riskScore'] ?? 'n/a') . (!empty($assessment['overdue']) ? ' | OVERDUE' : '');
        }
        $lines[] = '';
        $lines[] = '## Findings and treatments';
        $findings = is_array($pack['findings'] ?? null) ? $pack['findings'] : [];
        if ($findings === []) {
            $lines[] = '- No findings recorded for this service.';
        }
        foreach ($findings as $finding) {
            if (!is_array($finding)) {
                continue;
            }
            $lines[] = '### ' . trim((string) ($finding['reference'] ?? '') . ' ' . (string) ($finding['title'] ?? ''));
            $lines[] = '- Severity: ' . (string) ($finding['severity'] ?? 'n/a') . ' | Status: ' . (string) ($finding['status'] ?? 'n/a');
            $lines[] = '- Owner: ' . (string) ($finding['ownerName'] ?? 'Unassigned') . ' | Due: ' . (string) ($finding['dueDate'] ?? 'n/a') . (!empty($finding['overdue']) ? ' | OVERDUE' : '');
            if (($finding['description'] ?? '') !== '') {
                $lines[] = '- Description: ' . (string) $finding['description'];
            }
        }
        $lines[] = '';
        $lines[] = '## Evidence';
        $evidence = is_array($pack['evidence'] ?? null) ? $pack['evidence'] : [];
        if ($evidence === []) {
            $lines[] = '- No evidence manifests recorded for this service.';
        }
        foreach ($evidence as $ev) {
            if (is_array($ev)) {
                $lines[] = '- ' . (string) ($ev['reference'] ?? 'Evidence') . ' | Status: ' . (string) ($ev['status'] ?? 'n/a') . ' | Verified: ' . (!empty($ev['verified']) ? 'yes' : 'no') . ' | Manifest: ' . (string) ($ev['manifestId'] ?? 'n/a');
            }
        }
        $lines[] = '';
        $lines[] = '## Exceptions';
        if (($pack['exceptions'] ?? []) === []) {
            $lines[] = '- None recorded.';
        } else {
            foreach (($pack['exceptions'] ?? []) as $exception) {
                if (is_array($exception)) {
                    $lines[] = '- ' . (string) ($exception['message'] ?? $exception['type'] ?? '');
                }
            }
        }
        $lines[] = '';
        $lines[] = '## Review decisions and sign-off';
        $lines[] = '- Review date: ____________________    Chair: ____________________';
        $lines[] = '- Attendees: ____________________________________________________________________';
        $lines[] = '- Decisions, actions and management sign-off:';
        $lines[] = '  ________________________________________________________________________________';
        $lines[] = '  ________________________________________________________________________________';
        $lines[] = '  ________________________________________________________________________________';
        $bytes = $this->buildTextPdf($lines);
        $safe = preg_replace('/[^A-Za-z0-9_-]+/', '-', (string) ($service['ciNumber'] ?? $serviceId)) ?: $serviceId;
        return ['filename' => 'management-review-pack-' . trim($safe, '-') . '.pdf', 'bytes' => $bytes, 'pack' => $pack];
    }

    /**
     * Build a readable text PDF from lightweight line markup:
     *   # title, ## section, ### subsection, - bullet, "  " detail.
     * Uses Helvetica and Helvetica-Bold, wraps long lines, keeps section
     * headings with their content, and adds page numbers.
     *
     * @param string[] $lines
     */
    private function buildTextPdf(array $lines): string
    {
        $styles = [
            'title' => ['font' => 'F2', 'size' => 17.0, 'indent' => 0.0, 'before' => 0.0, 'after' => 9.0, 'width' => 78, 'rule' => false],
            'section' => ['font' => 'F2', 'size' => 12.5, 'indent' => 0.0, 'before' => 14.0, 'after' => 5.0, 'width' => 86, 'rule' => true],
            'subsection' => ['font' => 'F2', 'size' => 10.5, 'indent' => 0.0, 'before' => 8.0, 'after' => 2.0, 'width' => 90, 'rule' => false],
            'bullet' => ['font' => 'F1', 'size' => 9.5, 'indent' => 10.0, 'before' => 0.0, 'after' => 2.0, 'width' => 92, 'rule' => false],
            'detail' => ['font' => 'F1', 'size' => 9.0, 'indent' => 24.0, 'before' => 0.0, 'after' => 1.5, 'width' => 88, 'rule' => false],
            'body' => ['font' => 'F1', 'size' => 9.5, 'indent' => 0.0, 'before' => 0.0, 'after' => 2.0, 'width' => 94, 'rule' => false],
            'blank' => ['font' => 'F1', 'size' => 5.0, 'indent' => 0.0, 'before' => 0.0, 'after' => 0.0, 'width' => 10, 'rule' => false],
        ];
        $blocks = [];
        foreach ($lines as $raw) {
            $line = str_replace("\t", '    ', (string) $raw);
            $line = preg_replace('/[^\x20-\x7E]/', '?', $line) ?? '';
            $line = rtrim($line);
            if (trim($line) === '') {
                $blocks[] = ['style' => 'blank', 'text' => ''];
                continue;
            }
            $style = 'body';
            if (str_starts_with($line, '### ')) {
                $style = 'subsection';
                $line = substr($line, 4);
            } elseif (str_starts_with($line, '## ')) {
                $style = 'section';
                $line = substr($line, 3);
            } elseif (str_starts_with($line, '# ')) {
                $style = 'title';
                $line = substr($line, 2);
            } elseif (str_starts_with($line, '    ')) {
                $style = 'detail';
                $line = substr($line, 4);
            } elseif (str_starts_with($line, '  ')) {
                $style = 'detail';
                $line = substr($line, 2);
            } elseif (str_starts_with($line, '- ')) {
                $style = 'bullet';
                $line = substr($line, 2);
            }
            $def = $styles[$style];
            $wrapped = explode("\n", wordwrap(trim($line), (int) $def['width'], "\n", true));
            foreach ($wrapped as $index => $part) {
                $blocks[] = [
                    'style' => $style,
                    'text' => $part,
                    'continuation' => $index > 0,
                    'rule' => $style === 'section' && $index === count($wrapped) - 1 ? true : false,
                ];
            }
        }
        if ($blocks === []) {
            $blocks[] = ['style' => 'blank', 'text' => ''];
        }
        $pageWidth = 595.28;
        $pageHeight = 841.89;
        $left = 42.0;
        $right = 42.0;
        $top = 52.0;
        $bottom = 48.0;
        $usableWidth = $pageWidth - $left - $right;
        $pages = [];
        $current = [];
        $y = $pageHeight - $top;
        $placeBlock = static function (array $block) use (&$pages, &$current, &$y, $styles, $pageHeight, $top, $bottom, $left): void {
            $def = $styles[$block['style']];
            $lineHeight = $def['size'] * 1.35;
            $needed = $def['before'] + $lineHeight + $def['after'];
            if ($block['style'] === 'section') {
                $needed += 28.0;
            }
            if ($current !== [] && ($y - $needed) < $bottom) {
                $pages[] = $current;
                $current = [];
                $y = $pageHeight - $top;
            }
            $before = $current === [] ? 0.0 : $def['before'];
            if ($block['style'] === 'blank' && $current === []) {
                return;
            }
            $y -= $before;
            $baseline = $y - $def['size'];
            $drawText = $block['text'];
            if ($block['style'] === 'bullet' && empty($block['continuation'])) {
                $drawText = '- ' . $drawText;
            } elseif (!empty($block['continuation'])) {
                $drawText = '  ' . $drawText;
            }
            $current[] = [
                'font' => $def['font'],
                'size' => $def['size'],
                'x' => $left + $def['indent'],
                'y' => $baseline,
                'text' => $drawText,
                'rule' => !empty($block['rule']),
                'ruleY' => $baseline - 4.0,
            ];
            $y = $baseline - ($def['after'] - ($def['size'] * 0.35));
        };
        foreach ($blocks as $block) {
            $placeBlock($block);
        }
        if ($current !== [] || $pages === []) {
            $pages[] = $current;
        }
        $objects = [];
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>';
        $objects[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>';
        $pageIds = [];
        $nextId = 5;
        $pageCount = count($pages);
        foreach ($pages as $pageIndex => $entries) {
            $pageId = $nextId++;
            $contentId = $nextId++;
            $pageIds[] = $pageId;
            $stream = "BT\n";
            foreach ($entries as $entry) {
                $escaped = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], (string) $entry['text']);
                $stream .= sprintf("/%s %.1f Tf\n1 0 0 1 %.2f %.2f Tm\n(%s) Tj\n", $entry['font'], $entry['size'], $entry['x'], $entry['y'], $escaped);
                if (!empty($entry['rule'])) {
                    $stream .= sprintf("ET\nq 0.65 w 0.55 0.60 0.68 RG %.2f %.2f m %.2f %.2f l S Q\nBT\n", $left, $entry['ruleY'], $pageWidth - $right, $entry['ruleY']);
                }
            }
            $footer = 'Management review pack | Page ' . ($pageIndex + 1) . ' of ' . $pageCount;
            $stream .= sprintf("/F1 8.0 Tf\n1 0 0 1 %.2f 26.00 Tm\n(%s) Tj\n", $left, str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $footer));
            $stream .= "ET\n";
            $objects[$pageId] = sprintf('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2f %.2f] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents %d 0 R >>', $pageWidth, $pageHeight, $contentId);
            $objects[$contentId] = '<< /Length ' . strlen($stream) . " >>\nstream\n" . $stream . "endstream";
        }
        $objects[2] = '<< /Type /Pages /Kids [' . implode(' ', array_map(static fn (int $id): string => $id . ' 0 R', $pageIds)) . '] /Count ' . $pageCount . ' >>';
        ksort($objects);
        $pdf = "%PDF-1.4\n";
        $offsets = [0];
        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($pdf);
            $pdf .= $id . " 0 obj\n" . $body . "\nendobj\n";
        }
        $max = max(array_keys($objects));
        $xrefPos = strlen($pdf);
        $pdf .= "xref\n0 " . ($max + 1) . "\n";
        $pdf .= "0000000000 65535 f \n";
        for ($i = 1; $i <= $max; $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i] ?? 0);
        }
        $pdf .= "trailer\n<< /Size " . ($max + 1) . " /Root 1 0 R >>\nstartxref\n" . $xrefPos . "\n%%EOF\n";
        return $pdf;
    }

    /** @return array<string,mixed> */
    public function evidenceManifest(AuthContextDTO $ctx, string $manifestId): array
    {
        $tenantId = $ctx->tenant->id;
        // Assigned participants may verify their own assessment evidence manifest.
        $accessible = false;
        foreach ($this->allAssessments($tenantId) as $assessment) {
            if (($assessment['evidence']['manifestId'] ?? null) === $manifestId && $this->assessmentAccessible($ctx, $assessment)) {
                $accessible = true;
                break;
            }
        }
        if (!$this->authorization()->can($ctx, 'governance_evidence', 'verify', GovernancePolicies::evidenceObject($tenantId, $manifestId, $accessible))) {
            throw HttpException::forbidden('You do not have permission to verify governance evidence manifests.');
        }
        $manifest = $this->drawers->governanceEvidenceManifest($tenantId, $manifestId);
        if ($manifest === null) {
            throw HttpException::notFound('Governance evidence manifest not found.', 'governance_evidence_not_found');
        }
        $bundle = $this->drawers->governanceEvidenceManifestBundle($tenantId, $manifestId);
        return ['manifest' => $manifest, 'bundle' => $bundle];
    }

    /** @param array<string,mixed> $params @return array<string,mixed> */
    public function auditLog(AuthContextDTO $ctx, array $params = []): array
    {
        $tenantId = $ctx->tenant->id;
        if (!$this->canView($ctx)) {
            throw HttpException::forbidden('You do not have permission to read the governance audit log.');
        }
        $entityType = trim((string) ($params['entityType'] ?? ''));
        $entityId = trim((string) ($params['entityId'] ?? ''));
        $action = trim((string) ($params['action'] ?? ''));
        $limit = max(1, min(500, (int) ($params['limit'] ?? 200)));
        $rows = [];
        foreach (array_reverse($this->auditLogRows($tenantId)) as $row) {
            if ($entityType !== '' && ($row['entityType'] ?? '') !== $entityType) {
                continue;
            }
            if ($entityId !== '' && ($row['entityId'] ?? '') !== $entityId) {
                continue;
            }
            if ($action !== '' && ($row['action'] ?? '') !== $action) {
                continue;
            }
            $rows[] = $row;
            if (count($rows) >= $limit) {
                break;
            }
        }
        return ['items' => $rows, 'total' => count($rows)];
    }

    /** @return array<int, array<string, mixed>> */
    public function exportTemplatesForTenant(string $tenantId): array
    {
        $out = [];
        foreach ($this->customTemplates($tenantId) as $row) {
            $copy = $row;
            unset($copy['tenantId']);
            $out[] = $copy;
        }
        return $out;
    }

    /** @param array<int,array<string,mixed>> $rows */
    public function importTemplates(string $tenantId, array $rows, bool $dry = false): int
    {
        $count = 0;
        foreach ($rows as $raw) {
            if (!is_array($raw) || !isset($raw['id'], $raw['version'])) {
                continue;
            }
            $id = trim((string) $raw['id']);
            $version = max(1, (int) $raw['version']);
            if ($id === '' || preg_match('/^[A-Za-z0-9_-]{2,80}$/', $id) !== 1) {
                continue;
            }
            try {
                $clean = $this->validateTemplateInput($tenantId, $raw, null);
            } catch (HttpException) {
                continue;
            }
            $count++;
            if ($dry) {
                continue;
            }
            $now = Dates::now();
            $row = $clean + [
                'id' => $id,
                'version' => $version,
                'tenantId' => $tenantId,
                'status' => 'published',
                'createdBy' => (string) ($raw['createdBy'] ?? 'import'),
                'createdByName' => (string) ($raw['createdByName'] ?? 'Tenant import'),
                'createdAt' => (string) ($raw['createdAt'] ?? $now),
                'updatedAt' => $now,
            ];
            $this->saveTemplateRow($row);
        }
        return $count;
    }

    /** @return array<string,mixed> */
    public function exportSettingsForTenant(string $tenantId): array
    {
        if ($this->appSettings !== null) {
            return $this->appSettings->export($tenantId, 'governance_settings');
        }
        return $this->settings($tenantId);
    }

    /** @param array<string,mixed> $settings */
    public function importSettings(string $tenantId, array $settings, bool $dry = false): int
    {
        $optionalIds = [];
        foreach ($this->governanceConfig()['frameworks'] ?? [] as $framework) {
            if (is_array($framework) && ($framework['optional'] ?? false) === true && isset($framework['id'])) {
                $optionalIds[] = (string) $framework['id'];
            }
        }
        $enabled = array_values(array_intersect(array_map('strval', is_array($settings['enabledOptionalFrameworks'] ?? null) ? $settings['enabledOptionalFrameworks'] : []), $optionalIds));
        if ($this->appSettings !== null) {
            $clean = ['enabledOptionalFrameworks' => $enabled];
            $this->appSettings->import($tenantId, 'governance_settings', $clean, $dry);
            return count($enabled) > 0 ? max(1, count($enabled)) : 1;
        }
        if (!$dry) {
            $now = Dates::now();
            $this->store->mutateTenant($tenantId, self::SETTINGS_FILE, static function (array &$doc) use ($enabled, $now): void {
                $doc['version'] = 1;
                $doc['enabledOptionalFrameworks'] = $enabled;
                $doc['updatedAt'] = $now;
                $doc['updatedBy'] = 'import';
                $doc['updatedByName'] = 'Tenant import';
            }, self::SETTINGS_DOC);
        }
        return count($enabled);
    }

    /** @return string[] */
    public function tenantIds(): array
    {
        return $this->store->tenantIds();
    }

    private function addDays(string $iso, int $days): string
    {
        try {
            return (new \DateTimeImmutable($iso, new \DateTimeZone('UTC')))
                ->setTimezone(new \DateTimeZone('UTC'))
                ->modify(sprintf('+%d days', max(0, $days)))
                ->format('Y-m-d\TH:i:s.000\Z');
        } catch (Throwable) {
            return Dates::now();
        }
    }
}
