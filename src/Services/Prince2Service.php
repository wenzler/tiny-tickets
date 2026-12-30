<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\ProjectRepositoryInterface;
use TinyTickets\Contracts\SprintRepositoryInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Contracts\TinyTicketsContractInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Contracts\WorkItemRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\ProjectDTO;
use TinyTickets\Dto\RoleSlotAssignmentDTO;
use TinyTickets\Model\EvaluationContext;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\Input;
use TinyTickets\Support\ProjectCatalog;

/**
 * PRINCE2 v7 governance overlay for Scope Crepe projects.
 *
 * Governance data is tenant-scoped in prince2_governance.json. A project keeps
 * its Scrum, Kanban or Waterfall delivery approach (sprints, boards, standups
 * and ceremonies remain usable) and adds tailoring, roles, tolerances,
 * management products, registers and auditable board/stage/exception decisions.
 */
final class Prince2Service
{
    public const FILE = 'prince2_governance.json';
    private const DEFAULT_DOC = ['version' => 1, 'items' => []];
    private ?RoleSlotService $roleSlots = null;

    public function setRoleSlotService(?RoleSlotService $roleSlots): void
    {
        $this->roleSlots = $roleSlots;
    }

    public function __construct(
        private readonly StorageInterface $store,
        private readonly ProjectRepositoryInterface $projects,
        private readonly WorkItemRepositoryInterface $workItems,
        private readonly SprintRepositoryInterface $sprints,
        private readonly TinyTicketsContractInterface $tinyTickets,
        private readonly UserRepositoryInterface $users,
        private readonly ProjectInsightsService $insights,
        private readonly ProjectAccessService $access,
        private readonly ProjectCatalog $catalog,
    ) {
    }

    /** @return array<string, mixed> */
    public function workspace(AuthContextDTO $ctx, string $projectId): array
    {
        $project = $this->projectOrFail($ctx, $projectId);
        $this->access->requireView($ctx, $project->id);
        $this->assertPrince2($project);
        $doc = $this->documentFor($ctx->tenant->id, $project);
        $tenantId = $ctx->tenant->id;
        $userNames = $this->userNames($tenantId);
        $config = $this->catalog->prince2Config();
        $tolerances = $this->toleranceStatuses($ctx, $project, $doc);
        $escalations = array_values(array_filter($tolerances, static fn (array $t): bool => $t['status'] === 'exceeded'));
        $boardRoles = $this->boardRoleIds($config);
        $assignedBoardRoles = [];
        foreach ($boardRoles as $roleId) {
            if (($doc['roles'][$roleId] ?? null) === $ctx->user->id) {
                $assignedBoardRoles[] = $roleId;
            }
        }
        $workspaceAccess = $this->access->prince2WorkspaceAccessMap($ctx, $project, $assignedBoardRoles !== []);
        $products = [];
        foreach ($doc['products'] as $product) {
            $product = $this->decorateProduct($product, $userNames);
            $product['access'] = $this->access->prince2ItemAccessMap($ctx, $project, (string) ($product['id'] ?? ''), (string) ($product['status'] ?? 'draft'), 'prince2_product');
            $products[] = $product;
        }
        usort($products, static fn (array $a, array $b): int => strcmp((string) ($b['updatedAt'] ?? ''), (string) ($a['updatedAt'] ?? '')));
        $registers = [];
        foreach ($doc['registers'] as $entry) {
            $entry = $this->decorateRegister($entry, $userNames);
            $entry['access'] = $this->access->prince2ItemAccessMap($ctx, $project, (string) ($entry['id'] ?? ''), (string) ($entry['status'] ?? 'open'), 'prince2_register');
            $registers[] = $entry;
        }
        usort($registers, static fn (array $a, array $b): int => strcmp((string) ($b['updatedAt'] ?? ''), (string) ($a['updatedAt'] ?? '')));
        $decisions = [];
        foreach ($doc['decisions'] as $decision) {
            $decision = $this->decorateDecision($decision, $userNames);
            $isException = ($decision['type'] ?? '') === 'exception' || ($decision['toleranceStatus'] ?? '') === 'exceeded';
            $canDecide = $assignedBoardRoles !== [] || (!$isException && $this->access->canManage($ctx, $project->id) && !$project->archived);
            $decision['access'] = $this->access->prince2DecisionAccessMap($ctx, $project, (string) ($decision['id'] ?? ''), $isException, $canDecide);
            $decisions[] = $decision;
        }
        usort($decisions, static fn (array $a, array $b): int => strcmp((string) ($b['requestedAt'] ?? ''), (string) ($a['requestedAt'] ?? '')));
        $roleRows = [];
        foreach (($config['roles'] ?? []) as $role) {
            if (!is_array($role)) {
                continue;
            }
            $roleId = (string) ($role['id'] ?? '');
            $userId = $doc['roles'][$roleId] ?? null;
            $roleRows[] = [
                'id' => $roleId,
                'label' => (string) ($role['label'] ?? $roleId),
                'description' => (string) ($role['description'] ?? ''),
                'responsibilities' => array_values(array_map('strval', is_array($role['responsibilities'] ?? null) ? $role['responsibilities'] : [])),
                'isBoard' => (bool) ($role['board'] ?? false),
                'slotId' => 'app:scope_crepe:slot.' . $roleId,
                'stage' => $this->roleSlotStage($roleId),
                'userId' => $userId,
                'userName' => $userId !== null ? ($userNames[$userId] ?? null) : null,
                'assigned' => $userId !== null,
            ];
        }
        $principles = [];
        foreach (($config['principles'] ?? []) as $principle) {
            $id = (string) ($principle['id'] ?? '');
            $principles[] = [
                'id' => $id,
                'label' => (string) ($principle['label'] ?? $id),
                'tailored' => (bool) ($doc['tailoring']['principles'][$id] ?? true),
            ];
        }
        $productsByStatus = [];
        foreach ($doc['products'] as $product) {
            $status = (string) ($product['status'] ?? 'draft');
            $productsByStatus[$status] = ($productsByStatus[$status] ?? 0) + 1;
        }
        $registerByType = [];
        foreach ($doc['registers'] as $entry) {
            $type = (string) ($entry['registerType'] ?? 'other');
            $registerByType[$type] = ($registerByType[$type] ?? 0) + 1;
        }
        $pendingDecisions = count(array_filter($doc['decisions'], static fn (array $d): bool => ($d['status'] ?? '') === 'pending'));
        $projectHeader = $this->projectHeader($project);
        $projectHeader['access'] = $this->access->projectAccessMap($ctx, $project);
        return [
            'project' => $projectHeader,
            'framework' => 'prince2',
            'tailoring' => [
                'size' => (string) ($doc['tailoring']['size'] ?? 'medium'),
                'environment' => (string) ($doc['tailoring']['environment'] ?? 'standard'),
                'principles' => $doc['tailoring']['principles'] ?? [],
                'notes' => (string) ($doc['tailoring']['notes'] ?? ''),
            ],
            'principles' => $principles,
            'roles' => $roleRows,
            'tolerances' => $tolerances,
            'escalations' => $escalations,
            'products' => $products,
            'registers' => $registers,
            'decisions' => $decisions,
            'events' => array_slice(array_reverse($doc['events']), 0, 100),
            'processes' => array_values(array_filter(is_array($config['processes'] ?? null) ? $config['processes'] : [], 'is_array')),
            'config' => [
                'principles' => $config['principles'] ?? [],
                'tailoringSizes' => $config['tailoringSizes'] ?? [],
                'environments' => $config['environments'] ?? [],
                'roles' => $config['roles'] ?? [],
                'productTypes' => $config['productTypes'] ?? [],
                'productStatuses' => $config['productStatuses'] ?? [],
                'registerTypes' => $config['registerTypes'] ?? [],
                'registerStatuses' => $config['registerStatuses'] ?? [],
                'priorities' => $config['priorities'] ?? [],
                'decisionTypes' => $config['decisionTypes'] ?? [],
                'tolerances' => $config['tolerances'] ?? [],
                'processes' => $config['processes'] ?? [],
                'defaultTailoring' => $config['defaultTailoring'] ?? [],
            ],
            'options' => [
                'users' => $this->userOptions($tenantId),
                'workItems' => array_values(array_map(static fn ($i): array => [
                    'id' => $i->id, 'reference' => $i->reference, 'title' => $i->title, 'type' => $i->type,
                ], array_filter($this->workItems->forProject($tenantId, $project->id), static fn ($i): bool => !$i->archived))),
                'sprints' => array_values(array_map(static fn ($s): array => [
                    'id' => $s->id, 'name' => $s->name, 'status' => $s->status,
                ], array_filter($this->sprints->forProject($tenantId, $project->id), static fn ($s): bool => !$s->archived))),
                'products' => array_values(array_map(static fn (array $p): array => [
                    'id' => (string) ($p['id'] ?? ''), 'title' => (string) ($p['title'] ?? ''), 'type' => (string) ($p['type'] ?? ''),
                ], $doc['products'])),
            ],
            'summary' => [
                'products' => count($doc['products']),
                'productsByStatus' => $productsByStatus,
                'registers' => count($doc['registers']),
                'registersByType' => $registerByType,
                'pendingDecisions' => $pendingDecisions,
                'exceededTolerances' => count($escalations),
                'warningTolerances' => count(array_filter($tolerances, static fn (array $t): bool => $t['status'] === 'warning')),
                'highRisks' => count(array_filter($doc['registers'], static function (array $r): bool {
                    if (($r['registerType'] ?? '') !== 'risk' || in_array($r['status'] ?? 'open', ['closed', 'realised'], true)) {
                        return false;
                    }
                    return in_array($r['severity'] ?? $r['priority'] ?? 'medium', ['high', 'critical'], true);
                })),
                'openIssues' => count(array_filter($doc['registers'], static fn (array $r): bool => ($r['registerType'] ?? '') === 'issue' && !in_array($r['status'] ?? 'open', ['closed', 'realised'], true))),
            ],
            'permissions' => [
                'canManage' => (bool) ($workspaceAccess['manage'] ?? false),
                'canEdit' => (bool) ($workspaceAccess['edit'] ?? false),
                'canDecide' => (bool) ($workspaceAccess['decide'] ?? false),
                'assignedBoardRoles' => $assignedBoardRoles,
                'isBoardMember' => $assignedBoardRoles !== [],
            ],
            'access' => $workspaceAccess,
        ];
    }

    /**
     * Context-provider projection of PRINCE2 roles/tailoring/tolerances for one actor.
     *
     * @return array<string, mixed>
     */
    public function contextView(AuthContextDTO $ctx, ProjectDTO $project): array
    {
        if ($project->governanceFramework !== 'prince2') {
            return ['assignedRoles' => [], 'assignedBoardRoles' => [], 'stage' => 'delivery', 'tailoringSize' => 'medium', 'toleranceStatus' => 'within', 'toleranceExceeded' => false];
        }
        $doc = $this->documentFor($ctx->tenant->id, $project);
        $config = $this->catalog->prince2Config();
        $boardRoles = $this->boardRoleIds($config);
        $assigned = [];
        foreach (($config['roles'] ?? []) as $role) {
            if (!is_array($role) || !isset($role['id'])) {
                continue;
            }
            $roleKey = (string) $role['id'];
            if (($doc['roles'][$roleKey] ?? null) === $ctx->user->id) {
                $assigned[] = $roleKey;
            }
        }
        $assignedBoard = array_values(array_intersect($assigned, $boardRoles));
        $tolerances = [];
        try {
            $tolerances = $this->toleranceStatuses($ctx, $project, $doc);
        } catch (\Throwable) {
            $tolerances = [];
        }
        $statuses = array_column($tolerances, 'status');
        $status = in_array('exceeded', $statuses, true) ? 'exceeded' : (in_array('warning', $statuses, true) ? 'warning' : 'within');
        $stage = 'delivery';
        foreach (array_reverse($doc['decisions']) as $decision) {
            if (is_array($decision) && is_string($decision['stage'] ?? null) && trim($decision['stage']) !== '') {
                $stage = trim($decision['stage']);
                break;
            }
        }
        if ($stage === 'delivery' && $project->currentPhase !== null && $project->currentPhase !== '') {
            $stage = $project->currentPhase;
        }
        return [
            'assignedRoles' => $assigned,
            'assignedBoardRoles' => $assignedBoard,
            'stage' => $stage,
            'tailoringSize' => (string) ($doc['tailoring']['size'] ?? 'medium'),
            'toleranceStatus' => $status,
            'toleranceExceeded' => $status === 'exceeded',
        ];
    }

    /**
     * Compact PRINCE2 summary used by portfolio delivery reporting.
     *
     * @return array<string, mixed>
     */
    public function reportSummary(string $tenantId, string $projectId): array
    {
        $project = $this->projects->find($tenantId, $projectId);
        if ($project === null || $project->governanceFramework !== 'prince2') {
            return [
                'enabled' => false,
                'products' => 0,
                'productsByStatus' => [],
                'decisions' => 0,
                'pendingDecisions' => 0,
                'approvedDecisions' => 0,
                'rejectedDecisions' => 0,
                'highRisks' => 0,
                'openIssues' => 0,
            ];
        }
        $doc = $this->documentFor($tenantId, $project);
        $productsByStatus = [];
        foreach ($doc['products'] as $product) {
            $status = (string) ($product['status'] ?? 'draft');
            $productsByStatus[$status] = ($productsByStatus[$status] ?? 0) + 1;
        }
        $pending = 0;
        $approved = 0;
        $rejected = 0;
        foreach ($doc['decisions'] as $decision) {
            $status = (string) ($decision['status'] ?? 'pending');
            if ($status === 'pending') {
                $pending++;
            } elseif ($status === 'approved') {
                $approved++;
            } elseif ($status === 'rejected') {
                $rejected++;
            }
        }
        $highRisks = 0;
        $openIssues = 0;
        foreach ($doc['registers'] as $entry) {
            $registerType = (string) ($entry['registerType'] ?? '');
            $status = (string) ($entry['status'] ?? 'open');
            $closed = in_array($status, ['closed', 'realised'], true);
            if ($registerType === 'risk' && !$closed && in_array((string) ($entry['severity'] ?? $entry['priority'] ?? 'medium'), ['high', 'critical'], true)) {
                $highRisks++;
            }
            if ($registerType === 'issue' && !$closed) {
                $openIssues++;
            }
        }
        return [
            'enabled' => true,
            'products' => count($doc['products']),
            'productsByStatus' => $productsByStatus,
            'decisions' => count($doc['decisions']),
            'pendingDecisions' => $pending,
            'approvedDecisions' => $approved,
            'rejectedDecisions' => $rejected,
            'highRisks' => $highRisks,
            'openIssues' => $openIssues,
        ];
    }

    /** @return array<string, mixed> */
    public function updateSettings(AuthContextDTO $ctx, string $projectId, array $input): array
    {
        $project = $this->projectOrFail($ctx, $projectId);
        $this->access->requireManage($ctx, $project->id);
        $this->assertWritablePrince2($project);
        $doc = $this->documentFor($ctx->tenant->id, $project);
        $config = $this->catalog->prince2Config();
        $errors = [];
        if (array_key_exists('tailoring', $input) && is_array($input['tailoring'])) {
            $t = $input['tailoring'];
            if (array_key_exists('size', $t)) {
                $size = (string) $t['size'];
                $validSizes = array_column(is_array($config['tailoringSizes'] ?? null) ? $config['tailoringSizes'] : [], 'id');
                if (!in_array($size, $validSizes, true)) {
                    $errors['tailoring.size'] = 'Select a valid tailoring size.';
                } else {
                    $doc['tailoring']['size'] = $size;
                }
            }
            if (array_key_exists('environment', $t)) {
                $env = (string) $t['environment'];
                $validEnvs = array_column(is_array($config['environments'] ?? null) ? $config['environments'] : [], 'id');
                if (!in_array($env, $validEnvs, true)) {
                    $errors['tailoring.environment'] = 'Select a valid environment.';
                } else {
                    $doc['tailoring']['environment'] = $env;
                }
            }
            if (array_key_exists('notes', $t)) {
                $notes = trim((string) $t['notes']);
                if (mb_strlen($notes) > 4000) {
                    $errors['tailoring.notes'] = 'Tailoring notes must be 4000 characters or fewer.';
                } else {
                    $doc['tailoring']['notes'] = $notes;
                }
            }
            if (array_key_exists('principles', $t) && is_array($t['principles'])) {
                $validPrincipleIds = array_column(is_array($config['principles'] ?? null) ? $config['principles'] : [], 'id');
                foreach ($t['principles'] as $pid => $value) {
                    if (!is_string($pid) || !in_array($pid, $validPrincipleIds, true)) {
                        $errors['tailoring.principles'] = 'Unknown PRINCE2 principle identifier.';
                        break;
                    }
                    $doc['tailoring']['principles'][$pid] = (bool) $value;
                }
            }
        }
        if (array_key_exists('roles', $input) && is_array($input['roles'])) {
            $validRoleIds = array_column(is_array($config['roles'] ?? null) ? $config['roles'] : [], 'id');
            $tenantUsers = $this->tenantUserIds($ctx->tenant->id);
            foreach ($input['roles'] as $roleId => $userId) {
                if (!is_string($roleId) || !in_array($roleId, $validRoleIds, true)) {
                    $errors['roles'] = 'Unknown PRINCE2 role identifier.';
                    break;
                }
                $userId = is_string($userId) ? trim($userId) : '';
                if ($userId === '') {
                    $doc['roles'][$roleId] = null;
                    continue;
                }
                if (!isset($tenantUsers[$userId])) {
                    $errors['roles.' . $roleId] = 'Select a user from this tenant for the ' . $roleId . ' role.';
                    break;
                }
                $doc['roles'][$roleId] = $userId;
            }
        }
        if (array_key_exists('tolerances', $input) && is_array($input['tolerances'])) {
            $defs = [];
            foreach (($config['tolerances'] ?? []) as $def) {
                if (is_array($def) && isset($def['id'])) {
                    $defs[(string) $def['id']] = $def;
                }
            }
            foreach ($input['tolerances'] as $toleranceId => $settings) {
                if (!is_string($toleranceId) || !isset($defs[$toleranceId]) || !is_array($settings)) {
                    $errors['tolerances'] = 'Unknown PRINCE2 tolerance identifier.';
                    break;
                }
                if (array_key_exists('threshold', $settings)) {
                    if (!is_numeric($settings['threshold']) || (float) $settings['threshold'] < 0 || (float) $settings['threshold'] > 1000000000) {
                        $errors['tolerances.' . $toleranceId . '.threshold'] = 'Threshold must be a non-negative number.';
                        break;
                    }
                    $doc['tolerances'][$toleranceId]['threshold'] = round((float) $settings['threshold'], 2);
                }
                if (array_key_exists('baseline', $settings)) {
                    $baseline = $settings['baseline'];
                    if ($baseline === null || $baseline === '') {
                        $doc['tolerances'][$toleranceId]['baseline'] = null;
                    } elseif (!is_numeric($baseline) || (float) $baseline < 0) {
                        $errors['tolerances.' . $toleranceId . '.baseline'] = 'Baseline must be a non-negative number or empty.';
                        break;
                    } else {
                        $doc['tolerances'][$toleranceId]['baseline'] = round((float) $baseline, 2);
                    }
                }
            }
        }
        if ($errors === []) {
            $this->validateRoleSlotAssignments($project, $doc, $errors);
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $this->appendEvent($doc, 'settings_updated', $ctx, 'PRINCE2 governance settings updated.', [
            'sections' => array_values(array_intersect(['tailoring', 'roles', 'tolerances'], array_keys($input))),
        ]);
        $this->saveDocument($ctx->tenant->id, $doc);
        return $this->workspace($ctx, $project->id);
    }

    /** @return array<string, mixed> */
    public function createProduct(AuthContextDTO $ctx, string $projectId, array $input): array
    {
        $project = $this->projectOrFail($ctx, $projectId);
        $this->access->requireWork($ctx, $project->id);
        $this->assertWritablePrince2($project);
        $doc = $this->documentFor($ctx->tenant->id, $project);
        $errors = [];
        $clean = $this->validateProduct($ctx, $project, $doc, $input, null, $errors);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $now = Dates::now();
        $approved = in_array($clean['status'], ['approved', 'baselined'], true);
        $product = $clean + [
            'id' => Ids::new('p2prod'),
            'version' => 1,
            'approvedBy' => $approved ? $ctx->user->id : null,
            'approvedAt' => $approved ? $now : null,
            'createdBy' => $ctx->user->id,
            'createdAt' => $now,
            'updatedAt' => $now,
            'events' => [['id' => Ids::new('p2ev'), 'type' => 'created', 'at' => $now, 'by' => $ctx->user->id, 'summary' => 'Management product created.']],
        ];
        $doc['products'][] = $product;
        $this->appendEvent($doc, 'product_created', $ctx, 'Management product created: ' . $product['title'], ['productId' => $product['id'], 'type' => $product['type']]);
        $this->saveDocument($ctx->tenant->id, $doc);
        return ['product' => $this->decorateProduct($product, $this->userNames($ctx->tenant->id))];
    }

    /** @return array<string, mixed> */
    public function updateProduct(AuthContextDTO $ctx, string $projectId, string $productId, array $input): array
    {
        $project = $this->projectOrFail($ctx, $projectId);
        $this->access->requireWork($ctx, $project->id);
        $this->assertWritablePrince2($project);
        $doc = $this->documentFor($ctx->tenant->id, $project);
        $index = $this->findIndex($doc['products'], $productId);
        if ($index === null) {
            throw HttpException::notFound('Management product not found.', 'prince2_product_not_found');
        }
        $existing = $doc['products'][$index];
        if (($existing['status'] ?? '') === 'closed') {
            throw HttpException::conflict('Closed management products are locked. Create a new version or product instead.', 'prince2_product_closed');
        }
        $errors = [];
        $raw = array_merge($existing, $input);
        $clean = $this->validateProduct($ctx, $project, $doc, $raw, $existing, $errors);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $now = Dates::now();
        $updated = array_merge($existing, $clean, [
            'version' => ((int) ($existing['version'] ?? 1)) + 1,
            'updatedAt' => $now,
        ]);
        if (in_array($updated['status'], ['approved', 'baselined'], true)) {
            $updated['approvedBy'] = $updated['approvedBy'] ?: $ctx->user->id;
            $updated['approvedAt'] = $updated['approvedAt'] ?: $now;
        }
        $updated['events'] = is_array($existing['events'] ?? null) ? $existing['events'] : [];
        $updated['events'][] = ['id' => Ids::new('p2ev'), 'type' => 'updated', 'at' => $now, 'by' => $ctx->user->id, 'summary' => 'Management product updated to v' . $updated['version'] . ' (' . $updated['status'] . ').'];
        $updated['events'] = array_slice($updated['events'], -100);
        $doc['products'][$index] = $updated;
        $this->appendEvent($doc, 'product_updated', $ctx, 'Management product updated: ' . $updated['title'], ['productId' => $productId, 'version' => $updated['version'], 'status' => $updated['status']]);
        $this->saveDocument($ctx->tenant->id, $doc);
        return ['product' => $this->decorateProduct($updated, $this->userNames($ctx->tenant->id))];
    }

    /** @return array<string, mixed> */
    public function deleteProduct(AuthContextDTO $ctx, string $projectId, string $productId): array
    {
        $project = $this->projectOrFail($ctx, $projectId);
        $this->access->requireWork($ctx, $project->id);
        $this->assertWritablePrince2($project);
        $doc = $this->documentFor($ctx->tenant->id, $project);
        $index = $this->findIndex($doc['products'], $productId);
        if ($index === null) {
            throw HttpException::notFound('Management product not found.', 'prince2_product_not_found');
        }
        foreach ($doc['registers'] as $entry) {
            if (($entry['linkedProductId'] ?? null) === $productId) {
                throw HttpException::conflict('This product is linked from a register entry. Unlink it before deleting.', 'prince2_product_in_use');
            }
        }
        foreach ($doc['products'] as $product) {
            if (($product['id'] ?? null) !== $productId && in_array($productId, $product['linkedProductIds'] ?? [], true)) {
                throw HttpException::conflict('This product is linked from another management product. Unlink it before deleting.', 'prince2_product_in_use');
            }
        }
        $removed = $doc['products'][$index];
        array_splice($doc['products'], $index, 1);
        $this->appendEvent($doc, 'product_deleted', $ctx, 'Management product deleted: ' . (string) ($removed['title'] ?? $productId), ['productId' => $productId]);
        $this->saveDocument($ctx->tenant->id, $doc);
        return ['deleted' => true, 'id' => $productId];
    }

    /** @return array<string, mixed> */
    public function createRegisterEntry(AuthContextDTO $ctx, string $projectId, array $input): array
    {
        $project = $this->projectOrFail($ctx, $projectId);
        $this->access->requireWork($ctx, $project->id);
        $this->assertWritablePrince2($project);
        $doc = $this->documentFor($ctx->tenant->id, $project);
        $errors = [];
        $clean = $this->validateRegisterEntry($ctx, $project, $doc, $input, null, $errors);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        if (trim((string) ($clean['reference'] ?? '')) === '') {
            $clean['reference'] = $this->nextRegisterReference($doc, (string) $clean['registerType']);
        }
        $now = Dates::now();
        $entry = $clean + [
            'id' => Ids::new('p2reg'),
            'createdBy' => $ctx->user->id,
            'createdAt' => $now,
            'updatedAt' => $now,
            'events' => [['id' => Ids::new('p2ev'), 'type' => 'created', 'at' => $now, 'by' => $ctx->user->id, 'summary' => 'Register entry created.']],
        ];
        $doc['registers'][] = $entry;
        $this->appendEvent($doc, 'register_entry_created', $ctx, 'Register entry created: ' . $entry['reference'] . ' ' . $entry['title'], ['registerId' => $entry['id'], 'registerType' => $entry['registerType']]);
        $this->saveDocument($ctx->tenant->id, $doc);
        return ['entry' => $this->decorateRegister($entry, $this->userNames($ctx->tenant->id))];
    }

    /** @return array<string, mixed> */
    public function updateRegisterEntry(AuthContextDTO $ctx, string $projectId, string $registerId, array $input): array
    {
        $project = $this->projectOrFail($ctx, $projectId);
        $this->access->requireWork($ctx, $project->id);
        $this->assertWritablePrince2($project);
        $doc = $this->documentFor($ctx->tenant->id, $project);
        $index = $this->findIndex($doc['registers'], $registerId);
        if ($index === null) {
            throw HttpException::notFound('Register entry not found.', 'prince2_register_entry_not_found');
        }
        $existing = $doc['registers'][$index];
        $errors = [];
        $raw = array_merge($existing, $input);
        $clean = $this->validateRegisterEntry($ctx, $project, $doc, $raw, $existing, $errors);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $now = Dates::now();
        $updated = array_merge($existing, $clean, [
            'updatedAt' => $now,
            'events' => array_slice(array_merge(is_array($existing['events'] ?? null) ? $existing['events'] : [], [[
                'id' => Ids::new('p2ev'), 'type' => 'updated', 'at' => $now, 'by' => $ctx->user->id,
                'summary' => 'Register entry updated (' . (string) ($clean['status'] ?? '') . ').',
            ]]), -100),
        ]);
        $doc['registers'][$index] = $updated;
        $this->appendEvent($doc, 'register_entry_updated', $ctx, 'Register entry updated: ' . $updated['reference'], ['registerId' => $registerId, 'status' => $updated['status']]);
        $this->saveDocument($ctx->tenant->id, $doc);
        return ['entry' => $this->decorateRegister($updated, $this->userNames($ctx->tenant->id))];
    }

    /** @return array<string, mixed> */
    public function deleteRegisterEntry(AuthContextDTO $ctx, string $projectId, string $registerId): array
    {
        $project = $this->projectOrFail($ctx, $projectId);
        $this->access->requireWork($ctx, $project->id);
        $this->assertWritablePrince2($project);
        $doc = $this->documentFor($ctx->tenant->id, $project);
        $index = $this->findIndex($doc['registers'], $registerId);
        if ($index === null) {
            throw HttpException::notFound('Register entry not found.', 'prince2_register_entry_not_found');
        }
        $removed = $doc['registers'][$index];
        array_splice($doc['registers'], $index, 1);
        $this->appendEvent($doc, 'register_entry_deleted', $ctx, 'Register entry deleted: ' . (string) ($removed['reference'] ?? $registerId), ['registerId' => $registerId]);
        $this->saveDocument($ctx->tenant->id, $doc);
        return ['deleted' => true, 'id' => $registerId];
    }

    /** @return array<string, mixed> */
    public function createDecision(AuthContextDTO $ctx, string $projectId, array $input): array
    {
        $project = $this->projectOrFail($ctx, $projectId);
        $this->access->requireWork($ctx, $project->id);
        $this->assertWritablePrince2($project);
        $doc = $this->documentFor($ctx->tenant->id, $project);
        $config = $this->catalog->prince2Config();
        $type = trim((string) ($input['type'] ?? 'stage_gate'));
        $validTypes = array_column(is_array($config['decisionTypes'] ?? null) ? $config['decisionTypes'] : [], 'id');
        $errors = [];
        if (!in_array($type, $validTypes, true)) {
            $errors['type'] = 'Select a valid PRINCE2 decision type.';
        }
        $title = trim((string) ($input['title'] ?? ''));
        if (mb_strlen($title) < 3 || mb_strlen($title) > 200) {
            $errors['title'] = 'Decision title must be between 3 and 200 characters.';
        }
        $context = trim((string) ($input['context'] ?? ''));
        if (mb_strlen($context) > 5000) {
            $errors['context'] = 'Decision context must be 5000 characters or fewer.';
        }
        $stage = trim((string) ($input['stage'] ?? ''));
        if (mb_strlen($stage) > 120) {
            $errors['stage'] = 'Stage name must be 120 characters or fewer.';
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $tolerances = $this->toleranceStatuses($ctx, $project, $doc);
        $exceeded = array_values(array_filter($tolerances, static fn (array $t): bool => $t['status'] === 'exceeded'));
        $toleranceStatus = $exceeded !== [] ? 'exceeded' : 'within';
        $now = Dates::now();
        $decision = [
            'id' => Ids::new('p2dec'),
            'type' => $type,
            'title' => $title,
            'context' => $context,
            'stage' => $stage !== '' ? $stage : null,
            'status' => 'pending',
            'toleranceStatus' => $toleranceStatus,
            'exceededTolerances' => array_column($exceeded, 'id'),
            'requestedBy' => $ctx->user->id,
            'requestedAt' => $now,
            'decidedBy' => null,
            'decidedAt' => null,
            'decision' => null,
            'rationale' => '',
            'snapshot' => [
                'projectKey' => $project->key,
                'governanceFramework' => $project->governanceFramework,
                'tailoring' => $doc['tailoring'],
                'roles' => $doc['roles'],
                'tolerances' => $tolerances,
                'productCount' => count($doc['products']),
                'registerCount' => count($doc['registers']),
                'capturedAt' => $now,
            ],
            'finalSnapshot' => null,
            'events' => [['id' => Ids::new('p2ev'), 'type' => 'proposed', 'at' => $now, 'by' => $ctx->user->id, 'summary' => 'Decision proposed for board or management approval.']],
        ];
        $doc['decisions'][] = $decision;
        $this->appendEvent($doc, 'decision_proposed', $ctx, 'PRINCE2 decision proposed: ' . $title, ['decisionId' => $decision['id'], 'type' => $type, 'toleranceStatus' => $toleranceStatus]);
        $this->saveDocument($ctx->tenant->id, $doc);
        return ['decision' => $this->decorateDecision($decision, $this->userNames($ctx->tenant->id))];
    }

    /** @return array<string, mixed> */
    public function decideDecision(AuthContextDTO $ctx, string $projectId, string $decisionId, array $input): array
    {
        $project = $this->projectOrFail($ctx, $projectId);
        $this->access->requireView($ctx, $project->id);
        $this->assertWritablePrince2($project);
        $doc = $this->documentFor($ctx->tenant->id, $project);
        $index = $this->findIndex($doc['decisions'], $decisionId);
        if ($index === null) {
            throw HttpException::notFound('PRINCE2 decision not found.', 'prince2_decision_not_found');
        }
        $decision = $doc['decisions'][$index];
        if (($decision['status'] ?? '') !== 'pending') {
            throw HttpException::conflict('Decided PRINCE2 decisions are immutable. Propose a new decision instead.', 'prince2_decision_locked');
        }
        $action = strtolower(trim((string) ($input['action'] ?? '')));
        if (!in_array($action, ['approve', 'reject', 'defer'], true)) {
            throw HttpException::validation(['action' => 'Select approve, reject or defer.']);
        }
        $rationale = mb_substr(trim((string) ($input['rationale'] ?? '')), 0, 5000);
        if ($action === 'reject' && $rationale === '') {
            throw HttpException::validation(['rationale' => 'Enter a reason when rejecting a PRINCE2 decision.']);
        }
        $isException = ($decision['type'] ?? '') === 'exception' || ($decision['toleranceStatus'] ?? '') === 'exceeded';
        $isBoardMember = $this->hasSlotDecisionRight($ctx, $project, $doc, 'app:scope_crepe:prince2.board.decide');
        if (!$isBoardMember) {
            $isBoardMember = $this->assignedBoardRoles($ctx, $project, $doc) !== [];
        }
        $canDecide = $this->access->canPrince2Decision($ctx, $project, $isBoardMember, $isException);
        if ($isException) {
            if (!$canDecide) {
                throw HttpException::forbidden('Exception and tolerance-exceeded decisions require an assigned PRINCE2 project board role.');
            }
        } elseif (!$canDecide) {
            throw HttpException::forbidden('Only the project manager or an assigned PRINCE2 project board member can decide this item.');
        }
        $now = Dates::now();
        $status = match ($action) {
            'approve' => 'approved',
            'reject' => 'rejected',
            default => 'deferred',
        };
        $decision['status'] = $status;
        $decision['decision'] = $action;
        $decision['rationale'] = $rationale;
        $decision['decidedBy'] = $ctx->user->id;
        $decision['decidedAt'] = $now;
        $decision['finalSnapshot'] = [
            'decisionId' => $decision['id'],
            'status' => $status,
            'action' => $action,
            'rationale' => $rationale,
            'decidedBy' => $ctx->user->id,
            'decidedAt' => $now,
            'proposalSnapshot' => $decision['snapshot'] ?? [],
            'currentTolerances' => $this->toleranceStatuses($ctx, $project, $doc),
        ];
        $decision['events'] = array_slice(array_merge(is_array($decision['events'] ?? null) ? $decision['events'] : [], [[
            'id' => Ids::new('p2ev'), 'type' => 'decided', 'at' => $now, 'by' => $ctx->user->id,
            'summary' => 'Decision ' . $action . 'd' . ($rationale !== '' ? ': ' . mb_substr($rationale, 0, 160) : '.'),
        ]]), -100);
        $doc['decisions'][$index] = $decision;
        $this->appendEvent($doc, 'decision_decided', $ctx, 'PRINCE2 decision ' . $status . ': ' . (string) $decision['title'], [
            'decisionId' => $decisionId, 'type' => $decision['type'], 'status' => $status, 'toleranceStatus' => $decision['toleranceStatus'],
        ]);
        $this->saveDocument($ctx->tenant->id, $doc);
        return ['decision' => $this->decorateDecision($decision, $this->userNames($ctx->tenant->id))];
    }

    /** @return array<int, array<string, mixed>> */
    public function exportForTenant(string $tenantId): array
    {
        $doc = $this->store->readTenant($tenantId, self::FILE, self::DEFAULT_DOC);
        $rows = [];
        foreach (($doc['items'] ?? []) as $item) {
            if (is_array($item) && ($item['tenantId'] ?? null) === $tenantId) {
                $rows[] = $item;
            }
        }
        return $rows;
    }

    /**
     * Import/merge PRINCE2 documents with project/user/work-item/sprint and workflow reference remapping.
     *
     * @param array<int, array<string, mixed>> $documents
     * @param array<string, string> $projectMap
     * @param array<string, string> $userMap
     * @param array<string, string> $workItemMap
     * @param array<string, string> $sprintMap
     * @param array<string, string> $ticketMap
     * @param array<string, string> $changeMap
     * @param array<string, string> $releaseMap
     */
    public function importForTenant(
        array $documents,
        string $targetTenantId,
        array $projectMap,
        array $userMap,
        array $workItemMap,
        array $sprintMap,
        array $ticketMap = [],
        array $changeMap = [],
        array $releaseMap = [],
    ): int {
        $count = 0;
        $mapId = static fn (mixed $id, array $map): ?string => is_string($id) && isset($map[$id]) ? $map[$id] : null;
        $mapList = static function (mixed $ids, array $map): array {
            $out = [];
            foreach (is_array($ids) ? $ids : [] as $id) {
                if (is_string($id) && isset($map[$id]) && !in_array($map[$id], $out, true)) {
                    $out[] = $map[$id];
                }
            }
            return $out;
        };
        foreach ($documents as $raw) {
            if (!is_array($raw)) {
                continue;
            }
            $mappedProject = $mapId($raw['projectId'] ?? null, $projectMap);
            if ($mappedProject === null) {
                continue;
            }
            $now = Dates::now();
            $roles = [];
            foreach ((is_array($raw['roles'] ?? null) ? $raw['roles'] : []) as $roleId => $userId) {
                $roles[(string) $roleId] = $mapId($userId, $userMap);
            }
            $products = [];
            $productMap = [];
            foreach ((is_array($raw['products'] ?? null) ? $raw['products'] : []) as $product) {
                if (!is_array($product)) {
                    continue;
                }
                $oldId = is_string($product['id'] ?? null) ? $product['id'] : null;
                $newId = Ids::new('p2prod');
                if ($oldId !== null) {
                    $productMap[$oldId] = $newId;
                }
                $product['id'] = $newId;
                $products[] = $product;
            }
            $decorateProducts = [];
            foreach ($products as $product) {
                $product['ownerId'] = $mapId($product['ownerId'] ?? null, $userMap);
                $product['createdBy'] = $mapId($product['createdBy'] ?? null, $userMap);
                $product['approvedBy'] = $mapId($product['approvedBy'] ?? null, $userMap);
                $product['linkedWorkItemIds'] = $mapList($product['linkedWorkItemIds'] ?? [], $workItemMap);
                $product['linkedSprintIds'] = $mapList($product['linkedSprintIds'] ?? [], $sprintMap);
                $product['linkedTicketIds'] = $mapList($product['linkedTicketIds'] ?? [], $ticketMap);
                $product['linkedProductIds'] = $mapList($product['linkedProductIds'] ?? [], $productMap);
                foreach ((is_array($product['events'] ?? null) ? $product['events'] : []) as &$ev) {
                    if (is_array($ev)) {
                        $ev['id'] = Ids::new('p2ev');
                        $ev['by'] = $mapId($ev['by'] ?? null, $userMap);
                    }
                }
                unset($ev);
                $decorateProducts[] = $product;
            }
            $registers = [];
            foreach ((is_array($raw['registers'] ?? null) ? $raw['registers'] : []) as $entry) {
                if (!is_array($entry)) {
                    continue;
                }
                $entry['id'] = Ids::new('p2reg');
                $entry['ownerId'] = $mapId($entry['ownerId'] ?? null, $userMap);
                $entry['createdBy'] = $mapId($entry['createdBy'] ?? null, $userMap);
                $entry['linkedWorkItemId'] = $mapId($entry['linkedWorkItemId'] ?? null, $workItemMap);
                $entry['linkedSprintId'] = $mapId($entry['linkedSprintId'] ?? null, $sprintMap);
                $entry['linkedTicketId'] = $mapId($entry['linkedTicketId'] ?? null, $ticketMap);
                $entry['linkedChangeId'] = $mapId($entry['linkedChangeId'] ?? null, $changeMap);
                $entry['linkedReleaseId'] = $mapId($entry['linkedReleaseId'] ?? null, $releaseMap);
                $entry['linkedProductId'] = $mapId($entry['linkedProductId'] ?? null, $productMap);
                foreach ((is_array($entry['events'] ?? null) ? $entry['events'] : []) as &$ev) {
                    if (is_array($ev)) {
                        $ev['id'] = Ids::new('p2ev');
                        $ev['by'] = $mapId($ev['by'] ?? null, $userMap);
                    }
                }
                unset($ev);
                $registers[] = $entry;
            }
            $decisions = [];
            foreach ((is_array($raw['decisions'] ?? null) ? $raw['decisions'] : []) as $decision) {
                if (!is_array($decision)) {
                    continue;
                }
                $decision['id'] = Ids::new('p2dec');
                $decision['requestedBy'] = $mapId($decision['requestedBy'] ?? null, $userMap);
                $decision['decidedBy'] = $mapId($decision['decidedBy'] ?? null, $userMap);
                $rolesSnapshot = [];
                if (is_array($decision['snapshot']['roles'] ?? null)) {
                    foreach ($decision['snapshot']['roles'] as $rid => $uid) {
                        $rolesSnapshot[(string) $rid] = $mapId($uid, $userMap);
                    }
                    $decision['snapshot']['roles'] = $rolesSnapshot;
                }
                if (is_array($decision['finalSnapshot']['proposalSnapshot']['roles'] ?? null)) {
                    foreach ($decision['finalSnapshot']['proposalSnapshot']['roles'] as $rid => $uid) {
                        $decision['finalSnapshot']['proposalSnapshot']['roles'][(string) $rid] = $mapId($uid, $userMap);
                    }
                }
                foreach ((is_array($decision['events'] ?? null) ? $decision['events'] : []) as &$ev) {
                    if (is_array($ev)) {
                        $ev['id'] = Ids::new('p2ev');
                        $ev['by'] = $mapId($ev['by'] ?? null, $userMap);
                    }
                }
                unset($ev);
                $decisions[] = $decision;
            }
            $events = [];
            foreach ((is_array($raw['events'] ?? null) ? $raw['events'] : []) as $event) {
                if (!is_array($event)) {
                    continue;
                }
                $event['id'] = Ids::new('p2ev');
                $event['by'] = $mapId($event['by'] ?? null, $userMap);
                $events[] = $event;
            }
            $doc = $this->normaliseDocument($targetTenantId, $mappedProject, $raw);
            $doc['roles'] = $roles;
            $doc['products'] = $decorateProducts;
            $doc['registers'] = $registers;
            $doc['decisions'] = $decisions;
            $doc['events'] = $events;
            $doc['updatedAt'] = $now;
            $this->saveDocument($targetTenantId, $doc);
            $count++;
        }
        return $count;
    }

    public function deleteForProject(string $tenantId, string $projectId): void
    {
        $this->store->mutateTenant($tenantId, self::FILE, static function (array &$doc) use ($tenantId, $projectId): void {
            $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            $doc['items'] = array_values(array_filter($items, static fn (mixed $item): bool => !(is_array($item) && ($item['tenantId'] ?? null) === $tenantId && ($item['projectId'] ?? null) === $projectId)));
        }, self::DEFAULT_DOC);
    }

    // ---------------------------------------------------------------------
    // Validation and decoration
    // ---------------------------------------------------------------------

    /** @return array<string, mixed> */
    private function validateProduct(AuthContextDTO $ctx, ProjectDTO $project, array $doc, array $raw, ?array $existing, array &$errors): array
    {
        $config = $this->catalog->prince2Config();
        $type = trim((string) ($raw['type'] ?? ''));
        $validTypes = array_column(is_array($config['productTypes'] ?? null) ? $config['productTypes'] : [], 'id');
        if (!in_array($type, $validTypes, true)) {
            $errors['type'] = 'Select a valid PRINCE2 management product type.';
        }
        $title = trim((string) ($raw['title'] ?? ''));
        if (mb_strlen($title) < 3 || mb_strlen($title) > 200) {
            $errors['title'] = 'Product title must be between 3 and 200 characters.';
        }
        $status = trim((string) ($raw['status'] ?? ($existing['status'] ?? 'draft')));
        if ($status === '') {
            $status = 'draft';
        }
        if (!in_array($status, is_array($config['productStatuses'] ?? null) ? $config['productStatuses'] : [], true)) {
            $errors['status'] = 'Select a valid product status.';
        }
        $content = (string) ($raw['content'] ?? '');
        if (mb_strlen($content) > 10000) {
            $errors['content'] = 'Product content must be 10000 characters or fewer.';
        }
        $stage = trim((string) ($raw['stage'] ?? ''));
        if (mb_strlen($stage) > 120) {
            $errors['stage'] = 'Stage or milestone must be 120 characters or fewer.';
        }
        $dueDate = $this->dateOrNull($raw['dueDate'] ?? null, 'dueDate', $errors);
        $ownerId = $this->optionalUserId($ctx->tenant->id, $raw['ownerId'] ?? null, 'ownerId', $errors);
        $tenantId = $ctx->tenant->id;
        $projectWorkItems = [];
        foreach ($this->workItems->forProject($tenantId, $project->id) as $item) {
            if (!$item->archived) {
                $projectWorkItems[$item->id] = true;
            }
        }
        $projectSprints = [];
        foreach ($this->sprints->forProject($tenantId, $project->id) as $sprint) {
            if (!$sprint->archived) {
                $projectSprints[$sprint->id] = true;
            }
        }
        $linkedWorkItems = Input::stringList($raw['linkedWorkItemIds'] ?? []);
        foreach ($linkedWorkItems as $itemId) {
            if (!isset($projectWorkItems[$itemId])) {
                $errors['linkedWorkItemIds'] = 'Linked work items must belong to this project.';
                break;
            }
        }
        $linkedSprints = Input::stringList($raw['linkedSprintIds'] ?? []);
        foreach ($linkedSprints as $sprintId) {
            if (!isset($projectSprints[$sprintId])) {
                $errors['linkedSprintIds'] = 'Linked sprints must belong to this project.';
                break;
            }
        }
        $linkedTickets = Input::stringList($raw['linkedTicketIds'] ?? []);
        foreach ($linkedTickets as $ticketId) {
            if (!$this->tinyTickets->hasRecord($tenantId, 'ticket', $ticketId)) {
                $errors['linkedTicketIds'] = 'Linked incidents must exist in this tenant.';
                break;
            }
        }
        $productIds = [];
        foreach ($doc['products'] as $product) {
            if ($existing === null || ($product['id'] ?? null) !== ($existing['id'] ?? null)) {
                $productIds[(string) ($product['id'] ?? '')] = true;
            }
        }
        $linkedProducts = Input::stringList($raw['linkedProductIds'] ?? []);
        foreach ($linkedProducts as $productId) {
            if (!isset($productIds[$productId])) {
                $errors['linkedProductIds'] = 'Linked products must be other management products in this project.';
                break;
            }
        }
        return [
            'type' => $type,
            'title' => $title,
            'status' => $status,
            'ownerId' => $ownerId,
            'content' => $content,
            'stage' => $stage !== '' ? $stage : null,
            'dueDate' => $dueDate,
            'linkedWorkItemIds' => array_values(array_unique($linkedWorkItems)),
            'linkedSprintIds' => array_values(array_unique($linkedSprints)),
            'linkedTicketIds' => array_values(array_unique($linkedTickets)),
            'linkedProductIds' => array_values(array_unique($linkedProducts)),
        ];
    }

    /** @return array<string, mixed> */
    private function validateRegisterEntry(AuthContextDTO $ctx, ProjectDTO $project, array $doc, array $raw, ?array $existing, array &$errors): array
    {
        $config = $this->catalog->prince2Config();
        $registerType = trim((string) ($raw['registerType'] ?? ''));
        $validTypes = array_column(is_array($config['registerTypes'] ?? null) ? $config['registerTypes'] : [], 'id');
        if (!in_array($registerType, $validTypes, true)) {
            $errors['registerType'] = 'Select a valid PRINCE2 register type.';
        }
        $title = trim((string) ($raw['title'] ?? ''));
        if (mb_strlen($title) < 3 || mb_strlen($title) > 200) {
            $errors['title'] = 'Register entry title must be between 3 and 200 characters.';
        }
        $description = trim((string) ($raw['description'] ?? ''));
        if (mb_strlen($description) > 5000) {
            $errors['description'] = 'Description must be 5000 characters or fewer.';
        }
        $reference = trim((string) ($raw['reference'] ?? ($existing['reference'] ?? '')));
        if (mb_strlen($reference) > 40) {
            $errors['reference'] = 'Reference must be 40 characters or fewer.';
        }
        $status = trim((string) ($raw['status'] ?? ($existing['status'] ?? 'open')));
        if ($status === '') {
            $status = 'open';
        }
        if (!in_array($status, is_array($config['registerStatuses'] ?? null) ? $config['registerStatuses'] : [], true)) {
            $errors['status'] = 'Select a valid register status.';
        }
        $priority = trim((string) ($raw['priority'] ?? ($existing['priority'] ?? 'medium')));
        $severity = trim((string) ($raw['severity'] ?? ($existing['severity'] ?? ($registerType === 'risk' ? 'medium' : ''))));
        if ($priority !== '' && !in_array($priority, is_array($config['priorities'] ?? null) ? $config['priorities'] : [], true)) {
            $errors['priority'] = 'Select a valid priority.';
        }
        if ($severity !== '' && !in_array($severity, is_array($config['priorities'] ?? null) ? $config['priorities'] : [], true)) {
            $errors['severity'] = 'Select a valid severity.';
        }
        $likelihood = null;
        if (array_key_exists('likelihood', $raw) && $raw['likelihood'] !== null && $raw['likelihood'] !== '') {
            $likelihood = Input::int($raw['likelihood'], null);
            if ($likelihood === null || $likelihood < 1 || $likelihood > 5) {
                $errors['likelihood'] = 'Likelihood must be a whole number between 1 and 5.';
            }
        }
        $dueDate = $this->dateOrNull($raw['dueDate'] ?? null, 'dueDate', $errors);
        $ownerId = $this->optionalUserId($ctx->tenant->id, $raw['ownerId'] ?? null, 'ownerId', $errors);
        $plannedValue = $this->nullableNumber($raw['plannedValue'] ?? null, 'plannedValue', $errors);
        $actualValue = $this->nullableNumber($raw['actualValue'] ?? null, 'actualValue', $errors);
        $tenantId = $ctx->tenant->id;
        $linkedWorkItemId = trim((string) ($raw['linkedWorkItemId'] ?? ''));
        $linkedWorkItemId = $linkedWorkItemId !== '' ? $linkedWorkItemId : null;
        if ($linkedWorkItemId !== null) {
            $item = $this->workItems->find($tenantId, $linkedWorkItemId);
            if ($item === null || $item->projectId !== $project->id || $item->archived) {
                $errors['linkedWorkItemId'] = 'Select an active work item from this project.';
            }
        }
        $linkedSprintId = trim((string) ($raw['linkedSprintId'] ?? ''));
        $linkedSprintId = $linkedSprintId !== '' ? $linkedSprintId : null;
        if ($linkedSprintId !== null) {
            $sprint = $this->sprints->find($tenantId, $linkedSprintId);
            if ($sprint === null || $sprint->projectId !== $project->id || $sprint->archived) {
                $errors['linkedSprintId'] = 'Select a sprint from this project.';
            }
        }
        $linkedTicketId = $this->validateLinkedRecord($tenantId, 'ticket', $raw['linkedTicketId'] ?? null, 'linkedTicketId', 'Linked incident was not found in this tenant.', $errors);
        $linkedChangeId = $this->validateLinkedRecord($tenantId, 'change', $raw['linkedChangeId'] ?? null, 'linkedChangeId', 'Linked change was not found in this tenant.', $errors);
        $linkedReleaseId = $this->validateLinkedRecord($tenantId, 'release', $raw['linkedReleaseId'] ?? null, 'linkedReleaseId', 'Linked release was not found in this tenant.', $errors);
        $linkedProductId = trim((string) ($raw['linkedProductId'] ?? ''));
        $linkedProductId = $linkedProductId !== '' ? $linkedProductId : null;
        if ($linkedProductId !== null) {
            $found = false;
            foreach ($doc['products'] as $product) {
                if (($product['id'] ?? null) === $linkedProductId) {
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                $errors['linkedProductId'] = 'Select a management product from this project.';
            }
        }
        return [
            'registerType' => $registerType,
            'reference' => $reference,
            'title' => $title,
            'description' => $description,
            'status' => $status,
            'priority' => $priority !== '' ? $priority : 'medium',
            'severity' => $severity !== '' ? $severity : null,
            'likelihood' => $likelihood,
            'ownerId' => $ownerId,
            'dueDate' => $dueDate,
            'linkedWorkItemId' => $linkedWorkItemId,
            'linkedSprintId' => $linkedSprintId,
            'linkedTicketId' => $linkedTicketId,
            'linkedChangeId' => $linkedChangeId,
            'linkedReleaseId' => $linkedReleaseId,
            'linkedProductId' => $linkedProductId,
            'plannedValue' => $plannedValue,
            'actualValue' => $actualValue,
        ];
    }

    /** @param array<int, object> $rows @return array<string, mixed>|null */
    private function validateLinkedRecord(string $tenantId, string $recordType, mixed $value, string $field, string $message, array &$errors): ?string
    {
        $id = trim((string) ($value ?? ''));
        if ($id === '') {
            return null;
        }
        if ($this->tinyTickets->hasRecord($tenantId, $recordType, $id)) {
            return $id;
        }
        $errors[$field] = $message;
        return null;
    }

    private function optionalUserId(string $tenantId, mixed $value, string $field, array &$errors): ?string
    {
        $id = trim((string) ($value ?? ''));
        if ($id === '') {
            return null;
        }
        $users = $this->tenantUserIds($tenantId);
        if (!isset($users[$id])) {
            $errors[$field] = 'Select a user from this tenant.';
            return null;
        }
        return $id;
    }

    private function nullableNumber(mixed $value, string $field, array &$errors): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_numeric($value) || (float) $value < 0 || (float) $value > 1000000000) {
            $errors[$field] = 'Enter a non-negative number.';
            return null;
        }
        return round((float) $value, 2);
    }

    private function dateOrNull(mixed $value, string $field, array &$errors): ?string
    {
        $text = trim((string) ($value ?? ''));
        if ($text === '') {
            return null;
        }
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $text, $m) !== 1 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            $errors[$field] = 'Enter a valid date (YYYY-MM-DD).';
            return null;
        }
        return $text;
    }

    private function nextRegisterReference(array $doc, string $registerType): string
    {
        $prefix = match ($registerType) {
            'quality' => 'QUA',
            'risk' => 'RISK',
            'issue' => 'ISS',
            'change' => 'CHG',
            'lesson' => 'LES',
            'benefit' => 'BEN',
            default => strtoupper(substr($registerType, 0, 3)),
        };
        $existing = [];
        foreach ($doc['registers'] as $entry) {
            if (($entry['registerType'] ?? '') === $registerType) {
                $existing[(string) ($entry['reference'] ?? '')] = true;
            }
        }
        $number = count($existing) + 1;
        do {
            $ref = sprintf('P2-%s-%04d', $prefix, $number);
            $number++;
        } while (isset($existing[$ref]));
        return $ref;
    }

    /** @return array<string, mixed> */
    private function decorateProduct(array $product, array $userNames): array
    {
        $product['ownerName'] = isset($product['ownerId']) && is_string($product['ownerId']) ? ($userNames[$product['ownerId']] ?? null) : null;
        return $product;
    }

    /** @return array<string, mixed> */
    private function decorateRegister(array $entry, array $userNames): array
    {
        $entry['ownerName'] = isset($entry['ownerId']) && is_string($entry['ownerId']) ? ($userNames[$entry['ownerId']] ?? null) : null;
        return $entry;
    }

    /** @return array<string, mixed> */
    private function decorateDecision(array $decision, array $userNames): array
    {
        $decision['requestedByName'] = isset($decision['requestedBy']) && is_string($decision['requestedBy']) ? ($userNames[$decision['requestedBy']] ?? null) : null;
        $decision['decidedByName'] = isset($decision['decidedBy']) && is_string($decision['decidedBy']) ? ($userNames[$decision['decidedBy']] ?? null) : null;
        return $decision;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function toleranceStatuses(AuthContextDTO $ctx, ProjectDTO $project, array $doc, ?array $forecast = null): array
    {
        $config = $this->catalog->prince2Config();
        $projectCurrency = $project->currency ?? (string) $this->catalog->costForecast()['currency'];
        $forecast ??= [];
        try {
            if ($forecast === []) {
                $forecast = $this->insights->forecastSeries($ctx, $project->id, []);
            }
        } catch (\Throwable) {
            $forecast = [];
        }
        $projection = $forecast['projection'] ?? [];
        $cost = $forecast['cost'] ?? [];
        $series = is_array($forecast['series'] ?? null) ? $forecast['series'] : [];
        $latest = $series !== [] ? $series[count($series) - 1] : [];
        $totalPoints = (float) ($latest['totalPoints'] ?? 0.0);
        $expectedCompletionDate = $projection['expectedCompletionDate'] ?? null;
        $timeActual = 0.0;
        if ($project->targetDate !== null && $project->targetDate !== '' && is_string($expectedCompletionDate) && $expectedCompletionDate !== '') {
            $timeActual = max(0, $this->diffDays($project->targetDate, $expectedCompletionDate));
        }
        $costProjected = (float) ($cost['projectedAtCompletion'] ?? 0.0);
        $qualityOpen = 0;
        $highRisks = 0;
        $plannedBenefit = 0.0;
        $actualBenefit = 0.0;
        foreach ($doc['registers'] as $entry) {
            $registerType = (string) ($entry['registerType'] ?? '');
            $status = (string) ($entry['status'] ?? 'open');
            $isClosed = in_array($status, ['closed', 'realised'], true);
            if ($registerType === 'quality' && !$isClosed) {
                $qualityOpen++;
            }
            if ($registerType === 'risk' && !$isClosed) {
                $severity = (string) ($entry['severity'] ?? $entry['priority'] ?? 'medium');
                if (in_array($severity, ['high', 'critical'], true)) {
                    $highRisks++;
                }
            }
            if ($registerType === 'benefit') {
                $plannedBenefit += (float) ($entry['plannedValue'] ?? 0);
                $actualBenefit += (float) ($entry['actualValue'] ?? 0);
            }
        }
        $benefitShortfall = $plannedBenefit > 0 ? max(0.0, (($plannedBenefit - $actualBenefit) / $plannedBenefit) * 100) : 0.0;
        $out = [];
        foreach (($config['tolerances'] ?? []) as $def) {
            if (!is_array($def) || !isset($def['id'])) {
                continue;
            }
            $id = (string) $def['id'];
            $stored = is_array($doc['tolerances'][$id] ?? null) ? $doc['tolerances'][$id] : [];
            $threshold = (float) ($stored['threshold'] ?? $def['default'] ?? 0);
            $baseline = array_key_exists('baseline', $stored) && $stored['baseline'] !== null ? (float) $stored['baseline'] : null;
            $actual = 0.0;
            $baselineLabel = null;
            if ($id === 'time') {
                $actual = (float) $timeActual;
            } elseif ($id === 'cost') {
                $actual = $baseline !== null ? max(0.0, $costProjected - $baseline) : 0.0;
                $baselineLabel = $baseline !== null ? (string) $baseline : null;
            } elseif ($id === 'scope') {
                $actual = $baseline !== null ? max(0.0, $totalPoints - $baseline) : 0.0;
                $baselineLabel = $baseline !== null ? (string) $baseline : null;
            } elseif ($id === 'quality') {
                $actual = (float) $qualityOpen;
            } elseif ($id === 'risk') {
                $actual = (float) $highRisks;
            } elseif ($id === 'benefit') {
                $actual = $benefitShortfall;
            }
            $status = 'within';
            if ($actual > $threshold + 0.0001) {
                $status = 'exceeded';
            } elseif ($threshold > 0 && $actual >= $threshold * 0.8) {
                $status = 'warning';
            }
            $displayUnit = $id === 'cost' ? $projectCurrency : (string) ($def['unit'] ?? '');
            $out[] = [
                'id' => $id,
                'label' => (string) ($def['label'] ?? $id),
                'unit' => $displayUnit,
                'currency' => $id === 'cost' ? $projectCurrency : null,
                'description' => (string) ($def['description'] ?? ''),
                'threshold' => round($threshold, 2),
                'baseline' => $baseline,
                'actual' => round($actual, 2),
                'percent' => $threshold > 0 ? round(($actual / $threshold) * 100, 1) : ($actual > 0 ? 100.0 : 0.0),
                'status' => $status,
                'escalated' => $status === 'exceeded',
            ];
        }
        return $out;
    }

    // ---------------------------------------------------------------------
    // Storage and helpers
    // ---------------------------------------------------------------------

    /** @return array<string, mixed> */
    private function documentFor(string $tenantId, ProjectDTO $project): array
    {
        $doc = $this->store->readTenant($tenantId, self::FILE, self::DEFAULT_DOC);
        foreach (($doc['items'] ?? []) as $item) {
            if (is_array($item) && ($item['tenantId'] ?? null) === $tenantId && ($item['projectId'] ?? null) === $project->id) {
                return $this->normaliseDocument($tenantId, $project->id, $item);
            }
        }
        return $this->normaliseDocument($tenantId, $project->id, []);
    }

    /** @return array<string, mixed> */
    private function normaliseDocument(string $tenantId, string $projectId, array $raw): array
    {
        $config = $this->catalog->prince2Config();
        $defaults = is_array($config['defaultTailoring'] ?? null) ? $config['defaultTailoring'] : [];
        $principles = [];
        foreach (($config['principles'] ?? []) as $principle) {
            if (is_array($principle) && isset($principle['id'])) {
                $principles[(string) $principle['id']] = true;
            }
        }
        $tailoring = [
            'size' => (string) ($raw['tailoring']['size'] ?? $defaults['size'] ?? 'medium'),
            'environment' => (string) ($raw['tailoring']['environment'] ?? $defaults['environment'] ?? 'standard'),
            'notes' => (string) ($raw['tailoring']['notes'] ?? $defaults['notes'] ?? ''),
            'principles' => is_array($raw['tailoring']['principles'] ?? null) ? $raw['tailoring']['principles'] + $principles : $principles,
        ];
        $roles = [];
        foreach (($config['roles'] ?? []) as $role) {
            if (is_array($role) && isset($role['id'])) {
                $roleId = (string) $role['id'];
                $roles[$roleId] = is_string($raw['roles'][$roleId] ?? null) ? $raw['roles'][$roleId] : null;
            }
        }
        $tolerances = [];
        foreach (($config['tolerances'] ?? []) as $def) {
            if (!is_array($def) || !isset($def['id'])) {
                continue;
            }
            $id = (string) $def['id'];
            $stored = is_array($raw['tolerances'][$id] ?? null) ? $raw['tolerances'][$id] : [];
            $tolerances[$id] = [
                'threshold' => isset($stored['threshold']) && is_numeric($stored['threshold']) ? (float) $stored['threshold'] : (float) ($def['default'] ?? 0),
                'baseline' => array_key_exists('baseline', $stored) && $stored['baseline'] !== null && is_numeric($stored['baseline']) ? (float) $stored['baseline'] : null,
            ];
        }
        return [
            'tenantId' => $tenantId,
            'projectId' => $projectId,
            'tailoring' => $tailoring,
            'roles' => $roles,
            'tolerances' => $tolerances,
            'products' => is_array($raw['products'] ?? null) ? array_values(array_filter($raw['products'], 'is_array')) : [],
            'registers' => is_array($raw['registers'] ?? null) ? array_values(array_filter($raw['registers'], 'is_array')) : [],
            'decisions' => is_array($raw['decisions'] ?? null) ? array_values(array_filter($raw['decisions'], 'is_array')) : [],
            'events' => is_array($raw['events'] ?? null) ? array_values(array_filter($raw['events'], 'is_array')) : [],
            'updatedAt' => (string) ($raw['updatedAt'] ?? Dates::now()),
        ];
    }

    private function saveDocument(string $tenantId, array $document): void
    {
        $this->store->mutateTenant($tenantId, self::FILE, static function (array &$doc) use ($tenantId, $document): void {
            $doc['version'] = 1;
            $doc['items'] = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            foreach ($doc['items'] as $index => $row) {
                if (is_array($row) && ($row['tenantId'] ?? null) === $tenantId && ($row['projectId'] ?? null) === ($document['projectId'] ?? null)) {
                    $doc['items'][$index] = $document;
                    return;
                }
            }
            $doc['items'][] = $document;
        }, self::DEFAULT_DOC);
    }

    private function appendEvent(array &$doc, string $type, AuthContextDTO $ctx, string $summary, array $details = []): void
    {
        $doc['events'][] = [
            'id' => Ids::new('p2ev'),
            'type' => $type,
            'at' => Dates::now(),
            'by' => $ctx->user->id,
            'byName' => $ctx->user->name,
            'summary' => $summary,
            'details' => $details,
        ];
        $doc['events'] = array_slice($doc['events'], -300);
        $doc['updatedAt'] = Dates::now();
    }

    private function projectOrFail(AuthContextDTO $ctx, string $projectId): ProjectDTO
    {
        $project = $this->projects->find($ctx->tenant->id, $projectId);
        if ($project === null) {
            throw HttpException::notFound('Project not found.', 'project_not_found');
        }
        return $project;
    }

    private function assertPrince2(ProjectDTO $project): void
    {
        if ($project->governanceFramework !== 'prince2') {
            throw HttpException::conflict('Enable PRINCE2 v7 governance on this project first.', 'prince2_not_enabled');
        }
    }

    private function assertWritablePrince2(ProjectDTO $project): void
    {
        $this->assertPrince2($project);
        if ($project->archived) {
            throw HttpException::conflict('Archived projects are read-only.', 'project_archived');
        }
    }

    private function roleSlotStage(string $roleKey): string
    {
        $stages = [
            'executive' => 'directing', 'senior_user' => 'directing', 'senior_supplier' => 'directing',
            'project_manager' => 'managing', 'team_manager' => 'delivering',
            'project_assurance' => 'controlling', 'change_authority' => 'controlling',
        ];
        return $stages[$roleKey] ?? 'delivery';
    }

    /** @param array<string,mixed> $doc @return array<int,RoleSlotAssignmentDTO> */
    private function roleSlotAssignments(ProjectDTO $project, array $doc): array
    {
        $out = [];
        foreach (($this->catalog->prince2Config()['roles'] ?? []) as $role) {
            if (!is_array($role) || !isset($role['id'])) {
                continue;
            }
            $roleId = (string) $role['id'];
            $userId = $doc['roles'][$roleId] ?? null;
            if (!is_string($userId) || trim($userId) === '') {
                continue;
            }
            $out[] = new RoleSlotAssignmentDTO(
                tenantId: $project->tenantId,
                slotId: 'app:scope_crepe:slot.' . $roleId,
                objectType: 'app:scope_crepe:project',
                objectId: $project->id,
                principalId: $userId,
                principalKind: 'user',
                active: true,
                metadata: ['roleKey' => $roleId],
                id: 'prince2:' . $project->id . ':' . $roleId . ':' . $userId,
            );
        }
        return $out;
    }

    private function slotContext(string $actorId, ProjectDTO $project, array $doc): EvaluationContext
    {
        $user = $this->users->findById($actorId);
        $attributes = [
            'app:scope_crepe:attr.project.id' => $project->id,
            'app:scope_crepe:attr.project.type' => $project->type,
            'app:scope_crepe:attr.project.status' => $project->status,
            'app:scope_crepe:attr.project.archived' => $project->archived,
            'app:scope_crepe:attr.project.governance_framework' => $project->governanceFramework,
        ];
        $roles = [];
        if ($user !== null) {
            $roles = array_values(array_map('strval', $user->roles));
            foreach (($this->catalog->prince2Config()['roles'] ?? []) as $role) {
                if (is_array($role) && isset($role['id']) && ($doc['roles'][(string) $role['id']] ?? null) === $actorId) {
                    $roles[] = (string) $role['id'];
                }
            }
        }
        return new EvaluationContext(
            tenantId: $project->tenantId,
            actor: ['id' => $actorId, 'kind' => 'user', 'roles' => array_values(array_unique($roles))],
            app: ['app_id' => 'scope_crepe', 'enabled' => true, 'workspace_id' => $project->id, 'workspace_type' => 'project'],
            object: [
                'type' => 'app:scope_crepe:project', 'id' => $project->id, 'tenantId' => $project->tenantId,
                'state' => $project->status, 'archived' => $project->archived, 'scope' => 'tenant',
            ],
            environment: ['read_only' => false],
            scope: ['type' => 'project', 'id' => $project->id],
            attributes: $attributes,
        );
    }

    /** @param array<string,mixed> $doc @param array<string,string> $errors */
    private function validateRoleSlotAssignments(ProjectDTO $project, array $doc, array &$errors): void
    {
        if ($this->roleSlots === null) {
            return;
        }
        $assignments = $this->roleSlotAssignments($project, $doc);
        foreach ($assignments as $assignment) {
            $others = array_values(array_filter($assignments, static fn (RoleSlotAssignmentDTO $other): bool => $other->id !== $assignment->id));
            try {
                $this->roleSlots->validateAssignment($assignment, $this->slotContext($assignment->principalId, $project, $doc), $others);
            } catch (\Throwable $e) {
                $roleKey = (string) ($assignment->metadata['roleKey'] ?? $assignment->slotId);
                $errors['roles.' . $roleKey] = $e->getMessage();
            }
        }
    }

    /** @param array<string,mixed> $doc */
    private function hasSlotDecisionRight(AuthContextDTO $ctx, ProjectDTO $project, array $doc, string $decisionRight): bool
    {
        if ($this->roleSlots === null) {
            return false;
        }
        $assignments = $this->roleSlotAssignments($project, $doc);
        $context = $this->slotContext($ctx->actorId(), $project, $doc);
        foreach ($this->roleSlots->definitions() as $slot) {
            if ($slot->objectType !== 'app:scope_crepe:project' || !in_array($decisionRight, $slot->decisionRights, true)) {
                continue;
            }
            if ($this->roleSlots->evaluateDecisionRight($context, $decisionRight, $assignments, ['slot_id' => $slot->id])->allowed) {
                return true;
            }
        }
        return false;
    }

    /** @return string[] */
    private function boardRoleIds(array $config): array
    {
        $ids = [];
        foreach (($config['roles'] ?? []) as $role) {
            if (is_array($role) && !empty($role['board']) && isset($role['id'])) {
                $ids[] = (string) $role['id'];
            }
        }
        return $ids;
    }

    /** @return string[] */
    private function assignedBoardRoles(AuthContextDTO $ctx, ProjectDTO $project, array $doc): array
    {
        $assigned = [];
        foreach ($this->boardRoleIds($this->catalog->prince2Config()) as $roleId) {
            if (($doc['roles'][$roleId] ?? null) === $ctx->user->id) {
                $assigned[] = $roleId;
            }
        }
        return $assigned;
    }

    /** @return array<string, string> */
    private function tenantUserIds(string $tenantId): array
    {
        $out = [];
        foreach ($this->users->forTenant($tenantId) as $user) {
            $out[$user->id] = $user->name;
        }
        return $out;
    }

    /** @return array<string, string> */
    private function userNames(string $tenantId): array
    {
        return $this->tenantUserIds($tenantId);
    }

    /** @return array<int, array{id:string,name:string}> */
    private function userOptions(string $tenantId): array
    {
        $rows = [];
        foreach ($this->users->forTenant($tenantId) as $user) {
            if ($user->active) {
                $rows[] = ['id' => $user->id, 'name' => $user->name];
            }
        }
        usort($rows, static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));
        return $rows;
    }

    private function findIndex(array $rows, string $id): ?int
    {
        foreach ($rows as $index => $row) {
            if (is_array($row) && ($row['id'] ?? null) === $id) {
                return (int) $index;
            }
        }
        return null;
    }

    private function diffDays(string $from, string $to): int
    {
        $a = strtotime($from . ' 00:00:00 UTC');
        $b = strtotime($to . ' 00:00:00 UTC');
        if ($a === false || $b === false) {
            return 0;
        }
        return (int) round(($b - $a) / 86400);
    }

    /** @return array<string, mixed> */
    private function projectHeader(ProjectDTO $project): array
    {
        $type = $this->catalog->projectType($project->type) ?? [];
        return [
            'id' => $project->id,
            'key' => $project->key,
            'name' => $project->name,
            'type' => $project->type,
            'governanceFramework' => $project->governanceFramework,
            'status' => $project->status,
            'archived' => $project->archived,
            'currency' => $project->currency ?? $this->catalog->costForecast()['currency'],
            'configuredCurrency' => $project->currency,
            'targetDate' => $project->targetDate,
            'sprintLengthDays' => $project->sprintLengthDays,
        ];
    }
}
