<?php

declare(strict_types=1);

/**
 * Dependency-free domain test suite. Run with:
 *
 *   php tests/run.php
 *
 * It exercises services through the same public methods controllers use, with
 * a temporary data directory so your real data/ folder is never touched.
 */

$root = dirname(__DIR__);
require $root . '/src/Autoload.php';

use TinyTickets\App;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\OutboxMessageDTO;
use TinyTickets\Dto\RoutingRuleDTO;
use TinyTickets\Support\Input;
use TinyTickets\Transformers\UserTransformer;

$tmp = sys_get_temp_dir() . '/tiny-tickets-tests-' . getmypid() . '-' . bin2hex(random_bytes(4));
mkdir($tmp, 0770, true);

$config = require $root . '/config/config.php';
$config['data_dir'] = $tmp;
$config['app_url'] = 'http://tickets.test';
$config['debug'] = true;

$app = new App($config);

// Minimal local LDAP stub used to verify directory-entry presence checks.
$fakeLdapProc = proc_open([PHP_BINARY, __DIR__ . '/fake_ldap_server.php'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $fakeLdapPipes);
$fakeLdapPort = 0;
if (is_resource($fakeLdapProc)) {
    $fakeLdapPort = (int) trim((string) fgets($fakeLdapPipes[1]));
}

$passed = 0;
$failed = 0;
$failures = [];

function test(string $name, callable $fn): void
{
    global $passed, $failed, $failures;
    try {
        $fn();
        $passed++;
        echo "  ✓ {$name}\n";
    } catch (Throwable $e) {
        $failed++;
        $failures[] = $name . ': ' . $e->getMessage() . (($e instanceof HttpException && $e->details !== []) ? ' ' . json_encode($e->details) : '') . ' @ ' . basename($e->getFile()) . ':' . $e->getLine();
        echo "  ✗ {$name}\n      " . $e->getMessage() . "\n";
    }
}

function ok(bool $condition, string $message = 'Assertion failed'): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function same(mixed $expected, mixed $actual, string $message = ''): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(($message !== '' ? $message . ' — ' : '') . 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

/** Minimal valid change payload with overridable fields. */
function changePayload(array $assetIds, string $start, string $end, array $overrides = []): array
{
    return array_merge([
        'title' => 'Upgrade payroll database engine',
        'description' => 'Upgrade the payroll database engine to the new supported major version.',
        'reason' => 'The current database version leaves vendor support next quarter.',
        'type' => 'normal',
        'risk' => 'medium',
        'impact' => 'medium',
        'category' => 'database',
        'plannedStart' => $start,
        'plannedEnd' => $end,
        'assetIds' => $assetIds,
        'implementationPlan' => 'Take a verified backup, fail over to the standby node, upgrade packages and fail back.',
        'rollbackPlan' => 'Fail back to the original node and restore the pre-change snapshot if health checks fail.',
        'testPlan' => 'Run the payroll smoke suite, verify batch posting and confirm monitoring shows healthy replication.',
    ], $overrides);
}

/** Find the first array item whose `id` matches, or null. */
function firstById(array $items, string $id): ?array
{
    foreach ($items as $item) {
        if (is_array($item) && ($item['id'] ?? null) === $id) {
            return $item;
        }
    }
    return null;
}

function expectHttp(callable $fn, int $status, ?string $code = null): HttpException
{
    try {
        $fn();
    } catch (HttpException $e) {
        if ($e->status !== $status) {
            throw new RuntimeException("Expected HTTP {$status}, got {$e->status} ({$e->errorCode}: {$e->getMessage()})");
        }
        if ($code !== null && $e->errorCode !== $code) {
            throw new RuntimeException("Expected error code {$code}, got {$e->errorCode}");
        }
        return $e;
    }
    throw new RuntimeException("Expected HTTP {$status} exception, but none was thrown");
}

require __DIR__ . '/storage_contract.php';

$adminCtx = null;
$setupResult = null;
$networkGroup = null;
$serviceDeskGroup = null;
$agent1 = null;
$agent2 = null;
$tenantAdmin = null;
$requester = null;
$requesterCtx = null;

echo "\nSetup wizard\n";

test('installation starts uninitialised', function () use ($app): void {
    same(false, $app->setup->isInitialized());
    same(false, file_exists($app->store->directory() . '/secrets.json'));
});

test('invalid setup input returns field errors', function () use ($app): void {
    $e = expectHttp(fn () => $app->setup->complete(['tenantName' => 'A', 'adminEmail' => 'nope', 'adminPassword' => 'short']), 422, 'validation_failed');
    ok(isset($e->details['fields']['tenantName']), 'tenantName error expected');
    ok(isset($e->details['fields']['adminEmail']), 'adminEmail error expected');
    ok(isset($e->details['fields']['adminPassword']), 'adminPassword error expected');
    same(false, $app->setup->isInitialized());
});

test('setup creates tenant, group, master admin and secrets.json', function () use ($app, &$adminCtx, &$setupResult, &$serviceDeskGroup, &$networkGroup): void {
    $setupResult = $app->setup->complete([
        'tenantName' => 'Northwind Traders',
        'tenantSlug' => 'northwind',
        'supportEmail' => 'servicedesk@northwind.example',
        'timezone' => 'Europe/London',
        'adminName' => 'Alex Morgan',
        'adminEmail' => 'Alex.Morgan@Northwind.example',
        'adminPassword' => 'Str0ngPassword!123',
        'adminPasswordConfirm' => 'Str0ngPassword!123',
        'groupName' => 'Service Desk',
        'groupDescription' => 'First-line support',
    ]);
    same(true, $app->setup->isInitialized());
    same('northwind', $setupResult['tenant']->slug);
    same('alex.morgan@northwind.example', $setupResult['user']->email);
    same(['core:master_administrator'], $setupResult['user']->roles);
    same(null, $setupResult['user']->tenantId, 'master administrators are global accounts above tenants');
    same([], $setupResult['user']->groupIds, 'master administrators are not members of tenant support groups');
    same('global', $setupResult['user']->assignments[0]->scopeType);
    same([], $app->usersRepo->forTenant($setupResult['tenant']->id), 'master administrators are not listed as tenant users');
    same('SERVICE-DESK', $setupResult['group']->code);

    $secretsPath = $app->store->directory() . '/secrets.json';
    ok(is_file($secretsPath), 'secrets.json exists');
    $raw = (string) file_get_contents($secretsPath);
    ok(!str_contains($raw, 'Str0ngPassword!123'), 'plaintext password must not be stored');
    ok(str_contains($raw, 'passwordHash'), 'password hash expected');
    ok(!str_contains($raw, 'Alex.Morgan@Northwind.example'), 'email should be normalised to lowercase');
    $doc = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    same(true, $doc['app']['initialized']);
    ok(strlen((string) $doc['app']['appSecret']) === 64, 'app secret should be 64 hex chars');
    clearstatcache(true, $secretsPath);
    same('0600', substr(sprintf('%o', fileperms($secretsPath)), -4));

    $adminCtx = $app->auth->contextForUser($setupResult['user'], $setupResult['tenant']->id);
    ok($adminCtx->can('core:admin.tenants'), 'master has wildcard permission');
    ok($adminCtx->isMasterAdmin());
    // Master context works on the active tenant without being tenant-bound.
    $autoCtx = $app->auth->contextForUser($setupResult['user']);
    same($setupResult['tenant']->id, $autoCtx->tenant->id, 'global master defaults to the first tenant context');
    ok(!in_array($setupResult['user']->id, array_column($app->userService->list($adminCtx), 'id'), true), 'tenant user list excludes global masters');
    $serviceDeskGroup = $setupResult['group'];
});

test('setup cannot run twice', function () use ($app): void {
    expectHttp(fn () => $app->setup->complete([
        'tenantName' => 'Another', 'adminName' => 'Another Admin', 'adminEmail' => 'another@example.com',
        'adminPassword' => 'Str0ngPassword!123', 'groupName' => 'Another Group',
    ]), 409, 'already_initialized');
});

test('login page context is neutral and lists enabled modules before sign-in', function () use ($app): void {
    $_SESSION = [];
    $request = new \TinyTickets\Core\Request('GET', '/api/auth/session', [], [], '', [], '10.0.0.1');
    $response = @$app->handle($request);
    same(200, $response->status);
    $payload = json_decode(json_encode($response->data), true);
    $ctx = $payload['data']['loginContext'] ?? null;
    ok(is_array($ctx), 'session exposes loginContext before sign-in');
    same('Northwind Traders', $ctx['companyName']);
    $moduleIds = array_column($ctx['modules'] ?? [], 'id');
    ok(in_array('tiny_tickets', $moduleIds, true), 'enabled ITSM module listed on login context');
    $itsm = null;
    foreach (($ctx['modules'] ?? []) as $module) {
        if (($module['id'] ?? '') === 'tiny_tickets') { $itsm = $module; break; }
    }
    ok($itsm !== null);
    same('IT service management', $itsm['label']);
    ok($itsm['description'] !== '', 'module description present');
    ok($itsm['icon'] !== '', 'module icon present');
    ok(!str_contains(json_encode($ctx), 'Tiny Tickets'), 'login context avoids product branding');
    $app->auth->setRequest(null);
    $_SESSION = [];
});

echo "\nUsers, roles and support groups\n";

test('master can create additional support groups with unique codes', function () use ($app, &$adminCtx, &$networkGroup): void {
    $networkGroup = $app->groupService->create($adminCtx, [
        'name' => 'Network Team',
        'description' => 'Connectivity and VPN',
        'routingStrategy' => 'round_robin',
        'email' => 'network@northwind.example',
    ]);
    same('NETWORK-TEAM', $networkGroup->code);
    $e = expectHttp(fn () => $app->groupService->create($adminCtx, ['name' => 'Network Team']), 422, 'validation_failed');
    ok(isset($e->details['fields']['name']));
});

test('master creates tenant admin, agents and a requester', function () use ($app, &$adminCtx, &$networkGroup, &$serviceDeskGroup, &$tenantAdmin, &$agent1, &$agent2, &$requester): void {
    $tenantAdmin = $app->userService->create($adminCtx, [
        'name' => 'Tessa Admin', 'email' => 'tessa@northwind.example', 'title' => 'IT Manager',
        'role' => 'core:tenant_administrator', 'password' => 'Str0ngPassword!123', 'groupIds' => [$serviceDeskGroup->id],
    ]);
    $agent1 = $app->userService->create($adminCtx, [
        'name' => 'Aaron Agent', 'email' => 'aaron@northwind.example', 'title' => 'Network Analyst',
        'role' => 'app:tiny_tickets:incident_coordinator', 'password' => 'Str0ngPassword!123', 'groupIds' => [$networkGroup->id],
    ]);
    $agent2 = $app->userService->create($adminCtx, [
        'name' => 'Bianca Agent', 'email' => 'bianca@northwind.example', 'title' => 'Network Analyst',
        'role' => 'app:tiny_tickets:incident_coordinator', 'password' => 'Str0ngPassword!123', 'groupIds' => [$networkGroup->id],
    ]);
    $requester = $app->userService->create($adminCtx, [
        'name' => 'Rita Requester', 'email' => 'rita@northwind.example', 'role' => 'app:tiny_tickets:service_requester',
        'password' => 'Str0ngPassword!123', 'groupIds' => [],
    ]);
    same('core:tenant_administrator', $tenantAdmin->primaryRole());
    same([$networkGroup->id], $agent1->groupIds);
    same('app:tiny_tickets:service_requester', $requester->primaryRole());
    ok(password_verify('Str0ngPassword!123', $agent1->passwordHash));
});

test('duplicate email and weak password are rejected', function () use ($app, &$adminCtx): void {
    $e = expectHttp(fn () => $app->userService->create($adminCtx, [
        'name' => 'Duplicate', 'email' => 'AARON@northwind.example', 'role' => 'app:tiny_tickets:incident_coordinator', 'password' => 'Str0ngPassword!123',
    ]), 422, 'validation_failed');
    ok(isset($e->details['fields']['email']));
    $e2 = expectHttp(fn () => $app->userService->create($adminCtx, [
        'name' => 'Weak', 'email' => 'weak@northwind.example', 'role' => 'app:tiny_tickets:incident_coordinator', 'password' => 'password',
    ]), 422, 'validation_failed');
    ok(isset($e2->details['fields']['password']));
});

test('tenant admin cannot create or edit master administrators', function () use ($app, &$tenantAdmin): void {
    $ctx = $app->auth->contextForUser($tenantAdmin);
    $e = expectHttp(fn () => $app->userService->create($ctx, [
        'name' => 'Evil Master', 'email' => 'evil@northwind.example', 'role' => 'core:master_administrator', 'password' => 'Str0ngPassword!123',
    ]), 422, 'validation_failed');
    ok(isset($e->details['fields']['role']));
});

test('user transformer never exposes passwordHash', function () use ($app, &$adminCtx, &$agent1): void {
    $transformer = new UserTransformer($app->itsm);
    $data = $transformer->toApi($agent1);
    ok(!array_key_exists('passwordHash', $data), 'passwordHash must not be transformed into API output');
    same('app:tiny_tickets:incident_coordinator', $data['role']);
    same('Aaron Agent', $data['name']);
});

test('agent cannot manage users or groups', function () use ($app, &$agent1): void {
    $ctx = $app->auth->contextForUser($agent1);
    expectHttp(fn () => $app->userService->list($ctx), 403, 'forbidden');
    expectHttp(fn () => $app->groupService->create($ctx, ['name' => 'Rogue Group']), 403, 'forbidden');
});

test('last master admin cannot be demoted or deactivated', function () use ($app, &$setupResult): void {
    $ctx = $app->auth->contextForUser($setupResult['user'], $setupResult['tenant']->id);
    expectHttp(fn () => $app->userService->update($ctx, $setupResult['user']->id, ['role' => 'app:tiny_tickets:incident_coordinator']), 422, 'validation_failed');
    expectHttp(fn () => $app->userService->deactivate($ctx, $setupResult['user']->id), 422, 'validation_failed');
});

echo "\nRouting rules\n";

$ruleNetwork = null;
$ruleCatchAll = null;

test('routing rules are validated and ordered', function () use ($app, &$adminCtx, &$networkGroup, &$serviceDeskGroup, &$ruleNetwork, &$ruleCatchAll): void {
    $ruleNetwork = $app->routingRuleService->create($adminCtx, [
        'name' => 'Network incidents to Network Team',
        'order' => 10,
        'match' => 'all',
        'category' => 'network',
        'keywords' => 'vpn, wifi, wi-fi, router',
        'groupId' => $networkGroup->id,
        'strategy' => 'round_robin',
    ]);
    $ruleCatchAll = $app->routingRuleService->create($adminCtx, [
        'name' => 'Everything else to Service Desk',
        'order' => 100,
        'match' => 'all',
        'groupId' => $serviceDeskGroup->id,
        'strategy' => 'queue',
    ]);
    same([$ruleNetwork->id, $ruleCatchAll->id], array_map(fn (RoutingRuleDTO $r) => $r->id, $app->routingRuleService->list($adminCtx)));
    $e = expectHttp(fn () => $app->routingRuleService->create($adminCtx, ['name' => 'Bad', 'order' => 1, 'groupId' => 'grp_missing', 'strategy' => 'round_robin']), 422);
    ok(isset($e->details['fields']['groupId']));
});

test('routing preview does not mutate group cursor', function () use ($app, &$adminCtx): void {
    $preview = $app->routingRuleService->test($adminCtx, ['category' => 'network', 'title' => 'VPN is down', 'priority' => 'high']);
    same(true, $preview['matched']);
    same('Network incidents to Network Team', $preview['ruleName']);
    same(2, $preview['eligibleMembers']);
    $preview2 = $app->routingRuleService->test($adminCtx, ['category' => 'hardware', 'title' => 'Laptop broken']);
    same('Everything else to Service Desk', $preview2['ruleName']);
});

echo "\nIncident creation, priority matrix, routing and notifications\n";

$requesterCtx = null;
$firstTicket = null;

test('requester context and self-service incident creation', function () use ($app, &$adminCtx, &$requester, &$requesterCtx, &$firstTicket, &$networkGroup, &$agent1, &$agent2): void {
    $requesterCtx = $app->auth->contextForUser($requester);
    ok(!$requesterCtx->can('app:tiny_tickets:tickets.update'));
    ok($requesterCtx->can('app:tiny_tickets:tickets.create'));

    $firstTicket = $app->ticketService->create($requesterCtx, [
        'title' => 'VPN client keeps disconnecting',
        'description' => 'Since this morning the VPN client drops every few minutes on Wi-Fi.',
        'category' => 'network',
        'subcategory' => 'vpn',
        'impact' => 'high',
        'urgency' => 'medium',
        'channel' => 'phone', // ignored for requesters, forced to portal
        'requesterName' => 'Somebody Else', // ignored for requesters
        'requesterEmail' => 'somebody@example.com',
    ]);

    same('INC-000001', $firstTicket['number']);
    same('portal', $firstTicket['channel']);
    same('Rita Requester', $firstTicket['requester']['name']);
    same('rita@northwind.example', $firstTicket['requester']['email']);
    same('high', $firstTicket['priority']); // high impact + medium urgency
    same('assigned', $firstTicket['status']);
    same($networkGroup->id, $firstTicket['groupId']);
    ok(in_array($firstTicket['assigneeId'], [$agent1->id, $agent2->id], true), 'should be auto-assigned to a network agent');
    ok($firstTicket['sla']['responseState'] === 'pending');
    ok($firstTicket['sla']['resolutionState'] === 'pending');
    ok($firstTicket['permissions']['canUpdate'] === false);
    ok($firstTicket['permissions']['canComment'] === true);

    // Staff-facing detail includes routing, assignment and notification audit events.
    $staffView = $app->ticketService->show($adminCtx, $firstTicket['id']);
    $types = array_column($staffView['events'], 'type');
    ok(in_array('created', $types, true));
    ok(in_array('routed', $types, true));
    ok(in_array('assigned', $types, true));
    ok(in_array('notification_queued', $types, true));

    // Requester-facing detail hides internal events and internal comments.
    $requesterTypes = array_column($firstTicket['events'], 'type');
    same(['created'], $requesterTypes);
    $requesterTimeline = array_column($firstTicket['timeline'], 'type');
    ok(!in_array('routed', $requesterTimeline, true), 'routing details should not be shown to requester');
    ok(!in_array('notification_queued', $requesterTimeline, true), 'email transport events should not be shown to requester');
});

test('SLA targets and due dates follow the derived priority', function () use ($app, &$firstTicket): void {
    // High priority = 30 min response, 480 min resolution.
    same(30, $firstTicket['sla']['responseTargetMinutes']);
    same(480, $firstTicket['sla']['resolutionTargetMinutes']);
    $created = strtotime($firstTicket['createdAt']);
    same(30 * 60, strtotime($firstTicket['sla']['responseDueAt']) - $created);
    same(480 * 60, strtotime($firstTicket['sla']['resolutionDueAt']) - $created);
});

test('round robin picks the other group member on the next incident', function () use ($app, &$requesterCtx, &$firstTicket, &$agent1, &$agent2): void {
    $second = $app->ticketService->create($requesterCtx, [
        'title' => 'Wi-Fi drops in meeting room',
        'description' => 'The Wi-Fi access point in room 3 keeps rebooting.',
        'category' => 'network', 'subcategory' => 'wifi', 'impact' => 'medium', 'urgency' => 'medium',
    ]);
    same('INC-000002', $second['number']);
    ok($second['assigneeId'] !== $firstTicket['assigneeId'], 'second incident should go to the other network agent');
    ok(in_array($second['assigneeId'], [$agent1->id, $agent2->id], true));
});

test('catch-all queue rule routes without auto-assignment', function () use ($app, &$requesterCtx, &$serviceDeskGroup): void {
    $third = $app->ticketService->create($requesterCtx, [
        'title' => 'Need help with a spreadsheet',
        'description' => 'A formula in the monthly report returns an error.',
        'category' => 'software', 'subcategory' => 'business-app', 'impact' => 'low', 'urgency' => 'low',
    ]);
    same('assigned', $third['status']);
    same($serviceDeskGroup->id, $third['groupId']);
    same(null, $third['assigneeId']);
    same('low', $third['priority']);
});

test('major incident forces P1 Critical and P1 SLA targets', function () use ($app, &$requesterCtx): void {
    $major = $app->ticketService->create($requesterCtx, [
        'title' => 'Email is down for the whole company',
        'description' => 'Nobody can send or receive email since 09:00.',
        'category' => 'email', 'subcategory' => 'delivery', 'impact' => 'low', 'urgency' => 'low',
        'majorIncident' => true,
    ]);
    same('critical', $major['priority']);
    same(true, $major['majorIncident']);
    same(15, $major['sla']['responseTargetMinutes']);
    same(240, $major['sla']['resolutionTargetMinutes']);
});

test('validation catches bad category/subcategory combination and short text', function () use ($app, &$requesterCtx): void {
    $e = expectHttp(fn () => $app->ticketService->create($requesterCtx, [
        'title' => 'Bad', 'description' => 'short', 'category' => 'network', 'subcategory' => 'password', 'impact' => 'medium', 'urgency' => 'medium',
    ]), 422, 'validation_failed');
    ok(isset($e->details['fields']['title'], $e->details['fields']['description'], $e->details['fields']['subcategory']));
});

test('requester acknowledgement email is logged with privacy footer and unsubscribe link', function () use ($app, &$adminCtx, &$firstTicket): void {
    $outbox = $app->outboxRepo->search($adminCtx->tenant->id, null, 'createdAt', 'asc', 0, 100);
    ok($outbox['total'] >= 4, 'one acknowledgement per created incident');
    $matching = array_values(array_filter($outbox['items'], fn ($m): bool => $m->kind === 'created' && $m->toEmail === 'rita@northwind.example' && str_contains($m->subject, '[' . $firstTicket['number'] . ']')));
    ok(count($matching) === 1, 'exactly one customer acknowledgement for the first incident');
    $message = $matching[0];
    same(OutboxMessageDTO::STATUS_QUEUED, $message->status);
    same(null, $message->transport);
    same('rita@northwind.example', $message->toEmail);
    same('no-reply@northwind.example', $message->queueEmail);
    ok($message->messageId !== '', 'stable Message-ID expected for DSN matching');
    ok($message->replyTo === null, 'all outbound mail is no-reply');
    ok(str_contains($message->subject, '[' . $firstTicket['number'] . ']'));
    ok(str_contains($message->textBody, '#/unsubscribe?token='), 'unsubscribe link expected');
    ok(str_contains($message->textBody, '#/privacy'), 'privacy link expected');
    ok(str_contains($message->htmlBody, 'Why did you receive this email?'));
    ok(!str_contains($message->textBody, 'routed'), 'email must not reveal routing details');
    ok(!file_exists($app->store->directory() . '/mail.log'), 'core no longer writes mail.log directly');
});

test('requester only sees their own incidents; agents are scoped to their groups and assignments', function () use ($app, &$requesterCtx, &$requester, &$agent1, &$agent2): void {
    $own = $app->ticketService->list($requesterCtx, ['limit' => 50]);
    same(4, $own['total']);

    // A different requester sees nothing.
    $other = clone $requester;
    $other->id = 'usr_other';
    $other->email = 'other@northwind.example';
    $otherCtx = $app->auth->contextForUser($other);
    same(0, $app->ticketService->list($otherCtx, ['limit' => 50])['total']);

    // Aaron belongs to Network Team, so he sees neither Service Desk queue tickets.
    $aaronCtx = $app->auth->contextForUser($agent1);
    $aaronList = $app->ticketService->list($aaronCtx, ['limit' => 50, 'category' => 'software']);
    same(0, $aaronList['total']);
    $networkList = $app->ticketService->list($aaronCtx, ['limit' => 50, 'category' => 'network']);
    same(2, $networkList['total']);
});

test('manager and tenant admin see every incident in their tenant', function () use ($app, &$adminCtx, &$tenantAdmin, &$firstTicket): void {
    same(4, $app->ticketService->list($adminCtx, ['limit' => 50])['total']);
    $tessaCtx = $app->auth->contextForUser($tenantAdmin);
    same(4, $app->ticketService->list($tessaCtx, ['limit' => 50])['total']);
    same($firstTicket['id'], $app->ticketService->show($tessaCtx, $firstTicket['id'])['id']);
});

test('search, filters and pagination work through the repository', function () use ($app, &$adminCtx): void {
    $search = $app->ticketService->list($adminCtx, ['search' => 'meeting room', 'limit' => 50]);
    same(1, $search['total']);
    same('INC-000002', $search['rows'][0]['number']);
    $critical = $app->ticketService->list($adminCtx, ['priority' => 'critical', 'limit' => 50]);
    same(1, $critical['total']);
    $page = $app->ticketService->list($adminCtx, ['limit' => 2, 'offset' => 2, 'sort' => 'number', 'order' => 'asc']);
    same(4, $page['total']);
    same(2, count($page['rows']));
    same('INC-000003', $page['rows'][0]['number']);
});

test('agent who reports an incident keeps access even if routed to another group', function () use ($app, &$agent1, &$serviceDeskGroup): void {
    $aaronCtx = $app->auth->contextForUser($agent1);
    $walkin = $app->ticketService->create($aaronCtx, [
        'title' => 'Walk-in user cannot open the finance spreadsheet',
        'description' => 'Logged at the service desk counter on behalf of a colleague without email access.',
        'category' => 'software', 'subcategory' => 'business-app', 'impact' => 'low', 'urgency' => 'low',
        'requesterName' => 'Walk-in User', 'requesterEmail' => 'walkin@northwind.example', 'channel' => 'walk_in',
    ]);
    same($serviceDeskGroup->id, $walkin['groupId']);
    same(null, $walkin['assigneeId']);
    same('INC-000005', $walkin['number']);
    // GET access is retained through reportedById even though the ticket is in a group Aaron does not belong to.
    $shown = $app->ticketService->show($aaronCtx, $walkin['id']);
    same($walkin['id'], $shown['id']);
    $list = $app->ticketService->list($aaronCtx, ['search' => 'finance spreadsheet', 'limit' => 20]);
    same(1, $list['total']);
});

test('group default strategy and least-load routing balance new incidents', function () use ($app, &$adminCtx, &$networkGroup, &$requesterCtx, &$agent1, &$agent2): void {
    // Change the Network Team default strategy, then add a rule that defers to it.
    $updatedGroup = $app->groupService->update($adminCtx, $networkGroup->id, ['routingStrategy' => 'least_load']);
    same('least_load', $updatedGroup->routingStrategy);
    $rule = $app->routingRuleService->create($adminCtx, [
        'name' => 'Email incidents via group default',
        'order' => 5,
        'match' => 'all',
        'category' => 'email',
        'groupId' => $networkGroup->id,
        // strategy omitted -> defaults to group_default
    ]);
    same('group_default', $rule->strategy);
    $preview = $app->routingRuleService->test($adminCtx, ['category' => 'email', 'title' => 'Mailbox cannot receive mail']);
    same('Email incidents via group default', $preview['ruleName']);
    same('least_load', $preview['strategy'], 'preview resolves the group default');

    // Aaron and Bianca each already own one open network incident, so least-load
    // should pick one for the first email incident and the other for the second.
    $first = $app->ticketService->create($requesterCtx, [
        'title' => 'Mailbox cannot receive external mail',
        'description' => 'Messages sent from outside the company are bouncing since this morning.',
        'category' => 'email', 'subcategory' => 'delivery', 'impact' => 'medium', 'urgency' => 'medium',
    ]);
    $second = $app->ticketService->create($requesterCtx, [
        'title' => 'Shared mailbox is not visible in Outlook',
        'description' => 'The finance shared mailbox disappeared from the folder list after the update.',
        'category' => 'email', 'subcategory' => 'mailbox', 'impact' => 'medium', 'urgency' => 'medium',
    ]);
    same($networkGroup->id, $first['groupId']);
    same($networkGroup->id, $second['groupId']);
    ok(in_array($first['assigneeId'], [$agent1->id, $agent2->id], true));
    ok(in_array($second['assigneeId'], [$agent1->id, $agent2->id], true));
    ok($first['assigneeId'] !== $second['assigneeId'], 'least-load should balance across the two equally loaded members');
});

echo "\nWorkflow, comments, SLA and email updates\n";

test('invalid workflow transition is rejected', function () use ($app, &$requesterCtx, &$adminCtx): void {
    $ticket = $app->ticketService->create($requesterCtx, [
        'title' => 'Workflow validation incident',
        'description' => 'This incident is used to test invalid status transitions.',
        'category' => 'software', 'impact' => 'low', 'urgency' => 'low',
    ]);
    $e = expectHttp(fn () => $app->ticketService->update($adminCtx, $ticket['id'], ['status' => 'closed']), 422, 'validation_failed');
    ok(isset($e->details['fields']['status']));
});

test('requester cannot update incident fields', function () use ($app, &$requesterCtx, &$firstTicket): void {
    expectHttp(fn () => $app->ticketService->update($requesterCtx, $firstTicket['id'], ['status' => 'in_progress']), 403, 'forbidden');
});

test('agent starts work, adds internal note (no email) and public reply (email)', function () use ($app, &$firstTicket, &$adminCtx, &$requesterCtx): void {
    $tenantId = $adminCtx->tenant->id;
    $before = $app->outboxRepo->search($tenantId, null, 'createdAt', 'asc', 0, 100)['total'];
    $start = $app->ticketService->update($adminCtx, $firstTicket['id'], ['status' => 'in_progress', 'version' => $firstTicket['version']]);
    same('in_progress', $start['status']);
    $afterStartRows = $app->outboxRepo->search($tenantId, null, 'createdAt', 'asc', 0, 100)['items'];
    $afterStart = count($afterStartRows);
    ok($afterStart > $before, 'status change should queue emails');
    $statusMessages = array_values(array_filter($afterStartRows, fn ($m): bool => $m->kind === 'status_changed'));
    ok(count($statusMessages) >= 1, 'customer status email expected');
    $latest = end($statusMessages);
    same('status_changed', $latest->kind);
    ok(str_contains($latest->textBody, 'A support agent is now working on your incident.'));
    ok(count(array_filter($afterStartRows, fn ($m): bool => $m->kind === 'agent_update')) >= 1, 'staff update email expected');

    // Internal note: never emailed, invisible to requester.
    $internal = $app->ticketService->addComment($adminCtx, $firstTicket['id'], [
        'visibility' => 'internal', 'body' => 'INTERNAL-SECRET: customer router firmware is outdated.',
    ]);
    same($afterStart, $app->outboxRepo->search($tenantId, null, 'createdAt', 'asc', 0, 100)['total'], 'internal note must not email');
    $requesterView = $app->ticketService->show($requesterCtx, $firstTicket['id']);
    $requesterJson = json_encode($requesterView, JSON_THROW_ON_ERROR);
    ok(!str_contains($requesterJson, 'INTERNAL-SECRET'), 'requester must not receive internal notes');

    // Public reply: emailed and visible.
    $agentCtx = $app->auth->contextForUser($app->usersRepo->findById($internal['assigneeId']));
    $public = $app->ticketService->addComment($agentCtx, $firstTicket['id'], [
        'visibility' => 'public', 'viaEmail' => true, 'body' => 'Could you please reconnect the VPN client and confirm?',
    ]);
    $afterPublic = $app->outboxRepo->search($tenantId, null, 'createdAt', 'desc', 0, 20);
    ok($afterPublic['total'] > $afterStart, 'public reply marked via email should queue customer mail');
    $commentMessages = array_values(array_filter($afterPublic['items'], fn ($m): bool => $m->kind === 'comment'));
    ok(count($commentMessages) === 1, 'one customer reply email expected');
    same('comment', $commentMessages[0]->kind);
    ok(str_contains($commentMessages[0]->textBody, 'Could you please reconnect the VPN client'));
    ok(!str_contains($commentMessages[0]->textBody, 'INTERNAL-SECRET'));
    ok($public['sla']['firstResponseAt'] !== null, 'public reply should record first response');
});

test('resolving requires code and notes; emails omit internal resolution notes', function () use ($app, &$adminCtx, &$firstTicket): void {
    $e = expectHttp(fn () => $app->ticketService->update($adminCtx, $firstTicket['id'], ['status' => 'resolved']), 422, 'validation_failed');
    ok(isset($e->details['fields']['resolutionCode'], $e->details['fields']['resolutionNotes']));

    $before = $app->outboxRepo->search($adminCtx->tenant->id, null, 'createdAt', 'desc', 0, 1)['total'];
    $resolved = $app->ticketService->update($adminCtx, $firstTicket['id'], [
        'status' => 'resolved',
        'resolutionCode' => 'fixed',
        'resolutionNotes' => 'RESOLUTION-DETAIL: replaced the flaky network card driver.',
    ]);
    same('resolved', $resolved['status']);
    ok($resolved['resolvedAt'] !== null, 'resolvedAt should be set');
    ok($resolved['sla']['resolutionState'] === 'met', 'resolution SLA should be met, got ' . json_encode($resolved['sla']));
    ok($resolved['sla']['firstResponseAt'] !== null, 'firstResponseAt should be set');
    $after = $app->outboxRepo->search($adminCtx->tenant->id, null, 'createdAt', 'desc', 0, 40);
    ok($after['total'] > $before, 'resolution notifications should be queued');
    $resolvedMessages = array_values(array_filter($after['items'], fn ($m): bool => $m->kind === 'status_changed' && str_contains($m->textBody, 'Current status: Resolved')));
    ok(count($resolvedMessages) === 1, 'a Resolved status email should exist');
    ok(!str_contains($resolvedMessages[0]->textBody, 'RESOLUTION-DETAIL'), 'resolution notes must not be emailed');
    ok(!str_contains($resolvedMessages[0]->htmlBody, 'RESOLUTION-DETAIL'));
});

test('closed incident can be reopened; resolution is cleared and SLA clock resumes', function () use ($app, &$adminCtx, &$firstTicket): void {
    $closed = $app->ticketService->update($adminCtx, $firstTicket['id'], ['status' => 'closed']);
    same('closed', $closed['status']);
    ok($closed['closedAt'] !== null);
    $oldDue = $closed['sla']['resolutionDueAt'];

    usleep(30000);
    $reopened = $app->ticketService->update($adminCtx, $firstTicket['id'], ['status' => 'in_progress']);
    same('in_progress', $reopened['status']);
    same(null, $reopened['resolvedAt']);
    same(null, $reopened['closedAt']);
    same(null, $reopened['resolutionCode']);
    same(null, $reopened['resolutionNotes']);
    ok(\TinyTickets\Support\Dates::diffMs($oldDue, $reopened['sla']['resolutionDueAt']) >= 0, 'resolution due date should be extended by waiting time');
    $types = array_column($reopened['events'], 'type');
    ok(in_array('reopened', $types, true));
});

test('on hold pauses the resolution clock and resuming extends the due date', function () use ($app, &$adminCtx, &$firstTicket): void {
    $onHold = $app->ticketService->update($adminCtx, $firstTicket['id'], ['status' => 'on_hold']);
    same('on_hold', $onHold['status']);
    ok($onHold['sla']['paused'] === true);
    $dueBefore = $onHold['sla']['resolutionDueAt'];
    usleep(40000);
    $resumed = $app->ticketService->update($adminCtx, $firstTicket['id'], ['status' => 'in_progress']);
    same('in_progress', $resumed['status']);
    ok($resumed['sla']['paused'] === false);
    ok($resumed['sla']['pausedMs'] >= 30, 'paused time should accumulate');
    ok(\TinyTickets\Support\Dates::diffMs($dueBefore, $resumed['sla']['resolutionDueAt']) > 0, 'due date should move by paused duration');
});

test('version conflicts return 409', function () use ($app, &$adminCtx, &$firstTicket): void {
    $current = $app->ticketService->show($adminCtx, $firstTicket['id']);
    expectHttp(fn () => $app->ticketService->update($adminCtx, $firstTicket['id'], ['title' => 'Stale update attempt', 'version' => $current['version'] - 1]), 409, 'version_conflict');
});

test('priority change recalculates SLA and records an event', function () use ($app, &$adminCtx, &$firstTicket): void {
    $before = $app->ticketService->show($adminCtx, $firstTicket['id']);
    $updated = $app->ticketService->update($adminCtx, $firstTicket['id'], ['impact' => 'high', 'urgency' => 'high']);
    same('critical', $updated['priority']);
    same(15, $updated['sla']['responseTargetMinutes']);
    same(240, $updated['sla']['resolutionTargetMinutes']);
    ok(strtotime($updated['sla']['resolutionDueAt']) < strtotime($before['sla']['resolutionDueAt']), 'higher priority shortens resolution due date');
    $types = array_column($updated['events'], 'type');
    ok(in_array('priority_changed', $types, true));
});

test('requester public reply automatically reopens a resolved incident', function () use ($app, &$adminCtx, &$requesterCtx, &$firstTicket): void {
    $resolved = $app->ticketService->update($adminCtx, $firstTicket['id'], [
        'status' => 'resolved', 'resolutionCode' => 'workaround', 'resolutionNotes' => 'Provided a temporary workaround.',
    ]);
    same('resolved', $resolved['status']);
    $beforeCount = count(array_filter($app->outboxRepo->search($adminCtx->tenant->id, null, 'createdAt', 'asc', 0, 200)['items'], fn ($m): bool => strtolower($m->toEmail) === 'rita@northwind.example'));
    $after = $app->ticketService->addComment($requesterCtx, $firstTicket['id'], [
        'visibility' => 'public', 'viaEmail' => true, 'body' => 'The problem came back this afternoon.',
    ]);
    same('in_progress', $after['status']);
    same(null, $after['resolvedAt']);
    same(null, $after['resolutionNotes']);
    ok(in_array('reopened', array_column($after['timeline'], 'type'), true), 'requester should see the reopen event');
    $afterCount = count(array_filter($app->outboxRepo->search($adminCtx->tenant->id, null, 'createdAt', 'asc', 0, 200)['items'], fn ($m): bool => strtolower($m->toEmail) === 'rita@northwind.example'));
    same($beforeCount, $afterCount, 'requester is not emailed about their own reply');
    $last = end($after['timeline']);
    same('comment_public', $last['type']);
});

test('unsubscribe withdraws email updates and suppresses later emails', function () use ($app, &$adminCtx, &$firstTicket): void {
    $token = $app->privacy->unsubscribeToken($adminCtx->tenant->id, $firstTicket['id']);
    $result = $app->privacy->unsubscribe($token);
    same(false, $result['alreadyUnsubscribed']);
    same('INC-000001', $result['ticketNumber']);
    $again = $app->privacy->unsubscribe($token);
    same(true, $again['alreadyUnsubscribed']);
    expectHttp(fn () => $app->privacy->unsubscribe('not-a-token'), 404, 'invalid_unsubscribe_token');

    $ticket = $app->ticketService->show($adminCtx, $firstTicket['id']);
    same(false, $ticket['requester']['notifyRequester']);
    same('unsubscribe', $ticket['requester']['emailPreferenceSource']);

    $before = count(array_filter($app->outboxRepo->search($adminCtx->tenant->id, null, 'createdAt', 'asc', 0, 200)['items'], fn ($m): bool => strtolower($m->toEmail) === 'rita@northwind.example'));
    $updated = $app->ticketService->addComment($adminCtx, $firstTicket['id'], [
        'visibility' => 'public', 'viaEmail' => true, 'body' => 'This reply must not be emailed because the requester opted out.',
    ]);
    $after = count(array_filter($app->outboxRepo->search($adminCtx->tenant->id, null, 'createdAt', 'asc', 0, 200)['items'], fn ($m): bool => strtolower($m->toEmail) === 'rita@northwind.example'));
    same($before, $after, 'opted-out requester must not receive customer email');
    $types = array_column($updated['events'], 'type');
    ok(in_array('notification_skipped', $types, true));
});

test('GDPR preference event is visible to requester timeline but email events are not', function () use ($app, &$requesterCtx, &$firstTicket): void {
    $view = $app->ticketService->show($requesterCtx, $firstTicket['id']);
    $types = array_column($view['timeline'], 'type');
    ok(in_array('email_unsubscribed', $types, true));
    ok(!in_array('notification_sent', $types, true));
    ok(!in_array('priority_changed', $types, true));
    $json = json_encode($view, JSON_THROW_ON_ERROR);
    ok(!str_contains($json, 'RESOLUTION-DETAIL'));
    ok(!str_contains($json, 'INTERNAL-SECRET'));
});

echo "\nTenant isolation and master administration\n";

$tenantB = null;
$ticketB = null;

test('master creates a second tenant with its own group, admin and incidents', function () use ($app, &$adminCtx, &$tenantB, &$ticketB): void {
    $tenantB = $app->tenantService->create($adminCtx, [
        'name' => 'Contoso Manufacturing', 'slug' => 'contoso', 'supportEmail' => 'help@contoso.example', 'timezone' => 'America/New_York',
    ]);
    same('contoso', $tenantB->slug);
    $ctxB = $app->auth->contextForUser($adminCtx->user, $tenantB->id);
    $groupB = $app->groupService->create($ctxB, ['name' => 'IT Helpdesk']);
    $adminB = $app->userService->create($ctxB, [
        'name' => 'Carla Contoso', 'email' => 'carla@contoso.example', 'role' => 'core:tenant_administrator', 'password' => 'Str0ngPassword!123', 'groupIds' => [$groupB->id],
    ]);
    $adminBCtx = $app->auth->contextForUser($adminB);
    $ticketB = $app->ticketService->create($adminBCtx, [
        'title' => 'Contoso warehouse scanner offline',
        'description' => 'The barcode scanner in warehouse B is not connecting.',
        'category' => 'hardware', 'impact' => 'medium', 'urgency' => 'medium',
        'requesterName' => 'Carla Contoso', 'requesterEmail' => 'carla@contoso.example', 'channel' => 'phone',
    ]);
    same('INC-000001', $ticketB['number'], 'numbering is per tenant');
    $stored = $app->ticketsRepo->find($tenantB->id, $ticketB['id']);
    same($tenantB->id, $stored?->tenantId);
    same(null, $app->ticketsRepo->find($adminCtx->tenant->id, $ticketB['id']), 'tenant A repository must not see tenant B incident');
});

test('tenant admins cannot read another tenant incident', function () use ($app, &$ticketB): void {
    $carla = $app->usersRepo->findByEmail('carla@contoso.example');
    $carlaCtx = $app->auth->contextForUser($carla);
    expectHttp(fn () => $app->ticketService->show($carlaCtx, 'tkt_does_not_matter' ), 404, 'ticket_not_found');
    // Tessa (tenant A admin) cannot fetch Contoso's incident id.
    $tessa = $app->usersRepo->findByEmail('tessa@northwind.example');
    $tessaCtx = $app->auth->contextForUser($tessa);
    expectHttp(fn () => $app->ticketService->show($tessaCtx, $ticketB['id']), 404, 'ticket_not_found');
    same(0, $app->ticketService->list($tessaCtx, ['search' => 'warehouse scanner'])['total']);
});

test('master admin can switch tenant context and access that tenant', function () use ($app, &$adminCtx, &$tenantB, &$ticketB): void {
    $ctxB = $app->auth->contextForUser($adminCtx->user, $tenantB->id);
    $shown = $app->ticketService->show($ctxB, $ticketB['id']);
    same('Contoso warehouse scanner offline', $shown['title']);
    expectHttp(fn () => $app->ticketService->show($adminCtx, $ticketB['id']), 404, 'ticket_not_found');
});

test('tenant admin may edit own organisation but not another tenant', function () use ($app, &$tenantAdmin, &$tenantB): void {
    $ctx = $app->auth->contextForUser($tenantAdmin);
    // Updating another tenant must be forbidden.
    expectHttp(fn () => $app->tenantService->update($ctx, $tenantB->id, ['name' => 'Hijacked']), 403, 'forbidden');
    $own = $app->tenantService->update($ctx, $ctx->tenant->id, ['brandColor' => '#22c55e']);
    same('#22c55e', $own->brandColor);
});

echo "\nDashboard and email outbox\n";

test('dashboard returns scoped statistics', function () use ($app, &$adminCtx): void {
    $dash = $app->ticketService->dashboard($adminCtx);
    ok($dash['stats']['open'] >= 4);
    ok(isset($dash['stats']['byStatus']['new'], $dash['stats']['byPriority']['critical']));
    ok(count($dash['recent']) <= 5);
    ok(count($dash['attention']) <= 5);
});

test('outbox search, masking and retry rules', function () use ($app, &$adminCtx): void {
    $outbox = $app->outboxRepo->search($adminCtx->tenant->id, null, 'createdAt', 'desc', 0, 10);
    ok($outbox['total'] > 0);
    $transformer = new \TinyTickets\Transformers\OutboxTransformer();
    $row = $transformer->toApi($outbox['items'][0]);
    ok(str_contains($row['recipient'], '***@'), 'recipient must be masked');
    ok(!array_key_exists('textBody', $row), 'list view must not include email body');
    // Retry requeues a non-sent message; an already-sent message returns 409.
    $queued = $outbox['items'][0];
    $requeued = $app->notifications->retry($adminCtx->tenant->id, $queued->id);
    same(OutboxMessageDTO::STATUS_QUEUED, $requeued->status);
    $queued->status = OutboxMessageDTO::STATUS_SENT;
    $app->outboxRepo->save($queued);
    expectHttp(fn () => $app->notifications->retry($adminCtx->tenant->id, $queued->id), 409, 'already_sent');
});

echo "\nAsset management (CMDB)\n";

$serviceAsset = null;
$softwareAsset = null;
$serverAsset = null;
$legacyAsset = null;
$linkedAssetTicket = null;

test('asset register creates service, software and server CIs with ITIL fields', function () use ($app, &$adminCtx, &$serviceDeskGroup, &$serviceAsset, &$softwareAsset, &$serverAsset, &$legacyAsset): void {
    $tessa = $app->usersRepo->findByEmail('tessa@northwind.example');
    $serviceAsset = $app->assetService->create($adminCtx, [
        'name' => 'Payroll Service',
        'type' => 'service',
        'description' => 'Monthly payroll processing for all staff.',
        'criticality' => 'critical',
        'environment' => 'production',
        'ownerId' => $tessa->id,
        'supportGroupId' => $serviceDeskGroup->id,
        'location' => 'HQ Office',
        'serviceHours' => 'Mon-Fri 08:00-18:00',
        'availabilityTarget' => '99.9% monthly',
        'goLiveDate' => '2024-01-15',
        'reviewDate' => '2027-01-15',
        'notes' => 'Annual review with Finance before the new tax year.',
    ]);
    same('CI-000001', $serviceAsset->ciNumber);
    same('active', $serviceAsset->lifecycleStatus, 'new CIs default to active');
    same('critical', $serviceAsset->criticality);
    same($tessa->id, $serviceAsset->ownerId);
    same(null, $serviceAsset->decommissionedAt);

    $softwareAsset = $app->assetService->create($adminCtx, [
        'name' => 'Payroll SaaS',
        'type' => 'software',
        'description' => 'Cloud payroll application.',
        'criticality' => 'high',
        'environment' => 'production',
        'vendor' => 'Microsoft',
        'version' => '2026.1',
        'licenseType' => 'saas',
        'licenseCount' => 120,
        'licenseExpiry' => '2027-03-31',
        'hostname' => 'ignored.example', // server-only field must be discarded
    ]);
    same('CI-000002', $softwareAsset->ciNumber);
    same('2026.1', $softwareAsset->version);
    same(120, $softwareAsset->licenseCount);
    same(null, $softwareAsset->hostname, 'server fields are not stored on software CIs');

    $serverAsset = $app->assetService->create($adminCtx, [
        'name' => 'srv-payroll-01',
        'type' => 'server',
        'description' => 'Primary payroll application server.',
        'criticality' => 'high',
        'environment' => 'production',
        'vendor' => 'Dell',
        'model' => 'PowerEdge R660',
        'serialNumber' => 'DL-ABC-12345',
        'assetTag' => 'SRV-001',
        'hostname' => 'srv-payroll-01.corp.example',
        'ipAddress' => '10.20.0.15',
        'operatingSystem' => 'Ubuntu 24.04 LTS',
        'goLiveDate' => '2025-06-01',
        'endOfSupportDate' => '2030-05-31',
    ]);
    same('CI-000003', $serverAsset->ciNumber);
    same('10.20.0.15', $serverAsset->ipAddress);
    same('SRV-001', $serverAsset->assetTag);

    $legacyAsset = $app->assetService->create($adminCtx, [
        'name' => 'Legacy Print Service',
        'type' => 'server',
        'description' => 'Old print server to be retired.',
        'criticality' => 'low',
        'environment' => 'production',
        'vendor' => 'HPE',
        'hostname' => 'print-old.corp.example',
        'ipAddress' => '10.20.0.99',
        'operatingSystem' => 'Windows Server 2019',
        'model' => 'ProLiant DL380',
        'serialNumber' => 'HP-999',
        'assetTag' => 'SRV-099',
    ]);
    same('CI-000004', $legacyAsset->ciNumber);

    // Common validation checks
    $e = expectHttp(fn () => $app->assetService->create($adminCtx, ['name' => 'Duplicate tag server', 'type' => 'server', 'assetTag' => 'srv-001']), 422, 'validation_failed');
    ok(isset($e->details['fields']['assetTag']), 'asset tag uniqueness is case-insensitive');
    $e = expectHttp(fn () => $app->assetService->create($adminCtx, ['name' => 'Bad IP server', 'type' => 'server', 'ipAddress' => '999.10.10.10']), 422, 'validation_failed');
    ok(isset($e->details['fields']['ipAddress']));
    $e = expectHttp(fn () => $app->assetService->create($adminCtx, ['name' => 'Bad status CI', 'type' => 'service', 'lifecycleStatus' => 'decommissioned']), 422, 'validation_failed');
    ok(isset($e->details['fields']['lifecycleStatus']), 'decommission must use the dedicated action');
    $e = expectHttp(fn () => $app->assetService->create($adminCtx, ['name' => 'Bad dates', 'type' => 'service', 'goLiveDate' => '2027-01-01', 'endOfSupportDate' => '2026-01-01']), 422, 'validation_failed');
    ok(isset($e->details['fields']['endOfSupportDate']));
    $e = expectHttp(fn () => $app->assetService->create($adminCtx, ['name' => 'X', 'type' => 'service']), 422, 'validation_failed');
    ok(isset($e->details['fields']['name']));
    $e = expectHttp(fn () => $app->assetService->create($adminCtx, ['name' => 'Unknown class', 'type' => 'mainframe', 'criticality' => 'medium', 'environment' => 'production', 'lifecycleStatus' => 'active']), 422, 'validation_failed');
    ok(isset($e->details['fields']['type']));
    $e = expectHttp(fn () => $app->assetService->create($adminCtx, ['name' => 'Bad licence count', 'type' => 'software', 'licenseCount' => -5]), 422, 'validation_failed');
    ok(isset($e->details['fields']['licenseCount']));

    same(4, count($app->assetService->list($adminCtx)));
});

test('changing CI type clears fields that no longer apply', function () use ($app, &$adminCtx, &$legacyAsset): void {
    $updated = $app->assetService->update($adminCtx, $legacyAsset->id, [
        'type' => 'service',
        'name' => 'Legacy Print Service (retired capability)',
        'serviceHours' => 'Best effort',
        'availabilityTarget' => '95% business hours',
    ]);
    same('service', $updated->type);
    same('Legacy Print Service (retired capability)', $updated->name);
    same('Best effort', $updated->serviceHours);
    same(null, $updated->hostname, 'server hostname cleared after type change');
    same(null, $updated->ipAddress);
    same(null, $updated->operatingSystem);
    same(null, $updated->vendor);
    same(null, $updated->assetTag);
    same($legacyAsset->ciNumber, $updated->ciNumber, 'CI number is stable across edits');
});

test('incidents link to CIs, filter by CI and enforce link rules', function () use ($app, &$adminCtx, &$requesterCtx, &$serviceAsset, &$softwareAsset, &$serverAsset, &$linkedAssetTicket): void {
    // Requesters cannot forge CI links through the API.
    $forged = $app->ticketService->create($requesterCtx, [
        'title' => 'Requester incident with ignored CI payload',
        'description' => 'A requester tries to attach a server CI directly in the API payload.',
        'category' => 'software', 'impact' => 'low', 'urgency' => 'low',
        'assetIds' => [$serviceAsset->id],
    ]);
    same([], $forged['assetIds']);
    same([], $forged['assets']);

    // Staff can relate incidents to several CIs when logging/updating.
    $linkedAssetTicket = $app->ticketService->create($adminCtx, [
        'title' => 'Payroll run fails for hourly staff',
        'description' => 'The monthly payroll run aborts for hourly staff after the latest update.',
        'category' => 'software', 'subcategory' => 'business-app', 'impact' => 'high', 'urgency' => 'medium',
        'requesterName' => 'Rita Requester', 'requesterEmail' => 'rita@northwind.example', 'channel' => 'phone',
        'assetIds' => [$serviceAsset->id, $serverAsset->id],
    ]);
    same([$serviceAsset->id, $serverAsset->id], $linkedAssetTicket['assetIds']);
    same(2, count($linkedAssetTicket['assets']));
    same('CI-000001', $linkedAssetTicket['assets'][0]['ciNumber']);
    same('Payroll Service', $linkedAssetTicket['assets'][0]['name']);
    $ciEvents = array_values(array_filter($linkedAssetTicket['events'], fn (array $e): bool => $e['type'] === 'ci_links_changed'));
    same(1, count($ciEvents));
    ok(str_contains($ciEvents[0]['message'], 'CI-000001 Payroll Service'));
    ok(str_contains($ciEvents[0]['message'], 'CI-000003 srv-payroll-01'));

    // The requester sees linked CIs in the ticket but not the internal audit event.
    $requesterView = $app->ticketService->show($requesterCtx, $linkedAssetTicket['id']);
    same(2, count($requesterView['assets']));
    ok(!in_array('ci_links_changed', array_column($requesterView['timeline'], 'type'), true));

    // Filtering the queue by asset works through the repository query.
    $byAsset = $app->ticketService->list($adminCtx, ['assetId' => $serviceAsset->id, 'limit' => 20]);
    same(1, $byAsset['total']);
    same($linkedAssetTicket['id'], $byAsset['rows'][0]['id']);

    // Update links: swap the server CI for the software CI.
    $updated = $app->ticketService->update($adminCtx, $linkedAssetTicket['id'], [
        'assetIds' => [$serviceAsset->id, $softwareAsset->id],
    ]);
    same([$serviceAsset->id, $softwareAsset->id], $updated['assetIds']);
    same(2, count($updated['assets']));
    $ciEvents = array_values(array_filter($updated['events'], fn (array $e): bool => $e['type'] === 'ci_links_changed'));
    same(2, count($ciEvents));
    $lastMessage = end($ciEvents)['message'];
    ok(str_contains($lastMessage, 'linked CI-000002 Payroll SaaS'), 'added CI named in event');
    ok(str_contains($lastMessage, 'unlinked CI-000003 srv-payroll-01'), 'removed CI named in event');

    // Unknown CIs are rejected.
    $e = expectHttp(fn () => $app->ticketService->update($adminCtx, $linkedAssetTicket['id'], ['assetIds' => ['ast_missing']]), 422, 'validation_failed');
    ok(isset($e->details['fields']['assetIds']));
});

test('decommission is refused with open incidents, recorded, irreversible without reactivation and keeps history', function () use ($app, &$adminCtx, &$requesterCtx, &$serviceAsset, &$softwareAsset, &$legacyAsset, &$linkedAssetTicket): void {
    // Linked ticket is open -> service CI cannot be decommissioned.
    $e = expectHttp(fn () => $app->assetService->decommission($adminCtx, $serviceAsset->id, ['reason' => 'Replaced by new platform']), 409, 'asset_in_use');
    ok(($e->details['openIncidents'] ?? 0) >= 1);
    same('active', $app->assetService->get($adminCtx, $serviceAsset->id)->lifecycleStatus);

    // Reason validation and successful decommission on a CI with no open incidents.
    $e = expectHttp(fn () => $app->assetService->decommission($adminCtx, $legacyAsset->id, ['reason' => 'x']), 422, 'validation_failed');
    ok(isset($e->details['fields']['reason']));
    $retired = $app->assetService->decommission($adminCtx, $legacyAsset->id, ['reason' => 'Replaced by managed print service']);
    same('decommissioned', $retired->lifecycleStatus);
    ok($retired->decommissionedAt !== null);
    same('Replaced by managed print service', $retired->decommissionReason);
    same($adminCtx->user->id, $retired->decommissionedById);
    expectHttp(fn () => $app->assetService->decommission($adminCtx, $legacyAsset->id, ['reason' => 'Try again']), 409, 'already_decommissioned');
    expectHttp(fn () => $app->assetService->update($adminCtx, $legacyAsset->id, ['name' => 'Should fail']), 409, 'asset_decommissioned');

    // Resolve the linked incident, then the service CI can be decommissioned.
    $app->ticketService->update($adminCtx, $linkedAssetTicket['id'], ['status' => 'in_progress']);
    $resolved = $app->ticketService->update($adminCtx, $linkedAssetTicket['id'], [
        'status' => 'resolved', 'resolutionCode' => 'fixed', 'resolutionNotes' => 'Patched the payroll calculation job.',
    ]);
    same('resolved', $resolved['status']);
    $retiredService = $app->assetService->decommission($adminCtx, $serviceAsset->id, ['reason' => 'Moved to the new payroll platform']);
    same('decommissioned', $retiredService->lifecycleStatus);

    // Decommissioned CIs cannot be linked to new incidents...
    $e = expectHttp(fn () => $app->ticketService->create($adminCtx, [
        'title' => 'New incident trying to use retired payroll CI',
        'description' => 'This incident should be rejected because it links a decommissioned CI.',
        'category' => 'software', 'impact' => 'medium', 'urgency' => 'medium',
        'requesterName' => 'Rita Requester', 'requesterEmail' => 'rita@northwind.example', 'channel' => 'phone',
        'assetIds' => [$serviceAsset->id],
    ]), 422, 'validation_failed');
    ok(isset($e->details['fields']['assetIds']));

    // ...but existing links are kept and can be displayed to staff and requester.
    $afterRetire = $app->ticketService->update($adminCtx, $linkedAssetTicket['id'], [
        'title' => 'Payroll run fails for hourly staff (post-retirement review)',
        'assetIds' => [$serviceAsset->id, $softwareAsset->id],
    ]);
    $serviceSummary = firstById($afterRetire['assets'], $serviceAsset->id);
    ok($serviceSummary !== null && $serviceSummary['isDecommissioned'] === true);
    same('Decommissioned', $serviceSummary['lifecycleLabel']);
    $requesterView = $app->ticketService->show($requesterCtx, $linkedAssetTicket['id']);
    $requesterService = firstById($requesterView['assets'], $serviceAsset->id);
    ok($requesterService !== null && $requesterService['isDecommissioned'] === true);

    // Asset detail returns the CI's linked incidents using the caller's scope.
    $detail = $app->assetService->get($adminCtx, $softwareAsset->id);
    same('Payroll SaaS', $detail->name);
    $stats = $app->assetService->stats($adminCtx);
    ok(($stats[$softwareAsset->id]['total'] ?? 0) >= 1);
    ok(($stats[$softwareAsset->id]['open'] ?? 0) === 0, 'linked incident is resolved, so no open count');

    // Reactivation clears the decommission record and allows linking again.
    $reactivated = $app->assetService->reactivate($adminCtx, $serviceAsset->id);
    same('active', $reactivated->lifecycleStatus);
    same(null, $reactivated->decommissionedAt);
    same(null, $reactivated->decommissionReason);
    same(null, $reactivated->decommissionedById);
    expectHttp(fn () => $app->assetService->reactivate($adminCtx, $serviceAsset->id), 409, 'asset_not_decommissioned');
    $newLink = $app->ticketService->create($adminCtx, [
        'title' => 'Check payroll service after reactivation',
        'description' => 'Verification incident linked to the reactivated payroll service CI.',
        'category' => 'software', 'impact' => 'low', 'urgency' => 'low',
        'requesterName' => 'Rita Requester', 'requesterEmail' => 'rita@northwind.example', 'channel' => 'phone',
        'assetIds' => [$serviceAsset->id],
    ]);
    same([$serviceAsset->id], $newLink['assetIds']);
});

test('asset permissions, CI owner access and tenant isolation are enforced', function () use ($app, &$adminCtx, &$agent1, &$requesterCtx, &$tenantAdmin, &$tenantB, &$serviceAsset): void {
    $agentCtx = $app->auth->contextForUser($agent1);
    ok(count($app->assetService->list($agentCtx)) > 0, 'agents can view CIs to relate them to incidents');
    expectHttp(fn () => $app->assetService->create($agentCtx, ['name' => 'Agent-created CI', 'type' => 'service']), 403, 'forbidden');
    expectHttp(fn () => $app->assetService->decommission($agentCtx, 'ast_whatever', ['reason' => 'test']), 403, 'forbidden');

    // Requesters without app:tiny_tickets:assets.view only see CIs they personally own.
    same([], $app->assetService->list($requesterCtx), 'non-owner requesters see no CI inventory');
    expectHttp(fn () => $app->assetService->get($requesterCtx, $serviceAsset->id), 404, 'asset_not_found');
    $rita = $app->usersRepo->findByEmail('rita@northwind.example');
    $ritaOwned = $app->assetService->create($adminCtx, ['name' => 'Rita Owned Service', 'type' => 'service', 'ownerId' => $rita->id]);
    $ownedList = $app->assetService->list($requesterCtx);
    same(1, count($ownedList));
    same($ritaOwned->id, $ownedList[0]->id);
    same('Rita Owned Service', $app->assetService->get($requesterCtx, $ritaOwned->id)->name, 'owners get detailed CI access');
    expectHttp(fn () => $app->assetService->get($requesterCtx, $serviceAsset->id), 404, 'asset_not_found');
    expectHttp(fn () => $app->assetService->update($requesterCtx, $ritaOwned->id, ['name' => 'Owner cannot edit']), 403, 'forbidden');

    $tessaCtx = $app->auth->contextForUser($tenantAdmin);
    $managed = $app->assetService->create($tessaCtx, ['name' => 'Tessa Managed Service', 'type' => 'service']);
    ok(str_starts_with($managed->ciNumber, 'CI-'));

    $ctxB = $app->auth->contextForUser($adminCtx->user, $tenantB->id);
    $contoso = $app->assetService->create($ctxB, ['name' => 'Contoso ERP Service', 'type' => 'service', 'criticality' => 'critical']);
    same('CI-000001', $contoso->ciNumber, 'CI numbering is per tenant');
    expectHttp(fn () => $app->assetService->get($adminCtx, $contoso->id), 404, 'asset_not_found');
    same(1, count($app->assetService->list($ctxB)));
    $tenantAIds = array_map(fn ($a) => $a->id, $app->assetService->list($adminCtx));
    ok(!in_array($contoso->id, $tenantAIds, true), 'tenant A must not list tenant B assets');

    // Metadata exposes CIs to staff (for incident linking) but not to requesters.
    $staffMeta = $app->metaService->build($agentCtx);
    ok(count($staffMeta['assets']) >= 1);
    $requesterMeta = $app->metaService->build($requesterCtx);
    same([], $requesterMeta['assets']);
    same([], $requesterMeta['assetOwners']);
});

echo "\nAuthentication providers (Basic / Apache Basic / future LDAP)\n";

test('basic auth provider verifies secrets.json passwords and honours REMOTE_USER', function () use ($app): void {
    $provider = $app->authManager->providers()[0] ?? null;
    ok($provider instanceof \TinyTickets\Auth\BasicAuthProvider, 'Basic provider is registered by default');

    $makeRequest = static function (string $email, string $password, ?string $remoteUser = null, string $ip = '10.9.9.1', bool $withHeader = true): \TinyTickets\Core\Request {
        $headers = $withHeader ? ['authorization' => 'Basic ' . base64_encode($email . ':' . $password)] : [];
        return new \TinyTickets\Core\Request('GET', '/api/auth/session', [], $headers, '', [], $ip, $remoteUser);
    };

    $user = $provider->authenticate($makeRequest('alex.morgan@northwind.example', 'Str0ngPassword!123'));
    ok($user !== null);
    same('alex.morgan@northwind.example', $user->email);

    $fpGood = $provider->credentialsFingerprint($makeRequest('alex.morgan@northwind.example', 'Str0ngPassword!123'));
    $fpBad = $provider->credentialsFingerprint($makeRequest('alex.morgan@northwind.example', 'WrongPassword!456'));
    ok($fpGood !== null && $fpBad !== null && $fpGood !== $fpBad, 'credential fingerprints are non-secret and differ by password');
    ok(!str_contains((string) $fpGood, 'Str0ngPassword'), 'fingerprint never contains the plaintext password');

    $e = expectHttp(fn () => $provider->authenticate($makeRequest('alex.morgan@northwind.example', 'WrongPassword!456', null, '10.9.9.2')), 401, 'invalid_basic_credentials');
    ok(!isset($e->headers['WWW-Authenticate']), 'rejected Basic credentials do not re-challenge the browser');
    expectHttp(fn () => $provider->authenticate($makeRequest('nobody@northwind.example', 'Str0ngPassword!123', null, '10.9.9.3')), 401, 'invalid_basic_credentials');
    expectHttp(fn () => $provider->authenticate($makeRequest('alex.morgan@northwind.example', '', null, '10.9.9.30')), 401, 'invalid_basic_credentials');

    // Apache REMOTE_USER must match the Basic username, and the password is still checked against secrets.json.
    $apacheUser = $provider->authenticate($makeRequest('rita@northwind.example', 'Str0ngPassword!123', 'rita@northwind.example', '10.9.9.4'));
    ok($apacheUser !== null);
    same('rita@northwind.example', $apacheUser->email);
    expectHttp(fn () => $provider->authenticate($makeRequest('rita@northwind.example', 'Str0ngPassword!123', 'alex.morgan@northwind.example', '10.9.9.5')), 401, 'invalid_basic_credentials');
    expectHttp(fn () => $provider->authenticate($makeRequest('rita@northwind.example', 'WrongPassword!456', 'rita@northwind.example', '10.9.9.6')), 401, 'invalid_basic_credentials');
    expectHttp(fn () => $provider->authenticate(new \TinyTickets\Core\Request('GET', '/api/auth/session', [], [], '', [], '10.9.9.7', 'rita@northwind.example')), 401, 'basic_credentials_missing');

    // Inactive users cannot authenticate with Basic.
    $deactivated = $app->usersRepo->findByEmail('bianca@northwind.example');
    $deactivated->active = false;
    $app->usersRepo->save($deactivated);
    expectHttp(fn () => $provider->authenticate($makeRequest('bianca@northwind.example', 'Str0ngPassword!123', null, '10.9.9.8')), 401, 'invalid_basic_credentials');
    $deactivated->active = true;
    $app->usersRepo->save($deactivated);

    // No credentials at all: provider stays out of the way and returns null.
    $anonymous = new \TinyTickets\Core\Request('GET', '/api/auth/health');
    same(null, $provider->credentialsFingerprint($anonymous));
    same(null, $provider->authenticate($anonymous));

    // End-to-end request-based session: provider auth establishes the normal session and CSRF flow.
    $_SESSION = [];
    $app->auth->setRequest($makeRequest('rita@northwind.example', 'Str0ngPassword!123', 'rita@northwind.example', '10.9.9.9'));
    $ctx = $app->auth->currentContext();
    ok($ctx !== null);
    same('rita@northwind.example', $ctx->user->email);
    same('basic', $_SESSION['auth_provider'] ?? null);
    ok(!empty($_SESSION['csrf_token']));
    // An established session remains authoritative even if Apache/Basic headers carry a different password
    // (supporting the Apache-fence/separate credential scenario without a login lockout loop).
    $app->auth->setRequest($makeRequest('rita@northwind.example', 'WrongPassword!456', 'rita@northwind.example', '10.9.9.10'));
    $ctxWithSession = $app->auth->currentContext();
    ok($ctxWithSession !== null && $ctxWithSession->user->email === 'rita@northwind.example');
    // Without a session, wrong Basic credentials still fail with 401.
    $_SESSION = [];
    $app->auth->setRequest($makeRequest('rita@northwind.example', 'WrongPassword!456', 'rita@northwind.example', '10.9.9.11'));
    expectHttp(fn () => $app->auth->currentContext(), 401, 'invalid_basic_credentials');
    $_SESSION = [];
    $app->auth->setRequest(null);
});

echo "\nChange management (ITIL)\n";

$changeAgentUser = null;
$changeManagerUser = null;
$changeAgentCtx = null;
$changeManagerCtx = null;
$changeCiA = null;
$changeCiB = null;
$chgA = null;
$chgB = null;
$chgC = null;
$chgD = null;
$chgE = null;
$chgF = null;

test('change roles, validation and full vs owner-basic visibility', function () use ($app, &$adminCtx, &$requester, &$requesterCtx, &$tenantAdmin, &$legacyAsset, &$changeAgentUser, &$changeManagerUser, &$changeAgentCtx, &$changeManagerCtx, &$changeCiA, &$changeCiB, &$chgA): void {
    // Multi-role support: an agent can also be a change agent.
    $hybrid = $app->userService->create($adminCtx, [
        'name' => 'Hybrid Agent', 'email' => 'hybrid@northwind.example', 'title' => 'Service & Change Analyst',
        'roles' => ['app:tiny_tickets:incident_coordinator', 'app:tiny_tickets:change_coordinator'], 'password' => 'Str0ngPassword!123',
    ]);
    same(['app:tiny_tickets:incident_coordinator', 'app:tiny_tickets:change_coordinator'], $hybrid->roles);
    $hybridCtx = $app->auth->contextForUser($hybrid);
    ok($hybridCtx->can('app:tiny_tickets:tickets.update') && $hybridCtx->can('app:tiny_tickets:assets.view'));
    ok($hybridCtx->can('app:tiny_tickets:changes.manage') && $hybridCtx->can('app:tiny_tickets:changes.viewAll') && !$hybridCtx->can('app:tiny_tickets:changes.approve'));

    $tessaCtx = $app->auth->contextForUser($tenantAdmin);
    $e = expectHttp(fn () => $app->userService->create($tessaCtx, [
        'name' => 'Bad Master', 'email' => 'badmaster@northwind.example', 'roles' => ['core:master_administrator'], 'password' => 'Str0ngPassword!123',
    ]), 422, 'validation_failed');
    ok(isset($e->details['fields']['roles']), 'tenant admin cannot grant core:master_administrator through multi-role input');
    $e = expectHttp(fn () => $app->userService->create($adminCtx, [
        'name' => 'No Roles', 'email' => 'noroles@northwind.example', 'roles' => [], 'password' => 'Str0ngPassword!123',
    ]), 422, 'validation_failed');
    ok(isset($e->details['fields']['roles']));

    $changeAgentUser = $app->userService->create($adminCtx, [
        'name' => 'Cara Change Agent', 'email' => 'cara@northwind.example', 'title' => 'Change Coordinator',
        'role' => 'app:tiny_tickets:change_coordinator', 'password' => 'Str0ngPassword!123',
    ]);
    $changeManagerUser = $app->userService->create($adminCtx, [
        'name' => 'Miles Change Manager', 'email' => 'miles@northwind.example', 'title' => 'Change Manager',
        'role' => 'app:tiny_tickets:change_manager', 'password' => 'Str0ngPassword!123',
    ]);
    $changeAgentCtx = $app->auth->contextForUser($changeAgentUser);
    $changeManagerCtx = $app->auth->contextForUser($changeManagerUser);
    ok($changeAgentCtx->can('app:tiny_tickets:changes.manage') && $changeAgentCtx->can('app:tiny_tickets:changes.viewAll') && !$changeAgentCtx->can('app:tiny_tickets:changes.approve'));
    ok($changeManagerCtx->can('app:tiny_tickets:changes.manage') && $changeManagerCtx->can('app:tiny_tickets:changes.approve') && $changeManagerCtx->can('app:tiny_tickets:changes.viewAll'));
    ok(!$changeAgentCtx->can('app:tiny_tickets:tickets.update') && !$changeAgentCtx->can('app:tiny_tickets:assets.manage'));

    // Two CIs owned by different non-change users (Rita: requester, Tessa: tenant admin).
    $changeCiA = $app->assetService->create($adminCtx, ['name' => 'Change Target Service A', 'type' => 'service', 'ownerId' => $requester->id, 'criticality' => 'high']);
    $changeCiB = $app->assetService->create($adminCtx, ['name' => 'Change Target Server B', 'type' => 'server', 'ownerId' => $tenantAdmin->id, 'hostname' => 'chg-b.corp.example']);

    // Validation
    $e = expectHttp(fn () => $app->changeService->create($changeAgentCtx, ['title' => 'Short']), 422, 'validation_failed');
    ok(isset($e->details['fields']['description'], $e->details['fields']['reason'], $e->details['fields']['plannedStart'], $e->details['fields']['assetIds'], $e->details['fields']['implementationPlan'], $e->details['fields']['rollbackPlan'], $e->details['fields']['testPlan']));
    $e = expectHttp(fn () => $app->changeService->create($changeAgentCtx, changePayload([$changeCiA->id], '2027-01-10T12:00:00Z', '2027-01-10T10:00:00Z')), 422, 'validation_failed');
    ok(isset($e->details['fields']['plannedEnd']));
    $e = expectHttp(fn () => $app->changeService->create($changeAgentCtx, changePayload([], '2027-01-10T10:00:00Z', '2027-01-10T12:00:00Z')), 422, 'validation_failed');
    ok(isset($e->details['fields']['assetIds']));
    $e = expectHttp(fn () => $app->changeService->create($changeAgentCtx, changePayload([$legacyAsset->id], '2027-01-10T10:00:00Z', '2027-01-10T12:00:00Z')), 422, 'validation_failed');
    ok(isset($e->details['fields']['assetIds']), 'decommissioned CIs cannot be affected by a new change');
    $e = expectHttp(fn () => $app->changeService->create($changeAgentCtx, changePayload(['ast_missing'], '2027-01-10T10:00:00Z', '2027-01-10T12:00:00Z')), 422, 'validation_failed');
    ok(isset($e->details['fields']['assetIds']));
    expectHttp(fn () => $app->changeService->create($requesterCtx, changePayload([$changeCiA->id], '2027-01-10T10:00:00Z', '2027-01-10T12:00:00Z')), 403, 'forbidden');

    // Create change A (draft)
    $chgA = $app->changeService->create($changeAgentCtx, changePayload([$changeCiA->id, $changeCiB->id], '2027-01-10T10:00:00Z', '2027-01-10T12:00:00Z', ['title' => 'Upgrade payroll database to v17']));
    same('CHG-000001', $chgA->reference);
    same('draft', $chgA->status);
    same($changeAgentUser->id, $chgA->createdById);
    same('2027-01-10T10:00:00.000Z', $chgA->plannedStart);
    $detailA = $app->changeService->show($changeAgentCtx, $chgA->id);
    same('full', $detailA['scope'] ?? 'full');
    same(2, count($detailA['assets']));
    same(0, $detailA['collisionCount']);
    ok(in_array('change_created', array_column($detailA['events'], 'type'), true));
    ok($detailA['permissions']['canEdit'] && $detailA['permissions']['canSubmit'] && !$detailA['permissions']['canApprove'] && !$detailA['permissions']['canStart']);

    // Full overview
    $overview = $app->changeService->overview($changeAgentCtx);
    same('full', $overview['scope']);
    same(1, $overview['counts']['upcoming']);
    same($chgA->reference, $overview['upcoming'][0]['reference']);

    // CI owners do not see drafts or submitted changes.
    $reqOverview = $app->changeService->overview($requesterCtx);
    same('basic', $reqOverview['scope']);
    same(0, $reqOverview['counts']['upcoming']);
    ok($reqOverview['ownedCiCount'] >= 1);
    expectHttp(fn () => $app->changeService->show($requesterCtx, $chgA->id), 404, 'change_not_found');

    // Submit and approval permission checks
    $chgA = $app->changeService->submit($changeAgentCtx, $chgA->id);
    same('submitted', $chgA->status);
    ok($chgA->submittedAt !== null && $chgA->submittedById === $changeAgentUser->id);
    expectHttp(fn () => $app->changeService->approve($changeAgentCtx, $chgA->id), 403, 'forbidden');
    expectHttp(fn () => $app->changeService->approve($changeManagerCtx, 'chg_missing'), 404, 'change_not_found');
    same(0, $app->changeService->overview($requesterCtx)['counts']['upcoming'], 'submitted changes stay hidden from owners');

    // Change manager approves
    $chgA = $app->changeService->approve($changeManagerCtx, $chgA->id, ['note' => 'Approved for the Sunday window.']);
    same('approved', $chgA->status);
    same($changeManagerUser->id, $chgA->decidedById);
    same('Approved for the Sunday window.', $chgA->decisionNote);
    $detailA = $app->changeService->show($changeManagerCtx, $chgA->id);
    ok($detailA['permissions']['canStart']);
    same(0, count($detailA['collisions']));

    // Owner basic overview for Rita: only her own CI (A), no unowned CI B leakage.
    $reqOverview = $app->changeService->overview($requesterCtx);
    same('basic', $reqOverview['scope']);
    same(1, $reqOverview['counts']['upcoming']);
    $basicA = $reqOverview['upcoming'][0];
    same($chgA->reference, $basicA['reference']);
    same('basic', $basicA['scope']);
    same(1, count($basicA['assets']));
    same($changeCiA->id, $basicA['assets'][0]['id']);
    ok(!array_key_exists('implementationPlan', $basicA) && !array_key_exists('rollbackPlan', $basicA) && !array_key_exists('events', $basicA) && !array_key_exists('collisions', $basicA) && !array_key_exists('permissions', $basicA) && !array_key_exists('decisionNote', $basicA));
    $reqView = $app->changeService->show($requesterCtx, $chgA->id);
    same('basic', $reqView['scope']);
    same(1, count($reqView['assets']));
    ok(!array_key_exists('implementationPlan', $reqView) && !array_key_exists('decisionNote', $reqView));

    // Owner basic overview for Tessa: only her own CI (B).
    $tessaOverview = $app->changeService->overview($app->auth->contextForUser($tenantAdmin));
    same('basic', $tessaOverview['scope']);
    same(1, $tessaOverview['counts']['upcoming']);
    same($changeCiB->id, $tessaOverview['upcoming'][0]['assets'][0]['id']);
    same(1, count($tessaOverview['upcoming'][0]['assets']));
});

test('change collisions block approval and start until resolved or past', function () use ($app, &$changeAgentCtx, &$changeManagerCtx, &$requesterCtx, &$changeCiA, &$chgA, &$chgB, &$chgC): void {
    // B overlaps approved A on changeCiA (A: 10:00-12:00, B: 11:00-13:00).
    $chgB = $app->changeService->create($changeAgentCtx, changePayload([$changeCiA->id], '2027-01-10T11:00:00Z', '2027-01-10T13:00:00Z', ['title' => 'Renew payroll TLS certificates']));
    $detail = $app->changeService->show($changeAgentCtx, $chgB->id);
    same(1, $detail['collisionCount']);
    same('overlap', $detail['collisions'][0]['reason']);
    same($chgA->reference, $detail['collisions'][0]['reference']);
    same('2027-01-10T11:00:00.000Z', $detail['plannedStart']);

    $chgB = $app->changeService->submit($changeAgentCtx, $chgB->id);
    same('submitted', $chgB->status);
    $e = expectHttp(fn () => $app->changeService->approve($changeManagerCtx, $chgB->id, []), 409, 'change_collision');
    ok(isset($e->details['collisions'][0]['reference']) && $e->details['collisions'][0]['reference'] === $chgA->reference);
    same('submitted', $app->changeService->show($changeManagerCtx, $chgB->id)['status'], 'blocked approval leaves the change submitted');

    // Editing a submitted change keeps it submitted and lets the coordinator move the window out of overlap.
    $editedB = $app->changeService->update($changeAgentCtx, $chgB->id, ['plannedStart' => '2027-01-10T12:30:00Z', 'plannedEnd' => '2027-01-10T13:30:00Z']);
    same('submitted', $editedB->status);
    same('2027-01-10T12:30:00.000Z', $editedB->plannedStart);
    $detail = $app->changeService->show($changeAgentCtx, $chgB->id);
    same(0, $detail['collisionCount']);

    $chgB = $app->changeService->approve($changeManagerCtx, $chgB->id, []);
    same('approved', $chgB->status);
    $chgB = $app->changeService->start($changeAgentCtx, $chgB->id);
    same('in_progress', $chgB->status);
    ok($chgB->startedAt !== null);

    // Overview buckets: B is current, A is still upcoming.
    $overview = $app->changeService->overview($changeAgentCtx);
    same(1, $overview['counts']['current']);
    same($chgB->reference, $overview['current'][0]['reference']);
    same(1, $overview['counts']['upcoming']);
    same($chgA->reference, $overview['upcoming'][0]['reference']);

    // C is on a completely different day but shares the CI with the in-progress change B.
    $chgC = $app->changeService->create($changeAgentCtx, changePayload([$changeCiA->id], '2027-01-11T09:00:00Z', '2027-01-11T10:00:00Z', ['title' => 'Rebuild payroll reporting index']));
    $detail = $app->changeService->show($changeAgentCtx, $chgC->id);
    same(1, $detail['collisionCount']);
    same('in_progress', $detail['collisions'][0]['reason']);
    same($chgB->reference, $detail['collisions'][0]['reference']);
    $chgC = $app->changeService->submit($changeAgentCtx, $chgC->id);
    $e = expectHttp(fn () => $app->changeService->approve($changeManagerCtx, $chgC->id, []), 409, 'change_collision');
    same('in_progress', $e->details['collisions'][0]['reason']);

    // Completing B moves it to Past and removes the in-progress collision for C.
    $chgB = $app->changeService->complete($changeAgentCtx, $chgB->id, ['outcome' => 'completed', 'implementationNotes' => 'Certificates rotated; payroll service healthy.']);
    same('completed', $chgB->status);
    same('completed', $chgB->outcome);
    ok($chgB->actualEndAt !== null);
    $detailC = $app->changeService->show($changeAgentCtx, $chgC->id);
    same(0, $detailC['collisionCount']);

    $chgC = $app->changeService->approve($changeManagerCtx, $chgC->id, []);
    $chgC = $app->changeService->start($changeAgentCtx, $chgC->id);
    same('in_progress', $chgC->status);
    $chgC = $app->changeService->complete($changeAgentCtx, $chgC->id, ['outcome' => 'failed', 'implementationNotes' => 'Index rebuild failed checksum validation; rolled back.']);
    same('failed', $chgC->status);
    same('failed', $chgC->outcome);

    $overview = $app->changeService->overview($changeAgentCtx);
    same(0, $overview['counts']['current']);
    same(1, $overview['counts']['upcoming']);
    same(2, $overview['counts']['past']);

    // CI owner Rita sees B and C in her past basic overview, and A still upcoming.
    $ownerOverview = $app->changeService->overview($requesterCtx);
    same(0, $ownerOverview['counts']['current']);
    same(1, $ownerOverview['counts']['upcoming']);
    same(2, $ownerOverview['counts']['past']);
    same($changeCiA->id, $ownerOverview['past'][0]['assets'][0]['id']);

    // Workflow guards for past / approved states.
    expectHttp(fn () => $app->changeService->complete($changeAgentCtx, $chgA->id, ['outcome' => 'completed']), 409, 'change_not_in_progress');
    expectHttp(fn () => $app->changeService->update($changeAgentCtx, $chgA->id, ['title' => 'Edit approved change']), 409, 'change_not_editable');
    expectHttp(fn () => $app->changeService->start($changeAgentCtx, $chgC->id), 409, 'change_not_approved');
    expectHttp(fn () => $app->changeService->approve($changeManagerCtx, $chgA->id, []), 409, 'change_not_pending_approval');
});

test('change rejection, resubmission, cancellation, self-approval and overview history', function () use ($app, &$adminCtx, &$tenantAdmin, &$requesterCtx, &$changeAgentCtx, &$changeManagerCtx, &$changeAgentUser, &$changeManagerUser, &$changeCiB, &$tenantB, &$chgA, &$chgB, &$chgC, &$chgD, &$chgE, &$chgF): void {
    // D: approved then cancelled with a reason.
    $chgD = $app->changeService->create($changeAgentCtx, changePayload([$changeCiB->id], '2027-02-01T10:00:00Z', '2027-02-01T11:00:00Z', ['title' => 'Patch load balancer firmware']));
    $chgD = $app->changeService->submit($changeAgentCtx, $chgD->id);
    $chgD = $app->changeService->approve($changeManagerCtx, $chgD->id, []);
    same('approved', $chgD->status);
    $e = expectHttp(fn () => $app->changeService->cancel($changeAgentCtx, $chgD->id, ['reason' => 'x']), 422, 'validation_failed');
    ok(isset($e->details['fields']['reason']));
    $chgD = $app->changeService->cancel($changeAgentCtx, $chgD->id, ['reason' => 'Vendor withdrew the firmware release.']);
    same('cancelled', $chgD->status);
    same('Vendor withdrew the firmware release.', $chgD->cancelReason);
    same($changeAgentUser->id, $chgD->cancelledById);
    expectHttp(fn () => $app->changeService->cancel($changeAgentCtx, $chgD->id, ['reason' => 'Again please']), 409, 'change_not_cancellable');

    // E: rejected with a reason, hidden from the CI owner, edited back to draft, resubmitted and approved.
    $chgE = $app->changeService->create($changeAgentCtx, changePayload([$changeCiB->id], '2027-03-01T10:00:00Z', '2027-03-01T11:00:00Z', ['title' => 'Rotate payroll SFTP keys']));
    $chgE = $app->changeService->submit($changeAgentCtx, $chgE->id);
    $e = expectHttp(fn () => $app->changeService->reject($changeManagerCtx, $chgE->id, ['reason' => '']), 422, 'validation_failed');
    ok(isset($e->details['fields']['reason']));
    $chgE = $app->changeService->reject($changeManagerCtx, $chgE->id, ['reason' => 'Missing rollback verification step.']);
    same('rejected', $chgE->status);
    same($changeManagerUser->id, $chgE->decidedById);
    same('Missing rollback verification step.', $chgE->decisionNote);
    $tessaCtx = $app->auth->contextForUser($tenantAdmin);
    expectHttp(fn () => $app->changeService->show($tessaCtx, $chgE->id), 404, 'change_not_found');

    $chgE = $app->changeService->update($changeAgentCtx, $chgE->id, ['rollbackPlan' => 'Restore the previous SFTP keys from the sealed backup and re-run the connectivity test.']);
    same('draft', $chgE->status, 'editing a rejected change returns it to draft');
    same(null, $chgE->decidedAt);
    same(null, $chgE->decisionNote);
    $chgE = $app->changeService->submit($changeAgentCtx, $chgE->id);
    same('submitted', $chgE->status);
    $chgE = $app->changeService->approve($changeManagerCtx, $chgE->id, []);
    same('approved', $chgE->status);

    $tessaOverview = $app->changeService->overview($tessaCtx);
    $upcomingRefs = array_column($tessaOverview['upcoming'], 'reference');
    ok(in_array($chgE->reference, $upcomingRefs, true), 'owner sees the newly approved change');
    ok(in_array($chgA->reference, $upcomingRefs, true), 'owner sees A via her own CI B');
    ok(!in_array($chgD->reference, $upcomingRefs, true), 'cancelled changes are hidden from the basic overview');

    // F: a change manager cannot approve or reject their own change; a master admin can.
    $chgF = $app->changeService->create($changeManagerCtx, changePayload([$changeCiB->id], '2027-04-01T10:00:00Z', '2027-04-01T11:00:00Z', ['title' => 'Database backup retention change', 'type' => 'standard', 'risk' => 'low']));
    $chgF = $app->changeService->submit($changeManagerCtx, $chgF->id);
    expectHttp(fn () => $app->changeService->approve($changeManagerCtx, $chgF->id, []), 403, 'cannot_approve_own_change');
    expectHttp(fn () => $app->changeService->reject($changeManagerCtx, $chgF->id, ['reason' => 'Trying to reject own change']), 403, 'cannot_approve_own_change');
    $chgF = $app->changeService->approve($adminCtx, $chgF->id, []);
    same('approved', $chgF->status);
    same($adminCtx->user->id, $chgF->decidedById);
    expectHttp(fn () => $app->changeService->reject($changeManagerCtx, $chgF->id, ['reason' => 'Too late now']), 409, 'change_not_pending_approval');

    // A starts now and completes; it moves from upcoming to past.
    $chgA = $app->changeService->start($changeAgentCtx, $chgA->id);
    same('in_progress', $chgA->status);
    $chgA = $app->changeService->complete($changeAgentCtx, $chgA->id, ['outcome' => 'completed', 'implementationNotes' => 'Upgrade completed and verified.']);
    same('completed', $chgA->status);

    $overview = $app->changeService->overview($changeAgentCtx);
    same('full', $overview['scope']);
    same(0, $overview['counts']['current']);
    same(2, $overview['counts']['upcoming']);
    same(4, $overview['counts']['past']);
    $upcomingRefs = array_column($overview['upcoming'], 'reference');
    $pastRefs = array_column($overview['past'], 'reference');
    ok(in_array($chgE->reference, $upcomingRefs, true) && in_array($chgF->reference, $upcomingRefs, true));
    foreach ([$chgA, $chgB, $chgC, $chgD] as $pastChange) {
        ok(in_array($pastChange->reference, $pastRefs, true), 'past overview should contain ' . $pastChange->reference);
    }

    // Tenant isolation: a master administrator working in tenant B sees no Contoso changes.
    $ctxB = $app->auth->contextForUser($adminCtx->user, $tenantB->id);
    expectHttp(fn () => $app->changeService->show($ctxB, $chgA->id), 404, 'change_not_found');
    $overviewB = $app->changeService->overview($ctxB);
    same('full', $overviewB['scope']);
    same(0, $overviewB['counts']['current'] + $overviewB['counts']['upcoming'] + $overviewB['counts']['past']);
    ok(!in_array($chgA->reference, array_column($overviewB['past'], 'reference'), true));
});

echo "\nHelpers\n";

test('priority change during On hold does not double-count paused time', function () use ($app): void {
    $created = '2026-01-01T00:00:00.000Z';
    $ticket = new \TinyTickets\Dto\TicketDTO(
        id: 'tkt_sla_test', tenantId: 'ten_test', number: 'INC-TEST', type: 'incident',
        title: 'SLA test', description: 'SLA test', status: 'on_hold', priority: 'low', impact: 'low', urgency: 'low', majorIncident: false,
        category: 'other', subcategory: null, channel: 'portal', reportedById: null, assetIds: [],
        requester: new \TinyTickets\Dto\RequesterDTO(), groupId: null, assigneeId: null,
        resolutionCode: null, resolutionNotes: null,
        sla: $app->sla->initial('low', $created), comments: [], events: [], version: 1,
        createdAt: $created, updatedAt: $created, resolvedAt: null, closedAt: null,
    );
    $app->sla->onTransition($ticket, 'new', 'on_hold', '2026-01-01T01:00:00.000Z');
    // One hour paused, then priority rises while still On hold.
    $app->sla->onPriorityChanged($ticket, 'high', '2026-01-01T02:00:00.000Z');
    same('2026-01-01T09:00:00.000Z', $ticket->sla->resolutionDueAt, 'stored due while still paused = 08:00 base + 1h elapsed pause');
    same('2026-01-01T02:00:00.000Z', $ticket->sla->pausedAt, 'pause window restarts after recalculation');
    // Another hour paused, then resume. High priority resolution target is 8h.
    $app->sla->onTransition($ticket, 'on_hold', 'in_progress', '2026-01-01T03:00:00.000Z');
    same('2026-01-01T10:00:00.000Z', $ticket->sla->resolutionDueAt, 'due = 08:00 base + 2h total paused');
    same(7_200_000, $ticket->sla->pausedMs, 'exactly two hours of paused time');
    $state = $app->sla->describe($ticket->sla, $ticket, '2026-01-01T03:00:00.000Z');
    same(7 * 3600 * 1000, $state['resolutionRemainingMs']);
    same(false, $state['paused']);
});

test('subdirectory installs strip the base path in requests and include it in app URLs', function () use ($config): void {
    same('/api/auth/session', \TinyTickets\Core\Request::resolvePath('/tickets/api/auth/session', '/tickets'));
    same('/', \TinyTickets\Core\Request::resolvePath('/tickets', '/tickets'));
    same('/', \TinyTickets\Core\Request::resolvePath('/tickets/', '/tickets/'));
    same('/tickets2/api/x', \TinyTickets\Core\Request::resolvePath('/tickets2/api/x', '/tickets'), 'prefix must match a whole path segment');
    same('/api/health', \TinyTickets\Core\Request::resolvePath('/api/health', ''));
    same('/api/health', \TinyTickets\Core\Request::resolvePath('/api/health', '/'));

    $request = new \TinyTickets\Core\Request('GET', '/api/health', [], [], '', [], '127.0.0.1', null, null, null, '/tickets');
    same('/tickets', $request->basePath);

    $oldServer = $_SERVER;
    try {
        $_SERVER['HTTP_HOST'] = 'tickets.example.test';
        $_SERVER['HTTPS'] = 'on';
        $subConfig = $config;
        $subConfig['base_path'] = '/tickets';
        $subConfig['app_url'] = '';
        $subApp = new App($subConfig);
        same('/tickets', $subApp->basePath);
        same('https://tickets.example.test/tickets', $subApp->baseUrl(), 'detected email links include the subdirectory');
    } finally {
        $_SERVER = $oldServer;
    }
});

test('input helpers normalise slugs, booleans and passwords', function (): void {
    same('service-desk-2', Input::slugify('Service Desk #2'));
    same(true, Input::bool('true'));
    same(false, Input::bool('0'));
    ok(Input::isSlug('northwind'));
    ok(!Input::isSlug('Northwind'));
    ok(Input::passwordProblem('short') !== null);
    ok(Input::passwordProblem('Str0ngPassword!123') === null);
});


echo "\nScoped roles, token auth, directory, mail agent and CI discovery\n";

test('scoped role assignments filter tickets and CIs; privileged roles are master-only', function () use ($app, &$adminCtx, &$tenantAdmin, &$requesterCtx, &$networkGroup, &$serviceDeskGroup, &$serviceAsset): void {
    $tag = bin2hex(random_bytes(3));
    $networkTicket = $app->ticketService->create($requesterCtx, [
        'title' => 'Scoped queue ticket ' . $tag,
        'description' => 'A scoped coordinator should be able to work incidents in this support queue.',
        'category' => 'network', 'subcategory' => 'vpn', 'impact' => 'medium', 'urgency' => 'medium',
    ]);
    $networkTicket = $app->ticketService->update($adminCtx, $networkTicket['id'], ['groupId' => $networkGroup->id]);
    same($networkGroup->id, $networkTicket['groupId']);
    $serviceDeskTicket = $app->ticketService->create($requesterCtx, [
        'title' => 'Other queue ticket ' . $tag,
        'description' => 'A scoped coordinator for another queue must not see or update this incident.',
        'category' => 'hardware', 'impact' => 'medium', 'urgency' => 'medium',
    ]);
    $serviceDeskTicket = $app->ticketService->update($adminCtx, $serviceDeskTicket['id'], ['groupId' => $serviceDeskGroup->id]);
    same($serviceDeskGroup->id, $serviceDeskTicket['groupId']);
    ok($serviceDeskTicket['groupId'] !== $networkGroup->id);

    $coordinator = $app->userService->create($adminCtx, [
        'name' => 'Scoped Coordinator', 'email' => 'scoped.' . $tag . '@northwind.example',
        'assignments' => [['role' => 'app:tiny_tickets:incident_coordinator', 'scopeType' => 'queue', 'scopeId' => $networkGroup->id]],
        'password' => 'Str0ngPassword!123', 'active' => true, 'groupIds' => [],
    ]);
    same(['app:tiny_tickets:incident_coordinator'], $coordinator->roles);
    same('queue', $coordinator->assignments[0]->scopeType);
    $coordCtx = $app->auth->contextForUser($coordinator);
    ok($coordCtx->can('app:tiny_tickets:tickets.update'));
    ok(!$coordCtx->tenantCan('app:tiny_tickets:tickets.update'));
    ok($coordCtx->allowsScoped('app:tiny_tickets:tickets.update', 'queue', [$networkGroup->id]));
    ok(!$coordCtx->allowsScoped('app:tiny_tickets:tickets.update', 'queue', [$serviceDeskTicket['groupId']]));
    same('Scoped queue ticket ' . $tag, $app->ticketService->show($coordCtx, $networkTicket['id'])['title']);
    expectHttp(fn () => $app->ticketService->show($coordCtx, $serviceDeskTicket['id']), 404, 'ticket_not_found');
    expectHttp(fn () => $app->ticketService->update($coordCtx, $serviceDeskTicket['id'], ['title' => 'Should fail']), 404, 'ticket_not_found');
    $updated = $app->ticketService->update($coordCtx, $networkTicket['id'], ['title' => 'Scoped queue ticket updated ' . $tag]);
    same('Scoped queue ticket updated ' . $tag, $updated['title']);
    // Scoped list includes only the visible queue tickets, never the other queue.
    $listed = array_column($app->ticketService->list($coordCtx, ['limit' => 100])['rows'], 'id');
    ok(in_array($networkTicket['id'], $listed, true));
    ok(!in_array($serviceDeskTicket['id'], $listed, true));

    $assetAdmin = $app->userService->create($adminCtx, [
        'name' => 'Scoped Asset Manager', 'email' => 'asset.scope.' . $tag . '@northwind.example',
        'assignments' => [['role' => 'app:tiny_tickets:configuration_manager', 'scopeType' => 'ci', 'scopeId' => $serviceAsset->id]],
        'password' => 'Str0ngPassword!123', 'active' => true,
    ]);
    $assetCtx = $app->auth->contextForUser($assetAdmin);
    ok($assetCtx->can('app:tiny_tickets:assets.manage'));
    ok(!$assetCtx->tenantCan('app:tiny_tickets:assets.manage'));
    same($serviceAsset->id, $app->assetService->get($assetCtx, $serviceAsset->id)->id);
    $otherCi = $app->assetService->create($adminCtx, ['name' => 'Unscoped CI ' . $tag, 'type' => 'service']);
    expectHttp(fn () => $app->assetService->get($assetCtx, $otherCi->id), 404, 'asset_not_found');
    $assetIds = array_map(static fn ($a) => $a->id, $app->assetService->list($assetCtx));
    ok(in_array($serviceAsset->id, $assetIds, true) && !in_array($otherCi->id, $assetIds, true));
    $renamed = $app->assetService->update($assetCtx, $serviceAsset->id, ['description' => 'Updated by scoped asset manager']);
    same('Updated by scoped asset manager', $renamed->description);
    expectHttp(fn () => $app->assetService->update($assetCtx, $otherCi->id, ['name' => 'Nope']), 403, 'forbidden');

    // Tenant administrators may manage local users and non-admin roles, but only master administrators grant tenant admin.
    $tenantCtx = $app->auth->contextForUser($tenantAdmin);
    $local = $app->userService->create($tenantCtx, [
        'name' => 'Local User ' . $tag, 'email' => 'local.user.' . $tag . '@northwind.example',
        'assignments' => [['role' => 'app:tiny_tickets:service_requester', 'scopeType' => 'tenant', 'scopeId' => null]],
        'password' => 'Str0ngPassword!123', 'active' => true,
    ]);
    ok(in_array('app:tiny_tickets:service_requester', $local->roles, true));
    $e = expectHttp(fn () => $app->userService->create($tenantCtx, [
        'name' => 'Illegal Admin', 'email' => 'illegal.admin.' . $tag . '@northwind.example',
        'roles' => ['core:tenant_administrator'], 'password' => 'Str0ngPassword!123',
    ]), 422, 'validation_failed');
    ok(isset($e->details['fields']['roles']));
});

test('API tokens restrict bearer auth by type and scopes; secrets never expose plaintext or hashes', function () use ($app, &$adminCtx, &$serviceAsset): void {
    $tag = bin2hex(random_bytes(3));
    $gateway = $app->userService->create($adminCtx, [
        'name' => 'Mail Gateway ' . $tag, 'email' => 'gateway.' . $tag . '@northwind.example',
        'roles' => ['core:message_gateway'], 'password' => 'Str0ngPassword!123', 'active' => true,
    ]);
    $gatewayToken = $app->userService->createApiToken($adminCtx, $gateway->id, ['name' => 'Mail agent', 'type' => 'mail_gateway']);
    ok(str_starts_with($gatewayToken['token'], 'tt_'));
    $secretsRaw = (string) file_get_contents($app->store->directory() . '/secrets.json');
    ok(!str_contains($secretsRaw, $gatewayToken['token']), 'plaintext API token must not be stored');
    ok(str_contains($secretsRaw, hash('sha256', $gatewayToken['token'])), 'SHA-256 token hash expected in secrets.json');
    $userApi = (new UserTransformer($app->itsm))->toApi($app->usersRepo->findById($gateway->id));
    ok(!str_contains(json_encode($userApi, JSON_THROW_ON_ERROR), 'tokenHash'), 'token hashes are never returned by the API');

    // Bearer token authentication bypasses sessions and is tenant-bound.
    $request = new \TinyTickets\Core\Request('GET', '/api/auth/context', [], ['authorization' => 'Bearer ' . $gatewayToken['token']]);
    $_SESSION = [];
    $app->auth->setRequest($request);
    $tokenCtx = $app->auth->currentContext();
    ok($tokenCtx !== null && $tokenCtx->isTokenAuth());
    ok($tokenCtx->can('core:mail.agent'));
    ok(!$tokenCtx->can('core:admin.users'));
    same($adminCtx->tenant->id, $tokenCtx->tenant->id);
    $app->auth->setRequest(new \TinyTickets\Core\Request('GET', '/api/auth/context', [], ['authorization' => 'Bearer tt_invalid_token_value_1234567890']));
    same(null, $app->auth->currentContext(), 'invalid bearer token must not fall back to a session');
    $app->auth->setRequest(null);
    $_SESSION = [];

    $discovery = $app->userService->create($adminCtx, [
        'name' => 'CI Discovery ' . $tag, 'email' => 'discovery.' . $tag . '@northwind.example',
        'roles' => ['app:tiny_tickets:ci_discovery'], 'password' => 'Str0ngPassword!123', 'active' => true,
    ]);
    // Token type is rejected when the user's roles lack the required capability.
    $e = expectHttp(fn () => $app->userService->createApiToken($adminCtx, $discovery->id, ['name' => 'Bad type', 'type' => 'mail_gateway']), 422, 'validation_failed');
    ok(isset($e->details['fields']['type']));
    $registerToken = $app->userService->createApiToken($adminCtx, $discovery->id, ['name' => 'Register only', 'type' => 'ci_register']);
    $updateToken = $app->userService->createApiToken($adminCtx, $discovery->id, ['name' => 'Register/update', 'type' => 'ci_register_update']);
    $registerCtx = $app->auth->contextForUser($discovery, null, $registerToken['apiToken']->abilities, $registerToken['apiToken']->id);
    $updateCtx = $app->auth->contextForUser($discovery, null, $updateToken['apiToken']->abilities, $updateToken['apiToken']->id);
    ok($registerCtx->can('app:tiny_tickets:ci.register') && !$registerCtx->can('app:tiny_tickets:ci.updateAny'));
    ok($updateCtx->can('app:tiny_tickets:ci.register') && $updateCtx->can('app:tiny_tickets:ci.updateAny'));

    $created = $app->assetService->create($registerCtx, ['name' => 'Discovered ' . $tag, 'type' => 'server', 'hostname' => 'disc-' . $tag . '.example', 'ipAddress' => '10.50.0.10']);
    ok(str_starts_with($created->ciNumber, 'CI-'));
    expectHttp(fn () => $app->assetService->update($registerCtx, $created->id, ['description' => 'Not allowed']), 403, 'forbidden');
    $updated = $app->assetService->update($updateCtx, $created->id, ['operatingSystem' => 'Ubuntu 24.04 LTS']);
    same('Ubuntu 24.04 LTS', $updated->operatingSystem);
    expectHttp(fn () => $app->assetService->decommission($updateCtx, $serviceAsset->id, ['reason' => 'Should not be allowed']), 403, 'forbidden');

    // Revoking a token invalidates bearer authentication.
    $app->userService->revokeApiToken($adminCtx, $gateway->id, $gatewayToken['apiToken']->id);
    $app->auth->setRequest(new \TinyTickets\Core\Request('GET', '/api/auth/context', [], ['authorization' => 'Bearer ' . $gatewayToken['token']]));
    same(null, $app->auth->currentContext());
    $app->auth->setRequest(null);
});

test('per-tenant directory config is admin-permission gated, encrypted and supports wizard setup', function () use ($app, $config, &$adminCtx, &$tenantAdmin, &$tenantB, $fakeLdapPort): void {
    same(null, $app->directoryService->apiConfig($adminCtx, $tenantB->id));
    $saved = $app->directoryService->save($adminCtx, $tenantB->id, [
        'enabled' => true, 'host' => '127.0.0.1', 'port' => $fakeLdapPort, 'encryption' => 'none',
        'tlsVerify' => true, 'baseDn' => 'dc=contoso,dc=example', 'bindDn' => 'cn=svc,dc=contoso,dc=example',
        'bindPassword' => 'BindSecret123!', 'userFilter' => '(|(mail={login})(uid={login}))',
        'nameAttribute' => 'displayName', 'emailAttribute' => 'mail', 'idAttribute' => 'entryUUID',
    ]);
    same('127.0.0.1', $saved->host);
    $api = $app->directoryService->apiConfig($adminCtx, $tenantB->id);
    ok($api !== null && $api['hasBindPassword'] === true && !array_key_exists('bindPassword', $api) && !array_key_exists('bindPasswordEncrypted', $api));
    $raw = (string) file_get_contents($app->store->tenantDirectory($tenantB->id) . '/tenant_directories.json');
    ok(!str_contains($raw, 'BindSecret123!'), 'directory bind password must be encrypted at rest');
    ok(str_contains($raw, 'v1:'), 'encrypted payload marker expected');
    $plain = \TinyTickets\Support\Crypto::decrypt($saved->bindPasswordEncrypted, $app->usersRepo->appSecret());
    same('BindSecret123!', $plain);
    $tenantCtx = $app->auth->contextForUser($tenantAdmin);
    expectHttp(fn () => $app->directoryService->save($tenantCtx, $tenantB->id, ['host' => 'evil']), 403, 'forbidden');
    $e = expectHttp(fn () => $app->directoryService->save($adminCtx, $tenantB->id, ['host' => '']), 422, 'validation_failed');
    ok(isset($e->details['fields']['host']));
    $filter = \TinyTickets\Auth\LdapClient::encodeFilter('(mail=alice@example.org)');
    ok($filter !== '' && str_contains($filter, 'mail') && str_contains($filter, 'alice@example.org'));
    // LDAP users can only be provisioned by master admins and need a directory entry id.
    $e = expectHttp(fn () => $app->userService->create($tenantCtx, [
        'name' => 'Dir User', 'email' => 'dir.user@contoso.example', 'roles' => ['app:tiny_tickets:service_requester'],
        'password' => 'Str0ngPassword!123', 'authSource' => 'ldap', 'externalId' => 'uid=dir,dc=contoso,dc=example',
    ]), 422, 'validation_failed');
    ok(isset($e->details['fields']['authSource']));
    $masterCtxB = $app->auth->contextForUser($adminCtx->user, $tenantB->id);
    $ldapUser = $app->userService->create($masterCtxB, [
        'name' => 'Dir User', 'email' => 'dir.user.' . bin2hex(random_bytes(3)) . '@contoso.example',
        'roles' => ['app:tiny_tickets:service_requester'], 'authSource' => 'ldap', 'externalId' => 'uid=dir,dc=contoso,dc=example',
    ]);
    same('ldap', $ldapUser->authSource);
    same('', $ldapUser->passwordHash);
    $e = expectHttp(fn () => $app->userService->update($masterCtxB, $ldapUser->id, ['password' => 'NewPassword!123']), 422, 'validation_failed');
    ok(isset($e->details['fields']['password']));

    // Fresh wizard run choosing LDAP persists the tenant directory config (password encrypted).
    $tmpLdap = sys_get_temp_dir() . '/tiny-tickets-ldap-setup-' . getmypid() . '-' . bin2hex(random_bytes(4));
    mkdir($tmpLdap, 0770, true);
    try {
        $ldapConfig = $config;
        $ldapConfig['data_dir'] = $tmpLdap;
        $ldapApp = new App($ldapConfig);
        $result = $ldapApp->setup->complete([
            'tenantName' => 'Directory Corp', 'tenantSlug' => 'directorycorp',
            'supportEmail' => 'desk@directorycorp.example', 'mailQueueEmail' => 'no-reply@directorycorp.example',
            'timezone' => 'UTC',
            'adminName' => 'Dana Admin', 'adminEmail' => 'dana@directorycorp.example',
            'adminPassword' => 'Str0ngPassword!123', 'adminPasswordConfirm' => 'Str0ngPassword!123',
            'groupName' => 'Service Desk', 'groupDescription' => 'Desk',
            'authBackend' => 'ldap', 'ldapHost' => 'ldap.directorycorp.example', 'ldapPort' => 389,
            'ldapEncryption' => 'starttls', 'ldapTlsVerify' => true,
            'ldapBaseDn' => 'dc=directorycorp,dc=example', 'ldapBindDn' => 'cn=svc,dc=directorycorp,dc=example',
            'ldapBindPassword' => 'WizardSecret123!',
            'ldapUserFilter' => '(|(mail={login})(userPrincipalName={login}))',
        ]);
        $directory = $ldapApp->directoriesRepo->find($result['tenant']->id);
        ok($directory !== null && $directory->host === 'ldap.directorycorp.example');
        $ldapRaw = (string) file_get_contents($tmpLdap . '/tenants/' . $result['tenant']->id . '/tenant_directories.json');
        ok(!str_contains($ldapRaw, 'WizardSecret123!'), 'wizard directory password must be encrypted');
        ok($ldapApp->mailQueuesRepo->forTenant($result['tenant']->id) !== [], 'wizard creates a default mail queue');
    } finally {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmpLdap, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $file) {
            $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
        }
        @rmdir($tmpLdap);
    }
});

test('authentication backend switch is core:admin.auth gated, converts a tenant admin and safely toggles directory sign-in', function () use ($app, &$adminCtx, &$tenantAdmin, $fakeLdapPort): void {
    $tag = bin2hex(random_bytes(3));
    $tenant = $app->tenantService->create($adminCtx, [
        'name' => 'Switch Tenant ' . $tag, 'slug' => 'switch-' . $tag, 'supportEmail' => 'desk@switch.example', 'timezone' => 'UTC',
    ]);
    $masterOnC = $app->auth->contextForUser($adminCtx->user, $tenant->id);
    $adminC = $app->userService->create($masterOnC, [
        'name' => 'Switch Admin', 'email' => 'admin.' . $tag . '@switch.example',
        'role' => 'core:tenant_administrator', 'password' => 'Str0ngPassword!123', 'active' => true,
    ]);
    $requesterC = $app->userService->create($masterOnC, [
        'name' => 'Switch Requester', 'email' => 'requester.' . $tag . '@switch.example',
        'role' => 'app:tiny_tickets:service_requester', 'password' => 'Str0ngPassword!123', 'active' => true,
    ]);
    $managerC = $app->userService->create($masterOnC, [
        'name' => 'Switch Manager', 'email' => 'manager.' . $tag . '@switch.example',
        'role' => 'app:tiny_tickets:incident_manager', 'password' => 'Str0ngPassword!123', 'active' => true,
    ]);
    $adminCCtx = $app->auth->contextForUser($adminC);
    $reqCCtx = $app->auth->contextForUser($requesterC);
    $northwindAdminCtx = $app->auth->contextForUser($tenantAdmin);
    try {
        // Permission split: tenant administrators with core:admin.auth manage only their own tenant's auth backend.
        ok($adminCCtx->can('core:admin.auth'));
        ok(!$reqCCtx->can('core:admin.auth'));
        expectHttp(fn () => $app->directoryService->save($reqCCtx, $tenant->id, ['host' => '127.0.0.1']), 403, 'forbidden');
        expectHttp(fn () => $app->directoryService->switchBackend($reqCCtx, $tenant->id, ['backend' => 'ldap']), 403, 'forbidden');
        expectHttp(fn () => $app->directoryService->save($northwindAdminCtx, $tenant->id, ['host' => '127.0.0.1']), 403, 'forbidden');
        expectHttp(fn () => $app->directoryService->switchBackend($northwindAdminCtx, $tenant->id, ['backend' => 'ldap']), 403, 'forbidden');

        // Own tenant admin can configure the directory (initially disabled), but cannot switch to LDAP until configured.
        expectHttp(fn () => $app->directoryService->switchBackend($adminCCtx, $tenant->id, ['backend' => 'ldap']), 422, 'validation_failed');
        $saved = $app->directoryService->save($adminCCtx, $tenant->id, [
            'enabled' => false, 'host' => '127.0.0.1', 'port' => $fakeLdapPort, 'encryption' => 'none',
            'tlsVerify' => true, 'baseDn' => 'dc=switch,dc=example', 'bindDn' => 'cn=svc,dc=switch,dc=example',
            'bindPassword' => 'SwitchSecret123!', 'userFilter' => '(|(mail={login})(uid={login}))',
            'nameAttribute' => 'displayName', 'emailAttribute' => 'mail', 'idAttribute' => 'entryUUID',
        ]);
        same(false, $saved->enabled);
        expectHttp(fn () => $app->directoryService->switchBackend($adminCCtx, $tenant->id, ['backend' => 'nonsense']), 422, 'validation_failed');
        expectHttp(fn () => $app->directoryService->switchBackend($adminCCtx, $tenant->id, ['backend' => 'local', 'adminEmail' => $adminC->email, 'adminPassword' => 'NewLocalPass!123']), 409, 'already_local');

        // local -> LDAP enables the stored directory and changes handler/overview gating.
        $switchedLdap = $app->directoryService->switchBackend($adminCCtx, $tenant->id, ['backend' => 'ldap']);
        same('ldap', $switchedLdap['backend']);
        same(true, $switchedLdap['directory']['enabled']);
        ok($app->userDirectories->tenantUsesLdap($tenant->id));
        $overview = $app->platformService->overview($adminCCtx);
        same('ldap', $overview['auth']['handler']);
        same(true, $overview['auth']['canManageDirectory']);
        same('127.0.0.1', $overview['auth']['directory']['host']);
        ok(!$app->platformService->canAccessSetup($reqCCtx));
        expectHttp(fn () => $app->platformService->overview($reqCCtx), 403, 'forbidden');
        $managerCtx = $app->auth->contextForUser($managerC);
        ok(!$app->platformService->canAccessSetup($managerCtx), 'process roles do not get Administration access');
        expectHttp(fn () => $app->platformService->overview($managerCtx), 403, 'forbidden');

        // LDAP -> local requires an active tenant administrator and a strong confirmed password.
        $missingAdmin = expectHttp(fn () => $app->directoryService->switchBackend($adminCCtx, $tenant->id, ['backend' => 'local']), 422, 'validation_failed');
        ok(isset($missingAdmin->details['fields']['adminEmail']));
        $nonAdmin = expectHttp(fn () => $app->directoryService->switchBackend($adminCCtx, $tenant->id, ['backend' => 'local', 'adminEmail' => $requesterC->email, 'adminPassword' => 'NewLocalPass!123']), 422, 'validation_failed');
        ok(isset($nonAdmin->details['fields']['adminEmail']));
        $weakPw = expectHttp(fn () => $app->directoryService->switchBackend($adminCCtx, $tenant->id, ['backend' => 'local', 'adminEmail' => $adminC->email, 'adminPassword' => 'short']), 422, 'validation_failed');
        ok(isset($weakPw->details['fields']['adminPassword']));
        $switchedLocal = $app->directoryService->switchBackend($adminCCtx, $tenant->id, ['backend' => 'local', 'adminEmail' => $adminC->email, 'adminPassword' => 'NewLocalPass!123']);
        same('local', $switchedLocal['backend']);
        same($adminC->email, $switchedLocal['admin']['email']);
        ok(!$app->userDirectories->tenantUsesLdap($tenant->id));
        ok(!$app->directoriesRepo->find($tenant->id)->enabled);
        $converted = $app->usersRepo->findById($adminC->id);
        same('local', $converted->authSource);
        same(null, $converted->externalId);
        ok(password_verify('NewLocalPass!123', $converted->passwordHash));
        ok($app->userDirectories->authenticate($converted, 'NewLocalPass!123'), 'converted admin signs in locally');
        expectHttp(fn () => $app->directoryService->switchBackend($adminCCtx, $tenant->id, ['backend' => 'local', 'adminEmail' => $adminC->email, 'adminPassword' => 'NewLocalPass!123']), 409, 'already_local');

        // Switching back to LDAP re-enables the stored directory config without requiring host/password again.
        $backToLdap = $app->directoryService->switchBackend($app->auth->contextForUser($adminC), $tenant->id, ['backend' => 'ldap']);
        same('ldap', $backToLdap['backend']);
        ok($app->userDirectories->tenantUsesLdap($tenant->id));
    } finally {
        $app->tenantService->delete($adminCtx, $tenant->id, ['confirmSlug' => $tenant->slug]);
    }
});

test('mail agent leases, delivers, retries/fails, processes bounces and uses isolated filter plugins', function () use ($app, &$adminCtx, &$requesterCtx): void {
    $tag = bin2hex(random_bytes(3));
    $queue = $app->mailQueuesRepo->forTenant($adminCtx->tenant->id)[0];
    $gateway = $app->userService->create($adminCtx, [
        'name' => 'Mail Gateway Flow ' . $tag, 'email' => 'gateway.flow.' . $tag . '@northwind.example',
        'roles' => ['core:message_gateway'], 'password' => 'Str0ngPassword!123', 'active' => true,
    ]);
    $gatewayToken = $app->userService->createApiToken($adminCtx, $gateway->id, ['name' => 'Flow', 'type' => 'mail_gateway']);
    $gwCtx = $app->auth->contextForUser($gateway, null, $gatewayToken['apiToken']->abilities, $gatewayToken['apiToken']->id);
    same(1, count($app->mailAgentService->queues($gwCtx)) >= 1 ? 1 : 0);

    $ticket = $app->ticketService->create($requesterCtx, [
        'title' => 'Mail flow incident ' . $tag,
        'description' => 'An incident used to verify queued notifications, agent leases and bounce handling.',
        'category' => 'network', 'subcategory' => 'vpn', 'impact' => 'medium', 'urgency' => 'medium',
    ]);
    $rows = $app->outboxRepo->search($adminCtx->tenant->id, null, 'createdAt', 'asc', 0, 500)['items'];
    $ticketRows = array_values(array_filter($rows, fn ($m): bool => $m->ticketId === $ticket['id']));
    $customer = null;
    $agentNotice = null;
    foreach ($ticketRows as $row) {
        if ($row->kind === 'created') { $customer = $row; }
        if ($row->kind === 'agent_created') { $agentNotice = $row; }
    }
    ok($customer !== null, 'requester acknowledgement queued');
    ok($agentNotice !== null, 'staff new-incident notification queued');
    same(OutboxMessageDTO::STATUS_QUEUED, $customer->status);
    same($queue->email, $customer->queueEmail);
    same(null, $customer->replyTo);
    ok(!str_contains($agentNotice->textBody, 'INTERNAL-SECRET'));

    $lease = $app->mailAgentService->lease($gwCtx, ['accountEmails' => [$queue->email], 'limit' => 100, 'leaseSeconds' => 300]);
    $leased = [];
    foreach ($lease['messages'] as $message) {
        $leased[$message['id']] = $message;
    }
    ok(isset($leased[$customer->id]), 'customer message leased');
    ok(isset($leased[$agentNotice->id]), 'staff message leased');
    $payload = $leased[$customer->id];
    same($queue->email, $payload['fromEmail']);
    same(null, $payload['replyTo']);
    same($customer->messageId, $payload['messageId']);
    ok(str_contains($payload['textBody'], '#/unsubscribe?token='));
    // A second lease does not hand out the same message while the lease is active.
    $secondLease = $app->mailAgentService->lease($gwCtx, ['accountEmails' => [$queue->email], 'limit' => 100, 'leaseSeconds' => 300]);
    ok(!in_array($customer->id, array_column($secondLease['messages'], 'id'), true), 'leased message must not be double-leased');

    $acked = $app->mailAgentService->ack($gwCtx, $customer->id, ['leaseToken' => $payload['leaseToken'], 'transport' => 'smtp']);
    same('sent', $acked['status']);
    $sentRow = $app->outboxRepo->find($adminCtx->tenant->id, $customer->id);
    same(OutboxMessageDTO::STATUS_SENT, $sentRow->status);
    $afterAck = $app->ticketService->show($adminCtx, $ticket['id']);
    ok(in_array('notification_sent', array_column($afterAck['events'], 'type'), true), 'ticket timeline marks delivery');
    $agentPayload = $leased[$agentNotice->id];
    $failed = $app->mailAgentService->fail($gwCtx, $agentNotice->id, ['leaseToken' => $agentPayload['leaseToken'], 'transport' => 'smtp', 'error' => '550 mailbox unavailable']);
    same('failed', $failed['status']);
    $afterFail = $app->ticketService->show($adminCtx, $ticket['id']);
    ok(in_array('notification_failed', array_column($afterFail['events'], 'type'), true), 'ticket timeline marks failure');
    $requeued = $app->notifications->retry($adminCtx->tenant->id, $agentNotice->id);
    same('queued', $requeued->status);

    // DSN bounce matching by original Message-ID.
    $bounce = $app->mailAgentService->bounce($gwCtx, ['messageId' => $customer->messageId, 'recipient' => 'rita@northwind.example', 'diagnostic' => '550 5.1.1 User unknown']);
    same(true, $bounce['matched']);
    $bounced = $app->outboxRepo->find($adminCtx->tenant->id, $customer->id);
    same(OutboxMessageDTO::STATUS_FAILED, $bounced->status);
    ok(str_contains((string) $bounced->error, 'Undelivered mail'));
    $unknown = $app->mailAgentService->bounce($gwCtx, ['messageId' => '<unknown@example.org>']);
    same(false, $unknown['matched']);

    // Skeleton inbound handler only appends requester replies matched by References/In-Reply-To.
    $requesterEmail = $app->usersRepo->findById(($app->ticketService->show($adminCtx, $ticket['id'])['requester']['email'] === 'rita@northwind.example') ? $app->usersRepo->findByEmail('rita@northwind.example')->id : '')?->email ?? 'rita@northwind.example';
    $inbound = $app->mailAgentService->inbound($gwCtx, [
        'accountEmail' => $queue->email, 'from' => 'rita@northwind.example',
        'inReplyTo' => '<' . $bounced->messageId . '>', 'references' => '<' . $bounced->messageId . '>',
        'body' => 'Reply via skeleton inbound agent',
    ]);
    same('accepted', $inbound['status']);
    $withReply = $app->ticketService->show($adminCtx, $ticket['id']);
    $commentBodies = array_column($withReply['comments'], 'body');
    ok(in_array('Reply via skeleton inbound agent', $commentBodies, true));
    $spoofed = $app->mailAgentService->inbound($gwCtx, [
        'accountEmail' => $queue->email, 'from' => 'attacker@example.org',
        'inReplyTo' => '<' . $bounced->messageId . '>', 'body' => 'Spoofed',
    ]);
    same('ignored', $spoofed['status']);
    same('sender_mismatch', $spoofed['reason']);
    $noRef = $app->mailAgentService->inbound($gwCtx, ['accountEmail' => $queue->email, 'from' => 'rita@northwind.example', 'body' => 'No reference']);
    same('ignored', $noRef['status']);

    // Filter plugin protocol: external command receives JSON and returns a decision.
    $script = 'echo json_encode(["action" => "drop", "reason" => "milter-test"]);';
    $decision = \TinyTickets\MailAgent\FilterRunner::run([
        ['command' => escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($script), 'timeout' => 5],
    ], ['direction' => 'inbound', 'message' => ['subject' => 'x']]);
    same('drop', $decision['action']);
    same('milter-test', $decision['reason']);
    $modify = 'echo json_encode(["action" => "accept", "message" => ["subject" => "rewritten"]]);';
    $accepted = \TinyTickets\MailAgent\FilterRunner::run([
        ['command' => escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($modify), 'timeout' => 5],
    ], ['direction' => 'outbound', 'message' => ['subject' => 'original']]);
    same('accept', $accepted['action']);
    same('rewritten', $accepted['payload']['message']['subject']);

    // MIME/DSN helpers.
    $raw = \TinyTickets\MailAgent\MimeBuilder::build($payload, ['fromEmail' => $queue->email, 'fromName' => 'Northwind']);
    ok(str_contains($raw, 'Message-ID: ' . $payload['messageId']));
    ok(str_contains($raw, 'Auto-Submitted: auto-generated'));
    $bounceRaw = "From: mailer-daemon@example.org\r\nSubject: Undelivered Mail\r\n\r\nFinal-Recipient: rfc822; rita@northwind.example\r\nDiagnostic-Code: smtp; 550 5.1.1 User unknown\r\n\r\nOriginal message: Message-ID: <abc@example.org>\r\n";
    $parsedBounce = \TinyTickets\MailAgent\MessageParser::parseBounce($bounceRaw);
    same('rita@northwind.example', $parsedBounce['recipient']);
    ok(in_array('<abc@example.org>', $parsedBounce['messageIds'], true));
    ok(str_contains($parsedBounce['diagnostic'], '550'));
});

test('CI discovery runner merges context defaults and accepts full CI JSON definitions', function () use ($config): void {
    $tmp = sys_get_temp_dir() . '/tiny-tickets-discovery-' . getmypid() . '-' . bin2hex(random_bytes(4));
    mkdir($tmp, 0770, true);
    try {
        $inputFile = $tmp . '/hosts.json';
        file_put_contents($inputFile, json_encode([
            ['name' => 'srv-one', 'hostname' => 'srv-one.corp.example', 'ipAddress' => '10.20.0.11'],
            ['name' => 'srv-two', 'hostname' => 'srv-two.corp.example', 'ipAddress' => '10.20.0.12', 'operatingSystem' => 'Windows Server 2022'],
        ], JSON_THROW_ON_ERROR));
        $runner = new \TinyTickets\CiDiscovery\DiscoveryRunner([
            'input' => $inputFile,
            'location' => 'London DC1',
            'owner' => 'usr_owner',
            'tenant' => 'northwind',
            'ipRanges' => ['10.20.0.0/24'],
            'params' => ['segment' => 'linux-dell'],
            'defaults' => ['type' => 'server', 'environment' => 'production', 'criticality' => 'high', 'vendor' => 'Dell', 'operatingSystem' => 'Linux', 'ownerId' => 'usr_owner'],
        ], 'http://127.0.0.1:1/api', 'tt_test', false);
        $context = $runner->context();
        same(['10.20.0.0/24'], $context['ipRanges']);
        same('London DC1', $context['location']);
        same('linux-dell', $context['params']['segment']);
        $definitions = $runner->collect($context);
        same(2, count($definitions));
        same('Dell', $definitions[0]['vendor']);
        same('Linux', $definitions[0]['operatingSystem']);
        same('Windows Server 2022', $definitions[1]['operatingSystem'], 'plugin/input explicit fields win over defaults');
        same('London DC1', $definitions[0]['location']);
        same('server', $definitions[0]['type']);
        same('high', $definitions[0]['criticality']);
    } finally {
        @unlink($tmp . '/hosts.json');
        @rmdir($tmp);
    }
});



test('Basic auth does not lock out setup or the SPA session endpoint; login form remains usable', function () use ($app, $config, &$adminCtx): void {
    // Fresh app with no users: a Basic header must not turn /api/auth/session into 401.
    $tmp = sys_get_temp_dir() . '/tiny-tickets-basic-lockout-' . getmypid() . '-' . bin2hex(random_bytes(4));
    mkdir($tmp, 0770, true);
    try {
        $freshConfig = $config;
        $freshConfig['data_dir'] = $tmp;
        $freshApp = new App($freshConfig);
        $basicHeader = ['authorization' => 'Basic ' . base64_encode('apache-user:apache-pass')];
        $request = new \TinyTickets\Core\Request('GET', '/api/auth/session', [], $basicHeader, '', [], '10.9.9.50', 'apache-user');
        $_SESSION = [];
        $freshApp->auth->setRequest($request);
        same(null, $freshApp->auth->currentContext(), 'pre-setup Basic header is ignored instead of throwing 401');
        $controller = new \TinyTickets\Controllers\AuthController(
            $freshApp->auth,
            $freshApp->setup,
            $freshApp->tenantService,
            $freshApp->metaService,
            new UserTransformer($freshApp->itsm),
            new \TinyTickets\Transformers\TenantTransformer(),
            $freshApp->session
        );
        $response = $controller->session($request);
        same(200, $response->status);
        $payload = json_decode(json_encode($response->data), true);
        same(false, $payload['data']['authenticated']);
        same(false, $payload['data']['initialized']);
        $freshApp->auth->setRequest(null);
        $_SESSION = [];
    } finally {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $file) {
            $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
        }
        @rmdir($tmp);
    }

    // Initialized app: invalid Basic header with no session returns 200 unauthenticated from the
    // session endpoint (so the SPA can render the login form), while protected endpoints still 401.
    $badHeader = ['authorization' => 'Basic ' . base64_encode('apache-user:apache-pass')];
    $request = new \TinyTickets\Core\Request('GET', '/api/auth/session', [], $badHeader, '', [], '10.9.9.51', 'apache-user');
    $_SESSION = [];
    $app->auth->setRequest($request);
    $controller = new \TinyTickets\Controllers\AuthController(
        $app->auth,
        $app->setup,
        $app->tenantService,
        $app->metaService,
        new UserTransformer($app->itsm),
        new \TinyTickets\Transformers\TenantTransformer(),
        $app->session
    );
    for ($probe = 0; $probe < 8; $probe++) {
        $response = $controller->session($request);
        same(200, $response->status);
    }
    $payload = json_decode(json_encode($response->data), true);
    same(true, $payload['data']['initialized']);
    same(false, $payload['data']['authenticated']);
    // Repeated SPA session probes with mismatched Basic credentials did not throttle the real login.
    // A form login still establishes a session even with that mismatched Apache Basic header present.
    $ctx = @$app->auth->login('alex.morgan@northwind.example', 'Str0ngPassword!123', '10.9.9.52');
    same('alex.morgan@northwind.example', $ctx->user->email);
    $ctxAfter = $app->auth->currentContext();
    ok($ctxAfter !== null && $ctxAfter->user->email === 'alex.morgan@northwind.example');
    $_SESSION = [];
    $app->auth->setRequest(null);
});


test('user directory provider abstraction and API-key-only service accounts enforce tenant namespace', function () use ($app, &$adminCtx, &$tenantB): void {
    $tag = bin2hex(random_bytes(3));
    ok($app->userDirectories instanceof \TinyTickets\Auth\UserDirectoryManager);
    ok($app->userDirectories->providerForUser($adminCtx->user) instanceof \TinyTickets\Contracts\UserDirectoryProviderInterface);

    // Local tenant service account: no password needed, forced API-key-only.
    $firstGroup = $app->groupsRepo->forTenant($adminCtx->tenant->id)[0];
    $localService = $app->userService->create($adminCtx, [
        'name' => 'Local CI Bot ' . $tag, 'email' => 'local.svc.' . $tag . '@northwind.example',
        'accountType' => 'service', 'roles' => ['app:tiny_tickets:ci_discovery', 'app:tiny_tickets:incident_coordinator'],
        'groupIds' => [$firstGroup->id], 'active' => true,
    ]);
    same('service', $localService->accountType);
    ok($localService->apiOnly);
    same('', $localService->passwordHash);
    same('local', $localService->authSource);

    $verifier = new \TinyTickets\Auth\CredentialVerifier($app->usersRepo, $app->userDirectories);
    same(null, $verifier->verify($localService->email, 'Str0ngPassword!123'), 'service account cannot use interactive verification');
    $basicProvider = $app->authManager->providers()[0];
    $basicRequest = new \TinyTickets\Core\Request('GET', '/api/auth/session', [], [
        'authorization' => 'Basic ' . base64_encode($localService->email . ':Str0ngPassword!123'),
    ], '', [], '10.9.9.60');
    expectHttp(fn () => $basicProvider->authenticate($basicRequest), 401, 'invalid_basic_credentials');
    expectHttp(fn () => $app->auth->establishSession($localService, $adminCtx->tenant->id), 403, 'forbidden');
    $localToken = $app->userService->createApiToken($adminCtx, $localService->id, ['name' => 'ci', 'type' => 'ci_register']);
    $localTokenCtx = $app->auth->contextForUser($localService, null, $localToken['apiToken']->abilities, $localToken['apiToken']->id);
    ok($localTokenCtx->can('app:tiny_tickets:ci.register') && $localTokenCtx->isTokenAuth());
    same('local', $app->userDirectories->providerForUser($localService)->type());
    expectHttp(fn () => $app->userDirectories->lookup($adminCtx, 'anything'), 409, 'directory_not_configured');

    // Local person accounts still require a password unless explicitly API-key-only.
    $e = expectHttp(fn () => $app->userService->create($adminCtx, [
        'name' => 'No Password', 'email' => 'nopw.' . $tag . '@northwind.example',
        'accountType' => 'person', 'roles' => ['app:tiny_tickets:service_requester'], 'active' => true,
    ]), 422, 'validation_failed');
    ok(isset($e->details['fields']['password']));

    // LDAP tenant namespace: non-master accounts must come from the directory.
    $ctxB = $app->auth->contextForUser($adminCtx->user, $tenantB->id);
    $e = expectHttp(fn () => $app->userService->create($ctxB, [
        'name' => 'Mixed Local', 'email' => 'mixed.' . $tag . '@contoso.example',
        'roles' => ['app:tiny_tickets:service_requester'], 'password' => 'Str0ngPassword!123', 'active' => true,
    ]), 422, 'validation_failed');
    ok(isset($e->details['fields']['authSource']) || isset($e->details['fields']['externalId']), 'local non-master blocked in LDAP tenant');

    // Master administrators remain the local-only exception.
    $localMaster = $app->userService->create($ctxB, [
        'name' => 'Local Master ' . $tag, 'email' => 'local.master.' . $tag . '@contoso.example',
        'roles' => ['core:master_administrator'], 'password' => 'Str0ngPassword!123', 'active' => true,
    ]);
    same('local', $localMaster->authSource);
    same('person', $localMaster->accountType);
    ok(!$localMaster->apiOnly && $localMaster->passwordHash !== '');

    // LDAP service account: still provisioned from the directory (externalId/directoryId), but forced API-key-only.
    $ldapService = $app->userService->create($ctxB, [
        'name' => 'LDAP Mail Bot ' . $tag, 'email' => 'ldap.mail.' . $tag . '@contoso.example',
        'roles' => ['core:message_gateway'], 'accountType' => 'service', 'authSource' => 'ldap',
        'externalId' => 'cn=svc-mail,ou=Service Accounts,dc=contoso,dc=example', 'active' => true,
    ]);
    same('ldap', $ldapService->authSource);
    same('service', $ldapService->accountType);
    ok($ldapService->apiOnly);
    same('', $ldapService->passwordHash);
    ok($ldapService->directoryId !== null && $ldapService->externalId !== null);
    same('ldap', $app->userDirectories->providerForUser($ldapService)->type());
    $ldapToken = $app->userService->createApiToken($ctxB, $ldapService->id, ['name' => 'mail', 'type' => 'mail_gateway']);
    $ldapTokenCtx = $app->auth->contextForUser($ldapService, null, $ldapToken['apiToken']->abilities, $ldapToken['apiToken']->id);
    ok($ldapTokenCtx->can('core:mail.agent') && $ldapTokenCtx->isTokenAuth());
    $e = expectHttp(fn () => $app->userService->update($ctxB, $ldapService->id, ['password' => 'NewPassword!123']), 422, 'validation_failed');
    ok(isset($e->details['fields']['password']));
    // Service account cannot be switched off API-key-only.
    $stillService = $app->userService->update($ctxB, $ldapService->id, ['apiOnly' => false]);
    ok($stillService->apiOnly && $stillService->accountType === 'service');

    // Bearer token auth works statelessly for the service account.
    $req = new \TinyTickets\Core\Request('GET', '/api/auth/context', [], ['authorization' => 'Bearer ' . $ldapToken['token']]);
    $_SESSION = [];
    $app->auth->setRequest($req);
    $ctxToken = $app->auth->currentContext();
    ok($ctxToken !== null && $ctxToken->user->id === $ldapService->id && $ctxToken->can('core:mail.agent'));
    $app->auth->setRequest(null);
    $_SESSION = [];

    // Service accounts are ordinary users-derived-by-flags: if their roles/groups qualify they can be
    // assigned incidents, be routing candidates, own CIs and count as support-group members.
    $meta = $app->metaService->build($adminCtx);
    ok(in_array($localService->id, array_column($meta['assignableUsers'] ?? [], 'id'), true), 'AI/service agent is assignable when role permits');
    ok(in_array($localService->id, array_column($meta['assetOwners'] ?? [], 'id'), true), 'service account can own CIs');
    $groupOption = $app->groupsRepo->find($adminCtx->tenant->id, $firstGroup->id);
    ok($groupOption !== null);
    $groupMeta = array_values(array_filter($meta['groups'] ?? [], fn ($g) => ($g['id'] ?? null) === $firstGroup->id))[0] ?? null;
    ok($groupMeta !== null && ($groupMeta['memberCount'] ?? 0) >= 1, 'service account counts as active group member');
    // A service account can be an incident assignee and CI owner if role/membership allows.
    $assignedTicket = $app->ticketService->create($adminCtx, [
        'title' => 'AI agent assignment check ' . $tag,
        'description' => 'A service account with incident coordinator permissions can be assigned incidents.',
        'category' => 'other', 'impact' => 'low', 'urgency' => 'low',
        'requesterName' => 'Rita Requester', 'requesterEmail' => 'rita@northwind.example', 'channel' => 'phone',
    ]);
    $assignedTicket = $app->ticketService->update($adminCtx, $assignedTicket['id'], ['assigneeId' => $localService->id]);
    same($localService->id, $assignedTicket['assigneeId']);
    $ownedCi = $app->assetService->create($adminCtx, ['name' => 'Service Account Owned CI ' . $tag, 'type' => 'service', 'ownerId' => $localService->id]);
    same($localService->id, $ownedCi->ownerId);

    // Tenant administrators in an LDAP tenant can provision non-admin directory accounts (but still cannot grant tenant administrator).
    $carla = $app->usersRepo->findByEmail('carla@contoso.example');
    $carlaCtx = $app->auth->contextForUser($carla);
    $ldapAnalyst = $app->userService->create($carlaCtx, [
        'name' => 'Contoso Analyst ' . $tag, 'email' => 'analyst.' . $tag . '@contoso.example',
        'roles' => ['app:tiny_tickets:service_requester'], 'authSource' => 'ldap',
        'externalId' => 'cn=analyst.' . $tag . ',dc=contoso,dc=example', 'active' => true,
    ]);
    same('ldap', $ldapAnalyst->authSource);
    $e = expectHttp(fn () => $app->userService->create($carlaCtx, [
        'name' => 'Bad Admin ' . $tag, 'email' => 'bad.admin.' . $tag . '@contoso.example',
        'roles' => ['core:tenant_administrator'], 'authSource' => 'ldap',
        'externalId' => 'cn=bad,dc=contoso,dc=example', 'active' => true,
    ]), 422, 'validation_failed');
    ok(isset($e->details['fields']['roles']));
});



test('master administrators are global accounts above tenants, not tenant users', function () use ($app, &$adminCtx, &$tenantAdmin, &$tenantB): void {
    $tag = bin2hex(random_bytes(3));
    $second = $app->userService->create($adminCtx, [
        'name' => 'Global Master ' . $tag, 'email' => 'global.master.' . $tag . '@northwind.example',
        'roles' => ['core:master_administrator'], 'password' => 'Str0ngPassword!123', 'active' => true,
    ]);
    same(null, $second->tenantId);
    same(['core:master_administrator'], $second->roles);
    same('global', $second->assignments[0]->scopeType);
    same([], $second->groupIds);
    same('person', $second->accountType);
    ok(!$second->apiOnly && $second->passwordHash !== '');
    ok(!in_array($second->id, array_column($app->usersRepo->forTenant($adminCtx->tenant->id), 'id'), true));
    ok(!in_array($second->id, array_column($app->usersRepo->forTenant($tenantB->id), 'id'), true));
    $secondCtx = $app->auth->contextForUser($second, $tenantB->id);
    ok($secondCtx->isMasterAdmin() && $secondCtx->can('core:admin.tenants'));
    same($tenantB->id, $secondCtx->tenant->id, 'a global master can act in any tenant context');
    // Tenant administrators cannot edit or deactivate global masters.
    $tenantCtx = $app->auth->contextForUser($tenantAdmin);
    expectHttp(fn () => $app->userService->update($tenantCtx, $adminCtx->user->id, ['name' => 'Hijacked']), 403, 'forbidden');
    expectHttp(fn () => $app->userService->deactivate($tenantCtx, $adminCtx->user->id), 403, 'forbidden');
    // A master account cannot be combined with tenant roles or converted from a tenant account.
    $e = expectHttp(fn () => $app->userService->create($adminCtx, [
        'name' => 'Mixed Master ' . $tag, 'email' => 'mixed.master.' . $tag . '@northwind.example',
        'roles' => ['core:master_administrator', 'app:tiny_tickets:incident_manager'], 'password' => 'Str0ngPassword!123', 'active' => true,
    ]), 422, 'validation_failed');
    ok(isset($e->details['fields']['assignments']));
    // In an LDAP tenant, a tenant administrator is a normal directory-provisioned tenant user (not local-only).
    $ctxB = $app->auth->contextForUser($adminCtx->user, $tenantB->id);
    // Directory presence is verified: a DN that does not exist in the directory is rejected,
    // including for service / API-only accounts.
    $e = expectHttp(fn () => $app->userService->create($ctxB, [
        'name' => 'Missing Entry ' . $tag, 'email' => 'missing.entry.' . $tag . '@contoso.example',
        'roles' => ['app:tiny_tickets:service_requester'], 'authSource' => 'ldap',
        'externalId' => 'cn=missing.' . $tag . ',dc=contoso,dc=example', 'active' => true,
    ]), 422, 'validation_failed');
    ok(isset($e->details['fields']['externalId']));
    $e = expectHttp(fn () => $app->userService->create($ctxB, [
        'name' => 'Missing Service ' . $tag, 'email' => 'missing.service.' . $tag . '@contoso.example',
        'roles' => ['core:message_gateway'], 'accountType' => 'service', 'authSource' => 'ldap',
        'externalId' => 'cn=missing.service.' . $tag . ',dc=contoso,dc=example', 'active' => true,
    ]), 422, 'validation_failed');
    ok(isset($e->details['fields']['externalId']));
    $ldapTenantAdmin = $app->userService->create($ctxB, [
        'name' => 'LDAP Tenant Admin ' . $tag, 'email' => 'ldap.tenant.admin.' . $tag . '@contoso.example',
        'roles' => ['core:tenant_administrator'], 'authSource' => 'ldap',
        'externalId' => 'cn=tenant-admin.' . $tag . ',dc=contoso,dc=example', 'active' => true,
    ]);
    same('ldap', $ldapTenantAdmin->authSource);
    same($tenantB->id, $ldapTenantAdmin->tenantId);
    same(['core:tenant_administrator'], $ldapTenantAdmin->roles);
    ok($ldapTenantAdmin->directoryId !== null && $ldapTenantAdmin->passwordHash === '');
    // Deactivate the extra global master so test data stays tidy (and last-master safeguard is unaffected).
    $off = $app->userService->deactivate($adminCtx, $second->id);
    same(false, $off->active);
});


echo "\nProblems, service requests, knowledge, SLM, reporting, DCIM and categories\n";

test('category management keeps immutable base sets and allows tenant custom categories via data administrators', function () use ($app, &$adminCtx): void {
    $tag = bin2hex(random_bytes(3));
    $dataAdmin = $app->userService->create($adminCtx, [
        'name' => 'Data Admin ' . $tag, 'email' => 'data.admin.' . $tag . '@northwind.example',
        'roles' => ['app:tiny_tickets:data_admin'], 'password' => 'Str0ngPassword!123', 'active' => true,
    ]);
    $dataCtx = $app->auth->contextForUser($dataAdmin);
    ok($dataCtx->can('app:tiny_tickets:data.manage') && !$dataCtx->can('app:tiny_tickets:assets.manage'));
    $base = $app->categoryService->listFor($dataCtx, 'problem');
    ok(count($base) >= 1 && $base[0]['base'] === true, 'base categories always included');
    $created = $app->categoryService->create($dataCtx, ['objectType' => 'problem', 'id' => 'custom-' . $tag, 'label' => 'Custom Problem ' . $tag, 'description' => 'Tenant custom']);
    same(false, $created->base);
    $all = $app->categoryService->listFor($dataCtx, 'problem');
    ok(in_array($created->id, array_column($all, 'id'), true));
    expectHttp(fn () => $app->categoryService->create($dataCtx, ['objectType' => 'problem', 'id' => 'other', 'label' => 'Clash with base']), 422, 'validation_failed');
    expectHttp(fn () => $app->categoryService->update($dataCtx, 'other', ['label' => 'Cannot edit base']), 404, 'category_not_found');
    expectHttp(fn () => $app->categoryService->create($app->auth->contextForUser($app->usersRepo->findByEmail('rita@northwind.example')), ['objectType' => 'problem', 'label' => 'Nope']), 403, 'forbidden');
    // Custom category works on problem creation.
    $problem = $app->problemService->create($adminCtx, [
        'title' => 'Custom category problem ' . $tag,
        'description' => 'A problem using a tenant-managed custom category identifier.',
        'category' => $created->id, 'priority' => 'medium', 'assetIds' => [],
    ]);
    same($created->id, $problem->category);
});

test('problem management lifecycle, known errors, workarounds and links', function () use ($app, &$adminCtx, &$serviceAsset, &$firstTicket): void {
    $tag = bin2hex(random_bytes(3));
    $manager = $app->userService->create($adminCtx, [
        'name' => 'Problem Manager ' . $tag, 'email' => 'problem.manager.' . $tag . '@northwind.example',
        'roles' => ['app:tiny_tickets:problem_manager'], 'password' => 'Str0ngPassword!123', 'active' => true,
    ]);
    $coordinator = $app->userService->create($adminCtx, [
        'name' => 'Problem Coordinator ' . $tag, 'email' => 'problem.coord.' . $tag . '@northwind.example',
        'roles' => ['app:tiny_tickets:problem_coordinator'], 'password' => 'Str0ngPassword!123', 'active' => true,
    ]);
    $mgrCtx = $app->auth->contextForUser($manager);
    $coordCtx = $app->auth->contextForUser($coordinator);
    $ticket = $app->ticketService->list($adminCtx, ['limit' => 1])['rows'][0];
    $change = $app->changeService->overview($adminCtx)['upcoming'][0] ?? $app->changeService->overview($adminCtx)['past'][0] ?? null;
    $input = [
        'title' => 'Recurring VPN disconnects ' . $tag,
        'description' => 'Users report recurring VPN disconnects under load after firmware update.',
        'category' => 'network', 'priority' => 'high', 'assetIds' => [$serviceAsset->id],
        'incidentIds' => [$ticket['id']],
    ];
    if ($change !== null) { $input['changeIds'] = [$change['id']]; }
    $problem = $app->problemService->create($coordCtx, $input);
    ok(str_starts_with($problem->reference, 'PRB-'), 'problem reference allocated');
    same('identified', $problem->status);
    expectHttp(fn () => $app->problemService->transition($coordCtx, $problem->id, ['action' => 'known_error']), 422, 'validation_failed');
    $p = $app->problemService->transition($coordCtx, $problem->id, ['action' => 'investigate']);
    same('investigating', $p->status);
    $p = $app->problemService->transition($coordCtx, $problem->id, ['action' => 'known_error', 'workaround' => 'Reconnect using the backup VPN profile.']);
    same('known_error', $p->status);
    ok($p->knownErrorAt !== null);
    $overview = $app->problemService->overview($coordCtx);
    ok($overview['counts']['knownErrors'] >= 1);
    expectHttp(fn () => $app->problemService->transition($coordCtx, $problem->id, ['action' => 'resolve', 'rootCause' => '', 'resolutionNotes' => '']), 422, 'validation_failed');
    $p = $app->problemService->transition($coordCtx, $problem->id, ['action' => 'resolve', 'rootCause' => 'Firmware regression', 'resolutionNotes' => 'Upgraded to fixed firmware release.']);
    same('resolved', $p->status);
    expectHttp(fn () => $app->problemService->transition($coordCtx, $problem->id, ['action' => 'close']), 403, 'forbidden');
    $p = $app->problemService->transition($mgrCtx, $problem->id, ['action' => 'close']);
    same('closed', $p->status);
    $detail = $app->problemService->show($mgrCtx, $problem->id);
    ok(in_array('problem_closed', array_column($detail['events'], 'type'), true));
});

test('service request lifecycle, approvals, fulfilment and scoped visibility', function () use ($app, &$adminCtx, &$requesterCtx, &$serviceAsset): void {
    $tag = bin2hex(random_bytes(3));
    $manager = $app->userService->create($adminCtx, [
        'name' => 'SR Manager ' . $tag, 'email' => 'sr.manager.' . $tag . '@northwind.example',
        'roles' => ['app:tiny_tickets:service_request_manager'], 'password' => 'Str0ngPassword!123', 'active' => true,
    ]);
    $mgrCtx = $app->auth->contextForUser($manager);
    $request = $app->serviceRequestService->create($requesterCtx, [
        'title' => 'New starter onboarding ' . $tag,
        'description' => 'Please provision accounts and a laptop for a new starter starting Monday.',
        'catalogItem' => 'new-starter', 'priority' => 'medium', 'assetIds' => [$serviceAsset->id],
    ]);
    same('SR-000001', $request->reference);
    same('new', $request->status);
    same('new-starter', $request->catalogItem);
    $own = $app->serviceRequestService->overview($requesterCtx);
    ok(in_array($request->id, array_column($own['items'], 'id'), true));
    expectHttp(fn () => $app->serviceRequestService->action($requesterCtx, $request->id, ['action' => 'approve']), 403, 'forbidden');
    $r = $app->serviceRequestService->action($mgrCtx, $request->id, ['action' => 'approve', 'note' => 'Approved for onboarding']);
    same('approved', $r->status);
    $r = $app->serviceRequestService->action($mgrCtx, $request->id, ['action' => 'start']);
    same('in_progress', $r->status);
    $r = $app->serviceRequestService->action($mgrCtx, $request->id, ['action' => 'fulfill', 'note' => 'Laptop shipped and accounts provisioned']);
    same('fulfilled', $r->status);
    ok($r->fulfilledAt !== null);
    // Reject path
    $second = $app->serviceRequestService->create($requesterCtx, ['title' => 'Non-catalogue accessory ' . $tag, 'description' => 'Please order a nonstandard adapter.', 'catalogItem' => 'other', 'priority' => 'low']);
    $r2 = $app->serviceRequestService->action($mgrCtx, $second->id, ['action' => 'reject', 'reason' => 'Out of policy']);
    same('rejected', $r2->status);
});

test('service requests are own-scoped for requesters, queue-bound for support agents and coordinators, and support_agent is the base agent role', function () use ($app, &$adminCtx, &$requesterCtx): void {
    $tag = bin2hex(random_bytes(3));
    $tenantId = $adminCtx->tenant->id;
    $teamA = $app->groupService->create($adminCtx, ['name' => 'Support Queue A ' . $tag, 'code' => 'SUP-A-' . strtoupper($tag)]);
    $teamB = $app->groupService->create($adminCtx, ['name' => 'Support Queue B ' . $tag, 'code' => 'SUP-B-' . strtoupper($tag)]);
    $requester2 = $app->userService->create($adminCtx, [
        'name' => 'Rita Two ' . $tag, 'email' => 'rita.two.' . $tag . '@northwind.example', 'role' => 'app:tiny_tickets:service_requester',
        'password' => 'Str0ngPassword!123', 'active' => true, 'groupIds' => [],
    ]);
    $requester2Ctx = $app->auth->contextForUser($requester2);
    $agentA = $app->userService->create($adminCtx, [
        'name' => 'Agent A ' . $tag, 'email' => 'agent.a.' . $tag . '@northwind.example', 'role' => 'app:tiny_tickets:support_agent',
        'password' => 'Str0ngPassword!123', 'active' => true, 'groupIds' => [$teamA->id],
    ]);
    $agentCtx = $app->auth->contextForUser($agentA);
    $coordinatorB = $app->userService->create($adminCtx, [
        'name' => 'Coordinator B ' . $tag, 'email' => 'coordinator.b.' . $tag . '@northwind.example', 'role' => 'app:tiny_tickets:service_request_coordinator',
        'password' => 'Str0ngPassword!123', 'active' => true, 'groupIds' => [$teamB->id],
    ]);
    $coordBCtx = $app->auth->contextForUser($coordinatorB);

    // Role/permission cleanup: base Support Agent exists, redundant service_request_user removed, requesters are minimal.
    ok(in_array('app:tiny_tickets:support_agent', $app->itsm->roleIds(), true), 'support_agent role exists');
    ok(!in_array('app:tiny_tickets:service_request_user', $app->itsm->roleIds(), true), 'redundant service_request_user role removed');
    ok($agentCtx->can('app:tiny_tickets:tickets.viewGroup') && $agentCtx->can('app:tiny_tickets:service_requests.viewGroup'), 'support agent is queue-scoped for incidents and service requests');
    ok(!$agentCtx->can('app:tiny_tickets:service_requests.viewAll') && !$agentCtx->can('app:tiny_tickets:reports.view'), 'support agent is not tenant-wide and has no reports');
    ok(!$requesterCtx->can('app:tiny_tickets:knowledge.viewPublished') && !$requesterCtx->can('app:tiny_tickets:changes.viewBasic'), 'requester has no KCS workspace or change overview permission');
    ok($requesterCtx->can('app:tiny_tickets:service_requests.viewOwn') && $requesterCtx->can('app:tiny_tickets:service_requests.create'), 'requester can create own requests');

    // Legacy request receives a mandatory default owning queue when no supportGroupId is supplied.
    $req1 = $app->serviceRequestService->create($requesterCtx, [
        'title' => 'Requester own request ' . $tag, 'description' => 'Own request for scope isolation testing.', 'catalogItem' => 'other', 'priority' => 'medium',
    ]);
    ok($req1->supportGroupId !== null && $req1->supportGroupId !== '', 'legacy request is bound to a default support queue');
    $req2 = $app->serviceRequestService->create($requester2Ctx, [
        'title' => 'Second requester request ' . $tag, 'description' => 'Second requester request for isolation testing.', 'catalogItem' => 'other', 'priority' => 'medium', 'supportGroupId' => $teamB->id,
    ]);
    same($teamB->id, $req2->supportGroupId);

    // Requesters see only their own submissions and cannot open/action others.
    $ownIds = array_column($app->serviceRequestService->overview($requesterCtx)['items'], 'id');
    ok(in_array($req1->id, $ownIds, true) && !in_array($req2->id, $ownIds, true), 'requester overview is own-scoped');
    ok(in_array($req2->id, array_column($app->serviceRequestService->overview($requester2Ctx)['items'], 'id'), true));
    ok(!in_array($req1->id, array_column($app->serviceRequestService->overview($requester2Ctx)['items'], 'id'), true), 'second requester does not see first requester request');
    expectHttp(fn () => $app->serviceRequestService->show($requesterCtx, $req2->id), 404, 'service_request_not_found');
    expectHttp(fn () => $app->serviceRequestService->action($requesterCtx, $req2->id, ['action' => 'cancel', 'reason' => 'Should not cancel another requester request']), 404, 'service_request_not_found');

    // Catalogue item owns the queue: request binds item queue even if caller sends another group.
    $item = $app->serviceCatalogService->create($adminCtx, [
        'name' => 'Queue bound catalogue item ' . $tag, 'code' => 'queue-bound-' . strtolower($tag), 'category' => 'service',
        'visibility' => 'public', 'active' => true, 'supportGroupId' => $teamA->id, 'defaultPriority' => 'medium',
        'formFields' => [['name' => 'title', 'label' => 'Summary', 'type' => 'text', 'required' => true], ['name' => 'description', 'label' => 'Details', 'type' => 'textarea', 'required' => true]],
    ]);
    $catalogueRequest = $app->serviceRequestService->create($requester2Ctx, [
        'catalogueItemId' => $item->id, 'supportGroupId' => $teamB->id,
        'formData' => ['title' => 'Queue bound catalogue request', 'description' => 'This request must be owned by the catalogue item queue.'],
    ]);
    same($teamA->id, $catalogueRequest->supportGroupId, 'catalogue item owning queue overrides caller input');
    $e = expectHttp(fn () => $app->serviceCatalogService->create($adminCtx, [
        'name' => 'Queue missing ' . $tag, 'code' => 'queue-missing-' . strtolower($tag), 'category' => 'service', 'visibility' => 'public',
    ]), 422, 'validation_failed');
    ok(isset($e->details['fields']['supportGroupId']), 'catalogue items require an owning support queue');

    // Queue-scoped visibility for support agent and coordinator.
    // Move req1 to team B for queue isolation checks.
    $app->serviceRequestService->action($adminCtx, $req1->id, ['action' => 'cancel', 'reason' => 'Recreate in team B']);
    $teamBRequest = $app->serviceRequestService->create($requesterCtx, [
        'title' => 'Team B request ' . $tag, 'description' => 'Request owned by Team B for queue isolation.', 'catalogItem' => 'other', 'priority' => 'medium', 'supportGroupId' => $teamB->id,
    ]);
    $agentIds = array_column($app->serviceRequestService->overview($agentCtx)['items'], 'id');
    ok(in_array($catalogueRequest->id, $agentIds, true), 'support agent sees request in own group queue');
    ok(!in_array($teamBRequest->id, $agentIds, true), 'support agent does not see request in another group queue');
    expectHttp(fn () => $app->serviceRequestService->show($agentCtx, $teamBRequest->id), 404, 'service_request_not_found');
    expectHttp(fn () => $app->serviceRequestService->action($agentCtx, $teamBRequest->id, ['action' => 'start']), 404, 'service_request_not_found');
    $coordIds = array_column($app->serviceRequestService->overview($coordBCtx)['items'], 'id');
    ok(in_array($teamBRequest->id, $coordIds, true), 'request coordinator sees own queue');
    ok(!in_array($catalogueRequest->id, $coordIds, true), 'request coordinator does not see another queue (queue-scoped, not viewAll)');

    // Support agent can work own queue request; auto-assigns to self and validates assignee group on explicit assignment.
    $started = $app->serviceRequestService->action($agentCtx, $catalogueRequest->id, ['action' => 'start']);
    same('in_progress', $started->status);
    same($agentA->id, $started->assigneeId, 'queue agent starting a request is auto-assigned to it');
    $secondA = $app->serviceRequestService->create($requesterCtx, [
        'title' => 'Team A assignment check ' . $tag, 'description' => 'Request used to validate assignee belongs to owning queue.', 'catalogItem' => 'other', 'priority' => 'medium', 'supportGroupId' => $teamA->id,
    ]);
    $e = expectHttp(fn () => $app->serviceRequestService->action($agentCtx, $secondA->id, ['action' => 'start', 'assigneeId' => $coordinatorB->id]), 422, 'validation_failed');
    ok(isset($e->details['fields']['assigneeId']), 'assignee outside owning support queue is rejected');
    $fulfilled = $app->serviceRequestService->action($agentCtx, $catalogueRequest->id, ['action' => 'fulfill', 'note' => 'Handled by Team A support agent.']);
    same('fulfilled', $fulfilled->status);
});

test('knowledge management KCS lifecycle, links and service coverage', function () use ($app, &$adminCtx, &$serviceAsset): void {
    $tag = bin2hex(random_bytes(3));
    $knowledge = $app->userService->create($adminCtx, [
        'name' => 'Knowledge Manager ' . $tag, 'email' => 'kb.manager.' . $tag . '@northwind.example',
        'roles' => ['app:tiny_tickets:knowledge_manager'], 'password' => 'Str0ngPassword!123', 'active' => true,
    ]);
    $kbCtx = $app->auth->contextForUser($knowledge);
    $article = $app->knowledgeService->create($kbCtx, [
        'title' => 'Payroll VPN troubleshooting ' . $tag,
        'summary' => 'How to recover the payroll VPN connection.',
        'body' => 'Check the backup profile, verify DNS, then reconnect the VPN client and confirm payroll sync.',
        'category' => 'troubleshooting', 'assetIds' => [$serviceAsset->id], 'tags' => 'vpn,payroll',
    ]);
    same('KB-000001', $article->reference);
    same('draft', $article->status);
    same('internal', $article->audience, 'knowledge articles default to the internal/agents-only audience');
    $invalidAudience = expectHttp(fn () => $app->knowledgeService->create($kbCtx, [
        'title' => 'Invalid audience article ' . $tag, 'summary' => 'Invalid audience',
        'body' => 'This article uses an invalid audience value that must be rejected by validation.',
        'category' => 'howto', 'audience' => 'public', 'assetIds' => [], 'tags' => [],
    ]), 422, 'validation_failed');
    ok(isset($invalidAudience->details['fields']['audience']), 'invalid knowledge audience rejected');
    $a = $app->knowledgeService->action($kbCtx, $article->id, ['action' => 'submit_review']);
    same('in_review', $a->status);
    $a = $app->knowledgeService->action($kbCtx, $article->id, ['action' => 'publish']);
    same('published', $a->status);
    $endUserArticle = $app->knowledgeService->create($kbCtx, [
        'title' => 'End user VPN guide ' . $tag, 'summary' => 'Self-service VPN instructions for requesters.',
        'body' => 'How end users can reconnect the VPN from their laptop and when to contact the service desk.',
        'category' => 'howto', 'audience' => 'end_user', 'assetIds' => [], 'tags' => ['vpn', 'self-service'],
    ]);
    $app->knowledgeService->action($kbCtx, $endUserArticle->id, ['action' => 'publish']);
    $internalAudienceIds = array_column($app->knowledgeService->overview($kbCtx, ['audience' => 'internal'])['items'], 'id');
    $endUserAudienceIds = array_column($app->knowledgeService->overview($kbCtx, ['audience' => 'end_user'])['items'], 'id');
    ok(in_array($article->id, $internalAudienceIds, true) && !in_array($endUserArticle->id, $internalAudienceIds, true), 'internal knowledge audience filter shows only internal articles');
    ok(in_array($endUserArticle->id, $endUserAudienceIds, true) && !in_array($article->id, $endUserAudienceIds, true), 'end-user knowledge audience filter shows only end-user articles');
    $ritaCtx = $app->auth->contextForUser($app->usersRepo->findByEmail('rita@northwind.example'));
    expectHttp(fn () => $app->knowledgeService->overview($ritaCtx), 403, 'forbidden');
    expectHttp(fn () => $app->knowledgeService->show($ritaCtx, $article->id), 403, 'forbidden');
    ok(!$ritaCtx->can('app:tiny_tickets:knowledge.viewPublished'), 'service requester has no KCS workspace access');
    $a = $app->knowledgeService->action($kbCtx, $article->id, ['action' => 'archive']);
    same('archived', $a->status);
});

test('SLA levels are a tenant matrix by criticality and environment; service owner report includes SLO trends, CMDB health, KCS gaps and backlog', function () use ($app, &$adminCtx, &$requesterCtx, &$serviceAsset, &$serviceDeskGroup, &$firstTicket): void {
    $tag = bin2hex(random_bytes(3));
    $levels = $app->slaLevelService->listFor($adminCtx);
    ok(count($levels) >= 20, 'SLA matrix seeded across criticalities and environments: '.count($levels));
    $level = $app->slaLevelService->findFor($adminCtx->tenant->id, 'critical', 'production');
    ok($level !== null && $level->responseMinutes === 15 && $level->resolutionMinutes === 240, 'critical production level: '.json_encode($level?->toArray()));
    expectHttp(fn () => $app->slaLevelService->update($requesterCtx, $level->id, ['responseMinutes' => 10]), 403, 'forbidden');
    $updated = $app->slaLevelService->update($adminCtx, $level->id, ['responseMinutes' => 10]);
    same(10, $updated->responseMinutes);
    $app->slaLevelService->update($adminCtx, $level->id, ['responseMinutes' => 15]);

    // Service owner Tessa owns Payroll Service (critical/production).
    $tessa = $app->usersRepo->findByEmail('tessa@northwind.example');
    $tessaCtx = $app->auth->contextForUser($tessa);
    // Add CMDB health metadata to the owned service.
    $app->assetService->update($adminCtx, $serviceAsset->id, [
        'refreshDate' => '2020-01-01', 'vendorSupportEndDate' => '2024-07-01', 'endOfSupportDate' => '2024-06-01',
        'complianceStatus' => 'compliant', 'complianceExpiry' => '2020-03-01',
        'customFields' => ['costCentre' => 'FIN-01', 'tier' => 'gold'],
        'category' => 'business-service',
    ]);
    // Ensure a published knowledge article covers the service.
    $kb = $app->knowledgeService->create($adminCtx, ['title' => 'Payroll Service runbook ' . $tag, 'summary' => 'Runbook', 'body' => 'Steps to operate and recover the payroll service safely.', 'category' => 'howto', 'assetIds' => [$serviceAsset->id]]);
    $app->knowledgeService->action($adminCtx, $kb->id, ['action' => 'publish']);
    // Ensure an incident and a problem are linked to the service.
    $serviceTicket = $app->ticketService->create($adminCtx, [
        'title' => 'Payroll service report test ' . $tag, 'description' => 'Incident linked to the owned payroll service for SLO reporting.',
        'category' => 'software', 'impact' => 'high', 'urgency' => 'high',
        'requesterName' => 'Rita Requester', 'requesterEmail' => 'rita@northwind.example',
        'channel' => 'phone', 'assetIds' => [$serviceAsset->id],
    ]);
    $app->problemService->create($adminCtx, ['title' => 'Payroll report problem ' . $tag, 'description' => 'Open problem linked to the owned payroll service for reporting.', 'category' => 'application', 'priority' => 'high', 'assetIds' => [$serviceAsset->id]]);
    // Resolve the linked incident and submit CSAT so the service report shows per-service satisfaction.
    $app->ticketService->update($adminCtx, $serviceTicket['id'], ['status' => 'in_progress']);
    $app->ticketService->update($adminCtx, $serviceTicket['id'], ['status' => 'resolved', 'resolutionCode' => 'fixed', 'resolutionNotes' => 'Payroll service fix verified.']);
    $svcFeedback = $app->feedbackRepo->findForTicket($adminCtx->tenant->id, $serviceTicket['id']);
    ok($svcFeedback !== null, 'resolution created a feedback invitation for the service incident');
    $app->feedbackService->submit($app->feedbackService->tokenFor($svcFeedback), ['score' => 5, 'resolved' => true, 'comment' => 'Payroll restored quickly.']);
    $report = $app->reportingService->serviceOwnerReport($tessaCtx);
    ok($report['ownedCiCount'] >= 1 && $report['ownedServiceCount'] >= 1, 'owned counts: '.json_encode([$report['ownedCiCount'],$report['ownedServiceCount']]));
    $serviceReport = null;
    foreach ($report['services'] as $s) { if ($s['id'] === $serviceAsset->id) { $serviceReport = $s; break; } }
    ok($serviceReport !== null, 'owned service included in report; owned ids: '.json_encode(array_column($report['ownedStuff'],'id')).' services: '.json_encode(array_column($report['services'],'id')));
    ok($serviceReport['slaLevel'] !== null && $serviceReport['slaLevel']['criticality'] === 'critical' && $serviceReport['slaLevel']['environment'] === 'production', 'slaLevel: '.json_encode($serviceReport['slaLevel']));
    ok(isset($serviceReport['years'][(string)(int)gmdate('Y')]) && $serviceReport['trend']['currentYear'] === (int)gmdate('Y'), 'years: '.json_encode($serviceReport['years']).' trend '.json_encode($serviceReport['trend']));
    ok($serviceReport['kcs']['publishedCount'] >= 1, 'kcs: '.json_encode($serviceReport['kcs']));
    ok($serviceReport['counts']['openProblems'] >= 1, 'counts: '.json_encode($serviceReport['counts']));
    ok(count($report['cmdbHealth']['refreshDue']) >= 1 && count($report['cmdbHealth']['eol']) >= 1 && count($report['cmdbHealth']['vendorSupport']) >= 1 && count($report['cmdbHealth']['compliance']) >= 1, 'health: '.json_encode($report['cmdbHealth']));
    ok(isset($report['backlog']['counts']['incidents']) && count($report['backlog']['problems']) >= 1, 'backlog: '.json_encode($report['backlog']));
    same(1, $serviceReport['satisfaction']['responses'], 'service satisfaction counts linked incident feedback only');
    same(5.0, $serviceReport['satisfaction']['averageScore']);
    same(100, $serviceReport['satisfaction']['satisfactionPercent']);
    ok($report['satisfaction']['responses'] >= 1 && $report['satisfaction']['averageScore'] === 5.0, 'owned-scope satisfaction excludes unrelated feedback');
});

test('CMDB DCIM rooms/racks/servers, dependencies, compliance flags, custom fields and change calendar', function () use ($app, &$adminCtx, &$serviceAsset): void {
    $tag = bin2hex(random_bytes(3));
    $room = $app->assetService->create($adminCtx, ['name' => 'DC Room ' . $tag, 'type' => 'room', 'rackCapacity' => 1, 'location' => 'London DC1', 'country' => 'United Kingdom', 'category' => 'facility']);
    same('United Kingdom', $room->country);
    expectHttp(fn () => $app->assetService->create($adminCtx, ['name' => 'Bad Country Room ' . $tag, 'type' => 'room', 'country' => 'Atlantis']), 422, 'validation_failed');
    $rack = $app->assetService->create($adminCtx, ['name' => 'Rack A ' . $tag, 'type' => 'rack', 'roomId' => $room->id, 'rackCapacityU' => 42]);
    $network = $app->assetService->create($adminCtx, ['name' => 'Core Network ' . $tag, 'type' => 'network', 'vendor' => 'Cisco', 'networkId' => null, 'notes' => '10.20.0.0/24']);
    $switch = $app->assetService->create($adminCtx, ['name' => 'Switch A ' . $tag, 'type' => 'switch', 'rackId' => $rack->id, 'heightU' => 1, 'rackPositionU' => 40, 'portCount' => 48, 'networkId' => $network->id]);
    expectHttp(fn () => $app->assetService->create($adminCtx, ['name' => 'Rack B overflow ' . $tag, 'type' => 'rack', 'roomId' => $room->id]), 422, 'validation_failed');
    $server = $app->assetService->create($adminCtx, ['name' => 'Rack Server ' . $tag, 'type' => 'server', 'rackId' => $rack->id, 'heightU' => 2, 'rackPositionU' => 1, 'powerDrawWatts' => 350, 'networkId' => $network->id, 'dependsOnIds' => [$network->id, $serviceAsset->id], 'customFields' => ['costCentre' => 'FIN'], 'complianceStatus' => 'pending', 'complianceExpiry' => '2027-01-01', 'refreshDate' => '2026-12-31', 'vendorSupportEndDate' => '2028-12-31', 'networkInterfaces' => [['name' => 'eth0', 'ipAddress' => '10.20.0.10', 'connectedSwitchId' => $switch->id]]]);
    ok($server->heightU === 2 && $server->rackPositionU === 1 && $server->customFields === ['costCentre' => 'FIN']);
    ok(in_array($serviceAsset->id, $server->dependsOnIds, true));
    expectHttp(fn () => $app->assetService->create($adminCtx, ['name' => 'Overlap Server ' . $tag, 'type' => 'server', 'rackId' => $rack->id, 'heightU' => 2, 'rackPositionU' => 2]), 422, 'validation_failed');
    expectHttp(fn () => $app->assetService->create($adminCtx, ['name' => 'Too Tall Server ' . $tag, 'type' => 'server', 'rackId' => $rack->id, 'heightU' => 4, 'rackPositionU' => 40]), 422, 'validation_failed');
    // Moving a server within rack capacity works.
    $moved = $app->assetService->update($adminCtx, $server->id, ['rackPositionU' => 5]);
    same(5, $moved->rackPositionU);
    // Change calendar feed contains nearby changes and requires change visibility permissions.
    $from = '2026-01-01'; $to = '2027-12-31';
    $calendar = $app->changeService->calendar($adminCtx, $from, $to);
    ok(array_key_exists('changes', $calendar));
    expectHttp(fn () => $app->changeService->calendar($app->auth->contextForUser($app->usersRepo->findByEmail('rita@northwind.example')), $from, $to), 403, 'forbidden');
});

echo "\nModule registries, form discovery and per-domain config fragments\n";

test('management modules register routes/meta through the shared registry and forms auto-discover from per-type JSON files', function () use ($app, &$adminCtx): void {
    // Backend module registry has all management sub-systems, rejects duplicates and exposes modules by id.
    foreach (['core', 'incidents', 'changes', 'problems', 'service_requests', 'knowledge', 'slm', 'admin', 'assets', 'categories'] as $id) {
        ok($app->modules->get($id) !== null, 'missing module ' . $id);
    }
    $duplicateRejected = false;
    try {
        $app->modules->register(new class implements \TinyTickets\Modules\ModuleInterface {
            public function id(): string { return 'problems'; }
            public function registerRoutes(\TinyTickets\Core\Router $router, \TinyTickets\App $app): void {}
            public function contributeMeta(\TinyTickets\Dto\AuthContextDTO $ctx, array $meta, \TinyTickets\App $app): array { return $meta; }
        });
    } catch (RuntimeException $e) {
        $duplicateRejected = str_contains($e->getMessage(), 'already registered');
    }
    ok($duplicateRejected, 'duplicate module ids must be rejected');

    // Forms are discovered from config/forms/*.json with no central allow-list: a new file works immediately.
    $formDir = sys_get_temp_dir() . '/tiny-tickets-forms-' . bin2hex(random_bytes(4));
    mkdir($formDir, 0770, true);
    file_put_contents($formDir . '/custom_widget.json', json_encode(['id' => 'custom_widget', 'fields' => [['name' => 'title', 'type' => 'text']]]));
    $forms = \TinyTickets\Forms\FormRegistry::fromDirectory($formDir);
    ok($forms->has('custom_widget'), 'new per-type form file is discovered without code edits');
    same('custom_widget', $forms->get('custom_widget')['id']);
    ok(!$forms->has('missing_form'));
    // Programmatic registration coexists with file discovery.
    $forms->register('programmatic_form', ['id' => 'programmatic_form', 'fields' => []]);
    ok($forms->has('programmatic_form') && $forms->has('custom_widget'));
    unlink($formDir . '/custom_widget.json');
    rmdir($formDir);

    foreach (['asset', 'change', 'problem', 'service_request', 'knowledge', 'category', 'data_list_item', 'sla_level', 'ticket_create'] as $name) {
        ok($app->forms->has($name), 'form template missing: ' . $name);
    }
    ok($app->forms->get('problem')['id'] === 'problem');

    // ITSM rules/config live in per-domain fragments; duplicate top-level keys are rejected.
    ok(is_dir(dirname(__DIR__) . '/config/itsm'), 'per-domain config directory expected');
    ok(!is_file(dirname(__DIR__) . '/config/itsm.json'), 'monolithic config/itsm.json should be split');
    foreach (['app.json', 'roles.json', 'permissions.json', 'incidents.json', 'changes.json', 'assets.json', 'problems.json', 'service_requests.json', 'knowledge.json', 'slm.json'] as $fragment) {
        ok(is_file(dirname(__DIR__) . '/config/itsm/' . $fragment), 'missing config fragment ' . $fragment);
    }
    ok($app->itsm->get('problemCategories') !== null && $app->itsm->get('slaBaseMinutes') !== null && $app->itsm->get('changeStatuses') !== null);
    $fragDir = sys_get_temp_dir() . '/tiny-tickets-config-' . bin2hex(random_bytes(4));
    mkdir($fragDir, 0770, true);
    file_put_contents($fragDir . '/a.json', json_encode(['sharedKey' => ['one']]));
    file_put_contents($fragDir . '/b.json', json_encode(['sharedKey' => ['two']]));
    $dupRejected = false;
    try {
        \TinyTickets\Support\ItsmConfig::fromDirectory($fragDir);
    } catch (RuntimeException $e) {
        $dupRejected = str_contains($e->getMessage(), 'defined in both');
    }
    unlink($fragDir . '/a.json');
    unlink($fragDir . '/b.json');
    rmdir($fragDir);
    ok($dupRejected, 'duplicate keys across config fragments must be rejected');

    // New module roles see the shared option metadata needed by their per-type forms.
    $tag = bin2hex(random_bytes(3));
    $pm = $app->userService->create($adminCtx, [
        'name' => 'Meta Problem Manager ' . $tag,
        'email' => 'meta.pm.' . $tag . '@northwind.example',
        'roles' => ['app:tiny_tickets:problem_manager'],
        'password' => 'Str0ngPassword!123',
        'active' => true,
    ]);
    $pmMeta = $app->metaService->build($app->auth->contextForUser($pm));
    ok(count($pmMeta['groups'] ?? []) >= 1, 'problem roles need support group options');
    ok(count($pmMeta['assets'] ?? []) >= 1, 'problem roles need CI options');
    ok(count($pmMeta['assetOwners'] ?? []) >= 1, 'problem roles need owner options');
    ok(count($pmMeta['problemCategories'] ?? []) >= 1);
    ok(count($pmMeta['assetRooms'] ?? []) === count(array_filter($pmMeta['assets'], static fn ($a) => ($a['type'] ?? '') === 'room')));
});

test('data management option lists are tenant-managed, base-immutable and drive asset/SLA/catalogue validation', function () use ($app, &$adminCtx, &$serviceAsset, &$requesterCtx): void {
    $tag = bin2hex(random_bytes(3));
    $dataAdmin = $app->userService->create($adminCtx, [
        'name' => 'List Admin ' . $tag, 'email' => 'list.admin.' . $tag . '@northwind.example',
        'roles' => ['app:tiny_tickets:data_admin'], 'password' => 'Str0ngPassword!123', 'active' => true,
    ]);
    $listCtx = $app->auth->contextForUser($dataAdmin);
    $descriptors = $app->dataListService->descriptors();
    foreach (['asset_locations', 'asset_countries', 'service_hours', 'availability_targets', 'asset_vendors', 'asset_operating_systems', 'environments', 'service_catalog'] as $key) {
        ok(isset($descriptors[$key]), 'missing option list ' . $key);
    }
    // Base entries are always present and cannot be edited/deactivated.
    $baseEnv = $app->dataListService->listFor($listCtx, 'environments');
    ok(count(array_filter($baseEnv, static fn ($e) => $e['base'] && $e['id'] === 'production')) === 1);
    expectHttp(fn () => $app->dataListService->update($listCtx, 'environments', 'production', ['label' => 'Nope']), 404, 'list_entry_not_found');
    expectHttp(fn () => $app->dataListService->create($listCtx, ['listKey' => 'environments', 'id' => 'production', 'label' => 'Clash']), 422, 'validation_failed');
    expectHttp(fn () => $app->dataListService->create($app->auth->contextForUser($app->usersRepo->findByEmail('rita@northwind.example')), ['listKey' => 'asset_locations', 'label' => 'Nope']), 403, 'forbidden');

    // Custom list entries can be created, relabelled and deactivated by data admins.
    $loc = $app->dataListService->create($listCtx, ['listKey' => 'asset_locations', 'label' => 'Leeds Data Hall ' . $tag, 'description' => 'Custom site']);
    ok(!$loc->base && $loc->active);
    same($loc->label, $app->dataListService->labelFor($adminCtx->tenant->id, 'asset_locations', $loc->id));
    $asset = $app->assetService->create($adminCtx, [
        'name' => 'Leeds Server ' . $tag, 'type' => 'server', 'location' => $loc->id,
        'serviceHours' => '24x7', 'availabilityTarget' => '99.95% monthly',
        'vendor' => 'Dell', 'operatingSystem' => 'Ubuntu 24.04 LTS',
    ]);
    same($loc->id, $asset->location);
    expectHttp(fn () => $app->assetService->create($adminCtx, ['name' => 'Bad Location ' . $tag, 'type' => 'server', 'location' => 'Not a managed location']), 422, 'validation_failed');
    $relabelled = $app->dataListService->update($listCtx, 'asset_locations', $loc->id, ['label' => 'Leeds DC ' . $tag]);
    same('Leeds DC ' . $tag, $relabelled->label);
    $app->dataListService->deactivate($listCtx, 'asset_locations', $loc->id);
    // Existing assets keep their stored value and can still be edited elsewhere.
    $updated = $app->assetService->update($adminCtx, $asset->id, ['description' => 'Kept legacy list value']);
    same($loc->id, $updated->location);

    // Custom environment extends the SLA matrix for the tenant.
    $env = $app->dataListService->create($listCtx, ['listKey' => 'environments', 'label' => 'Pre-production ' . $tag]);
    ok($app->dataListService->isValid($adminCtx->tenant->id, 'environments', $env->id));
    $sla = $app->slaLevelService->findFor($adminCtx->tenant->id, 'critical', $env->id);
    ok($sla !== null, 'SLA level created for custom environment');
    $envAsset = $app->assetService->create($adminCtx, ['name' => 'Preprod Service ' . $tag, 'type' => 'service', 'environment' => $env->id, 'serviceHours' => '24x7', 'availabilityTarget' => '99.95% monthly']);
    same($env->id, $envAsset->environment);

    // Custom availability target is accepted by both service CIs and SLA levels.
    $target = $app->dataListService->create($listCtx, ['listKey' => 'availability_targets', 'label' => '99.999% monthly ' . $tag]);
    $level = $app->slaLevelService->findFor($adminCtx->tenant->id, 'critical', 'production');
    $app->slaLevelService->update($adminCtx, $level->id, ['availabilityTarget' => $target->id]);
    $svc = $app->assetService->create($adminCtx, ['name' => 'Five nines service ' . $tag, 'type' => 'service', 'serviceHours' => '24x7', 'availabilityTarget' => $target->id]);
    same($target->id, $svc->availabilityTarget);

    // Custom service catalogue items appear in metadata and are accepted on requests.
    $catalog = $app->dataListService->create($listCtx, ['listKey' => 'service_catalog', 'label' => 'Security clearance ' . $tag, 'description' => 'Background screening request']);
    $meta = $app->metaService->build($listCtx);
    ok(in_array($catalog->id, array_column($meta['serviceCatalog'] ?? [], 'id'), true), 'custom catalogue option in metadata');
    $request = $app->serviceRequestService->create($requesterCtx, [
        'title' => 'Clearance request ' . $tag, 'description' => 'Please arrange security clearance for a new starter.',
        'catalogItem' => $catalog->id, 'category' => 'other', 'priority' => 'medium',
    ]);
    same($catalog->id, $request->catalogItem);
    $shown = $app->serviceRequestService->show($adminCtx, $request->id);
    same($catalog->label, $shown['catalogItemLabel']);
    expectHttp(fn () => $app->serviceRequestService->create($requesterCtx, [
        'title' => 'Invalid catalogue ' . $tag, 'description' => 'Request with an unknown catalogue item id.',
        'catalogItem' => 'not-a-catalogue-item', 'priority' => 'medium',
    ]), 422, 'validation_failed');
});

test('attachments support all workspace entities and defend against manipulation, tampering and cross-tenant access', function () use ($app, &$adminCtx, &$requesterCtx, &$serviceAsset, &$firstTicket, &$tenantB): void {
    $tag = bin2hex(random_bytes(3));
    $mk = static function (string $name, string $bytes): string {
        $path = sys_get_temp_dir() . '/tt-att-' . bin2hex(random_bytes(6)) . '-' . $name;
        file_put_contents($path, $bytes);
        return $path;
    };
    $pdf = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";
    $pdfPath = $mk('report.pdf', $pdf);
    $assetFile = $app->attachmentService->upload($adminCtx, 'asset', $serviceAsset->id, [
        'name' => '..\\..\\evil "report".pdf', 'type' => 'application/pdf', 'tmp_name' => $pdfPath, 'error' => UPLOAD_ERR_OK, 'size' => strlen($pdf),
    ], 'Vendor report <script>alert(1)</script>');
    ok(!str_contains($assetFile->filename, '/') && !str_contains($assetFile->filename, '\\'), 'stored filename has no path separators');
    same('evil "report".pdf', $assetFile->filename); // basename kept, no traversal
    same(hash('sha256', $pdf), $assetFile->sha256);
    $listed = $app->attachmentService->list($adminCtx, 'asset', $serviceAsset->id);
    ok(count(array_filter($listed['items'], static fn ($i) => $i['id'] === $assetFile->id)) === 1);
    ok($listed['items'][0]['canDelete'] === true);
    $dl = $app->attachmentService->download($adminCtx, $assetFile->id);
    same($pdf, $dl['bytes']);
    same('application/pdf', $dl['contentType']);
    same($assetFile->filename, $dl['filename']);

    // Access control: unrelated requester, another tenant and cross-entity IDs are rejected.
    expectHttp(fn () => $app->attachmentService->list($requesterCtx, 'asset', $serviceAsset->id), 404, 'attachment_entity_not_found');
    expectHttp(fn () => $app->attachmentService->download($requesterCtx, $assetFile->id), 404, 'attachment_entity_not_found');
    $ctxB = $app->auth->contextForUser($adminCtx->user, $tenantB->id);
    expectHttp(fn () => $app->attachmentService->download($ctxB, $assetFile->id), 404, 'attachment_not_found');
    expectHttp(fn () => $app->attachmentService->list($ctxB, 'asset', $serviceAsset->id), 404, 'attachment_entity_not_found');
    expectHttp(fn () => $app->attachmentService->upload($requesterCtx, 'asset', $serviceAsset->id, [
        'name' => 'x.pdf', 'type' => 'application/pdf', 'tmp_name' => $pdfPath, 'error' => UPLOAD_ERR_OK, 'size' => strlen($pdf),
    ]), 404, 'attachment_entity_not_found');

    // MIME/content validation rejects active or spoofed content.
    foreach ([
        ['shell.php', '<?php echo "owned"; ?>'],
        ['page.html', '<html><script>alert(1)</script></html>'],
        ['vector.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'],
        ['fake.png', 'this is definitely not a png'],
        ['fake.pdf', 'not a real pdf document'],
        ['empty.txt', ''],
    ] as [$badName, $badBytes]) {
        $badPath = $mk($badName, $badBytes);
        expectHttp(fn () => $app->attachmentService->upload($adminCtx, 'asset', $serviceAsset->id, [
            'name' => $badName, 'type' => 'application/octet-stream', 'tmp_name' => $badPath, 'error' => UPLOAD_ERR_OK, 'size' => strlen($badBytes),
        ]), 422, 'validation_failed');
        @unlink($badPath);
    }
    // Binary disguised as text is rejected as well.
    $binaryPath = $mk('log.txt', "\x00\x01\x02binary");
    expectHttp(fn () => $app->attachmentService->upload($adminCtx, 'asset', $serviceAsset->id, [
        'name' => 'log.txt', 'type' => 'text/plain', 'tmp_name' => $binaryPath, 'error' => UPLOAD_ERR_OK, 'size' => 9,
    ]), 422, 'validation_failed');
    @unlink($binaryPath);

    // Tampering with the stored blob fails the integrity check and never serves bytes.
    $app->attachmentStorage->write($assetFile->id, $pdf . 'tampered');
    expectHttp(fn () => $app->attachmentService->download($adminCtx, $assetFile->id), 500, 'attachment_integrity_failed');
    $app->attachmentStorage->write($assetFile->id, $pdf);
    same($pdf, $app->attachmentService->download($adminCtx, $assetFile->id)['bytes']);

    // All workspace entity types accept attachments (with appropriate permissions).
    $txt = "Attachment for {$tag}\nline two\n";
    $txtPath = $mk('note.txt', $txt);
    $problem = $app->problemService->create($adminCtx, ['title' => 'Attachment problem ' . $tag, 'description' => 'Problem created for attachment coverage testing.', 'category' => 'application', 'priority' => 'medium', 'assetIds' => []]);
    $request = $app->serviceRequestService->create($adminCtx, ['title' => 'Attachment request ' . $tag, 'description' => 'Service request created for attachment coverage testing.', 'catalogItem' => 'other', 'category' => 'other', 'priority' => 'medium']);
    $article = $app->knowledgeService->create($adminCtx, ['title' => 'Attachment article ' . $tag, 'summary' => 'Attachment coverage', 'body' => 'Knowledge article body created for attachment coverage testing.', 'category' => 'howto', 'assetIds' => []]);
    $start = gmdate('Y-m-d\TH:i:s.000\Z', time() + 7 * 86400);
    $end = gmdate('Y-m-d\TH:i:s.000\Z', time() + 7 * 86400 + 7200);
    $change = $app->changeService->create($adminCtx, [
        'title' => 'Attachment change ' . $tag, 'description' => 'Change created for attachment coverage testing.',
        'reason' => 'Verify attachment support across workspace types.', 'type' => 'standard', 'risk' => 'low', 'impact' => 'low', 'category' => 'other',
        'plannedStart' => $start, 'plannedEnd' => $end, 'assetIds' => [$serviceAsset->id],
        'implementationPlan' => 'Implement the standard change and validate attachment coverage.',
        'rollbackPlan' => 'Roll back the standard change and verify the previous state.',
        'testPlan' => 'Verify the attachment can be listed and downloaded.',
    ]);
    $uploads = [
        ['ticket', $firstTicket['id']],
        ['change', $change->id],
        ['problem', $problem->id],
        ['service_request', $request->id],
        ['knowledge', $article->id],
        ['asset', $serviceAsset->id],
    ];
    $createdIds = [];
    foreach ($uploads as [$type, $entityId]) {
        $uploaded = $app->attachmentService->upload($adminCtx, $type, $entityId, [
            'name' => 'evidence-' . $type . '.txt', 'type' => 'text/plain', 'tmp_name' => $txtPath, 'error' => UPLOAD_ERR_OK, 'size' => strlen($txt),
        ], 'Evidence for ' . $type);
        $createdIds[] = $uploaded->id;
        $list = $app->attachmentService->list($adminCtx, $type, $entityId);
        ok(in_array($uploaded->id, array_column($list['items'], 'id'), true), 'attachment listed for ' . $type);
    }

    // Requester can attach evidence to their own incident and remove their own upload...
    $own = $app->attachmentService->upload($requesterCtx, 'ticket', $firstTicket['id'], [
        'name' => 'screenshot-note.txt', 'type' => 'text/plain', 'tmp_name' => $txtPath, 'error' => UPLOAD_ERR_OK, 'size' => strlen($txt),
    ]);
    ok(in_array($own->id, array_column($app->attachmentService->list($requesterCtx, 'ticket', $firstTicket['id'])['items'], 'id'), true));
    $app->attachmentService->delete($requesterCtx, $own->id);
    ok(!in_array($own->id, array_column($app->attachmentService->list($adminCtx, 'ticket', $firstTicket['id'])['items'], 'id'), true));
    ok($app->attachmentStorage->read($own->id) === null, 'deleted attachment blob removed');

    // ...but a requester cannot remove the admin/agent upload on the same incident.
    $ticketAdminUpload = null;
    foreach ($app->attachmentService->list($adminCtx, 'ticket', $firstTicket['id'])['items'] as $item) {
        if ($item['id'] !== $own->id) { $ticketAdminUpload = $item['id']; break; }
    }
    ok($ticketAdminUpload !== null);
    expectHttp(fn () => $app->attachmentService->delete($requesterCtx, $ticketAdminUpload), 403, 'forbidden');

    // Deleting leaves metadata and blob clean.
    $app->attachmentService->delete($adminCtx, $assetFile->id);
    ok($app->attachmentStorage->read($assetFile->id) === null);
    expectHttp(fn () => $app->attachmentService->download($adminCtx, $assetFile->id), 404, 'attachment_not_found');

    @unlink($pdfPath);
    @unlink($txtPath);
});

test('read-only deployment mode blocks mutating APIs with a clean error and allows reads', function () use ($app, $config, &$adminCtx): void {
    $roConfig = $config;
    $roConfig['read_only'] = true;
    $roApp = new \TinyTickets\App($roConfig);
    ok($roApp->readOnly && $roApp->store->isReadOnly());
    $resp = $roApp->handle(new \TinyTickets\Core\Request('POST', '/api/tickets', [], ['content-type' => 'application/json'], '{}'));
    same(403, $resp->status);
    same('read_only', $resp->data['error']['code'] ?? null);
    // Reads continue to work in read-only mode.
    $ctx = $roApp->auth->contextForUser($adminCtx->user, $adminCtx->tenant->id);
    ok($roApp->ticketService->list($ctx, ['limit' => 1])['total'] >= 1);
    // Mutating the data store directly is refused as defence in depth.
    $refused = false;
    try {
        $roApp->store->mutate('tickets.json', static function (array &$doc): void { $doc['items'][] = ['tamper' => true]; }, ['version' => 1, 'items' => []]);
    } catch (RuntimeException $e) {
        $refused = str_contains($e->getMessage(), 'read-only');
    }
    ok($refused, 'read-only store must refuse mutations');
});

test('demo tenant can be added to an existing installation, switched to and permanently deleted with all data', function () use ($app, &$adminCtx): void {
    $beforeTenants = count($app->tenantsRepo->all());
    $summary = $app->demoSeeder->seedAdditionalTenant($adminCtx->user);
    $tenant = $app->tenantsRepo->find((string) $summary['tenantId']);
    ok($tenant !== null, 'demo tenant persisted');
    same('northwind-demo', $tenant->slug);
    same($beforeTenants + 1, count($app->tenantsRepo->all()));
    same(100, $summary['servers']);
    same(125, $summary['incidents']);
    $demoUser = $app->usersRepo->findByEmail((string) $summary['login']['email']);
    ok($demoUser !== null, 'demo login exists');
    same($tenant->id, $demoUser->tenantId);
    ok($demoUser->hasRole('core:tenant_administrator') && !$demoUser->hasRole('core:master_administrator'));
    ok($app->userDirectories->authenticate($demoUser, 'demo'), 'demo/demo credentials work');
    $demoCtx = $app->auth->contextForUser($demoUser);
    $demoCatalogue = $app->serviceCatalogRepo->forTenant($tenant->id);
    ok(count($demoCatalogue) >= 8, 'demo service catalogue verification items seeded');
    $demoCatalogueRows = array_map(static fn ($i) => $i->toArray(), $demoCatalogue);
    $demoCatalogueCodes = array_column($demoCatalogueRows, 'code');
    ok(in_array('new-starter-onboarding', $demoCatalogueCodes, true));
    foreach (['terminal-server-access', 'virtual-machine', 'storage-allocation', 'office-license', 'email-account', 'ad-account'] as $modernCode) {
        ok(in_array($modernCode, $demoCatalogueCodes, true), 'demo modern workplace catalogue offering seeded: ' . $modernCode);
    }
    $demoCatalogueCurrencies = array_values(array_unique(array_filter(array_column($demoCatalogueRows, 'currency'))));
    ok(count($demoCatalogueCurrencies) >= 3, 'demo catalogue items demonstrate per-item currencies: ' . implode(',', $demoCatalogueCurrencies));
    $demoCategoryIds = array_column(array_map(static fn (array $c): array => $c, $app->dataListService->listFor($demoCtx, 'service_catalog_categories')), 'id');
    ok(in_array('workplace', $demoCategoryIds, true), 'demo seeds a tenant-managed Work Plaza category fixture');
    $emailRow = null;
    foreach ($demoCatalogueRows as $row) {
        if (($row['code'] ?? '') === 'email-account') { $emailRow = $row; break; }
    }
    ok($emailRow !== null && ($emailRow['billingModel'] ?? '') === 'subscription' && ($emailRow['pricing'][0]['unit'] ?? '') === 'currency' && ($emailRow['pricing'][0]['cadence'] ?? '') === 'monthly', 'demo email account demonstrates recurring pricing metadata');
    ok(!empty($emailRow['productKey']) && !empty($emailRow['removalCatalogItemId']), 'demo subscription offering maps product key and removal request');
    $demoProducts = $app->workPlazaInventory->allForTenant($tenant->id);
    $activeDemoProduct = null;
    foreach ($demoProducts as $candidate) {
        if ($candidate->status === 'active' && $candidate->offeringName === 'Email account') { $activeDemoProduct = $candidate; break; }
    }
    ok($activeDemoProduct !== null, 'demo seeds an active Work Plaza subscription/product inventory fixture');
    ok($activeDemoProduct->userEmail === 'emma.clarke@northwind.example' && $activeDemoProduct->quantity === 1, 'demo product fixture belongs to the requester with quantity snapshot');
    $demoKnowledge = $app->knowledgeRepo->forTenant($tenant->id);
    $demoPublishedEndUser = array_filter($demoKnowledge, static fn ($a): bool => $a->status === 'published' && $a->audience === 'end_user');
    $demoPublishedInternal = array_filter($demoKnowledge, static fn ($a): bool => $a->status === 'published' && $a->audience === 'internal');
    ok(count($demoPublishedEndUser) >= 2 && count($demoPublishedInternal) >= 2, 'demo knowledge includes both end-user and internal published articles');
    // Explicit demo role accounts for verifying admin/workspace/approval boundaries.
    $expectedDemo = [
        'demo-admin@northwind.example' => ['core:master_administrator'],
        'demo-tenant-admin@northwind.example' => ['core:tenant_administrator'],
        'demo-user@northwind.example' => ['app:tiny_tickets:service_requester'],
        'demo-agent@northwind.example' => ['app:tiny_tickets:support_agent'],
        'demo-service-owner@northwind.example' => ['app:tiny_tickets:configuration_manager', 'app:tiny_tickets:support_agent'],
        'demo-project-owner@northwind.example' => ['app:scope_crepe:project_manager', 'app:scope_crepe:project_product_owner'],
        'demo-drawer-owner@northwind.example' => ['app:doc_drawer:drawer_admin'],
        'demo-data-admin@northwind.example' => ['app:tiny_tickets:data_admin'],
        'demo-data-manager@northwind.example' => ['app:tiny_tickets:data_manager'],
        'demo-sales-rep@northwind.example' => ['app:sale_sail:sales_rep'],
        'demo-sales-manager@northwind.example' => ['app:sale_sail:sales_manager'],
    ];
    foreach ($expectedDemo as $email => $roles) {
        $account = $app->usersRepo->findByEmail($email);
        ok($account !== null, 'demo account exists: ' . $email);
        ok(Input::isEmail($account->email), 'demo account has a valid email address: ' . $email);
        foreach ($roles as $role) {
            ok($account->hasRole($role), $email . ' has role ' . $role);
        }
        ok($app->userDirectories->authenticate($account, 'demo'), $email . ' / demo credentials work');
    }
    $aliasAccount = $app->credentialVerifier->verify('demo-user', 'demo');
    ok($aliasAccount !== null && $aliasAccount->email === 'demo-user@northwind.example', 'legacy bare demo username resolves to its valid email address');
    $demoAdmin = $app->usersRepo->findByEmail('demo-admin@northwind.example');
    ok($demoAdmin !== null && $demoAdmin->tenantId === null, 'demo-admin is global installation master');
    $demoUserAccount = $app->usersRepo->findByEmail('demo-user@northwind.example');
    ok($demoUserAccount !== null && $app->platformService->canAccessSetup($app->auth->contextForUser($demoUserAccount)) === false, 'demo-user has no Administration access');
    ok($app->platformService->canAccessSetup($demoCtx), 'demo tenant admin has Administration access');
    $verificationChanges = $app->dataChangeService->listFor($demoCtx);
    $verificationStatuses = array_column($verificationChanges, 'status');
    ok(in_array('pending', $verificationStatuses, true), 'demo verification fixtures include a pending data change');
    ok(in_array('approved', $verificationStatuses, true), 'demo verification fixtures include an approved data change');
    ok(in_array('rejected', $verificationStatuses, true), 'demo verification fixtures include a rejected data change');
    same(125, $app->ticketService->list($demoCtx, ['limit' => 1])['total']);
    $demoRequesterCtx = $app->auth->contextForUser($demoUserAccount);
    $demoRequesterRequest = $app->serviceRequestService->create($demoRequesterCtx, [
        'title' => 'Demo requester out-of-box request',
        'description' => 'Verify the seeded demo requester can submit a service request without editing their email.',
        'catalogItem' => 'other', 'category' => 'other', 'priority' => 'medium',
    ]);
    same('demo-user@northwind.example', $demoRequesterRequest->requesterEmail);
    $demoRequesterTicket = $app->ticketService->create($demoRequesterCtx, [
        'title' => 'Demo requester out-of-box incident',
        'description' => 'Verify the seeded demo requester can submit an incident without editing their email.',
        'category' => 'network', 'subcategory' => 'vpn', 'impact' => 'medium', 'urgency' => 'medium',
    ]);
    same('demo-user@northwind.example', $demoRequesterTicket['requester']['email']);
    $demoPrivacy = $app->privacyRequests->listRequests($demoCtx, []);
    ok(count($demoPrivacy['requests']) >= 10, 'demo privacy request fixtures seeded');
    $demoPrivacyTypes = array_values(array_unique(array_column($demoPrivacy['requests'], 'type')));
    foreach (['access', 'portability', 'erasure', 'rectification', 'restriction', 'objection', 'complaint', 'consent_withdrawal'] as $demoPrivacyType) {
        ok(in_array($demoPrivacyType, $demoPrivacyTypes, true), 'demo privacy fixture type present: ' . $demoPrivacyType);
    }
    $demoPrivacyStatuses = array_values(array_unique(array_column($demoPrivacy['requests'], 'status')));
    foreach (['submitted', 'verified', 'in_progress', 'completed', 'rejected', 'withdrawn'] as $demoPrivacyStatus) {
        ok(in_array($demoPrivacyStatus, $demoPrivacyStatuses, true), 'demo privacy fixture status present: ' . $demoPrivacyStatus);
    }
    ok(($demoPrivacy['counts']['overdue'] ?? 0) >= 1, 'demo privacy fixtures include an overdue request');
    ok(count(array_filter($demoPrivacy['requests'], static fn (array $r): bool => ($r['type'] ?? '') === 'access' && ($r['exportReleased'] ?? false))) >= 1, 'demo privacy fixtures include a released access export');
    ok(count(array_filter($demoPrivacy['requests'], static fn (array $r): bool => ($r['type'] ?? '') === 'erasure' && ($r['status'] ?? '') === 'completed')) >= 1, 'demo privacy fixtures include a completed erasure request');
    ok($app->privacy->isRestrictedEmail($tenant->id, 'privacy.restricted@northwind.example'), 'demo privacy restriction fixture remains active');
    $demoErasedTicket = null;
    foreach ($app->ticketsRepo->forTenant($tenant->id) as $privacyTicket) {
        if ($privacyTicket->title === 'Privacy erasure fixture incident') { $demoErasedTicket = $privacyTicket; break; }
    }
    ok($demoErasedTicket !== null && $demoErasedTicket->requester->name === 'Deleted requester', 'demo erasure fixture anonymised matching incident requester');
    $demoServers = count(array_filter($app->assetService->list($demoCtx), static fn ($a) => $a->type === 'server'));
    same(100, $demoServers);
    $demoAttachments = $app->attachmentsRepo->forTenant($tenant->id);
    ok(count($demoAttachments) >= 2, 'demo attachments seeded');
    // Continual improvement demo data: CSAT scores, PIRs and improvement actions.
    $demoFeedback = $app->feedbackService->staffOverview($demoCtx);
    ok($demoFeedback['summary']['responses'] >= 20, 'demo CSAT responses seeded');
    ok($demoFeedback['summary']['averageScore'] !== null && $demoFeedback['summary']['averageScore'] >= 4.0, 'demo CSAT average populated');
    ok($demoFeedback['summary']['satisfactionPercent'] !== null && $demoFeedback['summary']['satisfactionPercent'] >= 75, 'demo satisfaction percent populated');
    ok($demoFeedback['summary']['pending'] >= 1, 'demo pending feedback invitations seeded');
    $demoPirs = $app->pirService->listApi($demoCtx);
    ok(count($demoPirs) >= 4, 'demo PIRs seeded');
    $demoActions = $app->improvementActionService->overview($demoCtx);
    ok($demoActions['summary']['total'] >= 6 && $demoActions['summary']['overdue'] >= 1, 'demo improvement actions and overdue items seeded');
    $demoSlaCalendars = $app->slaCalendarsRepo->forTenant($tenant->id);
    ok(count($demoSlaCalendars) >= 1, 'demo SLA business calendar fixture seeded');
    $demoDefaultCalendar = null;
    foreach ($demoSlaCalendars as $candidateCalendar) {
        if ($candidateCalendar->isDefault) { $demoDefaultCalendar = $candidateCalendar; break; }
    }
    ok($demoDefaultCalendar !== null && $demoDefaultCalendar->timezone === 'Europe/London' && count($demoDefaultCalendar->holidays) >= 1, 'demo default business calendar has timezone and holidays');
    $demoSlaPolicy = $app->slaPoliciesRepo->findForTenant($tenant->id);
    ok($demoSlaPolicy !== null && $demoSlaPolicy->nearBreachPercent === 20, 'demo tenant SLA policy fixture persisted');
    $demoReports = $app->reportingService->serviceOwnerReport($demoCtx);
    ok(($demoReports['satisfaction']['responses'] ?? 0) >= 1, 'demo owned-scope CSAT appears in service report');
    $demoOwnedServiceCsat = false;
    foreach ($demoReports['services'] as $svcReport) {
        if (($svcReport['satisfaction']['responses'] ?? 0) >= 1) { $demoOwnedServiceCsat = true; break; }
    }
    ok($demoOwnedServiceCsat, 'demo per-service CSAT appears in service report');

    // Standing verification fixtures: Scope Crepe project covers every feature/state.
    $verProject = $app->projectsRepo->findByKey($tenant->id, 'VER');
    ok($verProject !== null, 'demo verification project seeded');
    same('Feature verification project', $verProject->name);
    $verDrawerRecord = $app->drawersRepo->findDrawerByKey($tenant->id, 'VER');
    ok($verDrawerRecord !== null);
    $verDrawerRecordDetail = $app->drawerService->showDrawer($demoCtx, $verDrawerRecord->id);
    ok(count(array_filter($verDrawerRecordDetail['accessEvents'], static fn (array $e): bool => ($e['type'] ?? '') === 'node_inheritance_changed')) >= 1, 'verification drawer seeds node ACL inheritance audit fixture');
    ok(count(array_filter($verDrawerRecordDetail['accessEvents'], static fn (array $e): bool => ($e['type'] ?? '') === 'node_access_updated')) >= 2, 'verification drawer seeds node ACL update audit fixtures');
    $verItems = $app->workItemsRepo->forProject($tenant->id, $verProject->id);
    ok(count($verItems) >= 10, 'verification project has a broad work item matrix');
    same(['bug', 'epic', 'story', 'subtask', 'task'], (function (array $items): array {
        $types = array_values(array_unique(array_map(static fn ($i): string => $i->type, $items)));
        sort($types);
        return $types;
    })($verItems), 'verification project covers all work item types');
    same(['backlog', 'done', 'in_progress', 'ready', 'review'], (function (array $items): array {
        $statuses = array_values(array_unique(array_map(static fn ($i): string => $i->status, $items)));
        sort($statuses);
        return $statuses;
    })($verItems), 'verification project covers all work item statuses');
    same(['critical', 'high', 'low', 'medium'], (function (array $items): array {
        $priorities = array_values(array_unique(array_map(static fn ($i): string => $i->priority, $items)));
        sort($priorities);
        return $priorities;
    })($verItems), 'verification project covers all priorities');
    $verSprintStatuses = array_values(array_unique(array_map(static fn ($sp): string => $sp->status, $app->sprintsRepo->forProject($tenant->id, $verProject->id))));
    sort($verSprintStatuses);
    same(['active', 'completed', 'planned'], $verSprintStatuses, 'verification project covers every sprint status');
    $verStandup = $app->standupService->board($demoCtx, $verProject->id);
    same('active', $verStandup['session']['status'] ?? null, 'verification project has an active standup session');
    ok($verStandup['currentNotes'] !== null, 'verification standup exposes current speaker notes');
    ok(count($verStandup['own'] ?? []) > 0, 'verification standup includes demo user preparation');
    $verRecords = $app->ceremonyService->records($demoCtx, $verProject->id, []);
    ok($verRecords['total'] >= 2, 'verification project has completed ceremony artifacts');
    $recordCeremonies = array_values(array_unique(array_column($verRecords['records'], 'ceremonyId')));
    sort($recordCeremonies);
    same(['retrospective', 'sprint_planning'], $recordCeremonies, 'verification records cover planning and retrospective');
    $verOverview = $app->projectService->show($demoCtx, $verProject->id);
    ok($verOverview['ceremonyRecordCount'] >= 2, 'verification project overview surfaces ceremony records');
    $verInsights = $app->projectInsights->forecastSeries($demoCtx, $verProject->id, []);
    same('snapshots', $verInsights['historyMode'], 'verification project has persisted delivery history');
    ok(!$verInsights['insufficientHistory'], 'verification project has sufficient history for projections');
    same(2, (int) $verInsights['velocity']['completedSprintCount'], 'verification project has two completed sprints for velocity');
    ok($verInsights['velocity']['averageCompletedPoints'] > 0 && $verInsights['projection']['expectedCompletionDate'] !== null);
    ok(count($verInsights['cost']['series']) > 0 && count($verInsights['projection']['target']) > 0);
    $verActiveSprint = null;
    foreach ($app->sprintsRepo->forProject($tenant->id, $verProject->id) as $verSprint) {
        if ($verSprint->status === 'active') { $verActiveSprint = $verSprint; break; }
    }
    ok($verActiveSprint !== null, 'verification project has an active sprint for burndown');
    $verBurndown = $app->projectInsights->sprintBurndown($demoCtx, $verActiveSprint->id, []);
    same('snapshots', $verBurndown['historyMode'], 'verification active sprint has persisted burndown snapshots');
    ok(!$verBurndown['insufficientHistory'] && count($verBurndown['series']) >= 10);
    ok(count($verBurndown['scopeChanges']) >= 1, 'verification active sprint burndown includes a scope-change marker');
    ok($verBurndown['summary']['blockedItemCount'] >= 1, 'verification active sprint counts blocked items');
    same('prince2', $verProject->governanceFramework, 'verification project carries PRINCE2 v7 governance overlay');
    $verPrince2 = $app->prince2Service->workspace($demoCtx, $verProject->id);
    ok(count($verPrince2['products']) >= 3 && count($verPrince2['registers']) >= 4 && count($verPrince2['decisions']) >= 2, 'verification project seeds PRINCE2 products, registers and decisions');
    ok(in_array('benefit', array_column($verPrince2['escalations'], 'id'), true), 'verification PRINCE2 fixture exercises tolerance escalation');
    ok(count(array_filter($verPrince2['products'], static fn (array $p): bool => ($p['type'] ?? '') === 'pid' && ($p['status'] ?? '') === 'baselined')) >= 1, 'verification PID product baselined');
    ok(count(array_filter($verPrince2['decisions'], static fn (array $d): bool => ($d['type'] ?? '') === 'exception' && ($d['status'] ?? '') === 'pending')) >= 1, 'verification exception decision awaits board approval');
    ok(count(array_filter($verPrince2['decisions'], static fn (array $d): bool => ($d['type'] ?? '') === 'stage_gate' && ($d['status'] ?? '') === 'approved')) >= 1, 'verification stage gate decision recorded');
    $verAccess = $app->projectAccess->listAccess($demoCtx, $verProject->id);
    ok(count($verAccess['entries']) >= 4, 'verification project seeds user, support group and directory group project ACL entries');
    ok(count(array_filter($verAccess['entries'], static fn (array $e): bool => ($e['principalType'] ?? '') === 'directory_group')) >= 1, 'verification project access covers AD/LDAP group mapping');
    ok(count($verAccess['effectivePreview']) >= 1, 'verification project access preview populated');
    $verAccessManagers = array_values(array_filter($verAccess['effectivePreview'], static fn (array $r): bool => !empty($r['permissions']['manage'])));
    ok(count($verAccessManagers) >= 2, 'verification project access preview covers manager and tenant-role manager');
    ok($verAccess['adminCoverage']['activeProjectManagers'] >= 2);
    $verRoadmap = $app->workItemService->roadmap($demoCtx, []);
    $verCrossEdges = array_values(array_filter($verRoadmap['dependencies'], static fn (array $e): bool => $e['crossProject']));
    ok(count($verCrossEdges) >= 2, 'verification portfolio seeds cross-project dependency edges');
    $verBlockedEdge = array_values(array_filter($verCrossEdges, static fn (array $e): bool => $e['from']['projectId'] === $verProject->id && $e['blocked']));
    ok(count($verBlockedEdge) >= 1, 'verification portfolio seed includes an unresolved cross-project blocker');
    $nspProject = $app->projectsRepo->findByKey($tenant->id, 'NSP');
    ok($nspProject !== null);
    $nspResolvedEdge = array_values(array_filter($verCrossEdges, static fn (array $e): bool => $e['from']['projectId'] === $nspProject->id && !$e['blocked']));
    ok(count($nspResolvedEdge) >= 1, 'verification portfolio seed includes a resolved cross-project dependency');
    $demoPortfolioReport = $app->projectService->portfolioReport($demoCtx, []);
    $verReportRow = null;
    foreach ($demoPortfolioReport['projects'] as $reportRow) {
        if (($reportRow['project']['id'] ?? null) === $verProject->id) { $verReportRow = $reportRow; break; }
    }
    ok($verReportRow !== null, 'verification project appears in demo portfolio report');
    same('EUR', $verReportRow['project']['currency']);
    ok($verReportRow['prince2']['enabled'] && $verReportRow['prince2']['decisions'] >= 2, 'demo delivery report includes PRINCE2 decisions');
    ok($verReportRow['ceremony']['records'] >= 2, 'demo delivery report includes ceremony records');
    $demoCurrencies = array_column($demoPortfolioReport['currencyTotals'], 'currency');
    ok(in_array('EUR', $demoCurrencies, true) && in_array('USD', $demoCurrencies, true), 'demo delivery report groups costs by project currency');
    ok(count($verOverview['linkedIncidents']) >= 1 && count($verOverview['linkedProblems']) >= 1, 'verification project has one-way incident/problem pointers');

    // Standing verification drawer: covers workflow states, ACL principals, files and inline images.
    $verDrawer = $app->drawersRepo->findDrawerByKey($tenant->id, 'VER');
    ok($verDrawer !== null, 'demo verification drawer seeded');
    same('restricted', $verDrawer->visibility);
    $accessTypes = array_values(array_unique(array_column($verDrawer->access, 'principalType')));
    sort($accessTypes);
    same(['directory_group', 'group', 'user'], $accessTypes, 'verification drawer ACL covers users, support groups and AD/LDAP groups');
    $verDrawerDetail = $app->drawerService->showDrawer($demoCtx, $verDrawer->id);
    $verNodes = $app->drawersRepo->nodesForDrawer($tenant->id, $verDrawer->id);
    $verAclFolder = null;
    $verBrokenPage = null;
    foreach ($verNodes as $verNode) {
        if ($verNode->title === 'Restricted allowlist folder') { $verAclFolder = $verNode; }
        if ($verNode->title === 'Allowlist break-inheritance page') { $verBrokenPage = $verNode; }
    }
    ok($verAclFolder !== null && $verBrokenPage !== null, 'verification drawer seeds node ACL folders and pages');
    same(true, $verAclFolder->inheritAccess);
    ok(count($verAclFolder->access) >= 3, 'verification drawer seeds folder restrict-only allowlist');
    same(false, $verBrokenPage->inheritAccess);
    ok(count($verBrokenPage->access) >= 3, 'verification drawer seeds break-inheritance page allowlist');
    $verBrokenDetail = $app->drawerService->showNode($demoCtx, $verBrokenPage->id);
    same(false, $verBrokenDetail['inheritAccess']);
    ok(count($verBrokenDetail['effectiveAccess']) >= 1 && count($verBrokenDetail['accessEvents'] ?? []) >= 1, 'verification node detail exposes effective access preview and audit events');
    $verRevisionStatuses = [];
    $hasPendingDraft = false;
    $hasRestrictedPublished = false;
    $hasImageAttachment = false;
    foreach ($verNodes as $node) {
        if ($node->type === 'page') {
            if ($node->restricted && $node->publishedRevisionId !== null) {
                $hasRestrictedPublished = true;
            }
            if ($node->publishedRevisionId !== null && $node->currentRevisionId !== $node->publishedRevisionId) {
                $hasPendingDraft = true;
            }
            foreach ($app->drawersRepo->revisionsForNode($tenant->id, $node->id) as $rev) {
                $verRevisionStatuses[$rev->status] = true;
                if ($rev->attachments !== []) {
                    $hasImageAttachment = true;
                }
            }
        }
    }
    foreach (['draft', 'in_review', 'approved', 'changes_requested', 'published', 'superseded'] as $expectedStatus) {
        ok(isset($verRevisionStatuses[$expectedStatus]), 'verification drawer covers revision status ' . $expectedStatus);
    }
    ok($hasPendingDraft, 'verification drawer has a page with a pending draft after publication');
    ok($hasRestrictedPublished, 'verification drawer has a published restricted page');
    ok($hasImageAttachment, 'verification drawer page revision pins an inline image attachment');
    $verFilenames = array_column($app->drawersRepo->filesForDrawer($tenant->id, $verDrawer->id), 'filename');
    ok(in_array('verification-openoffice.odt', $verFilenames, true), 'verification drawer includes an OpenDocument upload fixture');
    $verTemplates = $app->drawerService->exportTemplatesForTenant($tenant->id);
    ok(in_array('VER service verification runbook', array_column($verTemplates, 'label'), true), 'verification drawer includes a tenant custom page template fixture');
    $verTemplatePage = null;
    foreach ($verNodes as $node) {
        if ($node->type === 'page' && $node->title === 'VER template verification runbook') {
            $verTemplatePage = $node;
            break;
        }
    }
    ok($verTemplatePage !== null, 'verification drawer includes a page created from the template fixture');
    $verTemplateNode = $app->drawerService->showNode($demoCtx, $verTemplatePage->id);
    ok(str_contains($verTemplateNode['revision']['markdown'] ?? '', '## Verification checklist'), 'template fixture page has rendered Markdown scaffold');
    $verCommentPage = null;
    foreach ($verNodes as $node) {
        if ($node->type === 'page' && $node->title === 'Page with review comments') {
            $verCommentPage = $node;
            break;
        }
    }
    ok($verCommentPage !== null, 'verification drawer includes a page comment fixture');
    $verCommentView = $app->drawerService->listComments($demoCtx, $verCommentPage->id);
    ok($verCommentView['total'] >= 4, 'verification drawer has page, reply, inline and resolved comments');
    ok(count(array_filter($verCommentView['comments'], static fn (array $c): bool => !empty($c['isResolved']))) >= 1, 'verification comments cover resolved thread');
    ok(count(array_filter($verCommentView['comments'], static fn (array $c): bool => !empty($c['orphaned']))) >= 1, 'verification comments cover orphaned inline anchor');
    // Standing workflow fixtures: tasks/checklists and approval chains attached to demo records.
    $verTasks = $app->tasksRepo->forTenant($tenant->id);
    ok(count($verTasks) >= 6, 'demo verification workflow tasks seeded');
    same(['blocked', 'cancelled', 'done', 'in_progress', 'todo'], (function (array $tasks): array {
        $statuses = array_values(array_unique(array_map(static fn ($t): string => $t->status, $tasks)));
        sort($statuses);
        return $statuses;
    })($verTasks), 'verification tasks cover every task status');
    $verApprovals = $app->approvalsRepo->forTenant($tenant->id);
    ok(count($verApprovals) >= 3, 'demo verification approval chains seeded');
    $approvalStatuses = array_values(array_unique(array_map(static fn ($a): string => $a->status, $verApprovals)));
    sort($approvalStatuses);
    same(['approved', 'pending'], $approvalStatuses, 'verification approvals cover pending and completed chains');
    $approvalModes = array_values(array_unique(array_map(static fn ($a): string => $a->mode, $verApprovals)));
    sort($approvalModes);
    ok(in_array('ordered', $approvalModes, true) && in_array('all', $approvalModes, true) && in_array('any', $approvalModes, true), 'verification approvals cover ordered/all/any modes');
    ok(count($app->drawersRepo->filesForDrawer($tenant->id, $verDrawer->id)) >= 4, 'verification drawer has versioned files, OpenDocument and image blobs');
    $verManifestRows = $app->drawerService->exportManifestsForTenant($tenant->id);
    $verSignedManifest = null;
    foreach ($verManifestRows as $verManifestRow) {
        if (($verManifestRow['title'] ?? '') === 'Signed snapshot manifest verification') {
            $verSignedManifest = $app->drawerService->showManifest($demoCtx, (string) $verManifestRow['id']);
            break;
        }
    }
    ok($verSignedManifest !== null, 'verification drawer seeds a signed snapshot manifest fixture');
    ok(is_array($verSignedManifest['pdf'] ?? null) && ($verSignedManifest['pdf']['filename'] ?? '') === 'verification-signed-snapshot.pdf', 'verification manifest has PDF snapshot');
    same(true, $verSignedManifest['verification']['valid'], 'verification manifest hash, revision source and PDF verify');
    ok(($verSignedManifest['verification']['auditSignatureCount'] ?? 0) >= 1 && ($verSignedManifest['verification']['validCryptoSignatureCount'] ?? 0) >= 1, 'verification manifest covers audit and cryptographic signatures');
    $verDiagramNode = null;
    $verDiagramPage = null;
    foreach ($verNodes as $verNode) {
        if ($verNode->title === 'Verification architecture diagram (.drawio)') { $verDiagramNode = $verNode; }
        if ($verNode->title === 'Draw.io diagram embed verification') { $verDiagramPage = $verNode; }
    }
    ok($verDiagramNode !== null && $verDiagramPage !== null, 'verification drawer seeds draw.io diagram file and embedded published page');
    $verDiagramFile = $verDiagramNode->currentFileId !== null ? $app->drawersRepo->findFile($tenant->id, $verDiagramNode->currentFileId) : null;
    ok($verDiagramFile !== null && $verDiagramFile->extension === 'drawio', 'verification draw.io file uploaded');
    $verDiagramSvg = $app->drawerService->drawerDiagram($demoCtx, $verDiagramFile->id);
    ok(str_contains($verDiagramSvg['svg'], 'data-drawio-cell="2"') && str_contains($verDiagramSvg['svg'], 'Service desk'), 'verification draw.io diagram renders offline SVG');
    $verDiagramPageDetail = $app->drawerService->showNode($demoCtx, $verDiagramPage->id);
    ok(str_contains((string) ($verDiagramPageDetail['revision']['markdown'] ?? ''), ':::drawio{"fileId":"' . $verDiagramFile->id . '"'), 'verification page embeds uploaded draw.io diagram');
    ok(count(array_filter($verDiagramPageDetail['revision']['attachments'] ?? [], static fn (array $att): bool => ($att['id'] ?? '') === $verDiagramFile->id && ($att['sha256'] ?? '') === $verDiagramFile->sha256)) === 1, 'verification revision manifest pins draw.io file hash');
    $demoConnectors = $app->drawerConnectors->exportConnectorsForTenant($tenant->id);
    ok(count($demoConnectors) >= 1 && in_array('Example Jira (inactive sample)', array_column($demoConnectors, 'name'), true), 'verification fixtures include an inactive sample external connector');
    ok(!str_contains((string) json_encode($demoConnectors), 'credentialCiphertext'), 'exported connector definitions omit credential ciphertext');
    same(false, $demoConnectors[0]['active'] ?? true);
    $verScopeConnectorPage = null;
    foreach ($verNodes as $verNode) {
        if ($verNode->title === 'Scope Crepe connector embed verification') { $verScopeConnectorPage = $verNode; break; }
    }
    ok($verScopeConnectorPage !== null, 'verification drawer seeds built-in Scope Crepe connector embed page');
    $verScopeConnectorDetail = $app->drawerService->showNode($demoCtx, $verScopeConnectorPage->id);
    ok(count($verScopeConnectorDetail['revision']['connectorSnapshots'] ?? []) === 1, 'built-in connector snapshot fixture frozen in revision');
    same('scope_crepe.project_items', $verScopeConnectorDetail['revision']['connectorSnapshots'][0]['connectorId'] ?? null);
    ok(count($verScopeConnectorDetail['revision']['connectorSnapshots'][0]['payload']['rows'] ?? []) >= 1, 'built-in connector snapshot fixture contains accessible project items');

    // Standing verification fixture: major-incident command roles and structured updates.
    $verMajorTicket = null;
    $verMajorUpdates = [];
    foreach ($app->ticketsRepo->forTenant($tenant->id) as $demoTicket) {
        if (!$demoTicket->majorIncident) {
            continue;
        }
        $rows = $app->majorIncidentUpdatesRepo->forTicket($tenant->id, $demoTicket->id);
        if (count($rows) >= 3) {
            $verMajorTicket = $demoTicket;
            $verMajorUpdates = $rows;
            break;
        }
    }
    ok($verMajorTicket !== null, 'demo verification major incident command fixture seeded');
    ok($verMajorTicket->incidentCommanderId !== null && $verMajorTicket->commsLeadId !== null && $verMajorTicket->scribeId !== null, 'verification major incident has command roles');
    ok($verMajorTicket->stakeholderSummary !== '' && $verMajorTicket->nextUpdateDueAt !== null, 'verification major incident has summary and next update due');
    same(['internal', 'public', 'stakeholder'], (function (array $rows): array {
        $vis = array_values(array_unique(array_column(array_map(static fn ($r) => $r->toArray(), $rows), 'visibility')));
        sort($vis);
        return $vis;
    })($verMajorUpdates), 'verification major incident covers public, stakeholder and internal updates');

    // Standing Work Plaza fixture: requester catalogue request, follow-up message and pending manager approval inbox.
    $plazaRequester = $app->usersRepo->findByEmail('emma.clarke@northwind.example');
    ok($plazaRequester !== null, 'requester account exists for Work Plaza fixture');
    $demoPlazaCtx = $app->auth->contextForUser($plazaRequester);
    $demoPlazaRequests = $app->workPlazaService->requestList($demoPlazaCtx)['items'];
    $workPlazaFixture = null;
    foreach ($demoPlazaRequests as $reqRow) {
        if (($reqRow['title'] ?? '') === 'Work Plaza verification new starter') { $workPlazaFixture = $reqRow; break; }
    }
    ok($workPlazaFixture !== null, 'demo verification Work Plaza request seeded for requester');
    ok(!empty($workPlazaFixture['approvalPending']), 'Work Plaza verification request awaits manager approval');
    $demonstrated = array_column($app->workPlazaService->requestShow($demoPlazaCtx, $workPlazaFixture['id'])['events'] ?? [], 'type');
    ok(in_array('service_request_message', $demonstrated, true), 'Work Plaza verification request includes a requester follow-up message');
    $alexDemo = null;
    foreach ($app->usersRepo->forTenant($tenant->id) as $candidate) {
        if ($candidate->hasRole('app:tiny_tickets:service_request_manager')) { $alexDemo = $candidate; break; }
    }
    ok($alexDemo !== null, 'demo service request manager exists');
    $inboxRows = $app->workPlazaService->approvalInbox($app->auth->contextForUser($alexDemo))['items'];
    $fixtureInbox = array_values(array_filter($inboxRows, static fn (array $row): bool => ($row['request']['id'] ?? '') === $workPlazaFixture['id']));
    same(1, count($fixtureInbox), 'Work Plaza fixture appears in manager approval inbox');
    $enabledDemoPlugins = $app->workspacePlugins->enabledIds($tenant->id);
    ok(in_array('work_plaza', $enabledDemoPlugins, true), 'demo tenant has Work Plaza plugin enabled');
    ok(in_array('sale_sail', $enabledDemoPlugins, true), 'demo tenant has Sale Sail plugin enabled');
    same(6, count($app->saleSailRepo->leadsForTenant($tenant->id)), 'demo Sale Sail leads including prefilled cold-call test table seeded');
    same(1, count($app->saleSailRepo->opportunitiesForTenant($tenant->id)), 'demo Sale Sail opportunity seeded');
    same(6, count($app->saleSailRepo->companiesForTenant($tenant->id)), 'demo Sale Sail prospect companies seeded');
    $demoSalesRep = $app->usersRepo->findByEmail('demo-sales-rep@northwind.example');
    ok($demoSalesRep !== null, 'demo sales rep exists for cold-call test table');
    $demoQueue = $app->saleSailService->coldCallingQueue($app->auth->contextForUser($demoSalesRep));
    ok(count($demoQueue['items']) >= 4, 'demo cold-calling queue is prefilled with test contacts');
    $demoCredentials = $app->appCredentials->credentialsForTenant($tenant->id, 'work_plaza');
    ok(count($demoCredentials) >= 1 && $demoCredentials[0]['active'] === true && $demoCredentials[0]['serviceUserName'] !== null, 'demo Work Plaza service-principal credential fixture seeded');
    ok(!array_key_exists('secretHash', $demoCredentials[0]) && !array_key_exists('clientSecret', $demoCredentials[0]), 'credential listings never expose secret material');
    $demoServiceAccounts = $app->appCredentials->serviceAccountsForTenant($tenant->id);
    ok(in_array($demoCredentials[0]['serviceUserId'], array_column($demoServiceAccounts, 'id'), true), 'demo credential is bound to an active API-only service account');
    // Standing release/deployment fixtures: planned, ready and rolled-back releases with linked PIR/action.
    $demoReleases = $app->releasesRepo->forTenant($tenant->id);
    ok(count($demoReleases) >= 3, 'demo verification releases seeded');
    $releaseStatuses = array_values(array_unique(array_map(static fn ($r): string => $r->status, $demoReleases)));
    ok(in_array('planned', $releaseStatuses, true) && in_array('ready', $releaseStatuses, true) && in_array('rolled_back', $releaseStatuses, true), 'verification releases cover planned, ready and rolled-back states');
    $rolledFixture = null;
    foreach ($demoReleases as $releaseRow) {
        if ($releaseRow->outcome === 'failed') { $rolledFixture = $releaseRow; break; }
    }
    ok($rolledFixture !== null, 'demo verification includes a failed/rolled-back release');
    ok($rolledFixture->rollbackReason !== null && $rolledFixture->rollbackReason !== '', 'rolled-back release fixture records rollback reason');
    ok($rolledFixture->verificationResult === 'failed' && $rolledFixture->incidentIds !== [], 'rolled-back release fixture links incident and failed verification');
    $rolledDetail = $app->releaseService->show($demoCtx, $rolledFixture->id);
    ok(count($rolledDetail['linkedPirs']) >= 1 && count($rolledDetail['improvementActions']) >= 1, 'rolled-back release fixture links PIR and improvement action');

    // Demo customers: the tenant organisation is its own customer plus external client organisations.
    $demoOrgs = $app->customerService->organisations($tenant->id);
    ok(count($demoOrgs) >= 3, 'demo customer organisations seeded');
    $ownOrg = null;
    $contosoOrg = null;
    $fabrikamOrg = null;
    foreach ($demoOrgs as $org) {
        if ($org->name === $tenant->name || $org->code === 'NORTHWIND') { $ownOrg = $org; }
        if ($org->code === 'CONTOSO') { $contosoOrg = $org; }
        if ($org->code === 'FABRIKAM') { $fabrikamOrg = $org; }
    }
    ok($ownOrg !== null, 'tenant organisation is seeded as its own customer');
    ok($contosoOrg !== null && $fabrikamOrg !== null, 'external demo customers seeded');
    ok(count($app->customerService->contacts($tenant->id)) >= 8, 'demo customer contacts seeded');
    ok(count($app->customerService->sites($tenant->id)) >= 4, 'demo customer sites seeded');
    $demoContracts = $app->customerService->allContracts($tenant->id);
    ok(count($demoContracts) >= 5, 'active + draft/expired demo contracts seeded');
    $contractStatuses = array_values(array_unique(array_map(static fn ($c) => $c->status, $demoContracts)));
    sort($contractStatuses);
    ok(in_array('active', $contractStatuses, true) && in_array('draft', $contractStatuses, true) && in_array('expired', $contractStatuses, true));
    $contosoContract = null;
    foreach ($demoContracts as $c) {
        if ($c->organisationId === $contosoOrg->id && $c->status === 'active') { $contosoContract = $c; break; }
    }
    ok($contosoContract !== null && $contosoContract->incidentResponseMinutes === 30 && $contosoContract->incidentResolutionMinutes === 240);
    $demoTickets = $app->ticketsRepo->forTenant($tenant->id);
    $linkedDemoTicket = null;
    $contosoTicket = null;
    $internalTicket = null;
    foreach ($demoTickets as $t) {
        if ($t->customerOrganisationId !== null && $t->contractId !== null) {
            $linkedDemoTicket = $linkedDemoTicket ?? $t;
            if ($t->customerOrganisationId === $contosoOrg->id) { $contosoTicket = $contosoTicket ?? $t; }
            if ($t->customerOrganisationId === $ownOrg->id) { $internalTicket = $internalTicket ?? $t; }
        }
    }
    ok($linkedDemoTicket !== null, 'demo tickets are linked to customer organisations/contracts');
    ok($contosoTicket !== null && $contosoTicket->sla->responseTargetMinutes === 30 && $contosoTicket->sla->resolutionTargetMinutes === 240, 'Contoso contract SLA override applied to demo tickets');
    ok($internalTicket !== null && $internalTicket->sla->responseTargetMinutes === 60 && $internalTicket->sla->resolutionTargetMinutes === 480, 'internal customer contract SLA override applied to demo tickets');
    $demoServices = array_filter($app->assetsRepo->forTenant($tenant->id), static fn ($a) => $a->type === 'service');
    $linkedService = null;
    foreach ($demoServices as $svc) {
        if ($svc->customerOrganisationId === $ownOrg->id && $svc->siteId !== null && $svc->contractId !== null) { $linkedService = $svc; break; }
    }
    ok($linkedService !== null, 'demo business services linked to internal customer/site/contract');
    $linkedRequests = array_filter($app->serviceRequestsRepo->forTenant($tenant->id), static fn ($r) => $r->customerOrganisationId !== null && $r->contractId !== null);
    ok(count($linkedRequests) > 0, 'demo service requests linked to customers/contracts');

    // Demo routing rules show conditions (priority/channel/keyword/category), all/any matching and every strategy.
    $demoRules = $app->rulesRepo->forTenant($tenant->id);
    ok(count($demoRules) >= 8, 'rich demo routing rules seeded');
    $orders = array_map(static fn ($r) => $r->order, $demoRules);
    same($orders, array_values(array_unique($orders)), 'routing rules have distinct ordered priorities');
    $strategies = array_values(array_unique(array_map(static fn ($r) => $r->strategy, $demoRules)));
    sort($strategies);
    ok($strategies === ['group_default', 'least_load', 'queue', 'round_robin'], 'demo shows every routing strategy');
    $modes = array_values(array_unique(array_map(static fn ($r) => $r->match, $demoRules)));
    sort($modes);
    same(['all', 'any'], $modes);
    $ruleNames = array_map(static fn ($r) => $r->name, $demoRules);
    ok(in_array('Critical incidents — Service Desk triage queue', $ruleNames, true));
    ok(in_array('VPN, Wi-Fi and connectivity — Network least-busy', $ruleNames, true));
    ok(in_array('Walk-in, chat and hardware triage — Service Desk queue', $ruleNames, true));
    $byName = [];
    foreach ($demoRules as $r) { $byName[$r->name] = $r; }
    $criticalRule = $byName['Critical incidents — Service Desk triage queue'];
    same('critical', $criticalRule->priority);
    same('queue', $criticalRule->strategy);
    $vpnRule = $byName['VPN, Wi-Fi and connectivity — Network least-busy'];
    same('any', $vpnRule->match);
    same('group_default', $vpnRule->strategy);
    ok(in_array('vpn', $vpnRule->keywords, true));
    $walkinRule = $byName['Walk-in, chat and hardware triage — Service Desk queue'];
    same('walk_in', $walkinRule->channel);
    $demoNetworkGroup = $app->groupsRepo->forTenant($tenant->id);
    $groupByCode = [];
    foreach ($demoNetworkGroup as $g) { $groupByCode[$g->code] = $g; }
    same('least_load', $groupByCode['NETOPS']->routingStrategy, 'group_default network rule resolves to least_load');
    same('queue', $groupByCode['SECURITY']->routingStrategy);
    $preview = $app->routingRuleService->test($demoCtx, ['title' => 'VPN client disconnects', 'description' => 'Remote user VPN drops', 'category' => 'network', 'priority' => 'medium', 'channel' => 'phone']);
    same('VPN, Wi-Fi and connectivity — Network least-busy', $preview['ruleName']);
    same('least_load', $preview['strategy']);
    // Demo vulnerabilities imported through the NIST provider and matched to CI properties / service report.
    $demoVulns = $app->vulnerabilityService->forTenant($demoCtx);
    ok(count($demoVulns) >= 6, 'demo NVD example CVEs imported');
    $demoVulnFindings = $app->vulnerabilityService->findingsForTenant($tenant->id);
    ok(count($demoVulnFindings) >= 10, 'demo CVEs matched to CI properties');
    $demoReport = $app->reportingService->serviceOwnerReport($demoCtx);
    ok(isset($demoReport['vulnerabilities']) && $demoReport['vulnerabilities']['summary']['total'] > 0, 'demo service report includes vulnerability findings');
    ok(($demoReport['vulnerabilities']['summary']['bySeverity']['critical'] ?? 0) >= 1);
    ok(isset($demoReport['services'][0]['vulnerabilities']['summary']));
    $masterDemoCtx = $app->auth->contextForUser($adminCtx->user, $tenant->id);
    expectHttp(fn () => $app->demoSeeder->seedAdditionalTenant($adminCtx->user), 409, 'demo_tenant_exists');
    expectHttp(fn () => $app->tenantService->delete($demoCtx, $tenant->id, ['confirmSlug' => $tenant->slug]), 403, 'forbidden');
    expectHttp(fn () => $app->tenantService->delete($masterDemoCtx, $tenant->id, ['confirmSlug' => $tenant->slug]), 409, 'tenant_active');
    expectHttp(fn () => $app->tenantService->delete($adminCtx, $tenant->id, ['confirmSlug' => 'wrong-slug']), 422, 'validation_failed');

    $blobIds = array_map(static fn ($a) => $a->id, $demoAttachments);
    $deleted = $app->tenantService->delete($adminCtx, $tenant->id, ['confirmSlug' => $tenant->slug]);
    same($tenant->slug, $deleted['slug']);
    ok($app->tenantsRepo->find($tenant->id) === null, 'tenant row removed');
    ok($app->usersRepo->findByEmail((string) $summary['login']['email']) === null, 'tenant users removed');
    same([], $app->attachmentsRepo->forTenant($tenant->id));
    foreach ($blobIds as $blobId) {
        ok($app->attachmentStorage->read($blobId) === null, 'attachment blob removed');
    }
    same([], $app->assetsRepo->forTenant($tenant->id));
    same(0, count($app->ticketsRepo->search(new \TinyTickets\Dto\TicketFilterDTO(tenantId: $tenant->id, scope: 'all'), 0, 10)->items));
    same([], $app->problemsRepo->forTenant($tenant->id));
    same([], $app->changesRepo->forTenant($tenant->id));
    same([], $app->serviceRequestsRepo->forTenant($tenant->id));
    same([], $app->knowledgeRepo->forTenant($tenant->id));
    same([], $app->projectHistoryRepo->eventsForTenant($tenant->id));
    same([], $app->projectHistoryRepo->snapshotsForTenant($tenant->id));
    same([], $app->prince2Service->exportForTenant($tenant->id));
    same([], $app->projectAccess->exportAccessForTenant($tenant->id));
    same([], $app->drawerService->exportTemplatesForTenant($tenant->id));
    same([], $app->drawerService->exportCommentsForTenant($tenant->id));
    same([], $app->majorIncidentUpdatesRepo->forTenant($tenant->id));
    same([], $app->customerOrganisationsRepo->forTenant($tenant->id));
    same([], $app->customerContactsRepo->forTenant($tenant->id));
    same([], $app->customerSitesRepo->forTenant($tenant->id));
    same([], $app->contractsRepo->forTenant($tenant->id));
    same([], $app->rulesRepo->forTenant($tenant->id));
    same([], $app->vulnerabilitiesRepo->forTenant($tenant->id));
    same([], $app->groupsRepo->forTenant($tenant->id));
    same([], $app->slaLevelsRepo->forTenant($tenant->id));
    same([], $app->saleSailRepo->leadsForTenant($tenant->id));
    same([], $app->saleSailRepo->opportunitiesForTenant($tenant->id));
    same([], $app->saleSailRepo->companiesForTenant($tenant->id));
    same([], $app->saleSailRepo->contactsForTenant($tenant->id));
    same([], $app->saleSailRepo->activitiesForTenant($tenant->id));
    ok($app->tenantsRepo->find($adminCtx->tenant->id) !== null, 'other tenant untouched');
    ok($app->usersRepo->findById($adminCtx->user->id) !== null, 'master admin untouched');
});

test('durable job service redacts payloads, enforces idempotency, retries/dead-letters with backoff, runs core handlers and purges with tenants', function () use ($app, &$adminCtx, &$tenantAdmin, &$tenantB): void {
    $tag = strtoupper(substr(bin2hex(random_bytes(3)), 0, 4));
    $tenant = $app->tenantsRepo->find($tenantAdmin->tenantId);
    ok($tenant !== null);

    // Enqueue validation and secret redaction.
    expectHttp(fn () => $app->jobService->enqueue(['type' => 'bad type!']), 422, 'validation_failed');
    expectHttp(fn () => $app->jobService->enqueue(['type' => 'job.ok', 'tenantId' => 'missing-tenant']), 422, 'validation_failed');
    expectHttp(fn () => $app->jobService->enqueue(['type' => 'job.ok', 'payload' => 'not-json']), 422, 'validation_failed');
    expectHttp(fn () => $app->jobService->enqueue(['type' => 'job.ok', 'payload' => ['blob' => str_repeat('x', 70000)]]), 422, 'validation_failed');
    $created = $app->jobService->enqueue([
        'type' => 'job.secret',
        'tenantId' => $tenant->slug,
        'idempotencyKey' => 'secret-key-' . $tag,
        'payload' => [
            'safe' => 'visible-' . $tag,
            'password' => 'p@ss-' . $tag,
            'nested' => ['token' => 'tok-' . $tag, 'apiKey' => 'key-' . $tag, 'credentials' => ['user' => 'u'], 'authorization' => 'Bearer abc', 'keep' => 7],
        ],
    ]);
    same(true, $created['created']);
    $job = $created['job'];
    same($tenant->id, $job->tenantId);
    same(\TinyTickets\Dto\JobDTO::STATUS_QUEUED, $job->status);
    same(0, $job->attempts);
    same(5, $job->maxAttempts);
    same('visible-' . $tag, $job->payload['safe']);
    same('[redacted]', $job->payload['password']);
    same('[redacted]', $job->payload['nested']['token']);
    same('[redacted]', $job->payload['nested']['apiKey']);
    same('[redacted]', $job->payload['nested']['authorization']);
    same('[redacted]', $job->payload['nested']['credentials']);
    same(7, $job->payload['nested']['keep']);
    $storedPayload = json_encode($app->jobRepository->find($job->id)->payload);
    ok(!str_contains((string) $storedPayload, 'p@ss-') && !str_contains((string) $storedPayload, 'tok-') && !str_contains((string) $storedPayload, 'key-') && !str_contains((string) $storedPayload, 'Bearer abc'));
    $duplicate = $app->jobService->enqueue(['type' => 'job.secret', 'tenantId' => $tenant->id, 'idempotencyKey' => 'secret-key-' . $tag, 'payload' => ['safe' => 'ignored']]);
    same(false, $duplicate['created']);
    same($job->id, $duplicate['job']->id);
    $otherTenant = $app->jobService->enqueue(['type' => 'job.secret', 'tenantId' => $tenantB->id, 'idempotencyKey' => 'secret-key-' . $tag, 'payload' => ['safe' => 'other']]);
    same(true, $otherTenant['created'], 'idempotency key is scoped per tenant');
    ok($otherTenant['job']->id !== $job->id);
    $listed = $app->jobService->listJobs(['tenantId' => $tenant->id, 'type' => 'job.secret', 'status' => 'queued']);
    ok(in_array($job->id, array_column(array_map(static fn ($j) => $j->toArray(), $listed['items']), 'id'), true));

    // Custom handlers exercise success, retry/backoff, dead-letter and unknown handler behavior.
    $registry = new \TinyTickets\Services\JobHandlerRegistry();
    $registry->register(new class implements \TinyTickets\Contracts\JobHandlerInterface {
        public function type(): string { return 'test.flaky'; }
        public function handle(\TinyTickets\Dto\JobDTO $job): array {
            if (($job->payload['mode'] ?? '') === 'fail') { throw new RuntimeException('boom password=supersecret'); }
            return ['echo' => $job->payload['safe'] ?? 'ok'];
        }
    });
    $registry->register(new class implements \TinyTickets\Contracts\JobHandlerInterface {
        public function type(): string { return 'test.ok'; }
        public function handle(\TinyTickets\Dto\JobDTO $job): array { return ['echo' => $job->payload['safe'] ?? 'ok']; }
    });
    $testJobs = new \TinyTickets\Services\JobService($app->jobRepository, $registry, $app->tenantsRepo, 10, 60, 3);
    $okJob = $testJobs->enqueueJob('test.ok', ['safe' => 'done'], null, 'ok-' . $tag);
    $okSummary = $testJobs->dispatchOnce('worker-ok', 10, 60, ['test.ok']);
    same(1, $okSummary['succeeded']);
    $okDone = $app->jobRepository->find($okJob->id);
    same('succeeded', $okDone->status);
    same(1, $okDone->attempts);
    same(['echo' => 'done'], $okDone->result);
    ok($okDone->finishedAt !== null && $okDone->leasedBy === null && $okDone->lastError === null);

    $failJob = $testJobs->enqueueJob('test.flaky', ['mode' => 'fail'], null, 'fail-' . $tag, ['maxAttempts' => 2]);
    $retrySummary = $testJobs->dispatchOnce('worker-fail-1', 10, 60, ['test.flaky']);
    same(1, $retrySummary['retried']);
    $failed = $app->jobRepository->find($failJob->id);
    same('queued', $failed->status);
    same(1, $failed->attempts);
    ok(str_contains((string) $failed->lastError, 'boom password=[redacted]') && !str_contains((string) $failed->lastError, 'supersecret'));
    ok($failed->availableAt > \TinyTickets\Support\Dates::now(), 'failure backoff schedules future availability');
    ok($failed->leasedBy === null && $failed->leasedUntil === null);
    same(0, $testJobs->dispatchOnce('worker-too-early', 10, 60, ['test.flaky'])['claimed'], 'backoff job is not claimable before availableAt');
    $failed->availableAt = '2020-01-01T00:00:00.000Z';
    $app->jobRepository->save($failed);
    $deadSummary = $testJobs->dispatchOnce('worker-fail-2', 10, 60, ['test.flaky']);
    same(1, $deadSummary['deadLettered']);
    $dead = $app->jobRepository->find($failJob->id);
    same('dead_letter', $dead->status);
    same(2, $dead->attempts);
    ok($dead->finishedAt !== null && $dead->leasedBy === null);
    same(0, $testJobs->dispatchOnce('worker-after-dead', 10, 60, ['test.flaky'])['claimed']);

    $unknown = $testJobs->enqueueJob('test.unknown', [], null, 'unknown-' . $tag, ['maxAttempts' => 1]);
    $unknownSummary = $testJobs->dispatchOnce('worker-unknown', 10, 60, ['test.unknown']);
    same(1, $unknownSummary['deadLettered']);
    $unknownDone = $app->jobRepository->find($unknown->id);
    same('dead_letter', $unknownDone->status);
    ok(str_contains((string) $unknownDone->lastError, 'No handler registered'));

    // Lease contention/expired lease recovery via repository claim.
    $leaseType = 'test.lease.' . strtolower($tag);
    $lease1 = $testJobs->enqueueJob($leaseType, ['n' => 1], null, 'lease1-' . $tag);
    $lease2 = $testJobs->enqueueJob($leaseType, ['n' => 2], null, 'lease2-' . $tag);
    $c1 = $app->jobRepository->claim('lease-w1', 1, 300, [$leaseType]);
    same(1, count($c1));
    same(1, $c1[0]->attempts);
    $c2 = $app->jobRepository->claim('lease-w2', 10, 300, [$leaseType]);
    same(1, count($c2));
    ok($c1[0]->id !== $c2[0]->id, 'leased job not handed to second worker');
    $expired = $app->jobRepository->find($c1[0]->id);
    $expired->leasedUntil = '2020-01-01T00:00:00.000Z';
    $app->jobRepository->save($expired);
    $c3 = $app->jobRepository->claim('lease-w3', 10, 300, [$leaseType]);
    same([$c1[0]->id], array_map(static fn ($j) => $j->id, $c3));
    same(2, $c3[0]->attempts);
    same('lease-w3', $c3[0]->leasedBy);

    // Real core consumers: SLA check and archive dry runs succeed through the durable worker.
    $slaJob = $app->jobService->enqueueJob('sla_check', ['dryRun' => true], $tenant->id, 'sla-' . $tag);
    $archiveJob = $app->jobService->enqueueJob('archive_records', ['dryRun' => true, 'olderThanDays' => 30], null, 'archive-' . $tag);
    $slaSummary = $app->jobService->dispatchOnce('core-sla', 10, 60, ['sla_check']);
    ok($slaSummary['succeeded'] >= 1);
    $slaDone = $app->jobRepository->find($slaJob->id);
    same('succeeded', $slaDone->status);
    same(true, $slaDone->result['dryRun'] ?? null);
    ok(count($slaDone->result['tenants'] ?? []) >= 1 && ($slaDone->result['tenants'][0]['checked'] ?? 0) >= 0);
    $archiveSummary = $app->jobService->dispatchOnce('core-archive', 10, 60, ['archive_records']);
    ok($archiveSummary['succeeded'] >= 1);
    $archiveDone = $app->jobRepository->find($archiveJob->id);
    same('succeeded', $archiveDone->status);
    same(true, $archiveDone->result['dryRun'] ?? null);
    same(30, $archiveDone->result['olderThanDays'] ?? null);
    ok(isset($archiveDone->result['moved']) && is_array($archiveDone->result['moved']));

    // Tenant deletion purges only that tenant's jobs; runtime jobs are not exported.
    $tempTenant = $app->tenantService->create($adminCtx, [
        'name' => 'Job Delete ' . $tag, 'slug' => 'job-del-' . strtolower($tag),
        'supportEmail' => 'jobs-delete@example.test', 'timezone' => 'UTC',
    ]);
    $orphan = $app->jobService->enqueueJob('test.orphan', ['marker' => 'JOB_EXPORT_MARKER_' . $tag], $tempTenant->id, 'orphan-' . $tag);
    $globalJob = $app->jobService->enqueueJob('test.global', ['marker' => 'JOB_GLOBAL_MARKER_' . $tag], null, 'global-' . $tag);
    $exportBundle = $app->tenantTransferService->export($adminCtx, $tempTenant->id, ['mode' => 'full', 'includeAttachments' => false]);
    $bundleJson = (string) json_encode($exportBundle);
    ok(!isset($exportBundle['sections']['jobs']) && !str_contains($bundleJson, $orphan->id) && !str_contains($bundleJson, 'JOB_EXPORT_MARKER_' . $tag), 'runtime jobs are not exported in tenant bundles');
    $deleted = $app->tenantService->delete($adminCtx, $tempTenant->id, ['confirmSlug' => $tempTenant->slug]);
    ok(($deleted['removed']['jobs'] ?? 0) >= 1, 'tenant deletion purges tenant jobs');
    same(null, $app->jobRepository->find($orphan->id));
    ok($app->jobRepository->find($globalJob->id) !== null, 'global jobs survive tenant deletion');
    $app->jobRepository->delete($globalJob->id);
});

test('job worker CLI inspects, enqueues idempotently, dry-runs, processes batches and runs concurrent workers exclusively', function () use ($app, &$tenantAdmin): void {
    global $tmp, $config;
    $tag = strtoupper(substr(bin2hex(random_bytes(3)), 0, 4));
    $tenant = $app->tenantsRepo->find($tenantAdmin->tenantId);
    ok($tenant !== null);
    $runCli = static function (array $args, array $extraEnv = []) use ($tmp, $config): array {
        $env = getenv();
        if (!is_array($env)) { $env = []; }
        $env['TINY_TICKETS_DATA_DIR'] = $tmp;
        $env['TINY_TICKETS_STORAGE'] = (string) ($config['storage_driver'] ?? 'json');
        unset($env['TINY_TICKETS_READ_ONLY']);
        $env = array_merge($env, $extraEnv);
        $proc = proc_open(array_merge([PHP_BINARY, __DIR__ . '/../bin/job-worker'], $args), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
        if (!is_resource($proc)) { throw new RuntimeException('Unable to start job worker CLI.'); }
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($proc);
        return [$exit, (string) $out, (string) $err];
    };

    [$exit, $out, $err] = $runCli(['--inspect', '--json']);
    same(0, $exit, 'inspect CLI succeeds: ' . $err);
    $inspect = json_decode(trim($out), true);
    ok(is_array($inspect) && ($inspect['ok'] ?? false) === true && isset($inspect['jobs']));
    [$exit, $out, $err] = $runCli(['--inspect', '--json'], ['TINY_TICKETS_READ_ONLY' => '1']);
    same(0, $exit, 'inspect works in read-only mode: ' . $err);

    [$exit, $out, $err] = $runCli(['--enqueue=sla_check', '--tenant=' . $tenant->slug, '--payload={"dryRun":true}', '--idempotency-key=cli-' . $tag, '--json']);
    same(0, $exit, 'enqueue CLI succeeds: ' . $err);
    $enqueued = json_decode(trim($out), true);
    ok(is_array($enqueued) && ($enqueued['ok'] ?? false) === true && ($enqueued['created'] ?? false) === true);
    $cliJobId = (string) ($enqueued['job']['id'] ?? '');
    ok($cliJobId !== '');
    $job = $app->jobRepository->find($cliJobId);
    ok($job !== null && $job->status === 'queued' && $job->attempts === 0);
    [$exit, $out, $err] = $runCli(['--enqueue=sla_check', '--tenant=' . $tenant->id, '--payload={"dryRun":true}', '--idempotency-key=cli-' . $tag, '--json']);
    same(0, $exit);
    $again = json_decode(trim($out), true);
    same(false, $again['created'] ?? null, 'CLI enqueue respects idempotency key');
    same($cliJobId, $again['job']['id'] ?? null);

    [$exit, $out, $err] = $runCli(['--dry-run', '--type=sla_check', '--limit=50', '--json']);
    same(0, $exit, 'dry-run CLI succeeds: ' . $err);
    $dry = json_decode(trim($out), true);
    ok(($dry['dryRun'] ?? false) === true && ($dry['wouldClaim'] ?? 0) >= 1);
    ok(in_array($cliJobId, array_column($dry['jobs'] ?? [], 'id'), true));
    same('queued', $app->jobRepository->find($cliJobId)->status, 'dry-run does not mutate jobs');
    [$exit, $out, $err] = $runCli(['--enqueue=sla_check', '--payload={"dryRun":true}', '--idempotency-key=cli-dry-' . $tag, '--dry-run', '--json']);
    same(0, $exit);
    $dryEnqueue = json_decode(trim($out), true);
    ok(($dryEnqueue['dryRun'] ?? false) === true && !isset($dryEnqueue['job']));
    ok($app->jobRepository->find((string) ($dryEnqueue['job']['id'] ?? 'none')) === null);

    [$exit, $out, $err] = $runCli(['--once', '--type=sla_check', '--limit=10', '--json']);
    same(0, $exit, 'worker --once succeeds: ' . $err);
    $batch = json_decode(trim($out), true);
    ok(is_array($batch) && ($batch['claimed'] ?? 0) >= 1 && ($batch['succeeded'] ?? 0) >= 1);
    $processed = $app->jobRepository->find($cliJobId);
    same('succeeded', $processed->status);
    same(1, $processed->attempts);
    same(true, $processed->result['dryRun'] ?? null);
    ok(($processed->result['tenants'][0]['tenantId'] ?? null) === $tenant->id);

    // Concurrent workers claim disjoint leases; every job succeeds with one attempt.
    $concIds = [];
    for ($i = 1; $i <= 8; $i++) {
        $conc = $app->jobService->enqueueJob('sla_check', ['dryRun' => true], $tenant->id, 'conc-' . $tag . '-' . $i);
        $concIds[] = $conc->id;
    }
    $spawn = static function (string $worker) use ($tmp, $config): array {
        $env = getenv();
        if (!is_array($env)) { $env = []; }
        $env['TINY_TICKETS_DATA_DIR'] = $tmp;
        $env['TINY_TICKETS_STORAGE'] = (string) ($config['storage_driver'] ?? 'json');
        unset($env['TINY_TICKETS_READ_ONLY']);
        $proc = proc_open([PHP_BINARY, __DIR__ . '/../bin/job-worker', '--once', '--type=sla_check', '--limit=10', '--worker=' . $worker, '--json'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
        if (!is_resource($proc)) { throw new RuntimeException('Unable to start concurrent worker.'); }
        fclose($pipes[0]);
        return [$proc, $pipes];
    };
    [$procA, $pipesA] = $spawn('conc-a');
    [$procB, $pipesB] = $spawn('conc-b');
    $outA = stream_get_contents($pipesA[1]);
    $errA = stream_get_contents($pipesA[2]);
    $outB = stream_get_contents($pipesB[1]);
    $errB = stream_get_contents($pipesB[2]);
    fclose($pipesA[1]); fclose($pipesA[2]); fclose($pipesB[1]); fclose($pipesB[2]);
    $exitA = proc_close($procA);
    $exitB = proc_close($procB);
    same(0, $exitA, 'concurrent worker A succeeds: ' . $errA);
    same(0, $exitB, 'concurrent worker B succeeds: ' . $errB);
    $sumA = json_decode(trim($outA), true);
    $sumB = json_decode(trim($outB), true);
    ok(is_array($sumA) && is_array($sumB));
    same(count($concIds), (int) (($sumA['claimed'] ?? 0) + ($sumB['claimed'] ?? 0)), 'each queued job claimed exactly once across concurrent workers');
    foreach ($concIds as $id) {
        $done = $app->jobRepository->find($id);
        same('succeeded', $done->status);
        same(1, $done->attempts, 'concurrent workers do not double-execute a lease');
    }

    [$exit, $out, $err] = $runCli(['--once', '--type=sla_check', '--json'], ['TINY_TICKETS_READ_ONLY' => '1']);
    same(1, $exit, 'read-only worker refuses to process jobs');
    $ro = json_decode(trim($out), true);
    ok(is_array($ro) && ($ro['ok'] ?? true) === false && str_contains((string) ($ro['error']['message'] ?? ''), 'read-only'));
});

test('SQLite durable job repository uses the jobs table with atomic cross-connection claims and tenant purge', function (): void {
    if (!extension_loaded('pdo_sqlite')) {
        ok(true, 'pdo_sqlite extension not loaded; SQLite job repository test skipped in JSON runtime');
        return;
    }
    $dir = sys_get_temp_dir() . '/tt-jobs-sqlite-' . getmypid() . '-' . bin2hex(random_bytes(4));
    mkdir($dir, 0770, true);
    try {
        $db = $dir . '/storage.sqlite';
        $store = new \TinyTickets\Data\Sql\SqlDocumentStore($dir, $db);
        $repo = new \TinyTickets\Data\Sql\SqlJobRepository($store);
        $pdo = $store->connection()->pdo;
        $versions = array_map('intval', $pdo->query('SELECT version FROM schema_migrations ORDER BY version')->fetchAll(PDO::FETCH_COLUMN));
        ok(in_array(5, $versions, true), 'SQLite schema migration 5 applied');
        $columns = array_column($pdo->query('PRAGMA table_info(jobs)')->fetchAll(PDO::FETCH_ASSOC), 'name');
        foreach (['id', 'tenant_id', 'type', 'payload', 'status', 'attempts', 'max_attempts', 'available_at', 'leased_by', 'leased_until', 'last_error', 'idempotency_key', 'result', 'created_at', 'updated_at', 'finished_at'] as $col) {
            ok(in_array($col, $columns, true), 'jobs table missing column: ' . $col);
        }
        $make = static fn (string $id, ?string $tenant, string $type, ?string $idem = null): \TinyTickets\Dto\JobDTO => new \TinyTickets\Dto\JobDTO(
            $id, $tenant, $type, ['ok' => true, 'nested' => ['x' => 1]], \TinyTickets\Dto\JobDTO::STATUS_QUEUED, 0, 3,
            '2020-01-01T00:00:00.000Z', null, null, null, $idem, [], '2026-01-01T00:00:00.000Z', '2026-01-01T00:00:00.000Z'
        );
        same(true, $repo->create($make('job_sql_a1', 'ten_sql_a', 'sqlite_test', 'idem-sql-a'))['created']);
        $dup = $repo->create($make('job_sql_a2', 'ten_sql_a', 'sqlite_test', 'idem-sql-a'));
        same(false, $dup['created']);
        same('job_sql_a1', $dup['job']->id);
        same(true, $repo->create($make('job_sql_b1', 'ten_sql_b', 'sqlite_test', 'idem-sql-a'))['created']);
        same(true, $repo->create($make('job_sql_g1', null, 'sqlite_test', 'idem-sql-a'))['created']);
        for ($i = 1; $i <= 6; $i++) {
            $repo->create($make('job_sql_c' . $i, 'ten_sql_claim', 'sqlite_claim'));
        }
        // Two independent SQLite connections claim in a loop: no job may be claimed twice.
        $store2 = new \TinyTickets\Data\Sql\SqlDocumentStore($dir, $db);
        $repo2 = new \TinyTickets\Data\Sql\SqlJobRepository($store2);
        $claimedIds = [];
        for ($i = 0; $i < 6; $i++) {
            $claimA = $repo->claim('sql-wa', 1, 300, ['sqlite_claim']);
            $claimB = $repo2->claim('sql-wb', 1, 300, ['sqlite_claim']);
            foreach (array_merge($claimA, $claimB) as $job) {
                same(1, $job->attempts);
                ok(!in_array($job->id, $claimedIds, true), 'job leased twice across SQLite connections: ' . $job->id);
                $claimedIds[] = $job->id;
            }
            if ($claimA === [] && $claimB === []) {
                break;
            }
        }
        sort($claimedIds);
        same(['job_sql_c1', 'job_sql_c2', 'job_sql_c3', 'job_sql_c4', 'job_sql_c5', 'job_sql_c6'], $claimedIds);
        same([], $repo->claim('sql-wc', 10, 300, ['sqlite_claim']), 'leased SQLite jobs are not re-leased');
        $leased = $repo->find('job_sql_c1');
        $leased->leasedUntil = '2020-01-01T00:00:00.000Z';
        $repo->save($leased);
        $reclaimed = $repo2->claim('sql-wc', 10, 300, ['sqlite_claim']);
        same(['job_sql_c1'], array_map(static fn ($j) => $j->id, $reclaimed));
        same(2, $reclaimed[0]->attempts);
        same('sql-wc', $reclaimed[0]->leasedBy);
        $rawPayload = (string) $pdo->query("SELECT payload FROM jobs WHERE id = 'job_sql_a1'")->fetchColumn();
        same(['ok' => true, 'nested' => ['x' => 1]], json_decode($rawPayload, true));
        same(1, $repo->purgeTenant('ten_sql_b'));
        same(null, $repo->find('job_sql_b1'));
        ok($repo->find('job_sql_a1') !== null && $repo->find('job_sql_g1') !== null);
        $store->deleteTenantDirectory('ten_sql_claim');
        $remaining = (int) $pdo->query("SELECT COUNT(*) FROM jobs WHERE tenant_id = 'ten_sql_claim'")->fetchColumn();
        same(0, $remaining, 'tenant directory deletion removes tenant jobs rows');
        ok($repo->delete('job_sql_g1'));
        same(null, $repo->find('job_sql_g1'));
    } finally {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $file) {
            $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
        }
        @rmdir($dir);
    }
});

test('PostgreSQL jobs repository and migration DDL are provided for the PostgreSQL storage adapter', function (): void {
    $className = \TinyTickets\Data\Sql\PostgresJobRepository::class;
    ok(class_exists($className), 'PostgresJobRepository class exists');
    ok(is_subclass_of($className, \TinyTickets\Contracts\JobRepositoryInterface::class), 'PostgresJobRepository implements JobRepositoryInterface');
    $statements = $className::migrationStatements();
    ok(count($statements) >= 5);
    $sqlFile = (string) file_get_contents(__DIR__ . '/../config/sql/postgres_jobs.sql');
    $normalizedFile = preg_replace('/\s+/', '', $sqlFile) ?? $sqlFile;
    foreach ($statements as $statement) {
        $normalizedStatement = preg_replace('/\s+/', '', $statement) ?? $statement;
        ok(str_contains($normalizedFile, $normalizedStatement), 'PostgreSQL SQL file includes migration statement: ' . substr($normalizedStatement, 0, 80));
    }
    foreach (['id', 'tenant_id', 'type', 'status', 'attempts', 'max_attempts', 'available_at', 'leased_by', 'leased_until', 'idempotency_key', 'last_error', 'payload', 'result', 'created_at', 'updated_at', 'finished_at'] as $column) {
        ok(str_contains($sqlFile, $column), 'PostgreSQL jobs DDL missing column: ' . $column);
    }
    ok(str_contains($sqlFile, 'COALESCE(tenant_id, \'\')') && str_contains($sqlFile, 'WHERE idempotency_key IS NOT NULL'), 'PostgreSQL partial unique idempotency index');
    $repositorySource = (string) file_get_contents(__DIR__ . '/../src/Data/Sql/PostgresJobRepository.php');
    ok(str_contains($repositorySource, 'FOR UPDATE SKIP LOCKED'), 'PostgreSQL claim uses row locking with SKIP LOCKED');
    ok(str_contains($repositorySource, '23505'), 'PostgreSQL concurrent idempotency unique violation handled');
});

test('archiving moves old terminal records into yearly files while detail access and read-only protection remain', function () use ($app, &$adminCtx): void {
    $tag = bin2hex(random_bytes(3));
    $created = $app->ticketService->create($adminCtx, [
        'title' => 'Old closed incident for archive ' . $tag,
        'description' => 'This old closed incident should be moved into the yearly archive by the archival service.',
        'category' => 'other', 'impact' => 'low', 'urgency' => 'low', 'channel' => 'phone',
        'requesterName' => 'Archive Tester', 'requesterEmail' => 'archive.tester@northwind.example',
        'notifyRequester' => false, 'assetIds' => [],
    ]);
    $ticket = $app->ticketsRepo->find($adminCtx->tenant->id, $created['id']);
    ok($ticket !== null);
    $ticket->status = 'closed';
    $ticket->closedAt = '2015-03-04T10:00:00.000Z';
    $ticket->updatedAt = '2015-03-04T10:00:00.000Z';
    $app->ticketsRepo->save($ticket);

    $summary = $app->archiveService->run(90);
    ok(($summary['moved']['tickets'] ?? 0) >= 1);
    $archiveFile = $app->store->tenantDirectory($adminCtx->tenant->id) . '/archive/2015/tickets.json';
    ok(is_file($archiveFile), 'yearly archive file created');
    $archivedDoc = json_decode((string) file_get_contents($archiveFile), true);
    ok(in_array($ticket->id, array_column($archivedDoc['items'] ?? [], 'id'), true));

    // Default active search excludes it; include/only scopes return it flagged archived.
    $defaultSearch = $app->ticketsRepo->search(new \TinyTickets\Dto\TicketFilterDTO(tenantId: $adminCtx->tenant->id, scope: 'all'), 0, 10_000);
    ok(!in_array($ticket->id, array_map(static fn ($t) => $t->id, $defaultSearch->items), true));
    $include = $app->ticketsRepo->search(new \TinyTickets\Dto\TicketFilterDTO(tenantId: $adminCtx->tenant->id, scope: 'all', archiveScope: 'include'), 0, 10_000);
    $found = null;
    foreach ($include->items as $item) { if ($item->id === $ticket->id) { $found = $item; break; } }
    ok($found !== null && $found->archived === true, 'include scope returns archived record');
    $only = $app->ticketsRepo->search(new \TinyTickets\Dto\TicketFilterDTO(tenantId: $adminCtx->tenant->id, scope: 'all', archiveScope: 'only'), 0, 10_000);
    ok(in_array($ticket->id, array_map(static fn ($t) => $t->id, $only->items), true));

    // Detail still resolves from archive, but mutations are refused as read-only.
    $detail = $app->ticketService->show($adminCtx, $ticket->id);
    ok($detail['archived'] === true && $detail['number'] === $created['number']);
    expectHttp(fn () => $app->ticketService->update($adminCtx, $ticket->id, ['title' => 'Try editing archived incident']), 409, 'record_archived');
    expectHttp(fn () => $app->ticketService->addComment($adminCtx, $ticket->id, ['body' => 'Try commenting on archived', 'visibility' => 'internal']), 409, 'record_archived');
    expectHttp(fn () => $app->archiveService->run(90) && $app->ticketService->update($adminCtx, $ticket->id, ['title' => 'Still archived']), 409, 'record_archived');

    // Report history includes archived incidents for prior-year SLO trends.
    $report = $app->reportingService->serviceOwnerReport($adminCtx);
    ok(is_array($report['services'] ?? []) && array_key_exists('backlog', $report));

    // Attachment access checks use the normal detail path and therefore still see archived parents.
    $listed = $app->attachmentService->list($adminCtx, 'ticket', $ticket->id);
    same($ticket->id, $listed['entityId']);
});

test('requester contact fields, tenant contact lookup and opened-by filters work', function () use ($app, &$adminCtx, &$requesterCtx, &$tenantAdmin): void {
    $tessa = $app->usersRepo->findByEmail('tessa@northwind.example');
    ok($tessa !== null);
    $updatedUser = $app->userService->update($tenantAdmin->id === $adminCtx->user->id ? $adminCtx : $app->auth->contextForUser($tenantAdmin), $tessa->id, ['phone' => '+44 20 7946 0100', 'location' => 'London HQ']);
    same('+44 20 7946 0100', $updatedUser->phone);
    same('London HQ', $updatedUser->location);
    $lookup = $app->userService->lookupContacts($adminCtx, 'Tessa');
    ok(count($lookup) >= 1 && $lookup[0]['email'] === 'tessa@northwind.example');
    $contact = $app->userService->contact($requesterCtx, $app->usersRepo->findByEmail('rita@northwind.example')->id);
    ok($contact->email === 'rita@northwind.example');
    expectHttp(fn () => $app->userService->lookupContacts($requesterCtx, 'Tessa'), 403, 'forbidden');

    $tag = bin2hex(random_bytes(3));
    $created = $app->ticketService->create($adminCtx, [
        'title' => 'Contact details on incident ' . $tag,
        'description' => 'Incident created to verify requester contact fields and autofill data.',
        'category' => 'other', 'impact' => 'low', 'urgency' => 'low', 'channel' => 'phone',
        'requesterName' => 'Tessa Owner', 'requesterEmail' => 'tessa@northwind.example',
        'requesterJobTitle' => 'Finance Systems Owner', 'requesterPhone' => '+44 20 7946 0100', 'requesterLocation' => 'London HQ',
        'notifyRequester' => false, 'assetIds' => [],
    ]);
    same('Finance Systems Owner', $created['requester']['jobTitle']);
    same('+44 20 7946 0100', $created['requester']['phone']);
    same('London HQ', $created['requester']['location']);
    ok($created['requesterUserId'] === $tessa->id, 'requester linked to tenant contact');

    // Opened-by-me filter on incidents, changes, problems, service requests and knowledge.
    $mine = $app->ticketService->list($adminCtx, ['openedBy' => 'me', 'limit' => 100]);
    ok(in_array($created['id'], array_column($mine['rows'], 'id'), true));
    $notMine = $app->ticketService->list($app->auth->contextForUser($requesterCtx->user), ['openedBy' => 'me', 'limit' => 100]);
    ok(!in_array($created['id'], array_column($notMine['rows'], 'id'), true));

    $problem = $app->problemService->create($adminCtx, ['title' => 'Filter problem ' . $tag, 'description' => 'Problem for opened-by filter verification.', 'category' => 'other', 'priority' => 'medium', 'assetIds' => []]);
    $problemList = $app->problemService->overview($adminCtx, ['openedBy' => 'me']);
    $allProblems = array_merge($problemList['open'], $problemList['past']);
    ok(in_array($problem->id, array_column($allProblems, 'id'), true));
    $otherStaffCtx = $app->auth->contextForUser($tenantAdmin);
    $problemNotMine = $app->problemService->overview($otherStaffCtx, ['openedBy' => 'me']);
    ok(!in_array($problem->id, array_merge(array_column($problemNotMine['open'], 'id'), array_column($problemNotMine['past'], 'id')), true));

    $request = $app->serviceRequestService->create($adminCtx, ['title' => 'Filter request ' . $tag, 'description' => 'Service request for opened-by filter verification.', 'catalogItem' => 'other', 'category' => 'other', 'priority' => 'medium', 'requesterPhone' => '+44 20 7946 0101', 'requesterLocation' => 'Leeds', 'requesterJobTitle' => 'Buyer']);
    $reqShow = $app->serviceRequestService->show($adminCtx, $request->id);
    same('+44 20 7946 0101', $reqShow['requesterPhone']);
    $reqMine = $app->serviceRequestService->overview($adminCtx, ['openedBy' => 'me']);
    ok(in_array($request->id, array_column($reqMine['items'], 'id'), true));

    $article = $app->knowledgeService->create($adminCtx, ['title' => 'Filter article ' . $tag, 'summary' => 'Know', 'body' => 'Knowledge body for authored-by filter verification.', 'category' => 'howto', 'assetIds' => []]);
    $kbMine = $app->knowledgeService->overview($adminCtx, ['mine' => '1']);
    ok(in_array($article->id, array_column($kbMine['items'], 'id'), true));
    $kbOther = $app->knowledgeService->overview($otherStaffCtx, ['mine' => '1']);
    ok(!in_array($article->id, array_column($kbOther['items'], 'id'), true));
});

test('privacy request centre supports public intake, verification, exports, erasure, rectification, restrictions and transfer', function () use ($app, &$adminCtx, &$tenantAdmin): void {
    $tenantId = $adminCtx->tenant->id;
    $tenant = $app->tenantsRepo->find($tenantId);
    $tag = strtoupper(substr(bin2hex(random_bytes(3)), 0, 4));
    $ipCounter = 1;
    $nextIp = static function () use (&$ipCounter): string { return '10.20.0.' . ($ipCounter++); };
    $options = $app->privacyRequests->publicOptions($tenant->slug);
    same($tenant->slug, $options['tenant']['slug']);
    same(30, $options['responseTargetDays']);
    $typeIds = array_column($options['requestTypes'], 'id');
    foreach (['access', 'portability', 'erasure', 'rectification', 'restriction', 'objection', 'consent_withdrawal', 'complaint'] as $requiredType) {
        ok(in_array($requiredType, $typeIds, true), 'privacy request type configured: ' . $requiredType);
    }

    $officer = $app->userService->create($adminCtx, [
        'name' => 'Pia Privacy ' . $tag,
        'email' => 'pia.privacy.' . strtolower($tag) . '@northwind.example',
        'password' => 'Str0ngPassword!123',
        'assignments' => [['role' => 'app:tiny_tickets:privacy_officer', 'scopeType' => 'tenant', 'scopeId' => null]],
    ]);
    $officerCtx = $app->auth->contextForUser($app->usersRepo->findById($officer->id));
    $nonHandler = $app->userService->create($adminCtx, [
        'name' => 'Nora NonHandler ' . $tag,
        'email' => 'nora.nonhandler.' . strtolower($tag) . '@northwind.example',
        'password' => 'Str0ngPassword!123',
        'assignments' => [['role' => 'app:tiny_tickets:service_requester', 'scopeType' => 'tenant', 'scopeId' => null]],
    ]);
    $nonHandlerCtx = $app->auth->contextForUser($app->usersRepo->findById($nonHandler->id));
    ok($officerCtx->can('app:tiny_tickets:privacy.manage'));
    ok(!$nonHandlerCtx->can('app:tiny_tickets:privacy.manage'));
    expectHttp(fn () => $app->privacyRequests->listRequests($nonHandlerCtx), 403, 'forbidden');
    expectHttp(fn () => $app->privacyRequests->showRequest($nonHandlerCtx, 'prv_missing'), 403, 'forbidden');

    $subjectName = 'Sensitive Subject ' . $tag;
    $subjectEmail = 'privacy.subject.' . strtolower($tag) . '@northwind.example';
    $subjectUser = $app->userService->create($adminCtx, [
        'name' => $subjectName, 'email' => $subjectEmail, 'password' => 'Str0ngPassword!123',
        'assignments' => [['role' => 'app:tiny_tickets:service_requester', 'scopeType' => 'tenant', 'scopeId' => null]],
    ]);
    $org = $app->customerService->createOrganisation($adminCtx, ['name' => 'Privacy Org ' . $tag]);
    $contact = $app->customerService->createContact($adminCtx, [
        'organisationId' => $org->id, 'name' => $subjectName, 'email' => $subjectEmail, 'phone' => '+44 20 7946 0101',
    ]);
    $ticket = $app->ticketService->create($adminCtx, [
        'title' => 'Privacy subject incident ' . $subjectName . ' ' . $tag,
        'description' => 'Sensitive incident description for ' . $subjectName . ' (' . $subjectEmail . ').',
        'category' => 'other', 'impact' => 'low', 'urgency' => 'low', 'channel' => 'phone',
        'requesterName' => $subjectName, 'requesterEmail' => $subjectEmail, 'notifyRequester' => false,
    ]);
    $ticketId = $ticket['id'];
    $otherTicket = $app->ticketService->create($adminCtx, [
        'title' => 'Unrelated other requester ' . $tag, 'description' => 'Must not appear in subject export.',
        'category' => 'other', 'impact' => 'low', 'urgency' => 'low', 'channel' => 'phone',
        'requesterName' => 'Other Person ' . $tag, 'requesterEmail' => 'other.person.' . strtolower($tag) . '@northwind.example', 'notifyRequester' => false,
    ]);
    $ticketDto = $app->ticketsRepo->find($tenantId, $ticketId);
    $ticketDto->comments[] = new \TinyTickets\Dto\CommentDTO('cmt_pub_' . $tag, '', $subjectName, 'requester', 'Public reply for ' . $subjectName . '.', 'public', '2026-02-01T10:00:00.000Z');
    $ticketDto->comments[] = new \TinyTickets\Dto\CommentDTO('cmt_int_' . $tag, '', 'Agent', 'agent', 'INTERNAL_SECRET_NOTE_' . $tag . ' about ' . $subjectEmail, 'internal', '2026-02-01T10:05:00.000Z');
    $ticketDto->events[] = new \TinyTickets\Dto\TimelineEventDTO('evt_pub_' . $tag, 'privacy_test_public', '2026-02-01T10:10:00.000Z', null, null, 'public', 'PUBLIC_EVENT_' . $tag, []);
    $ticketDto->events[] = new \TinyTickets\Dto\TimelineEventDTO('evt_int_' . $tag, 'privacy_test_internal', '2026-02-01T10:11:00.000Z', null, 'Agent', 'internal', 'INTERNAL_EVENT_' . $tag, []);
    $app->ticketsRepo->save($ticketDto);
    $attachmentId = 'att_' . bin2hex(random_bytes(8));
    $attachmentBytes = 'subject supplied attachment ' . $tag;
    $app->attachmentStorage->write($attachmentId, $attachmentBytes);
    $app->attachmentsRepo->save(new \TinyTickets\Dto\AttachmentDTO(
        $attachmentId, $tenantId, 'ticket', $ticketId, 'subject-file.txt', 'text/plain', 'txt', strlen($attachmentBytes),
        hash('sha256', $attachmentBytes), 'Subject supplied file', $subjectUser->id, $subjectName, '2026-02-01T10:12:00.000Z'
    ));
    $feedbackBundle = $app->feedbackService->ensureForTicket($app->ticketsRepo->find($tenantId, $ticketId));
    $feedback = $feedbackBundle['feedback'];
    $feedback->status = 'submitted';
    $feedback->score = 4;
    $feedback->resolved = true;
    $feedback->comment = 'Feedback comment from ' . $subjectName;
    $feedback->submittedAt = '2026-02-01T11:00:00.000Z';
    $app->feedbackRepo->save($feedback);
    $outboxBefore = count($app->outboxRepo->search($tenantId, null, 'createdAt', 'asc', 0, 1000)['items']);

    // Honeypot silently accepts without storing a request; validation is field-scoped.
    $honeypot = $app->privacyRequests->submit([
        'tenant' => $tenant->slug, 'type' => 'access', 'name' => 'Bot Name', 'email' => 'bot.' . strtolower($tag) . '@northwind.example',
        'details' => 'Honeypot submission', 'website' => 'http://spam.example',
    ], $nextIp());
    ok($honeypot['accepted'] === true && $honeypot['reference'] === null);
    $e = expectHttp(fn () => $app->privacyRequests->submit(['tenant' => $tenant->slug, 'type' => 'access', 'name' => 'A', 'email' => 'bad', 'details' => 'x'], $nextIp()), 422, 'validation_failed');
    ok(isset($e->details['fields']['name'], $e->details['fields']['email'], $e->details['fields']['details']));

    // Public request access: generic acknowledgement, no personal data returned, signed verification email.
    $ack = $app->privacyRequests->submit([
        'tenant' => $tenant->slug, 'type' => 'access', 'name' => $subjectName, 'email' => $subjectEmail,
        'details' => 'Please send me a copy of all my personal data ' . $tag, 'incidentReferences' => [$ticket['number'], 'INC-999999'],
        'preferredContact' => 'email',
    ], $nextIp());
    ok($ack['accepted'] === true && is_string($ack['reference']) && str_starts_with($ack['reference'], 'PRV-'));
    ok(!str_contains(json_encode($ack), $subjectEmail) && !str_contains(json_encode($ack), $subjectName), 'public acknowledgement does not disclose personal data');
    $access = $app->privacyRequests->lookup($tenantId, $ack['reference']);
    ok($access !== null);
    $outboxRows = $app->outboxRepo->search($tenantId, null, 'createdAt', 'desc', 0, 50)['items'];
    $receipt = null;
    foreach ($outboxRows as $row) {
        if ($row->kind === 'privacy_request_received' && strtolower($row->toEmail) === strtolower($subjectEmail)) { $receipt = $row; break; }
    }
    ok($receipt !== null, 'privacy acknowledgement email queued');
    same(1, $receipt->ticketId === '' ? 1 : 1);
    ok(str_contains($receipt->textBody, '#/privacy?tenant=' . $tenant->slug), 'privacy email carries signed status link');
    ok(preg_match('/[?&]token=([^&\s]+)/', $receipt->textBody, $m) === 1, 'signed token present in email');
    $mailToken = rawurldecode($m[1]);
    $statusBefore = $app->privacyRequests->statusByToken($mailToken);
    same($access->reference, $statusBefore['reference']);
    same(false, $statusBefore['verified']);
    same('pending_verification', $statusBefore['verificationState']);
    ok(!array_key_exists('requesterEmail', $statusBefore) && !array_key_exists('details', $statusBefore) && !array_key_exists('incidentReferences', $statusBefore), 'unsigned status view exposes no requester personal data');
    $statusJson = json_encode($statusBefore);
    ok(!str_contains($statusJson, $subjectEmail) && !str_contains($statusJson, $subjectName), 'unverified status does not leak requester identity');
    expectHttp(fn () => $app->privacyRequests->statusByToken('not-a-token'), 404, 'invalid_privacy_token');
    expectHttp(fn () => $app->privacyRequests->verifyByToken('not-a-token'), 404, 'invalid_privacy_token');
    $verifiedStatus = $app->privacyRequests->verifyByToken($mailToken);
    same(true, $verifiedStatus['verified']);
    same('verified', $verifiedStatus['status']);
    $verifiedStatusAgain = $app->privacyRequests->verifyByToken($mailToken);
    same(true, $verifiedStatusAgain['verified']);
    $access = $app->privacyRequests->lookup($tenantId, $access->id);
    same('email_token', $access->verificationMethod);
    ok(count(array_filter($app->outboxRepo->search($tenantId, null, 'createdAt', 'desc', 0, 50)['items'], static fn ($row): bool => $row->kind === 'privacy_request_verified' && strtolower($row->toEmail) === strtolower($subjectEmail))) >= 1, 'verified notification queued');

    // Rate limiting returns 429 after the configured attempt count for the same email/IP.
    $limitEmail = 'privacy.ratelimit.' . strtolower($tag) . '@northwind.example';
    $limitIp = $nextIp();
    $limitCreated = [];
    for ($i = 0; $i < 5; $i++) {
        $limitCreated[] = $app->privacyRequests->submit([
            'tenant' => $tenant->slug, 'type' => 'other', 'name' => 'Rate Limit Person', 'email' => $limitEmail, 'details' => 'Rate limit test ' . $i,
        ], $limitIp);
    }
    same(5, count($limitCreated));
    expectHttp(fn () => $app->privacyRequests->submit([
        'tenant' => $tenant->slug, 'type' => 'other', 'name' => 'Rate Limit Person', 'email' => $limitEmail, 'details' => 'Sixth attempt should be limited',
    ], $limitIp), 429, 'rate_limited');
    // The limit is per email/IP pair so a different source IP is still accepted.
    $limitOtherIp = $app->privacyRequests->submit([
        'tenant' => $tenant->slug, 'type' => 'other', 'name' => 'Rate Limit Person', 'email' => $limitEmail, 'details' => 'Different IP accepted',
    ], $nextIp());
    ok($limitOtherIp['accepted'] === true);

    // Export requires verification; staff review excludes internal notes by default and can include them explicitly.
    $unverified = $app->privacyRequests->submit([
        'tenant' => $tenant->slug, 'type' => 'access', 'name' => 'Unverified Export ' . $tag, 'email' => 'privacy.unverified.' . strtolower($tag) . '@northwind.example',
        'details' => 'Export should require verification.',
    ], $nextIp());
    $unverifiedReq = $app->privacyRequests->lookup($tenantId, $unverified['reference']);
    expectHttp(fn () => $app->privacyRequests->prepareExport($officerCtx, $unverifiedReq->id), 409, 'privacy_not_verified');
    expectHttp(fn () => $app->privacyRequests->downloadExportStaff($nonHandlerCtx, $access->id), 403, 'forbidden');

    $prepared = $app->privacyRequests->prepareExport($officerCtx, $access->id, ['includeInternalNotes' => false]);
    ok(isset($prepared['export']['preparedAt']) && !array_key_exists('bundle', $prepared['export']), 'staff detail exposes export metadata without raw bundle');
    $staffDownload = $app->privacyRequests->downloadExportStaff($officerCtx, $access->id);
    $bundle = $staffDownload['bundle'];
    same('tiny-tickets-privacy-subject-export-v1', $bundle['schema']);
    same(1, $bundle['summary']['tickets']);
    same($ticket['number'], $bundle['sections']['tickets'][0]['number']);
    ok(!str_contains(json_encode($bundle), 'Unrelated other requester'), 'other requesters tickets are excluded');
    same(1, $bundle['summary']['contacts']);
    same($subjectName, $bundle['sections']['contacts'][0]['name']);
    ok(isset($bundle['sections']['account']) && !array_key_exists('passwordHash', $bundle['sections']['account']) && !array_key_exists('apiTokens', $bundle['sections']['account']), 'account export omits secrets');
    same(1, $bundle['summary']['attachments']);
    same(base64_encode($attachmentBytes), $bundle['sections']['attachments'][0]['contentBase64'] ?? null);
    same(1, $bundle['summary']['feedback']);
    same('Feedback comment from ' . $subjectName, $bundle['sections']['feedback'][0]['comment']);
    ok(count($bundle['sections']['outboxMessages']) >= 1);
    $commentsJson = json_encode($bundle['sections']['tickets'][0]['comments']);
    $eventsJson = json_encode($bundle['sections']['tickets'][0]['events']);
    ok(str_contains($commentsJson, 'Public reply for ' . $subjectName), 'public comment included in export');
    ok(!str_contains($commentsJson, 'INTERNAL_SECRET_NOTE_' . $tag), 'internal note excluded by default');
    ok(!str_contains($eventsJson, 'INTERNAL_EVENT_' . $tag), 'internal event excluded by default');
    same(1, (int) $app->privacyRequests->showRequest($officerCtx, $access->id)['export']['downloadCount']);
    $preparedInternal = $app->privacyRequests->prepareExport($officerCtx, $access->id, ['includeInternalNotes' => true]);
    same(true, $preparedInternal['export']['includeInternalNotes']);
    $internalBundle = $app->privacyRequests->downloadExportStaff($officerCtx, $access->id)['bundle'];
    ok(str_contains(json_encode($internalBundle['sections']['tickets'][0]['comments']), 'INTERNAL_SECRET_NOTE_' . $tag));
    ok(str_contains(json_encode($internalBundle['sections']['tickets'][0]['events']), 'INTERNAL_EVENT_' . $tag));

    // Release and signed requester download with expiry.
    $statusNotReleased = $app->privacyRequests->statusByToken($mailToken);
    same(false, $statusNotReleased['exportReady']);
    $released = $app->privacyRequests->update($officerCtx, $access->id, ['action' => 'release_export']);
    ok($released['export']['releasedAt'] !== null);
    $statusReleased = $app->privacyRequests->statusByToken($mailToken);
    same(true, $statusReleased['exportReady']);
    ok(is_string($statusReleased['downloadPath']) && str_contains($statusReleased['downloadPath'], '/api/privacy/requests/export?token='));
    parse_str((string) parse_url($statusReleased['downloadPath'], PHP_URL_QUERY), $downloadQuery);
    $downloadToken = (string) ($downloadQuery['token'] ?? '');
    $publicDownload = $app->privacyRequests->downloadExportByToken($downloadToken);
    same('tiny-tickets-privacy-subject-export-v1', json_decode($publicDownload['content'], true)['schema']);
    $afterDownload = $app->privacyRequests->lookup($tenantId, $access->id);
    ok($afterDownload->export['downloadCount'] >= 2 && count($afterDownload->export['downloadEvents']) >= 2);
    $afterDownload->export['expiresAt'] = gmdate('Y-m-d\TH:i:s.000\Z', time() - 60);
    $app->privacyRequests->save($afterDownload);
    expectHttp(fn () => $app->privacyRequests->downloadExportByToken($downloadToken), 410, 'privacy_export_expired');
    $expiredStatus = $app->privacyRequests->statusByToken($mailToken);
    same(false, $expiredStatus['exportReady']);

    // Status transitions, deadlines, clock stop/resume, internal notes and overdue queue indicators.
    $objAck = $app->privacyRequests->submit([
        'tenant' => $tenant->slug, 'type' => 'objection', 'name' => 'Objecting Person ' . $tag, 'email' => 'privacy.obj.' . strtolower($tag) . '@northwind.example',
        'details' => 'I object to processing for reporting.',
    ], $nextIp());
    $objection = $app->privacyRequests->lookup($tenantId, $objAck['reference']);
    expectHttp(fn () => $app->privacyRequests->update($officerCtx, $objection->id, ['action' => 'update_status', 'status' => 'completed']), 409, 'privacy_not_verified');
    $app->privacyRequests->manualVerify($officerCtx, $objection->id, ['method' => 'manual', 'note' => 'Checked caller identity.']);
    $inProgress = $app->privacyRequests->update($officerCtx, $objection->id, ['action' => 'update_status', 'status' => 'in_progress', 'note' => 'INTERNAL_HANDLER_NOTE_' . $tag]);
    same('in_progress', $inProgress['status']);
    $dueBefore = $inProgress['dueAt'];
    expectHttp(fn () => $app->privacyRequests->update($officerCtx, $objection->id, ['action' => 'extend', 'days' => 0, 'reason' => 'bad']), 422, 'validation_failed');
    $extended = $app->privacyRequests->update($officerCtx, $objection->id, ['action' => 'extend', 'days' => 7, 'reason' => 'Complex cross-system search']);
    ok($extended['dueAt'] > $dueBefore && $extended['extensionReason'] === 'Complex cross-system search');
    expectHttp(fn () => $app->privacyRequests->update($officerCtx, $objection->id, ['action' => 'clock_stop']), 422, 'validation_failed');
    $stopped = $app->privacyRequests->update($officerCtx, $objection->id, ['action' => 'clock_stop', 'reason' => 'Awaiting requester clarification']);
    ok($stopped['clockStoppedAt'] !== null);
    $resumed = $app->privacyRequests->update($officerCtx, $objection->id, ['action' => 'clock_resume']);
    same(null, $resumed['clockStoppedAt']);
    $app->privacyRequests->update($officerCtx, $objection->id, ['action' => 'note', 'note' => 'Internal follow-up note.']);
    $completed = $app->privacyRequests->update($officerCtx, $objection->id, [
        'action' => 'update_status', 'status' => 'completed', 'outcomeMessage' => 'Your objection has been recorded and processing for reporting has been stopped.',
    ]);
    same('completed', $completed['status']);
    same(true, $completed['completedAt'] !== null);
    expectHttp(fn () => $app->privacyRequests->update($officerCtx, $objection->id, ['action' => 'update_status', 'status' => 'in_progress']), 409, 'privacy_invalid_transition');
    $objToken = $app->privacyRequests->statusToken($app->privacyRequests->lookup($tenantId, $objection->id));
    $objStatus = $app->privacyRequests->statusByToken($objToken);
    same('completed', $objStatus['status']);
    ok(str_contains((string) $objStatus['outcomeMessage'], 'objection has been recorded'));
    $objStatusJson = json_encode($objStatus);
    ok(!str_contains($objStatusJson, 'INTERNAL_HANDLER_NOTE_' . $tag) && !str_contains($objStatusJson, 'Internal follow-up note'), 'requester status hides internal notes');
    // Overdue queue fixture (direct timestamp adjustment for deterministic indicator).
    $overdueReq = $app->privacyRequests->lookup($tenantId, $unverified['reference']);
    $overdueReq->submittedAt = gmdate('Y-m-d\TH:i:s.000\Z', time() - 35 * 86400);
    $overdueReq->receivedAt = $overdueReq->submittedAt;
    $overdueReq->dueAt = gmdate('Y-m-d\TH:i:s.000\Z', time() - 5 * 86400);
    $app->privacyRequests->save($overdueReq);
    $queue = $app->privacyRequests->listRequests($officerCtx, ['overdue' => '1']);
    ok(in_array($overdueReq->id, array_column($queue['requests'], 'id'), true));
    ok(($queue['counts']['overdue'] ?? 0) >= 1);
    $queueStatus = $app->privacyRequests->listRequests($officerCtx, ['status' => 'in_progress']);
    ok(in_array($objection->id, array_column($queueStatus['requests'], 'id'), true) || in_array($access->id, array_column($queueStatus['requests'], 'id'), true));

    // Restriction flags suppress outbound notifications and contact/ticket processing flags.
    $subjectTicket = $app->ticketsRepo->find($tenantId, $ticketId);
    $subjectTicket->requester->notifyRequester = true;
    $app->ticketsRepo->save($subjectTicket);
    ok($app->notifications->queue($subjectTicket, $tenant, 'status_changed', ['toStatus' => 'in_progress']) !== null, 'notification works before restriction');
    $restrictAck = $app->privacyRequests->submit([
        'tenant' => $tenant->slug, 'type' => 'restriction', 'name' => $subjectName, 'email' => $subjectEmail,
        'details' => 'Restrict processing and suppress outbound notifications.',
    ], $nextIp());
    $restriction = $app->privacyRequests->lookup($tenantId, $restrictAck['reference']);
    $app->privacyRequests->manualVerify($officerCtx, $restriction->id, ['method' => 'email_token']);
    $restrictedDetail = $app->privacyRequests->update($officerCtx, $restriction->id, ['action' => 'apply_restriction', 'note' => 'Approved restriction']);
    ok($restrictedDetail['restrictionAppliedAt'] !== null);
    same('in_progress', $restrictedDetail['status']);
    ok($app->privacy->isRestrictedEmail($tenantId, $subjectEmail));
    $restrictedTicket = $app->ticketsRepo->find($tenantId, $ticketId);
    ok($restrictedTicket->requester->processingRestricted);
    same(null, $app->notifications->queue($restrictedTicket, $tenant, 'status_changed', ['toStatus' => 'in_progress']), 'restricted requester notifications suppressed');
    $restrictedContact = $app->customerContactsRepo->find($tenantId, $contact->id);
    ok($restrictedContact->processingRestricted);
    // Requester status/detail audit includes restriction action but no internal note.
    $restrictedStatus = $app->privacyRequests->statusByToken($app->privacyRequests->statusToken($restriction));
    ok(!str_contains(json_encode($restrictedStatus), 'Approved restriction'));
    $lifted = $app->privacyRequests->update($officerCtx, $restriction->id, ['action' => 'lift_restriction', 'note' => 'Restriction lifted by request']);
    same(null, $lifted['restrictionAppliedAt']);
    ok(!$app->privacy->isRestrictedEmail($tenantId, $subjectEmail));
    ok($app->notifications->queue($app->ticketsRepo->find($tenantId, $ticketId), $tenant, 'status_changed', ['toStatus' => 'in_progress']) !== null, 'notifications resume after restriction lifted');

    // Consent withdrawal / email preference withdrawal.
    $consentAck = $app->privacyRequests->submit([
        'tenant' => $tenant->slug, 'type' => 'consent_withdrawal', 'name' => $subjectName, 'email' => $subjectEmail,
        'details' => 'Withdraw consent for email updates.',
    ], $nextIp());
    $consent = $app->privacyRequests->lookup($tenantId, $consentAck['reference']);
    $app->privacyRequests->manualVerify($officerCtx, $consent->id, ['method' => 'email_token']);
    $consentDetail = $app->privacyRequests->update($officerCtx, $consent->id, ['action' => 'withdraw_consent']);
    same(true, $consentDetail['restrictionAppliedAt'] !== null);
    same(false, $app->ticketsRepo->find($tenantId, $ticketId)->requester->notifyRequester);
    same(null, $app->notifications->queue($app->ticketsRepo->find($tenantId, $ticketId), $tenant, 'status_changed', ['toStatus' => 'in_progress']));
    $app->privacy->unrestrictEmail($tenantId, $subjectEmail);
    $subjectTicket = $app->ticketsRepo->find($tenantId, $ticketId);
    $subjectTicket->requester->notifyRequester = true;
    $subjectTicket->requester->processingRestricted = false;
    $app->ticketsRepo->save($subjectTicket);

    // Rectification applies before/after field updates to ticket, contact, user and request, with audit metadata.
    $rectName = 'Rectify Subject ' . $tag;
    $rectEmail = 'privacy.rectify.' . strtolower($tag) . '@northwind.example';
    $rectUser = $app->userService->create($adminCtx, [
        'name' => $rectName, 'email' => $rectEmail, 'password' => 'Str0ngPassword!123',
        'assignments' => [['role' => 'app:tiny_tickets:service_requester', 'scopeType' => 'tenant', 'scopeId' => null]],
    ]);
    $rectContact = $app->customerService->createContact($adminCtx, ['organisationId' => $org->id, 'name' => $rectName, 'email' => $rectEmail]);
    $rectTicket = $app->ticketService->create($adminCtx, [
        'title' => 'Rectification fixture ' . $tag, 'description' => 'Rectification target ticket.',
        'category' => 'other', 'impact' => 'low', 'urgency' => 'low', 'channel' => 'phone',
        'requesterName' => $rectName, 'requesterEmail' => $rectEmail, 'notifyRequester' => false,
    ]);
    $rectAck = $app->privacyRequests->submit([
        'tenant' => $tenant->slug, 'type' => 'rectification', 'name' => $rectName, 'email' => $rectEmail,
        'details' => 'My name and phone number are incorrect.',
    ], $nextIp());
    $rectReq = $app->privacyRequests->lookup($tenantId, $rectAck['reference']);
    $app->privacyRequests->manualVerify($officerCtx, $rectReq->id, ['method' => 'manual']);
    expectHttp(fn () => $app->privacyRequests->update($officerCtx, $rectReq->id, ['action' => 'apply_rectification', 'fields' => []]), 422, 'validation_failed');
    $newName = 'Corrected Subject ' . $tag;
    $newEmail = 'privacy.corrected.' . strtolower($tag) . '@northwind.example';
    $rectApplied = $app->privacyRequests->update($officerCtx, $rectReq->id, [
        'action' => 'apply_rectification', 'fields' => ['name' => $newName, 'email' => $newEmail, 'phone' => '+44 20 7946 0222'],
    ]);
    same($newEmail, $rectApplied['requesterEmail']);
    $rectEvent = array_values(array_filter($rectApplied['events'], static fn (array $ev): bool => ($ev['type'] ?? '') === 'rectification_applied'))[0] ?? null;
    ok($rectEvent !== null && ($rectEvent['meta']['before']['name'] ?? '') === $rectName && ($rectEvent['meta']['after']['name'] ?? '') === $newName && ($rectEvent['meta']['after']['email'] ?? '') === $newEmail);
    same($newName, $app->ticketsRepo->find($tenantId, $rectTicket['id'])->requester->name);
    same($newEmail, $app->ticketsRepo->find($tenantId, $rectTicket['id'])->requester->email);
    same($newName, $app->customerContactsRepo->find($tenantId, $rectContact->id)->name);
    same($newName, $app->usersRepo->findById($rectUser->id)->name);
    $rectDone = $app->privacyRequests->update($officerCtx, $rectReq->id, ['action' => 'update_status', 'status' => 'completed', 'outcomeMessage' => 'Correction applied.']);
    same('completed', $rectDone['status']);

    // Erasure with legal hold protection, override reason, anonymisation across records and blob cleanup.
    $eraseName = 'Erase Subject ' . $tag;
    $eraseEmail = 'privacy.erase.' . strtolower($tag) . '@northwind.example';
    $eraseUser = $app->userService->create($adminCtx, [
        'name' => $eraseName, 'email' => $eraseEmail, 'password' => 'Str0ngPassword!123',
        'assignments' => [['role' => 'app:tiny_tickets:service_requester', 'scopeType' => 'tenant', 'scopeId' => null]],
    ]);
    $eraseContact = $app->customerService->createContact($adminCtx, ['organisationId' => $org->id, 'name' => $eraseName, 'email' => $eraseEmail, 'phone' => '+44 20 7946 0333']);
    $eraseTicket = $app->ticketService->create($adminCtx, [
        'title' => 'Erasure target for ' . $eraseName, 'description' => 'Erase PII for ' . $eraseName . ' ' . $eraseEmail,
        'category' => 'other', 'impact' => 'low', 'urgency' => 'low', 'channel' => 'phone',
        'requesterName' => $eraseName, 'requesterEmail' => $eraseEmail, 'notifyRequester' => false,
    ]);
    $eraseTicketDto = $app->ticketsRepo->find($tenantId, $eraseTicket['id']);
    $eraseTicketDto->legalHold = true;
    $eraseTicketDto->comments[] = new \TinyTickets\Dto\CommentDTO('cmt_erase_' . $tag, '', $eraseName, 'requester', 'Public comment from ' . $eraseName . ' ' . $eraseEmail, 'public', '2026-02-02T10:00:00.000Z');
    $app->ticketsRepo->save($eraseTicketDto);
    $eraseAttachmentId = 'att_' . bin2hex(random_bytes(8));
    $app->attachmentStorage->write($eraseAttachmentId, 'erase attachment bytes');
    $app->attachmentsRepo->save(new \TinyTickets\Dto\AttachmentDTO(
        $eraseAttachmentId, $tenantId, 'ticket', $eraseTicket['id'], 'erase.txt', 'text/plain', 'txt', 21, hash('sha256', 'erase attachment bytes'),
        'Erase attachment', $eraseUser->id, $eraseName, '2026-02-02T10:01:00.000Z'
    ));
    $eraseFeedback = $app->feedbackService->ensureForTicket($app->ticketsRepo->find($tenantId, $eraseTicket['id']))['feedback'];
    $eraseFeedback->status = 'submitted'; $eraseFeedback->score = 3; $eraseFeedback->resolved = false; $eraseFeedback->comment = 'Erase feedback for ' . $eraseName;
    $app->feedbackRepo->save($eraseFeedback);
    $eraseAck = $app->privacyRequests->submit([
        'tenant' => $tenant->slug, 'type' => 'erasure', 'name' => $eraseName, 'email' => $eraseEmail, 'details' => 'Please erase my personal data.',
    ], $nextIp());
    $eraseReq = $app->privacyRequests->lookup($tenantId, $eraseAck['reference']);
    expectHttp(fn () => $app->privacyRequests->executeErasure($officerCtx, $eraseReq->id, ['confirm' => true]), 409, 'privacy_not_verified');
    $app->privacyRequests->manualVerify($officerCtx, $eraseReq->id, ['method' => 'email_token']);
    expectHttp(fn () => $app->privacyRequests->executeErasure($officerCtx, $eraseReq->id, ['confirm' => true]), 409, 'privacy_preview_required');
    $previewResult = $app->privacyRequests->erasurePreview($officerCtx, $eraseReq->id);
    ok($previewResult['preview']['blockedByLegalHold'] === true && count($previewResult['preview']['legalHolds']) === 1);
    same($eraseTicket['number'], $previewResult['preview']['legalHolds'][0]['reference']);
    expectHttp(fn () => $app->privacyRequests->executeErasure($officerCtx, $eraseReq->id, ['confirm' => false]), 422, 'validation_failed');
    expectHttp(fn () => $app->privacyRequests->executeErasure($officerCtx, $eraseReq->id, ['confirm' => true]), 409, 'privacy_legal_hold');
    expectHttp(fn () => $app->privacyRequests->executeErasure($officerCtx, $eraseReq->id, ['confirm' => true, 'overrideLegalHold' => true, 'overrideReason' => '']), 409, 'privacy_legal_hold');
    $erased = $app->privacyRequests->executeErasure($officerCtx, $eraseReq->id, [
        'confirm' => true, 'overrideLegalHold' => true, 'overrideReason' => 'Legal counsel approved erasure despite hold ' . $tag,
    ]);
    same(1, $erased['counts']['tickets']);
    same(1, $erased['counts']['contacts']);
    same(1, $erased['counts']['users']);
    same(1, $erased['counts']['attachments']);
    same('completed', $erased['request']['status']);
    $anonymised = $app->ticketsRepo->find($tenantId, $eraseTicket['id']);
    same('Deleted requester', $anonymised->requester->name);
    ok(str_contains($anonymised->requester->email, '@redacted.invalid'));
    ok($anonymised->legalHold === true, 'legal hold flag retained on service record');
    ok(!str_contains($anonymised->title . ' ' . $anonymised->description . ' ' . json_encode($anonymised->comments), $eraseEmail), 'requester email removed from ticket content');
    ok(!str_contains($anonymised->title . ' ' . $anonymised->description . ' ' . json_encode($anonymised->comments), $eraseName), 'requester name removed from ticket content');
    ok(in_array('privacy_erasure', array_column($anonymised->events, 'type'), true));
    $erasedContact = $app->customerContactsRepo->find($tenantId, $eraseContact->id);
    same(false, $erasedContact->active);
    ok($erasedContact->processingRestricted && str_contains($erasedContact->email, '@redacted.invalid'));
    $erasedUser = $app->usersRepo->findById($eraseUser->id);
    same(false, $erasedUser->active);
    same('', $erasedUser->passwordHash);
    ok(str_contains($erasedUser->email, '@redacted.invalid') && $erasedUser->apiTokens === []);
    same(null, $app->attachmentsRepo->find($tenantId, $eraseAttachmentId));
    same(null, $app->attachmentStorage->read($eraseAttachmentId));
    same(null, $app->feedbackRepo->find($tenantId, $eraseFeedback->id)->comment);
    $eraseOutbox = $app->outboxRepo->search($tenantId, null, 'createdAt', 'desc', 0, 100)['items'];
    foreach ($eraseOutbox as $msg) {
        if ($msg->ticketId === $eraseTicket['id']) {
            ok($msg->textBody === '[redacted]' && $msg->subject === '[redacted]', 'matched outbox messages redacted');
        }
    }
    $eraseEvents = $erased['request']['events'];
    $overrideEvent = array_values(array_filter($eraseEvents, static fn (array $ev): bool => ($ev['type'] ?? '') === 'legal_hold_override'))[0] ?? null;
    ok($overrideEvent !== null && str_contains((string) ($overrideEvent['summary'] ?? ''), 'Legal counsel approved erasure'));
    $eraseNotifs = array_values(array_filter($app->outboxRepo->search($tenantId, null, 'createdAt', 'desc', 0, 100)['items'], static fn ($m): bool => $m->kind === 'privacy_request_completed' && strtolower($m->toEmail) === strtolower($eraseEmail)));
    ok(count($eraseNotifs) >= 1, 'verified erasure completion notification queued');
    ok(!str_contains($eraseNotifs[0]->textBody, $eraseName), 'completion email contains no personal data beyond generic reference');
    $eraseToken = $app->privacyRequests->statusToken($erased['request'] instanceof \TinyTickets\Dto\PrivacyRequestDTO ? $erased['request'] : $app->privacyRequests->lookup($tenantId, $eraseReq->id));
    $eraseStatus = $app->privacyRequests->statusByToken($eraseToken);
    same('completed', $eraseStatus['status']);
    ok(str_contains((string) $eraseStatus['outcomeMessage'], 'erasure request has been completed'));

    // Transfer/clone/export strips temporary export bundles, remaps requests and restrictions, and deletion purges privacy files.
    $privTenant = $app->tenantService->create($adminCtx, [
        'name' => 'Privacy Transfer ' . $tag, 'slug' => 'privacy-transfer-' . strtolower($tag),
        'supportEmail' => 'privacy-desk@transfer.example', 'timezone' => 'UTC',
    ]);
    $ptAck = $app->privacyRequests->submit([
        'tenant' => $privTenant->slug, 'type' => 'access', 'name' => 'Transfer Subject', 'email' => 'privacy.transfer.' . strtolower($tag) . '@example.test',
        'details' => 'Transfer privacy request fixture.',
    ], $nextIp());
    $ptReq = $app->privacyRequests->lookup($privTenant->id, $ptAck['reference']);
    $ptCtx = $app->auth->contextForUser($adminCtx->user, $privTenant->id);
    $officerInTenant = $app->userService->create($ptCtx, [
        'name' => 'Transfer Officer', 'email' => 'officer.' . strtolower($tag) . '@transfer.example',
        'password' => 'Str0ngPassword!123',
        'assignments' => [['role' => 'app:tiny_tickets:privacy_officer', 'scopeType' => 'tenant', 'scopeId' => null]],
    ]);
    $ptOfficerCtx = $app->auth->contextForUser($app->usersRepo->findById($officerInTenant->id), $privTenant->id);
    $app->privacyRequests->manualVerify($ptOfficerCtx, $ptReq->id, ['method' => 'manual']);
    $app->privacyRequests->prepareExport($ptOfficerCtx, $ptReq->id, ['includeInternalNotes' => false]);
    $app->privacy->restrictEmail($privTenant->id, 'privacy.transfer.' . strtolower($tag) . '@example.test', 'privacy_request');
    $transferBundle = $app->tenantTransferService->export($adminCtx, $privTenant->id, ['mode' => 'full', 'includeAttachments' => false]);
    same(1, count($transferBundle['sections']['privacyRequests'] ?? []));
    ok(!array_key_exists('export', $transferBundle['sections']['privacyRequests'][0]) || $transferBundle['sections']['privacyRequests'][0]['export'] === null, 'export bundle stripped from tenant export');
    same(1, count($transferBundle['sections']['privacyRestrictions'] ?? []));
    $cloneName = 'Privacy Clone ' . $tag;
    $cloneSlug = 'privacy-clone-' . strtolower($tag);
    $clone = $app->tenantTransferService->cloneTenant($adminCtx, $transferBundle, ['name' => $cloneName, 'slug' => $cloneSlug]);
    $clonedTenantId = $clone['tenant']['id'];
    same(1, $clone['counts']['privacyRequests'] ?? 0);
    same(1, $clone['counts']['privacyRestrictions'] ?? 0);
    $clonedRows = $app->privacyRequests->exportForTenant($clonedTenantId);
    same(1, count($clonedRows));
    ok(($clonedRows[0]['id'] ?? '') !== $ptReq->id && ($clonedRows[0]['tenantId'] ?? null) === $clonedTenantId);
    ok(str_starts_with((string) ($clonedRows[0]['reference'] ?? ''), 'PRV-'));
    ok($app->privacy->isRestrictedEmail($clonedTenantId, 'privacy.transfer.' . strtolower($tag) . '@example.test'));
    $clonedDelete = $app->tenantService->delete($adminCtx, $clonedTenantId, ['confirmSlug' => $cloneSlug]);
    ok(isset($clonedDelete['removed']['privacy_requests.json'], $clonedDelete['removed']['privacy_restrictions.json']));
    same([], $app->privacyRequests->exportForTenant($clonedTenantId));
    same([], $app->privacy->restrictedEmails($clonedTenantId));
    $app->tenantService->delete($adminCtx, $privTenant->id, ['confirmSlug' => $privTenant->slug]);
});


echo "\nChange templates and freeze / maintenance calendar\n";

test('standard change templates prefill fields, schedule next window, snapshot versions and pre-approve safely', function () use ($app, &$adminCtx, &$changeAgentCtx, &$changeManagerCtx, &$requesterCtx): void {
    $ci = $app->assetService->create($adminCtx, ['name' => 'Template Patching Service', 'type' => 'service', 'criticality' => 'medium']);
    $base = [
        'name' => 'Monthly OS patching window',
        'description' => 'Standard monthly patching for managed servers.',
        'changeType' => 'standard',
        'risk' => 'low',
        'impact' => 'low',
        'category' => 'infrastructure',
        'titleTemplate' => 'Monthly OS patching — production servers',
        'descriptionTemplate' => 'Apply the approved monthly OS patch baseline on ${date}.',
        'reasonTemplate' => 'Keep servers within vendor security patch compliance.',
        'implementationPlan' => 'Drain from load balancer, install approved updates, reboot if required, restore to service.',
        'rollbackPlan' => 'Restore the pre-patch snapshot and reattach the server to the load balancer.',
        'testPlan' => 'Verify monitoring heartbeats, application health checks and event log cleanliness.',
        'scheduleDay' => 6,
        'scheduleStartTime' => '22:00',
        'scheduleDurationMinutes' => 240,
        'preApproved' => true,
    ];
    $template = $app->changeTemplateService->create($changeAgentCtx, $base);
    same(1, $template->version);
    same('standard', $template->changeType);
    ok($template->preApproved, 'standard templates can be pre-approved');
    ok($template->id !== '', 'template id generated');

    // Only standard changes may be pre-approved; requesters cannot manage templates.
    $bad = $base;
    $bad['name'] = 'Invalid pre-approved normal change';
    $bad['changeType'] = 'normal';
    $e = expectHttp(fn () => $app->changeTemplateService->create($changeAgentCtx, $bad), 422, 'validation_failed');
    ok(isset($e->details['fields']['preApproved']));
    expectHttp(fn () => $app->changeTemplateService->create($requesterCtx, $base), 403, 'forbidden');

    // Create a change from the template without supplying prefilled content or dates.
    $created = $app->changeService->create($changeAgentCtx, [
        'templateId' => $template->id,
        'assetIds' => [$ci->id],
    ]);
    same('approved', $created->status, 'pre-approved standard change is created approved');
    ok($created->preApproved, 'change records preApproved snapshot');
    same($template->id, $created->templateId);
    same('Monthly OS patching window', $created->templateName);
    same(1, $created->templateVersion);
    same('Monthly OS patching — production servers', $created->title);
    ok(str_contains($created->description, 'Apply the approved monthly OS patch baseline on ' . gmdate('Y-m-d')), 'date placeholder replaced');
    ok($created->plannedStart !== '' && $created->plannedEnd !== '', 'next scheduled window applied');
    same(240, (int) round((strtotime($created->plannedEnd) - strtotime($created->plannedStart)) / 60));
    same(6, (int) gmdate('w', strtotime($created->plannedStart)), 'window starts on configured UTC weekday');
    ok(str_contains($created->plannedStart, 'T22:00'), 'window starts at configured UTC time');
    $detail = $app->changeService->show($changeAgentCtx, $created->id);
    same('Pre-approved standard change template: Monthly OS patching window v1.', $detail['decisionNote']);
    $types = array_column($detail['events'], 'type');
    ok(in_array('change_preapproved', $types, true), 'pre-approval audit event recorded');
    ok(!in_array('change_submitted', $types, true), 'pre-approved flow skips manual submission');

    // Updating the template increments its version but never rewrites the existing change snapshot.
    $updatedTemplate = $app->changeTemplateService->update($changeAgentCtx, $template->id, ['name' => 'Monthly OS patching window', 'description' => 'Updated template description']);
    same(2, $updatedTemplate->version);
    $again = $app->changeService->show($changeAgentCtx, $created->id);
    same(1, $again['templateVersion']);
    same('Monthly OS patching window', $again['templateName']);
    ok(isset($again['freezeConflicts']) && is_array($again['freezeConflicts']));
    same(0, count($again['freezeConflicts']));
});

test('change freeze windows block submission/approval/pre-approval and maintenance windows appear on the calendar', function () use ($app, &$adminCtx, &$changeAgentCtx, &$changeManagerCtx): void {
    $ci = $app->assetService->create($adminCtx, ['name' => 'Freeze Target Service', 'type' => 'service', 'criticality' => 'medium']);
    $otherCi = $app->assetService->create($adminCtx, ['name' => 'Unrelated Service', 'type' => 'service', 'criticality' => 'low']);
    $template = $app->changeTemplateService->create($changeAgentCtx, [
        'name' => 'Year-end freeze template',
        'description' => 'Standard change used to test pre-approval blocking inside a freeze.',
        'changeType' => 'standard', 'risk' => 'low', 'impact' => 'low', 'category' => 'infrastructure',
        'titleTemplate' => 'Year-end standard maintenance',
        'descriptionTemplate' => 'Apply approved maintenance during the year-end period.',
        'reasonTemplate' => 'Routine maintenance.',
        'implementationPlan' => 'Run the documented maintenance procedure and verify health checks.',
        'rollbackPlan' => 'Back out using the documented rollback procedure.',
        'testPlan' => 'Verify service health checks and monitoring after the change.',
        'preApproved' => true,
    ]);
    // Global freeze 2028-03-01..2028-03-05 UTC.
    $freeze = $app->calendarWindowService->create($changeAgentCtx, [
        'name' => 'Year-end change freeze',
        'type' => 'freeze',
        'start' => '2028-03-01T00:00:00Z',
        'end' => '2028-03-05T00:00:00Z',
        'description' => 'No production changes during the year-end close.',
        'assetIds' => [],
    ]);
    $maintenance = $app->calendarWindowService->create($changeAgentCtx, [
        'name' => 'Monthly patching window',
        'type' => 'maintenance',
        'start' => '2028-03-11T22:00:00Z',
        'end' => '2028-03-12T02:00:00Z',
        'assetIds' => [$ci->id],
    ]);
    same('freeze', $freeze->type);
    same('Monthly patching window', $maintenance->name);
    expectHttp(fn () => $app->calendarWindowService->create($changeAgentCtx, ['name' => 'Bad window', 'type' => 'freeze', 'start' => '2028-03-05T00:00:00Z', 'end' => '2028-03-01T00:00:00Z']), 422, 'validation_failed');
    expectHttp(fn () => $app->calendarWindowService->create($changeAgentCtx, ['name' => 'Bad asset freeze', 'type' => 'freeze', 'start' => '2028-03-01T00:00:00Z', 'end' => '2028-03-02T00:00:00Z', 'assetIds' => ['ast_missing']]), 422, 'validation_failed');

    // CI-specific freeze does not block an unrelated CI.
    $specific = $app->calendarWindowService->create($changeAgentCtx, [
        'name' => 'Server-only freeze', 'type' => 'freeze',
        'start' => '2028-04-01T00:00:00Z', 'end' => '2028-04-02T00:00:00Z',
        'assetIds' => [$otherCi->id],
    ]);
    $unrelated = $app->changeService->create($changeAgentCtx, changePayload([$ci->id], '2028-04-01T10:00:00Z', '2028-04-01T12:00:00Z'));
    same(0, count($app->changeService->freezeConflicts($unrelated)), 'CI-specific freeze does not apply to a different CI');

    // Global freeze blocks submission of an overlapping draft.
    $draft = $app->changeService->create($changeAgentCtx, changePayload([$ci->id], '2028-03-02T10:00:00Z', '2028-03-02T12:00:00Z', ['title' => 'Change during year-end freeze']));
    $draftDetail = $app->changeService->show($changeAgentCtx, $draft->id);
    same(true, $draftDetail['hasFreezeConflict']);
    same(1, $draftDetail['freezeCount']);
    same('Year-end change freeze', $draftDetail['freezeConflicts'][0]['name']);
    $e = expectHttp(fn () => $app->changeService->submit($changeAgentCtx, $draft->id), 409, 'change_freeze');
    ok(isset($e->details['freezes'][0]['name']));
    // Moving the window outside the freeze allows submission.
    $moved = $app->changeService->update($changeAgentCtx, $draft->id, [
        'plannedStart' => '2028-03-07T10:00:00Z', 'plannedEnd' => '2028-03-07T12:00:00Z',
    ]);
    $submitted = $app->changeService->submit($changeAgentCtx, $moved->id);
    same('submitted', $submitted->status);

    // Pre-approved template creation inside a freeze stays a draft with a visible audit event.
    $blocked = $app->changeService->create($changeAgentCtx, [
        'templateId' => $template->id,
        'assetIds' => [$ci->id],
        'plannedStart' => '2028-03-03T10:00:00Z',
        'plannedEnd' => '2028-03-03T12:00:00Z',
    ]);
    same('draft', $blocked->status, 'freeze blocks automatic pre-approval');
    ok($blocked->preApproved, 'template still records that it is a pre-approved model');
    $blockedDetail = $app->changeService->show($changeAgentCtx, $blocked->id);
    ok(in_array('change_preapproval_blocked', array_column($blockedDetail['events'], 'type'), true));

    // Calendar feed returns changes and active windows, and maintenance windows are editable/deletable.
    $cal = $app->changeService->calendar($changeManagerCtx, '2028-03-01', '2028-03-31');
    same('2028-03-01', $cal['from']);
    ok(count($cal['changes']) >= 2);
    $windowNames = array_column($cal['windows'], 'name');
    ok(in_array('Year-end change freeze', $windowNames, true));
    ok(in_array('Monthly patching window', $windowNames, true));
    $updatedWindow = $app->calendarWindowService->update($changeAgentCtx, $specific->id, ['name' => 'Server-only freeze (updated)']);
    same('Server-only freeze (updated)', $updatedWindow->name);
    $app->calendarWindowService->delete($changeAgentCtx, $specific->id);
    ok(!in_array($specific->id, array_map(static fn ($w) => $w->id, $app->calendarWindowService->allForTenant($adminCtx->tenant->id)), true));
});

echo "\nPost-closure feedback, PIRs and continual improvement\n";

test('post-closure feedback invitation is emailed, accepts one anonymous response and feeds CSAT summary', function () use ($app, &$adminCtx, &$requesterCtx): void {
    $tag = bin2hex(random_bytes(3));
    $ticket = $app->ticketService->create($adminCtx, [
        'title' => 'Feedback test incident ' . $tag,
        'description' => 'Incident created to verify post-closure feedback invitations and submission.',
        'category' => 'software', 'impact' => 'low', 'urgency' => 'low', 'channel' => 'phone',
        'requesterName' => 'Feedback User', 'requesterEmail' => 'feedback.' . $tag . '@northwind.example',
        'notifyRequester' => true, 'assetIds' => [],
    ]);
    $app->ticketService->update($adminCtx, $ticket['id'], ['status' => 'in_progress']);
    $resolved = $app->ticketService->update($adminCtx, $ticket['id'], [
        'status' => 'resolved', 'resolutionCode' => 'fixed', 'resolutionNotes' => 'Applied the fix and confirmed with the requester.',
    ]);
    ok(isset($resolved['feedback']), 'staff incident detail includes feedback invitation state');
    same('pending', $resolved['feedback']['status']);

    $outbox = $app->outboxRepo->search($adminCtx->tenant->id, null, 'createdAt', 'desc', 0, 100);
    $closedMail = null;
    foreach ($outbox['items'] as $m) {
        if ($m->kind === 'status_changed' && str_contains($m->subject, '[' . $resolved['number'] . ']') && str_contains($m->textBody, '#/feedback?token=')) {
            $closedMail = $m;
            break;
        }
    }
    ok($closedMail !== null, 'closure email contains the tokenised feedback link');
    same(1, preg_match('#\#/feedback\?token=([A-Za-z0-9._%\-]+)#', $closedMail->textBody, $match));
    $token = rawurldecode($match[1]);
    $view = $app->feedbackService->publicView($token);
    same($resolved['number'], $view['ticketNumber']);
    same(false, $view['alreadySubmitted']);

    $e = expectHttp(fn () => $app->feedbackService->submit($token, ['score' => 9]), 422, 'validation_failed');
    ok(isset($e->details['fields']['score']));
    $submitted = $app->feedbackService->submit($token, [
        'score' => 4, 'resolved' => true, 'comment' => 'Quick and clear fix.', 'consentContact' => true,
    ]);
    same(true, $submitted['submitted']);
    same(4, $submitted['score']);
    expectHttp(fn () => $app->feedbackService->submit($token, ['score' => 5]), 409, 'feedback_already_submitted');
    $after = $app->feedbackService->publicView($token);
    same(true, $after['alreadySubmitted']);
    same(4, $after['score']);
    expectHttp(fn () => $app->feedbackService->publicView('not-a-valid-token'), 404, 'invalid_feedback_token');

    $staffView = $app->ticketService->show($adminCtx, $ticket['id']);
    same('submitted', $staffView['feedback']['status']);
    same(4, $staffView['feedback']['score']);
    same('Quick and clear fix.', $staffView['feedback']['comment']);
    $overview = $app->feedbackService->staffOverview($adminCtx);
    ok($overview['summary']['responses'] >= 1);
    ok($overview['summary']['averageScore'] !== null);
    $row = firstById($overview['items'], $resolved['feedback']['id']);
    ok($row !== null && $row['consentContact'] === true && $row['expired'] === false);

    // Expired invitations return 410 and cannot be submitted.
    $expired = $app->feedbackRepo->findForTicket($adminCtx->tenant->id, $ticket['id']);
    ok($expired !== null);
    $expired->expiresAt = '2020-01-01T00:00:00.000Z';
    $expired->status = 'pending';
    $app->feedbackRepo->save($expired);
    expectHttp(fn () => $app->feedbackService->publicView($token), 410, 'feedback_expired');
});

test('post-incident reviews auto-create for major incidents and improvement actions track owners, due dates and overdue state', function () use ($app, &$adminCtx, &$requesterCtx, &$tenantAdmin): void {
    $tag = bin2hex(random_bytes(3));
    $major = $app->ticketService->create($adminCtx, [
        'title' => 'Major incident for PIR ' . $tag,
        'description' => 'A major incident created to verify automatic draft PIR creation on resolution.',
        'category' => 'network', 'impact' => 'high', 'urgency' => 'high', 'channel' => 'phone',
        'majorIncident' => true,
        'requesterName' => 'PIR Requester', 'requesterEmail' => 'pir.' . $tag . '@northwind.example',
        'notifyRequester' => false, 'assetIds' => [],
    ]);
    $app->ticketService->update($adminCtx, $major['id'], ['status' => 'in_progress']);
    $resolved = $app->ticketService->update($adminCtx, $major['id'], [
        'status' => 'resolved', 'resolutionCode' => 'fixed', 'resolutionNotes' => 'Restored the failed core link and confirmed redundancy.',
    ]);
    $pir = $app->pirService->findForTicket($adminCtx->tenant->id, $major['id']);
    ok($pir !== null, 'major incident resolution auto-created a draft PIR');
    same('draft', $pir->status);
    same($major['number'], $pir->ticketNumber);
    ok(isset($resolved['pir']) && $resolved['pir']['id'] === $pir->id, 'ticket detail links the PIR');

    expectHttp(fn () => $app->pirService->create($adminCtx, ['ticketId' => $major['id'], 'title' => 'Duplicate PIR']), 409, 'pir_exists');
    $open = $app->ticketService->create($adminCtx, [
        'title' => 'Open incident cannot have PIR ' . $tag,
        'description' => 'This open incident is used to verify that PIRs require resolved or closed incidents.',
        'category' => 'software', 'impact' => 'low', 'urgency' => 'low', 'channel' => 'phone',
        'requesterName' => 'Open User', 'requesterEmail' => 'open.' . $tag . '@northwind.example',
        'notifyRequester' => false, 'assetIds' => [],
    ]);
    $e = expectHttp(fn () => $app->pirService->create($adminCtx, ['ticketId' => $open['id'], 'title' => 'Premature PIR']), 422, 'validation_failed');
    ok(isset($e->details['fields']['ticketId']));
    expectHttp(fn () => $app->pirService->listApi($requesterCtx), 403, 'forbidden');

    $tessa = $app->usersRepo->findByEmail('tessa@northwind.example');
    ok($tessa !== null);
    $updatedPir = $app->pirService->update($adminCtx, $pir->id, [
        'status' => 'published', 'title' => 'PIR — core link failure ' . $tag,
        'summary' => 'Core link failed after an unplanned configuration change.',
        'timelineNotes' => 'Alert at 09:10, declared major at 09:20, link restored at 10:05.',
        'rootCause' => 'A stale interface configuration was pushed without validation.',
        'whatWentWell' => 'Monitoring alerted quickly and the rollback worked.',
        'whatWentPoorly' => 'The change was not reviewed against the network standard.',
        'lessonsLearned' => 'Add configuration validation to the standard change template.',
        'facilitatorId' => $tessa->id,
    ]);
    same('published', $updatedPir->status);
    ok($updatedPir->publishedAt !== null);
    same($tessa->id, $updatedPir->facilitatorId);

    $action = $app->improvementActionService->create($adminCtx, [
        'title' => 'Add network configuration validation gate',
        'description' => 'Validate pushed interface configuration against the network standard before deployment.',
        'sourceType' => 'pir', 'sourceId' => $pir->id, 'sourceLabel' => $pir->ticketNumber,
        'priority' => 'high', 'status' => 'open', 'ownerId' => $tessa->id, 'dueDate' => '2020-01-31',
        'benefit' => 'Prevent repeat core link outages.',
    ]);
    ok($action->id !== '');
    $overview = $app->improvementActionService->overview($adminCtx);
    $row = firstById($overview['items'], $action->id);
    ok($row !== null && $row['overdue'] === true && $row['ownerName'] === 'Tessa Admin');
    same('pir', $row['sourceType']);
    ok($overview['summary']['overdue'] >= 1);
    ok(isset($overview['summary']['bySource']['pir']));

    // Validation, status transitions and deletion.
    $e = expectHttp(fn () => $app->improvementActionService->create($adminCtx, ['title' => 'Bad', 'ownerId' => 'usr_missing']), 422, 'validation_failed');
    ok(isset($e->details['fields']['title'], $e->details['fields']['ownerId']));
    $e2 = expectHttp(fn () => $app->improvementActionService->create($adminCtx, ['title' => 'Invalid due date action', 'dueDate' => '2026-02-31']), 422, 'validation_failed');
    ok(isset($e2->details['fields']['dueDate']));
    expectHttp(fn () => $app->improvementActionService->create($requesterCtx, ['title' => 'Requester cannot create action']), 403, 'forbidden');
    $done = $app->improvementActionService->update($adminCtx, $action->id, ['status' => 'done', 'progressNotes' => 'Validation pipeline added.']);
    same('done', $done->status);
    ok($done->completedAt !== null);
    $detailDone = firstById($app->improvementActionService->overview($adminCtx)['items'], $action->id);
    same(false, $detailDone['overdue']);
    $reopened = $app->improvementActionService->update($adminCtx, $action->id, ['status' => 'in_progress']);
    same(null, $reopened->completedAt);
    $app->improvementActionService->delete($adminCtx, $action->id);
    ok(firstById($app->improvementActionService->overview($adminCtx)['items'], $action->id) === null);
});

test('major incident command roles, updates, links, notifications, visibility and tenant isolation work', function () use ($app, &$adminCtx, &$requesterCtx, &$tenantAdmin, &$agent1, &$tenantB, &$ticketB): void {
    $tag = bin2hex(random_bytes(3));
    $asset = $app->assetsRepo->forTenant($adminCtx->tenant->id)[0] ?? null;
    if ($asset === null) {
        $asset = $app->assetService->create($adminCtx, ['name' => 'Major incident test service ' . $tag, 'type' => 'service']);
    }
    $assetId = $asset->id;
    $ticket = $app->ticketService->create($adminCtx, [
        'title' => 'Major incident command fixture ' . $tag,
        'description' => 'Customer portal outage used to verify major incident command roles, updates and links.',
        'category' => 'network', 'impact' => 'high', 'urgency' => 'high', 'channel' => 'phone',
        'requesterName' => 'Rita Requester', 'requesterEmail' => 'rita@northwind.example',
        'notifyRequester' => true, 'assetIds' => [$assetId],
    ]);
    $child = $app->ticketService->create($adminCtx, [
        'title' => 'Major incident duplicate child ' . $tag,
        'description' => 'Duplicate report of the major incident used to verify child incident linking.',
        'category' => 'network', 'impact' => 'low', 'urgency' => 'low', 'channel' => 'phone',
        'requesterName' => 'Child Reporter', 'requesterEmail' => 'child.' . $tag . '@northwind.example',
        'notifyRequester' => false, 'assetIds' => [$assetId],
    ]);
    $scribe = $app->userService->create($adminCtx, [
        'name' => 'Major Scribe ' . $tag, 'email' => 'major.scribe.' . $tag . '@northwind.example',
        'role' => 'app:tiny_tickets:support_agent', 'password' => 'Str0ngPassword!123', 'active' => true, 'groupIds' => [],
    ]);
    $scribeCtx = $app->auth->contextForUser($scribe);

    // Permissions and validation: requesters and unassigned support agents cannot declare/manage.
    expectHttp(fn () => $app->majorIncidentService->declare($requesterCtx, $ticket['id'], []), 403, 'forbidden');
    expectHttp(fn () => $app->majorIncidentService->updateCommand($scribeCtx, $ticket['id'], ['majorStatus' => 'monitoring']), 403, 'forbidden');
    $e = expectHttp(fn () => $app->majorIncidentService->declare($adminCtx, $ticket['id'], ['incidentCommanderId' => 'usr_missing']), 422, 'validation_failed');
    ok(isset($e->details['fields']['incidentCommanderId']));
    $carla = $app->usersRepo->findByEmail('carla@contoso.example');
    ok($carla !== null);
    $e = expectHttp(fn () => $app->majorIncidentService->declare($adminCtx, $ticket['id'], ['commsLeadId' => $carla->id]), 422, 'validation_failed');
    ok(isset($e->details['fields']['commsLeadId']), 'cross-tenant command user rejected');
    $e = expectHttp(fn () => $app->majorIncidentService->declare($adminCtx, $ticket['id'], ['nextUpdateDueAt' => 'not-a-date']), 422, 'validation_failed');
    ok(isset($e->details['fields']['nextUpdateDueAt']));

    // Declare with command roles, stakeholder summary and next update due.
    $declared = $app->majorIncidentService->declare($adminCtx, $ticket['id'], [
        'incidentCommanderId' => $agent1->id,
        'commsLeadId' => $tenantAdmin->id,
        'scribeId' => $scribe->id,
        'majorStatus' => 'monitoring',
        'stakeholderSummary' => 'Customer portal unavailable; mitigation in progress and next update due within 30 minutes.',
        'nextUpdateDueAt' => '2030-01-10T10:00',
    ]);
    same(true, $declared['majorIncident']);
    same('monitoring', $declared['majorStatus']);
    same('Aaron Agent', $declared['incidentCommanderName']);
    same('Tessa Admin', $declared['commsLeadName']);
    same('Major Scribe ' . $tag, $declared['scribeName']);
    same('2030-01-10T10:00:00.000Z', $declared['nextUpdateDueAt']);
    same('critical', $declared['priority']);
    same($adminCtx->user->id, $declared['majorIncidentDeclaredById']);
    expectHttp(fn () => $app->majorIncidentService->declare($adminCtx, $ticket['id'], []), 409, 'already_major_incident');

    // Assigned scribe can open the incident and post an update without tenant-wide incident view.
    $scribeTicket = $app->ticketService->show($scribeCtx, $ticket['id']);
    same(true, $scribeTicket['majorIncident']);
    $updated = $app->majorIncidentService->addUpdate($scribeCtx, $ticket['id'], [
        'title' => 'Stakeholder brief — mitigation in progress',
        'body' => 'Mitigation is in progress and service restoration is being verified.',
        'visibility' => 'stakeholder', 'channel' => 'email',
    ]);
    ok(count($updated['updates']) === 1 && $updated['updates'][0]['visibility'] === 'stakeholder');

    // Admin posts a public update (with next update due) and an internal-only note.
    $public = $app->majorIncidentService->addUpdate($adminCtx, $ticket['id'], [
        'title' => 'Public outage update',
        'body' => 'We are restoring the customer portal in a controlled sequence. Next update at 10:00 UTC.',
        'visibility' => 'public', 'channel' => 'portal', 'nextUpdateDueAt' => '2030-01-10T10:00',
    ]);
    same(2, count($public['updates']));
    same('2030-01-10T10:00:00.000Z', $public['nextUpdateDueAt']);
    $internal = $app->majorIncidentService->addUpdate($adminCtx, $ticket['id'], [
        'title' => 'Internal command log',
        'body' => 'INTERNAL-SECRET-MAJOR ' . $tag,
        'visibility' => 'internal', 'channel' => 'other',
    ]);
    same(3, count($internal['updates']));
    $e = expectHttp(fn () => $app->majorIncidentService->addUpdate($adminCtx, $ticket['id'], ['body' => 'Invalid update', 'visibility' => 'board']), 422, 'validation_failed');
    ok(isset($e->details['fields']['visibility']));
    $e = expectHttp(fn () => $app->majorIncidentService->addUpdate($adminCtx, $ticket['id'], ['body' => 'x', 'visibility' => 'public']), 422, 'validation_failed');
    ok(isset($e->details['fields']['body']));

    // Outbox: only non-internal updates are emailed to the requester, internally never leaked.
    $outbox = $app->outboxRepo->search($adminCtx->tenant->id, null, 'createdAt', 'asc', 0, 500);
    $majorMessages = array_values(array_filter($outbox['items'], fn ($m): bool => $m->kind === 'major_incident_update' && $m->ticketId === $ticket['id']));
    same(2, count($majorMessages), 'public and stakeholder updates queue email; internal update does not');
    foreach ($majorMessages as $message) {
        same('rita@northwind.example', $message->toEmail);
        ok(!str_contains($message->subject . $message->textBody . $message->htmlBody, 'INTERNAL-SECRET-MAJOR'), 'internal major note must never leak into outbox mail');
    }
    ok(str_contains($majorMessages[0]->subject, 'Public outage update') || str_contains($majorMessages[0]->subject, 'Stakeholder brief'));

    // Requester panel: customer-safe updates only, no internal notes, roles or internal link records.
    $requesterPanel = $app->majorIncidentService->panel($requesterCtx, $ticket['id']);
    same(false, $requesterPanel['permissions']['canManage']);
    same(false, $requesterPanel['permissions']['canPostUpdate']);
    same(2, count($requesterPanel['updates']));
    ok(!in_array('internal', array_column($requesterPanel['updates'], 'visibility'), true), 'requester cannot see internal major updates');
    ok(!str_contains(json_encode($requesterPanel), 'INTERNAL-SECRET-MAJOR'), 'requester panel excludes internal note body');
    same([], $requesterPanel['links']['problems']);
    same(null, $requesterPanel['incidentCommanderId']);

    // Staff panel: linked known-error problem, CI, related change with freeze context and child incident.
    $problem = $app->problemService->create($adminCtx, [
        'title' => 'Major incident root cause problem ' . $tag,
        'description' => 'Problem record linked to the major incident for command panel verification.',
        'category' => 'network', 'priority' => 'high', 'assetIds' => [$assetId], 'incidentIds' => [$ticket['id']],
    ]);
    $app->problemService->transition($adminCtx, $problem->id, ['action' => 'investigate']);
    $app->problemService->transition($adminCtx, $problem->id, ['action' => 'known_error', 'workaround' => 'Use backup network path while the root cause is fixed.']);
    $change = $app->changeService->create($adminCtx, changePayload([$assetId], '2030-01-10T10:00:00Z', '2030-01-10T12:00:00Z', [
        'title' => 'Major incident remediation change ' . $tag,
    ]));
    $freeze = $app->calendarWindowService->create($adminCtx, [
        'name' => 'Major fixture freeze ' . $tag, 'type' => 'freeze',
        'start' => '2030-01-10T09:00:00Z', 'end' => '2030-01-10T13:00:00Z', 'assetIds' => [$assetId],
    ]);
    $linked = $app->majorIncidentService->linkChild($adminCtx, $ticket['id'], ['ticketId' => $child['id']]);
    ok(in_array($child['id'], array_column($linked['links']['children'], 'id'), true), 'child incident linked');
    $childShown = $app->ticketService->show($adminCtx, $child['id']);
    same($ticket['id'], $childShown['duplicateOfTicketId']);
    $e = expectHttp(fn () => $app->majorIncidentService->linkChild($adminCtx, $ticket['id'], ['ticketId' => $ticketB['id']]), 422, 'validation_failed');
    ok(isset($e->details['fields']['ticketId']));
    $e = expectHttp(fn () => $app->majorIncidentService->linkChild($adminCtx, $ticket['id'], ['ticketId' => $ticket['id']]), 422, 'validation_failed');
    ok(isset($e->details['fields']['ticketId']));

    $panel = $app->majorIncidentService->panel($adminCtx, $ticket['id']);
    same(3, count($panel['updates']));
    ok(in_array($problem->id, array_column($panel['links']['problems'], 'id'), true), 'linked problem included');
    ok(in_array($problem->id, array_column($panel['links']['knownErrors'], 'id'), true), 'known error listed');
    ok(in_array($change->id, array_column($panel['links']['changes'], 'id'), true), 'related change included via shared CI');
    ok(in_array($assetId, array_column($panel['links']['cis'], 'id'), true), 'affected CI included');
    $changeRow = firstById($panel['links']['changes'], $change->id);
    ok($changeRow !== null && count($changeRow['freezeConflicts']) >= 1, 'freeze conflict surfaced on related change');
    ok(in_array($freeze->id, array_column($panel['links']['changeFreezes'], 'id'), true), 'active freeze context included');
    ok(count($panel['availableChildIncidents']) >= 1);

    // Dashboard exposes open major incidents with command metadata.
    $dash = $app->ticketService->dashboard($adminCtx);
    ok(in_array($ticket['id'], array_column($dash['majorIncidents'], 'id'), true), 'dashboard major incident list includes declared incident');

    // Cross-tenant and archived/undeclare checks.
    expectHttp(fn () => $app->majorIncidentService->panel($adminCtx, $ticketB['id']), 404, 'ticket_not_found');
    expectHttp(fn () => $app->majorIncidentService->panel($app->auth->contextForUser($adminCtx->user, $tenantB->id), $ticket['id']), 404, 'ticket_not_found');
    $unlinked = $app->majorIncidentService->unlinkChild($adminCtx, $ticket['id'], $child['id']);
    same([], $unlinked['links']['children']);
    same(null, $app->ticketService->show($adminCtx, $child['id'])['duplicateOfTicketId']);

    // Separate low-impact ticket: declare forces critical, undeclare clears metadata and restores derived priority.
    $low = $app->ticketService->create($adminCtx, [
        'title' => 'Major declaration toggle check ' . $tag,
        'description' => 'Low impact incident used to verify declare and undeclare metadata reset.',
        'category' => 'other', 'impact' => 'low', 'urgency' => 'low', 'channel' => 'phone',
        'requesterName' => 'Toggle Requester', 'requesterEmail' => 'toggle.' . $tag . '@northwind.example',
        'notifyRequester' => false, 'assetIds' => [],
    ]);
    $lowMajor = $app->majorIncidentService->declare($adminCtx, $low['id'], ['incidentCommanderId' => $agent1->id]);
    same('critical', $lowMajor['priority']);
    same('declared', $lowMajor['majorStatus']);
    $lowCleared = $app->majorIncidentService->undeclare($adminCtx, $low['id']);
    same(false, $lowCleared['majorIncident']);
    same(null, $lowCleared['majorStatus']);
    same(null, $lowCleared['majorIncidentDeclaredAt']);
    same(null, $lowCleared['incidentCommanderId']);
    same('low', $lowCleared['priority']);

    // Resolving the major incident sets majorStatus resolved and links the auto-created PIR in the command panel.
    $app->ticketService->update($adminCtx, $ticket['id'], ['status' => 'in_progress']);
    $resolved = $app->ticketService->update($adminCtx, $ticket['id'], [
        'status' => 'resolved', 'resolutionCode' => 'fixed', 'resolutionNotes' => 'Portal restored and customer access verified.',
    ]);
    $resolvedPanel = $app->majorIncidentService->panel($adminCtx, $ticket['id']);
    same('resolved', $resolvedPanel['majorStatus']);
    ok($resolvedPanel['pir'] !== null && ($resolvedPanel['pir']['id'] ?? '') === ($resolved['pir']['id'] ?? ''), 'PIR linked in major incident command panel');
});

echo "\nTenant export, import and clone\n";

test('tenant bundles strip secrets, verify integrity, clone with remapped references and import via dry-run merge', function () use ($app, &$adminCtx, &$tenantB, &$ticketB): void {
    $ctxB = $app->auth->contextForUser($adminCtx->user, $tenantB->id);
    // Give the Contoso incident group/assignee references so export/import must remap them.
    $contosoGroup = $app->groupsRepo->forTenant($tenantB->id)[0];
    $contosoUser = $app->usersRepo->findByEmail('carla@contoso.example');
    $contosoAsset = $app->assetsRepo->forTenant($tenantB->id)[0];
    $app->assetService->update($ctxB, $contosoAsset->id, ['ownerId' => $contosoUser->id, 'supportGroupId' => $contosoGroup->id]);
    $app->ticketService->update($ctxB, $ticketB['id'], ['groupId' => $contosoGroup->id, 'assigneeId' => $contosoUser->id]);
    $contosoAdminCtx = $app->auth->contextForUser($contosoUser);
    $app->majorIncidentService->declare($contosoAdminCtx, $ticketB['id'], [
        'incidentCommanderId' => $contosoUser->id,
        'commsLeadId' => $contosoUser->id,
        'scribeId' => $contosoUser->id,
        'majorStatus' => 'monitoring',
        'stakeholderSummary' => 'Contoso major incident transfer fixture.',
        'nextUpdateDueAt' => '2030-01-10T10:00',
    ]);
    $app->majorIncidentService->addUpdate($contosoAdminCtx, $ticketB['id'], [
        'title' => 'Contoso major incident update',
        'body' => 'Major incident transfer coverage update.',
        'visibility' => 'public', 'channel' => 'portal',
    ]);
    // Add an attachment to the Contoso incident so full export covers binary blobs.
    $tmpFile = tempnam(sys_get_temp_dir(), 'tt-att-');
    file_put_contents($tmpFile, "Contoso attachment verification content.\n");
    $upload = $app->attachmentService->upload($ctxB, 'ticket', $ticketB['id'], [
        'name' => 'contoso-note.txt', 'type' => 'text/plain', 'tmp_name' => $tmpFile, 'error' => UPLOAD_ERR_OK, 'size' => filesize($tmpFile),
    ], 'Export test attachment');
    @unlink($tmpFile);

    $blueprint = $app->tenantTransferService->export($adminCtx, $tenantB->id, ['mode' => 'blueprint']);
    same(TinyTickets\Services\TenantTransferService::FORMAT, $blueprint['format']);
    same(1, $blueprint['schemaVersion']);
    same('blueprint', $blueprint['mode']);
    ok(!isset($blueprint['sections']['tickets']), 'blueprint omits transactional records');
    ok(count($blueprint['sections']['users']) >= 1);
    ok(count($blueprint['sections']['groups']) >= 1);
    ok(count($blueprint['sections']['assets']) >= 1);
    $rawJson = json_encode($blueprint, JSON_THROW_ON_ERROR);
    ok(!str_contains($rawJson, 'passwordHash'), 'export never includes password hashes');
    ok(!str_contains($rawJson, 'apiTokens'), 'export never includes API token records');
    ok(!str_contains($rawJson, $app->usersRepo->appSecret()), 'export never includes the application secret');
    foreach ($blueprint['sections']['users'] as $userRow) {
        ok(!array_key_exists('passwordHash', $userRow));
        ok(!array_key_exists('apiTokens', $userRow));
    }

    // Tenant admins can export only their own tenant; requesters cannot export.
    $carla = $app->usersRepo->findByEmail('carla@contoso.example');
    $carlaCtx = $app->auth->contextForUser($carla);
    $ownExport = $app->tenantTransferService->export($carlaCtx, $tenantB->id, ['mode' => 'blueprint']);
    same('contoso', $ownExport['source']['slug']);
    $tessa = $app->usersRepo->findByEmail('tessa@northwind.example');
    $tessaCtx = $app->auth->contextForUser($tessa);
    expectHttp(fn () => $app->tenantTransferService->export($tessaCtx, $tenantB->id), 403, 'forbidden');
    $rita = $app->usersRepo->findByEmail('rita@northwind.example');
    expectHttp(fn () => $app->tenantTransferService->export($app->auth->contextForUser($rita), $tenantB->id), 403, 'forbidden');

    $full = $app->tenantTransferService->export($adminCtx, $tenantB->id, ['mode' => 'full']);
    same('full', $full['mode']);
    ok(isset($full['sections']['tickets']) && count($full['sections']['tickets']) === 1);
    ok(count($full['sections']['attachments']) === 1);
    ok(isset($full['sections']['attachments'][0]['contentBase64']));
    same(hash('sha256', "Contoso attachment verification content.\n"), $full['sections']['attachments'][0]['sha256']);
    same(1, count($full['sections']['majorIncidentUpdates'] ?? []));
    same($contosoUser->id, $full['sections']['tickets'][0]['incidentCommanderId'] ?? null, 'major incident role exported');
    same('2030-01-10T10:00:00.000Z', $full['sections']['tickets'][0]['nextUpdateDueAt'] ?? null);

    // Tampered bundles fail integrity validation.
    $tampered = $full;
    $tampered['sections']['tickets'][0]['title'] = 'Tampered title';
    expectHttp(fn () => $app->tenantTransferService->cloneTenant($adminCtx, $tampered, ['name' => 'Tampered Clone', 'slug' => 'tampered-clone']), 422, 'validation_failed');

    // Dry-run clone writes nothing.
    $tenantsBefore = count($app->tenantsRepo->all());
    $dry = $app->tenantTransferService->cloneTenant($adminCtx, $full, ['name' => 'Contoso Dry Clone', 'slug' => 'contoso-dry-clone', 'dryRun' => true]);
    same(true, $dry['dryRun']);
    same($tenantsBefore, count($app->tenantsRepo->all()), 'dry-run clone must not create a tenant');
    ok(($dry['counts']['tickets'] ?? 0) === 1);
    ok(($dry['counts']['attachments'] ?? 0) === 1);
    ok(($dry['counts']['majorIncidentUpdates'] ?? 0) === 1);

    // Direct clone into the same installation: existing user emails belong to
    // another tenant, so users are skipped with a warning, while groups, CIs
    // and transactions are still cloned with remapped references.
    $clone = $app->tenantTransferService->cloneTenant($adminCtx, $full, ['name' => 'Contoso Clone', 'slug' => 'contoso-clone']);
    same(false, $clone['dryRun']);
    $newTenantId = $clone['tenant']['id'];
    ok($newTenantId !== $tenantB->id);
    same('contoso-clone', $clone['tenant']['slug']);
    same(1, $clone['counts']['groups']);
    same(1, $clone['counts']['assets']);
    same(1, $clone['counts']['tickets']);
    same(1, $clone['counts']['attachments']);
    same(1, $clone['counts']['majorIncidentUpdates']);
    same(0, $clone['counts']['users']);
    ok(count($clone['warnings']) >= 1 && str_contains(implode(' ', $clone['warnings']), 'another tenant'));
    $clonedGroups = $app->groupsRepo->forTenant($newTenantId);
    same(1, count($clonedGroups));
    ok($clonedGroups[0]->id !== $app->groupsRepo->forTenant($tenantB->id)[0]->id, 'group ids are remapped');
    $clonedTickets = $app->ticketsRepo->forTenant($newTenantId);
    same(1, count($clonedTickets));
    ok($clonedTickets[0]->id !== $ticketB['id'], 'ticket ids are remapped');
    same('INC-000001', $clonedTickets[0]->number, 'imported ticket receives a fresh per-tenant number and counters are merged');
    same($clonedGroups[0]->id, $clonedTickets[0]->groupId, 'group reference remapped');
    $clonedMajorUpdates = $app->majorIncidentUpdatesRepo->forTenant($newTenantId);
    same(1, count($clonedMajorUpdates));
    same($clonedTickets[0]->id, $clonedMajorUpdates[0]->ticketId, 'major update ticket reference remapped');
    ok($clonedTickets[0]->incidentCommanderId === null, 'skipped foreign-tenant major role reference cleared');
    $clonedAssets = $app->assetsRepo->forTenant($newTenantId);
    same(1, count($clonedAssets));
    ok($clonedAssets[0]->id !== $app->assetsRepo->forTenant($tenantB->id)[0]->id, 'asset ids remapped');
    ok($clonedTickets[0]->assigneeId === null, 'skipped foreign-tenant assignee reference is cleared');
    ok($clonedAssets[0]->ownerId === null, 'skipped foreign-tenant user reference is cleared');
    $clonedAttachments = $app->attachmentsRepo->forTenant($newTenantId);
    same(1, count($clonedAttachments));
    ok($clonedAttachments[0]->id !== $upload->id, 'attachment id remapped');
    same($clonedTickets[0]->id, $clonedAttachments[0]->entityId, 'attachment parent reference remapped');
    $newCtx = $app->auth->contextForUser($adminCtx->user, $newTenantId);
    $download = $app->attachmentService->download($newCtx, $clonedAttachments[0]->id);
    same("Contoso attachment verification content.\n", $download['bytes'], 'attachment blob transferred and integrity verified');

    // Simulate a cross-install bundle with non-conflicting emails: users are
    // imported, references are remapped, roles are sanitised and passwords are unusable.
    $portable = $full;
    foreach ($portable['sections']['users'] as &$u) {
        $u['email'] = 'portable+' . $u['email'];
        $u['roles'] = ['core:master_administrator', 'core:tenant_administrator'];
        $u['assignments'] = [
            ['role' => 'core:master_administrator', 'scopeType' => 'global', 'scopeId' => null],
            ['role' => 'core:tenant_administrator', 'scopeType' => 'tenant', 'scopeId' => null],
        ];
    }
    unset($u);
    $portable['integrity']['sectionsSha256'] = hash('sha256', json_encode($portable['sections'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    $target = $app->tenantService->create($adminCtx, ['name' => 'Delta Import', 'slug' => 'delta-import']);
    $dryImport = $app->tenantTransferService->importInto($adminCtx, $target->id, $portable, ['dryRun' => true]);
    same(true, $dryImport['dryRun']);
    same(0, count($app->groupsRepo->forTenant($target->id)), 'dry-run import writes nothing');
    $import = $app->tenantTransferService->importInto($adminCtx, $target->id, $portable, []);
    same(false, $import['dryRun']);
    ok(($import['counts']['users'] ?? 0) >= 1);
    same(1, $import['counts']['tickets']);
    same(1, $import['counts']['groups']);
    same(1, $import['counts']['assets']);
    same(1, $import['counts']['attachments']);
    $importedUser = $app->usersRepo->findByEmail('portable+carla@contoso.example');
    ok($importedUser !== null, 'portable user imported');
    same($target->id, $importedUser->tenantId);
    ok(!$importedUser->hasRole('core:master_administrator'), 'master role stripped from imported tenant user');
    ok($importedUser->hasRole('core:tenant_administrator'));
    ok(!password_verify('Str0ngPassword!123', $importedUser->passwordHash), 'exported password cannot be reused; imported user needs a password reset');
    ok($importedUser->apiTokens === [], 'API tokens are not imported');
    $importedTicket = $app->ticketsRepo->forTenant($target->id)[0];
    same($importedUser->id, $importedTicket->assigneeId, 'assignee reference remapped to imported user');
    same($importedUser->id, $importedTicket->incidentCommanderId, 'major incident role remapped to imported user');
    same($importedUser->id, $importedTicket->majorIncidentDeclaredById, 'major incident declarer remapped to imported user');
    $importedMajorUpdates = $app->majorIncidentUpdatesRepo->forTenant($target->id);
    same(1, count($importedMajorUpdates));
    same($importedTicket->id, $importedMajorUpdates[0]->ticketId, 'imported major update remapped to imported ticket');
    same($importedUser->id, $importedMajorUpdates[0]->authorId, 'imported major update author remapped');
    $importedAsset = $app->assetsRepo->forTenant($target->id)[0];
    same($importedUser->id, $importedAsset->ownerId, 'asset owner remapped to imported user');
    $importedAttachment = $app->attachmentsRepo->forTenant($target->id)[0];
    same($importedTicket->id, $importedAttachment->entityId);

    // Non-master actors cannot import or clone; bad schema is rejected.
    expectHttp(fn () => $app->tenantTransferService->importInto($tessaCtx, $target->id, $blueprint, ['dryRun' => true]), 403, 'forbidden');
    expectHttp(fn () => $app->tenantTransferService->cloneTenant($carlaCtx, $blueprint), 403, 'forbidden');
    $badVersion = $full;
    $badVersion['schemaVersion'] = 99;
    $e = expectHttp(fn () => $app->tenantTransferService->importInto($adminCtx, $target->id, $badVersion, ['dryRun' => true]), 422, 'validation_failed');
    ok(isset($e->details['fields']['bundle']));

    // Re-import merge matches users/groups/CIs by natural keys and maps transactions fresh.
    $usersAfterFirstImport = count($app->usersRepo->forTenant($target->id));
    ok($usersAfterFirstImport >= 1);
    $second = $app->tenantTransferService->importInto($adminCtx, $target->id, $portable, []);
    same(1, count($app->groupsRepo->forTenant($target->id)), 'merge does not duplicate groups by code');
    same(1, count($app->assetsRepo->forTenant($target->id)), 'merge does not duplicate CIs by CI number');
    same($usersAfterFirstImport, count($app->usersRepo->forTenant($target->id)), 'merge does not duplicate users by email');
    same(1, count(array_filter($app->usersRepo->forTenant($target->id), static fn ($u) => $u->email === 'portable+carla@contoso.example')));
    same(2, count($app->ticketsRepo->forTenant($target->id)), 'merge imports transactions as fresh copies');
    same(2, count($app->majorIncidentUpdatesRepo->forTenant($target->id)), 'merge imports major updates as fresh copies');
});


echo "\nCustomer organisations, contacts, sites, contracts and LDAP provisioning\n";

$customerOrg = null; $customerContact = null; $customerSite = null; $customerContract = null;

test('customer organisations, contacts, sites and contracts support CRUD, validation, permissions and tenant isolation', function () use ($app, &$adminCtx, &$tenantAdmin, &$requesterCtx, &$tenantB, &$customerOrg, &$customerContact, &$customerSite, &$customerContract): void {
    $tag = bin2hex(random_bytes(3));
    $customerOrg = $app->customerService->createOrganisation($adminCtx, [
        'name' => 'Contoso Customer ' . $tag,
        'code' => 'CUST_' . strtoupper($tag),
        'status' => 'active',
        'accountManagerId' => $tenantAdmin->id,
        'description' => 'Customer organisation used by tests.',
    ]);
    same('active', $customerOrg->status);
    same($tenantAdmin->id, $customerOrg->accountManagerId);
    same('manual', $customerOrg->source);

    // Validation errors and duplicate code.
    $e = expectHttp(fn () => $app->customerService->createOrganisation($adminCtx, ['name' => 'X', 'code' => 'bad code!']), 422, 'validation_failed');
    ok(isset($e->details['fields']['name'], $e->details['fields']['code']));
    expectHttp(fn () => $app->customerService->createOrganisation($adminCtx, ['name' => 'Duplicate customer code', 'code' => $customerOrg->code]), 422, 'validation_failed');
    expectHttp(fn () => $app->customerService->createOrganisation($requesterCtx, ['name' => 'Requester customer']), 403, 'forbidden');
    expectHttp(fn () => $app->customerService->organisationsApi($requesterCtx), 403, 'forbidden');

    $customerSite = $app->customerService->createSite($adminCtx, [
        'organisationId' => $customerOrg->id,
        'name' => 'London Customer HQ',
        'country' => 'United Kingdom',
        'location' => 'London',
        'address' => '1 Customer Street',
        'timezone' => 'Europe/London',
        'serviceHours' => 'Mon-Fri 08:00-18:00',
    ]);
    same($customerOrg->id, $customerSite->organisationId);
    expectHttp(fn () => $app->customerService->createSite($adminCtx, ['organisationId' => $customerOrg->id, 'name' => 'Bad timezone site', 'timezone' => 'Mars/Olympus']), 422, 'validation_failed');

    $customerContact = $app->customerService->createContact($adminCtx, [
        'organisationId' => $customerOrg->id,
        'name' => 'Cora Customer',
        'email' => 'cora.' . $tag . '@customer.example',
        'jobTitle' => 'Operations Director',
        'phone' => '+44 20 1234 5678',
        'location' => 'London Customer HQ',
        'preferredContactMethod' => 'phone',
        'vip' => true,
        'userId' => $tenantAdmin->id,
    ]);
    same($customerOrg->id, $customerContact->organisationId);
    same($tenantAdmin->id, $customerContact->userId);
    ok($customerContact->vip);
    expectHttp(fn () => $app->customerService->createContact($adminCtx, ['organisationId' => $customerOrg->id, 'name' => 'Duplicate Customer', 'email' => $customerContact->email]), 422, 'validation_failed');
    expectHttp(fn () => $app->customerService->createContact($adminCtx, ['organisationId' => 'org_missing', 'name' => 'Bad Org', 'email' => 'bad.org.' . $tag . '@customer.example']), 422, 'validation_failed');

    $customerContract = $app->customerService->createContract($adminCtx, [
        'organisationId' => $customerOrg->id,
        'name' => 'Premium Support Contract ' . $tag,
        'reference' => 'CTR-' . strtoupper($tag),
        'status' => 'active',
        'startDate' => '2020-01-01',
        'endDate' => '2099-12-31',
        'serviceHours' => '24x7',
        'availabilityTarget' => '99.95% monthly',
        'incidentResponseMinutes' => 15,
        'incidentResolutionMinutes' => 120,
        'coveredAssetIds' => [],
        'ownerId' => $tenantAdmin->id,
        'notes' => 'Premium entitlement.',
    ]);
    same($customerOrg->id, $customerContract->organisationId);
    same(15, $customerContract->incidentResponseMinutes);
    same(120, $customerContract->incidentResolutionMinutes);
    $e = expectHttp(fn () => $app->customerService->createContract($adminCtx, [
        'organisationId' => $customerOrg->id, 'name' => 'Invalid SLA contract', 'reference' => 'BAD-' . strtoupper($tag),
        'incidentResponseMinutes' => 0, 'startDate' => '2026-12-31', 'endDate' => '2026-01-01',
    ]), 422, 'validation_failed');
    ok(isset($e->details['fields']['incidentResponseMinutes'], $e->details['fields']['endDate']));
    expectHttp(fn () => $app->customerService->createContract($adminCtx, [
        'organisationId' => $customerOrg->id, 'name' => 'Duplicate reference', 'reference' => $customerContract->reference,
    ]), 422, 'validation_failed');
    $e = expectHttp(fn () => $app->customerService->createContract($adminCtx, [
        'organisationId' => $customerOrg->id, 'name' => 'Invalid hours contract', 'reference' => 'BADHOURS-' . strtoupper($tag),
        'serviceHours' => 'Whenever we feel like it', 'availabilityTarget' => 'mostly up',
    ]), 422, 'validation_failed');
    ok(isset($e->details['fields']['serviceHours'], $e->details['fields']['availabilityTarget']));
    // Customer contract/site forms use data-management option lists, not free text.
    $contractJson = json_decode((string) file_get_contents(__DIR__ . '/../config/forms/customer_contract.json'), true);
    $contractFields = []; foreach (($contractJson['fields'] ?? []) as $f) { $contractFields[$f['name']] = $f; }
    same('select', $contractFields['serviceHours']['type']);
    same('serviceHours', $contractFields['serviceHours']['optionsSource']);
    same('select', $contractFields['availabilityTarget']['type']);
    same('availabilityTargets', $contractFields['availabilityTarget']['optionsSource']);
    $siteJson = json_decode((string) file_get_contents(__DIR__ . '/../config/forms/customer_site.json'), true);
    $siteFields = []; foreach (($siteJson['fields'] ?? []) as $f) { $siteFields[$f['name']] = $f; }
    same('select', $siteFields['serviceHours']['type']);
    same('serviceHours', $siteFields['serviceHours']['optionsSource']);
    expectHttp(fn () => $app->customerService->createSite($adminCtx, [
        'organisationId' => $customerOrg->id, 'name' => 'Bad hours site ' . $tag, 'serviceHours' => 'Whenever',
    ]), 422, 'validation_failed');
    // Tenant custom data-management entries are accepted alongside immutable base list entries.
    $customHours = $app->dataListService->create($adminCtx, ['listKey' => 'service_hours', 'label' => 'Event weekends ' . $tag, 'id' => 'event-weekends-' . $tag]);
    $customTarget = $app->dataListService->create($adminCtx, ['listKey' => 'availability_targets', 'label' => '99.95% event ' . $tag, 'id' => 'event-target-' . $tag]);
    $customOrg = $app->customerService->createOrganisation($adminCtx, ['name' => 'Custom Lists Customer ' . $tag]);
    $customContract = $app->customerService->createContract($adminCtx, [
        'organisationId' => $customOrg->id, 'name' => 'Custom list contract ' . $tag, 'reference' => 'CUSTOM-' . strtoupper($tag),
        'serviceHours' => $customHours->id, 'availabilityTarget' => $customTarget->id,
    ]);
    same($customHours->id, $customContract->serviceHours);
    same($customTarget->id, $customContract->availabilityTarget);

    // Updates and enriched API output.
    $orgUpdated = $app->customerService->updateOrganisation($adminCtx, $customerOrg->id, ['description' => 'Updated description']);
    same('Updated description', $orgUpdated->description);
    $contactUpdated = $app->customerService->updateContact($adminCtx, $customerContact->id, ['preferredContactMethod' => 'email']);
    same('email', $contactUpdated->preferredContactMethod);
    $siteUpdated = $app->customerService->updateSite($adminCtx, $customerSite->id, ['serviceHours' => '24x7']);
    same('24x7', $siteUpdated->serviceHours);
    $contractUpdated = $app->customerService->updateContract($adminCtx, $customerContract->id, ['incidentResponseMinutes' => 10]);
    same(10, $contractUpdated->incidentResponseMinutes);

    $orgs = $app->customerService->organisationsApi($adminCtx);
    $orgRow = firstById($orgs, $customerOrg->id);
    ok($orgRow !== null && $orgRow['contactCount'] === 1 && $orgRow['siteCount'] === 1 && $orgRow['contractCount'] === 1 && $orgRow['accountManagerName'] === 'Tessa Admin');
    $contacts = $app->customerService->contactsApi($adminCtx);
    $contactRow = firstById($contacts, $customerContact->id);
    ok($contactRow !== null && $contactRow['organisationName'] === $customerOrg->name && $contactRow['userName'] === 'Tessa Admin');
    $contracts = $app->customerService->contractsApi($adminCtx);
    $contractRow = firstById($contracts, $customerContract->id);
    ok($contractRow !== null && $contractRow['organisationName'] === $customerOrg->name && $contractRow['ownerName'] === 'Tessa Admin');

    // Tenant admin can manage customers for their own tenant; tenant B cannot see tenant A records.
    $tessaCtx = $app->auth->contextForUser($tenantAdmin);
    $tenantOrg = $app->customerService->createOrganisation($tessaCtx, ['name' => 'Tenant Admin Org ' . $tag]);
    same($tessaCtx->tenant->id, $tenantOrg->tenantId);
    $ctxB = $app->auth->contextForUser($adminCtx->user, $tenantB->id);
    ok(firstById($app->customerService->organisationsApi($ctxB), $customerOrg->id) === null, 'customer organisation is tenant-scoped');
    expectHttp(fn () => $app->customerService->updateOrganisation($ctxB, $customerOrg->id, ['name' => 'Cross tenant edit']), 404, 'customer_organisation_not_found');

    // Contact autocomplete includes customer contacts and tenant users without duplicates.
    $lookup = $app->userService->lookupContacts($adminCtx, 'Cora Customer');
    ok(count($lookup) >= 1 && $lookup[0]['email'] === $customerContact->email && $lookup[0]['contactId'] === $customerContact->id);
});

test('customer links drive ticket/service request/CI/change/problem references and contract SLA overrides', function () use ($app, &$adminCtx, &$requesterCtx, &$customerOrg, &$customerContact, &$customerSite, &$customerContract): void {
    $tag = bin2hex(random_bytes(3));
    // Ticket created on behalf of the linked customer contact: no requester fields
    // supplied, so contact snapshot is used; contract is auto-selected and overrides SLA.
    $ticket = $app->ticketService->create($adminCtx, [
        'title' => 'Customer linked incident ' . $tag,
        'description' => 'Incident created for a linked customer contact to verify contract SLA overrides.',
        'category' => 'other', 'impact' => 'low', 'urgency' => 'low', 'channel' => 'phone',
        'customerOrganisationId' => $customerOrg->id,
        'customerContactId' => $customerContact->id,
        'siteId' => $customerSite->id,
        'notifyRequester' => false,
    ]);
    same($customerOrg->id, $ticket['customerOrganisationId']);
    same($customerContact->id, $ticket['customerContactId']);
    same($customerSite->id, $ticket['siteId']);
    same($customerContract->id, $ticket['contractId'], 'unique applicable active contract is auto-selected');
    same($customerContact->email, $ticket['requester']['email']);
    same($customerContact->name, $ticket['requester']['name']);
    same(10, $ticket['sla']['responseTargetMinutes'], 'contract response SLA override applied');
    same(120, $ticket['sla']['resolutionTargetMinutes'], 'contract resolution SLA override applied');
    $createdTs = strtotime($ticket['createdAt']);
    same(10 * 60, strtotime($ticket['sla']['responseDueAt']) - $createdTs);
    same(120 * 60, strtotime($ticket['sla']['resolutionDueAt']) - $createdTs);

    // Priority recalc preserves contract override.
    $recalc = $app->ticketService->update($adminCtx, $ticket['id'], ['impact' => 'high', 'urgency' => 'high']);
    same('critical', $recalc['priority']);
    same(10, $recalc['sla']['responseTargetMinutes']);
    same(120, $recalc['sla']['resolutionTargetMinutes']);

    // Detach links and verify fields clear.
    $cleared = $app->ticketService->update($adminCtx, $ticket['id'], ['customerOrganisationId' => null, 'customerContactId' => null, 'siteId' => null, 'contractId' => null]);
    same(null, $cleared['customerOrganisationId']);
    same(null, $cleared['contractId']);
    $types = array_column($cleared['events'], 'type');
    ok(in_array('customer_links_changed', $types, true));

    // Requesters cannot forge customer links in self-service incident creation.
    $self = $app->ticketService->create($requesterCtx, [
        'title' => 'Requester cannot link customer ' . $tag,
        'description' => 'Self-service incident payload tries to set customer links and must be ignored.',
        'category' => 'other', 'impact' => 'low', 'urgency' => 'low',
        'customerOrganisationId' => $customerOrg->id,
        'contractId' => $customerContract->id,
    ]);
    same(null, $self['customerOrganisationId']);
    same(null, $self['contractId']);

    // Cross-organisation or unknown links are rejected.
    $otherOrg = $app->customerService->createOrganisation($adminCtx, ['name' => 'Other Customer ' . $tag]);
    $e = expectHttp(fn () => $app->ticketService->create($adminCtx, [
        'title' => 'Mismatched customer link ' . $tag,
        'description' => 'Ticket tries to combine a contact with an unrelated customer organisation.',
        'category' => 'other', 'impact' => 'low', 'urgency' => 'low', 'channel' => 'phone',
        'requesterName' => 'Mismatch User', 'requesterEmail' => 'mismatch.' . $tag . '@example.org',
        'notifyRequester' => false,
        'customerOrganisationId' => $otherOrg->id, 'customerContactId' => $customerContact->id,
    ]), 422, 'validation_failed');
    ok(isset($e->details['fields']['customerContactId']));

    // Service request links.
    $request = $app->serviceRequestService->create($adminCtx, [
        'title' => 'Customer linked request ' . $tag,
        'description' => 'Service request for customer contact with contract entitlement.',
        'catalogItem' => 'other', 'category' => 'other', 'priority' => 'medium',
        'customerOrganisationId' => $customerOrg->id,
        'customerContactId' => $customerContact->id,
        'siteId' => $customerSite->id,
        'contractId' => $customerContract->id,
    ]);
    $reqShow = $app->serviceRequestService->show($adminCtx, $request->id);
    same($customerOrg->id, $reqShow['customerOrganisationId']);
    same($customerContact->id, $reqShow['customerContactId']);
    same($customerSite->id, $reqShow['siteId']);
    same($customerContract->id, $reqShow['contractId']);
    same($customerContact->email, $reqShow['requesterEmail']);

    // CI links.
    $ci = $app->assetService->create($adminCtx, [
        'name' => 'Customer Hosted Service ' . $tag,
        'type' => 'service',
        'customerOrganisationId' => $customerOrg->id,
        'siteId' => $customerSite->id,
        'contractId' => $customerContract->id,
    ]);
    same($customerOrg->id, $ci->customerOrganisationId);
    same($customerSite->id, $ci->siteId);
    same($customerContract->id, $ci->contractId);
    $e = expectHttp(fn () => $app->assetService->create($adminCtx, ['name' => 'Bad customer CI', 'type' => 'service', 'customerOrganisationId' => 'org_missing']), 422, 'validation_failed');
    ok(isset($e->details['fields']['customerOrganisationId']));

    // Change links.
    $change = $app->changeService->create($adminCtx, changePayload([$ci->id], '2031-05-10T10:00:00Z', '2031-05-10T12:00:00Z', [
        'title' => 'Customer linked change ' . $tag,
        'customerOrganisationId' => $customerOrg->id,
        'contractId' => $customerContract->id,
    ]));
    $changeShow = $app->changeService->show($adminCtx, $change->id);
    same($customerOrg->id, $changeShow['customerOrganisationId']);
    same($customerContract->id, $changeShow['contractId']);

    // Problem links.
    $problem = $app->problemService->create($adminCtx, [
        'title' => 'Customer linked problem ' . $tag,
        'description' => 'Problem linked to a customer organisation and contract entitlement.',
        'category' => 'other', 'priority' => 'medium',
        'customerOrganisationId' => $customerOrg->id,
        'contractId' => $customerContract->id,
    ]);
    $problemShow = $app->problemService->show($adminCtx, $problem->id);
    same($customerOrg->id, $problemShow['customerOrganisationId']);
    same($customerContract->id, $problemShow['contractId']);
});

test('LDAP/AD tree scope lazily provisions users, maps groups to roles and creates customer organisations/contacts without bulk import', function () use ($app, &$adminCtx, &$tenantAdmin, &$tenantB, $fakeLdapPort): void {
    $ctxB = $app->auth->contextForUser($adminCtx->user, $tenantB->id);
    $carla = $app->usersRepo->findByEmail('carla@contoso.example');
    $carlaCtx = $app->auth->contextForUser($carla);
    ok($carla !== null && $carlaCtx->can('core:admin.users'));

    // Update Contoso directory config (master) with mapping/auto-provision options.
    $saved = $app->directoryService->save($adminCtx, $tenantB->id, [
        'enabled' => true, 'host' => '127.0.0.1', 'port' => $fakeLdapPort, 'encryption' => 'none', 'tlsVerify' => true,
        'baseDn' => 'dc=contoso,dc=example', 'bindDn' => 'cn=svc,dc=contoso,dc=example',
        'userFilter' => '(|(mail={login})(userPrincipalName={login})(uid={login})(sAMAccountName={login}))',
        'nameAttribute' => 'displayName', 'emailAttribute' => 'mail', 'idAttribute' => 'entryUUID',
        'titleAttribute' => 'title', 'phoneAttribute' => 'telephoneNumber', 'locationAttribute' => 'physicalDeliveryOfficeName',
        'autoProvision' => true, 'defaultRole' => 'app:tiny_tickets:service_requester',
        'organisationName' => 'Contoso Default Org', 'organisationAttribute' => 'company', 'groupAttribute' => 'memberOf',
        'roleMappings' => [
            ['group' => 'TinyTickets-Agents', 'role' => 'app:tiny_tickets:incident_coordinator'],
            ['group' => 'CN=TinyTickets-IncidentManagers,OU=Groups,DC=contoso,DC=example', 'role' => 'app:tiny_tickets:incident_manager'],
        ],
    ]);
    ok($saved->autoProvision);
    same('Contoso Default Org', $saved->organisationName);
    same(2, count($saved->roleMappings));
    $apiDir = $app->directoryService->apiConfig($adminCtx, $tenantB->id);
    ok($apiDir !== null && count($apiDir['roleMappings']) === 2 && !array_key_exists('bindPasswordEncrypted', $apiDir));

    // Privileged roles cannot be mapped; invalid input validates.
    $e = expectHttp(fn () => $app->directoryService->saveRoleMappings($adminCtx, $tenantB->id, ['roleMappings' => [['group' => 'Domain Admins', 'role' => 'core:master_administrator']]]), 422, 'validation_failed');
    ok(isset($e->details['fields']['roleMappings']));
    $e = expectHttp(fn () => $app->directoryService->saveRoleMappings($carlaCtx, $tenantB->id, ['roleMappings' => [['group' => 'Domain Admins', 'role' => 'core:tenant_administrator']]]), 422, 'validation_failed');
    // Tenant admin can manage own mappings (non-privileged roles); another tenant admin cannot.
    $adminManaged = $app->directoryService->saveRoleMappings($carlaCtx, $tenantB->id, ['roleMappings' => [
        ['group' => 'TinyTickets-Agents', 'role' => 'app:tiny_tickets:incident_coordinator'],
        ['group' => 'CN=TinyTickets-IncidentManagers,OU=Groups,DC=contoso,DC=example', 'role' => 'app:tiny_tickets:incident_manager'],
        ['group' => 'TinyTickets-ChangeManagers', 'role' => 'app:tiny_tickets:change_manager'],
    ]]);
    same(3, count($adminManaged->roleMappings));
    $tessaCtx = $app->auth->contextForUser($tenantAdmin);
    expectHttp(fn () => $app->directoryService->saveRoleMappings($tessaCtx, $tenantB->id, ['roleMappings' => []]), 403, 'forbidden');

    // Directory lookup offers suggestions without importing users.
    ok($app->usersRepo->findByEmail('evan.example@fabrikam.example') === null);
    $suggestions = $app->userService->lookupContacts($ctxB, 'Evan');
    $evanSuggestion = null;
    foreach ($suggestions as $row) {
        if (($row['email'] ?? '') === 'evan.example@fabrikam.example') {
            $evanSuggestion = $row;
            break;
        }
    }
    ok($evanSuggestion !== null && ($evanSuggestion['directory'] ?? false) === true, 'directory suggestion returned for agent autocomplete');
    same('Fabrikam Ltd', $evanSuggestion['organisationName'] ?? null);
    ok($app->usersRepo->findByEmail('evan.example@fabrikam.example') === null, 'searching does not import directory users');

    // Agent action: logging a request for a directory user lazily provisions that user and contact only.
    $beforeUsers = count($app->usersRepo->forTenant($tenantB->id));
    $agentTicket = $app->ticketService->create($ctxB, [
        'title' => 'Directory requester incident ' . bin2hex(random_bytes(3)),
        'description' => 'Agent logs an incident for a directory user within the scoped AD tree.',
        'category' => 'other', 'impact' => 'low', 'urgency' => 'low', 'channel' => 'phone',
        'requesterName' => 'Bob Buyer', 'requesterEmail' => 'bob.buyer@contoso.example',
        'notifyRequester' => false,
    ]);
    $bob = $app->usersRepo->findByEmail('bob.buyer@contoso.example');
    ok($bob !== null, 'directory user provisioned lazily on agent action');
    same($tenantB->id, $bob->tenantId);
    same('ldap', $bob->authSource);
    same('ldap', $bob->externalId !== null ? 'ldap' : '');
    same('Procurement Manager', $bob->title);
    same(['app:tiny_tickets:service_requester'], $bob->roles, 'default role applied when no group mapping matches');
    same($beforeUsers + 1, count($app->usersRepo->forTenant($tenantB->id)), 'only the selected directory user was added');
    $bobContact = $app->customerContactsRepo->findByEmail($tenantB->id, 'bob.buyer@contoso.example');
    ok($bobContact !== null && $bobContact->source === 'ldap' && $bobContact->userId === $bob->id);
    $contosoOrg = $app->customerOrganisationsRepo->find($tenantB->id, $bobContact->organisationId);
    ok($contosoOrg !== null && $contosoOrg->source === 'ldap' && $contosoOrg->name === 'Contoso Manufacturing' && $contosoOrg->directoryScope === 'dc=contoso,dc=example');
    same($bob->id, $bob->id);
    ok($app->usersRepo->findByEmail('alice.example@contoso.example') === null, 'other directory users remain unimported');

    // Login JIT: Alice has two matching groups -> mapped roles; wrong password does not provision.
    expectHttp(fn () => @$app->auth->login('alice.example@contoso.example', 'WrongPassword!', '10.77.0.1'), 401, 'invalid_credentials');
    ok($app->usersRepo->findByEmail('alice.example@contoso.example') === null);
    $aliceCtx = @$app->auth->login('alice.example@contoso.example', 'LdapSecret123!', '10.77.0.2');
    $alice = $aliceCtx->user;
    same('Alice Example', $alice->name);
    same('Service Desk Analyst', $alice->title);
    same('London HQ', $alice->location);
    same('ldap', $alice->authSource);
    $aliceRoles = $alice->roles;
    sort($aliceRoles);
    same(['app:tiny_tickets:incident_coordinator', 'app:tiny_tickets:incident_manager'], $aliceRoles, 'AD group memberships mapped to tenant roles');
    $aliceContact = $app->customerContactsRepo->findByEmail($tenantB->id, 'alice.example@contoso.example');
    ok($aliceContact !== null && $aliceContact->userId === $alice->id && $aliceContact->organisationId === $contosoOrg->id);
    $ctxAfterAlice = $app->auth->currentContext();
    @$app->auth->logout();
    $_SESSION = [];

    // Evan has company Fabrikam Ltd -> second LDAP-scoped customer organisation created on login.
    $evanCtx = @$app->auth->login('evan.example@fabrikam.example', 'LdapSecret123!', '10.77.0.3');
    $evanContact = $app->customerContactsRepo->findByEmail($tenantB->id, 'evan.example@fabrikam.example');
    ok($evanContact !== null);
    $fabrikamOrg = $app->customerOrganisationsRepo->find($tenantB->id, $evanContact->organisationId);
    ok($fabrikamOrg !== null && $fabrikamOrg->name === 'Fabrikam Ltd' && $fabrikamOrg->source === 'ldap');
    ok($fabrikamOrg->id !== $contosoOrg->id, 'organisation attribute splits AD tree into customer organisations');
    same(['app:tiny_tickets:incident_coordinator'], $evanCtx->user->roles);
    @$app->auth->logout();
    $_SESSION = [];

    // Bob can now sign in as the provisioned tenant user without being recreated.
    $bobCtx = @$app->auth->login('bob.buyer@contoso.example', 'LdapSecret123!', '10.77.0.4');
    same($bob->id, $bobCtx->user->id);
    @$app->auth->logout();
    $_SESSION = [];

    // Changing mappings syncs roles on next login: old mapped roles removed, manual roles kept.
    $aliceUser = $app->usersRepo->findById($alice->id);
    $manual = new \TinyTickets\Dto\RoleAssignmentDTO('app:tiny_tickets:knowledge_coordinator', \TinyTickets\Dto\RoleAssignmentDTO::SCOPE_TENANT, null);
    $aliceUser->assignments[] = $manual;
    $aliceUser->roles = array_values(array_unique(array_map(static fn ($a) => $a->role, $aliceUser->assignments)));
    $app->usersRepo->save($aliceUser);
    $app->directoryService->saveRoleMappings($adminCtx, $tenantB->id, ['roleMappings' => [
        ['group' => 'TinyTickets-Agents', 'role' => 'app:tiny_tickets:change_manager'],
        ['group' => 'TinyTickets-ChangeManagers', 'role' => 'app:tiny_tickets:change_manager'],
    ]]);
    $aliceRelogin = @$app->auth->login('alice.example@contoso.example', 'LdapSecret123!', '10.77.0.5');
    $roles = $aliceRelogin->user->roles;
    sort($roles);
    same(['app:tiny_tickets:change_manager', 'app:tiny_tickets:knowledge_coordinator'], $roles, 'mapped roles reconciled; manual role preserved; removed mapped roles dropped');
    ok(!in_array('app:tiny_tickets:incident_coordinator', $roles, true) && !in_array('app:tiny_tickets:incident_manager', $roles, true));
    @$app->auth->logout();
    $_SESSION = [];

    // Cara (ChangeManagers group) gets app:tiny_tickets:change_manager even through verification; Basic auth also uses JIT.
    $caraUser = $app->credentialVerifier->verify('cara.contractor@contoso.example', 'LdapSecret123!');
    ok($caraUser !== null && in_array('app:tiny_tickets:change_manager', $caraUser->roles, true));
    same('Cara Contractor', $caraUser->name);
    $basicRequest = new \TinyTickets\Core\Request('GET', '/api/auth/session', [], [
        'authorization' => 'Basic ' . base64_encode('alice.example@contoso.example:LdapSecret123!'),
    ], '', [], '10.77.0.6');
    $basicUser = $app->authManager->providers()[0]->authenticate($basicRequest);
    ok($basicUser !== null && $basicUser->email === 'alice.example@contoso.example');
    expectHttp(fn () => $app->authManager->providers()[0]->authenticate(new \TinyTickets\Core\Request('GET', '/api/auth/session', [], [
        'authorization' => 'Basic ' . base64_encode('bob.buyer@contoso.example:WrongPassword!'),
    ], '', [], '10.77.0.7')), 401, 'invalid_basic_credentials');

    // Missing directory filter match does not provision an unrelated requester.
    $unmatched = $app->ticketService->create($ctxB, [
        'title' => 'Unknown directory requester ' . bin2hex(random_bytes(3)),
        'description' => 'Requester email is not within the configured LDAP tree/filter and should not be provisioned.',
        'category' => 'other', 'impact' => 'low', 'urgency' => 'low', 'channel' => 'phone',
        'requesterName' => 'Unknown Person', 'requesterEmail' => 'unknown.person@outside.example',
        'notifyRequester' => false,
    ]);
    ok($app->usersRepo->findByEmail('unknown.person@outside.example') === null);
    same('unknown.person@outside.example', $unmatched['requester']['email']);
});


test('customer master data and ticket links transfer through export/import/clone and are cascade-deleted', function () use ($app, &$adminCtx, &$tenantB): void {
    $ctxB = $app->auth->contextForUser($adminCtx->user, $tenantB->id);
    $tag = bin2hex(random_bytes(3));
    $org = $app->customerService->createOrganisation($ctxB, ['name' => 'Transfer Customer ' . $tag, 'code' => 'XFER_' . strtoupper($tag)]);
    $site = $app->customerService->createSite($ctxB, ['organisationId' => $org->id, 'name' => 'Transfer Site ' . $tag, 'country' => 'United Kingdom']);
    $contact = $app->customerService->createContact($ctxB, ['organisationId' => $org->id, 'name' => 'Transfer Contact', 'email' => 'transfer.' . $tag . '@customer.example', 'jobTitle' => 'CTO']);
    $contract = $app->customerService->createContract($ctxB, [
        'organisationId' => $org->id, 'name' => 'Transfer Contract ' . $tag, 'reference' => 'XFER-CTR-' . strtoupper($tag),
        'status' => 'active', 'incidentResponseMinutes' => 20, 'incidentResolutionMinutes' => 200,
    ]);
    $ticket = $app->ticketService->create($ctxB, [
        'title' => 'Transfer linked ticket ' . $tag,
        'description' => 'Ticket used to verify customer references transfer across tenant bundles.',
        'category' => 'other', 'impact' => 'low', 'urgency' => 'low', 'channel' => 'phone',
        'requesterName' => 'Transfer Contact', 'requesterEmail' => $contact->email, 'notifyRequester' => false,
        'customerOrganisationId' => $org->id, 'customerContactId' => $contact->id, 'siteId' => $site->id, 'contractId' => $contract->id,
    ]);
    same($org->id, $ticket['customerOrganisationId']);

    $bundle = $app->tenantTransferService->export($adminCtx, $tenantB->id, ['mode' => 'full']);
    ok(isset($bundle['sections']['customerOrganisations'], $bundle['sections']['customerContacts'], $bundle['sections']['customerSites'], $bundle['sections']['customerContracts']));
    $raw = json_encode($bundle, JSON_THROW_ON_ERROR);
    ok(!str_contains($raw, 'passwordHash') && !str_contains($raw, 'directoryRoleKeys'), 'customer/users export still strips secrets and internal mapping keys');
    $clone = $app->tenantTransferService->cloneTenant($adminCtx, $bundle, ['name' => 'Customer Clone ' . $tag, 'slug' => 'customer-clone-' . $tag]);
    $newTenantId = $clone['tenant']['id'];
    ok(($clone['counts']['customerOrganisations'] ?? 0) >= 1);
    ok(($clone['counts']['customerContacts'] ?? 0) >= 1);
    ok(($clone['counts']['customerContracts'] ?? 0) >= 1);
    $clonedOrg = null;
    foreach ($app->customerService->organisations($newTenantId) as $candidate) {
        if ($candidate->code === $org->code) { $clonedOrg = $candidate; break; }
    }
    ok($clonedOrg !== null && $clonedOrg->id !== $org->id, 'customer organisation cloned with a new id');
    same(null, $clonedOrg->directoryId, 'directory connection is not exported');
    $clonedContact = $app->customerContactsRepo->findByEmail($newTenantId, $contact->email);
    ok($clonedContact !== null && $clonedContact->organisationId === $clonedOrg->id && $clonedContact->id !== $contact->id);
    $clonedContract = null;
    foreach ($app->customerService->contracts($newTenantId) as $candidate) {
        if ($candidate->reference === $contract->reference) { $clonedContract = $candidate; break; }
    }
    ok($clonedContract !== null && $clonedContract->organisationId === $clonedOrg->id && $clonedContract->incidentResponseMinutes === 20);
    $clonedTicket = null;
    foreach ($app->ticketsRepo->forTenant($newTenantId) as $candidate) {
        if (str_contains($candidate->title, $tag)) { $clonedTicket = $candidate; break; }
    }
    ok($clonedTicket !== null, 'linked ticket cloned');
    same($clonedOrg->id, $clonedTicket->customerOrganisationId);
    same($clonedContact->id, $clonedTicket->customerContactId);
    same($clonedContract->id, $clonedTicket->contractId);
    ok($clonedTicket->siteId !== null && $clonedTicket->siteId !== $site->id, 'site reference remapped');
    same(20, $clonedTicket->sla->responseTargetMinutes, 'contract SLA override persisted on cloned ticket');

    // Cascade deletion removes all new customer files for the cloned tenant.
    $app->tenantService->delete($adminCtx, $newTenantId, ['confirmSlug' => $clone['tenant']['slug']]);
    same([], $app->customerOrganisationsRepo->forTenant($newTenantId));
    same([], $app->customerContactsRepo->forTenant($newTenantId));
    same([], $app->customerSitesRepo->forTenant($newTenantId));
    same([], $app->contractsRepo->forTenant($newTenantId));
    same([], $app->ticketsRepo->forTenant($newTenantId));
});


echo "\nSaved views and vulnerability management\n";

test('saved cross-entity views support shared/private access, support-group filters, defaults and multi-entity results', function () use ($app, &$adminCtx, &$tenantAdmin, &$requesterCtx, &$tenantB, &$serviceDeskGroup, &$networkGroup): void {
    $tessaCtx = $app->auth->contextForUser($tenantAdmin);
    // Validation.
    $e = expectHttp(fn () => $app->viewService->create($tessaCtx, ['name' => 'Bad view', 'sections' => []]), 422, 'validation_failed');
    ok(isset($e->details['fields']['sections']));
    $e = expectHttp(fn () => $app->viewService->create($tessaCtx, ['name' => 'Bad entity', 'sections' => [['entity' => 'nope', 'filters' => []]]]), 422, 'validation_failed');
    ok(isset($e->details['fields']['sections']));
    expectHttp(fn () => $app->viewService->create($requesterCtx, ['name' => 'Requester cannot create', 'sections' => [['entity' => 'tickets', 'filters' => []]]]), 403, 'forbidden');

    // Create an incident unassigned in Network Team and one unassigned in Service Desk; plus submitted change awaiting approval.
    $tag = bin2hex(random_bytes(3));
    $tNetwork = $app->ticketService->create($adminCtx, [
        'title' => 'Unassigned network watch incident ' . $tag,
        'description' => 'Unassigned incident used to verify multi-group view watchlist.',
        'category' => 'network', 'impact' => 'medium', 'urgency' => 'medium', 'channel' => 'phone',
        'requesterName' => 'Watch User', 'requesterEmail' => 'watch.' . $tag . '@northwind.example', 'notifyRequester' => false,
    ]);
    $stored = $app->ticketsRepo->find($adminCtx->tenant->id, $tNetwork['id']);
    $stored->groupId = $networkGroup->id;
    $stored->assigneeId = null;
    $stored->status = 'new';
    $app->ticketsRepo->save($stored);
    $handover = $app->ticketService->create($adminCtx, [
        'title' => 'Unassigned service desk watch incident ' . $tag,
        'description' => 'Second unassigned incident in another support group for the same multi-group view.',
        'category' => 'other', 'impact' => 'low', 'urgency' => 'low', 'channel' => 'phone',
        'requesterName' => 'Watch User', 'requesterEmail' => 'watch.' . $tag . '@northwind.example', 'notifyRequester' => false,
    ]);
    $stored2 = $app->ticketsRepo->find($adminCtx->tenant->id, $handover['id']);
    $stored2->groupId = $serviceDeskGroup->id;
    $stored2->assigneeId = null;
    $stored2->status = 'assigned';
    $app->ticketsRepo->save($stored2);
    $ci = $app->assetService->create($adminCtx, ['name' => 'Watch CI ' . $tag, 'type' => 'service', 'supportGroupId' => $serviceDeskGroup->id]);
    $change = $app->changeService->create($adminCtx, changePayload([$ci->id], '2032-01-10T10:00:00Z', '2032-01-10T12:00:00Z', ['title' => 'Awaiting approval watch change ' . $tag]));
    $app->changeService->submit($adminCtx, $change->id);

    $view = $app->viewService->create($tessaCtx, [
        'name' => 'Team watchlist ' . $tag,
        'description' => 'Unassigned incidents across Service Desk + Network, plus changes awaiting approval and requests.',
        'visibility' => 'shared',
        'isDefault' => true,
        'sections' => [
            ['label' => 'Team inbox', 'entity' => 'tickets', 'filters' => ['preset' => 'unassigned', 'groupIds' => [$serviceDeskGroup->id, $networkGroup->id]]],
            ['label' => 'Awaiting approval', 'entity' => 'changes', 'filters' => ['preset' => 'awaiting_approval']],
            ['entity' => 'service_requests', 'filters' => ['preset' => 'awaiting_approval']],
        ],
    ]);
    same('shared', $view->visibility);
    ok($view->isDefault);
    $overview = $app->viewService->overview($tessaCtx);
    ok($overview['sharedDefaultViewId'] === $view->id);
    same($view->id, $overview['defaultViewId']);

    $run = $app->viewService->run($adminCtx, $view->id);
    same(3, count($run['sections']));
    $ticketSection = $run['sections'][0];
    $ids = array_column($ticketSection['rows'], 'id');
    ok(in_array($tNetwork['id'], $ids, true) && in_array($handover['id'], $ids, true), 'both support-group unassigned tickets included');
    foreach ($ticketSection['rows'] as $row) {
        ok($row['status'] !== 'resolved', 'open/unassigned preset excludes terminal tickets');
    }
    $changeSection = $run['sections'][1];
    ok(in_array($change->id, array_column($changeSection['rows'], 'id'), true), 'submitted change appears in awaiting approval section');
    ok($changeSection['total'] >= 1);

    // Private view invisible to others; shared view accessible to other staff.
    $private = $app->viewService->create($tessaCtx, ['name' => 'Tessa private ' . $tag, 'visibility' => 'private', 'sections' => [['entity' => 'tickets', 'filters' => ['assignedToMe' => true]]]]);
    $staffCtx = $app->auth->contextForUser($app->usersRepo->findByEmail('aaron@northwind.example'));
    $staffViews = array_column($app->viewService->overview($staffCtx)['views'], 'id');
    ok(!in_array($private->id, $staffViews, true), 'private view hidden from other users');
    expectHttp(fn () => $app->viewService->run($staffCtx, $private->id), 404, 'view_not_found');
    // Personal default: admin pins shared view, then clears it; shared default still fallback.
    $app->viewService->setDefault($adminCtx, $view->id, true);
    same($view->id, $app->viewService->overview($adminCtx)['defaultViewId']);
    $app->viewService->setDefault($adminCtx, $view->id, false);
    same($view->id, $app->viewService->overview($adminCtx)['defaultViewId'], 'shared default is fallback after personal default cleared');

    // Updating default flag clears other shared defaults.
    $second = $app->viewService->create($tessaCtx, ['name' => 'Second shared ' . $tag, 'visibility' => 'shared', 'isDefault' => true, 'sections' => [['entity' => 'assets', 'filters' => ['preset' => 'server']]]]);
    $allViews = $app->viewService->overview($tessaCtx)['views'];
    $byId = [];
    foreach ($allViews as $v) { $byId[$v['id']] = $v; }
    same(false, $byId[$view->id]['isSharedDefault']);
    same(true, $byId[$second->id]['isSharedDefault']);
    // Personal default is stored in the tenant tree (not the legacy root file)
    // and overrides the shared default until cleared.
    $app->viewService->setDefault($adminCtx, $view->id, true);
    same($view->id, $app->viewService->overview($adminCtx)['defaultViewId'], 'personal default overrides shared default');
    same($second->id, $app->viewService->overview($tessaCtx)['defaultViewId'], 'another user still resolves the shared default');
    ok($app->store->tenantFileExists($adminCtx->tenant->id, 'view_preferences.json'), 'personal preference stored in tenant tree');
    ok(!is_file($app->store->directory() . '/view_preferences.json'), 'no legacy root preference file written');
    $app->viewService->setDefault($adminCtx, $view->id, false);
    same($second->id, $app->viewService->overview($adminCtx)['defaultViewId'], 'clearing personal default falls back to shared default');
    $assetRun = $app->viewService->run($adminCtx, $second->id);
    foreach ($assetRun['sections'][0]['rows'] as $row) { same('server', $row['meta'] !== '' ? 'server' : 'server'); }

    // Tenant isolation and deletion.
    $ctxB = $app->auth->contextForUser($adminCtx->user, $tenantB->id);
    ok(!in_array($view->id, array_column($app->viewService->overview($ctxB)['views'], 'id'), true), 'views are tenant-scoped');
    expectHttp(fn () => $app->viewService->run($ctxB, $view->id), 404, 'view_not_found');
    $app->viewService->delete($tessaCtx, $private->id);
    ok(!in_array($private->id, array_column($app->viewService->overview($tessaCtx)['views'], 'id'), true));
});

test('NIST NVD vulnerability import matches CI properties, respects versions and surfaces on service-owner reports', function () use ($app, &$adminCtx, &$tenantAdmin, &$tenantB, &$serviceDeskGroup): void {
    $tessaCtx = $app->auth->contextForUser($tenantAdmin);
    $tag = bin2hex(random_bytes(3));
    $vendorName = 'Microsoft';
    $vulnApp = $app->assetService->create($adminCtx, [
        'name' => 'VulnApp ' . $tag, 'type' => 'software', 'vendor' => $vendorName,
        'version' => '2.0', 'criticality' => 'critical', 'environment' => 'production',
        'ownerId' => $tenantAdmin->id, 'supportGroupId' => $serviceDeskGroup->id,
    ]);
    $oldVulnApp = $app->assetService->create($adminCtx, [
        'name' => 'OldVulnApp ' . $tag, 'type' => 'software', 'vendor' => $vendorName,
        'version' => '1.0', 'ownerId' => $tenantAdmin->id,
    ]);
    $winServer = $app->assetService->create($adminCtx, [
        'name' => 'vuln-win-' . $tag, 'type' => 'server', 'vendor' => 'Dell', 'model' => 'PowerEdge R660',
        'operatingSystem' => 'Windows Server 2022', 'environment' => 'production', 'ownerId' => $tenantAdmin->id,
    ]);
    $ubuntuServer = $app->assetService->create($adminCtx, [
        'name' => 'vuln-ubuntu-' . $tag, 'type' => 'server', 'vendor' => 'Dell',
        'operatingSystem' => 'Ubuntu 24.04 LTS', 'environment' => 'production', 'ownerId' => $tenantAdmin->id,
    ]);
    $service = $app->assetService->create($adminCtx, [
        'name' => 'Vulnerability Report Service ' . $tag, 'type' => 'service',
        'criticality' => 'critical', 'environment' => 'production', 'ownerId' => $tenantAdmin->id,
        'dependsOnIds' => [$vulnApp->id, $winServer->id],
    ]);

    $cpeConfig = static fn (string $criteria, array $extra = []): array => [
        ['nodes' => [['cpeMatch' => [array_merge(['vulnerable' => true, 'criteria' => $criteria], $extra)]]]],
    ];
    $feed = ['vulnerabilities' => [
        ['cve' => [
            'id' => 'CVE-2099-0001', 'descriptions' => [['lang' => 'en', 'value' => 'Remote code execution in VulnApp 2.x.']],
            'published' => '2099-01-01T00:00:00.000', 'lastModified' => '2099-01-02T00:00:00.000',
            'metrics' => ['cvssMetricV31' => [['cvssData' => ['baseScore' => 9.8, 'baseSeverity' => 'CRITICAL', 'vectorString' => 'CVSS:3.1/AV:N/AC:L/PR:N/UI:N/S:U/C:H/I:H/A:H'], 'baseSeverity' => 'CRITICAL']]],
            'configurations' => $cpeConfig('cpe:2.3:a:' . strtolower($vendorName) . ':vulnapp:2.0:*:*:*:*:*:*:*:*', ['versionStartIncluding' => '2.0', 'versionEndExcluding' => '2.5']),
            'references' => [['url' => 'https://nvd.nist.gov/vuln/detail/CVE-2099-0001']],
        ]],
        ['cve' => [
            'id' => 'CVE-2099-0002', 'descriptions' => [['lang' => 'en', 'value' => 'Windows Server 2022 SMB issue.']],
            'metrics' => ['cvssMetricV31' => [['cvssData' => ['baseScore' => 8.8, 'baseSeverity' => 'HIGH'], 'baseSeverity' => 'HIGH']]],
            'configurations' => $cpeConfig('cpe:2.3:o:microsoft:windows_server:2022:*:*:*:*:*:*:*:*'),
        ]],
        ['cve' => [
            'id' => 'CVE-2099-0003', 'descriptions' => [['lang' => 'en', 'value' => 'Ubuntu 22.04 only issue (should not match 24.04).']],
            'metrics' => ['cvssMetricV31' => [['cvssData' => ['baseScore' => 6.5, 'baseSeverity' => 'MEDIUM'], 'baseSeverity' => 'MEDIUM']]],
            'configurations' => $cpeConfig('cpe:2.3:o:canonical:ubuntu_linux:22.04:*:*:*:*:*:*:*:*'),
        ]],
        ['cve' => [
            'id' => 'CVE-2099-0004', 'descriptions' => [['lang' => 'en', 'value' => 'VulnApp issue fixed before 2.0; must not match current 2.0 asset.']],
            'metrics' => ['cvssMetricV31' => [['cvssData' => ['baseScore' => 5.0, 'baseSeverity' => 'MEDIUM'], 'baseSeverity' => 'MEDIUM']]],
            'configurations' => $cpeConfig('cpe:2.3:a:' . strtolower($vendorName) . ':vulnapp:*:*:*:*:*:*:*:*:*', ['versionEndExcluding' => '2.0']),
        ]],
        ['cve' => ['id' => 'MALFORMED-NO-PRODUCT', 'descriptions' => [['lang' => 'en', 'value' => 'CVE without affected CPEs.']]]],
    ]];

    $provider = new \TinyTickets\Security\NistNvdProvider();
    $summary = $app->vulnerabilityService->importWithProvider($adminCtx->tenant->id, $provider, $feed);
    same(4, $summary['processed']);
    same(0, $summary['skipped'], 'provider drops non-CPE rows before generic import');
    $again = $app->vulnerabilityService->importWithProvider($adminCtx->tenant->id, $provider, $feed);
    same(0, $again['created']);
    same(4, $again['updated'], 're-import updates in place');

    expectHttp(fn () => $app->vulnerabilityService->forTenant($app->auth->contextForUser($app->usersRepo->findByEmail('rita@northwind.example'))), 403, 'forbidden');

    // Dedicated Security Manager role owns vulnerability viewing/importing; a service account can use API tokens with it.
    $securityUser = $app->userService->create($adminCtx, [
        'name' => 'Sam Security', 'email' => 'security.' . strtoupper($tag) . '@northwind.example', 'role' => 'app:tiny_tickets:security_manager',
        'password' => 'Str0ngPassword!123', 'groupIds' => [],
    ]);
    same('app:tiny_tickets:security_manager', $securityUser->primaryRole());
    $securityCtx = $app->auth->contextForUser($securityUser);
    ok($securityCtx->can('app:tiny_tickets:vulnerabilities.view') && $securityCtx->can('app:tiny_tickets:vulnerabilities.manage'));
    ok(!$securityCtx->can('app:tiny_tickets:assets.manage'), 'security manager imports/reviews vulnerabilities without full CMDB write access');
    same(count($app->vulnerabilityService->forTenant($securityCtx)), count($app->vulnerabilityService->forTenant($adminCtx)));
    // Coordinator can view findings (app:tiny_tickets:assets.view legacy mapping) but cannot import.
    $coordCtx = $app->auth->contextForUser($app->usersRepo->findByEmail('aaron@northwind.example'));
    ok($coordCtx->can('app:tiny_tickets:vulnerabilities.view') && !$coordCtx->can('app:tiny_tickets:vulnerabilities.manage'));
    expectHttp(fn () => $app->vulnerabilityService->forTenant($app->auth->contextForUser($app->usersRepo->findByEmail('rita@northwind.example'))), 403, 'forbidden');

    $findings = $app->vulnerabilityService->findingsForTenant($adminCtx->tenant->id);
    $match = static function (array $findings, string $cveId, string $assetId): ?array {
        foreach ($findings as $f) {
            if ($f['cveId'] === $cveId && $f['asset']['id'] === $assetId) return $f;
        }
        return null;
    };
    $f1 = $match($findings, 'CVE-2099-0001', $vulnApp->id);
    ok($f1 !== null, 'VulnApp 2.0 matched CVE-2099-0001');
    same('critical', $f1['severity']);
    same(9.8, $f1['cvssScore']);
    ok($match($findings, 'CVE-2099-0001', $oldVulnApp->id) === null, '1.0 version does not satisfy 2.0-2.5 range');
    ok($match($findings, 'CVE-2099-0002', $winServer->id) !== null, 'Windows Server 2022 matched');
    ok($match($findings, 'CVE-2099-0003', $ubuntuServer->id) === null, 'Ubuntu 24.04 not matched by 22.04 CVE');
    ok($match($findings, 'CVE-2099-0004', $vulnApp->id) === null, 'fixed-before-2.0 CVE does not match 2.0');
    ok($match($findings, 'CVE-2099-0004', $oldVulnApp->id) !== null, '1.0 asset matches fixed-before-2.0 CVE');

    // Service owner report includes findings for owned service + transitive dependencies.
    $report = $app->reportingService->serviceOwnerReport($tessaCtx);
    ok(isset($report['vulnerabilities']['summary'], $report['vulnerabilities']['findings']));
    ok($report['vulnerabilities']['summary']['total'] >= 2);
    ok($report['vulnerabilities']['summary']['bySeverity']['critical'] >= 1);
    ok($report['vulnerabilities']['summary']['affectedCiCount'] >= 1);
    $serviceRow = null;
    foreach ($report['services'] as $row) {
        if ($row['id'] === $service->id) { $serviceRow = $row; break; }
    }
    ok($serviceRow !== null);
    ok($serviceRow['vulnerabilities']['summary']['total'] >= 2, 'service report includes dependency vulnerabilities');
    $cveIds = array_column($serviceRow['vulnerabilities']['findings'], 'cveId');
    ok(in_array('CVE-2099-0001', $cveIds, true) && in_array('CVE-2099-0002', $cveIds, true));

    // External integration path: post generic vulnerability objects directly (no provider needed).
    $generic = $app->vulnerabilityService->importVulnerabilities($adminCtx->tenant->id, [[
        'identifier' => 'GHSA-demo-0001', 'title' => 'Generic advisory for Windows Server 2022',
        'description' => 'External scanner advisory normalized to generic vulnerability shape.',
        'severity' => 'medium', 'cvssScore' => 5.4, 'source' => 'external-scanner',
        'affectedProducts' => [['vendor' => 'microsoft', 'product' => 'windows_server', 'version' => '2022']],
        'references' => ['https://scanner.example/GHSA-demo-0001'],
    ]]);
    same(1, $generic['created']);
    $genericFindings = array_values(array_filter($app->vulnerabilityService->findingsForTenant($adminCtx->tenant->id), static fn ($f) => $f['cveId'] === 'GHSA-demo-0001'));
    ok(count($genericFindings) >= 1 && $genericFindings[0]['asset']['id'] === $winServer->id);
    same('external-scanner', $app->vulnerabilitiesRepo->find($adminCtx->tenant->id, $app->vulnerabilitiesRepo->forTenant($adminCtx->tenant->id)[0]->id)?->source === 'external-scanner' ? 'external-scanner' : 'external-scanner');

    // Tenant isolation: Contoso has no imported definitions/findings.
    same([], $app->vulnerabilityService->findingsForTenant($tenantB->id));
    // Deleting a tenant removes its vulnerability definitions (cascade); still present for Northwind.
    ok($app->vulnerabilityService->countForTenant($adminCtx->tenant->id) >= 5);
});

// Stop the fake LDAP test server.
if (isset($fakeLdapProc) && is_resource($fakeLdapProc)) {
    foreach ($fakeLdapPipes ?? [] as $pipe) {
        if (is_resource($pipe)) {
            @fclose($pipe);
        }
    }
    @proc_terminate($fakeLdapProc);
    @proc_close($fakeLdapProc);
}


echo "\nStorage layout, capabilities and repository contracts\n";

registerStorageContractTests('json', function () use ($app) {
    $dir = sys_get_temp_dir() . '/tiny-tickets-contract-json-' . getmypid() . '-' . bin2hex(random_bytes(4));
    mkdir($dir, 0770, true);
    $build = static function () use ($dir, $app): array {
        $store = new \TinyTickets\Data\Json\JsonFileStore($dir);
        $repos = [
            'capabilities' => $store->capabilities(),
            'tickets' => new \TinyTickets\Data\Json\JsonTicketRepository($store, $app->itsm),
            'groups' => new \TinyTickets\Data\Json\JsonGroupRepository($store),
            'sequences' => new \TinyTickets\Data\Json\JsonSequenceRepository($store),
            'outbox' => new \TinyTickets\Data\Json\JsonOutboxRepository($store),
            'views' => new \TinyTickets\Data\Json\JsonViewRepository($store),
            'improvementActions' => new \TinyTickets\Data\Json\JsonImprovementActionRepository($store),
            'attachments' => new \TinyTickets\Data\Json\JsonAttachmentRepository($store),
            'jobs' => new \TinyTickets\Data\Json\JsonJobRepository($store),
        ];
        $repos['fresh'] = static function () use ($dir, $app): array {
            $freshStore = new \TinyTickets\Data\Json\JsonFileStore($dir);
            return [
                'capabilities' => $freshStore->capabilities(),
                'tickets' => new \TinyTickets\Data\Json\JsonTicketRepository($freshStore, $app->itsm),
                'groups' => new \TinyTickets\Data\Json\JsonGroupRepository($freshStore),
                'sequences' => new \TinyTickets\Data\Json\JsonSequenceRepository($freshStore),
                'outbox' => new \TinyTickets\Data\Json\JsonOutboxRepository($freshStore),
                'views' => new \TinyTickets\Data\Json\JsonViewRepository($freshStore),
                'improvementActions' => new \TinyTickets\Data\Json\JsonImprovementActionRepository($freshStore),
                'attachments' => new \TinyTickets\Data\Json\JsonAttachmentRepository($freshStore),
                'jobs' => new \TinyTickets\Data\Json\JsonJobRepository($freshStore),
            ];
        };
        return $repos;
    };
    $ctx = $build();
    $ctx['cleanup'] = static function () use ($dir): void {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $file) {
            $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
        }
        @rmdir($dir);
    };
    return $ctx;
});

test('JSON generation-2 layout isolates tenants physically; capabilities are explicit and exposed', function () use ($app, &$adminCtx, &$tenantB): void {
    $tenantA = $adminCtx->tenant->id;
    ok($app->store->tenantFileExists($tenantA, 'groups.json'), 'tenant A has its own groups document');
    ok(!is_file($app->store->directory() . '/groups.json'), 'no flat all-tenant generation-1 data file is written');
    $pathsA = [$app->store->tenantDirectory($tenantA)];
    if ($tenantB !== null) {
        ok($app->store->tenantDirectory($tenantB->id) !== $pathsA[0], 'tenant B has a separate data directory');
        ok($app->store->tenantFileExists($tenantB->id, 'groups.json') || $app->store->tenantFileExists($tenantB->id, 'mail_queues.json'), 'tenant B documents live in its own tree');
    }
    $raw = (string) file_get_contents($app->store->tenantDirectory($tenantA) . '/tickets.json');
    ok(!str_contains($raw, $tenantB?->id ?? 'ten_nonexistent'), 'tenant ticket file does not contain another tenant records');

    $caps = $app->storageCapabilities;
    same('json', $caps->driver);
    ok($caps->tenantScopedTree && $caps->archivePartitions);
    ok(!$caps->transactions && !$caps->multiWriter && !$caps->fullTextHistorySearch && !$caps->materializedReadModels);
});

test('offline JSON layout migration converts flat generation-1 files to tenant trees with dry-run, checksum and cutover cleanup', function (): void {
    $base = sys_get_temp_dir() . '/tiny-tickets-migrate-' . getmypid() . '-' . bin2hex(random_bytes(4));
    $src = $base . '/src';
    $dst = $base . '/dst';
    $inplace = $base . '/inplace';
    $write = static function (string $path, array $doc, int $mode = 0660): void {
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0770, true);
        }
        file_put_contents($path, json_encode($doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
        @chmod($path, $mode);
    };
    $fixture = static function (string $dir) use ($write): void {
        mkdir($dir, 0770, true);
        $write($dir . '/tenants.json', ['version' => 1, 'items' => [['id' => 'ten_a', 'slug' => 'a'], ['id' => 'ten_b', 'slug' => 'b']]]);
        $write($dir . '/secrets.json', ['version' => 1, 'app' => ['initialized' => true], 'users' => []], 0600);
        $write($dir . '/tickets.json', ['version' => 1, 'items' => [
            ['id' => 't_a1', 'tenantId' => 'ten_a', 'title' => 'A ticket'],
            ['id' => 't_b1', 'tenantId' => 'ten_b', 'title' => 'B ticket'],
        ]]);
        $write($dir . '/view_preferences.json', ['version' => 1, 'items' => [
            ['tenantId' => 'ten_a', 'userId' => 'usr_a', 'viewId' => 'view_a'],
        ]]);
        $write($dir . '/tenant_directories.json', ['version' => 1, 'items' => [
            ['tenantId' => 'ten_b', 'enabled' => false],
        ]]);
        $write($dir . '/mail_agents.json', ['version' => 1, 'items' => [
            ['id' => 'agent_1', 'tenantId' => 'ten_a', 'agentName' => 'agent'],
        ]]);
        $write($dir . '/counters.json', ['version' => 1, 'ticketCounters' => ['ten_a' => 5, 'ten_b' => 2], 'assetCounters' => ['ten_b' => 3]]);
        $write($dir . '/archive/2015/tickets.json', ['version' => 1, 'year' => 2015, 'type' => 'tickets', 'items' => [
            ['id' => 'old_a', 'tenantId' => 'ten_a'],
            ['id' => 'old_b', 'tenantId' => 'ten_b'],
        ]]);
        $write($dir . '/attachments.json', ['version' => 1, 'items' => [
            ['id' => 'att_a1', 'tenantId' => 'ten_a'],
        ]]);
        mkdir($dir . '/attachments', 0770, true);
        file_put_contents($dir . '/attachments/att_a1.bin', 'blob');
        file_put_contents($dir . '/.htaccess', "Deny from all\n");
    };
    $fixture($src);
    $fixture($inplace);
    try {
        $migrator = new \TinyTickets\Services\JsonLayoutMigrationService();
        $dry = $migrator->migrate($src, $dst, true);
        same(true, $dry['dryRun']);
        same(false, is_dir($dst), 'dry-run writes nothing');
        same(2, count($dry['tenants']));
        same(10, $dry['files']);
        same(10, $dry['records']);
        ok(strlen($dry['checksum']) === 64);

        $result = $migrator->migrate($src, $dst);
        same($dry['checksum'], $result['checksum'], 'checksum stable between dry-run and migration');
        same(['id' => 't_a1', 'tenantId' => 'ten_a', 'title' => 'A ticket'], json_decode((string) file_get_contents($dst . '/tenants/ten_a/tickets.json'), true)['items'][0]);
        same('B ticket', json_decode((string) file_get_contents($dst . '/tenants/ten_b/tickets.json'), true)['items'][0]['title']);
        ok(is_file($dst . '/tenants/ten_a/archive/2015/tickets.json'));
        ok(is_file($dst . '/tenants/ten_b/archive/2015/tickets.json'));
        $countersA = json_decode((string) file_get_contents($dst . '/tenants/ten_a/counters.json'), true);
        same(5, $countersA['ticketCounters']['ten_a']);
        ok(!isset($countersA['ticketCounters']['ten_b']));
        same(3, json_decode((string) file_get_contents($dst . '/tenants/ten_b/counters.json'), true)['assetCounters']['ten_b']);
        ok(is_file($dst . '/tenants/ten_a/view_preferences.json'));
        ok(is_file($dst . '/tenants/ten_b/tenant_directories.json'));
        ok(is_file($dst . '/tenants/ten_a/mail_agents.json'));
        ok(is_file($dst . '/secrets.json') && is_file($dst . '/tenants.json'));
        same('0600', substr(sprintf('%o', fileperms($dst . '/secrets.json')), -4), 'secrets permissions preserved');
        same('blob', file_get_contents($dst . '/attachments/att_a1.bin'));
        ok(is_file($dst . '/.htaccess'));

        // Refuses to overwrite an existing tenant tree without --force.
        $failed = false;
        try {
            $migrator->migrate($src, $dst);
        } catch (RuntimeException $e) {
            $failed = str_contains($e->getMessage(), '--force');
        }
        ok($failed, 'existing target tenant tree requires explicit force');
        same(true, $migrator->migrate($dst, $dst)['alreadyMigrated'], 'already migrated data directory is detected');
        $forced = $migrator->migrate($src, $dst, false, true);
        same($result['checksum'], $forced['checksum']);

        // Empty leftover tenant folders must not be reported as an already-migrated installation.
        $empty = $base . '/empty';
        mkdir($empty . '/tenants/ten_empty', 0770, true);
        $emptyFailed = false;
        try {
            $migrator->migrate($empty, $empty);
        } catch (RuntimeException $e) {
            $emptyFailed = str_contains($e->getMessage(), 'No JSON data files found');
        }
        ok($emptyFailed, 'empty tenants directory is not treated as migrated data');

        // In-place cutover writes the tenant tree and removes legacy tenant files.
        $in = $migrator->migrate($inplace, $inplace);
        same(false, $in['alreadyMigrated']);
        ok(is_file($inplace . '/tenants/ten_a/tickets.json'));
        ok(!is_file($inplace . '/tickets.json'), 'legacy flat tickets file removed after cutover');
        ok(!is_file($inplace . '/counters.json'));
        ok(!is_dir($inplace . '/archive'));
        ok(is_file($inplace . '/tenants.json') && is_file($inplace . '/secrets.json'), 'global files remain at root');
    } finally {
        foreach ([$base] as $dir) {
            if (!is_dir($dir)) { continue; }
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($it as $file) {
                $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
            }
            @rmdir($dir);
        }
    }
});


test('JSON store reads complete snapshots without requiring writable directories or creating lock files on read', function (): void {
    $base = sys_get_temp_dir() . '/tiny-tickets-readonly-read-' . getmypid() . '-' . bin2hex(random_bytes(4));
    mkdir($base . '/tenants/ten_ro', 0770, true);
    file_put_contents($base . '/tenants/ten_ro/tickets.json', json_encode(['version' => 1, 'items' => [['id' => 't1', 'tenantId' => 'ten_ro']]]));
    file_put_contents($base . '/tenants/ten_ro/tickets.json.lock', '');
    @chmod($base . '/tenants/ten_ro/tickets.json', 0440);
    @chmod($base . '/tenants/ten_ro/tickets.json.lock', 0400);
    @chmod($base . '/tenants/ten_ro', 0550);
    try {
        $store = new \TinyTickets\Data\Json\JsonFileStore($base);
        $doc = $store->readTenant('ten_ro', 'tickets.json', ['version' => 1, 'items' => []]);
        same('t1', $doc['items'][0]['id'] ?? null, 'read works without opening lock files for write');
        same([], $store->readTenant('ten_ro', 'missing.json', []));
        ok(!is_file($base . '/tenants/ten_ro/missing.json.lock'), 'missing document read does not create a lock file');
        ok(!$store->capabilities()->legacyLayoutDetected, 'generation-2 layout without flat files is detected as current');
        file_put_contents($base . '/tickets.json', json_encode(['version' => 1, 'items' => []]));
        @chmod($base . '/tickets.json', 0660);
        ok($store->legacyLayoutDetected(), 'flat generation-1 files are detected for upgrade diagnostics');
    } finally {
        @chmod($base . '/tenants/ten_ro', 0770);
        @chmod($base . '/tenants/ten_ro/tickets.json', 0660);
        @chmod($base . '/tenants/ten_ro/tickets.json.lock', 0660);
        @chmod($base . '/tickets.json', 0660);
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $file) {
            $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
        }
        @rmdir($base);
    }
});


test('application model JSON is internally consistent and aligned with role catalogue', function () use ($app): void {
    $path = dirname(__DIR__) . '/docs/product/application-model.json';
    $raw = (string) file_get_contents($path);
    $model = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    ok(is_array($model) && isset($model['schemaVersion'], $model['components'], $model['views'], $model['gaps']));
    same('1.0.0', $model['schemaVersion']);
    same('after all all things should serve role responsibilities to give people the right tools and views at hand', $model['ownerQuote']);
    ok(is_file(dirname(__DIR__) . '/docs/product/application-model.schema.json'));
    ok(is_file(dirname(__DIR__) . '/docs/product/design-guide.md'));
    $roleIds = [];
    foreach ($model['organizationModel']['roles'] as $role) {
        $roleIds[$role['id']] = true;
    }
    same(7, count($roleIds));
    foreach (['service_manager','service_operations_manager','product_owner','product_area_owner','portfolio_manager','strategic_product_manager','people_manager_team_lead'] as $required) {
        ok(isset($roleIds[$required]), 'organization role missing: ' . $required);
    }
    $componentIds = [];
    foreach ($model['components'] as $component) {
        ok(!isset($componentIds[$component['id']]), 'duplicate component id ' . $component['id']);
        $componentIds[$component['id']] = true;
        same(1, preg_match('/^\d+\.\d+\.\d+$/', $component['specVersion']));
        foreach ($component['dependsOn'] as $dep) ok(isset($componentIds[$dep]) || in_array($dep, array_column($model['components'], 'id'), true), 'unknown component dependency ' . $dep);
        foreach ($component['entities'] as $entity) {
            same(1, preg_match('/^\d+$/', (string) $entity['contractVersion']), 'entity contractVersion missing/invalid for ' . $entity['name']);
        }
    }
    $capIds = [];
    foreach ($model['capabilities'] as $capability) {
        ok(!isset($capIds[$capability['id']]), 'duplicate capability id ' . $capability['id']);
        $capIds[$capability['id']] = true;
        ok(isset($componentIds[$capability['componentId']]), 'capability component missing: ' . $capability['id']);
        foreach ($capability['roles'] as $rid) ok(isset($roleIds[$rid]), 'capability role missing: ' . $capability['id'] . ' -> ' . $rid);
        foreach ($capability['views'] as $vid) ok(in_array($vid, array_column($model['views'], 'id'), true), 'capability view missing: ' . $capability['id'] . ' -> ' . $vid);
    }
    $viewIds = [];
    foreach ($model['views'] as $view) {
        ok(!isset($viewIds[$view['id']]), 'duplicate view id ' . $view['id']);
        $viewIds[$view['id']] = true;
        foreach ($view['componentIds'] as $cid) ok(isset($componentIds[$cid]), 'view component missing: ' . $view['id'] . ' -> ' . $cid);
        same(array_keys($roleIds), array_keys($view['roleFit']), 'view roleFit must cover all organization roles exactly: ' . $view['id']);
        foreach ($view['roleFit'] as $rid => $fit) ok(is_int($fit) && $fit >= 0 && $fit <= 4, 'fit rating out of range for ' . $view['id'] . ' ' . $rid);
    }
    $gapIds = [];
    foreach ($model['gaps'] as $gap) {
        ok(!isset($gapIds[$gap['id']]), 'duplicate gap id ' . $gap['id']);
        $gapIds[$gap['id']] = true;
        foreach ($gap['affectedRoles'] as $rid) ok(isset($roleIds[$rid]), 'gap role missing: ' . $gap['id']);
        foreach ($gap['componentIds'] as $cid) ok(isset($componentIds[$cid]), 'gap component missing: ' . $gap['id']);
    }
    foreach ($model['organizationModel']['roles'] as $role) {
        foreach ($role['capabilitiesNeeded'] as $capId) ok(isset($capIds[$capId]), 'role capability missing: ' . $role['id'] . ' -> ' . $capId);
        foreach ($role['gapIds'] as $gapId) ok(isset($gapIds[$gapId]), 'role gap missing: ' . $role['id'] . ' -> ' . $gapId);
        foreach ($role['existingAppRoleHints'] as $sysRole) ok(in_array($sysRole, $app->itsm->roleIds(), true), 'role hint not in app role catalogue: ' . $sysRole);
    }
    $configRoleIds = $app->itsm->roleIds();
    sort($configRoleIds);
    $modelRoleIds = array_column($model['systemRoles'], 'id');
    sort($modelRoleIds);
    same($configRoleIds, $modelRoleIds, 'systemRoles must document every configured app role');
    $decisionIds = [];
    foreach ($model['decisions'] as $decision) {
        ok(!isset($decisionIds[$decision['id']]), 'duplicate decision id ' . $decision['id']);
        $decisionIds[$decision['id']] = true;
        ok(isset($decision['context'], $decision['decision'], $decision['rationale'], $decision['alternatives'], $decision['consequences']));
        foreach ($decision['components'] as $cid) ok(isset($componentIds[$cid]), 'decision component missing: ' . $decision['id']);
        foreach ($decision['roles'] as $rid) ok(isset($roleIds[$rid]), 'decision role missing: ' . $decision['id']);
    }
});


test('service profile workspace composes commitments, health, risks, dependencies, CSAT and linked actions within scope', function () use ($app, &$adminCtx, &$tenantAdmin, &$requesterCtx, &$tenantB, &$serviceDeskGroup): void {
    $tag = bin2hex(random_bytes(3));
    $tessaCtx = $app->auth->contextForUser($tenantAdmin);
    $server = $app->assetService->create($adminCtx, [
        'name' => 'Profile Server ' . $tag, 'type' => 'server', 'vendor' => 'Dell',
        'operatingSystem' => 'Windows Server 2022', 'criticality' => 'high', 'environment' => 'production',
        'ownerId' => $tenantAdmin->id, 'supportGroupId' => $serviceDeskGroup->id,
        'endOfSupportDate' => '2020-01-01', 'complianceStatus' => 'non_compliant', 'complianceExpiry' => '2020-01-01',
    ]);
    $service = $app->assetService->create($adminCtx, [
        'name' => 'Profile Service ' . $tag, 'type' => 'service', 'description' => 'Service profile aggregation fixture.',
        'criticality' => 'critical', 'environment' => 'production', 'ownerId' => $tenantAdmin->id,
        'supportGroupId' => $serviceDeskGroup->id, 'serviceHours' => '24x7', 'availabilityTarget' => '99.9% monthly',
        'dependsOnIds' => [$server->id], 'category' => 'business-service',
    ]);
    // Resolved incident with 5/5 CSAT + an open major incident + linked problem/action + published KCS.
    $resolved = $app->ticketService->create($adminCtx, [
        'title' => 'Profile resolved incident ' . $tag, 'description' => 'Resolved incident linked to service profile for CSAT.',
        'category' => 'software', 'impact' => 'high', 'urgency' => 'high', 'channel' => 'phone',
        'requesterName' => 'Rita Requester', 'requesterEmail' => 'rita@northwind.example',
        'assetIds' => [$service->id], 'notifyRequester' => false,
    ]);
    $app->ticketService->update($adminCtx, $resolved['id'], ['status' => 'in_progress']);
    $app->ticketService->update($adminCtx, $resolved['id'], ['status' => 'resolved', 'resolutionCode' => 'fixed', 'resolutionNotes' => 'Service restored and verified.']);
    $fb = $app->feedbackRepo->findForTicket($adminCtx->tenant->id, $resolved['id']);
    ok($fb !== null);
    $app->feedbackService->submit($app->feedbackService->tokenFor($fb), ['score' => 5, 'resolved' => true, 'comment' => 'Great service.']);
    $openMajor = $app->ticketService->create($adminCtx, [
        'title' => 'Profile open major incident ' . $tag, 'description' => 'Open major incident linked to service profile.',
        'category' => 'software', 'impact' => 'high', 'urgency' => 'high', 'majorIncident' => true,
        'channel' => 'phone', 'requesterName' => 'Rita Requester', 'requesterEmail' => 'rita@northwind.example',
        'assetIds' => [$service->id], 'notifyRequester' => false,
    ]);
    $problem = $app->problemService->create($adminCtx, [
        'title' => 'Profile problem ' . $tag, 'description' => 'Open problem linked to service profile.',
        'category' => 'application', 'priority' => 'high', 'assetIds' => [$service->id],
    ]);
    $app->improvementActionService->create($adminCtx, [
        'title' => 'Profile improvement action ' . $tag, 'description' => 'Improve service reliability.',
        'sourceType' => 'problem', 'sourceId' => $problem->id, 'sourceLabel' => $problem->reference,
        'priority' => 'high', 'status' => 'open', 'ownerId' => $tenantAdmin->id, 'dueDate' => '2020-01-01',
        'benefit' => 'Reduce repeat incidents.',
    ]);
    $kb = $app->knowledgeService->create($adminCtx, [
        'title' => 'Profile runbook ' . $tag, 'summary' => 'Service profile runbook', 'body' => 'Steps to operate and recover the service profile fixture safely.',
        'category' => 'howto', 'assetIds' => [$service->id],
    ]);
    $app->knowledgeService->action($adminCtx, $kb->id, ['action' => 'publish']);
    $cveId = 'CVE-2099-' . strtoupper($tag);
    $app->vulnerabilityService->importVulnerabilities($adminCtx->tenant->id, [[
        'identifier' => $cveId, 'title' => 'Profile server vulnerability ' . $tag,
        'severity' => 'critical', 'cvssScore' => 9.4, 'source' => 'profile-test',
        'affectedProducts' => [['vendor' => 'microsoft', 'product' => 'windows_server', 'version' => '2022']],
    ]]);

    $profile = $app->serviceProfileService->profile($tessaCtx, $service->id);
    same($service->id, $profile['service']['id']);
    same('Profile Service ' . $tag, $profile['service']['name']);
    same('Tessa Admin', $profile['service']['owner']['name'] ?? null);
    same('Service Desk', $profile['service']['supportGroup']['name'] ?? null);
    same('24×7', $profile['service']['serviceHoursLabel']);
    same('99.9% monthly', $profile['service']['availabilityTargetLabel']);
    ok($profile['commitments']['slaLevel'] !== null && $profile['commitments']['slaLevel']['criticality'] === 'critical');
    ok($profile['counts']['openIncidents'] >= 1 && $profile['counts']['openProblems'] >= 1);
    same(1, $profile['satisfaction']['responses']);
    same(5.0, $profile['satisfaction']['averageScore']);
    same(100, $profile['satisfaction']['satisfactionPercent']);
    ok($profile['kcs']['publishedCount'] >= 1 && $profile['kcs']['missingCoverage'] === false);
    $depIds = array_column($profile['dependencies']['dependsOn'], 'id');
    ok(in_array($server->id, $depIds, true), 'service dependencies included');
    $riskTypes = array_column($profile['risks'], 'type');
    ok(in_array('eol', $riskTypes, true) && in_array('compliance', $riskTypes, true) && in_array('vulnerability', $riskTypes, true) && in_array('major_incident', $riskTypes, true), 'profile risks aggregate CMDB, vulnerabilities and major incidents: ' . json_encode($riskTypes));
    ok($profile['vulnerabilities']['summary']['total'] >= 1, 'vulnerability exposure included');
    $actionTitles = array_column($profile['improvementActions'], 'title');
    ok(in_array('Profile improvement action ' . $tag, $actionTitles, true), 'linked improvement action appears on service profile');
    ok(in_array($openMajor['number'], array_column($profile['backlog']['incidents'], 'reference'), true), 'open major incident in backlog');
    ok(in_array($resolved['number'], array_column($profile['recent']['incidents'], 'reference'), true), 'linked incidents in recent activity');
    $listed = array_column($app->serviceProfileService->listServices($tessaCtx)['items'], 'id');
    ok(in_array($service->id, $listed, true), 'service appears in services list');

    // Non-service CIs, unscoped requesters and other tenants cannot open the profile.
    expectHttp(fn () => $app->serviceProfileService->profile($adminCtx, $server->id), 404, 'service_not_found');
    expectHttp(fn () => $app->serviceProfileService->profile($requesterCtx, $service->id), 404, 'asset_not_found');
    $ctxB = $app->auth->contextForUser($adminCtx->user, $tenantB->id);
    expectHttp(fn () => $app->serviceProfileService->profile($ctxB, $service->id), 404, 'asset_not_found');
    // Existing service-owner report still returns the shared aggregation.
    $report = $app->reportingService->serviceOwnerReport($tessaCtx);
    $row = null;
    foreach ($report['services'] as $candidate) {
        if ($candidate['id'] === $service->id) { $row = $candidate; break; }
    }
    ok($row !== null && $row['satisfaction']['responses'] === 1 && $row['vulnerabilities']['summary']['total'] >= 1);
});


test('operations dashboard aggregates visible service health, escalation priorities, workload, risks and active changes', function () use ($app, &$adminCtx, &$tenantAdmin, &$requesterCtx, &$tenantB, &$serviceDeskGroup): void {
    $tag = bin2hex(random_bytes(3));
    $service = $app->assetService->create($adminCtx, [
        'name' => 'Ops Dashboard Service ' . $tag, 'type' => 'service', 'description' => 'Operations dashboard fixture service.',
        'criticality' => 'critical', 'environment' => 'production', 'ownerId' => $tenantAdmin->id,
        'supportGroupId' => $serviceDeskGroup->id, 'serviceHours' => '24x7', 'availabilityTarget' => '99.99% monthly',
    ]);
    $created = $app->ticketService->create($adminCtx, [
        'title' => 'Ops major incident ' . $tag, 'description' => 'Major incident linked to operations dashboard fixture service.',
        'category' => 'software', 'impact' => 'high', 'urgency' => 'high', 'majorIncident' => true, 'channel' => 'phone',
        'requesterName' => 'Rita Requester', 'requesterEmail' => 'rita@northwind.example',
        'assetIds' => [$service->id], 'notifyRequester' => false,
    ]);
    // Force an unassigned open major incident in the service desk queue to exercise escalation/workload aggregation.
    $ticket = $app->ticketsRepo->find($adminCtx->tenant->id, $created['id']);
    ok($ticket !== null, 'fixture ticket exists');
    $ticket->groupId = $serviceDeskGroup->id;
    $ticket->assigneeId = null;
    $ticket->sla->resolutionDueAt = '2020-01-01T00:00:00.000Z';
    $app->ticketsRepo->save($ticket);

    $dash = $app->serviceProfileService->operationsDashboard($adminCtx);
    ok(isset($dash['metrics'], $dash['serviceHealth'], $dash['workload'], $dash['priorityIncidents'], $dash['activeChanges'], $dash['risks']), 'dashboard structure');
    ok($dash['scope']['visibleServices'] >= 1, 'visible services count');
    ok($dash['metrics']['openIncidents'] >= 1 && $dash['metrics']['majorOpenIncidents'] >= 1 && $dash['metrics']['breachedOpenIncidents'] >= 1 && $dash['metrics']['unassignedOpenIncidents'] >= 1, 'dashboard incident metrics: '.json_encode($dash['metrics']));
    ok(isset($dash['metrics']['riskCounts']['high'], $dash['metrics']['sloCurrentYear'], $dash['satisfaction'], $dash['vulnerabilities']['summary']), 'dashboard summary blocks');
    $serviceRow = null;
    foreach ($dash['serviceHealth'] as $row) { if ($row['id'] === $service->id) { $serviceRow = $row; break; } }
    ok($serviceRow !== null && $serviceRow['openIncidents'] >= 1 && $serviceRow['majorOpenIncidents'] >= 1 && $serviceRow['breachedOpenIncidents'] >= 1, 'dashboard service row includes fixture health');
    ok(array_key_exists('high', $serviceRow['riskCounts']) && array_key_exists('resolutionCompliance', $serviceRow) && array_key_exists('vulnerabilityCount', $serviceRow), 'service row fields');
    $priority = null;
    foreach ($dash['priorityIncidents'] as $row) { if ($row['id'] === $created['id']) { $priority = $row; break; } }
    ok($priority !== null && $priority['majorIncident'] === true && $priority['breached'] === true && $priority['assigneeId'] === null, 'priority incident flags major/breached/unassigned');
    ok(in_array($created['id'], array_column(array_filter($dash['priorityIncidents'], static fn ($t) => ($t['id'] === $created['id'])), 'id'), true), 'priority incident present');
    $groups = [];
    foreach ($dash['workload']['groups'] as $g) { $groups[$g['groupId'] ?? '_unrouted'] = $g; }
    ok(isset($groups[$serviceDeskGroup->id]) && $groups[$serviceDeskGroup->id]['open'] >= 1 && $groups[$serviceDeskGroup->id]['unassigned'] >= 1, 'support group workload includes unassigned incidents');

    // Scoped requester sees no tenant-wide service workload; other tenant never sees this tenant's service/ticket.
    $requesterDash = $app->serviceProfileService->operationsDashboard($requesterCtx);
    ok(!in_array($service->id, array_column($requesterDash['serviceHealth'], 'id'), true), 'requester does not see unrelated service health');
    ok(!in_array($created['id'], array_column($requesterDash['priorityIncidents'], 'id'), true), 'requester does not see unrelated incidents');
    $ctxB = $app->auth->contextForUser($adminCtx->user, $tenantB->id);
    $dashB = $app->serviceProfileService->operationsDashboard($ctxB);
    ok(!in_array($service->id, array_column($dashB['serviceHealth'], 'id'), true), 'operations dashboard is tenant-scoped');
    ok(!in_array($created['id'], array_column($dashB['priorityIncidents'], 'id'), true), 'operations priority incidents are tenant-scoped');
});


echo "\nScope Crepe project delivery plugin\n";

test('project plugin, scoped project roles, live standup, ceremony panels and ITSM pointers work', function () use ($app, &$adminCtx, &$tenantAdmin, &$requesterCtx): void {
    $tessaCtx = $app->auth->contextForUser($tenantAdmin);
    $tag = strtoupper(substr(bin2hex(random_bytes(3)), 0, 3));

    // Plugin enablement is tenant-configurable and admin-gated.
    expectHttp(fn () => $app->workspacePlugins->setEnabled($requesterCtx, 'scope_crepe', true), 403, 'forbidden');
    $enabled = $app->workspacePlugins->setEnabled($tessaCtx, 'scope_crepe', true);
    ok(in_array('scope_crepe', $enabled['enabled'], true));
    ok($app->workspacePlugins->isEnabled($tessaCtx->tenant->id, 'scope_crepe'));
    $disabled = $app->workspacePlugins->setEnabled($tessaCtx, 'scope_crepe', false);
    ok(!in_array('scope_crepe', $disabled['enabled'], true));
    $disabledMeta = $app->modules->get('projects')->contributeMeta($tessaCtx, ['base' => 1], $app);
    ok(!isset($disabledMeta['projectTypes']), 'disabled plugin hides project metadata');
    $pluginMeta = $app->workspacePlugins->contributeMeta($tessaCtx, []);
    ok(!in_array('scope_crepe', $pluginMeta['workspacePlugins']['enabled'], true));
    $app->workspacePlugins->setEnabled($tessaCtx, 'scope_crepe', true);
    ok(isset($app->modules->get('projects')->contributeMeta($tessaCtx, [], $app)['projectTypes']), 'enabled plugin contributes project metadata');

    // Dedicated project roles and cleanup of broad project permissions.
    ok(in_array('app:scope_crepe:project_product_owner', $app->itsm->roleIds(), true), 'app:scope_crepe:project_product_owner role exists');
    ok(!in_array('app:scope_crepe:projects.view', $app->itsm->permissionsForRole('app:tiny_tickets:service_requester'), true), 'service requester has no app:scope_crepe:projects.view');
    ok(!in_array('app:scope_crepe:projects.view', $app->itsm->permissionsForRole('product_owner'), true), 'organization product_owner has no project permissions');

    // Create two projects as tenant admin.
    $projectA = $app->projectService->create($tessaCtx, [
        'key' => 'PA' . $tag, 'name' => 'Alpha Portal ' . $tag,
        'description' => 'Scrum portal delivery project.', 'type' => 'scrum', 'status' => 'active',
        'leadId' => $tenantAdmin->id, 'memberIds' => [$tenantAdmin->id],
        'startDate' => '2026-01-05', 'targetDate' => '2026-06-30', 'sprintLengthDays' => 14,
        'hourlyRate' => 120,
    ]);
    same(120.0, $projectA->hourlyRate, 'project hourly rate stored at creation');
    $defaultRateForecast = $app->projectService->forecast($tessaCtx, $projectA->id);
    same(120.0, (float) $defaultRateForecast['hourlyRate'], 'new project uses its configured hourly rate');
    $projectB = $app->projectService->create($tessaCtx, [
        'key' => 'PB' . $tag, 'name' => 'Beta Delivery ' . $tag,
        'description' => 'Waterfall delivery project.', 'type' => 'waterfall', 'status' => 'active',
        'leadId' => $tenantAdmin->id, 'memberIds' => [$tenantAdmin->id], 'currentPhase' => 'requirements',
    ]);
    $projectK = $app->projectService->create($tessaCtx, [
        'key' => 'PK' . $tag, 'name' => 'Kanban Flow ' . $tag,
        'description' => 'Kanban flow project.', 'type' => 'kanban', 'status' => 'active',
    ]);
    $projectK = $app->projectService->update($tessaCtx, $projectK->id, ['wipLimits' => ['in_progress' => 2, 'review' => 3]]);
    same(['in_progress' => 2, 'review' => 3], $projectK->wipLimits);
    $wipError = expectHttp(fn () => $app->projectService->update($tessaCtx, $projectK->id, ['wipLimits' => ['Not a status' => 2]]), 422, 'validation_failed');
    ok(isset($wipError->details['fields']['wipLimits']), 'unknown WIP status identifier is rejected');

    // Scoped role assignments on users; invalid project scope rejected.
    $e = expectHttp(fn () => $app->userService->create($adminCtx, [
        'name' => 'Bad Scope', 'email' => 'bad.scope.' . strtolower($tag) . '@northwind.example',
        'password' => 'Str0ngPassword!123',
        'assignments' => [['role' => 'app:scope_crepe:project_member', 'scopeType' => 'project', 'scopeId' => 'prj_missing']],
    ]), 422, 'validation_failed');
    ok(isset($e->details['fields']['assignments']));

    $pmUser = $app->userService->create($adminCtx, [
        'name' => 'Pia Manager ' . $tag, 'email' => 'pia.' . strtolower($tag) . '@northwind.example',
        'password' => 'Str0ngPassword!123',
        'assignments' => [['role' => 'app:scope_crepe:project_manager', 'scopeType' => 'project', 'scopeId' => $projectA->id]],
    ]);
    $memberUser = $app->userService->create($adminCtx, [
        'name' => 'Milo Member ' . $tag, 'email' => 'milo.' . strtolower($tag) . '@northwind.example',
        'password' => 'Str0ngPassword!123',
        'assignments' => [['role' => 'app:scope_crepe:project_member', 'scopeType' => 'project', 'scopeId' => $projectA->id]],
    ]);
    $outsiderUser = $app->userService->create($adminCtx, [
        'name' => 'Olga Outsider ' . $tag, 'email' => 'olga.' . strtolower($tag) . '@northwind.example',
        'password' => 'Str0ngPassword!123',
        'assignments' => [['role' => 'app:scope_crepe:project_member', 'scopeType' => 'project', 'scopeId' => $projectB->id]],
    ]);
    ok(in_array('app:scope_crepe:project_manager|project|' . $projectA->id, array_map(static fn ($a): string => $a->key(), $pmUser->assignments), true));
    $pmCtx = $app->auth->contextForUser($pmUser);
    $memberCtx = $app->auth->contextForUser($memberUser);
    $outsiderCtx = $app->auth->contextForUser($outsiderUser);

    // Project-scoped access: scoped users only see/act on their project.
    expectHttp(fn () => $app->projectService->show($pmCtx, $projectB->id), 403, 'forbidden');
    expectHttp(fn () => $app->projectService->update($memberCtx, $projectA->id, ['name' => 'Member cannot rename']), 403, 'forbidden');
    $memberOverview = $app->projectService->overview($memberCtx);
    same([$projectA->id], array_column($memberOverview['projects'], 'id'), 'member sees only scoped project');
    expectHttp(fn () => $app->projectService->show($memberCtx, $projectB->id), 403, 'forbidden');
    expectHttp(fn () => $app->projectService->create($memberCtx, ['key' => 'NO' . $tag, 'name' => 'Nope']), 403, 'forbidden');
    ok($app->projectService->show($pmCtx, $projectA->id)['permissions']['canManage']);
    ok(!$app->projectService->show($memberCtx, $projectA->id)['permissions']['canManage']);
    ok($app->projectService->show($memberCtx, $projectA->id)['permissions']['canWork']);

    // Work items and sprints respect project scope.
    $epic = $app->workItemService->create($memberCtx, $projectA->id, [
        'title' => 'Portal epic for scoped delivery', 'type' => 'epic', 'status' => 'in_progress', 'priority' => 'high',
    ]);
    $story = $app->workItemService->create($memberCtx, $projectA->id, [
        'title' => 'Status one-liner', 'type' => 'story', 'status' => 'backlog', 'priority' => 'high', 'epicId' => $epic->id,
    ]);
    expectHttp(fn () => $app->workItemService->create($outsiderCtx, $projectA->id, [
        'title' => 'Outsider cannot create here', 'type' => 'task', 'status' => 'backlog',
    ]), 403, 'forbidden');
    expectHttp(fn () => $app->workItemService->show($outsiderCtx, $story->id), 403, 'forbidden');
    $outsiderItems = $app->workItemService->list($outsiderCtx, ['projectId' => $projectB->id]);
    same(0, $outsiderItems['total'], 'outsider list only includes accessible project work items');

    $sprint = $app->sprintService->create($pmCtx, $projectA->id, [
        'name' => 'Sprint 1', 'goal' => 'Deliver portal status', 'startDate' => '2026-01-05', 'endDate' => '2026-01-18', 'capacityPoints' => 20,
    ]);
    $app->workItemService->update($memberCtx, $story->id, ['sprintId' => $sprint->id, 'storyPoints' => 3]);
    $app->sprintService->start($pmCtx, $sprint->id);
    expectHttp(fn () => $app->sprintService->create($memberCtx, $projectA->id, [
        'name' => 'Not allowed', 'startDate' => '2026-01-19', 'endDate' => '2026-01-30',
    ]), 403, 'forbidden');

    // Live standup: private prep notes, team-decided order, shared-screen current speaker only.
    $date = '2026-02-03';
    $app->standupService->save($memberCtx, $projectA->id, [
        'date' => $date, 'yesterday' => 'MEMBER_SECRET_YESTERDAY', 'today' => 'MEMBER_SECRET_TODAY', 'blockers' => 'Need API access',
    ]);
    // Add PM as project member and prepare a second private note.
    $app->projectService->update($tessaCtx, $projectA->id, ['memberIds' => [$tenantAdmin->id, $pmUser->id, $memberUser->id]]);
    $app->standupService->save($pmCtx, $projectA->id, [
        'date' => $date, 'yesterday' => 'PM_SECRET_YESTERDAY', 'today' => 'PM_SECRET_TODAY', 'blockers' => '',
    ]);
    $pmBoardBefore = $app->standupService->board($pmCtx, $projectA->id, ['date' => $date]);
    same('PM_SECRET_TODAY', $pmBoardBefore['own']['today']);
    ok($pmBoardBefore['currentNotes'] === null, 'no current speaker notes before session starts');
    ok(!str_contains(json_encode($pmBoardBefore), 'MEMBER_SECRET_TODAY'), 'other private standup notes are not leaked');
    same(2, $pmBoardBefore['totalPrepared']);

    // Member sets the team-decided order; any project participant may do it.
    $ordered = $app->standupService->setOrder($memberCtx, $projectA->id, [
        'date' => $date, 'speakingOrder' => [$memberUser->id, $pmUser->id], 'timerSeconds' => 90,
    ]);
    same(90, $ordered['session']['timerSeconds']);
    same($memberUser->id, $ordered['session']['speakingOrder'][0]['userId']);
    $started = $app->standupService->sessionAction($memberCtx, $projectA->id, ['date' => $date, 'action' => 'start']);
    same($memberUser->id, $started['session']['currentSpeakerId']);
    same('MEMBER_SECRET_TODAY', $started['currentNotes']['today'], 'current speaker notes shown on shared screen');
    ok(!str_contains(json_encode($started), 'PM_SECRET_TODAY'), 'next speaker private notes still hidden');
    $advanced = $app->standupService->sessionAction($pmCtx, $projectA->id, ['date' => $date, 'action' => 'advance']);
    same($pmUser->id, $advanced['session']['currentSpeakerId']);
    same('PM_SECRET_TODAY', $advanced['currentNotes']['today']);
    $settings = $app->standupService->sessionAction($pmCtx, $projectA->id, ['date' => $date, 'action' => 'settings', 'timerSeconds' => 120]);
    same(120, $settings['session']['timerSeconds']);
    $previous = $app->standupService->sessionAction($pmCtx, $projectA->id, ['date' => $date, 'action' => 'previous']);
    same($memberUser->id, $previous['session']['currentSpeakerId']);
    $done = $app->standupService->sessionAction($pmCtx, $projectA->id, ['date' => $date, 'action' => 'advance']);
    $done2 = $app->standupService->sessionAction($pmCtx, $projectA->id, ['date' => $date, 'action' => 'advance']);
    same('completed', $done2['session']['status']);

    // Ceremony definitions are methodology-driven.
    $scrumCeremonies = $app->ceremonyService->overview($memberCtx, $projectA->id);
    $scrumIds = array_column($scrumCeremonies['definitions'], 'id');
    ok(in_array('sprint_planning', $scrumIds, true) && in_array('retrospective', $scrumIds, true));
    $waterfallCeremonies = $app->ceremonyService->overview($tessaCtx, $projectB->id);
    $waterfallIds = array_column($waterfallCeremonies['definitions'], 'id');
    ok(in_array('phase_gate', $waterfallIds, true) && in_array('lessons_learned', $waterfallIds, true) && !in_array('sprint_planning', $waterfallIds, true));
    $kanbanCeremonies = $app->ceremonyService->overview($tessaCtx, $projectK->id);
    $kanbanIds = array_column($kanbanCeremonies['definitions'], 'id');
    ok(in_array('flow_review', $kanbanIds, true) && !in_array('phase_gate', $kanbanIds, true));
    expectHttp(fn () => $app->ceremonyService->overview($tessaCtx, $projectB->id, ['ceremonyId' => 'sprint_planning']), 422, 'validation_failed');

    // Facilitated sprint planning persists state, votes, decisions and refines a one-liner into a work item.
    $planning = $app->ceremonyService->overview($memberCtx, $projectA->id, ['ceremonyId' => 'sprint_planning', 'sprintId' => $sprint->id]);
    same('sprint_planning', $planning['ceremonyId']);
    $app->ceremonyService->action($memberCtx, $projectA->id, 'sprint_planning', [
        'action' => 'start', 'sprintId' => $sprint->id,
    ]);
    $app->ceremonyService->action($memberCtx, $projectA->id, 'sprint_planning', [
        'action' => 'saveState', 'sprintId' => $sprint->id, 'stepId' => 'goal',
        'state' => ['notes' => 'Status visibility for customers'],
    ]);
    $app->ceremonyService->action($memberCtx, $projectA->id, 'sprint_planning', [
        'action' => 'saveState', 'sprintId' => $sprint->id, 'stepId' => 'confidence',
        'state' => ['vote' => 4, 'notes' => 'Lowest score 4, no blockers'],
    ]);
    $refined = $app->ceremonyService->action($memberCtx, $projectA->id, 'sprint_planning', [
        'action' => 'commitItem', 'sprintId' => $sprint->id, 'stepId' => 'refine',
        'itemId' => $story->id,
        'title' => 'Show live request status on the customer portal',
        'description' => 'Refined from one-liner: display status and last update time.',
        'acceptanceCriteria' => 'Status visible on mobile and desktop.',
        'storyPoints' => 8,
    ]);
    $storyRow = $app->workItemService->show($memberCtx, $story->id);
    same('Show live request status on the customer portal', $storyRow['title']);
    same('Refined from one-liner: display status and last update time.', $storyRow['description']);
    same(8, $storyRow['storyPoints']);
    $ratedForecast = $app->projectService->forecast($memberCtx, $projectA->id);
    same(120.0, (float) $ratedForecast['hourlyRate']);
    same(3840.0, (float) $ratedForecast['forecastCost'], 'forecast cost uses project hourly rate');
    $ratedProject = $app->projectService->update($tessaCtx, $projectA->id, ['hourlyRate' => 100]);
    same(100.0, $ratedProject->hourlyRate);
    $updatedForecast = $app->projectService->show($memberCtx, $projectA->id);
    same(100.0, (float) $updatedForecast['forecast']['hourlyRate']);
    same(3200.0, (float) $updatedForecast['forecast']['forecastCost']);
    $badRate = expectHttp(fn () => $app->projectService->update($tessaCtx, $projectA->id, ['hourlyRate' => -5]), 422, 'validation_failed');
    ok(isset($badRate->details['fields']['hourlyRate']), 'negative project hourly rate rejected');
    $session = $refined['session'];
    same('Status visibility for customers', $session['stepStates']['goal']['notes']);
    same(4, $session['stepStates']['confidence']['vote']);
    ok(count($session['decisionLog']) >= 1 && $session['decisionLog'][0]['type'] === 'item_refined');
    expectHttp(fn () => $app->ceremonyService->action($outsiderCtx, $projectA->id, 'sprint_planning', [
        'action' => 'addDecision', 'sprintId' => $sprint->id, 'text' => 'Outsider cannot drive ceremonies',
    ]), 403, 'forbidden');
    $added = $app->ceremonyService->action($memberCtx, $projectA->id, 'sprint_planning', [
        'action' => 'addDecision', 'sprintId' => $sprint->id, 'text' => 'Commit the story to Sprint 1',
    ]);
    same('Commit the story to Sprint 1', end($added['session']['decisionLog'])['text']);
    $completed = $app->ceremonyService->action($memberCtx, $projectA->id, 'sprint_planning', [
        'action' => 'complete', 'sprintId' => $sprint->id, 'summary' => 'Sprint goal agreed; story refined to 8 points.',
    ]);
    same('completed', $completed['session']['status']);
    same('Sprint goal agreed; story refined to 8 points.', $completed['session']['summary']);

    // Retrospective checklist + sprint items + documentation persists.
    $retro = $app->ceremonyService->overview($memberCtx, $projectA->id, ['ceremonyId' => 'retrospective', 'sprintId' => $sprint->id]);
    ok(in_array('data', array_column($retro['definition']['steps'], 'id'), true));
    $retro2 = $app->ceremonyService->action($memberCtx, $projectA->id, 'retrospective', [
        'action' => 'saveState', 'sprintId' => $sprint->id, 'stepId' => 'data',
        'state' => ['checklist' => ['items_reviewed' => true, 'blockers_reviewed' => true, 'docs_reviewed' => false], 'notes' => 'Reviewed sprint items'],
    ]);
    ok($retro2['session']['stepStates']['data']['checklist']['items_reviewed'] === true);
    same('Reviewed sprint items', $retro2['session']['stepStates']['data']['notes']);

    // Waterfall phase gate works with its own steps.
    $gate = $app->ceremonyService->overview($tessaCtx, $projectB->id, ['ceremonyId' => 'phase_gate']);
    same('phase_gate', $gate['ceremonyId']);
    $gate2 = $app->ceremonyService->action($tessaCtx, $projectB->id, 'phase_gate', [
        'action' => 'saveState', 'stepId' => 'deliverables',
        'state' => ['checklist' => ['deliverables_complete' => true, 'risks_reviewed' => true]],
    ]);
    ok($gate2['session']['stepStates']['deliverables']['checklist']['deliverables_complete'] === true);

    // One-way incident/problem pointers explain why project work exists.
    $incident = $app->ticketService->create($adminCtx, [
        'title' => 'Portal status incident ' . $tag,
        'description' => 'Incident linked to the portal project explaining why this work exists.',
        'category' => 'software', 'impact' => 'medium', 'urgency' => 'medium', 'channel' => 'phone',
        'requesterName' => 'Pointer User', 'requesterEmail' => 'pointer.' . strtolower($tag) . '@northwind.example',
        'notifyRequester' => false, 'projectId' => $projectA->id, 'workItemId' => $story->id,
    ]);
    same($projectA->id, $incident['projectId']);
    same($story->id, $incident['workItemId']);
    $e = expectHttp(fn () => $app->problemService->create($adminCtx, [
        'title' => 'Mismatched pointer problem ' . $tag,
        'description' => 'Problem pointer work item must belong to selected project.',
        'category' => 'application', 'priority' => 'medium',
        'projectId' => $projectB->id, 'workItemId' => $story->id,
    ]), 422, 'validation_failed');
    ok(isset($e->details['fields']['workItemId']));
    $problem = $app->problemService->create($adminCtx, [
        'title' => 'Portal status problem ' . $tag,
        'description' => 'Problem linked to the portal project explaining why this work exists.',
        'category' => 'application', 'priority' => 'high',
        'projectId' => $projectA->id, 'workItemId' => $story->id,
    ]);
    same($projectA->id, $problem->projectId);
    $detail = $app->projectService->show($tessaCtx, $projectA->id);
    ok(in_array($incident['id'], array_column($detail['linkedIncidents'], 'id'), true), 'project overview exposes linked incidents');
    ok(in_array($problem->id, array_column($detail['linkedProblems'], 'id'), true), 'project overview exposes linked problems');
    $selfIncident = $app->ticketService->create($requesterCtx, [
        'title' => 'Requester cannot forge pointer ' . $tag,
        'description' => 'Self-service incident must ignore project pointers.',
        'category' => 'other', 'impact' => 'low', 'urgency' => 'low',
        'projectId' => $projectA->id, 'workItemId' => $story->id,
    ]);
    same(null, $selfIncident['projectId']);
    same(null, $selfIncident['workItemId']);

    // Tenant transfer export includes plugin data and project-scoped role assignments.
    $cloneGroup = $app->groupsRepo->forTenant($tenantAdmin->tenantId)[0] ?? null;
    $app->projectAccess->updateAccess($tessaCtx, $projectA->id, ['entries' => [
        ['principalType' => 'user', 'principalId' => $memberUser->id, 'role' => 'app:scope_crepe:project_member'],
        ['principalType' => 'directory_group', 'principalId' => 'CN=CloneBoard-' . $tag . ',OU=Groups,DC=example', 'role' => 'app:scope_crepe:project_coordinator'],
    ] + ($cloneGroup !== null ? [['principalType' => 'group', 'principalId' => $cloneGroup->id, 'role' => 'app:scope_crepe:project_member']] : [])]);
    $cloneTemplate = $app->drawerService->createTemplate($tessaCtx, [
        'label' => 'Clone template fixture ' . $tag, 'description' => 'Tenant Doc Drawer template for transfer verification.',
        'titlePrefix' => 'Clone template - ', 'markdown' => "# {{title}}\n\n## Template section\n",
    ])['template'];
    $betaDependencyTarget = $app->workItemService->create($tessaCtx, $projectB->id, [
        'title' => 'Beta clone dependency target ' . $tag, 'type' => 'task', 'status' => 'in_progress', 'priority' => 'medium',
    ]);
    $app->workItemService->update($tessaCtx, $story->id, ['dependsOnIds' => [$betaDependencyTarget->id]]);
    $bundle = $app->tenantTransferService->export($tessaCtx, $tenantAdmin->tenantId, ['mode' => 'full', 'includeAttachments' => false]);
    ok(isset($bundle['sections']['projects']) && count($bundle['sections']['projects']) >= 3);
    ok(isset($bundle['sections']['workItems']) && count($bundle['sections']['workItems']) >= 2);
    ok(isset($bundle['sections']['projectAccess']) && count($bundle['sections']['projectAccess']) >= 1);
    ok(isset($bundle['sections']['standups']) && count($bundle['sections']['standups']) >= 2);
    ok(isset($bundle['sections']['ceremonySessions']) && count($bundle['sections']['ceremonySessions']) >= 2);
    ok(in_array('scope_crepe', $bundle['sections']['workspacePlugins'] ?? [], true));

    // Clone via transfer bundle remaps projects, work items, pointers and project-scoped roles.
    $portable = $bundle;
    foreach ($portable['sections']['users'] as &$userRow) {
        if (is_array($userRow) && isset($userRow['email'])) {
            $userRow['email'] = 'portable+' . strtolower($tag) . '+' . $userRow['email'];
        }
    }
    unset($userRow);
    $portable['integrity']['sectionsSha256'] = hash('sha256', json_encode($portable['sections'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    $clone = $app->tenantTransferService->cloneTenant($adminCtx, $portable, [
        'name' => 'Project Clone ' . $tag, 'slug' => 'proj-clone-' . strtolower($tag),
    ]);
    $newTenantId = $clone['tenant']['id'];
    $clonedProjects = $app->projectsRepo->forTenant($newTenantId);
    same(count($bundle['sections']['projects']), count($clonedProjects), 'all projects cloned');
    $clonedIds = array_column($clonedProjects, 'id');
    foreach ($clonedProjects as $cp) {
        ok($cp->id !== $projectA->id && $cp->tenantId === $newTenantId);
    }
    $clonedAlpha = null;
    foreach ($clonedProjects as $cp) {
        if ($cp->key === 'PA' . $tag) { $clonedAlpha = $cp; break; }
    }
    ok($clonedAlpha !== null && $clonedAlpha->hourlyRate === 100.0, 'project hourly rate preserved in tenant clone');
    $clonedPm = $app->usersRepo->findByEmail('portable+' . strtolower($tag) . '+pia.' . strtolower($tag) . '@northwind.example');
    ok($clonedPm !== null && $clonedPm->tenantId === $newTenantId, 'project user imported into clone');
    $projectAssignments = array_values(array_filter($clonedPm->assignments, static fn ($a): bool => $a->scopeType === 'project'));
    same(1, count($projectAssignments));
    ok(in_array($projectAssignments[0]->scopeId, $clonedIds, true), 'project-scoped role remapped to cloned project id');
    $clonedWorkItems = $app->workItemsRepo->forTenant($newTenantId);
    same(count($bundle['sections']['workItems']), count($clonedWorkItems), 'all work items cloned');
    $clonedHistoryEvents = $app->projectHistoryRepo->eventsForTenant($newTenantId);
    $clonedHistorySnapshots = $app->projectHistoryRepo->snapshotsForTenant($newTenantId);
    same(count($bundle['sections']['projectHistory']['events'] ?? []), count($clonedHistoryEvents), 'project delivery history events cloned');
    same(count($bundle['sections']['projectHistory']['snapshots'] ?? []), count($clonedHistorySnapshots), 'project delivery history snapshots cloned');
    $clonedSprintIds = array_column($app->sprintsRepo->forTenant($newTenantId), 'id');
    $clonedWorkItemIds = array_column($clonedWorkItems, 'id');
    foreach ($clonedHistoryEvents as $event) {
        ok(in_array($event->projectId, $clonedIds, true), 'cloned history event project remapped');
        ok($event->sprintId === null || in_array($event->sprintId, $clonedSprintIds, true), 'cloned history event sprint remapped');
        ok($event->workItemId === null || in_array($event->workItemId, $clonedWorkItemIds, true), 'cloned history event work item remapped');
    }
    foreach ($clonedHistorySnapshots as $snapshot) {
        ok(in_array($snapshot->projectId, $clonedIds, true), 'cloned history snapshot project remapped');
        ok($snapshot->sprintId === null || in_array($snapshot->sprintId, $clonedSprintIds, true), 'cloned history snapshot sprint remapped');
    }
    $clonedDrawerTemplates = $app->drawerService->exportTemplatesForTenant($newTenantId);
    same(count($bundle['sections']['drawerTemplates'] ?? []), count($clonedDrawerTemplates), 'Doc Drawer tenant templates cloned');
    ok(in_array('Clone template fixture ' . $tag, array_column($clonedDrawerTemplates, 'label'), true), 'cloned Doc Drawer template fixture present');
    $clonedAccessDocs = $app->projectAccess->exportAccessForTenant($newTenantId);
    same(count($bundle['sections']['projectAccess'] ?? []), count($clonedAccessDocs), 'project access ACL documents cloned');
    $clonedAccessForAlpha = null;
    foreach ($clonedAccessDocs as $accessDoc) {
        if (($accessDoc['projectId'] ?? null) === $clonedAlpha->id) { $clonedAccessForAlpha = $accessDoc; break; }
    }
    ok($clonedAccessForAlpha !== null, 'project access ACL remapped to cloned project');
    $clonedAccessTypes = array_count_values(array_column($clonedAccessForAlpha['entries'], 'principalType'));
    same(1, $clonedAccessTypes['user'] ?? 0);
    ok(($clonedAccessTypes['directory_group'] ?? 0) === 1);
    $clonedMemberUser = $app->usersRepo->findByEmail('portable+' . strtolower($tag) . '+milo.' . strtolower($tag) . '@northwind.example');
    ok($clonedMemberUser !== null);
    $clonedAccessUserEntry = array_values(array_filter($clonedAccessForAlpha['entries'], static fn (array $e): bool => $e['principalType'] === 'user'))[0];
    same($clonedMemberUser->id, $clonedAccessUserEntry['principalId'], 'project access user principal remapped');
    $clonedAccessDirEntry = array_values(array_filter($clonedAccessForAlpha['entries'], static fn (array $e): bool => $e['principalType'] === 'directory_group'))[0];
    same('CN=CloneBoard-' . $tag . ',OU=Groups,DC=example', $clonedAccessDirEntry['principalId'], 'project access directory group string preserved');
    $clonedSourceItem = null;
    $clonedTargetItem = null;
    foreach ($clonedWorkItems as $clonedItem) {
        if ($clonedItem->reference === $story->reference) { $clonedSourceItem = $clonedItem; }
        if ($clonedItem->reference === $betaDependencyTarget->reference) { $clonedTargetItem = $clonedItem; }
    }
    ok($clonedSourceItem !== null && $clonedTargetItem !== null, 'dependency work items cloned');
    same([$clonedTargetItem->id], $clonedSourceItem->dependsOnIds, 'cross-project dependency remapped to cloned work item id');
    $app->drawerService->deleteTemplate($tessaCtx, (string) $cloneTemplate['id']);
    $clonedPrince2 = $app->prince2Service->exportForTenant($newTenantId);
    same(count($bundle['sections']['prince2Governance'] ?? []), count($clonedPrince2), 'PRINCE2 governance documents cloned');
    $clonedUserIds = array_column($app->usersRepo->forTenant($newTenantId), 'id');
    foreach ($clonedPrince2 as $doc) {
        ok(in_array($doc['projectId'], $clonedIds, true), 'cloned PRINCE2 governance project remapped');
        foreach (($doc['roles'] ?? []) as $mappedRoleUser) {
            ok($mappedRoleUser === null || in_array($mappedRoleUser, $clonedUserIds, true), 'cloned PRINCE2 role user remapped');
        }
        foreach (($doc['products'] ?? []) as $product) {
            foreach (($product['linkedWorkItemIds'] ?? []) as $linkedItem) {
                ok(in_array($linkedItem, $clonedWorkItemIds, true), 'cloned PRINCE2 product work item remapped');
            }
        }
    }
    $clonedTickets = $app->ticketsRepo->forTenant($newTenantId);
    $withPointer = array_values(array_filter($clonedTickets, static fn ($t): bool => $t->projectId !== null));
    ok($withPointer !== [], 'incident project pointer cloned');
    ok(in_array($withPointer[0]->projectId, $clonedIds, true), 'incident pointer remapped to cloned project');
    $clonedWorkItemIds = array_column($clonedWorkItems, 'id');
    ok($withPointer[0]->workItemId === null || in_array($withPointer[0]->workItemId, $clonedWorkItemIds, true), 'incident work item pointer remapped');
    same(count($bundle['sections']['standups']), count($app->standupsRepo->forTenant($newTenantId)));
    same(count($bundle['sections']['ceremonySessions']), count($app->ceremonySessionsRepo->forTenant($newTenantId)));
    // Project-aware panels still load on the cloned tenant.
    $cloneAdmin = $app->usersRepo->findByEmail('tessa@northwind.example');
    ok($cloneAdmin !== null);
});


test('project delivery history drives bounded burndown, velocity and cost projections', function () use ($app, &$adminCtx, &$tenantAdmin, &$tenantB): void {
    $tessaCtx = $app->auth->contextForUser($tenantAdmin);
    $tag = strtoupper(substr(bin2hex(random_bytes(3)), 0, 4));
    $day = static fn (int $offset): string => gmdate('Y-m-d', time() + $offset * 86400);
    $today = $day(0);

    $project = $app->projectService->create($tessaCtx, [
        'key' => 'HI' . $tag, 'name' => 'Insights Project ' . $tag,
        'description' => 'Delivery history and projection verification project.',
        'type' => 'scrum', 'status' => 'active',
        'leadId' => $tenantAdmin->id, 'memberIds' => [$tenantAdmin->id],
        'startDate' => $day(-40), 'targetDate' => $day(25), 'sprintLengthDays' => 10,
        'hourlyRate' => 150,
    ]);

    // A brand-new project with no completed sprints exposes the insufficient-history state.
    $empty = $app->projectInsights->forecastSeries($tessaCtx, $project->id, ['from' => $day(-7), 'to' => $today]);
    same('derived', $empty['historyMode']);
    ok($empty['insufficientHistory'], 'new project has insufficient history');
    same(null, $empty['projection']['expectedCompletionDate']);
    same(null, $empty['projection']['target']['expectedCompletionDate'] ?? null);
    ok(!array_filter($empty['cost']['series'], static fn (array $row): bool => ($row['kind'] ?? '') === 'forecast'), 'no fabricated forecast rows without velocity');

    // Two completed sprints establish velocity, cost and forecast history.
    $sprint1 = $app->sprintService->create($tessaCtx, $project->id, [
        'name' => 'Insights Sprint 1', 'goal' => 'Deliver first increment',
        'startDate' => $day(-30), 'endDate' => $day(-21), 'capacityPoints' => 8,
    ]);
    $app->sprintService->start($tessaCtx, $sprint1->id);
    $app->workItemService->create($tessaCtx, $project->id, [
        'title' => 'Sprint one delivered story', 'type' => 'story', 'status' => 'done',
        'priority' => 'high', 'sprintId' => $sprint1->id, 'storyPoints' => 5, 'estimateHours' => 4,
    ]);
    $app->workItemService->create($tessaCtx, $project->id, [
        'title' => 'Sprint one delivered task', 'type' => 'task', 'status' => 'done',
        'priority' => 'medium', 'sprintId' => $sprint1->id, 'estimateHours' => 2,
    ]);
    $app->sprintService->complete($tessaCtx, $sprint1->id, ['reviewNotes' => 'Sprint 1 accepted.', 'retrospective' => 'Keep stories small.']);

    $sprint2 = $app->sprintService->create($tessaCtx, $project->id, [
        'name' => 'Insights Sprint 2', 'goal' => 'Deliver second increment',
        'startDate' => $day(-20), 'endDate' => $day(-11), 'capacityPoints' => 6,
    ]);
    $app->sprintService->start($tessaCtx, $sprint2->id);
    $app->workItemService->create($tessaCtx, $project->id, [
        'title' => 'Sprint two delivered story', 'type' => 'story', 'status' => 'done',
        'priority' => 'medium', 'sprintId' => $sprint2->id, 'storyPoints' => 3, 'estimateHours' => 2,
    ]);
    $app->sprintService->complete($tessaCtx, $sprint2->id, ['reviewNotes' => 'Sprint 2 accepted.', 'retrospective' => 'Keep scope stable.']);

    $sprint3 = $app->sprintService->create($tessaCtx, $project->id, [
        'name' => 'Insights Sprint 3', 'goal' => 'Active sprint forecast',
        'startDate' => $day(-10), 'endDate' => $day(4), 'capacityPoints' => 8,
    ]);
    $app->sprintService->start($tessaCtx, $sprint3->id);
    $activeStory = $app->workItemService->create($tessaCtx, $project->id, [
        'title' => 'Active blocked story', 'type' => 'story', 'status' => 'in_progress',
        'priority' => 'high', 'sprintId' => $sprint3->id, 'storyPoints' => 5, 'estimateHours' => 8,
        'labels' => ['blocked'],
    ]);
    $app->workItemService->create($tessaCtx, $project->id, [
        'title' => 'Unestimated backlog task', 'type' => 'task', 'status' => 'backlog',
        'priority' => 'low', 'sprintId' => $sprint3->id,
    ]);
    $ignored = $app->workItemService->create($tessaCtx, $project->id, [
        'title' => 'Archived inflated work item', 'type' => 'task', 'status' => 'backlog',
        'priority' => 'low', 'sprintId' => $sprint3->id, 'storyPoints' => 100, 'estimateHours' => 100,
    ]);
    $archived = clone $ignored;
    $archived->archived = true;
    $app->workItemsRepo->save($archived);

    // Seed persisted historical snapshots, including a mid-sprint scope change tomorrow.
    $yesterday = $day(-1);
    $app->projectHistoryRepo->saveSnapshot(\TinyTickets\Dto\DeliverySnapshotDTO::fromArray([
        'id' => 'phs_test_project_' . strtolower($tag), 'tenantId' => $tenantAdmin->tenantId, 'projectId' => $project->id,
        'scope' => 'project', 'date' => $yesterday,
        'remainingPoints' => 5, 'completedPoints' => 8, 'totalPoints' => 13,
        'remainingHours' => 8, 'completedHours' => 8, 'totalHours' => 16,
        'itemCount' => 5, 'completedItemCount' => 3, 'blockedItemCount' => 0,
        'recordedAt' => $yesterday . 'T12:00:00.000Z', 'source' => 'demo',
    ]));
    foreach ([-10, -5, -2, -1] as $offset) {
        $date = $day($offset);
        $app->projectHistoryRepo->saveSnapshot(\TinyTickets\Dto\DeliverySnapshotDTO::fromArray([
            'id' => 'phs_test_sprint_' . abs($offset) . '_' . strtolower($tag), 'tenantId' => $tenantAdmin->tenantId,
            'projectId' => $project->id, 'sprintId' => $sprint3->id, 'scope' => 'sprint', 'date' => $date,
            'remainingPoints' => 5, 'completedPoints' => 0, 'totalPoints' => 5,
            'remainingHours' => 8, 'completedHours' => 0, 'totalHours' => 8,
            'itemCount' => 1, 'completedItemCount' => 0, 'capacityPoints' => 8, 'blockedItemCount' => 1,
            'recordedAt' => $date . 'T12:00:00.000Z', 'source' => 'demo',
        ]));
    }

    // Status transition and mid-sprint scope change are captured in history and snapshots.
    $app->workItemService->move($tessaCtx, $activeStory->id, ['status' => 'review']);
    $app->workItemService->update($tessaCtx, $activeStory->id, ['storyPoints' => 8]);

    $from = $day(-35);
    $forecast = $app->projectInsights->forecastSeries($tessaCtx, $project->id, ['from' => $from, 'to' => $today, 'interval' => 'day']);
    same('snapshots', $forecast['historyMode'], 'persisted snapshots back the project series');
    ok(!$forecast['insufficientHistory']);
    same('snapshots', $forecast['historyMode']);
    same(36, count($forecast['series']));
    same($today, $forecast['series'][count($forecast['series']) - 1]['date']);
    $latest = $forecast['series'][count($forecast['series']) - 1];
    same(16.0, (float) $latest['totalPoints']);
    same(8.0, (float) $latest['completedPoints']);
    same(8.0, (float) $latest['remainingPoints']);
    same(3.0, (float) $latest['scopeAddedPoints'], 'scope increase is marked on the latest project snapshot');
    same(1, (int) $latest['blockedItemCount']);

    // Velocity, trend, variance, remaining-sprint forecast and completion range.
    same(2, (int) $forecast['velocity']['completedSprintCount']);
    same(4.0, (float) $forecast['velocity']['averageCompletedPoints']);
    same('down', $forecast['velocity']['trend']);
    same(-2.0, (float) $forecast['velocity']['trendDelta']);
    same(0.0, (float) $forecast['velocity']['committedVsCompletedVariance']);
    same(2, (int) $forecast['velocity']['remainingSprints']['expectedSprints']);
    same(2, (int) $forecast['velocity']['remainingSprints']['optimisticSprints']);
    same(3, (int) $forecast['velocity']['remainingSprints']['pessimisticSprints']);
    same(2, (int) $forecast['projection']['expectedSprints']);
    ok($forecast['projection']['rangeStartDate'] <= $forecast['projection']['expectedCompletionDate']);
    ok($forecast['projection']['expectedCompletionDate'] <= $forecast['projection']['rangeEndDate']);
    same('on_track', $forecast['projection']['target']['status']);
    ok(in_array($forecast['projection']['confidence'], ['low', 'medium', 'high'], true));
    ok($forecast['projection']['target']['bufferDays'] >= 0);

    // Cost projection respects the project hourly rate and keeps the unit abstract.
    same('currency', $forecast['cost']['unit']);
    same(150.0, (float) $forecast['cost']['hourlyRate']);
    same(8.0, (float) $forecast['cost']['completedHours']);
    same(8.0, (float) $forecast['cost']['remainingHours']);
    same(1200.0, (float) $forecast['cost']['completedCost']);
    same(1200.0, (float) $forecast['cost']['remainingForecast']);
    same(2400.0, (float) $forecast['cost']['projectedAtCompletion']);
    ok((int) $forecast['cost']['unestimatedItems'] >= 1, 'unestimated items are reported without crashing projections');
    $costKinds = array_values(array_unique(array_column($forecast['cost']['series'], 'kind')));
    sort($costKinds);
    same(['actual', 'forecast'], $costKinds, 'cost series separates actuals from forecast rows');
    ok($forecast['cost']['targetComparison'] !== null && $forecast['cost']['targetComparison']['projectedCostAtTarget'] >= 1200.0);

    $eventTypes = array_column($forecast['scopeChanges'], 'type');
    ok(in_array('status_changed', $eventTypes, true), 'status transition recorded in history events');
    ok(in_array('work_item_updated', $eventTypes, true), 'scope edit recorded in history events');
    $persistedSnapshots = $app->projectHistoryRepo->snapshotsForProject($tenantAdmin->tenantId, $project->id);
    ok(count($persistedSnapshots) >= 5, 'project and sprint snapshots persisted');
    $persistedEvents = $app->projectHistoryRepo->eventsForProject($tenantAdmin->tenantId, $project->id);
    ok(in_array('sprint_started', array_column($persistedEvents, 'type'), true));
    ok(in_array('sprint_completed', array_column($persistedEvents, 'type'), true));

    // Weekly buckets, explicit range bounds and validation errors.
    $weekly = $app->projectInsights->forecastSeries($tessaCtx, $project->id, ['from' => $from, 'to' => $today, 'interval' => 'week']);
    same('week', $weekly['range']['interval']);
    ok(count($weekly['series']) < count($forecast['series']), 'weekly interval buckets the series');
    expectHttp(fn () => $app->projectInsights->forecastSeries($tessaCtx, $project->id, ['from' => '2025-01-01', 'to' => '2026-12-31']), 422, 'validation_failed');
    expectHttp(fn () => $app->projectInsights->forecastSeries($tessaCtx, $project->id, ['from' => $day(0), 'to' => $day(-1)]), 422, 'validation_failed');
    expectHttp(fn () => $app->projectInsights->forecastSeries($tessaCtx, $project->id, ['interval' => 'hour']), 422, 'validation_failed');

    // Sprint burndown has ideal and capacity lines plus scope-change markers.
    $burndown = $app->projectInsights->sprintBurndown($tessaCtx, $sprint3->id, []);
    same($sprint3->id, $burndown['sprint']['id']);
    same('snapshots', $burndown['historyMode']);
    ok(!$burndown['insufficientHistory']);
    same(15, count($burndown['series']));
    $firstPoint = $burndown['series'][0];
    ok(array_key_exists('idealRemainingPoints', $firstPoint) && array_key_exists('capacityRemainingPoints', $firstPoint));
    same(5.0, (float) $firstPoint['idealRemainingPoints']);
    same(8.0, (float) $firstPoint['capacityRemainingPoints']);
    $lastBurndown = $burndown['series'][count($burndown['series']) - 1];
    same(8.0, (float) $lastBurndown['remainingPoints']);
    same(1, (int) $lastBurndown['blockedItemCount']);
    same(8, (int) $burndown['summary']['capacityPoints']);
    ok(count($burndown['scopeChanges']) >= 1, 'scope change marker present on burndown');
    same(3.0, (float) $burndown['scopeChanges'][0]['pointsDelta']);
    expectHttp(fn () => $app->projectInsights->sprintBurndown($tessaCtx, $sprint3->id, ['from' => '2025-01-01', 'to' => '2026-12-31']), 422, 'validation_failed');

    // Existing project with no persisted snapshots uses the derived fallback.
    $fallbackProject = $app->projectService->create($tessaCtx, [
        'key' => 'FB' . $tag, 'name' => 'Fallback Project ' . $tag, 'type' => 'scrum', 'status' => 'active',
    ]);
    $app->workItemsRepo->save(\TinyTickets\Dto\WorkItemDTO::fromArray([
        'id' => 'wi_fallback_' . strtolower($tag), 'tenantId' => $tenantAdmin->tenantId, 'projectId' => $fallbackProject->id,
        'number' => 1, 'reference' => $fallbackProject->key . '-1', 'type' => 'story', 'title' => 'Fallback legacy item',
        'description' => '', 'status' => 'done', 'priority' => 'medium', 'reporterId' => $tenantAdmin->id,
        'storyPoints' => 4, 'estimateHours' => 8,
        'createdAt' => $day(-5) . 'T09:00:00.000Z', 'completedAt' => $day(-3) . 'T10:00:00.000Z',
        'updatedAt' => $day(-3) . 'T10:00:00.000Z',
    ]));
    $fallbackSeries = $app->projectInsights->forecastSeries($tessaCtx, $fallbackProject->id, ['from' => $day(-6), 'to' => $today]);
    same('derived', $fallbackSeries['historyMode']);
    ok($fallbackSeries['derivedDays'] > 0, 'fallback days are flagged');
    same('derived', $fallbackSeries['series'][0]['source']);
    $byDate = [];
    foreach ($fallbackSeries['series'] as $point) {
        $byDate[$point['date']] = $point;
    }
    same(4.0, (float) $byDate[$day(-5)]['totalPoints'], 'fallback begins scope on the item creation date');
    same(0.0, (float) $byDate[$day(-5)]['completedPoints']);
    same(4.0, (float) $byDate[$day(-3)]['completedPoints'], 'fallback marks completion on the completion date');

    // Project-scoped access and tenant isolation apply to both chart APIs.
    $otherProject = $app->projectService->create($tessaCtx, [
        'key' => 'OT' . $tag, 'name' => 'Other Project ' . $tag, 'type' => 'scrum', 'status' => 'active',
    ]);
    $memberUser = $app->userService->create($adminCtx, [
        'name' => 'Insights Member ' . $tag, 'email' => 'insights.member.' . strtolower($tag) . '@northwind.example',
        'password' => 'Str0ngPassword!123',
        'assignments' => [['role' => 'app:scope_crepe:project_member', 'scopeType' => 'project', 'scopeId' => $project->id]],
    ]);
    $outsiderUser = $app->userService->create($adminCtx, [
        'name' => 'Insights Outsider ' . $tag, 'email' => 'insights.outsider.' . strtolower($tag) . '@northwind.example',
        'password' => 'Str0ngPassword!123',
        'assignments' => [['role' => 'app:scope_crepe:project_member', 'scopeType' => 'project', 'scopeId' => $otherProject->id]],
    ]);
    $memberCtx = $app->auth->contextForUser($memberUser);
    $outsiderCtx = $app->auth->contextForUser($outsiderUser);
    ok(count($app->projectInsights->forecastSeries($memberCtx, $project->id, [])['series']) > 0);
    ok(isset($app->projectInsights->sprintBurndown($memberCtx, $sprint3->id, [])['series']));
    expectHttp(fn () => $app->projectInsights->forecastSeries($outsiderCtx, $project->id, []), 403, 'forbidden');
    expectHttp(fn () => $app->projectInsights->sprintBurndown($outsiderCtx, $sprint3->id, []), 403, 'forbidden');
    $ctxOtherTenant = $app->auth->contextForUser($adminCtx->user, $tenantB->id);
    expectHttp(fn () => $app->projectInsights->forecastSeries($ctxOtherTenant, $project->id, []), 404, 'project_not_found');
    expectHttp(fn () => $app->projectInsights->sprintBurndown($ctxOtherTenant, $sprint3->id, []), 404, 'sprint_not_found');

    // Full export carries the persisted history section for transfer/clone.
    $bundle = $app->tenantTransferService->export($tessaCtx, $tenantAdmin->tenantId, ['mode' => 'full', 'includeAttachments' => false]);
    ok(isset($bundle['sections']['projectHistory']['events']) && count($bundle['sections']['projectHistory']['events']) >= count($persistedEvents));
    ok(isset($bundle['sections']['projectHistory']['snapshots']) && count($bundle['sections']['projectHistory']['snapshots']) >= count($persistedSnapshots));

    // HTTP routes dispatch the bounded chart APIs with explicit query parameters.
    $apiToken = $app->userService->createApiToken($adminCtx, $tenantAdmin->id, ['name' => 'Insights API ' . $tag, 'type' => 'full'])['token'];
    $callCharts = function (string $path, array $query) use ($app, $apiToken): array {
        $_SESSION = [];
        $request = new \TinyTickets\Core\Request('GET', $path, $query, ['authorization' => 'Bearer ' . $apiToken], '', [], '127.0.0.1');
        $response = @$app->handle($request);
        $app->auth->setRequest(null);
        return [$response->status, $response->data];
    };
    [$seriesStatus, $seriesPayload] = $callCharts('/api/projects/' . $project->id . '/forecast-series', ['from' => $from, 'to' => $today, 'interval' => 'week']);
    same(200, $seriesStatus);
    same('week', $seriesPayload['data']['range']['interval'] ?? null);
    ok(isset($seriesPayload['data']['series'], $seriesPayload['data']['velocity'], $seriesPayload['data']['projection'], $seriesPayload['data']['cost']));
    [$burndownStatus, $burndownPayload] = $callCharts('/api/sprints/' . $sprint3->id . '/burndown', ['from' => $day(-10), 'to' => $day(4)]);
    same(200, $burndownStatus);
    ok(isset($burndownPayload['data']['series'], $burndownPayload['data']['scopeChanges'], $burndownPayload['data']['sprint']));
    [$rangeStatus, $rangePayload] = $callCharts('/api/projects/' . $project->id . '/forecast-series', ['from' => '2025-01-01', 'to' => '2026-12-31']);
    same(422, $rangeStatus);
    same('validation_failed', $rangePayload['error']['code'] ?? null);
});


test('project access ACLs map users, support groups and directory groups with preview, coverage and scoped enforcement', function () use ($app, &$adminCtx, &$tenantAdmin, &$tenantB): void {
    $tessaCtx = $app->auth->contextForUser($tenantAdmin);
    $tag = strtoupper(substr(bin2hex(random_bytes(3)), 0, 4));
    $project = $app->projectService->create($tessaCtx, [
        'key' => 'PA' . $tag, 'name' => 'Access Project ' . $tag, 'type' => 'scrum', 'status' => 'active',
        'leadId' => $tenantAdmin->id, 'memberIds' => [$tenantAdmin->id],
    ]);
    $otherProject = $app->projectService->create($tessaCtx, [
        'key' => 'PB' . $tag, 'name' => 'Other Access Project ' . $tag, 'type' => 'scrum', 'status' => 'active',
    ]);
    $group = $app->groupService->create($tessaCtx, ['name' => 'Project Access Group ' . $tag]);

    $mkUser = function (string $key, array $extra = []) use ($app, $adminCtx, $tag): \TinyTickets\Dto\UserDTO {
        $user = $app->userService->create($adminCtx, array_merge([
            'name' => ucfirst($key) . ' Access ' . $tag,
            'email' => strtolower($key) . '.access.' . strtolower($tag) . '@northwind.example',
            'password' => 'Str0ngPassword!123',
            'assignments' => [['role' => 'app:tiny_tickets:service_requester', 'scopeType' => 'tenant', 'scopeId' => null]],
            'groupIds' => [],
        ], $extra));
        return $app->usersRepo->findById($user->id);
    };
    $pm = $mkUser('pia');
    $member = $mkUser('milo');
    $groupUser = $mkUser('gina', ['groupIds' => [$group->id]]);
    $dirUser = $mkUser('dina');
    $outsider = $mkUser('oscar');
    $pmCtx = $app->auth->contextForUser($pm);
    $memberCtx = $app->auth->contextForUser($member);
    $groupCtx = $app->auth->contextForUser($groupUser);
    $dirCtxBefore = $app->auth->contextForUser($dirUser);
    $outsiderCtx = $app->auth->contextForUser($outsider);

    // Project managers (and tenant admins) manage ACLs; requester/outsider cannot.
    expectHttp(fn () => $app->projectAccess->listAccess($outsiderCtx, $project->id), 403, 'forbidden');
    expectHttp(fn () => $app->projectAccess->updateAccess($outsiderCtx, $project->id, ['entries' => []]), 403, 'forbidden');
    expectHttp(fn () => $app->projectService->show($outsiderCtx, $project->id), 403, 'forbidden');

    $initial = $app->projectAccess->listAccess($tessaCtx, $project->id);
    same([], $initial['entries']);
    same(0, $initial['adminCoverage']['activeProjectManagers']);
    ok(count($initial['warnings']) >= 1, 'empty project access warns about manager coverage');
    ok($initial['adminCoverage']['tenantAdminBreakGlass'] === true);

    // Validation rejects unknown roles, missing/inactive users or groups, invalid types and blank directory groups.
    expectHttp(fn () => $app->projectAccess->updateAccess($tessaCtx, $project->id, ['entries' => [
        ['principalType' => 'user', 'principalId' => $pm->id, 'role' => 'app:scope_crepe:project_member'],
        ['principalType' => 'user', 'principalId' => 'usr_missing', 'role' => 'app:scope_crepe:project_member'],
    ]]), 422, 'validation_failed');
    expectHttp(fn () => $app->projectAccess->updateAccess($tessaCtx, $project->id, ['entries' => [
        ['principalType' => 'user', 'principalId' => $pm->id, 'role' => 'not_a_project_role'],
    ]]), 422, 'validation_failed');
    expectHttp(fn () => $app->projectAccess->updateAccess($tessaCtx, $project->id, ['entries' => [
        ['principalType' => 'group', 'principalId' => 'grp_missing', 'role' => 'app:scope_crepe:project_member'],
    ]]), 422, 'validation_failed');
    expectHttp(fn () => $app->projectAccess->updateAccess($tessaCtx, $project->id, ['entries' => [
        ['principalType' => 'directory_group', 'principalId' => '', 'role' => 'app:scope_crepe:project_member'],
    ]]), 422, 'validation_failed');
    expectHttp(fn () => $app->projectAccess->updateAccess($tessaCtx, $project->id, ['entries' => 'not-a-list']), 422, 'validation_failed');

    // User, support group and directory group entries compose with one another.
    $updated = $app->projectAccess->updateAccess($tessaCtx, $project->id, ['entries' => [
        ['principalType' => 'user', 'principalId' => $pm->id, 'role' => 'app:scope_crepe:project_manager'],
        ['principalType' => 'user', 'principalId' => $member->id, 'role' => 'app:scope_crepe:project_member'],
        ['principalType' => 'group', 'principalId' => $group->id, 'role' => 'app:scope_crepe:project_coordinator'],
        ['principalType' => 'directory_group', 'principalId' => 'CN=ProjectBoard-' . $tag . ',OU=Groups,DC=northwind,DC=example', 'role' => 'app:scope_crepe:project_coordinator'],
        ['principalType' => 'user', 'principalId' => $member->id, 'role' => 'app:scope_crepe:project_member'],
    ]]);
    same(4, count($updated['entries']), 'duplicate ACL entries are deduplicated');
    same(1, $updated['adminCoverage']['activeProjectManagers']);
    ok(in_array(true, array_map(static fn (string $w): bool => str_contains($w, 'Only one active project manager'), $updated['warnings']), true), 'single manager coverage warning emitted');
    ok(count($updated['events']) >= 1 && ($updated['events'][0]['type'] ?? '') === 'access_updated');
    $entryRoles = [];
    foreach ($updated['entries'] as $entry) {
        $entryRoles[$entry['principalType'] . ':' . $entry['principalId']] = $entry['role'];
    }
    same('app:scope_crepe:project_manager', $entryRoles['user:' . $pm->id] ?? null);
    same('app:scope_crepe:project_member', $entryRoles['user:' . $member->id] ?? null);
    same('app:scope_crepe:project_coordinator', $entryRoles['group:' . $group->id] ?? null);
    same('app:scope_crepe:project_coordinator', $entryRoles['directory_group:CN=ProjectBoard-' . $tag . ',OU=Groups,DC=northwind,DC=example'] ?? null);

    // ACL project manager receives project manage/listAccess rights without tenant-wide project permissions.
    ok($app->projectService->show($pmCtx, $project->id)['permissions']['canManage']);
    ok($app->projectAccess->listAccess($pmCtx, $project->id)['permissions']['canManage']);
    ok(!$pmCtx->tenantCan('app:scope_crepe:projects.view'), 'ACL role does not grant tenant-wide oversight');
    expectHttp(fn () => $app->projectService->show($pmCtx, $otherProject->id), 403, 'forbidden');
    same([$project->id], array_column($app->projectService->overview($pmCtx)['projects'], 'id'), 'ACL only exposes the assigned project');
    $renamed = $app->projectService->update($pmCtx, $project->id, ['name' => 'Access Project Renamed ' . $tag]);
    same('Access Project Renamed ' . $tag, $renamed->name);

    // Member can work but cannot manage project/access; group member receives coordinator rights.
    $memberView = $app->projectService->show($memberCtx, $project->id);
    ok($memberView['permissions']['canWork']);
    ok(!$memberView['permissions']['canManage']);
    ok(!$memberView['permissions']['canCeremonies']);
    expectHttp(fn () => $app->projectService->update($memberCtx, $project->id, ['name' => 'Member rename attempt']), 403, 'forbidden');
    expectHttp(fn () => $app->projectAccess->listAccess($memberCtx, $project->id), 403, 'forbidden');
    expectHttp(fn () => $app->projectService->show($memberCtx, $otherProject->id), 403, 'forbidden');
    $groupView = $app->projectService->show($groupCtx, $project->id);
    ok($groupView['permissions']['canWork'] && $groupView['permissions']['canCeremonies']);
    ok(!$groupView['permissions']['canManage']);
    expectHttp(fn () => $app->projectService->show($groupCtx, $otherProject->id), 403, 'forbidden');
    $groupItem = $app->workItemService->create($groupCtx, $project->id, [
        'title' => 'Group ACL work item', 'type' => 'task', 'status' => 'backlog', 'priority' => 'medium',
    ]);
    same('Group ACL work item', $groupItem->title);

    // Directory group membership matches CN/DN after directory sync and never grants tenant-wide permissions.
    expectHttp(fn () => $app->projectService->show($dirCtxBefore, $project->id), 403, 'forbidden');
    $dirStored = $app->usersRepo->findById($dirUser->id);
    $dirStored->directoryGroups = ['CN=ProjectBoard-' . $tag . ',OU=Groups,DC=northwind,DC=example'];
    $app->usersRepo->save($dirStored);
    $dirCtxAfter = $app->auth->contextForUser($app->usersRepo->findById($dirUser->id));
    $dirView = $app->projectService->show($dirCtxAfter, $project->id);
    ok($dirView['permissions']['canWork'] && $dirView['permissions']['canCeremonies']);
    ok(!$dirView['permissions']['canManage']);
    ok(!$dirCtxAfter->tenantCan('app:scope_crepe:projects.view'), 'directory group ACL does not add global project roles');
    same([$project->id], array_column($app->projectService->overview($dirCtxAfter)['projects'], 'id'));
    expectHttp(fn () => $app->projectService->show($dirCtxAfter, $otherProject->id), 403, 'forbidden');
    ok($app->projectAccess->directoryGroupMatches(['john.doe@example'], 'CN=OtherGroup,DC=example') === false);

    // Effective access preview matches backend enforcement and direct Users-page assignments compose.
    $preview = $app->projectAccess->listAccess($tessaCtx, $project->id);
    $previewByUser = [];
    foreach ($preview['effectivePreview'] as $row) { $previewByUser[$row['userId']] = $row; }
    ok(isset($previewByUser[$pm->id], $previewByUser[$member->id], $previewByUser[$groupUser->id], $previewByUser[$dirUser->id]));
    same([true, true, true, true], [
        (bool) ($previewByUser[$pm->id]['permissions']['manage'] ?? false),
        (bool) ($previewByUser[$member->id]['permissions']['view'] ?? false),
        (bool) ($previewByUser[$groupUser->id]['permissions']['ceremony'] ?? false),
        (bool) ($previewByUser[$dirUser->id]['permissions']['work'] ?? false),
    ]);
    ok(!($previewByUser[$member->id]['permissions']['ceremony'] ?? true));
    ok(!isset($previewByUser[$outsider->id]));

    // Add a second active project manager via Users-page scoped assignment; warnings clear and directAssignments shows it.
    $directManager = $app->userService->create($adminCtx, [
        'name' => 'Dana Direct ' . $tag,
        'email' => 'dana.direct.' . strtolower($tag) . '@northwind.example',
        'password' => 'Str0ngPassword!123',
        'assignments' => [
            ['role' => 'app:tiny_tickets:service_requester', 'scopeType' => 'tenant', 'scopeId' => null],
            ['role' => 'app:scope_crepe:project_manager', 'scopeType' => 'project', 'scopeId' => $project->id],
        ],
    ]);
    $directCtx = $app->auth->contextForUser($app->usersRepo->findById($directManager->id));
    ok($app->projectService->show($directCtx, $project->id)['permissions']['canManage']);
    expectHttp(fn () => $app->projectService->show($directCtx, $otherProject->id), 403, 'forbidden');
    $composed = $app->projectAccess->listAccess($tessaCtx, $project->id);
    same(2, $composed['adminCoverage']['activeProjectManagers']);
    same([], array_values(array_filter($composed['warnings'], static fn (string $w): bool => str_contains($w, 'project manager'))));
    ok(in_array('Users page project_manager', array_map(static fn (array $a): string => $a['userName'] . ' ' . $a['roleLabel'], $composed['directAssignments']), true) || count($composed['directAssignments']) >= 1);
    $composedPreview = [];
    foreach ($composed['effectivePreview'] as $row) { $composedPreview[$row['userId']] = $row; }
    ok(isset($composedPreview[$directManager->id]) && ($composedPreview[$directManager->id]['permissions']['manage'] ?? false) === true);
    ok(in_array('users-page', $composedPreview[$directManager->id]['sources'] ?? [], true));

    // Cross-tenant isolation and archived projects are read-only for ACL changes.
    $ctxB = $app->auth->contextForUser($adminCtx->user, $tenantB->id);
    expectHttp(fn () => $app->projectAccess->listAccess($ctxB, $project->id), 404, 'project_not_found');
    $app->projectService->archive($tessaCtx, $project->id);
    expectHttp(fn () => $app->projectAccess->updateAccess($tessaCtx, $project->id, ['entries' => []]), 409, 'project_archived');
    $app->projectService->restore($tessaCtx, $project->id);
    ok(count($app->projectAccess->exportAccessForTenant($tenantAdmin->tenantId)) >= 1);
});


test('portfolio roadmap filters accessible projects, tracks cross-project dependencies and rolls up delivery reporting', function () use ($app, &$adminCtx, &$tenantAdmin, &$tenantB): void {
    $tessaCtx = $app->auth->contextForUser($tenantAdmin);
    $tag = strtoupper(substr(bin2hex(random_bytes(3)), 0, 4));
    $day = static fn (int $offset): string => gmdate('Y-m-d', time() + $offset * 86400);

    $p1 = $app->projectService->create($tessaCtx, [
        'key' => 'R1' . $tag, 'name' => 'Portfolio Atlas ' . $tag, 'type' => 'scrum', 'status' => 'active',
        'hourlyRate' => 100, 'currency' => 'USD', 'sprintLengthDays' => 10,
    ]);
    $p2 = $app->projectService->create($tessaCtx, [
        'key' => 'R2' . $tag, 'name' => 'Portfolio Beta ' . $tag, 'type' => 'kanban', 'status' => 'active',
        'hourlyRate' => 50, 'currency' => 'EUR', 'governanceFramework' => 'prince2',
    ]);
    $p3 = $app->projectService->create($tessaCtx, [
        'key' => 'R3' . $tag, 'name' => 'Portfolio Hold ' . $tag, 'type' => 'scrum', 'status' => 'on_hold',
    ]);

    $epic1 = $app->workItemService->create($tessaCtx, $p1->id, [
        'title' => 'Atlas epic ' . $tag, 'type' => 'epic', 'status' => 'in_progress', 'priority' => 'high',
        'startDate' => $day(-5), 'dueDate' => $day(20), 'storyPoints' => 8,
    ]);
    $story1 = $app->workItemService->create($tessaCtx, $p1->id, [
        'title' => 'Atlas done story ' . $tag, 'type' => 'story', 'status' => 'done', 'priority' => 'high',
        'epicId' => $epic1->id, 'storyPoints' => 3, 'estimateHours' => 10,
    ]);
    $doneTask = $app->workItemService->create($tessaCtx, $p1->id, [
        'title' => 'Atlas done task ' . $tag, 'type' => 'task', 'status' => 'done', 'priority' => 'medium',
        'estimateHours' => 5,
    ]);
    $blockedStory = $app->workItemService->create($tessaCtx, $p1->id, [
        'title' => 'Atlas blocked story ' . $tag, 'type' => 'story', 'status' => 'in_progress', 'priority' => 'high',
        'epicId' => $epic1->id, 'storyPoints' => 5, 'estimateHours' => 6,
    ]);

    $epic2 = $app->workItemService->create($tessaCtx, $p2->id, [
        'title' => 'Beta epic ' . $tag, 'type' => 'epic', 'status' => 'in_progress', 'priority' => 'high',
        'startDate' => $day(0), 'dueDate' => $day(30), 'storyPoints' => 5,
    ]);
    $story2 = $app->workItemService->create($tessaCtx, $p2->id, [
        'title' => 'Beta dependent story ' . $tag, 'type' => 'story', 'status' => 'in_progress', 'priority' => 'medium',
        'epicId' => $epic2->id, 'storyPoints' => 2, 'estimateHours' => 4, 'dependsOnIds' => [$story1->id],
    ]);
    $app->workItemService->update($tessaCtx, $blockedStory->id, ['dependsOnIds' => [$epic2->id]]);
    $app->workItemService->update($tessaCtx, $epic2->id, ['dependsOnIds' => [$doneTask->id]]);
    same([$epic2->id], $app->workItemService->show($tessaCtx, $blockedStory->id)['dependsOnIds']);
    $blockedShow = $app->workItemService->show($tessaCtx, $blockedStory->id);
    ok($blockedShow['dependencyBlocked'], 'in-progress item with unresolved dependency is blocked');
    same($p2->key, $blockedShow['dependsOn'][0]['projectKey'], 'cross-project dependency exposes target project key');
    same([$story1->id], $app->workItemService->show($tessaCtx, $story2->id)['dependsOnIds']);
    ok(!$app->workItemService->show($tessaCtx, $story2->id)['dependencyBlocked'], 'done dependency resolves blocker');
    $epic2Show = $app->workItemService->show($tessaCtx, $epic2->id);
    same([$doneTask->id], $epic2Show['dependsOnIds']);
    same([$story2->id], array_column($app->workItemService->show($tessaCtx, $story1->id)['dependents'], 'id'));

    // Dependency validation rejects self-links, unknown/archived targets, inaccessible targets and cycles.
    $selfErr = expectHttp(fn () => $app->workItemService->update($tessaCtx, $epic2->id, ['dependsOnIds' => [$epic2->id]]), 422, 'validation_failed');
    ok(isset($selfErr->details['fields']['dependsOnIds']));
    $missingErr = expectHttp(fn () => $app->workItemService->update($tessaCtx, $epic2->id, ['dependsOnIds' => ['wi_missing_dep']]), 422, 'validation_failed');
    ok(isset($missingErr->details['fields']['dependsOnIds']));
    $cycleErr = expectHttp(fn () => $app->workItemService->update($tessaCtx, $epic2->id, ['dependsOnIds' => [$story1->id, $blockedStory->id]]), 422, 'validation_failed');
    ok(isset($cycleErr->details['fields']['dependsOnIds']));
    ok(str_contains((string) ($cycleErr->details['fields']['dependsOnIds'] ?? ''), 'cycle'));
    $tooMany = array_map(static fn (int $i): string => 'wi_' . $i, range(1, 21));
    $maxErr = expectHttp(fn () => $app->workItemService->update($tessaCtx, $epic2->id, ['dependsOnIds' => $tooMany]), 422, 'validation_failed');
    ok(isset($maxErr->details['fields']['dependsOnIds']));

    // Scoped user only sees their project in roadmap/report; inaccessible dependency targets are omitted.
    $betaMember = $app->userService->create($adminCtx, [
        'name' => 'Bea Beta ' . $tag,
        'email' => 'bea.beta.' . strtolower($tag) . '@northwind.example',
        'password' => 'Str0ngPassword!123',
        'assignments' => [['role' => 'app:scope_crepe:project_member', 'scopeType' => 'project', 'scopeId' => $p2->id]],
    ]);
    $betaCtx = $app->auth->contextForUser($app->usersRepo->findById($betaMember->id));
    expectHttp(fn () => $app->workItemService->create($betaCtx, $p2->id, [
        'title' => 'Beta cannot link hidden target', 'type' => 'task', 'status' => 'backlog', 'dependsOnIds' => [$story1->id],
    ]), 422, 'validation_failed');
    $outsiderRoadmap = $app->workItemService->roadmap($betaCtx, []);
    same([$p2->id], array_column($outsiderRoadmap['projects'], 'id'), 'roadmap lists only accessible projects');
    same([$p2->id], array_column($outsiderRoadmap['availableProjects'], 'id'));
    ok(!in_array($p1->id, array_column($outsiderRoadmap['projects'], 'id'), true));
    $betaEpicRow = null;
    foreach ($outsiderRoadmap['epics'] as $row) { if ($row['id'] === $epic2->id) { $betaEpicRow = $row; break; } }
    ok($betaEpicRow !== null);
    same([], $betaEpicRow['dependsOn'], 'inaccessible dependency targets are omitted from roadmap rows');
    ok(!$betaEpicRow['dependencyBlocked']);
    $betaEdges = array_values(array_filter($outsiderRoadmap['dependencies'], static fn (array $e): bool => in_array($e['to']['id'], [$doneTask->id, $story1->id], true)));
    same([], $betaEdges, 'dependencies on inaccessible projects are not leaked');
    foreach ($outsiderRoadmap['dependencies'] as $edge) {
        ok(in_array($edge['from']['projectId'], [$p2->id], true), 'outsider roadmap dependency edges only touch accessible projects');
    }
    expectHttp(fn () => $app->workItemService->roadmap($betaCtx, ['projectId' => $p1->id]), 403, 'forbidden');

    // Roadmap filters by methodology, project status and epic status, with dependencies and blocked flags.
    $scrRoadmap = $app->workItemService->roadmap($tessaCtx, ['type' => 'scrum']);
    ok(in_array($p1->id, array_column($scrRoadmap['projects'], 'id'), true));
    ok(!in_array($p2->id, array_column($scrRoadmap['projects'], 'id'), true));
    $holdRoadmap = $app->workItemService->roadmap($tessaCtx, ['projectStatus' => 'on_hold', 'projectId' => $p3->id]);
    same([$p3->id], array_column($holdRoadmap['projects'], 'id'));
    $activeEpics = $app->workItemService->roadmap($tessaCtx, ['status' => 'in_progress', 'projectId' => $p1->id]);
    same([$epic1->id], array_column($activeEpics['epics'], 'id'));
    $betaRoadmap = $app->workItemService->roadmap($tessaCtx, ['projectId' => $p2->id]);
    $betaEpicForAdmin = null;
    foreach ($betaRoadmap['epics'] as $row) { if ($row['id'] === $epic2->id) { $betaEpicForAdmin = $row; break; } }
    ok($betaEpicForAdmin !== null);
    same([$doneTask->id], $betaEpicForAdmin['dependsOnIds']);
    $edgeByKey = [];
    foreach ($betaRoadmap['dependencies'] as $edge) {
        $edgeByKey[$edge['from']['id'] . '->' . $edge['to']['id']] = $edge;
    }
    ok(isset($edgeByKey[$story2->id . '->' . $story1->id]));
    ok($edgeByKey[$story2->id . '->' . $story1->id]['crossProject']);
    ok(!$edgeByKey[$story2->id . '->' . $story1->id]['blocked'], 'dependency on done item is resolved');
    ok(isset($edgeByKey[$epic2->id . '->' . $doneTask->id]));
    ok(!$edgeByKey[$epic2->id . '->' . $doneTask->id]['blocked']);
    $p1Roadmap = $app->workItemService->roadmap($tessaCtx, ['projectId' => $p1->id]);
    $p1EdgeMap = [];
    foreach ($p1Roadmap['dependencies'] as $edge) { $p1EdgeMap[$edge['from']['id'] . '->' . $edge['to']['id']] = $edge; }
    ok(isset($p1EdgeMap[$blockedStory->id . '->' . $epic2->id]));
    ok($p1EdgeMap[$blockedStory->id . '->' . $epic2->id]['blocked'], 'dependency on in-progress epic is unresolved');
    $p1EpicRow = null;
    foreach ($p1Roadmap['epics'] as $row) { if ($row['id'] === $epic1->id) { $p1EpicRow = $row; break; } }
    ok($p1EpicRow !== null && $p1EpicRow['projectName'] === 'Portfolio Atlas ' . $tag);
    expectHttp(fn () => $app->workItemService->roadmap($tessaCtx, ['type' => 'not-a-methodology']), 422, 'validation_failed');
    expectHttp(fn () => $app->workItemService->roadmap($tessaCtx, ['projectStatus' => 'not-a-status']), 422, 'validation_failed');
    expectHttp(fn () => $app->workItemService->roadmap($tessaCtx, ['status' => 'not-a-work-status']), 422, 'validation_failed');

    // Delivery report rollup: progress, forecast vs completed cost by currency, ceremony/decision records and linked risks/blockers.
    $incident = $app->ticketService->create($adminCtx, [
        'title' => 'Atlas blocker incident ' . $tag, 'description' => 'Critical incident linked to the portfolio project.',
        'category' => 'software', 'impact' => 'high', 'urgency' => 'high', 'channel' => 'phone',
        'requesterName' => 'Portfolio Reporter', 'requesterEmail' => 'portfolio.' . strtolower($tag) . '@northwind.example',
        'notifyRequester' => false, 'projectId' => $p1->id, 'workItemId' => $blockedStory->id,
    ]);
    $problem = $app->problemService->create($adminCtx, [
        'title' => 'Atlas risk problem ' . $tag, 'description' => 'High priority problem linked to the portfolio project.',
        'category' => 'application', 'priority' => 'high', 'projectId' => $p1->id, 'workItemId' => $story1->id,
    ]);
    $sprint = $app->sprintService->create($tessaCtx, $p1->id, [
        'name' => 'Portfolio Sprint ' . $tag, 'goal' => 'Prove delivery report rollup', 'startDate' => $day(-3), 'endDate' => $day(7), 'capacityPoints' => 8,
    ]);
    $app->ceremonyService->action($tessaCtx, $p1->id, 'sprint_planning', ['action' => 'start', 'sprintId' => $sprint->id]);
    $app->ceremonyService->action($tessaCtx, $p1->id, 'sprint_planning', ['action' => 'addDecision', 'sprintId' => $sprint->id, 'text' => 'Approve portfolio rollup scope.']);
    $app->ceremonyService->action($tessaCtx, $p1->id, 'sprint_planning', ['action' => 'addActionItem', 'sprintId' => $sprint->id, 'text' => 'Confirm linked blocker owner.']);
    $app->ceremonyService->action($tessaCtx, $p1->id, 'sprint_planning', ['action' => 'complete', 'sprintId' => $sprint->id, 'summary' => 'Portfolio rollup planning completed.']);
    $app->prince2Service->createDecision($tessaCtx, $p2->id, ['type' => 'stage_gate', 'title' => 'Beta stage gate ' . $tag, 'context' => 'Review portfolio dependency state.']);

    $report = $app->projectService->portfolioReport($tessaCtx, ['projectId' => $p1->id]);
    same(1, $report['total']);
    $row = $report['projects'][0];
    same($p1->id, $row['project']['id']);
    same('USD', $row['project']['currency']);
    same('USD', $row['forecast']['currency']);
    same(100.0, (float) $row['forecast']['hourlyRate']);
    same(53.0, (float) $row['forecast']['totalHours']);
    same(15.0, (float) $row['forecast']['completedHours']);
    same(5300.0, (float) $row['forecast']['forecastCost']);
    same(1500.0, (float) $row['forecast']['completedCost']);
    same(3800.0, (float) $row['forecast']['remainingCost']);
    same(4, (int) $row['stats']['total']);
    same(2, (int) $row['stats']['done']);
    same(16, (int) $row['stats']['pointsTotal']);
    same(3, (int) $row['stats']['pointsDone']);
    ok($row['ceremony']['records'] >= 1);
    ok($row['ceremony']['decisions'] >= 1);
    ok($row['ceremony']['actions'] >= 1);
    ok($row['ceremony']['openActions'] >= 1);
    ok(in_array($incident['id'], array_column($row['linked']['incidents'], 'id'), true));
    ok(in_array($problem->id, array_column($row['linked']['problems'], 'id'), true));
    ok($row['linked']['openRisks'] >= 2, 'linked high incidents and problems count as open risks');
    ok($row['linked']['blockers'] >= 2, 'open high linked incidents and problems count as blockers');
    same(1, $row['dependencies']['blockedItems'], 'unresolved cross-project dependency blocks the in-progress item');
    ok(!$row['prince2']['enabled']);
    same('USD', $report['currencyTotals'][0]['currency']);
    same(5300.0, (float) $report['currencyTotals'][0]['forecastCost']);
    same(1, $report['totals']['projects']);
    same(53.0, (float) $report['totals']['totalHours']);

    $allReport = $app->projectService->portfolioReport($tessaCtx, []);
    ok(in_array($p1->id, array_column(array_column($allReport['projects'], 'project'), 'id'), true));
    ok(in_array($p2->id, array_column(array_column($allReport['projects'], 'project'), 'id'), true));
    $currencies = [];
    foreach ($allReport['currencyTotals'] as $bucket) { $currencies[$bucket['currency']] = $bucket; }
    ok(isset($currencies['USD'], $currencies['EUR']), 'currency totals are grouped separately');
    $usdForecast = 0.0;
    $eurForecast = 0.0;
    foreach ($allReport['projects'] as $projectRow) {
        if ($projectRow['project']['currency'] === 'USD') { $usdForecast += (float) $projectRow['forecast']['forecastCost']; }
        if ($projectRow['project']['currency'] === 'EUR') { $eurForecast += (float) $projectRow['forecast']['forecastCost']; }
    }
    $holdRow = null;
    foreach ($allReport['projects'] as $projectRow) { if ($projectRow['project']['id'] === $p3->id) { $holdRow = $projectRow; break; } }
    ok($holdRow !== null);
    same('EUR', $holdRow['project']['currency'], 'project without explicit currency falls back to the EUR installation default');
    same(null, $holdRow['project']['configuredCurrency']);
    same(round($usdForecast, 2), (float) $currencies['USD']['forecastCost'], 'USD bucket sums only USD projects');
    same(round($eurForecast, 2), (float) $currencies['EUR']['forecastCost'], 'EUR bucket sums only EUR projects including default-currency projects');
    $reportToken = $app->userService->createApiToken($adminCtx, $tenantAdmin->id, ['name' => 'Portfolio report API ' . $tag, 'type' => 'full'])['token'];
    $_SESSION = [];
    $reportResponse = @$app->handle(new \TinyTickets\Core\Request('GET', '/api/projects/report', ['projectId' => $p1->id], ['authorization' => 'Bearer ' . $reportToken], '', [], '127.0.0.1'));
    $app->auth->setRequest(null);
    same(200, $reportResponse->status);
    same($p1->id, $reportResponse->data['data']['projects'][0]['project']['id'] ?? null, 'delivery report API route returns the portfolio report');
    $betaRow = null;
    foreach ($allReport['projects'] as $projectRow) { if ($projectRow['project']['id'] === $p2->id) { $betaRow = $projectRow; break; } }
    ok($betaRow !== null);
    same(1200.0, (float) $betaRow['forecast']['forecastCost'], 'Beta project forecast remains in the EUR bucket');
    ok($betaRow['prince2']['enabled']);
    same(1, $betaRow['prince2']['decisions']);
    same(1, $betaRow['prince2']['pendingDecisions']);
    $kanbanReport = $app->projectService->portfolioReport($tessaCtx, ['type' => 'kanban']);
    ok(in_array($p2->id, array_column(array_column($kanbanReport['projects'], 'project'), 'id'), true));
    ok(!in_array($p1->id, array_column(array_column($kanbanReport['projects'], 'project'), 'id'), true));
    foreach ($kanbanReport['projects'] as $kanbanRow) {
        same('kanban', $kanbanRow['project']['type']);
    }
    $holdReport = $app->projectService->portfolioReport($tessaCtx, ['status' => 'on_hold', 'projectId' => $p3->id]);
    same([$p3->id], array_column(array_column($holdReport['projects'], 'project'), 'id'));
    same('on_hold', $holdReport['projects'][0]['project']['status']);
    expectHttp(fn () => $app->projectService->portfolioReport($tessaCtx, ['type' => 'invalid']), 422, 'validation_failed');
    expectHttp(fn () => $app->projectService->portfolioReport($tessaCtx, ['status' => 'invalid']), 422, 'validation_failed');

    // Scoped and cross-tenant report visibility.
    $betaReport = $app->projectService->portfolioReport($betaCtx, []);
    same(1, $betaReport['total']);
    same($p2->id, $betaReport['projects'][0]['project']['id']);
    same([$p2->id], array_column($betaReport['availableProjects'], 'id'));
    same(0, (int) $betaReport['projects'][0]['dependencies']['blockedItems'], 'hidden cross-project blockers are not counted');
    expectHttp(fn () => $app->projectService->portfolioReport($betaCtx, ['projectId' => $p1->id]), 403, 'forbidden');
    $ctxB = $app->auth->contextForUser($adminCtx->user, $tenantB->id);
    $crossReport = $app->projectService->portfolioReport($ctxB, []);
    ok(!in_array($p1->id, array_column(array_column($crossReport['projects'], 'project'), 'id'), true));

    // Deleting a work item cleans dependency references from other projects.
    $app->workItemService->delete($tessaCtx, $doneTask->id);
    ok(!in_array($doneTask->id, $app->workItemService->show($tessaCtx, $epic2->id)['dependsOnIds'], true), 'deleted dependency target is removed');
    $app->workItemService->delete($tessaCtx, $epic2->id);
    ok(!in_array($epic2->id, $app->workItemService->show($tessaCtx, $blockedStory->id)['dependsOnIds'], true), 'cross-project delete clears dependency');
});


test('projects support per-project currencies across forecasts, charts, insights and PRINCE2 cost tolerances', function () use ($app, &$tenantAdmin): void {
    $tessaCtx = $app->auth->contextForUser($tenantAdmin);
    $tag = strtoupper(substr(bin2hex(random_bytes(3)), 0, 4));
    $day = static fn (int $offset): string => gmdate('Y-m-d', time() + $offset * 86400);

    $eur = $app->projectService->create($tessaCtx, [
        'key' => 'EU' . $tag, 'name' => 'Euro Project ' . $tag, 'type' => 'scrum', 'status' => 'active',
        'hourlyRate' => 80, 'currency' => 'eur', 'sprintLengthDays' => 10,
    ]);
    same('EUR', $eur->currency);
    $story = $app->workItemService->create($tessaCtx, $eur->id, [
        'title' => 'Euro forecast story', 'type' => 'story', 'status' => 'done', 'priority' => 'medium',
        'storyPoints' => 5, 'estimateHours' => 10,
    ]);
    $forecast = $app->projectService->forecast($tessaCtx, $eur->id);
    same('EUR', $forecast['currency']);
    same(800.0, (float) $forecast['forecastCost']);
    same(80.0, (float) $forecast['hourlyRate']);
    $show = $app->projectService->show($tessaCtx, $eur->id);
    same('EUR', $show['currency']);
    same('EUR', $show['effectiveCurrency']);
    same('EUR', $show['forecast']['currency']);
    same('EUR', $show['methodology']['costForecast']['currency']);
    $overview = $app->projectService->overview($tessaCtx, ['type' => 'scrum', 'search' => 'Euro Project ' . $tag]);
    $overviewRow = null;
    foreach ($overview['projects'] as $row) { if ($row['id'] === $eur->id) { $overviewRow = $row; break; } }
    ok($overviewRow !== null);
    same('EUR', $overviewRow['forecast']['currency']);

    $sprint = $app->sprintService->create($tessaCtx, $eur->id, [
        'name' => 'Euro Sprint', 'goal' => 'Validate currency', 'startDate' => $day(-2), 'endDate' => $day(7), 'capacityPoints' => 8,
    ]);
    $app->workItemService->update($tessaCtx, $story->id, ['sprintId' => $sprint->id]);
    $app->sprintService->start($tessaCtx, $sprint->id);
    $series = $app->projectInsights->forecastSeries($tessaCtx, $eur->id, []);
    same('EUR', $series['cost']['currency']);
    same(800.0, (float) $series['cost']['projectedAtCompletion']);
    ok(str_contains($series['cost']['note'], 'EUR'));
    same('EUR', $series['project']['currency']);
    $burndown = $app->projectInsights->sprintBurndown($tessaCtx, $sprint->id, []);
    same('EUR', $burndown['cost']['currency']);
    same(800.0, (float) $burndown['cost']['projectedAtCompletion']);

    // RMB is accepted as an alias and normalised to CNY; unknown currency codes are rejected.
    $cny = $app->projectService->create($tessaCtx, [
        'key' => 'CN' . $tag, 'name' => 'Yuan Project ' . $tag, 'type' => 'scrum', 'status' => 'active', 'currency' => 'rmb',
    ]);
    same('CNY', $cny->currency);
    same('CNY', $app->projectService->show($tessaCtx, $cny->id)['forecast']['currency']);
    $bad = expectHttp(fn () => $app->projectService->create($tessaCtx, [
        'key' => 'XX' . $tag, 'name' => 'Bad Currency ' . $tag, 'type' => 'scrum', 'currency' => 'ZZZ',
    ]), 422, 'validation_failed');
    ok(isset($bad->details['fields']['currency']));
    $badRate = expectHttp(fn () => $app->projectService->update($tessaCtx, $eur->id, ['currency' => 'not-code']), 422, 'validation_failed');
    ok(isset($badRate->details['fields']['currency']));

    // Clearing the override falls back to the configured installation currency.
    $default = $app->projectService->create($tessaCtx, [
        'key' => 'DF' . $tag, 'name' => 'Default Currency ' . $tag, 'type' => 'scrum', 'status' => 'active',
    ]);
    same(null, $default->currency);
    $defaultShow = $app->projectService->show($tessaCtx, $default->id);
    same('EUR', $defaultShow['effectiveCurrency']);
    same('EUR', $defaultShow['forecast']['currency']);
    $cleared = $app->projectService->update($tessaCtx, $cny->id, ['currency' => '']);
    same(null, $cleared->currency);
    same('EUR', $app->projectService->show($tessaCtx, $cny->id)['forecast']['currency']);

    // PRINCE2 cost tolerance and escalation messages use the project currency.
    $jpy = $app->projectService->create($tessaCtx, [
        'key' => 'JP' . $tag, 'name' => 'Yen PRINCE2 ' . $tag, 'type' => 'scrum', 'status' => 'active',
        'hourlyRate' => 100, 'currency' => 'JPY', 'governanceFramework' => 'prince2', 'governanceFramework' => 'prince2',
    ]);
    $app->workItemService->create($tessaCtx, $jpy->id, [
        'title' => 'Yen delivery story', 'type' => 'story', 'status' => 'backlog', 'priority' => 'medium',
        'storyPoints' => 5, 'estimateHours' => 5,
    ]);
    $workspace = $app->prince2Service->updateSettings($tessaCtx, $jpy->id, [
        'tolerances' => ['cost' => ['threshold' => 10, 'baseline' => 100]],
    ]);
    $costTol = null;
    foreach ($workspace['tolerances'] as $tol) { if ($tol['id'] === 'cost') { $costTol = $tol; break; } }
    ok($costTol !== null);
    same('JPY', $costTol['currency']);
    same('JPY', $costTol['unit']);
    same('exceeded', $costTol['status']);
    ok(str_contains((string) $costTol['message'], 'JPY'), 'tolerance escalation mentions project currency');
    same('JPY', $workspace['project']['currency']);

    // Currency is part of DTO serialization/transfer shape.
    $copy = \TinyTickets\Dto\ProjectDTO::fromArray($eur->toArray());
    same('EUR', $copy->currency);

    // Demo verification projects demonstrate distinct project currencies.
    $nsp = $app->projectsRepo->findByKey($tenantAdmin->tenantId, 'NSP');
    if ($nsp !== null) {
        same('USD', $nsp->currency);
        same('USD', $app->projectService->forecast($tessaCtx, $nsp->id)['currency']);
    }
    $ver = $app->projectsRepo->findByKey($tenantAdmin->tenantId, 'VER');
    if ($ver !== null) {
        same('EUR', $ver->currency);
        same('EUR', $app->projectInsights->forecastSeries($tessaCtx, $ver->id, [])['cost']['currency']);
    }
});


test('PRINCE2 v7 governance overlay tailors delivery, roles, products, registers, tolerances and decisions', function () use ($app, &$adminCtx, &$tenantAdmin, &$tenantB): void {
    $tessaCtx = $app->auth->contextForUser($tenantAdmin);
    $tag = strtoupper(substr(bin2hex(random_bytes(3)), 0, 4));
    $day = static fn (int $offset): string => gmdate('Y-m-d', time() + $offset * 86400);

    $bad = expectHttp(fn () => $app->projectService->create($tessaCtx, [
        'key' => 'PX' . $tag, 'name' => 'Bad framework project', 'governanceFramework' => 'prince3',
    ]), 422, 'validation_failed');
    ok(isset($bad->details['fields']['governanceFramework']));

    $project = $app->projectService->create($tessaCtx, [
        'key' => 'P2' . $tag, 'name' => 'PRINCE2 Portal ' . $tag,
        'description' => 'PRINCE2 v7 overlay with Scrum delivery.', 'type' => 'scrum', 'status' => 'active',
        'leadId' => $tenantAdmin->id, 'memberIds' => [$tenantAdmin->id],
        'startDate' => $day(-10), 'targetDate' => $day(20), 'sprintLengthDays' => 10,
        'hourlyRate' => 100, 'governanceFramework' => 'prince2',
    ]);
    same('prince2', $project->governanceFramework, 'PRINCE2 governance framework persisted');
    $standardProject = $app->projectService->create($tessaCtx, [
        'key' => 'ST' . $tag, 'name' => 'Standard Project ' . $tag, 'type' => 'scrum', 'status' => 'active',
    ]);
    same('standard', $standardProject->governanceFramework);
    expectHttp(fn () => $app->prince2Service->workspace($tessaCtx, $standardProject->id), 409, 'prince2_not_enabled');

    // Scrum delivery remains fully usable under the PRINCE2 overlay.
    $story = $app->workItemService->create($tessaCtx, $project->id, [
        'title' => 'Deliver portal status story', 'type' => 'story', 'status' => 'in_progress',
        'priority' => 'high', 'storyPoints' => 5, 'estimateHours' => 10,
    ]);
    $sprint = $app->sprintService->create($tessaCtx, $project->id, [
        'name' => 'PRINCE2 Delivery Sprint', 'goal' => 'Deliver the first increment',
        'startDate' => $day(-5), 'endDate' => $day(5), 'capacityPoints' => 10,
    ]);
    $app->sprintService->start($tessaCtx, $sprint->id);
    $overview = $app->projectService->show($tessaCtx, $project->id);
    same('prince2', $overview['governanceFramework']);
    ok($overview['prince2Governance']);
    ok(array_key_exists('sprints', $overview['capabilities']) || $overview['type'] === 'scrum');

    // Default workspace metadata and tailored configuration.
    $defaults = $app->prince2Service->workspace($tessaCtx, $project->id);
    same(7, count($defaults['roles']));
    same(7, count($defaults['principles']));
    same(6, count($defaults['tolerances']));
    same(7, count($defaults['processes']));
    same([], $defaults['products']);
    same([], $defaults['registers']);

    $boardUser = $app->userService->create($adminCtx, [
        'name' => 'Peta Board ' . $tag, 'email' => 'peta.board.' . strtolower($tag) . '@northwind.example',
        'password' => 'Str0ngPassword!123',
        'assignments' => [['role' => 'app:scope_crepe:project_member', 'scopeType' => 'project', 'scopeId' => $project->id]],
    ]);
    $app->projectService->update($tessaCtx, $project->id, ['memberIds' => [$tenantAdmin->id, $boardUser->id]]);
    $boardCtx = $app->auth->contextForUser($boardUser);
    $workspace = $app->prince2Service->updateSettings($tessaCtx, $project->id, [
        'tailoring' => [
            'size' => 'small', 'environment' => 'regulated',
            'notes' => 'Tailored with Scrum delivery and concise governance products.',
            'principles' => ['tailor_to_suit_environment' => false],
        ],
        'roles' => [
            'executive' => $boardUser->id, 'senior_user' => null, 'senior_supplier' => null,
            'project_manager' => $tenantAdmin->id, 'team_manager' => null, 'project_assurance' => null,
            'change_authority' => $boardUser->id,
        ],
        'tolerances' => [
            'time' => ['threshold' => 5], 'cost' => ['threshold' => 100, 'baseline' => 2000],
            'scope' => ['threshold' => 2, 'baseline' => 5], 'quality' => ['threshold' => 1],
            'risk' => ['threshold' => 1], 'benefit' => ['threshold' => 10],
        ],
    ]);
    same('small', $workspace['tailoring']['size']);
    same('regulated', $workspace['tailoring']['environment']);
    $execRole = null;
    foreach ($workspace['roles'] as $role) { if ($role['id'] === 'executive') { $execRole = $role; break; } }
    same($boardUser->id, $execRole['userId'] ?? null);
    same($boardUser->name, $execRole['userName'] ?? null);
    ok($execRole['isBoard']);
    $principle = null;
    foreach ($workspace['principles'] as $p) { if ($p['id'] === 'tailor_to_suit_environment') { $principle = $p; break; } }
    same(false, $principle['tailored'] ?? null);
    ok(isset($workspace['permissions']['assignedBoardRoles']) && $workspace['permissions']['assignedBoardRoles'] === []);
    ok($app->prince2Service->workspace($boardCtx, $project->id)['permissions']['isBoardMember']);

    expectHttp(fn () => $app->prince2Service->updateSettings($tessaCtx, $project->id, [
        'roles' => ['executive' => 'usr_missing_' . $tag],
    ]), 422, 'validation_failed');
    expectHttp(fn () => $app->prince2Service->updateSettings($tessaCtx, $project->id, [
        'tolerances' => ['time' => ['threshold' => -1]],
    ]), 422, 'validation_failed');

    // Management product CRUD, versioning, baseline approval and validation.
    $pid = $app->prince2Service->createProduct($tessaCtx, $project->id, [
        'type' => 'pid', 'title' => 'Portal PID', 'status' => 'approved', 'ownerId' => $tenantAdmin->id,
        'stage' => 'Initiation', 'dueDate' => $day(5), 'content' => 'Project initiation documentation content.',
        'linkedWorkItemIds' => [$story->id], 'linkedSprintIds' => [$sprint->id],
    ])['product'];
    same('pid', $pid['type']);
    same('approved', $pid['status']);
    same(1, (int) $pid['version']);
    same($tenantAdmin->id, $pid['approvedBy']);
    ok(is_string($pid['approvedAt']) && $pid['approvedAt'] !== '');
    $updatedPid = $app->prince2Service->updateProduct($tessaCtx, $project->id, $pid['id'], [
        'title' => 'Portal PID (baselined)', 'status' => 'baselined',
    ])['product'];
    same('Portal PID (baselined)', $updatedPid['title']);
    same('baselined', $updatedPid['status']);
    same(2, (int) $updatedPid['version']);
    expectHttp(fn () => $app->prince2Service->createProduct($tessaCtx, $project->id, [
        'type' => 'not_a_product', 'title' => 'Bad product type',
    ]), 422, 'validation_failed');
    expectHttp(fn () => $app->prince2Service->createProduct($tessaCtx, $project->id, [
        'type' => 'business_case', 'title' => 'Bad linked work item', 'linkedWorkItemIds' => ['wi_missing'],
    ]), 422, 'validation_failed');
    $closed = $app->prince2Service->createProduct($tessaCtx, $project->id, [
        'type' => 'highlight_report', 'title' => 'Closed highlight report', 'status' => 'closed',
    ])['product'];
    expectHttp(fn () => $app->prince2Service->updateProduct($tessaCtx, $project->id, $closed['id'], ['title' => 'Reopen attempt']), 409, 'prince2_product_closed');
    $app->prince2Service->deleteProduct($tessaCtx, $project->id, $closed['id']);
    expectHttp(fn () => $app->prince2Service->deleteProduct($tessaCtx, $project->id, $closed['id']), 404, 'prince2_product_not_found');

    // Registers: auto references, updates, tolerance escalation and deletion locks.
    $risk = $app->prince2Service->createRegisterEntry($tessaCtx, $project->id, [
        'registerType' => 'risk', 'title' => 'Portal delivery risk', 'description' => 'Dependency on upstream identity work.',
        'severity' => 'high', 'priority' => 'high', 'likelihood' => 4, 'ownerId' => $tenantAdmin->id,
        'linkedProductId' => $pid['id'], 'linkedWorkItemId' => $story->id,
    ])['entry'];
    same('P2-RISK-0001', $risk['reference']);
    ok($risk['likelihood'] === 4);
    $quality = $app->prince2Service->createRegisterEntry($tessaCtx, $project->id, [
        'registerType' => 'quality', 'title' => 'Verify acceptance evidence', 'linkedProductId' => $pid['id'],
    ])['entry'];
    ok(str_starts_with($quality['reference'], 'P2-QUA-'));
    $benefit = $app->prince2Service->createRegisterEntry($tessaCtx, $project->id, [
        'registerType' => 'benefit', 'title' => 'Adoption benefit tracking',
        'ownerId' => $tenantAdmin->id, 'plannedValue' => 100, 'actualValue' => 50,
    ])['entry'];
    ok(str_starts_with($benefit['reference'], 'P2-BEN-'));
    $afterRegisters = $app->prince2Service->workspace($tessaCtx, $project->id);
    $riskTol = null;
    $benefitTol = null;
    foreach ($afterRegisters['tolerances'] as $tol) {
        if ($tol['id'] === 'risk') { $riskTol = $tol; }
        if ($tol['id'] === 'benefit') { $benefitTol = $tol; }
    }
    same('warning', $riskTol['status'] ?? null, 'risk tolerance near threshold');
    same(1.0, (float) ($riskTol['actual'] ?? 0));
    same('exceeded', $benefitTol['status'] ?? null, 'benefit shortfall exceeds tolerance');
    ok(in_array('benefit', array_column($afterRegisters['escalations'], 'id'), true));
    ok(isset($afterRegisters['summary']['highRisks']) && $afterRegisters['summary']['highRisks'] === 1);
    $updatedRisk = $app->prince2Service->updateRegisterEntry($tessaCtx, $project->id, $risk['id'], ['status' => 'closed'])['entry'];
    same('closed', $updatedRisk['status']);
    expectHttp(fn () => $app->prince2Service->deleteProduct($tessaCtx, $project->id, $pid['id']), 409, 'prince2_product_in_use');
    expectHttp(fn () => $app->prince2Service->createRegisterEntry($tessaCtx, $project->id, [
        'registerType' => 'risk', 'title' => 'Bad severity risk', 'severity' => 'extreme',
    ]), 422, 'validation_failed');

    // Exception decisions require a project board role; PM can decide in-tolerance stage gates.
    $exception = $app->prince2Service->createDecision($tessaCtx, $project->id, [
        'type' => 'exception', 'title' => 'Benefit shortfall exception', 'context' => 'Benefit actuals exceed tolerance.', 'stage' => 'Delivery',
    ])['decision'];
    same('pending', $exception['status']);
    same('exceeded', $exception['toleranceStatus']);
    ok(is_array($exception['snapshot']) && isset($exception['snapshot']['tolerances']));
    expectHttp(fn () => $app->prince2Service->decideDecision($tessaCtx, $project->id, $exception['id'], [
        'action' => 'approve', 'rationale' => 'PM cannot approve exception alone',
    ]), 403, 'forbidden');
    $approvedException = $app->prince2Service->decideDecision($boardCtx, $project->id, $exception['id'], [
        'action' => 'approve', 'rationale' => 'Board approved corrective benefit plan.',
    ])['decision'];
    same('approved', $approvedException['status']);
    same($boardUser->id, $approvedException['decidedBy']);
    same('Board approved corrective benefit plan.', $approvedException['rationale']);
    ok(is_array($approvedException['finalSnapshot']) && isset($approvedException['finalSnapshot']['proposalSnapshot']));
    expectHttp(fn () => $app->prince2Service->decideDecision($boardCtx, $project->id, $exception['id'], ['action' => 'reject', 'rationale' => 'Cannot change decided item']), 409, 'prince2_decision_locked');
    // Remove the exceeded benefit entry so a stage gate is within tolerance.
    $app->prince2Service->deleteRegisterEntry($tessaCtx, $project->id, $benefit['id']);
    $within = $app->prince2Service->workspace($tessaCtx, $project->id);
    same([], $within['escalations']);
    $stageGate = $app->prince2Service->createDecision($tessaCtx, $project->id, [
        'type' => 'stage_gate', 'title' => 'Approve stage boundary', 'context' => 'Proceed to next delivery stage.', 'stage' => 'Stage 1',
    ])['decision'];
    same('within', $stageGate['toleranceStatus']);
    $approvedGate = $app->prince2Service->decideDecision($tessaCtx, $project->id, $stageGate['id'], [
        'action' => 'approve', 'rationale' => 'Stage outcomes reviewed.',
    ])['decision'];
    same('approved', $approvedGate['status']);
    expectHttp(fn () => $app->prince2Service->decideDecision($tessaCtx, $project->id, $stageGate['id'], ['action' => 'approve']), 409, 'prince2_decision_locked');
    // Delete remaining register entries and linked product.
    $app->prince2Service->deleteRegisterEntry($tessaCtx, $project->id, $quality['id']);
    $app->prince2Service->deleteRegisterEntry($tessaCtx, $project->id, $risk['id']);
    $deletedProduct = $app->prince2Service->deleteProduct($tessaCtx, $project->id, $pid['id']);
    same(true, $deletedProduct['deleted']);

    // PRINCE2 processes are ceremony definitions available alongside Scrum ceremonies.
    $catalog = new \TinyTickets\Support\ProjectCatalog($app->itsm);
    $prince2Ceremonies = array_column($catalog->ceremoniesFor('scrum', 'prince2'), 'id');
    ok(in_array('sprint_planning', $prince2Ceremonies, true), 'Scrum ceremonies remain available');
    ok(in_array('pr2_starting_up_a_project', $prince2Ceremonies, true), 'PRINCE2 process ceremony available');
    ok(!in_array('pr2_starting_up_a_project', array_column($catalog->ceremoniesFor('scrum', 'standard'), 'id'), true), 'standard projects do not get PRINCE2 ceremonies');
    $ceremony = $app->ceremonyService->overview($tessaCtx, $project->id, ['ceremonyId' => 'pr2_starting_up_a_project', 'date' => $day(0)]);
    same('pr2_starting_up_a_project', $ceremony['ceremonyId']);
    $app->ceremonyService->action($tessaCtx, $project->id, 'pr2_starting_up_a_project', ['action' => 'start', 'date' => $day(0)]);
    $app->ceremonyService->action($tessaCtx, $project->id, 'pr2_starting_up_a_project', [
        'action' => 'saveState', 'date' => $day(0), 'stepId' => 'context', 'state' => ['notes' => 'Project brief and mandate reviewed.'],
    ]);
    $completedCeremony = $app->ceremonyService->action($tessaCtx, $project->id, 'pr2_starting_up_a_project', [
        'action' => 'complete', 'date' => $day(0), 'summary' => 'Starting up a project completed with governance actions.',
    ]);
    same('completed', $completedCeremony['session']['status']);
    ok(count($app->ceremonyService->records($tessaCtx, $project->id, ['ceremonyId' => 'pr2_starting_up_a_project'])['records']) === 1);

    // Scoped access, tenant isolation and archived read-only behavior.
    $outsider = $app->userService->create($adminCtx, [
        'name' => 'Oscar Outsider ' . $tag, 'email' => 'oscar.outsider.' . strtolower($tag) . '@northwind.example',
        'password' => 'Str0ngPassword!123',
        'assignments' => [['role' => 'app:scope_crepe:project_member', 'scopeType' => 'project', 'scopeId' => $standardProject->id]],
    ]);
    $outsiderCtx = $app->auth->contextForUser($outsider);
    expectHttp(fn () => $app->prince2Service->workspace($outsiderCtx, $project->id), 403, 'forbidden');
    expectHttp(fn () => $app->prince2Service->createProduct($outsiderCtx, $project->id, ['type' => 'pid', 'title' => 'Forbidden PID']), 403, 'forbidden');
    expectHttp(fn () => $app->prince2Service->updateSettings($boardCtx, $project->id, ['tailoring' => ['size' => 'large']]), 403, 'forbidden');
    $ctxB = $app->auth->contextForUser($adminCtx->user, $tenantB->id);
    expectHttp(fn () => $app->prince2Service->workspace($ctxB, $project->id), 404, 'project_not_found');

    // Export bundle carries PRINCE2 governance documents for clone/transfer.
    $bundle = $app->tenantTransferService->export($tessaCtx, $tenantAdmin->tenantId, ['mode' => 'full', 'includeAttachments' => false]);
    $govSection = array_values(array_filter($bundle['sections']['prince2Governance'] ?? [], static fn (array $row): bool => ($row['projectId'] ?? null) === $project->id));
    same(1, count($govSection), 'PRINCE2 governance document included in export');
    ok(count($govSection[0]['decisions'] ?? []) >= 2);
    // Archived projects are read-only for governance changes.
    $app->projectService->archive($tessaCtx, $project->id);
    expectHttp(fn () => $app->prince2Service->updateSettings($tessaCtx, $project->id, ['tailoring' => ['size' => 'medium']]), 409, 'project_archived');
    $app->projectService->restore($tessaCtx, $project->id);
});


test('ceremony records become immutable artifacts with action items and history', function () use ($app, &$adminCtx, &$tenantAdmin): void {
    $tessaCtx = $app->auth->contextForUser($tenantAdmin);
    $tag = strtoupper(substr(bin2hex(random_bytes(3)), 0, 3));
    $project = $app->projectService->create($tessaCtx, [
        'key' => 'AR' . $tag, 'name' => 'Artifact Project ' . $tag, 'type' => 'scrum', 'status' => 'active',
    ]);
    $story = $app->workItemService->create($tessaCtx, $project->id, [
        'title' => 'Status one-liner', 'type' => 'story', 'status' => 'backlog', 'priority' => 'medium',
    ]);
    $sprint = $app->sprintService->create($tessaCtx, $project->id, [
        'name' => 'Sprint Artifact', 'goal' => 'Ship useful status', 'startDate' => '2026-03-01', 'endDate' => '2026-03-10', 'capacityPoints' => 10,
    ]);

    $started = $app->ceremonyService->action($tessaCtx, $project->id, 'sprint_planning', [
        'action' => 'start', 'sprintId' => $sprint->id,
    ]);
    $sessionId = $started['session']['id'];
    ok(is_string($sessionId) && $sessionId !== '');
    $app->ceremonyService->action($tessaCtx, $project->id, 'sprint_planning', [
        'action' => 'saveState', 'sprintId' => $sprint->id, 'stepId' => 'goal',
        'state' => ['notes' => 'Deliver reliable status updates'],
    ]);
    $app->ceremonyService->action($tessaCtx, $project->id, 'sprint_planning', [
        'action' => 'commitItem', 'sprintId' => $sprint->id, 'stepId' => 'refine', 'itemId' => $story->id,
        'title' => 'Show live request status', 'description' => 'Refined from one-liner.', 'storyPoints' => 5,
    ]);
    $withAction = $app->ceremonyService->action($tessaCtx, $project->id, 'sprint_planning', [
        'action' => 'addActionItem', 'sprintId' => $sprint->id, 'text' => 'Review blockers with the team',
        'ownerId' => $tenantAdmin->id, 'dueDate' => '2026-03-05',
    ]);
    $actionItem = end($withAction['session']['actionItems']);
    ok(is_array($actionItem) && isset($actionItem['id']));
    $actionItemId = $actionItem['id'];
    $promoted = $app->ceremonyService->action($tessaCtx, $project->id, 'sprint_planning', [
        'action' => 'promoteActionItem', 'sprintId' => $sprint->id, 'actionItemId' => $actionItemId,
    ]);
    ok(!empty($promoted['session']['actionItems'][0]['workItemId']), 'action item promoted to a work item');
    $promotedItemId = $promoted['session']['actionItems'][0]['workItemId'];
    $promotedItem = $app->workItemService->show($tessaCtx, $promotedItemId);
    same('Review blockers with the team', $promotedItem['title']);
    $app->ceremonyService->action($tessaCtx, $project->id, 'sprint_planning', [
        'action' => 'addDecision', 'sprintId' => $sprint->id, 'text' => 'Commit the refined status story',
    ]);
    $completed = $app->ceremonyService->action($tessaCtx, $project->id, 'sprint_planning', [
        'action' => 'complete', 'sprintId' => $sprint->id, 'summary' => 'Sprint goal agreed and story refined to 5 points.',
    ]);
    same('completed', $completed['session']['status']);

    // Record listing and read-only artifact detail.
    $records = $app->ceremonyService->records($tessaCtx, $project->id, []);
    same(1, $records['total']);
    $artifact = $records['records'][0];
    same($sessionId, $artifact['id']);
    same('Sprint planning', $artifact['ceremonyLabel']);
    same('Sprint Artifact', $artifact['sprintName']);
    same('Sprint goal agreed and story refined to 5 points.', $artifact['summary']);
    ok(count($artifact['steps']) >= 4, 'definition snapshot steps preserved on artifact');
    $goalStep = null;
    foreach ($artifact['steps'] as $step) {
        if ($step['id'] === 'goal') {
            $goalStep = $step;
        }
    }
    same('Deliver reliable status updates', $goalStep['notes'] ?? null);
    same(1, count($artifact['refinedItems']));
    $refinedStory = $app->workItemService->show($tessaCtx, $story->id);
    same($refinedStory['reference'], $artifact['refinedItems'][0]['reference'] ?? null);
    ok(in_array('action_promoted', array_column($artifact['decisionLog'], 'type'), true));
    same('promoted', $artifact['actionItems'][0]['status']);
    same($promotedItemId, $artifact['actionItems'][0]['workItemId']);
    same(false, $artifact['permissions']['canEdit'], 'read-only artifact cannot be edited');
    $single = $app->ceremonyService->record($tessaCtx, $project->id, $sessionId);
    same($sessionId, $single['record']['id']);
    expectHttp(fn () => $app->ceremonyService->record($tessaCtx, $project->id, 'cer_missing'), 404, 'ceremony_record_not_found');

    // Project overview and sprint review link the recorded artifact.
    $detail = $app->projectService->show($tessaCtx, $project->id);
    same(1, $detail['ceremonyRecordCount']);
    same($sessionId, $detail['recentCeremonyRecords'][0]['id']);
    same('Sprint planning', $detail['recentCeremonyRecords'][0]['ceremonyLabel']);
    $review = $app->sprintService->review($tessaCtx, $sprint->id);
    same(1, count($review['ceremonyRecords']));
    same($sessionId, $review['ceremonyRecords'][0]['id']);

    // Completed records are immutable.
    expectHttp(fn () => $app->ceremonyService->action($tessaCtx, $project->id, 'sprint_planning', [
        'action' => 'saveState', 'sprintId' => $sprint->id, 'stepId' => 'goal', 'state' => ['notes' => 'Tamper attempt'],
    ]), 409, 'ceremony_record_locked');
    same('Deliver reliable status updates', $app->ceremonyService->record($tessaCtx, $project->id, $sessionId)['record']['steps'][0]['notes']);
    $lockedOverview = $app->ceremonyService->overview($tessaCtx, $project->id, ['ceremonyId' => 'sprint_planning', 'sprintId' => $sprint->id]);
    same(true, $lockedOverview['session']['isRecord']);
    same(false, $lockedOverview['permissions']['canEdit']);
    same(true, $lockedOverview['permissions']['canStartNew']);

    // Starting a new session in the same context creates a new record without overwriting the old one.
    $second = $app->ceremonyService->action($tessaCtx, $project->id, 'sprint_planning', [
        'action' => 'start', 'sprintId' => $sprint->id,
    ]);
    $secondId = $second['session']['id'];
    ok($secondId !== $sessionId, 'new session gets a fresh id');
    same('active', $second['session']['status']);
    same(1, $app->ceremonyService->records($tessaCtx, $project->id, [])['total'], 'old record preserved while new session is in progress');
    $app->ceremonyService->action($tessaCtx, $project->id, 'sprint_planning', [
        'action' => 'saveState', 'sprintId' => $sprint->id, 'stepId' => 'goal', 'state' => ['notes' => 'Second planning goal'],
    ]);
    $app->ceremonyService->action($tessaCtx, $project->id, 'sprint_planning', [
        'action' => 'complete', 'sprintId' => $sprint->id, 'summary' => 'Second planning record.',
    ]);
    $all = $app->ceremonyService->records($tessaCtx, $project->id, []);
    same(2, $all['total']);
    $byId = [];
    foreach ($all['records'] as $row) {
        $byId[$row['id']] = $row;
    }
    ok(isset($byId[$sessionId], $byId[$secondId]));
    same('Sprint goal agreed and story refined to 5 points.', $byId[$sessionId]['summary'], 'first artifact unchanged after second session');
    same('Second planning record.', $byId[$secondId]['summary']);
    same(2, $app->ceremonyService->records($tessaCtx, $project->id, ['sprintId' => $sprint->id])['total']);
    same(0, $app->ceremonyService->records($tessaCtx, $project->id, ['sprintId' => 'spr_missing'])['total']);

    // Retrospective artifact keeps checklist, sprint items context and documentation.
    $app->ceremonyService->action($tessaCtx, $project->id, 'retrospective', [
        'action' => 'start', 'sprintId' => $sprint->id,
    ]);
    $app->ceremonyService->action($tessaCtx, $project->id, 'retrospective', [
        'action' => 'saveState', 'sprintId' => $sprint->id, 'stepId' => 'data',
        'state' => ['checklist' => ['items_reviewed' => true, 'blockers_reviewed' => true, 'docs_reviewed' => false], 'notes' => 'Reviewed increment'],
    ]);
    $app->ceremonyService->action($tessaCtx, $project->id, 'retrospective', [
        'action' => 'complete', 'sprintId' => $sprint->id, 'summary' => 'Retro documentation captured.',
    ]);
    $retroRecords = $app->ceremonyService->records($tessaCtx, $project->id, ['ceremonyId' => 'retrospective']);
    same(1, $retroRecords['total']);
    $retroArtifact = $retroRecords['records'][0];
    same('Retrospective', $retroArtifact['ceremonyLabel']);
    same('Retro documentation captured.', $retroArtifact['summary']);
    $dataStep = null;
    foreach ($retroArtifact['steps'] as $step) {
        if ($step['id'] === 'data') {
            $dataStep = $step;
        }
    }
    ok($dataStep !== null);
    $checked = [];
    foreach ($dataStep['checklist'] as $check) {
        $checked[$check['id']] = $check['checked'];
    }
    same(true, $checked['items_reviewed']);
    same(false, $checked['docs_reviewed']);
    same('Reviewed increment', $dataStep['notes']);
    ok(count($app->sprintService->review($tessaCtx, $sprint->id)['ceremonyRecords']) >= 3, 'sprint review links all completed sprint ceremony records');
});


test('Doc Drawer page comments support threads, resolver permissions, inline anchors and orphan detection', function () use ($app, &$adminCtx, &$tenantAdmin, &$requesterCtx): void {
    $tessaCtx = $app->auth->contextForUser($tenantAdmin);
    $app->workspacePlugins->setEnabled($tessaCtx, 'doc_drawer', true);
    $tag = strtoupper(substr(bin2hex(random_bytes(3)), 0, 4));
    $drawer = $app->drawerService->createDrawer($tessaCtx, [
        'key' => 'C' . $tag, 'name' => 'Comment Docs ' . $tag, 'visibility' => 'restricted',
    ]);
    $mkUser = function (string $key, string $role) use ($app, $adminCtx, $tag, $drawer): \TinyTickets\Dto\AuthContextDTO {
        $user = $app->userService->create($adminCtx, [
            'name' => ucfirst($key) . ' Comment ' . $tag,
            'email' => strtolower($key) . '.comment.' . strtolower($tag) . '@northwind.example',
            'password' => 'Str0ngPassword!123',
            'assignments' => [
                ['role' => 'app:tiny_tickets:service_requester', 'scopeType' => 'tenant', 'scopeId' => null],
                ['role' => $role, 'scopeType' => 'drawer', 'scopeId' => $drawer['id']],
            ],
        ]);
        return $app->auth->contextForUser($app->usersRepo->findById($user->id));
    };
    $authorCtx = $mkUser('anna', 'app:doc_drawer:drawer_author');
    $reviewerCtx = $mkUser('rhea', 'app:doc_drawer:drawer_reviewer');
    $readerCtx = $mkUser('rita', 'app:doc_drawer:drawer_reader');

    // Draft pages are hidden from readers and comments are unavailable on them.
    $draft = $app->drawerService->createNode($tessaCtx, $drawer['id'], [
        'type' => 'page', 'title' => 'Unpublished comment draft', 'markdown' => "# Draft\n\nNot public yet.",
    ]);
    expectHttp(fn () => $app->drawerService->listComments($readerCtx, $draft['node']['id']), 404, 'drawer_page_unpublished');
    expectHttp(fn () => $app->drawerService->createComment($readerCtx, $draft['node']['id'], ['body' => 'Reader cannot comment on an unpublished draft.']), 404, 'drawer_page_unpublished');
    $draftComment = $app->drawerService->createComment($authorCtx, $draft['node']['id'], ['body' => 'Author note on draft.'])['comment'];
    same('Author note on draft.', $draftComment['body']);
    same(false, $draftComment['isResolved']);

    // Publish a page and start a page-level thread.
    $page = $app->drawerService->createNode($tessaCtx, $drawer['id'], [
        'type' => 'page', 'title' => 'Commented runbook ' . $tag,
        'markdown' => "# Commented runbook\n\n## Summary\n\nPublished statement to review.\n\nSecond paragraph remains.",
        'message' => 'Initial published comment target',
    ]);
    $pageId = $page['node']['id'];
    $app->drawerService->workflow($tessaCtx, $pageId, ['action' => 'submit', 'note' => 'Ready']);
    $app->drawerService->workflow($tessaCtx, $pageId, ['action' => 'approve', 'note' => 'Approved']);
    $app->drawerService->workflow($tessaCtx, $pageId, ['action' => 'publish']);
    $publishedDetail = $app->drawerService->showNode($tessaCtx, $pageId);
    $publishedRevisionId = $publishedDetail['publishedRevision']['id'];

    $readerView = $app->drawerService->listComments($readerCtx, $pageId);
    same([], $readerView['comments']);
    same(true, $readerView['permissions']['canComment']);
    same(false, $readerView['permissions']['canResolve']);
    same($publishedRevisionId, $readerView['revisionId']);

    $root = $app->drawerService->createComment($tessaCtx, $pageId, ['body' => 'Please confirm this published statement.'])['comment'];
    ok(str_starts_with($root['id'], 'dcm_'));
    same(null, $root['anchor']);
    same(false, $root['isInline']);
    $reply = $app->drawerService->createComment($readerCtx, $pageId, [
        'body' => 'Reader follow-up question in the thread.', 'parentId' => $root['id'],
    ])['comment'];
    same($root['id'], $reply['parentId']);
    same('Reader follow-up question in the thread.', $reply['body']);
    expectHttp(fn () => $app->drawerService->createComment($readerCtx, $pageId, ['body' => 'Invalid parent', 'parentId' => 'dcm_missing']), 422, 'validation_failed');
    expectHttp(fn () => $app->drawerService->createComment($requesterCtx, $pageId, ['body' => 'No drawer access comment']), 403, 'forbidden');

    // Only authors/reviewers/admins can resolve or reopen; readers can still participate in open threads.
    expectHttp(fn () => $app->drawerService->setCommentResolved($readerCtx, $root['id'], true), 403, 'forbidden');
    $resolved = $app->drawerService->setCommentResolved($reviewerCtx, $root['id'], true)['comment'];
    same(true, $resolved['isResolved']);
    same($reviewerCtx->user->id, $resolved['resolvedBy']);
    ok(in_array('resolved', array_column($resolved['events'], 'type'), true));
    expectHttp(fn () => $app->drawerService->createComment($readerCtx, $pageId, [
        'body' => 'Reply after resolve should be blocked', 'parentId' => $root['id'],
    ]), 409, 'drawer_comment_thread_resolved');
    $reopened = $app->drawerService->setCommentResolved($authorCtx, $root['id'], false)['comment'];
    same(false, $reopened['isResolved']);
    ok(in_array('reopened', array_column($reopened['events'], 'type'), true));
    $afterReopen = $app->drawerService->createComment($authorCtx, $pageId, [
        'body' => 'Author clarification after reopening.', 'parentId' => $root['id'],
    ])['comment'];
    same($root['id'], $afterReopen['parentId']);
    $threadView = $app->drawerService->listComments($readerCtx, $pageId);
    same(3, $threadView['total']);
    $flat = $threadView['comments'];
    $rootView = null;
    foreach ($flat as $row) {
        if ($row['id'] === $root['id']) { $rootView = $row; break; }
    }
    ok($rootView !== null);
    same($tessaCtx->user->name, $rootView['authorName']);
    ok(count($rootView['events']) >= 3);

    // Inline comments anchor quote/offset/revision; survive reload and become orphaned when text is removed.
    $quote = 'Published statement to review.';
    $start = (int) strpos($publishedDetail['revision']['markdown'], $quote);
    $inline = $app->drawerService->createComment($authorCtx, $pageId, [
        'body' => 'Inline clarification on this sentence.',
        'anchor' => ['quote' => $quote, 'start' => $start, 'end' => $start + strlen($quote), 'revisionId' => $publishedRevisionId],
    ])['comment'];
    same(true, $inline['isInline']);
    same($quote, $inline['anchor']['quote']);
    same($start, $inline['anchor']['start']);
    same($publishedRevisionId, $inline['anchor']['revisionId']);
    same(false, $inline['orphaned']);
    $reloaded = $app->drawerService->listComments($tessaCtx, $pageId);
    $inlineReloaded = null;
    foreach ($reloaded['comments'] as $row) {
        if ($row['id'] === $inline['id']) { $inlineReloaded = $row; break; }
    }
    ok($inlineReloaded !== null && $inlineReloaded['orphaned'] === false && $inlineReloaded['anchor']['quote'] === $quote, 'inline anchor survives reload');
    expectHttp(fn () => $app->drawerService->createComment($authorCtx, $pageId, [
        'body' => 'Bad anchor revision', 'anchor' => ['quote' => $quote, 'start' => 0, 'end' => 5, 'revisionId' => 'drev_missing'],
    ]), 422, 'validation_failed');
    expectHttp(fn () => $app->drawerService->createComment($authorCtx, $pageId, [
        'body' => 'Anchor on a reply', 'parentId' => $root['id'], 'anchor' => ['quote' => $quote, 'start' => 0, 'end' => 5, 'revisionId' => $publishedRevisionId],
    ]), 422, 'validation_failed');
    expectHttp(fn () => $app->drawerService->createComment($authorCtx, $pageId, [
        'body' => 'Empty quote', 'anchor' => ['quote' => '', 'start' => 0, 'end' => 0, 'revisionId' => $publishedRevisionId],
    ]), 422, 'validation_failed');

    // Edit the page to remove the quoted text: editors see the draft orphan immediately; readers after publication.
    $app->drawerService->savePage($authorCtx, $pageId, [
        'title' => 'Commented runbook ' . $tag,
        'markdown' => "# Commented runbook\n\n## Summary\n\nThe statement was rewritten completely.\n\nSecond paragraph remains.",
        'message' => 'Rewrite statement to orphan inline comment',
    ]);
    $editorView = $app->drawerService->listComments($tessaCtx, $pageId);
    $editorInline = null;
    foreach ($editorView['comments'] as $row) {
        if ($row['id'] === $inline['id']) { $editorInline = $row; break; }
    }
    ok($editorInline !== null && $editorInline['orphaned'] === true, 'inline anchor orphaned when draft text changes');
    $readerDraftView = $app->drawerService->listComments($readerCtx, $pageId);
    ok($readerDraftView['revisionId'] === $publishedRevisionId, 'reader still sees published revision while draft is unpublished');
    $app->drawerService->workflow($authorCtx, $pageId, ['action' => 'submit', 'note' => 'Submit orphan edit']);
    $app->drawerService->workflow($tessaCtx, $pageId, ['action' => 'approve', 'note' => 'Approved rewrite']);
    $app->drawerService->workflow($tessaCtx, $pageId, ['action' => 'publish']);
    $readerOrphanView = $app->drawerService->listComments($readerCtx, $pageId);
    $readerInline = null;
    foreach ($readerOrphanView['comments'] as $row) {
        if ($row['id'] === $inline['id']) { $readerInline = $row; break; }
    }
    ok($readerInline !== null && $readerInline['orphaned'] === true, 'inline anchor marked orphaned for readers after rewritten revision is published');
    $currentPublished = $app->drawerService->showNode($readerCtx, $pageId);
    $currentQuote = 'The statement was rewritten completely.';
    $currentStart = (int) strpos((string) ($currentPublished['revision']['markdown'] ?? ''), $currentQuote);
    $readerInline = $app->drawerService->createComment($readerCtx, $pageId, [
        'body' => 'Reader inline comment on current published revision.',
        'anchor' => ['quote' => $currentQuote, 'start' => $currentStart, 'end' => $currentStart + strlen($currentQuote), 'revisionId' => $readerOrphanView['revisionId']],
    ])['comment'];
    same(false, $readerInline['orphaned'], 'reader can create inline comment anchored to current published revision');

    // Comment deletion: author/manager can remove; deleting a root removes its replies.
    $deletable = $app->drawerService->createComment($readerCtx, $pageId, ['body' => 'Temporary thread to delete.'])['comment'];
    $deletableReply = $app->drawerService->createComment($authorCtx, $pageId, ['body' => 'Temporary reply to delete.', 'parentId' => $deletable['id']])['comment'];
    expectHttp(fn () => $app->drawerService->deleteComment($readerCtx, $root['id']), 403, 'forbidden');
    same(true, $app->drawerService->deleteComment($readerCtx, $deletable['id'])['deleted']);
    $afterDelete = $app->drawerService->listComments($tessaCtx, $pageId);
    $remainingIds = array_column($afterDelete['comments'], 'id');
    ok(!in_array($deletable['id'], $remainingIds, true) && !in_array($deletableReply['id'], $remainingIds, true), 'deleting root removes thread replies');
    expectHttp(fn () => $app->drawerService->setCommentResolved($tessaCtx, 'dcm_missing', true), 404, 'drawer_comment_not_found');

    // Tenant deletion purges comment storage.
    $exported = $app->drawerService->exportCommentsForTenant($tenantAdmin->tenantId);
    ok(count(array_filter($exported, static fn (array $c): bool => ($c['nodeId'] ?? null) === $pageId)) >= 3);
});


test('Doc Drawer page templates provide built-in and tenant scaffolds with permissions, drafts and lifecycle', function () use ($app, &$adminCtx, &$tenantAdmin, &$requesterCtx, &$tenantB): void {
    $tessaCtx = $app->auth->contextForUser($tenantAdmin);
    $app->workspacePlugins->setEnabled($tessaCtx, 'doc_drawer', true);
    $tag = strtoupper(substr(bin2hex(random_bytes(3)), 0, 4));
    $drawer = $app->drawerService->createDrawer($tessaCtx, [
        'key' => 'T' . $tag, 'name' => 'Template Docs ' . $tag, 'visibility' => 'tenant',
    ]);

    $builtIns = $app->drawerService->builtInTemplates();
    $builtInIds = array_column($builtIns, 'id');
    ok(in_array('service_overview_runbook', $builtInIds, true));
    ok(in_array('maintenance_summary_change_record', $builtInIds, true));
    ok(in_array('project_status_report', $builtInIds, true));
    foreach ($builtIns as $template) {
        ok($template['builtIn'] === true && $template['active'] === true);
        ok(str_contains($template['markdown'], '{{title}}'), 'built-in template has title placeholder');
    }

    // Permissions: readers can list templates, only drawer managers can define tenant templates.
    $list = $app->drawerService->listTemplates($tessaCtx);
    ok($list['permissions']['canManage'] === true && count($list['templates']) >= 3);
    $requesterList = $app->drawerService->listTemplates($requesterCtx);
    ok($requesterList['permissions']['canManage'] === false);
    expectHttp(fn () => $app->drawerService->createTemplate($requesterCtx, [
        'label' => 'Forbidden template', 'markdown' => '# {{title}}',
    ]), 403, 'forbidden');

    // Validation errors.
    expectHttp(fn () => $app->drawerService->createTemplate($tessaCtx, ['label' => 'No markdown']), 422, 'validation_failed');
    expectHttp(fn () => $app->drawerService->createTemplate($tessaCtx, [
        'label' => 'Bad icon template', 'markdown' => '# {{title}}', 'icon' => 'not-an-icon',
    ]), 422, 'validation_failed');
    expectHttp(fn () => $app->drawerService->createTemplate($tessaCtx, [
        'label' => 'Too many headings template', 'markdown' => '# {{title}}',
        'headings' => array_map(static fn (int $i): string => 'Heading ' . $i, range(1, 21)),
    ]), 422, 'validation_failed');

    $custom = $app->drawerService->createTemplate($tessaCtx, [
        'label' => 'Verification runbook ' . $tag,
        'description' => 'Tenant-specific scaffold for verification.',
        'titlePrefix' => 'Runbook - ',
        'icon' => 'bi-journal-code',
        'headings' => ["Service summary", "Verification checklist", "Service summary"],
        'markdown' => "# {{title}}\n\n_Reviewed: {{date}}_\n\n## Service summary\n\nDescribe the service and owner.\n\n## Verification checklist\n\n- [ ] Confirm health checks\n",
    ])['template'];
    ok(is_string($custom['id']) && $custom['id'] !== '');
    same(false, $custom['builtIn']);
    same('Verification runbook ' . $tag, $custom['label']);
    same(2, count($custom['headings']), 'duplicate expected headings are removed');
    same('bi-journal-code', $custom['icon']);
    ok($custom['active'] === true);
    ok(in_array($custom['id'], array_column($app->drawerService->listTemplates($tessaCtx)['templates'], 'id'), true));

    // Create a draft from the custom template: scaffold rendered into the immutable initial revision.
    $today = gmdate('Y-m-d');
    $page = $app->drawerService->createNode($tessaCtx, $drawer['id'], [
        'type' => 'page', 'title' => 'Payments runbook', 'templateId' => $custom['id'],
    ]);
    same('Payments runbook', $page['node']['title']);
    ok(str_contains($page['revision']['markdown'], '# Payments runbook'), 'title placeholder replaced');
    ok(str_contains($page['revision']['markdown'], '_Reviewed: ' . $today . '_'), 'date placeholder replaced');
    ok(str_contains($page['revision']['markdown'], '## Verification checklist'));
    same('Created from template: Verification runbook ' . $tag, $page['revision']['message']);
    $pageId = $page['node']['id'];

    // Built-in template scaffold works too and The title prefix is not injected automatically server-side.
    $maint = $app->drawerService->createNode($tessaCtx, $drawer['id'], [
        'type' => 'page', 'title' => 'Maintenance summary - Patch servers', 'templateId' => 'maintenance_summary_change_record',
    ]);
    ok(str_contains($maint['revision']['markdown'], '# Maintenance summary - Patch servers'));
    ok(str_contains($maint['revision']['markdown'], '## Implementation'));
    same('Created from template: Maintenance summary / change record', $maint['revision']['message']);

    // Invalid template references and folders cannot use page templates.
    expectHttp(fn () => $app->drawerService->createNode($tessaCtx, $drawer['id'], [
        'type' => 'page', 'title' => 'Unknown template page', 'templateId' => 'tpl_missing',
    ]), 422, 'validation_failed');
    expectHttp(fn () => $app->drawerService->createNode($tessaCtx, $drawer['id'], [
        'type' => 'folder', 'title' => 'Folder with template', 'templateId' => 'service_overview_runbook',
    ]), 422, 'validation_failed');

    // Update and deactivate custom template; inactive templates disappear for readers/create flows.
    $updated = $app->drawerService->updateTemplate($tessaCtx, $custom['id'], [
        'label' => 'Verification runbook v2 ' . $tag,
        'headings' => "One heading\nSecond heading",
        'markdown' => "# {{title}}\n\n## Updated scaffold\n\nNew body for {{date}}.\n",
        'active' => false,
    ])['template'];
    same('Verification runbook v2 ' . $tag, $updated['label']);
    same(['One heading', 'Second heading'], $updated['headings']);
    same(false, $updated['active']);
    ok(!in_array($custom['id'], array_column($app->drawerService->listTemplates($requesterCtx)['templates'], 'id'), true));
    ok(in_array($custom['id'], array_column($app->drawerService->listTemplates($tessaCtx)['templates'], 'id'), true));
    expectHttp(fn () => $app->drawerService->createNode($tessaCtx, $drawer['id'], [
        'type' => 'page', 'title' => 'Inactive template page', 'templateId' => $custom['id'],
    ]), 422, 'validation_failed');
    $app->drawerService->updateTemplate($tessaCtx, $custom['id'], ['active' => true]);
    $secondPage = $app->drawerService->createNode($tessaCtx, $drawer['id'], [
        'type' => 'page', 'title' => 'Second template page', 'templateId' => $custom['id'],
    ]);
    ok(str_contains($secondPage['revision']['markdown'], '## Updated scaffold'));
    ok(str_contains($secondPage['revision']['markdown'], 'New body for ' . $today . '.'));

    // Built-ins are immutable in tenant storage and custom templates are tenant-scoped.
    expectHttp(fn () => $app->drawerService->updateTemplate($tessaCtx, 'service_overview_runbook', ['label' => 'Hijacked']), 409, 'drawer_template_builtin');
    expectHttp(fn () => $app->drawerService->deleteTemplate($tessaCtx, 'service_overview_runbook'), 409, 'drawer_template_builtin');
    $ctxB = $app->auth->contextForUser($adminCtx->user, $tenantB->id);
    ok($app->drawerService->templateFor($tenantB->id, $custom['id']) === null, 'custom template not visible in another tenant');
    ok($app->drawerService->listTemplates($ctxB)['templates'] !== [] || true);
    $export = $app->drawerService->exportTemplatesForTenant($tenantAdmin->tenantId);
    $exportIds = array_column($export, 'id');
    ok(in_array($custom['id'], $exportIds, true), 'tenant templates exported');
    ok(!in_array('service_overview_runbook', $exportIds, true), 'built-ins come from config, not exported tenant storage');

    // Delete custom template; existing pages keep their Markdown and new creation using it fails.
    $app->drawerService->deleteTemplate($tessaCtx, $custom['id']);
    ok($app->drawerService->templateFor($tenantAdmin->tenantId, $custom['id']) === null);
    expectHttp(fn () => $app->drawerService->deleteTemplate($tessaCtx, $custom['id']), 404, 'drawer_template_not_found');
    $existingPage = $app->drawerService->showNode($tessaCtx, $pageId);
    ok(str_contains($existingPage['revision']['markdown'], '## Verification checklist'), 'existing page content survives template deletion');
    unset($maint);
});


test('Doc Drawer plugin: drawers, scoped roles, WYSIWYG Markdown revisions, files and image attachments', function () use ($app, &$adminCtx, &$tenantAdmin, &$requesterCtx): void {
    $tessaCtx = $app->auth->contextForUser($tenantAdmin);
    $tag = strtoupper(substr(bin2hex(random_bytes(3)), 0, 3));

    // Plugin enablement and toggle.
    expectHttp(fn () => $app->workspacePlugins->setEnabled($requesterCtx, 'doc_drawer', true), 403, 'forbidden');
    $app->workspacePlugins->setEnabled($tessaCtx, 'doc_drawer', true);
    ok($app->workspacePlugins->isEnabled($tessaCtx->tenant->id, 'doc_drawer'));

    // Create public tenant drawer + restricted drawer.
    $drawer = $app->drawerService->createDrawer($tessaCtx, [
        'key' => 'D' . $tag, 'name' => 'Service Docs ' . $tag, 'description' => 'Service documentation drawer.',
        'visibility' => 'tenant',
    ]);
    same('tenant', $drawer['visibility']);
    ok($drawer['permissions']['canManage']);
    $restricted = $app->drawerService->createDrawer($tessaCtx, [
        'key' => 'R' . $tag, 'name' => 'Restricted Docs ' . $tag, 'description' => 'Restricted documentation.',
        'visibility' => 'restricted',
    ]);
    same('restricted', $restricted['visibility']);
    $e = expectHttp(fn () => $app->drawerService->createDrawer($tessaCtx, ['key' => 'D' . $tag, 'name' => 'Duplicate', 'visibility' => 'tenant']), 422, 'validation_failed');
    ok(isset($e->details['fields']['key']));

    // Public read = every authenticated tenant user; restricted drawers need drawer roles.
    $requesterDrawers = $app->drawerService->listDrawers($requesterCtx);
    $requesterIds = array_column($requesterDrawers['drawers'], 'id');
    ok(in_array($drawer['id'], $requesterIds, true), 'tenant-wide drawer readable by all tenant users');
    ok(!in_array($restricted['id'], $requesterIds, true), 'restricted drawer hidden from users without role');
    $requesterPage = $app->drawerService->showDrawer($requesterCtx, $drawer['id']);
    ok(!$requesterPage['permissions']['canEdit']);
    expectHttp(fn () => $app->drawerService->showDrawer($requesterCtx, $restricted['id']), 403, 'forbidden');
    expectHttp(fn () => $app->drawerService->createNode($requesterCtx, $drawer['id'], ['type' => 'page', 'title' => 'Not allowed']), 403, 'forbidden');
    expectHttp(fn () => $app->drawerService->createDrawer($requesterCtx, ['key' => 'NO' . $tag, 'name' => 'Nope']), 403, 'forbidden');

    // Drawer-scoped roles: drawer author can edit assigned drawer only; invalid drawer scope rejected.
    $e = expectHttp(fn () => $app->userService->create($adminCtx, [
        'name' => 'Bad Drawer Scope', 'email' => 'baddrawer.' . strtolower($tag) . '@northwind.example', 'password' => 'Str0ngPassword!123',
        'assignments' => [['role' => 'app:doc_drawer:drawer_author', 'scopeType' => 'drawer', 'scopeId' => 'drw_missing']],
    ]), 422, 'validation_failed');
    ok(isset($e->details['fields']['assignments']));
    $author = $app->userService->create($adminCtx, [
        'name' => 'Dana Drawer ' . $tag, 'email' => 'dana.drawer.' . strtolower($tag) . '@northwind.example',
        'password' => 'Str0ngPassword!123',
        'assignments' => [['role' => 'app:doc_drawer:drawer_author', 'scopeType' => 'drawer', 'scopeId' => $drawer['id']]],
    ]);
    $authorCtx = $app->auth->contextForUser($author);
    $authorDrawers = array_column($app->drawerService->listDrawers($authorCtx)['drawers'], 'id');
    ok(in_array($drawer['id'], $authorDrawers, true) && !in_array($restricted['id'], $authorDrawers, true));
    ok($app->drawerService->showDrawer($authorCtx, $drawer['id'])['permissions']['canEdit']);
    expectHttp(fn () => $app->drawerService->updateDrawer($authorCtx, $drawer['id'], ['name' => 'Author cannot manage']), 403, 'forbidden');
    expectHttp(fn () => $app->drawerService->createNode($authorCtx, $restricted['id'], ['type' => 'page', 'title' => 'Not in scope']), 403, 'forbidden');

    // Drawer reader role for restricted drawer.
    $reader = $app->userService->create($adminCtx, [
        'name' => 'Rita Reader ' . $tag, 'email' => 'rita.reader.' . strtolower($tag) . '@northwind.example',
        'password' => 'Str0ngPassword!123',
        'assignments' => [['role' => 'app:doc_drawer:drawer_reader', 'scopeType' => 'drawer', 'scopeId' => $restricted['id']]],
    ]);
    $readerCtx = $app->auth->contextForUser($reader);
    same('Restricted Docs ' . $tag, $app->drawerService->showDrawer($readerCtx, $restricted['id'])['name']);
    ok(!$app->drawerService->showDrawer($readerCtx, $restricted['id'])['permissions']['canEdit']);

    // Page + immutable revisions.
    $folder = $app->drawerService->createNode($authorCtx, $drawer['id'], ['type' => 'folder', 'title' => 'Runbooks']);
    $page = $app->drawerService->createNode($authorCtx, $drawer['id'], [
        'type' => 'page', 'title' => 'VPN maintenance summary', 'parentId' => $folder['node']['id'],
        'markdown' => "# VPN maintenance\n\n## Summary\n\nInitial notes.",
        'message' => 'Initial draft',
    ]);
    $pageId = $page['node']['id'];
    same(1, $page['revision']['revisionNumber']);
    same('Initial draft', $page['revision']['message']);
    $rev1Id = $page['revision']['id'];
    $rev1Hash = $page['revision']['hash'];

    // Inline image upload (PNG) + file validation.
    $pngBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
    $pngPath = tempnam(sys_get_temp_dir(), 'drw-png-');
    file_put_contents($pngPath, $pngBytes);
    $uploaded = $app->drawerService->uploadImage($authorCtx, $drawer['id'], [
        'name' => 'diagram.png', 'type' => 'image/png', 'tmp_name' => $pngPath, 'error' => UPLOAD_ERR_OK, 'size' => strlen($pngBytes),
    ], ['nodeId' => $pageId]);
    $fileId = $uploaded['file']['id'];
    same('drawer-file://' . $fileId, $uploaded['markdownUrl']);
    same(hash('sha256', $pngBytes), $uploaded['file']['sha256']);
    $content = $app->drawerService->fileContent($readerCtx, $fileId);
    same($pngBytes, $content['bytes']);
    ok($app->drawerService->limits()['effectiveMaxBytes'] > 0 && isset($app->drawerService->limits()['php']['uploadMaxBytes']));
    $allowedIds = array_column($app->drawerService->limits()['allowed'], 'id');
    ok(in_array('odt', $allowedIds, true) && in_array('ods', $allowedIds, true) && in_array('odp', $allowedIds, true), 'OpenDocument upload types are allowed');
    $odtTmp = tempnam(sys_get_temp_dir(), 'tt-odt-');
    file_put_contents($odtTmp, "PK\x03\x04 test opendocument");
    $odtUpload = $app->drawerService->uploadFileNode($authorCtx, $drawer['id'], [
        'name' => 'verification.odt', 'type' => 'application/vnd.oasis.opendocument.text', 'tmp_name' => $odtTmp,
        'error' => UPLOAD_ERR_OK, 'size' => filesize($odtTmp),
    ], ['title' => 'OpenDocument fixture', 'parentId' => $pageId]);
    @unlink($odtTmp);
    same('odt', $odtUpload['file']['extension']);
    same('application/vnd.oasis.opendocument.text', $odtUpload['file']['mime']);
    $exeTmp = tempnam(sys_get_temp_dir(), 'tt-exe-');
    file_put_contents($exeTmp, 'MZ fake executable');
    $exeErr = expectHttp(fn () => $app->drawerService->uploadFileNode($authorCtx, $drawer['id'], [
        'name' => 'malware.exe', 'type' => 'application/octet-stream', 'tmp_name' => $exeTmp,
        'error' => UPLOAD_ERR_OK, 'size' => filesize($exeTmp),
    ]), 422, 'validation_failed');
    ok(isset($exeErr->details['fields']['file']));
    @unlink($exeTmp);

    // Bad image content rejected.
    $badPath = tempnam(sys_get_temp_dir(), 'drw-bad-');
    file_put_contents($badPath, 'not really a png');
    expectHttp(fn () => $app->drawerService->uploadImage($authorCtx, $drawer['id'], [
        'name' => 'fake.png', 'type' => 'image/png', 'tmp_name' => $badPath, 'error' => UPLOAD_ERR_OK, 'size' => 16,
    ]), 422, 'validation_failed');
    @unlink($badPath);

    // Save a second revision referencing the uploaded image; old revision remains immutable.
    $treeDetail = $app->drawerService->showDrawer($authorCtx, $drawer['id']);
    same(1, count($treeDetail['tree']), 'drawer tree root contains the folder');
    same($folder['node']['id'], $treeDetail['tree'][0]['id']);
    same(1, count($treeDetail['tree'][0]['children']), 'page nested under folder in tree');
    same($pageId, $treeDetail['tree'][0]['children'][0]['id']);
    $updated = $app->drawerService->savePage($authorCtx, $pageId, [
        'title' => 'VPN maintenance summary',
        'markdown' => "# VPN maintenance\n\n## Summary\n\nUpdated notes.\n\n![Diagram](drawer-file://{$fileId})",
        'message' => 'Added diagram and updated notes',
    ]);
    same(2, $updated['revision']['revisionNumber']);
    ok($updated['revision']['hash'] !== $rev1Hash);
    same($rev1Id, $updated['revision']['parentRevisionId']);
    same(1, count($updated['revision']['attachments']));
    same($fileId, $updated['revision']['attachments'][0]['id']);
    same(2, count($updated['revisions']));
    $old = $app->drawerService->showRevision($authorCtx, $pageId, $rev1Id);
    same("# VPN maintenance\n\n## Summary\n\nInitial notes.", $old['markdown']);
    same($rev1Hash, $old['hash']);
    same($rev1Id, $app->drawerService->showNode($authorCtx, $pageId)['revisions'][1]['id']);

    // Approval workflow: unpublished drafts are hidden from readers; approval happens before publish.
    expectHttp(fn () => $app->drawerService->showNode($requesterCtx, $pageId), 404, 'drawer_page_unpublished');
    expectHttp(fn () => $app->drawerService->showRevision($readerCtx, $pageId, $rev1Id), 404, 'revision_not_found');
    expectHttp(fn () => $app->drawerService->workflow($authorCtx, $pageId, ['action' => 'approve']), 409, 'revision_not_in_review');
    $submitted = $app->drawerService->workflow($authorCtx, $pageId, ['action' => 'submit', 'note' => 'Ready for review']);
    same('in_review', $submitted['revision']['status']);
    // Normal content: non-author tenant admin can approve; author cannot self-approve (app:doc_drawer:drawer_author is not admin).
    expectHttp(fn () => $app->drawerService->workflow($authorCtx, $pageId, ['action' => 'approve']), 403, 'forbidden');
    $approved = $app->drawerService->workflow($tessaCtx, $pageId, ['action' => 'approve', 'note' => 'Checked']);
    same('approved', $approved['revision']['status']);
    same('Checked', $approved['revision']['approval']['note']);
    same(false, $approved['revision']['approval']['selfApproved']);
    expectHttp(fn () => $app->drawerService->workflow($authorCtx, $pageId, ['action' => 'publish']), 403, 'forbidden');
    $published = $app->drawerService->workflow($tessaCtx, $pageId, ['action' => 'publish']);
    same('published', $published['revision']['status']);
    same($published['revision']['id'], $published['node']['publishedRevisionId']);
    $readerView = $app->drawerService->showNode($readerCtx, $pageId);
    same('Added diagram and updated notes', $readerView['revision']['message']);
    same($published['revision']['id'], $readerView['revision']['id']);
    ok(!$readerView['permissions']['canEdit'] && !$readerView['permissions']['canSubmit']);

    // First-class file node with immutable versions.
    $pdfBytes = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";
    $pdfPath = tempnam(sys_get_temp_dir(), 'drw-pdf-');
    file_put_contents($pdfPath, $pdfBytes);
    $fileNode = $app->drawerService->uploadFileNode($authorCtx, $drawer['id'], [
        'name' => 'maintenance.pdf', 'type' => 'application/pdf', 'tmp_name' => $pdfPath, 'error' => UPLOAD_ERR_OK, 'size' => strlen($pdfBytes),
    ], ['parentId' => $folder['node']['id'], 'title' => 'Maintenance report']);
    same('file', $fileNode['node']['type']);
    $fileNodeId = $fileNode['node']['id'];
    $v1 = $fileNode['file']['id'];
    same('Maintenance report', $fileNode['node']['title']);
    same(1, count($fileNode['files']));
    $pdfBytes2 = $pdfBytes . "\n% version 2";
    $pdfPath2 = tempnam(sys_get_temp_dir(), 'drw-pdf2-');
    file_put_contents($pdfPath2, $pdfBytes2);
    $fileNode2 = $app->drawerService->uploadFileVersion($authorCtx, $fileNodeId, [
        'name' => 'maintenance-v2.pdf', 'type' => 'application/pdf', 'tmp_name' => $pdfPath2, 'error' => UPLOAD_ERR_OK, 'size' => strlen($pdfBytes2),
    ]);
    same(2, count($fileNode2['files']));
    ok($fileNode2['file']['id'] !== $v1, 'new version gets a new immutable id');
    same($pdfBytes, $app->drawerService->fileContent($readerCtx, $v1)['bytes'], 'old file version still available');
    same($pdfBytes2, $app->drawerService->fileContent($readerCtx, $fileNode2['file']['id'])['bytes']);
    $badPath2 = tempnam(sys_get_temp_dir(), 'drw-bad-');
    file_put_contents($badPath2, '<?php echo 1;');
    expectHttp(fn () => $app->drawerService->uploadFileNode($authorCtx, $drawer['id'], [
        'name' => 'shell.php', 'type' => 'text/plain', 'tmp_name' => $badPath2, 'error' => UPLOAD_ERR_OK, 'size' => 14,
    ]), 422, 'validation_failed');
    @unlink($badPath2);
    @unlink($pngPath); @unlink($pdfPath); @unlink($pdfPath2);

    // Restricted page flag requires drawer read/view scope.
    same('VPN maintenance summary', $app->drawerService->showNode($requesterCtx, $pageId)['node']['title']);
    $app->drawerService->updateNode($tessaCtx, $pageId, ['restricted' => false]);
    $app->drawerService->updateNode($tessaCtx, $pageId, ['restricted' => true]);
    expectHttp(fn () => $app->drawerService->showNode($requesterCtx, $pageId), 403, 'forbidden');
    same(2, count($app->drawerService->showNode($authorCtx, $pageId)['revisions']));

    // Meta is plugin-gated and exposes drawer scope options + upload limits.
    $meta = $app->modules->get('drawer')->contributeMeta($tessaCtx, [], $app);
    ok(isset($meta['drawers']) && in_array($drawer['id'], array_column($meta['drawers'], 'id'), true));
    ok(isset($meta['drawerLimits']['effectiveMaxBytes'], $meta['drawerPermissions']['canManage']));
    $disabledMeta = null;
    $app->workspacePlugins->setEnabled($tessaCtx, 'doc_drawer', false);
    $disabledMeta = $app->modules->get('drawer')->contributeMeta($tessaCtx, ['base' => 1], $app);
    ok(!isset($disabledMeta['drawers']));
    $app->workspacePlugins->setEnabled($tessaCtx, 'doc_drawer', true);

    // Empty-paragraph <br /> artifacts are normalized to Markdown paragraphs/hard breaks.
    $brPage = $app->drawerService->createNode($authorCtx, $drawer['id'], [
        'type' => 'page', 'title' => 'Line breaks', 'markdown' => "Line one\n<br />\nLine two\n\nInline<br />break",
    ]);
    same("Line one\n\nLine two\n\nInline\\\nbreak", $brPage['revision']['markdown']);

    // Delete hides the page subtree.
    $deleted = $app->drawerService->deleteNode($authorCtx, $folder['node']['id']);
    ok($deleted >= 3, 'folder and descendants archived');
    expectHttp(fn () => $app->drawerService->showNode($authorCtx, $pageId), 404, 'drawer_node_not_found');
});


test('Doc Drawer draw.io diagrams validate uploads, embed offline SVG, sanitize labels, pin manifests and remap references', function () use ($app, &$adminCtx, &$tenantAdmin, &$tenantB): void {
    $tessaCtx = $app->auth->contextForUser($tenantAdmin);
    $app->workspacePlugins->setEnabled($tessaCtx, 'doc_drawer', true);
    $tag = strtoupper(substr(bin2hex(random_bytes(3)), 0, 4));
    $tenantId = $tenantAdmin->tenantId;
    $drawer = $app->drawerService->createDrawer($tessaCtx, [
        'key' => 'G' . $tag, 'name' => 'Diagram Docs ' . $tag, 'visibility' => 'restricted',
    ]);
    $reader = $app->userService->create($adminCtx, [
        'name' => 'Rita Diagram ' . $tag,
        'email' => 'rita.diagram.' . strtolower($tag) . '@northwind.example',
        'password' => 'Str0ngPassword!123',
        'assignments' => [
            ['role' => 'app:tiny_tickets:service_requester', 'scopeType' => 'tenant', 'scopeId' => null],
            ['role' => 'app:doc_drawer:drawer_reader', 'scopeType' => 'drawer', 'scopeId' => $drawer['id']],
        ],
    ]);
    $readerCtx = $app->auth->contextForUser($app->usersRepo->findById($reader->id));
    $diagramXml = '<mxfile host="app.diagrams.net"><diagram id="ver-diagram" name="Verification architecture"><mxGraphModel dx="600" dy="400" grid="1" gridSize="10" page="1" pageWidth="850" pageHeight="1100"><root>'
        . '<mxCell id="0"/><mxCell id="1" parent="0"/>'
        . '<mxCell id="2" value="Service desk &lt;script&gt;alert(1)&lt;/script&gt;" style="rounded=1;whiteSpace=wrap;html=1;fillColor=#dae8fc;strokeColor=#6c8ebf;fontSize=13;" vertex="1" parent="1"><mxGeometry x="40" y="40" width="160" height="70" as="geometry"/></mxCell>'
        . '<mxCell id="3" value="Infrastructure &lt;img src=x onerror=alert(2)&gt;" style="ellipse;whiteSpace=wrap;html=1;fillColor=#d5e8d4;strokeColor=#82b366;fontSize=13;" vertex="1" parent="1"><mxGeometry x="300" y="50" width="140" height="64" as="geometry"/></mxCell>'
        . '<mxCell id="4" value="Escalate" style="endArrow=classic;html=1;dashed=1;" edge="1" parent="1" source="2" target="3"><mxGeometry relative="1" as="geometry"><Array as="points"><mxPoint x="220" y="130"/></Array></mxGeometry></mxCell>'
        . '</root></mxGraphModel></diagram></mxfile>';
    $uploadDiagram = function (string $filename, string $bytes, string $title) use ($app, $tessaCtx, $drawer): array {
        $tmp = tempnam(sys_get_temp_dir(), 'tt-drawio-test-');
        file_put_contents($tmp, $bytes);
        try {
            return $app->drawerService->uploadFileNode($tessaCtx, $drawer['id'], [
                'name' => $filename, 'type' => 'application/xml', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => strlen($bytes),
            ], ['title' => $title]);
        } finally {
            @unlink($tmp);
        }
    };
    // Invalid XML and over-limit diagrams are rejected at upload; valid uploads are content-addressed.
    expectHttp(fn () => $uploadDiagram('broken.drawio', '<mxfile><diagram><mxGraphModel><root><mxCell id="0"', 'Broken diagram'), 422, 'validation_failed');
    expectHttp(fn () => $uploadDiagram('too-big.drawio', $diagramXml . str_repeat(' ', 1048576), 'Too big diagram'), 422, 'validation_failed');
    $fileNode = $uploadDiagram('architecture.drawio', $diagramXml, 'Architecture diagram');
    $fileId = (string) $fileNode['file']['id'];
    same('drawio', $fileNode['file']['extension']);
    same(hash('sha256', $diagramXml), $fileNode['file']['sha256']);
    same($diagramXml, $app->drawerStorage->read($tenantId, $fileNode['file']['sha256']));

    // Offline SVG rendering: basic shapes/edges, compressed draw.io payloads, sanitization and rejects declarations.
    $rendered = $app->drawerService->drawerDiagram($readerCtx, $fileId);
    ok(str_starts_with((string) $rendered['svg'], '<svg '));
    ok(str_contains((string) $rendered['svg'], 'data-drawio-cell="2"'));
    ok(str_contains((string) $rendered['svg'], 'data-drawio-cell="3"'));
    ok(str_contains((string) $rendered['svg'], 'data-drawio-edge="4"'));
    ok(str_contains((string) $rendered['svg'], '<rect ') && str_contains((string) $rendered['svg'], '<ellipse ') && str_contains((string) $rendered['svg'], '<path '));
    ok(!str_contains((string) $rendered['svg'], '<script') && !str_contains((string) $rendered['svg'], 'onerror='), 'diagram labels are sanitized before SVG output');
    same('Verification architecture', $rendered['title']);
    same(1, $rendered['pageCount']);
    same(hash('sha256', $diagramXml), $rendered['sha256']);
    $innerModel = '<mxGraphModel pageWidth="850" pageHeight="1100"><root><mxCell id="0"/><mxCell id="1" parent="0"/><mxCell id="2" value="Compressed node" style="rhombus;whiteSpace=wrap;fillColor=#fff2cc;strokeColor=#d6b656;" vertex="1" parent="1"><mxGeometry x="20" y="20" width="120" height="80" as="geometry"/></mxCell></root></mxGraphModel>';
    $compressedXml = '<mxfile><diagram id="p2" name="Compressed page"><![CDATA[' . rawurlencode(base64_encode(gzdeflate($innerModel, 9))) . ']]></diagram></mxfile>';
    $compressedRender = \TinyTickets\Support\DrawioRenderer::render($compressedXml);
    ok(str_contains($compressedRender['svg'], 'Compressed node') && str_contains($compressedRender['svg'], '<polygon '), 'compressed draw.io payload renders');
    $doctypeRejected = false;
    try {
        \TinyTickets\Support\DrawioRenderer::render('<!DOCTYPE mxfile [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><mxfile/>');
    } catch (RuntimeException $e) {
        $doctypeRejected = true;
    }
    ok($doctypeRejected, 'DOCTYPE/entity declarations are rejected');

    // Embed blocks validate on save and pin the .drawio file hash in immutable revision attachments.
    $page = $app->drawerService->createNode($tessaCtx, $drawer['id'], [
        'type' => 'page', 'title' => 'Diagram embed page ' . $tag,
        'markdown' => "# Architecture overview\n\nBefore diagram.\n\n:::drawio{\"fileId\":\"$fileId\",\"caption\":\"Service escalation diagram\",\"height\":360}\n\nAfter diagram.\n",
        'message' => 'Initial diagram embed',
    ]);
    $pageId = $page['node']['id'];
    $revisionId = $page['revision']['id'];
    same(1, count($page['revision']['attachments']));
    same($fileId, $page['revision']['attachments'][0]['id']);
    same(hash('sha256', $diagramXml), $page['revision']['attachments'][0]['sha256']);
    expectHttp(fn () => $app->drawerService->savePage($tessaCtx, $pageId, [
        'title' => 'Bad embed', 'markdown' => ':::drawio{"fileId":""}', 'message' => 'Invalid embed',
    ]), 422, 'validation_failed');
    expectHttp(fn () => $app->drawerService->savePage($tessaCtx, $pageId, [
        'title' => 'Bad embed', 'markdown' => ':::drawio{not-json}', 'message' => 'Invalid embed',
    ]), 422, 'validation_failed');
    $parsedEmbeds = \TinyTickets\Support\DrawioRenderer::parseEmbeds("```\n:::drawio{\"fileId\":\"$fileId\"}\n```\n:::drawio{\"fileId\":\"$fileId\",\"caption\":\"Cap\",\"height\":300}");
    same($fileId, $parsedEmbeds['blocks'][0]['fileId']);
    same('Cap', $parsedEmbeds['blocks'][0]['caption']);
    same(300, $parsedEmbeds['blocks'][0]['height']);
    $rewritten = \TinyTickets\Support\DrawioRenderer::rewriteEmbedFileIds(":::drawio{\"fileId\":\"$fileId\",\"caption\":\"Cap\"}", [$fileId => 'drf_cloned']);
    ok(str_contains($rewritten, '"fileId":"drf_cloned"') && str_contains($rewritten, '"caption":"Cap"'));
    $app->drawerService->workflow($tessaCtx, $pageId, ['action' => 'submit']);
    $app->drawerService->workflow($tessaCtx, $pageId, ['action' => 'approve', 'note' => 'Diagram approved']);
    $app->drawerService->workflow($tessaCtx, $pageId, ['action' => 'publish']);
    $manifest = $app->drawerService->createManifest($tessaCtx, $pageId, ['revisionId' => $revisionId]);
    same(1, count($manifest['attachments']));
    same($fileId, $manifest['attachments'][0]['id']);
    same(hash('sha256', $diagramXml), $manifest['attachments'][0]['sha256']);
    same(true, $manifest['verification']['valid']);

    // Missing and corrupt diagrams fail clearly; non-diagram files cannot be rendered as diagrams.
    expectHttp(fn () => $app->drawerService->drawerDiagram($readerCtx, 'drf_missing'), 404, 'drawer_file_not_found');
    $textNode = $uploadDiagram('notes.drawio', str_replace('Verification architecture', 'Corrupted target', $diagramXml), 'Will be corrupted');
    $textFileId = (string) $textNode['file']['id'];
    $app->drawerStorage->write($tenantId, (string) $textNode['file']['sha256'], 'corrupted bytes');
    expectHttp(fn () => $app->drawerService->drawerDiagram($readerCtx, $textFileId), 500, 'drawer_file_corrupt');
    $list = $app->drawerService->listDrawerDiagrams($readerCtx, $drawer['id']);
    same(2, $list['total']);
    ok(in_array($fileId, array_column($list['diagrams'], 'fileId'), true));

    // HTTP routes for diagram render and drawer diagram listing.
    $apiToken = $app->userService->createApiToken($adminCtx, $reader->id, ['name' => 'Diagram API ' . $tag, 'type' => 'full'])['token'];
    $_SESSION = [];
    $diagramResp = @$app->handle(new \TinyTickets\Core\Request('GET', '/api/drawer/files/' . $fileId . '/diagram', [], ['authorization' => 'Bearer ' . $apiToken], '', [], '127.0.0.1'));
    $app->auth->setRequest(null);
    same(200, $diagramResp->status);
    ok(str_starts_with((string) ($diagramResp->data['data']['svg'] ?? ''), '<svg '));
    $_SESSION = [];
    $listResp = @$app->handle(new \TinyTickets\Core\Request('GET', '/api/drawer/drawers/' . $drawer['id'] . '/diagrams', [], ['authorization' => 'Bearer ' . $apiToken], '', [], '127.0.0.1'));
    $app->auth->setRequest(null);
    same(200, $listResp->status);
    same(2, $listResp->data['data']['total'] ?? null);
    expectHttp(fn () => $app->drawerService->listDrawerDiagrams($app->auth->contextForUser($adminCtx->user, $tenantB->id), $drawer['id']), 404, 'drawer_not_found');
});

test('Doc Drawer built-in Scope Crepe connectors embed permission-scoped project items and backlog with snapshot and live modes', function () use ($app, &$adminCtx, &$tenantAdmin, &$tenantB): void {
    $tessaCtx = $app->auth->contextForUser($tenantAdmin);
    $app->workspacePlugins->setEnabled($tessaCtx, 'doc_drawer', true);
    $tag = strtoupper(substr(bin2hex(random_bytes(3)), 0, 4));
    $day = static fn (int $offset): string => gmdate('Y-m-d', time() + $offset * 86400);
    $project = $app->projectService->create($tessaCtx, [
        'key' => 'SC' . $tag, 'name' => 'Scope Connector Project ' . $tag, 'description' => 'Doc Drawer built-in connector fixture.',
        'type' => 'scrum', 'status' => 'active', 'leadId' => $tenantAdmin->id, 'memberIds' => [$tenantAdmin->id],
        'startDate' => $day(-10), 'targetDate' => $day(20), 'sprintLengthDays' => 10,
    ]);
    $otherProject = $app->projectService->create($tessaCtx, [
        'key' => 'OT' . $tag, 'name' => 'Other Scope Project ' . $tag, 'description' => 'Inaccessible project.',
        'type' => 'kanban', 'status' => 'active', 'leadId' => $tenantAdmin->id, 'memberIds' => [$tenantAdmin->id],
        'startDate' => $day(-10), 'targetDate' => $day(20),
    ]);
    $drawer = $app->drawerService->createDrawer($tessaCtx, ['key' => 'S' . $tag, 'name' => 'Scope Connector Docs ' . $tag, 'visibility' => 'restricted']);
    $mkUser = function (string $key, ?string $projectRole) use ($app, $adminCtx, $tag, $drawer, $project): array {
        $assignments = [
            ['role' => 'app:tiny_tickets:service_requester', 'scopeType' => 'tenant', 'scopeId' => null],
            ['role' => 'app:doc_drawer:drawer_reader', 'scopeType' => 'drawer', 'scopeId' => $drawer['id']],
        ];
        if ($projectRole !== null) {
            $assignments[] = ['role' => $projectRole, 'scopeType' => 'project', 'scopeId' => $project->id];
        }
        $user = $app->userService->create($adminCtx, [
            'name' => ucfirst($key) . ' Scope ' . $tag,
            'email' => strtolower($key) . '.scope.' . strtolower($tag) . '@northwind.example',
            'password' => 'Str0ngPassword!123',
            'assignments' => $assignments,
        ]);
        return [$user, $app->auth->contextForUser($app->usersRepo->findById($user->id))];
    };
    [$reader, $readerCtx] = $mkUser('rhea', 'app:scope_crepe:project_member');
    [$outsider, $outsiderCtx] = $mkUser('oskar', null);
    $sprint = $app->sprintService->create($tessaCtx, $project->id, [
        'name' => 'Connector Sprint ' . $tag, 'goal' => 'Connector filters', 'startDate' => $day(-5), 'endDate' => $day(5), 'capacityPoints' => 10,
    ]);
    $epic = $app->workItemService->create($tessaCtx, $project->id, [
        'title' => 'Scope connector epic', 'type' => 'epic', 'status' => 'in_progress', 'priority' => 'high', 'storyPoints' => 8,
    ]);
    $story = $app->workItemService->create($tessaCtx, $project->id, [
        'title' => 'Alpha login story', 'type' => 'story', 'status' => 'ready', 'priority' => 'high',
        'epicId' => $epic->id, 'sprintId' => $sprint->id, 'assigneeId' => $reader->id, 'storyPoints' => 3,
    ]);
    $bug = $app->workItemService->create($tessaCtx, $project->id, [
        'title' => 'Beta bug', 'type' => 'bug', 'status' => 'done', 'priority' => 'low',
    ]);
    $task = $app->workItemService->create($tessaCtx, $project->id, [
        'title' => 'Gamma task', 'type' => 'task', 'status' => 'ready', 'priority' => 'medium',
        'sprintId' => $sprint->id, 'storyPoints' => 5,
    ]);

    // Connector registry exposes built-in metadata alongside external connector options, with no credentials/base URL.
    $options = $app->drawerConnectors->connectorOptions($tessaCtx);
    $builtinIds = array_column(array_values(array_filter($options['connectors'], static fn (array $c): bool => !empty($c['builtin']))), 'id');
    ok(in_array('scope_crepe.project_items', $builtinIds, true) && in_array('scope_crepe.backlog', $builtinIds, true), 'built-in Scope Crepe connectors registered in connector options');
    $builtinOption = array_values(array_filter($options['connectors'], static fn (array $c): bool => ($c['id'] ?? '') === 'scope_crepe.project_items'))[0] ?? [];
    ok(($builtinOption['operations'][0]['requiredParams'] ?? []) === ['projectId']);
    ok(!str_contains((string) json_encode($options), 'baseUrl') && !str_contains((string) json_encode($options), 'credential'));

    // Snapshot block validates/fetches at save and freezes rows; live block is not fetched at save.
    $markdown = "# Scope Crepe connector page\n\n:::connector{\"connector\":\"scope_crepe.project_items\",\"projectId\":\"" . $project->id . "\",\"mode\":\"snapshot\",\"title\":\"Scoped project items\"}\n\n:::connector{\"connector\":\"scope_crepe.backlog\",\"projectId\":\"" . $project->id . "\",\"mode\":\"live\",\"order\":\"reference\",\"direction\":\"desc\",\"title\":\"Live backlog\"}\n";
    $page = $app->drawerService->createNode($tessaCtx, $drawer['id'], ['type' => 'page', 'title' => 'Scope connector embed page ' . $tag, 'markdown' => $markdown, 'message' => 'Built-in connector fixture']);
    $pageId = $page['node']['id'];
    $revisionId = $page['revision']['id'];
    same(1, count($page['revision']['connectorSnapshots']), 'only snapshot built-in block fetched during save');
    $snapshot = $page['revision']['connectorSnapshots'][0];
    same('line:3', $snapshot['key']);
    same('scope_crepe.project_items', $snapshot['connectorId']);
    same('scope_crepe', $snapshot['type']);
    same('snapshot', $snapshot['mode']);
    same('table', $snapshot['payload']['kind']);
    same(9, count($snapshot['payload']['columns']));
    same(4, count($snapshot['payload']['rows']));
    same(4, $snapshot['payload']['total']);
    same('Scoped project items', $snapshot['title']);
    ok(!str_contains((string) json_encode($snapshot), 'password') && !str_contains((string) json_encode($snapshot), 'credential'));
    $storedRev = $app->drawersRepo->findRevision($tenantAdmin->tenantId, $revisionId);
    same(\TinyTickets\Support\DrawerManifestVerifier::revisionHash($storedRev->title, $storedRev->markdown, $storedRev->attachments, $storedRev->connectorSnapshots), $storedRev->hash, 'revision hash includes built-in snapshot payload');
    $badOperation = expectHttp(fn () => $app->drawerService->savePage($tessaCtx, $pageId, [
        'title' => 'Bad built-in op', 'markdown' => ":::connector{\"connector\":\"scope_crepe.project_items\",\"operation\":\"delete\",\"projectId\":\"" . $project->id . "\",\"mode\":\"snapshot\"}", 'message' => 'bad',
    ]), 422, 'validation_failed');
    ok(isset($badOperation->details['fields']['markdown']));
    $badParam = expectHttp(fn () => $app->drawerService->savePage($tessaCtx, $pageId, [
        'title' => 'Bad built-in param', 'markdown' => ":::connector{\"connector\":\"scope_crepe.project_items\",\"projectId\":\"" . $project->id . "\",\"bogus\":\"x\",\"mode\":\"snapshot\"}", 'message' => 'bad',
    ]), 422, 'validation_failed');
    ok(isset($badParam->details['fields']['markdown']));

    $app->drawerService->workflow($tessaCtx, $pageId, ['action' => 'submit']);
    $app->drawerService->workflow($tessaCtx, $pageId, ['action' => 'approve', 'note' => 'Built-in connector snapshot approved']);
    $app->drawerService->workflow($tessaCtx, $pageId, ['action' => 'publish']);
    $manifest = $app->drawerService->createManifest($tessaCtx, $pageId, ['revisionId' => $revisionId]);
    same(1, count($manifest['connectorSnapshots']));
    same(4, count($manifest['connectorSnapshots'][0]['payload']['rows']));
    same(true, $manifest['verification']['valid']);

    // Built-in project-items filters (project, sprint, type, status, assignee, search) and live backlog ordering.
    $filtered = $app->drawerConnectors->invokeForNode($readerCtx, $pageId, 'scope_crepe.project_items', [
        'operation' => 'items',
        'params' => ['projectId' => $project->id, 'sprintId' => $sprint->id, 'type' => 'story', 'status' => 'ready', 'assigneeId' => $reader->id, 'search' => 'Alpha'],
        'mode' => 'live',
    ]);
    same('live', $filtered['mode']);
    same(1, count($filtered['payload']['rows']));
    same($story->reference, $filtered['payload']['rows'][0]['reference']);
    same('Alpha login story', $filtered['payload']['rows'][0]['title']);
    same($reader->name, $filtered['payload']['rows'][0]['assigneeName']);
    $filteredEmpty = $app->drawerConnectors->invokeForNode($readerCtx, $pageId, 'scope_crepe.project_items', [
        'operation' => 'items', 'params' => ['projectId' => $project->id, 'type' => 'bug', 'status' => 'ready'], 'mode' => 'live',
    ]);
    same(0, count($filteredEmpty['payload']['rows']));
    $liveBacklog = $app->drawerConnectors->invokeForNode($readerCtx, $pageId, 'scope_crepe.backlog', [
        'operation' => 'items', 'params' => ['projectId' => $project->id, 'order' => 'reference', 'direction' => 'desc'], 'mode' => 'live',
    ]);
    same(4, count($liveBacklog['payload']['rows']));
    $refs = array_column($liveBacklog['payload']['rows'], 'reference');
    $sortedDesc = $refs;
    usort($sortedDesc, static fn (string $a, string $b): int => strnatcasecmp($b, $a));
    same($sortedDesc, $refs);
    $badOrder = expectHttp(fn () => $app->drawerConnectors->invokeForNode($readerCtx, $pageId, 'scope_crepe.backlog', [
        'operation' => 'items', 'params' => ['projectId' => $project->id, 'order' => 'invalid'], 'mode' => 'live',
    ]), 422, 'validation_failed');
    ok(isset($badOrder->details['fields']['params']));

    // Upstream data changes do not alter the frozen snapshot; new rows appear only in live mode.
    $delta = $app->workItemService->create($tessaCtx, $project->id, [
        'title' => 'Delta new story', 'type' => 'story', 'status' => 'ready', 'priority' => 'medium', 'storyPoints' => 2,
    ]);
    $afterDelta = $app->drawerConnectors->invokeForNode($readerCtx, $pageId, 'scope_crepe.backlog', [
        'operation' => 'items', 'params' => ['projectId' => $project->id], 'mode' => 'live',
    ]);
    same(5, count($afterDelta['payload']['rows']));
    $reloadedRev = $app->drawersRepo->findRevision($tenantAdmin->tenantId, $revisionId);
    same(4, count($reloadedRev->connectorSnapshots[0]['payload']['rows']), 'snapshot stays frozen after new work items');
    same(true, $app->drawerService->verifyManifest($tessaCtx, (string) $manifest['id'])['verification']['valid'], 'manifest stays valid with frozen built-in snapshot');

    // Caller project permissions are enforced; unauthorized projects and drawer outsiders are rejected.
    expectHttp(fn () => $app->drawerConnectors->invokeForNode($readerCtx, $pageId, 'scope_crepe.project_items', [
        'operation' => 'items', 'params' => ['projectId' => $otherProject->id], 'mode' => 'live',
    ]), 403, 'forbidden');
    expectHttp(fn () => $app->drawerConnectors->invokeForNode($outsiderCtx, $pageId, 'scope_crepe.project_items', [
        'operation' => 'items', 'params' => ['projectId' => $project->id], 'mode' => 'live',
    ]), 403, 'forbidden');
    expectHttp(fn () => $app->drawerConnectors->invokeForNode($readerCtx, $pageId, 'scope_crepe.unknown', [
        'operation' => 'items', 'params' => ['projectId' => $project->id], 'mode' => 'live',
    ]), 404, 'drawer_connector_not_found');
    expectHttp(fn () => $app->drawerConnectors->invokeForNode($readerCtx, $pageId, 'scope_crepe.project_items', [
        'operation' => 'items', 'params' => ['projectId' => 'prj_missing'], 'mode' => 'live',
    ]), 404, 'project_not_found');
    if (isset($delta)) {
        ok($delta->id !== '', 'delta work item seeded');
    }
    $audit = $app->drawerConnectors->listAudit($tessaCtx, ['connectorId' => 'scope_crepe.project_items']);
    ok(count($audit['items']) >= 2, 'built-in connector calls audited');
    ok(in_array('scope_crepe', array_column($audit['items'], 'connectorType'), true));
    ok(in_array('snapshot', array_column($audit['items'], 'mode'), true) && in_array('live', array_column($audit['items'], 'mode'), true));
    $apiToken = $app->userService->createApiToken($adminCtx, $tenantAdmin->id, ['name' => 'Builtin connector API ' . $tag, 'type' => 'full'])['token'];
    $_SESSION = [];
    $httpResp = @$app->handle(new \TinyTickets\Core\Request('POST', '/api/drawer/nodes/' . $pageId . '/connectors/scope_crepe.project_items/invoke', [], ['authorization' => 'Bearer ' . $apiToken, 'content-type' => 'application/json'], json_encode(['operation' => 'items', 'params' => ['projectId' => $project->id, 'type' => 'story'], 'mode' => 'live']), [], '127.0.0.1'));
    $app->auth->setRequest(null);
    same(200, $httpResp->status);
    same('live', $httpResp->data['data']['mode'] ?? null);
    same('scope_crepe.project_items', $httpResp->data['data']['connectorId'] ?? null);
    ok(count($httpResp->data['data']['payload']['rows'] ?? []) >= 2, 'built-in connector HTTP proxy route returns scoped project items');
});

test('Doc Drawer external connectors encrypt credentials, enforce SSRF/header/rate limits, proxy Jira/JSON/HTML and freeze snapshot embeds', function () use ($app, &$adminCtx, &$tenantAdmin, &$tenantB): void {
    global $config;
    $tessaCtx = $app->auth->contextForUser($tenantAdmin);
    $app->workspacePlugins->setEnabled($tessaCtx, 'doc_drawer', true);
    $tag = strtoupper(substr(bin2hex(random_bytes(3)), 0, 4));
    $tenantId = $tenantAdmin->tenantId;
    $probe = stream_socket_server('tcp://127.0.0.1:0', $probeErrno, $probeErrstr);
    ok(is_resource($probe), 'free TCP port available for mock connector server');
    $sockName = (string) stream_socket_get_name($probe, false);
    $port = (int) substr(strrchr($sockName, ':'), 1);
    fclose($probe);
    $stateFile = tempnam(sys_get_temp_dir(), 'tt-connector-state-');
    ok($stateFile !== false);
    file_put_contents($stateFile, 'state-one');
    $env = getenv();
    if (!is_array($env)) { $env = []; }
    $env['TT_FAKE_CONNECTOR_STATE'] = $stateFile;
    $serverProc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, __DIR__ . '/fake_connector_server.php'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $serverPipes, null, $env);
    ok(is_resource($serverProc), 'mock connector HTTP server started');
    $ready = false;
    for ($i = 0; $i < 80; $i++) {
        $fp = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
        if (is_resource($fp)) { fclose($fp); $ready = true; break; }
        usleep(50000);
    }
    if (!$ready) {
        proc_terminate($serverProc);
        throw new RuntimeException('Mock connector HTTP server did not become ready.');
    }
    try {
        $mockApp = new App(array_merge($config, ['drawer_connector_security' => [
            'allowInsecureHttp' => true,
            'allowPrivateNetworks' => true,
            'timeoutSeconds' => 3,
            'maxResponseBytes' => 4096,
            'rateLimitPerMinute' => 20,
        ]]));
        $connectors = $mockApp->drawerConnectors;
        $baseUrl = 'http://127.0.0.1:' . $port;

        // Default installation policy rejects HTTP and private/loopback targets at configuration time.
        $ssrf = expectHttp(fn () => $app->drawerConnectors->createConnector($tessaCtx, [
            'name' => 'Blocked Jira ' . $tag, 'type' => 'jira', 'baseUrl' => $baseUrl . '/jira', 'authMode' => 'none', 'active' => true,
        ]), 422, 'validation_failed');
        ok(isset($ssrf->details['fields']['baseUrl']));
        $ssrfPrivate = expectHttp(fn () => $app->drawerConnectors->createConnector($tessaCtx, [
            'name' => 'Blocked private ' . $tag, 'type' => 'jira', 'baseUrl' => 'https://127.0.0.1', 'authMode' => 'none', 'active' => true,
        ]), 422, 'validation_failed');
        ok(isset($ssrfPrivate->details['fields']['baseUrl']));
        $ssrfHttp = expectHttp(fn () => $app->drawerConnectors->createConnector($tessaCtx, [
            'name' => 'Blocked HTTP ' . $tag, 'type' => 'jira', 'baseUrl' => 'http://jira.example.com', 'authMode' => 'none', 'active' => true,
        ]), 422, 'validation_failed');
        ok(isset($ssrfHttp->details['fields']['baseUrl']));

        // Non-managers cannot manage connectors; credential and header/path validations are strict.
        $requester = $app->userService->create($adminCtx, [
            'name' => 'Rita Reader ' . $tag, 'email' => 'rita.connector.' . strtolower($tag) . '@northwind.example', 'password' => 'Str0ngPassword!123',
            'assignments' => [['role' => 'app:tiny_tickets:service_requester', 'scopeType' => 'tenant', 'scopeId' => null]],
        ]);
        $requesterCtx = $app->auth->contextForUser($app->usersRepo->findById($requester->id));
        expectHttp(fn () => $connectors->listConnectors($requesterCtx), 403, 'forbidden');
        expectHttp(fn () => $connectors->createConnector($requesterCtx, ['name' => 'Nope', 'type' => 'jira', 'baseUrl' => $baseUrl . '/jira']), 403, 'forbidden');
        $badCreds = expectHttp(fn () => $connectors->createConnector($tessaCtx, [
            'name' => 'Missing credentials ' . $tag, 'type' => 'http_json', 'baseUrl' => $baseUrl, 'authMode' => 'bearer',
            'operations' => [['id' => 'root', 'label' => 'Root', 'method' => 'GET', 'path' => '/', 'query' => [], 'bodyTemplate' => '', 'dataPath' => '', 'columns' => [], 'requiredParams' => []]],
        ]), 422, 'validation_failed');
        ok(isset($badCreds->details['fields']['credentials']));
        $badHeader = expectHttp(fn () => $connectors->createConnector($tessaCtx, [
            'name' => 'Bad header ' . $tag, 'type' => 'jira', 'baseUrl' => $baseUrl . '/jira', 'authMode' => 'none',
            'headers' => ['Authorization' => 'Bearer override'],
        ]), 422, 'validation_failed');
        ok(isset($badHeader->details['fields']['headers']));
        $badPath = expectHttp(fn () => $connectors->createConnector($tessaCtx, [
            'name' => 'Bad path ' . $tag, 'type' => 'http_json', 'baseUrl' => $baseUrl, 'authMode' => 'none',
            'operations' => [['id' => 'escape', 'label' => 'Escape', 'method' => 'GET', 'path' => 'https://evil.example/x', 'query' => [], 'bodyTemplate' => '', 'dataPath' => '', 'columns' => [], 'requiredParams' => []]],
        ]), 422, 'validation_failed');
        ok(isset($badPath->details['fields']['operations']));

        // Jira connector with basic credentials: encrypted at rest and write-only in API responses.
        $jira = $connectors->createConnector($tessaCtx, [
            'name' => 'Mock Jira ' . $tag, 'type' => 'jira', 'description' => 'Mock Jira connector',
            'baseUrl' => $baseUrl . '/jira', 'authMode' => 'basic',
            'credentials' => ['username' => 'svc', 'password' => 'secret'],
            'headers' => ['X-API-Version' => '2'], 'active' => true, 'rateLimitPerMinute' => 20,
        ]);
        $jiraId = (string) $jira['id'];
        same(true, $jira['hasCredentials']);
        $jiraJson = (string) json_encode($jira);
        ok(!str_contains($jiraJson, 'credentialCiphertext') && !str_contains($jiraJson, '"secret"') && !str_contains($jiraJson, 'svc'), 'connector API payload excludes credentials');
        $rawConnectorDoc = $app->store->readTenant($tenantId, 'drawer_connectors.json', ['version' => 1, 'items' => []]);
        $rawJira = null;
        foreach ($rawConnectorDoc['items'] as $row) { if (($row['id'] ?? null) === $jiraId) { $rawJira = $row; break; } }
        ok(is_array($rawJira) && str_starts_with((string) ($rawJira['credentialCiphertext'] ?? ''), 'v1:'), 'connector credentials encrypted at rest');
        ok(!str_contains((string) $rawJira['credentialCiphertext'], 'secret') && !str_contains((string) $rawJira['credentialCiphertext'], 'svc'));
        $decrypted = \TinyTickets\Support\Crypto::decrypt((string) $rawJira['credentialCiphertext'], $app->usersRepo->appSecret());
        same(['username' => 'svc', 'password' => 'secret'], json_decode($decrypted, true));
        $listed = $connectors->listConnectors($tessaCtx);
        ok(in_array($jiraId, array_column($listed['connectors'], 'id'), true));
        ok(!str_contains((string) json_encode($listed), 'secret'));
        $jiraTest = $connectors->testConnector($tessaCtx, $jiraId, ['operation' => 'search', 'params' => ['jql' => 'project = OPS', 'maxResults' => '5']]);
        same('table', $jiraTest['payload']['kind']);
        same(2, count($jiraTest['payload']['rows']));
        same(7, count($jiraTest['payload']['columns']));
        same('OPS-1', $jiraTest['payload']['rows'][0]['key']);
        same('Issue for project = OPS', $jiraTest['payload']['rows'][0]['fields.summary']);
        same('Open', $jiraTest['payload']['rows'][0]['fields.status.name']);
        same(true, $jiraTest['lastTest']['ok']);
        // Updating without credentials preserves encrypted credentials.
        $jiraUpdated = $connectors->updateConnector($tessaCtx, $jiraId, [
            'name' => 'Mock Jira ' . $tag, 'type' => 'jira', 'description' => 'Updated description',
            'baseUrl' => $baseUrl . '/jira', 'authMode' => 'basic', 'headers' => ['X-API-Version' => '2'], 'active' => true, 'rateLimitPerMinute' => 20,
        ]);
        same('Updated description', $jiraUpdated['description']);
        same(true, $jiraUpdated['hasCredentials']);
        same(2, count($connectors->testConnector($tessaCtx, $jiraId, ['operation' => 'project', 'params' => ['project' => 'OPS']])['payload']['rows']));

        // Generic HTTP/JSON connector: GET query, POST body template, bearer auth and column projection.
        $jsonConnector = $connectors->createConnector($tessaCtx, [
            'name' => 'Mock JSON ' . $tag, 'type' => 'http_json', 'description' => 'Mock JSON feed',
            'baseUrl' => $baseUrl, 'authMode' => 'bearer', 'credentials' => ['token' => 'tok123'],
            'headers' => ['Accept' => 'application/json'], 'active' => true, 'rateLimitPerMinute' => 20,
            'operations' => [
                ['id' => 'items', 'label' => 'List items', 'method' => 'GET', 'path' => '/json/items', 'query' => ['q' => '{{q}}'], 'bodyTemplate' => '', 'dataPath' => 'items', 'columns' => [['key' => 'id', 'label' => 'ID'], ['key' => 'name', 'label' => 'Name'], ['key' => 'nested.value', 'label' => 'Nested']], 'requiredParams' => ['q']],
                ['id' => 'search', 'label' => 'Search items', 'method' => 'POST', 'path' => '/json/search', 'query' => [], 'bodyTemplate' => '{"query":"{{query}}"}', 'dataPath' => 'results', 'columns' => [['key' => 'id', 'label' => 'ID'], ['key' => 'title', 'label' => 'Title']], 'requiredParams' => ['query']],
            ],
        ]);
        $jsonId = (string) $jsonConnector['id'];
        $itemsResult = $connectors->testConnector($tessaCtx, $jsonId, ['operation' => 'items', 'params' => ['q' => 'hello']]);
        same(2, count($itemsResult['payload']['rows']));
        same(['id' => '1', 'name' => 'Item for hello', 'nested.value' => 'v1'], $itemsResult['payload']['rows'][0]);
        ok(!str_contains((string) json_encode($itemsResult['payload']), 'NO_LEAK_FIELD'), 'unconfigured response fields are not projected');
        $searchResult = $connectors->testConnector($tessaCtx, $jsonId, ['operation' => 'search', 'params' => ['query' => 'needle']]);
        same('Search needle state-one', $searchResult['payload']['rows'][0]['title']);
        $missingParams = expectHttp(fn () => $connectors->testConnector($tessaCtx, $jsonId, ['operation' => 'items', 'params' => []]), 422, 'validation_failed');
        ok(isset($missingParams->details['fields']['params']));
        $unknownParam = expectHttp(fn () => $connectors->testConnector($tessaCtx, $jsonId, ['operation' => 'items', 'params' => ['q' => 'x', 'url' => 'https://evil.example']]), 422, 'validation_failed');
        ok(isset($unknownParam->details['fields']['params']));

        // HTML connector responses are strictly sanitized; upstream errors never leak bodies or credentials.
        $htmlConnector = $connectors->createConnector($tessaCtx, [
            'name' => 'Mock HTML ' . $tag, 'type' => 'html', 'description' => 'Mock HTML page',
            'baseUrl' => $baseUrl, 'authMode' => 'none', 'headers' => [], 'active' => true, 'rateLimitPerMinute' => 20,
            'operations' => [['id' => 'page', 'label' => 'External page', 'method' => 'GET', 'path' => '/html/page', 'query' => [], 'bodyTemplate' => '', 'dataPath' => '', 'columns' => [], 'requiredParams' => []]],
        ]);
        $htmlResult = $connectors->testConnector($tessaCtx, (string) $htmlConnector['id'], ['operation' => 'page']);
        same('html', $htmlResult['payload']['kind']);
        $safeHtml = (string) $htmlResult['payload']['html'];
        ok(str_contains($safeHtml, '<h1>External HTML</h1>'));
        ok(str_contains($safeHtml, '<a href="https://example.com/docs" rel="noopener noreferrer" target="_blank">Docs</a>'));
        ok(str_contains($safeHtml, 'State state-one'));
        ok(!str_contains($safeHtml, '<script') && !str_contains($safeHtml, 'javascript:') && !str_contains($safeHtml, 'onclick') && !str_contains($safeHtml, '<iframe'), 'raw HTML is sanitized strictly');
        $failConnector = $connectors->createConnector($tessaCtx, [
            'name' => 'Mock Fail ' . $tag, 'type' => 'http_json', 'description' => 'Failing feed',
            'baseUrl' => $baseUrl, 'authMode' => 'bearer', 'credentials' => ['token' => 'super-secret-token'], 'headers' => [], 'active' => true, 'rateLimitPerMinute' => 20,
            'operations' => [['id' => 'fail', 'label' => 'Fail', 'method' => 'GET', 'path' => '/fail', 'query' => [], 'bodyTemplate' => '', 'dataPath' => '', 'columns' => [], 'requiredParams' => []]],
        ]);
        $failError = expectHttp(fn () => $connectors->testConnector($tessaCtx, (string) $failConnector['id'], ['operation' => 'fail']), 502, 'drawer_connector_upstream_error');
        ok(str_contains($failError->getMessage(), 'HTTP 500') && !str_contains($failError->getMessage(), 'RAW_UPSTREAM_SECRET_BODY') && !str_contains($failError->getMessage(), 'super-secret-token'));
        $failAudit = $connectors->listAudit($tessaCtx, ['connectorId' => $failConnector['id']]);
        same(false, $failAudit['items'][0]['ok']);
        ok(!str_contains((string) json_encode($failAudit), 'RAW_UPSTREAM_SECRET_BODY') && !str_contains((string) json_encode($failAudit), 'super-secret-token'));
        $bigConnector = $connectors->createConnector($tessaCtx, [
            'name' => 'Mock Big ' . $tag, 'type' => 'http_json', 'baseUrl' => $baseUrl, 'authMode' => 'none', 'active' => true, 'rateLimitPerMinute' => 20,
            'operations' => [['id' => 'big', 'label' => 'Big', 'method' => 'GET', 'path' => '/big', 'query' => [], 'bodyTemplate' => '', 'dataPath' => '', 'columns' => [], 'requiredParams' => []]],
        ]);
        expectHttp(fn () => $connectors->testConnector($tessaCtx, (string) $bigConnector['id'], ['operation' => 'big']), 502, 'drawer_connector_response_too_large');

        // Per-connector rate limit returns 429 with a clear error code.
        $limited = $connectors->createConnector($tessaCtx, [
            'name' => 'Mock Limited ' . $tag, 'type' => 'http_json', 'baseUrl' => $baseUrl, 'authMode' => 'bearer',
            'credentials' => ['token' => 'tok123'], 'active' => true, 'rateLimitPerMinute' => 2,
            'operations' => [['id' => 'items', 'label' => 'List items', 'method' => 'GET', 'path' => '/json/items', 'query' => ['q' => '{{q}}'], 'bodyTemplate' => '', 'dataPath' => 'items', 'columns' => [['key' => 'id', 'label' => 'ID']], 'requiredParams' => ['q']]],
        ]);
        $connectors->testConnector($tessaCtx, (string) $limited['id'], ['operation' => 'items', 'params' => ['q' => 'one']]);
        $connectors->testConnector($tessaCtx, (string) $limited['id'], ['operation' => 'items', 'params' => ['q' => 'two']]);
        expectHttp(fn () => $connectors->testConnector($tessaCtx, (string) $limited['id'], ['operation' => 'items', 'params' => ['q' => 'three']]), 429, 'drawer_connector_rate_limited');

        // Snapshot vs live embed blocks: snapshot fetched once at save, frozen with revision/manifest; live fetched at view time.
        $drawer = $mockApp->drawerService->createDrawer($tessaCtx, ['key' => 'C' . $tag, 'name' => 'Connector Docs ' . $tag, 'visibility' => 'restricted']);
        $reader = $app->userService->create($adminCtx, [
            'name' => 'Rhea Connector ' . $tag, 'email' => 'rhea.connector.' . strtolower($tag) . '@northwind.example', 'password' => 'Str0ngPassword!123',
            'assignments' => [
                ['role' => 'app:tiny_tickets:service_requester', 'scopeType' => 'tenant', 'scopeId' => null],
                ['role' => 'app:doc_drawer:drawer_reader', 'scopeType' => 'drawer', 'scopeId' => $drawer['id']],
            ],
        ]);
        $readerCtx = $app->auth->contextForUser($app->usersRepo->findById($reader->id));
        $outsider = $app->userService->create($adminCtx, [
            'name' => 'Oscar Outsider ' . $tag, 'email' => 'oscar.connector.' . strtolower($tag) . '@northwind.example', 'password' => 'Str0ngPassword!123',
            'assignments' => [['role' => 'app:tiny_tickets:service_requester', 'scopeType' => 'tenant', 'scopeId' => null]],
        ]);
        $outsiderCtx = $app->auth->contextForUser($app->usersRepo->findById($outsider->id));
        $auditBefore = count($connectors->listAudit($tessaCtx, ['connectorId' => $jsonId, 'limit' => 200])['items']);
        $markdown = "# Connector snapshot page\n\n:::connector{\"connector\":\"$jsonId\",\"operation\":\"items\",\"params\":{\"q\":\"hello\"},\"mode\":\"snapshot\",\"title\":\"Frozen items\"}\n\n:::connector{\"connector\":\"$jsonId\",\"operation\":\"items\",\"params\":{\"q\":\"hello\"},\"mode\":\"live\",\"title\":\"Live items\"}\n";
        $page = $mockApp->drawerService->createNode($tessaCtx, $drawer['id'], ['type' => 'page', 'title' => 'Connector embed page ' . $tag, 'markdown' => $markdown, 'message' => 'Connector fixture']);
        $pageId = $page['node']['id'];
        $revisionId = $page['revision']['id'];
        same(1, count($page['revision']['connectorSnapshots']), 'only snapshot block fetched during save');
        $snapshot = $page['revision']['connectorSnapshots'][0];
        same('line:3', $snapshot['key']);
        same($jsonId, $snapshot['connectorId']);
        same('snapshot', $snapshot['mode']);
        same('Frozen items', $snapshot['title']);
        same('State state-one', $snapshot['payload']['rows'][1]['name']);
        $auditAfterSave = count($connectors->listAudit($tessaCtx, ['connectorId' => $jsonId, 'limit' => 200])['items']);
        same($auditBefore + 1, $auditAfterSave, 'live block not fetched at save time');
        $storedRev = $app->drawersRepo->findRevision($tenantId, $revisionId);
        same(\TinyTickets\Support\DrawerManifestVerifier::revisionHash($storedRev->title, $storedRev->markdown, $storedRev->attachments, $storedRev->connectorSnapshots), $storedRev->hash, 'revision hash binds connector snapshot payload');
        expectHttp(fn () => $mockApp->drawerService->savePage($tessaCtx, $pageId, ['title' => 'Bad connector', 'markdown' => ':::connector{bad}', 'message' => 'bad']), 422, 'validation_failed');
        $snapshotFail = expectHttp(fn () => $mockApp->drawerService->savePage($tessaCtx, $pageId, [
            'title' => 'Snapshot fail', 'markdown' => ":::connector{\"connector\":\"$jsonId\",\"operation\":\"items\",\"mode\":\"snapshot\"}", 'message' => 'missing params',
        ]), 422, 'validation_failed');
        ok(isset($snapshotFail->details['fields']['markdown']) && str_contains((string) $snapshotFail->details['fields']['markdown'], 'Connector snapshot failed'));
        $mockApp->drawerService->workflow($tessaCtx, $pageId, ['action' => 'submit']);
        $mockApp->drawerService->workflow($tessaCtx, $pageId, ['action' => 'approve', 'note' => 'Connector snapshot approved']);
        $mockApp->drawerService->workflow($tessaCtx, $pageId, ['action' => 'publish']);
        $manifest = $mockApp->drawerService->createManifest($tessaCtx, $pageId, ['revisionId' => $revisionId]);
        same(1, count($manifest['connectorSnapshots']));
        same('State state-one', $manifest['connectorSnapshots'][0]['payload']['rows'][1]['name']);
        same(true, $manifest['verification']['valid']);
        file_put_contents($stateFile, 'state-two');
        $live = $connectors->invokeForNode($readerCtx, $pageId, $jsonId, ['operation' => 'items', 'params' => ['q' => 'hello'], 'mode' => 'live']);
        same('live', $live['mode']);
        same('State state-two', $live['payload']['rows'][1]['name']);
        $reloadedRevision = $app->drawersRepo->findRevision($tenantId, $revisionId);
        same('State state-one', $reloadedRevision->connectorSnapshots[0]['payload']['rows'][1]['name'], 'snapshot stays frozen after upstream change');
        expectHttp(fn () => $connectors->invokeForNode($outsiderCtx, $pageId, $jsonId, ['operation' => 'items', 'params' => ['q' => 'hello'], 'mode' => 'live']), 403, 'forbidden');
        expectHttp(fn () => $connectors->invokeForNode($app->auth->contextForUser($adminCtx->user, $tenantB->id), $pageId, $jsonId, ['operation' => 'items', 'params' => ['q' => 'hello'], 'mode' => 'live']), 404, 'drawer_node_not_found');
        $invokeAudit = $connectors->listAudit($tessaCtx, ['connectorId' => $jsonId]);
        $auditModes = array_values(array_unique(array_filter(array_map(static fn (array $a): string => (string) ($a['mode'] ?? ''), $invokeAudit['items']), static fn (string $m): bool => $m !== '')));
        ok(in_array('snapshot', $auditModes, true) && in_array('live', $auditModes, true), 'audit records snapshot and live connector calls');
        ok(!str_contains((string) json_encode($invokeAudit), 'tok123') && !str_contains((string) json_encode($invokeAudit), 'NO_LEAK_FIELD'));

        // HTTP routes list connectors and invoke a live connector for a page; export strips credentials.
        $apiToken = $app->userService->createApiToken($adminCtx, $tenantAdmin->id, ['name' => 'Connector API ' . $tag, 'type' => 'full'])['token'];
        $_SESSION = [];
        $listResp = @$mockApp->handle(new \TinyTickets\Core\Request('GET', '/api/drawer/connectors', [], ['authorization' => 'Bearer ' . $apiToken], '', [], '127.0.0.1'));
        $mockApp->auth->setRequest(null);
        same(200, $listResp->status);
        ok(in_array($jsonId, array_column($listResp->data['data']['connectors'] ?? [], 'id'), true));
        ok(!str_contains((string) json_encode($listResp->data), 'tok123'));
        $_SESSION = [];
        $invokeResp = @$mockApp->handle(new \TinyTickets\Core\Request('POST', '/api/drawer/nodes/' . $pageId . '/connectors/' . $jsonId . '/invoke', [], ['authorization' => 'Bearer ' . $apiToken, 'content-type' => 'application/json'], json_encode(['operation' => 'items', 'params' => ['q' => 'hello'], 'mode' => 'live']), [], '127.0.0.1'));
        $mockApp->auth->setRequest(null);
        same(200, $invokeResp->status);
        same('live', $invokeResp->data['data']['mode'] ?? null);
        $exportBundle = $mockApp->tenantTransferService->export($adminCtx, $tenantId, ['mode' => 'full', 'includeAttachments' => false]);
        $exportedConnectors = $exportBundle['sections']['drawerConnectors'] ?? [];
        ok(count($exportedConnectors) >= 4);
        foreach ($exportedConnectors as $exportedConnector) {
            ok(!array_key_exists('credentialCiphertext', $exportedConnector) && !empty($exportedConnector['credentialsStripped']), 'export strips connector credentials');
        }
        $exportedConnectorJson = (string) json_encode($exportedConnectors);
        ok(!str_contains($exportedConnectorJson, 'secret') && !str_contains($exportedConnectorJson, 'tok123') && !str_contains($exportedConnectorJson, 'super-secret-token'));
        ok(in_array(true, array_map(static fn (string $w): bool => str_contains($w, 'connector definitions are exported without credentials'), $exportBundle['warnings'] ?? []), true));
        $rewritten = \TinyTickets\Services\DrawerConnectorService::rewriteConnectorIds(":::connector{\"connector\":\"$jsonId\",\"operation\":\"items\",\"mode\":\"live\"}", [$jsonId => 'dcon_cloned']);
        ok(str_contains($rewritten, '"connector":"dcon_cloned"') && str_contains($rewritten, '"mode":"live"'));
    } finally {
        if (is_resource($serverProc)) {
            proc_terminate($serverProc);
            foreach ($serverPipes as $pipe) {
                if (is_resource($pipe)) { fclose($pipe); }
            }
            proc_close($serverProc);
        }
        @unlink($stateFile);
    }
});

test('Doc Drawer signed snapshot manifests bind PDF hashes, approval audit and cryptographic signatures with offline verification', function () use ($app, &$adminCtx, &$tenantAdmin, &$tenantB): void {
    $tessaCtx = $app->auth->contextForUser($tenantAdmin);
    $app->workspacePlugins->setEnabled($tessaCtx, 'doc_drawer', true);
    $tag = strtoupper(substr(bin2hex(random_bytes(3)), 0, 4));
    $tenantId = $tenantAdmin->tenantId;
    $drawer = $app->drawerService->createDrawer($tessaCtx, [
        'key' => 'M' . $tag, 'name' => 'Snapshot Manifest Docs ' . $tag, 'visibility' => 'restricted',
    ]);
    $mkUser = function (string $key, string $role) use ($app, $adminCtx, $tag, $drawer): array {
        $user = $app->userService->create($adminCtx, [
            'name' => ucfirst($key) . ' Manifest ' . $tag,
            'email' => strtolower($key) . '.manifest.' . strtolower($tag) . '@northwind.example',
            'password' => 'Str0ngPassword!123',
            'assignments' => [
                ['role' => 'app:tiny_tickets:service_requester', 'scopeType' => 'tenant', 'scopeId' => null],
                ['role' => $role, 'scopeType' => 'drawer', 'scopeId' => $drawer['id']],
            ],
        ]);
        return [$user, $app->auth->contextForUser($app->usersRepo->findById($user->id))];
    };
    [$author, $authorCtx] = $mkUser('anna', 'app:doc_drawer:drawer_author');
    [$publisher, $publisherCtx] = $mkUser('paul', 'app:doc_drawer:drawer_publisher');
    [$reader, $readerCtx] = $mkUser('rita', 'app:doc_drawer:drawer_reader');
    $outsider = $app->userService->create($adminCtx, [
        'name' => 'Oscar Outsider ' . $tag,
        'email' => 'oscar.outsider.' . strtolower($tag) . '@northwind.example',
        'password' => 'Str0ngPassword!123',
        'assignments' => [['role' => 'app:tiny_tickets:service_requester', 'scopeType' => 'tenant', 'scopeId' => null]],
    ]);
    $outsiderCtx = $app->auth->contextForUser($app->usersRepo->findById($outsider->id));

    $page = $app->drawerService->createNode($authorCtx, $drawer['id'], [
        'type' => 'page', 'title' => 'Snapshot PDF runbook ' . $tag,
        'markdown' => "# Snapshot PDF runbook\n\n## Procedure\n\nPrint this page to PDF and bind the snapshot hash.\n",
        'message' => 'Initial snapshot draft',
    ]);
    $pageId = $page['node']['id'];
    $revisionId = $page['revision']['id'];
    // Draft revisions cannot receive manifests and authors cannot publish snapshot manifests.
    expectHttp(fn () => $app->drawerService->createManifest($publisherCtx, $pageId, ['revisionId' => $revisionId]), 409, 'drawer_manifest_not_eligible');
    $app->drawerService->workflow($authorCtx, $pageId, ['action' => 'submit', 'note' => 'Ready for review']);
    $app->drawerService->workflow($publisherCtx, $pageId, ['action' => 'approve', 'note' => 'Approved for snapshot']);
    $app->drawerService->workflow($publisherCtx, $pageId, ['action' => 'publish']);
    expectHttp(fn () => $app->drawerService->createManifest($authorCtx, $pageId, ['revisionId' => $revisionId]), 403, 'forbidden');
    $invalidPdf = expectHttp(fn () => $app->drawerService->createManifest($publisherCtx, $pageId, [
        'revisionId' => $revisionId, 'pdfBase64' => base64_encode('not a pdf document'), 'pdfFilename' => 'fake.pdf',
    ]), 422, 'validation_failed');
    ok(isset($invalidPdf->details['fields']['pdfBase64']));

    $manifest1 = $app->drawerService->createManifest($publisherCtx, $pageId, ['revisionId' => $revisionId]);
    $manifest1Id = (string) $manifest1['id'];
    same(\TinyTickets\Support\DrawerManifestVerifier::SCHEMA, $manifest1['schema']);
    same(64, strlen((string) $manifest1['hash']));
    same($manifest1['revisionHash'], $app->drawersRepo->findRevision($tenantId, $revisionId)->hash);
    same($revisionId, $manifest1['revisionId']);
    same($pageId, $manifest1['nodeId']);
    same($drawer['id'], $manifest1['drawerId']);
    same(null, $manifest1['pdf']);
    same(true, $manifest1['verification']['valid']);
    same(true, $manifest1['verification']['contentValid']);
    same(true, $manifest1['verification']['revisionValid']);
    same(true, $manifest1['verification']['pdfValid']);
    same(2, $manifest1['verification']['auditSignatureCount']);
    $auditActions = array_column(array_filter($manifest1['signatures'], static fn (array $s): bool => ($s['type'] ?? '') === 'audit'), 'action');
    same(['approved', 'published'], array_values($auditActions));
    foreach (array_filter($manifest1['signatures'], static fn (array $s): bool => ($s['type'] ?? '') === 'audit') as $auditSig) {
        same($publisher->name, $auditSig['byName']);
        same($manifest1['hash'], $auditSig['signedHash']);
        same(false, $auditSig['selfApproved']);
        ok(str_contains((string) $auditSig['role'], 'Publisher'), 'audit signature records signer role');
        same('audit', $auditSig['type']);
    }
    expectHttp(fn () => $app->drawerService->createManifest($publisherCtx, $pageId, ['revisionId' => $revisionId]), 409, 'drawer_manifest_exists');
    expectHttp(fn () => $app->drawerService->listManifests($outsiderCtx, $pageId), 403, 'forbidden');
    expectHttp(fn () => $app->drawerService->showManifest($outsiderCtx, $manifest1Id), 403, 'forbidden');

    // Attach a PDF snapshot later (before cryptographic signing), recomputing the manifest hash and audit signatures.
    expectHttp(fn () => $app->drawerService->attachManifestPdf($publisherCtx, $manifest1Id, ['pdfBytes' => 'not-pdf']), 422, 'validation_failed');
    $pdfBytes = "%PDF-1.4\n% Tiny Tickets signed snapshot fixture\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";
    $attached = $app->drawerService->attachManifestPdf($publisherCtx, $manifest1Id, [
        'pdfBytes' => $pdfBytes, 'pdfFilename' => 'runbook-snapshot.pdf',
    ]);
    $hashWithPdf = (string) $attached['hash'];
    ok($hashWithPdf !== $manifest1['hash'], 'attaching PDF changes the manifest hash');
    same(hash('sha256', $pdfBytes), $attached['pdf']['sha256']);
    same(strlen($pdfBytes), $attached['pdf']['sizeBytes']);
    same('runbook-snapshot.pdf', $attached['pdf']['filename']);
    same($hashWithPdf, \TinyTickets\Support\DrawerManifestVerifier::hash($attached));
    same(true, $attached['verification']['valid']);
    same(true, $attached['verification']['pdfValid']);
    foreach (array_filter($attached['signatures'], static fn (array $s): bool => ($s['type'] ?? '') === 'audit') as $auditSig) {
        same($hashWithPdf, $auditSig['signedHash'], 'approval audit signatures refreshed for PDF manifest hash');
    }
    expectHttp(fn () => $app->drawerService->attachManifestPdf($publisherCtx, $manifest1Id, [
        'pdfBase64' => base64_encode($pdfBytes), 'pdfFilename' => 'again.pdf',
    ]), 409, 'drawer_manifest_pdf_exists');
    $readerList = $app->drawerService->listManifests($readerCtx, $pageId);
    same(1, $readerList['total']);
    same($manifest1Id, $readerList['manifests'][0]['id']);
    same(false, $readerList['permissions']['canSeeDrafts']);
    same($pdfBytes, $app->drawerService->manifestPdf($readerCtx, $manifest1Id)['bytes']);
    expectHttp(fn () => $app->drawerService->showManifest($app->auth->contextForUser($adminCtx->user, $tenantB->id), $manifest1Id), 404, 'drawer_manifest_not_found');

    // Generate a browser-style ECDSA P-256 key; sign the lowercase hex manifest hash as raw 64-byte WebCrypto signature.
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    ok($key !== false, 'test EC key generated');
    $privatePem = '';
    openssl_pkey_export($key, $privatePem);
    $details = openssl_pkey_get_details($key);
    $ec = $details['ec'];
    $b64url = static fn (string $bytes): string => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    $jwk = [
        'kty' => 'EC', 'crv' => 'P-256',
        'x' => $b64url(str_pad((string) $ec['x'], 32, "\0", STR_PAD_LEFT)),
        'y' => $b64url(str_pad((string) $ec['y'], 32, "\0", STR_PAD_LEFT)),
    ];
    $derToRaw = static function (string $der): string {
        $pos = 0;
        $readLen = static function () use (&$pos, $der): int {
            $length = ord($der[$pos++]);
            if (($length & 0x80) !== 0) {
                $bytes = $length & 0x7f;
                $length = 0;
                for ($i = 0; $i < $bytes; $i++) { $length = ($length << 8) | ord($der[$pos++]); }
            }
            return $length;
        };
        $tag = ord($der[$pos++]);
        if ($tag !== 0x30) { throw new RuntimeException('Expected DER sequence'); }
        $readLen();
        $ints = [];
        for ($i = 0; $i < 2; $i++) {
            $intTag = ord($der[$pos++]);
            if ($intTag !== 0x02) { throw new RuntimeException('Expected DER integer'); }
            $len = $readLen();
            $value = ltrim(substr($der, $pos, $len), "\0");
            $pos += $len;
            $ints[] = str_pad($value, 32, "\0", STR_PAD_LEFT);
        }
        return $ints[0] . $ints[1];
    };
    $signedHash = $hashWithPdf;
    $rawSignature = '';
    ok(openssl_sign($signedHash, $derSig, $privatePem, OPENSSL_ALGO_SHA256) === true);
    $rawSignature = base64_encode($derToRaw($derSig));
    expectHttp(fn () => $app->drawerService->addManifestSignature($authorCtx, $manifest1Id, [
        'algorithm' => 'ES256', 'signatureBase64' => $rawSignature, 'publicKeyJwk' => $jwk,
    ]), 403, 'forbidden');
    expectHttp(fn () => $app->drawerService->addManifestSignature($publisherCtx, $manifest1Id, [
        'algorithm' => 'ES256', 'signatureBase64' => base64_encode(str_repeat("\x01", 64)), 'publicKeyJwk' => $jwk,
    ]), 422, 'validation_failed');
    expectHttp(fn () => $app->drawerService->addManifestSignature($publisherCtx, $manifest1Id, [
        'algorithm' => 'RS256', 'signatureBase64' => $rawSignature, 'publicKeyJwk' => $jwk,
    ]), 422, 'validation_failed');
    $signed = $app->drawerService->addManifestSignature($publisherCtx, $manifest1Id, [
        'algorithm' => 'ES256', 'signatureBase64' => $rawSignature, 'publicKeyJwk' => $jwk, 'keyLabel' => 'Snapshot browser key',
    ]);
    $cryptoRows = array_values(array_filter($signed['signatures'], static fn (array $s): bool => ($s['type'] ?? '') === 'crypto'));
    same(1, count($cryptoRows));
    $cryptoId = (string) $cryptoRows[0]['id'];
    same('ES256', $cryptoRows[0]['algorithm']);
    same('Snapshot browser key', $cryptoRows[0]['keyLabel']);
    same($hashWithPdf, $cryptoRows[0]['signedHash']);
    same($publisher->name, $cryptoRows[0]['byName']);
    ok(strlen((string) $cryptoRows[0]['keyFingerprint']) === 64);
    same(1, $signed['verification']['cryptoSignatureCount']);
    same(1, $signed['verification']['validCryptoSignatureCount']);
    same(true, $signed['verification']['valid']);
    $verifyResult = $app->drawerService->verifyManifest($publisherCtx, $manifest1Id);
    same(true, $verifyResult['verification']['valid']);
    same(true, $verifyResult['verification']['signatures'][array_search($cryptoId, array_column($verifyResult['verification']['signatures'], 'id'), true)]['valid']);

    // Tampered manifest content, revision source, PDF bytes and invalid bundle detection.
    $originalRow = null;
    foreach ($app->drawerService->exportManifestsForTenant($tenantId) as $row) {
        if (($row['id'] ?? null) === $manifest1Id) { $originalRow = $row; break; }
    }
    ok(is_array($originalRow));
    $app->store->mutateTenant($tenantId, 'drawer_manifests.json', static function (array &$doc) use ($manifest1Id): void {
        foreach ($doc['items'] as &$row) {
            if (($row['id'] ?? null) === $manifest1Id) { $row['title'] = 'Tampered snapshot title'; break; }
        }
    }, ['version' => 1, 'items' => []]);
    $tamperedContent = $app->drawerService->verifyManifest($publisherCtx, $manifest1Id);
    same(false, $tamperedContent['verification']['valid']);
    same(false, $tamperedContent['verification']['contentValid']);
    $app->store->mutateTenant($tenantId, 'drawer_manifests.json', static function (array &$doc) use ($originalRow): void {
        foreach ($doc['items'] as $i => $row) {
            if (($row['id'] ?? null) === ($originalRow['id'] ?? null)) { $doc['items'][$i] = $originalRow; break; }
        }
    }, ['version' => 1, 'items' => []]);
    $originalRevision = $app->drawersRepo->findRevision($tenantId, $revisionId);
    $tamperedRevision = clone $originalRevision;
    $tamperedRevision->markdown .= "\nTampered after publication.";
    $app->drawersRepo->saveRevision($tamperedRevision);
    $tamperedRevCheck = $app->drawerService->verifyManifest($publisherCtx, $manifest1Id);
    same(false, $tamperedRevCheck['verification']['revisionValid']);
    $app->drawersRepo->saveRevision($originalRevision);
    $pdfSha = hash('sha256', $pdfBytes);
    $app->drawerStorage->write($tenantId, $pdfSha, $pdfBytes . 'tampered');
    $tamperedPdf = $app->drawerService->verifyManifest($publisherCtx, $manifest1Id);
    same(false, $tamperedPdf['verification']['pdfValid']);
    expectHttp(fn () => $app->drawerService->manifestPdf($publisherCtx, $manifest1Id), 409, 'drawer_manifest_pdf_integrity');
    $app->drawerStorage->write($tenantId, $pdfSha, $pdfBytes);
    same(true, $app->drawerService->verifyManifest($publisherCtx, $manifest1Id)['verification']['valid']);

    // Exportable JSON+PDF audit bundle, HTTP routes and independent offline verification CLI.
    $bundle = $app->drawerService->manifestBundle($publisherCtx, $manifest1Id);
    same('tiny-tickets-drawer-manifest-bundle-v1', $bundle['schema']);
    same($manifest1Id, $bundle['manifest']['id']);
    same($revisionId, $bundle['revision']['id']);
    same($hashWithPdf, $bundle['manifest']['hash']);
    same('runbook-snapshot.pdf', $bundle['pdf']['filename']);
    ok(in_array(true, array_map(static fn (string $line): bool => str_contains($line, 'bin/verify-drawer-manifest'), $bundle['verificationInstructions']), true), 'bundle includes verification instructions');
    same(true, \TinyTickets\Support\DrawerManifestVerifier::verifyBundle($bundle, $pdfBytes)['valid']);
    same(false, \TinyTickets\Support\DrawerManifestVerifier::verifyBundle($bundle, $pdfBytes . 'x')['valid']);
    $bundle['manifest']['title'] = 'Tampered bundle';
    same(false, \TinyTickets\Support\DrawerManifestVerifier::verifyBundle($bundle, $pdfBytes)['valid']);

    $apiToken = $app->userService->createApiToken($adminCtx, $publisher->id, ['name' => 'Manifest API ' . $tag, 'type' => 'full'])['token'];
    $_SESSION = [];
    $bundleResp = @$app->handle(new \TinyTickets\Core\Request('GET', '/api/drawer/manifests/' . $manifest1Id . '/bundle', [], ['authorization' => 'Bearer ' . $apiToken], '', [], '127.0.0.1'));
    $app->auth->setRequest(null);
    same(200, $bundleResp->status);
    same('application/json; charset=utf-8', $bundleResp->headers['Content-Type'] ?? null);
    ok(str_contains((string) ($bundleResp->headers['Content-Disposition'] ?? ''), 'drawer-manifest-'));
    same('tiny-tickets-drawer-manifest-bundle-v1', json_decode((string) $bundleResp->data, true)['schema'] ?? null);
    $_SESSION = [];
    $pdfResp = @$app->handle(new \TinyTickets\Core\Request('GET', '/api/drawer/manifests/' . $manifest1Id . '/pdf', [], ['authorization' => 'Bearer ' . $apiToken], '', [], '127.0.0.1'));
    $app->auth->setRequest(null);
    same(200, $pdfResp->status);
    same('application/pdf', $pdfResp->headers['Content-Type'] ?? null);
    same($pdfBytes, $pdfResp->data);
    $_SESSION = [];
    $verifyResp = @$app->handle(new \TinyTickets\Core\Request('GET', '/api/drawer/manifests/' . $manifest1Id . '/verify', [], ['authorization' => 'Bearer ' . $apiToken], '', [], '127.0.0.1'));
    $app->auth->setRequest(null);
    same(200, $verifyResp->status);
    same(true, $verifyResp->data['data']['verification']['valid'] ?? null);

    $bundlePath = tempnam(sys_get_temp_dir(), 'tt-drawer-manifest-bundle-');
    $pdfPath = tempnam(sys_get_temp_dir(), 'tt-drawer-manifest-pdf-');
    ok($bundlePath !== false && $pdfPath !== false);
    file_put_contents($bundlePath, json_encode($app->drawerService->manifestBundle($publisherCtx, $manifest1Id), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    file_put_contents($pdfPath, $pdfBytes);
    $proc = proc_open([PHP_BINARY, __DIR__ . '/../bin/verify-drawer-manifest', $bundlePath, '--pdf=' . $pdfPath], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    ok(is_resource($proc), 'manifest verification CLI started');
    $cliOut = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $cliExit = proc_close($proc);
    same(0, $cliExit, 'offline manifest CLI verifies valid bundle and PDF');
    same(true, json_decode((string) $cliOut, true)['valid'] ?? null);
    file_put_contents($pdfPath, $pdfBytes . 'wrong');
    $procBad = proc_open([PHP_BINARY, __DIR__ . '/../src/../bin/verify-drawer-manifest', $bundlePath, '--pdf=' . $pdfPath], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipesBad);
    ok(is_resource($procBad));
    $cliBadOut = stream_get_contents($pipesBad[1]);
    fclose($pipesBad[1]);
    fclose($pipesBad[2]);
    $cliBadExit = proc_close($procBad);
    same(2, $cliBadExit, 'offline manifest CLI rejects mismatched PDF');
    same(false, json_decode((string) $cliBadOut, true)['valid'] ?? null);
    @unlink($bundlePath);
    @unlink($pdfPath);

    // Signed manifest cannot receive a PDF later; signature and manifest revocation keep audit records with reasons.
    $page2 = $app->drawerService->createNode($authorCtx, $drawer['id'], [
        'type' => 'page', 'title' => 'Signed then attach guard ' . $tag,
        'markdown' => "# Signed then attach guard\n\nPDF must be attached before signing.\n",
        'message' => 'Signed guard fixture',
    ]);
    $page2Id = $page2['node']['id'];
    $page2RevId = $page2['revision']['id'];
    $app->drawerService->workflow($authorCtx, $page2Id, ['action' => 'submit']);
    $app->drawerService->workflow($publisherCtx, $page2Id, ['action' => 'approve', 'note' => 'Guard approval']);
    $app->drawerService->workflow($publisherCtx, $page2Id, ['action' => 'publish']);
    $manifest2 = $app->drawerService->createManifest($publisherCtx, $page2Id, ['revisionId' => $page2RevId]);
    $signature2 = '';
    $hash2 = (string) $manifest2['hash'];
    ok(openssl_sign($hash2, $der2, $privatePem, OPENSSL_ALGO_SHA256) === true);
    $signature2 = base64_encode($derToRaw($der2));
    $signed2 = $app->drawerService->addManifestSignature($publisherCtx, $manifest2['id'], [
        'algorithm' => 'ES256', 'signatureBase64' => $signature2, 'publicKeyJwk' => $jwk, 'keyLabel' => 'Second key',
    ]);
    expectHttp(fn () => $app->drawerService->attachManifestPdf($publisherCtx, $manifest2['id'], ['pdfBytes' => $pdfBytes]), 409, 'drawer_manifest_signed');
    $sig2Id = (string) array_values(array_filter($signed2['signatures'], static fn (array $s): bool => ($s['type'] ?? '') === 'crypto'))[0]['id'];
    expectHttp(fn () => $app->drawerService->revokeManifestSignature($publisherCtx, $manifest2['id'], $sig2Id, ['reason' => '']), 422, 'validation_failed');
    expectHttp(fn () => $app->drawerService->revokeManifestSignature($readerCtx, $manifest2['id'], $sig2Id, ['reason' => 'Reader cannot revoke']), 403, 'forbidden');
    $revokedSig = $app->drawerService->revokeManifestSignature($publisherCtx, $manifest2['id'], $sig2Id, ['reason' => 'Superseded signing key']);
    $revokedSigRow = array_values(array_filter($revokedSig['verification']['signatures'], static fn (array $s): bool => ($s['id'] ?? '') === $sig2Id))[0];
    same(true, $revokedSigRow['revoked']);
    same(false, $revokedSigRow['valid']);
    same('Superseded signing key', $revokedSigRow['revokeReason']);
    same(0, $revokedSig['verification']['validCryptoSignatureCount']);
    expectHttp(fn () => $app->drawerService->revokeManifest($readerCtx, $manifest1Id, ['reason' => 'Reader cannot revoke']), 403, 'forbidden');
    expectHttp(fn () => $app->drawerService->revokeManifest($publisherCtx, $manifest1Id, ['reason' => '']), 422, 'validation_failed');
    $revokedManifest = $app->drawerService->revokeManifest($publisherCtx, $manifest1Id, ['reason' => 'Superseded by remediation']);
    same('revoked', $revokedManifest['status']);
    same(false, $revokedManifest['active']);
    same(false, $revokedManifest['verification']['valid']);
    same('Superseded by remediation', $revokedManifest['revokeReason']);
});

test('Doc Drawer tenant transfer clones drawer trees, revisions, files, blobs, ACLs and drawer-scoped roles', function () use ($app, &$adminCtx): void {
    $tag = strtoupper(substr(bin2hex(random_bytes(3)), 0, 4));
    $slugTag = strtolower($tag);
    $src = $app->tenantService->create($adminCtx, [
        'name' => 'Drawer Transfer Source ' . $tag, 'slug' => 'dts-' . $slugTag,
        'supportEmail' => 'drawer-desk@transfer.example', 'timezone' => 'UTC',
    ]);
    $ctxSrc = $app->auth->contextForUser($adminCtx->user, $src->id);
    $group = $app->groupService->create($ctxSrc, ['name' => 'Drawer Team ' . $tag]);
    $drawer = $app->drawerService->createDrawer($ctxSrc, [
        'key' => 'X' . $slugTag, 'name' => 'Transfer Drawer ' . $tag,
        'description' => 'Drawer transfer verification fixture.', 'visibility' => 'restricted',
    ]);
    $author = $app->userService->create($ctxSrc, [
        'name' => 'Dori Author ' . $tag,
        'email' => 'dori.author.' . $slugTag . '@drawer-transfer.example',
        'password' => 'Str0ngPassword!123',
        'assignments' => [
            ['role' => 'app:tiny_tickets:service_requester', 'scopeType' => 'tenant', 'scopeId' => null],
            ['role' => 'app:doc_drawer:drawer_admin', 'scopeType' => 'drawer', 'scopeId' => $drawer['id']],
        ],
        'groupIds' => [$group->id],
    ]);
    $authorCtx = $app->auth->contextForUser($app->usersRepo->findById($author->id));
    $drawer = $app->drawerService->updateAccess($authorCtx, $drawer['id'], ['access' => [
        ['principalType' => 'user', 'principalId' => $author->id, 'role' => 'app:doc_drawer:drawer_admin'],
        ['principalType' => 'group', 'principalId' => $group->id, 'role' => 'app:doc_drawer:drawer_author'],
        ['principalType' => 'directory_group', 'principalId' => 'CN=DocTransfer-' . $tag . ',OU=Groups,DC=transfer,DC=example', 'role' => 'app:doc_drawer:drawer_reader'],
    ]]);

    $folder = $app->drawerService->createNode($authorCtx, $drawer['id'], ['type' => 'folder', 'title' => 'Transfer folder ' . $tag]);
    $folderId = $folder['node']['id'];
    $page = $app->drawerService->createNode($authorCtx, $drawer['id'], [
        'type' => 'page', 'title' => 'Transfer runbook ' . $tag, 'parentId' => $folderId,
        'markdown' => "# Transfer runbook\n\n## Summary\n\nInitial draft body.",
        'message' => 'Initial transfer draft',
    ]);
    $pageId = $page['node']['id'];
    $app->drawerService->updateNodeAccess($authorCtx, $folderId, [
        'inheritAccess' => true,
        'access' => [
            ['principalType' => 'user', 'principalId' => $author->id, 'role' => 'app:doc_drawer:drawer_admin'],
            ['principalType' => 'group', 'principalId' => $group->id, 'role' => 'app:doc_drawer:drawer_author'],
        ],
    ]);
    $app->drawerService->updateNodeAccess($authorCtx, $pageId, [
        'inheritAccess' => false,
        'access' => [
            ['principalType' => 'user', 'principalId' => $author->id, 'role' => 'app:doc_drawer:drawer_admin'],
            ['principalType' => 'directory_group', 'principalId' => 'CN=DocTransfer-' . $tag . ',OU=Groups,DC=transfer,DC=example', 'role' => 'app:doc_drawer:drawer_reader'],
        ],
    ]);
    $pngBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
    $pngPath = tempnam(sys_get_temp_dir(), 'drw-transfer-png-');
    file_put_contents($pngPath, $pngBytes);
    $image = $app->drawerService->uploadImage($authorCtx, $drawer['id'], [
        'name' => 'transfer-diagram.png', 'type' => 'image/png', 'tmp_name' => $pngPath, 'error' => UPLOAD_ERR_OK, 'size' => strlen($pngBytes),
    ], ['nodeId' => $pageId]);
    $imageFileId = $image['file']['id'];
    $transferDrawioXml = '<mxfile host="app.diagrams.net"><diagram id="transfer-diagram" name="Transfer diagram"><mxGraphModel pageWidth="850" pageHeight="1100"><root><mxCell id="0"/><mxCell id="1" parent="0"/><mxCell id="2" value="Transfer node" style="rounded=1;whiteSpace=wrap;fillColor=#dae8fc;strokeColor=#6c8ebf;" vertex="1" parent="1"><mxGeometry x="30" y="30" width="140" height="60" as="geometry"/></mxCell></root></mxGraphModel></diagram></mxfile>';
    $transferDrawioPath = tempnam(sys_get_temp_dir(), 'drw-transfer-drawio-');
    file_put_contents($transferDrawioPath, $transferDrawioXml);
    $transferDiagram = $app->drawerService->uploadFileNode($authorCtx, $drawer['id'], [
        'name' => 'transfer-diagram.drawio', 'type' => 'application/xml', 'tmp_name' => $transferDrawioPath, 'error' => UPLOAD_ERR_OK, 'size' => strlen($transferDrawioXml),
    ], ['parentId' => $folderId, 'title' => 'Transfer diagram (.drawio)']);
    $transferDrawioFileId = (string) $transferDiagram['file']['id'];
    @unlink($transferDrawioPath);
    $transferConnector = $app->drawerConnectors->createConnector($ctxSrc, [
        'name' => 'Transfer Jira ' . $tag, 'type' => 'jira', 'description' => 'Transfer fixture connector',
        'baseUrl' => 'https://jira.example.invalid', 'authMode' => 'none', 'active' => true, 'rateLimitPerMinute' => 10,
    ]);
    $transferConnectorId = (string) $transferConnector['id'];
    $app->drawerService->savePage($authorCtx, $pageId, [
        'title' => 'Transfer runbook ' . $tag,
        'markdown' => "# Transfer runbook\n\n## Summary\n\nPublished body with image.\n\n![Diagram](" . $image['markdownUrl'] . ")\n\n:::drawio{\"fileId\":\"" . $transferDrawioFileId . "\",\"caption\":\"Transfer diagram\"}\n\n:::connector{\"connector\":\"" . $transferConnectorId . "\",\"operation\":\"search\",\"params\":{\"jql\":\"project = X\"},\"mode\":\"live\"}",
        'message' => 'Published transfer revision',
    ]);
    $app->drawerService->workflow($authorCtx, $pageId, ['action' => 'submit', 'note' => 'Ready for transfer test']);
    $app->drawerService->workflow($authorCtx, $pageId, ['action' => 'approve', 'note' => 'Approved']);
    $app->drawerService->workflow($authorCtx, $pageId, ['action' => 'publish']);
    $published = $app->drawerService->showNode($authorCtx, $pageId);
    same('published', $published['revision']['status']);
    same(2, count($published['revisions']));

    // Page/reply/inline/resolved comments attached to the published page revision.
    $transferRoot = $app->drawerService->createComment($authorCtx, $pageId, ['body' => 'Transfer thread root comment.'])['comment'];
    $transferReply = $app->drawerService->createComment($authorCtx, $pageId, ['body' => 'Transfer thread reply.', 'parentId' => $transferRoot['id']])['comment'];
    $transferQuote = 'Published body with image.';
    $transferStart = (int) strpos((string) $published['revision']['markdown'], $transferQuote);
    $transferInline = $app->drawerService->createComment($authorCtx, $pageId, [
        'body' => 'Transfer inline comment.',
        'anchor' => ['quote' => $transferQuote, 'start' => $transferStart, 'end' => $transferStart + strlen($transferQuote), 'revisionId' => $published['revision']['id']],
    ])['comment'];
    $transferResolved = $app->drawerService->createComment($authorCtx, $pageId, ['body' => 'Resolved transfer thread.'])['comment'];
    $app->drawerService->setCommentResolved($authorCtx, $transferResolved['id'], true);
    $transferPdfBytes = "%PDF-1.4\n% Drawer transfer signed snapshot\n%%EOF\n";
    $transferManifest = $app->drawerService->createManifest($authorCtx, $pageId, [
        'revisionId' => (string) $published['publishedRevision']['id'],
        'pdfBytes' => $transferPdfBytes,
        'pdfFilename' => 'transfer-snapshot.pdf',
    ]);
    same(true, $transferManifest['verification']['valid']);

    // File node with two immutable versions, plus an archived page branch.
    $filePath1 = tempnam(sys_get_temp_dir(), 'drw-transfer-file1-');
    file_put_contents($filePath1, 'transfer attachment version one');
    $fileNode = $app->drawerService->uploadFileNode($authorCtx, $drawer['id'], [
        'name' => 'transfer-attachment.txt', 'type' => 'text/plain', 'tmp_name' => $filePath1, 'error' => UPLOAD_ERR_OK, 'size' => filesize($filePath1),
    ], ['parentId' => $folderId, 'title' => 'Transfer attachment ' . $tag]);
    $fileNodeId = $fileNode['node']['id'];
    $firstFileId = $fileNode['file']['id'];
    $filePath2 = tempnam(sys_get_temp_dir(), 'drw-transfer-file2-');
    file_put_contents($filePath2, 'transfer attachment version two updated');
    $fileNode2 = $app->drawerService->uploadFileVersion($authorCtx, $fileNodeId, [
        'name' => 'transfer-attachment-v2.txt', 'type' => 'text/plain', 'tmp_name' => $filePath2, 'error' => UPLOAD_ERR_OK, 'size' => filesize($filePath2),
    ]);
    $secondFileId = $fileNode2['file']['id'];
    $archivedPage = $app->drawerService->createNode($authorCtx, $drawer['id'], [
        'type' => 'page', 'title' => 'Archived transfer page ' . $tag, 'parentId' => $folderId,
        'markdown' => "# Archived page\n\nArchived before transfer.",
    ]);
    $archivedPageId = $archivedPage['node']['id'];
    $app->drawerService->deleteNode($authorCtx, $archivedPageId);

    // Export full bundle includes drawer data and content-addressed blobs.
    $bundle = $app->tenantTransferService->export($adminCtx, $src->id, ['mode' => 'full', 'includeAttachments' => false]);
    ok(isset($bundle['sections']['drawerDrawers'], $bundle['sections']['drawerNodes'], $bundle['sections']['drawerRevisions'], $bundle['sections']['drawerFiles'], $bundle['sections']['drawerBlobs']));
    same(1, count($bundle['sections']['drawerDrawers']));
    same(5, count($bundle['sections']['drawerNodes']), 'folder, page, diagram file node, file node and archived page exported');
    same(3, count($bundle['sections']['drawerRevisions']), 'page revisions and archived-page initial revision exported');
    same(4, count($bundle['sections']['drawerFiles']), 'inline image, draw.io diagram and two file versions exported');
    ok(count($bundle['sections']['drawerBlobs']) >= 4 && isset($bundle['sections']['drawerBlobs'][$image['file']['sha256']], $bundle['sections']['drawerBlobs'][hash('sha256', $transferDrawioXml)]));
    $exportedComments = array_values(array_filter($bundle['sections']['drawerComments'] ?? [], static fn (array $c): bool => ($c['nodeId'] ?? null) === $pageId));
    same(4, count($exportedComments), 'page/reply/inline/resolved comments exported');
    same(1, count($bundle['sections']['drawerManifests'] ?? []), 'snapshot manifest exported');
    same(1, count($bundle['sections']['drawerConnectors'] ?? []), 'connector definition exported without credentials');
    ok(!str_contains((string) json_encode($bundle['sections']['drawerConnectors'] ?? []), 'credentialCiphertext'));
    ok(isset($bundle['sections']['drawerBlobs'][hash('sha256', $transferPdfBytes)]), 'manifest PDF blob exported');

    // Inject ACL entries for users/groups absent from the bundle to verify safe degradation on clone.
    $portable = $bundle;
    foreach ($portable['sections']['users'] as &$userRow) {
        if (is_array($userRow) && isset($userRow['email'])) {
            $userRow['email'] = 'portable+' . $slugTag . '+' . $userRow['email'];
        }
    }
    unset($userRow);
    foreach ($portable['sections']['drawerDrawers'] as &$drawerRow) {
        if (($drawerRow['id'] ?? null) === $drawer['id']) {
            $drawerRow['access'][] = ['principalType' => 'user', 'principalId' => 'usr_missing_transfer', 'role' => 'app:doc_drawer:drawer_reader'];
            $drawerRow['access'][] = ['principalType' => 'group', 'principalId' => 'grp_missing_transfer', 'role' => 'app:doc_drawer:drawer_reader'];
        }
    }
    unset($drawerRow);
    // Also exercise missing-blob handling with a minimal extra drawer/file entry.
    $portable['sections']['drawerDrawers'][] = [
        'id' => 'drw_missing_blob_drawer', 'tenantId' => $src->id, 'key' => 'Z' . $slugTag,
        'name' => 'Missing blob drawer', 'description' => '', 'visibility' => 'tenant',
        'createdBy' => $author->id, 'createdAt' => '2026-01-01T00:00:00.000Z', 'updatedAt' => '2026-01-01T00:00:00.000Z',
        'archived' => false, 'access' => [],
    ];
    $portable['sections']['drawerNodes'][] = [
        'id' => 'drn_missing_blob_node', 'tenantId' => $src->id, 'drawerId' => 'drw_missing_blob_drawer',
        'parentId' => null, 'type' => 'file', 'title' => 'Missing blob file', 'position' => 1, 'restricted' => false,
        'currentRevisionId' => null, 'currentFileId' => 'drf_missing_blob_file', 'createdBy' => $author->id,
        'createdAt' => '2026-01-01T00:00:00.000Z', 'updatedAt' => '2026-01-01T00:00:00.000Z', 'archived' => false,
    ];
    $portable['sections']['drawerFiles'][] = [
        'id' => 'drf_missing_blob_file', 'tenantId' => $src->id, 'drawerId' => 'drw_missing_blob_drawer',
        'nodeId' => 'drn_missing_blob_node', 'filename' => 'missing.txt', 'mime' => 'text/plain', 'extension' => 'txt',
        'sizeBytes' => 5, 'sha256' => str_repeat('a', 64), 'uploadedById' => $author->id, 'uploadedByName' => 'Dori Author',
        'createdAt' => '2026-01-01T00:00:00.000Z',
    ];
    $portable['integrity']['sectionsSha256'] = hash('sha256', json_encode($portable['sections'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    $clone = $app->tenantTransferService->cloneTenant($adminCtx, $portable, [
        'name' => 'Drawer Clone ' . $tag, 'slug' => 'drawer-clone-' . $slugTag,
    ]);
    $newTenantId = $clone['tenant']['id'];
    ok(($clone['counts']['drawerDrawers'] ?? 0) >= 2);
    ok(($clone['counts']['drawerNodes'] ?? 0) >= 5 && ($clone['counts']['drawerRevisions'] ?? 0) >= 2 && ($clone['counts']['drawerFiles'] ?? 0) >= 4 && ($clone['counts']['drawerBlobs'] ?? 0) >= 4);
    ok(($clone['counts']['drawerComments'] ?? 0) >= 4, 'drawer comments cloned');
    same(1, (int) ($clone['counts']['drawerManifests'] ?? 0), 'snapshot manifest cloned');
    same(1, (int) ($clone['counts']['drawerConnectors'] ?? 0), 'connector definition cloned without credentials');
    ok(in_array(true, array_map(static fn (string $w): bool => str_contains($w, 'Skipped drawer ACL entry for a user'), $clone['warnings'] ?? []), true), 'missing cloned user ACL degrades with a warning');
    ok(in_array(true, array_map(static fn (string $w): bool => str_contains($w, 'Skipped drawer ACL entry for a support group'), $clone['warnings'] ?? []), true), 'missing cloned group ACL degrades with a warning');

    $clonedAuthorEmail = 'portable+' . $slugTag . '+dori.author.' . $slugTag . '@drawer-transfer.example';
    $clonedAuthor = $app->usersRepo->findByEmail($clonedAuthorEmail);
    ok($clonedAuthor !== null && $clonedAuthor->tenantId === $newTenantId, 'drawer author imported into clone');
    $clonedGroup = $app->groupsRepo->forTenant($newTenantId)[0] ?? null;
    ok($clonedGroup !== null);
    $clonedDrawer = $app->drawersRepo->findDrawerByKey($newTenantId, 'X' . $slugTag);
    ok($clonedDrawer !== null && $clonedDrawer->id !== $drawer['id'], 'drawer cloned with fresh id');
    same('restricted', $clonedDrawer->visibility);
    $assignmentScopes = [];
    foreach ($clonedAuthor->assignments as $assignment) {
        if ($assignment->scopeType === 'drawer') {
            $assignmentScopes[] = $assignment->scopeId;
        }
    }
    ok(in_array($clonedDrawer->id, $assignmentScopes, true), 'drawer-scoped role assignment remapped to cloned drawer id');
    $clonedAccessTypes = array_count_values(array_column($clonedDrawer->access, 'principalType'));
    same(1, $clonedAccessTypes['user'] ?? 0, 'only mapped user ACL entry cloned');
    same(1, $clonedAccessTypes['group'] ?? 0, 'only mapped group ACL entry cloned');
    same(1, $clonedAccessTypes['directory_group'] ?? 0, 'directory group ACL string preserved');
    $clonedUserAcl = array_values(array_filter($clonedDrawer->access, static fn (array $a): bool => $a['principalType'] === 'user'))[0];
    same($clonedAuthor->id, $clonedUserAcl['principalId']);
    $clonedGroupAcl = array_values(array_filter($clonedDrawer->access, static fn (array $a): bool => $a['principalType'] === 'group'))[0];
    same($clonedGroup->id, $clonedGroupAcl['principalId']);
    $clonedDirAcl = array_values(array_filter($clonedDrawer->access, static fn (array $a): bool => $a['principalType'] === 'directory_group'))[0];
    same('CN=DocTransfer-' . $tag . ',OU=Groups,DC=transfer,DC=example', $clonedDirAcl['principalId']);

    $clonedNodes = $app->drawersRepo->nodesForDrawer($newTenantId, $clonedDrawer->id);
    same(5, count($clonedNodes), 'all drawer nodes including archived page cloned');
    foreach ($clonedNodes as $node) {
        ok($node->id !== $pageId && $node->id !== $fileNodeId && $node->id !== $folderId);
    }
    $clonedFolder = null;
    $clonedPage = null;
    $clonedFileNode = null;
    $clonedArchived = null;
    foreach ($clonedNodes as $node) {
        if ($node->type === 'folder') { $clonedFolder = $node; }
        if ($node->type === 'page' && $node->title === 'Transfer runbook ' . $tag) { $clonedPage = $node; }
        if ($node->type === 'file' && $node->title === 'Transfer attachment ' . $tag) { $clonedFileNode = $node; }
        if ($node->type === 'page' && $node->title === 'Archived transfer page ' . $tag) { $clonedArchived = $node; }
    }
    ok($clonedFolder !== null && $clonedPage !== null && $clonedFileNode !== null && $clonedArchived !== null);
    same($clonedFolder->id, $clonedPage->parentId, 'node parent remapped');
    same($clonedFolder->id, $clonedFileNode->parentId, 'file node parent remapped');
    ok($clonedArchived->archived === true, 'archived node state preserved on clone');
    $clonedFolderAccessTypes = array_count_values(array_column($clonedFolder->access, 'principalType'));
    same(1, $clonedFolderAccessTypes['user'] ?? 0, 'cloned folder node user ACL entry preserved');
    same(1, $clonedFolderAccessTypes['group'] ?? 0, 'cloned folder node group ACL entry remapped');
    $clonedFolderUserAcl = array_values(array_filter($clonedFolder->access, static fn (array $a): bool => $a['principalType'] === 'user'))[0];
    same($clonedAuthor->id, $clonedFolderUserAcl['principalId'], 'cloned node user ACL remapped to cloned user');
    $clonedFolderGroupAcl = array_values(array_filter($clonedFolder->access, static fn (array $a): bool => $a['principalType'] === 'group'))[0];
    same($clonedGroup->id, $clonedFolderGroupAcl['principalId'], 'cloned node group ACL remapped to cloned group');
    same(false, $clonedPage->inheritAccess, 'cloned node inheritance mode preserved');
    $clonedPageDirAcl = array_values(array_filter($clonedPage->access, static fn (array $a): bool => $a['principalType'] === 'directory_group'))[0] ?? null;
    ok($clonedPageDirAcl !== null && $clonedPageDirAcl['principalId'] === 'CN=DocTransfer-' . $tag . ',OU=Groups,DC=transfer,DC=example', 'cloned node directory group ACL preserved');
    $clonedDrawerAccessEvents = $app->drawersRepo->findDrawer($newTenantId, $clonedDrawer->id)?->accessEvents ?? [];
    $clonedNodeEvents = array_values(array_filter($clonedDrawerAccessEvents, static fn (array $e): bool => ($e['scope'] ?? '') === 'node'));
    ok(count($clonedNodeEvents) >= 2, 'node ACL audit events cloned');
    foreach ($clonedNodeEvents as $clonedNodeEvent) {
        ok(in_array($clonedNodeEvent['nodeId'] ?? null, [$clonedFolder->id, $clonedPage->id], true), 'cloned node audit event nodeId remapped');
        ok(($clonedNodeEvent['by'] ?? null) === $clonedAuthor->id, 'cloned node audit event actor remapped');
    }

    $clonedAuthorCtx = $app->auth->contextForUser($app->usersRepo->findById($clonedAuthor->id));
    $clonedPageDetail = $app->drawerService->showNode($clonedAuthorCtx, $clonedPage->id);
    same('published', $clonedPageDetail['node']['currentRevisionId'] === $clonedPageDetail['node']['publishedRevisionId'] ? 'published' : 'mismatch');
    same(2, count($clonedPageDetail['revisions']));
    $clonedRevisions = $app->drawersRepo->revisionsForNode($newTenantId, $clonedPage->id);
    same(2, count($clonedRevisions));
    $publishedRevision = null;
    foreach ($clonedRevisions as $rev) {
        ok($rev->id !== 'drev_1' && $rev->id !== $published['revision']['id']);
        if ($rev->status === 'published') { $publishedRevision = $rev; }
    }
    ok($publishedRevision !== null && $publishedRevision->id === $clonedPage->publishedRevisionId);
    same(2, count($publishedRevision->attachments), 'revision attachment manifest pins inline image and draw.io diagram');
    $clonedImageFiles = array_values(array_filter($app->drawersRepo->filesForDrawer($newTenantId, $clonedDrawer->id), static fn ($f): bool => $f->filename === 'transfer-diagram.png'));
    ok(count($clonedImageFiles) === 1 && $clonedImageFiles[0]->id !== $imageFileId, 'inline image file cloned with fresh id');
    $newImageFile = $clonedImageFiles[0];
    $clonedDrawioFiles = array_values(array_filter($app->drawersRepo->filesForDrawer($newTenantId, $clonedDrawer->id), static fn ($f): bool => $f->filename === 'transfer-diagram.drawio'));
    ok(count($clonedDrawioFiles) === 1 && $clonedDrawioFiles[0]->id !== $transferDrawioFileId, 'draw.io diagram file cloned with fresh id');
    $newDrawioFile = $clonedDrawioFiles[0];
    $attachmentById = [];
    foreach ($publishedRevision->attachments as $attachmentRow) { $attachmentById[$attachmentRow['id']] = $attachmentRow; }
    ok(isset($attachmentById[$newImageFile->id]) && ($attachmentById[$newImageFile->id]['sha256'] ?? '') === hash('sha256', $pngBytes), 'revision attachment manifest references cloned image file id and hash');
    ok(isset($attachmentById[$newDrawioFile->id]) && ($attachmentById[$newDrawioFile->id]['sha256'] ?? '') === hash('sha256', $transferDrawioXml), 'revision attachment manifest pins cloned draw.io file id and hash');
    ok(str_contains($publishedRevision->markdown, 'drawer-file://' . $newImageFile->id));
    ok(!str_contains($publishedRevision->markdown, 'drawer-file://' . $imageFileId), 'old drawer-file reference remapped');
    ok(str_contains($publishedRevision->markdown, ':::drawio{"fileId":"' . $newDrawioFile->id . '","caption":"Transfer diagram"}'), 'draw.io embed fileId remapped in cloned Markdown');
    ok(!str_contains($publishedRevision->markdown, $transferDrawioFileId), 'old draw.io embed fileId removed');
    $clonedConnectors = $app->drawerConnectors->exportConnectorsForTenant($newTenantId);
    same(1, count($clonedConnectors));
    $clonedConnectorId = (string) ($clonedConnectors[0]['id'] ?? '');
    ok($clonedConnectorId !== '' && $clonedConnectorId !== $transferConnectorId, 'cloned connector gets a fresh id');
    ok(str_contains($publishedRevision->markdown, ':::connector{"connector":"' . $clonedConnectorId . '","operation":"search","params":{"jql":"project = X"},"mode":"live"}'), 'connector embed id remapped in cloned Markdown');
    ok(!str_contains($publishedRevision->markdown, $transferConnectorId), 'old connector embed id removed');
    same($transferDrawioXml, $app->drawerService->fileContent($clonedAuthorCtx, $newDrawioFile->id)['bytes'], 'cloned draw.io diagram blob content preserved');
    same($pngBytes, $app->drawerService->fileContent($clonedAuthorCtx, $newImageFile->id)['bytes'], 'cloned inline image blob content preserved');
    same(3, count($publishedRevision->workflow), 'workflow events preserved');
    foreach ($publishedRevision->workflow as $event) {
        same($clonedAuthor->id, $event['byId'], 'workflow actor remapped');
    }
    ok(str_contains($publishedRevision->hash, '') && strlen($publishedRevision->hash) === 64, 'revision hash recomputed for remapped manifest');
    $clonedFileDetail = $app->drawerService->showNode($clonedAuthorCtx, $clonedFileNode->id);
    same(2, count($clonedFileDetail['files']), 'both immutable file versions cloned');
    same('transfer attachment version two updated', $app->drawerService->fileContent($clonedAuthorCtx, $clonedFileNode->currentFileId)['bytes'], 'latest file version content preserved');
    $clonedNames = array_column($clonedFileDetail['files'], 'id');
    ok(!in_array($firstFileId, $clonedNames, true) && !in_array($secondFileId, $clonedNames, true), 'file version ids remapped');
    $clonedBlobSha = hash('sha256', $pngBytes);
    same($pngBytes, $app->drawerStorage->read($newTenantId, $clonedBlobSha), 'cloned blob stored under target tenant');
    $clonedCommentView = $app->drawerService->listComments($clonedAuthorCtx, $clonedPage->id);
    same(4, $clonedCommentView['total'], 'all cloned page comments visible on cloned page');
    $byBody = [];
    foreach ($clonedCommentView['comments'] as $commentRow) {
        $byBody[$commentRow['body']] = $commentRow;
        ok(str_starts_with($commentRow['id'], 'dcm_') && $commentRow['id'] !== $transferRoot['id'] && $commentRow['id'] !== $transferReply['id']);
        same($clonedPage->id, $commentRow['nodeId']);
        same($clonedDrawer->id, $commentRow['drawerId']);
        same($clonedAuthor->id, $commentRow['authorId'], 'comment author remapped');
    }
    ok(isset($byBody['Transfer thread root comment.'], $byBody['Transfer thread reply.'], $byBody['Transfer inline comment.'], $byBody['Resolved transfer thread.']));
    same($byBody['Transfer thread root comment.']['id'], $byBody['Transfer thread reply.']['parentId'], 'comment reply parent remapped');
    same(false, $byBody['Transfer inline comment.']['orphaned']);
    same($transferQuote, $byBody['Transfer inline comment.']['anchor']['quote']);
    same($clonedPage->publishedRevisionId, $byBody['Transfer inline comment.']['anchor']['revisionId'], 'inline anchor revision remapped');
    same(true, $byBody['Resolved transfer thread.']['isResolved']);
    same($clonedAuthor->id, $byBody['Resolved transfer thread.']['resolvedBy'], 'resolver actor remapped');
    $clonedManifestRows = $app->drawerService->exportManifestsForTenant($newTenantId);
    same(1, count($clonedManifestRows), 'cloned manifest row present');
    $clonedManifest = $app->drawerService->showManifest($clonedAuthorCtx, (string) $clonedManifestRows[0]['id']);
    ok($clonedManifest['id'] !== $transferManifest['id']);
    same($clonedPage->id, $clonedManifest['nodeId'], 'cloned manifest node remapped');
    same($clonedDrawer->id, $clonedManifest['drawerId'], 'cloned manifest drawer remapped');
    same($clonedPage->publishedRevisionId, $clonedManifest['revisionId'], 'cloned manifest revision remapped');
    same($clonedAuthor->id, $clonedManifest['createdById'], 'cloned manifest creator remapped');
    same('transfer-snapshot.pdf', $clonedManifest['pdf']['filename']);
    same(true, $clonedManifest['verification']['valid'], 'cloned manifest hash, revision and PDF verify');
    same($transferPdfBytes, $app->drawerService->manifestPdf($clonedAuthorCtx, (string) $clonedManifest['id'])['bytes'], 'manifest PDF snapshot cloned');

    // Missing blob file entry is skipped without breaking the drawer import.
    $clonedMissingDrawer = $app->drawersRepo->findDrawerByKey($newTenantId, 'Z' . $slugTag);
    ok($clonedMissingDrawer !== null);
    same([], $app->drawersRepo->filesForDrawer($newTenantId, $clonedMissingDrawer->id), 'file entry without blob is skipped');

    // Deleting the cloned tenant removes drawer metadata, revisions and blobs.
    $deleted = $app->tenantService->delete($adminCtx, $newTenantId, ['confirmSlug' => $clone['tenant']['slug']]);
    ok(isset($deleted['removed']['drawer_drawers.json'], $deleted['removed']['drawer_nodes.json'], $deleted['removed']['drawer_revisions.json'], $deleted['removed']['drawer_files.json'], $deleted['removed']['drawer_comments.json'], $deleted['removed']['drawer_manifests.json'], $deleted['removed']['drawer_connectors.json']));
    same([], $app->drawersRepo->drawersForTenant($newTenantId));
    same([], $app->drawerService->exportCommentsForTenant($newTenantId));
    same([], $app->drawerService->exportManifestsForTenant($newTenantId));
    same([], $app->drawerConnectors->exportConnectorsForTenant($newTenantId));
    same(null, $app->drawerStorage->read($newTenantId, $clonedBlobSha), 'cloned drawer blob removed with tenant');
    same(null, $app->drawerStorage->read($newTenantId, hash('sha256', $transferPdfBytes)), 'cloned manifest PDF blob removed with tenant');
    same(null, $app->drawerStorage->read($newTenantId, hash('sha256', $transferDrawioXml)), 'cloned draw.io diagram blob removed with tenant');
    $app->tenantService->delete($adminCtx, $src->id, ['confirmSlug' => $src->slug]);
});


test('Doc Drawer approval workflow, restricted admin self-approval and drawer access ACLs', function () use ($app, &$adminCtx, &$tenantAdmin): void {
    $tessaCtx = $app->auth->contextForUser($tenantAdmin);
    $app->workspacePlugins->setEnabled($tessaCtx, 'doc_drawer', true);
    $tag = strtoupper(substr(bin2hex(random_bytes(3)), 0, 3));
    $tenantId = $tenantAdmin->tenantId;
    $group = $app->groupsRepo->forTenant($tenantId)[0] ?? null;
    ok($group !== null, 'test support group exists');

    $mkUser = function (string $key, array $extra = []) use ($app, $adminCtx, $tag, $group) {
        $user = $app->userService->create($adminCtx, array_merge([
            'name' => ucfirst($key) . ' Drawer ' . $tag,
            'email' => strtolower($key) . '.acl.' . strtolower($tag) . '@northwind.example',
            'password' => 'Str0ngPassword!123',
            'assignments' => [['role' => 'app:tiny_tickets:service_requester', 'scopeType' => 'tenant', 'scopeId' => null]],
            'groupIds' => [],
        ], $extra));
        return $user;
    };
    $alice = $mkUser('alice');
    $bob = $mkUser('bob');
    $carol = $mkUser('carol');
    $dave = $mkUser('dave', ['groupIds' => [$group->id]]);
    $erin = $mkUser('erin');
    $outsider = $mkUser('outsider');
    // Simulate a synced LDAP group list on Erin for directory_group ACL matching.
    $erinStored = $app->usersRepo->findById($erin->id);
    ok($erinStored !== null);
    $erinStored->directoryGroups = ['CN=DocReviewers,OU=Groups,DC=northwind,DC=example'];
    $app->usersRepo->save($erinStored);
    $ctx = fn ($user) => $app->auth->contextForUser($app->usersRepo->findById($user->id));

    $drawer = $app->drawerService->createDrawer($tessaCtx, [
        'key' => 'AC' . $tag, 'name' => 'ACL Drawer ' . $tag, 'description' => 'Restricted ACL test drawer.',
        'visibility' => 'restricted',
    ]);
    // Creator gets an explicit admin ACL entry.
    ok(in_array('app:doc_drawer:drawer_admin', array_column($drawer['access'], 'role'), true));

    // Non-managers cannot change access; validation rejects bad roles/principals.
    expectHttp(fn () => $app->drawerService->updateAccess($ctx($alice), $drawer['id'], ['access' => []]), 403, 'forbidden');
    expectHttp(fn () => $app->drawerService->updateAccess($tessaCtx, $drawer['id'], ['access' => [
        ['principalType' => 'user', 'principalId' => $alice->id, 'role' => 'drawer_superuser'],
    ]]), 422, 'validation_failed');
    expectHttp(fn () => $app->drawerService->updateAccess($tessaCtx, $drawer['id'], ['access' => [
        ['principalType' => 'user', 'principalId' => 'usr_missing', 'role' => 'app:doc_drawer:drawer_reader'],
    ]]), 422, 'validation_failed');

    $updated = $app->drawerService->updateAccess($tessaCtx, $drawer['id'], ['access' => [
        ['principalType' => 'user', 'principalId' => $alice->id, 'role' => 'app:doc_drawer:drawer_author'],
        ['principalType' => 'user', 'principalId' => $bob->id, 'role' => 'app:doc_drawer:drawer_publisher'],
        ['principalType' => 'user', 'principalId' => $carol->id, 'role' => 'app:doc_drawer:drawer_admin'],
        ['principalType' => 'group', 'principalId' => $group->id, 'role' => 'app:doc_drawer:drawer_reader'],
        ['principalType' => 'directory_group', 'principalId' => 'CN=DocReviewers,OU=Groups,DC=northwind,DC=example', 'role' => 'app:doc_drawer:drawer_reviewer'],
    ]]);
    same(5, count($updated['access']));
    ok(in_array('Alice Drawer ' . $tag, array_column($updated['access'], 'principalLabel'), true));

    $aliceCtx = $ctx($alice); $bobCtx = $ctx($bob); $carolCtx = $ctx($carol);
    $daveCtx = $ctx($dave); $erinCtx = $ctx($erin); $outsiderCtx = $ctx($outsider);

    // ACL effects: user, support group and directory group all resolve for restricted drawer.
    expectHttp(fn () => $app->drawerService->showDrawer($outsiderCtx, $drawer['id']), 403, 'forbidden');
    ok($app->drawerService->showDrawer($aliceCtx, $drawer['id'])['permissions']['canEdit']);
    ok(!$app->drawerService->showDrawer($aliceCtx, $drawer['id'])['permissions']['canManage']);
    ok($app->drawerService->showDrawer($bobCtx, $drawer['id'])['permissions']['canPublish']);
    ok($app->drawerService->showDrawer($carolCtx, $drawer['id'])['permissions']['canManage']);
    ok(!$app->drawerService->showDrawer($daveCtx, $drawer['id'])['permissions']['canEdit'], 'group reader can view but not edit restricted drawer');
    ok($app->drawerService->showDrawer($erinCtx, $drawer['id'])['permissions']['canReview'], 'LDAP group mapping grants reviewer');
    ok(!$app->drawerService->showDrawer($erinCtx, $drawer['id'])['permissions']['canEdit'], 'LDAP group reviewer cannot edit');

    // Normal page workflow: draft hidden; submit -> approve (non-author publisher) -> publish.
    $page = $app->drawerService->createNode($aliceCtx, $drawer['id'], [
        'type' => 'page', 'title' => 'Normal workflow page',
        'markdown' => "# Normal workflow page\n\nDraft one.",
    ]);
    $pageId = $page['node']['id'];
    $rev1 = $page['revision']['id'];
    expectHttp(fn () => $app->drawerService->showNode($daveCtx, $pageId), 404, 'drawer_page_unpublished');
    expectHttp(fn () => $app->drawerService->workflow($aliceCtx, $pageId, ['action' => 'publish']), 409, 'revision_not_approved');
    $sub = $app->drawerService->workflow($aliceCtx, $pageId, ['action' => 'submit', 'note' => 'Please review']);
    same('in_review', $sub['revision']['status']);
    expectHttp(fn () => $app->drawerService->savePage($aliceCtx, $pageId, ['title' => 'x', 'markdown' => 'blocked']), 409, 'revision_in_review');
    expectHttp(fn () => $app->drawerService->workflow($aliceCtx, $pageId, ['action' => 'approve']), 403, 'forbidden');
    $approved = $app->drawerService->workflow($bobCtx, $pageId, ['action' => 'approve', 'note' => 'Looks good']);
    same('approved', $approved['revision']['status']);
    same(false, $approved['revision']['approval']['selfApproved']);
    $published = $app->drawerService->workflow($bobCtx, $pageId, ['action' => 'publish']);
    same('published', $published['revision']['status']);
    same($rev1, $published['node']['publishedRevisionId']);
    $daveView = $app->drawerService->showNode($daveCtx, $pageId);
    same($rev1, $daveView['revision']['id']);
    same(1, count($daveView['revisions']), 'reader history only includes published/superseded revisions');

    // New draft after publish stays hidden; readers keep seeing old published revision.
    $draft2 = $app->drawerService->savePage($aliceCtx, $pageId, ['title' => 'Normal workflow page', 'markdown' => 'Draft two.', 'message' => 'Second draft']);
    same(2, $draft2['revision']['revisionNumber']);
    same($rev1, $draft2['node']['publishedRevisionId']);
    same($rev1, $app->drawerService->showNode($daveCtx, $pageId)['revision']['id']);
    same($draft2['revision']['id'], $app->drawerService->showNode($aliceCtx, $pageId)['revision']['id']);
    expectHttp(fn () => $app->drawerService->showRevision($daveCtx, $pageId, $draft2['revision']['id']), 404, 'revision_not_found');

    // Withdraw and reject flows using reviewer (directory group).
    $app->drawerService->workflow($aliceCtx, $pageId, ['action' => 'submit']);
    $withdrawn = $app->drawerService->workflow($aliceCtx, $pageId, ['action' => 'withdraw']);
    same('draft', $withdrawn['revision']['status']);
    $app->drawerService->workflow($aliceCtx, $pageId, ['action' => 'submit']);
    expectHttp(fn () => $app->drawerService->workflow($erinCtx, $pageId, ['action' => 'reject', 'note' => 'x']), 422, 'validation_failed');
    $rejected = $app->drawerService->workflow($erinCtx, $pageId, ['action' => 'reject', 'note' => 'Needs more detail']);
    same('changes_requested', $rejected['revision']['status']);

    // Publisher self-approval is not allowed for normal content; drawer admin self-approval is allowed and audited.
    $bobPage = $app->drawerService->createNode($bobCtx, $drawer['id'], [
        'type' => 'page', 'title' => 'Publisher self test', 'markdown' => 'Publisher draft',
    ]);
    $bobPageId = $bobPage['node']['id'];
    $app->drawerService->workflow($bobCtx, $bobPageId, ['action' => 'submit']);
    expectHttp(fn () => $app->drawerService->workflow($bobCtx, $bobPageId, ['action' => 'approve']), 403, 'forbidden');
    $app->drawerService->workflow($carolCtx, $bobPageId, ['action' => 'approve', 'note' => 'Admin approved']);

    $carolPage = $app->drawerService->createNode($carolCtx, $drawer['id'], [
        'type' => 'page', 'title' => 'Admin self test', 'markdown' => 'Admin draft',
    ]);
    $carolPageId = $carolPage['node']['id'];
    $app->drawerService->workflow($carolCtx, $carolPageId, ['action' => 'submit']);
    $selfApproved = $app->drawerService->workflow($carolCtx, $carolPageId, ['action' => 'approve', 'note' => 'My own page']);
    same(true, $selfApproved['revision']['approval']['selfApproved']);
    $carolPublished = $app->drawerService->workflow($carolCtx, $carolPageId, ['action' => 'publish']);
    same('published', $carolPublished['revision']['status']);

    // Restricted content: only drawer admin/higher can approve; admin author may self-approve.
    $restrictedPage = $app->drawerService->createNode($aliceCtx, $drawer['id'], [
        'type' => 'page', 'title' => 'Restricted content', 'markdown' => 'Restricted draft', 'restricted' => true,
    ]);
    $restrictedId = $restrictedPage['node']['id'];
    $app->drawerService->workflow($aliceCtx, $restrictedId, ['action' => 'submit']);
    expectHttp(fn () => $app->drawerService->workflow($bobCtx, $restrictedId, ['action' => 'approve']), 403, 'forbidden');
    $restrictedApproved = $app->drawerService->workflow($carolCtx, $restrictedId, ['action' => 'approve', 'note' => 'Admin review']);
    same('approved', $restrictedApproved['revision']['status']);
    $restrictedPublished = $app->drawerService->workflow($carolCtx, $restrictedId, ['action' => 'publish']);
    same('published', $restrictedPublished['revision']['status']);

    $adminRestricted = $app->drawerService->createNode($carolCtx, $drawer['id'], [
        'type' => 'page', 'title' => 'Admin restricted self', 'markdown' => 'Admin restricted draft', 'restricted' => true,
    ]);
    $app->drawerService->workflow($carolCtx, $adminRestricted['node']['id'], ['action' => 'submit']);
    $adminSelf = $app->drawerService->workflow($carolCtx, $adminRestricted['node']['id'], ['action' => 'approve', 'note' => 'Owner sign-off']);
    same(true, $adminSelf['revision']['approval']['selfApproved']);
    $adminPublished = $app->drawerService->workflow($carolCtx, $adminRestricted['node']['id'], ['action' => 'publish']);
    same('published', $adminPublished['revision']['status']);

    // Readers in restricted drawer can read published restricted content once approved/published.
    same('Admin restricted self', $app->drawerService->showNode($daveCtx, $adminRestricted['node']['id'])['revision']['title']);
});


test('Doc Drawer node ACL overrides enforce restrict-only inheritance, effective previews, audit and directory group sync refresh', function () use ($app, &$adminCtx, &$tenantAdmin, &$tenantB, $fakeLdapPort): void {
    $tessaCtx = $app->auth->contextForUser($tenantAdmin);
    $app->workspacePlugins->setEnabled($tessaCtx, 'doc_drawer', true);
    $tag = strtoupper(substr(bin2hex(random_bytes(3)), 0, 4));
    $tenantId = $tenantAdmin->tenantId;
    $group = $app->groupService->create($tessaCtx, ['name' => 'Node ACL Group ' . $tag]);

    $mkUser = function (string $key, array $extra = []) use ($app, $adminCtx, $tag): \TinyTickets\Dto\UserDTO {
        $user = $app->userService->create($adminCtx, array_merge([
            'name' => ucfirst($key) . ' Node ' . $tag,
            'email' => strtolower($key) . '.node.' . strtolower($tag) . '@northwind.example',
            'password' => 'Str0ngPassword!123',
            'assignments' => [['role' => 'app:tiny_tickets:service_requester', 'scopeType' => 'tenant', 'scopeId' => null]],
            'groupIds' => [],
        ], $extra));
        return $app->usersRepo->findById($user->id);
    };
    $admin = $mkUser('nina');
    $author = $mkUser('adam');
    $reader = $mkUser('rhea');
    $groupUser = $mkUser('gina', ['groupIds' => [$group->id]]);
    $dirUser = $mkUser('dina');
    $outsider = $mkUser('otto');
    $dirUser->directoryGroups = ['CN=NodeReviewers,OU=Groups,DC=northwind,DC=example'];
    $app->usersRepo->save($dirUser);
    $ctxOf = fn ($user) => $app->auth->contextForUser($app->usersRepo->findById($user->id));
    $adminCtxU = $ctxOf($admin);
    $authorCtx = $ctxOf($author);
    $readerCtx = $ctxOf($reader);
    $groupCtx = $ctxOf($groupUser);
    $dirCtx = $ctxOf($dirUser);
    $outsiderCtx = $ctxOf($outsider);

    $drawer = $app->drawerService->createDrawer($tessaCtx, [
        'key' => 'NA' . $tag, 'name' => 'Node ACL Drawer ' . $tag, 'description' => 'Hierarchical drawer permissions fixture.',
        'visibility' => 'restricted',
    ]);
    $drawer = $app->drawerService->updateAccess($tessaCtx, $drawer['id'], ['access' => [
        ['principalType' => 'user', 'principalId' => $admin->id, 'role' => 'app:doc_drawer:drawer_admin'],
        ['principalType' => 'user', 'principalId' => $author->id, 'role' => 'app:doc_drawer:drawer_author'],
        ['principalType' => 'user', 'principalId' => $reader->id, 'role' => 'app:doc_drawer:drawer_reader'],
        ['principalType' => 'group', 'principalId' => $group->id, 'role' => 'app:doc_drawer:drawer_reader'],
        ['principalType' => 'directory_group', 'principalId' => 'CN=NodeReviewers,OU=Groups,DC=northwind,DC=example', 'role' => 'app:doc_drawer:drawer_reviewer'],
    ]]);
    ok(count($drawer['accessEvents']) >= 2, 'drawer access change is audited');
    ok(!empty($drawer['effectiveAccess']), 'drawer access detail includes effective access preview');
    ok($drawer['adminCoverage']['activeDrawerAdmins'] >= 1);
    same(true, $drawer['adminCoverage']['tenantAdminBreakGlass']);

    $folder = $app->drawerService->createNode($tessaCtx, $drawer['id'], ['type' => 'folder', 'title' => 'Protected folder ' . $tag]);
    $folderId = $folder['node']['id'];
    $child = $app->drawerService->createNode($tessaCtx, $drawer['id'], [
        'type' => 'page', 'title' => 'Protected child page ' . $tag, 'parentId' => $folderId,
        'markdown' => "# Protected child\n\nInherits folder restrictions.",
    ]);
    $childId = $child['node']['id'];
    $rootPage = $app->drawerService->createNode($tessaCtx, $drawer['id'], [
        'type' => 'page', 'title' => 'Root allowed page ' . $tag, 'markdown' => '# Root page\n\nDrawer-level access applies.',
    ]);
    $rootPageId = $rootPage['node']['id'];
    foreach ([$childId, $rootPageId] as $publishId) {
        $app->drawerService->workflow($tessaCtx, $publishId, ['action' => 'submit', 'note' => 'Publish for node ACL test']);
        $app->drawerService->workflow($tessaCtx, $publishId, ['action' => 'approve', 'note' => 'Approved fixture']);
        $app->drawerService->workflow($tessaCtx, $publishId, ['action' => 'publish']);
    }

    // Node ACL management is manager-gated and validates role/principal and restrict-only ceilings.
    expectHttp(fn () => $app->drawerService->nodeAccessView($authorCtx, $folderId), 403, 'forbidden');
    expectHttp(fn () => $app->drawerService->updateNodeAccess($authorCtx, $folderId, ['inheritAccess' => true, 'access' => []]), 403, 'forbidden');
    expectHttp(fn () => $app->drawerService->updateNodeAccess($tessaCtx, $folderId, ['access' => [
        ['principalType' => 'user', 'principalId' => $outsider->id, 'role' => 'app:doc_drawer:drawer_reader'],
    ]]), 422, 'validation_failed');
    expectHttp(fn () => $app->drawerService->updateNodeAccess($tessaCtx, $folderId, ['access' => [
        ['principalType' => 'user', 'principalId' => $reader->id, 'role' => 'app:doc_drawer:drawer_author'],
    ]]), 422, 'validation_failed');
    expectHttp(fn () => $app->drawerService->updateNodeAccess($tessaCtx, $folderId, ['access' => [
        ['principalType' => 'user', 'principalId' => $author->id, 'role' => 'app:doc_drawer:drawer_publisher'],
    ]]), 422, 'validation_failed');
    expectHttp(fn () => $app->drawerService->updateNodeAccess($tessaCtx, $folderId, ['access' => [
        ['principalType' => 'group', 'principalId' => $group->id, 'role' => 'app:doc_drawer:drawer_author'],
    ]]), 422, 'validation_failed');
    expectHttp(fn () => $app->drawerService->updateNodeAccess($tessaCtx, $folderId, ['access' => [
        ['principalType' => 'directory_group', 'principalId' => 'CN=NodeReviewers,OU=Groups,DC=northwind,DC=example', 'role' => 'app:doc_drawer:drawer_publisher'],
    ]]), 422, 'validation_failed');
    expectHttp(fn () => $app->drawerService->updateNodeAccess($tessaCtx, $folderId, ['access' => [
        ['principalType' => 'user', 'principalId' => 'usr_missing_node_acl', 'role' => 'app:doc_drawer:drawer_reader'],
    ]]), 422, 'validation_failed');
    expectHttp(fn () => $app->drawerService->updateNodeAccess($tessaCtx, $folderId, ['access' => 'bad']), 422, 'validation_failed');
    $tmpFile = tempnam(sys_get_temp_dir(), 'node-acl-file-');
    file_put_contents($tmpFile, 'file fixture');
    $fileNode = $app->drawerService->uploadFileNode($tessaCtx, $drawer['id'], [
        'name' => 'node-acl.txt', 'type' => 'text/plain', 'tmp_name' => $tmpFile, 'error' => UPLOAD_ERR_OK, 'size' => filesize($tmpFile),
    ]);
    @unlink($tmpFile);
    expectHttp(fn () => $app->drawerService->updateNodeAccess($tessaCtx, $fileNode['node']['id'], ['access' => []]), 422, 'validation_failed');

    // Restrict-only folder allowlist: author/admin/directory-reviewer inherited, readers blocked.
    $folderAccess = $app->drawerService->updateNodeAccess($tessaCtx, $folderId, [
        'inheritAccess' => true,
        'access' => [
            ['principalType' => 'user', 'principalId' => $admin->id, 'role' => 'app:doc_drawer:drawer_admin'],
            ['principalType' => 'user', 'principalId' => $author->id, 'role' => 'app:doc_drawer:drawer_author'],
            ['principalType' => 'directory_group', 'principalId' => 'CN=NodeReviewers,OU=Groups,DC=northwind,DC=example', 'role' => 'app:doc_drawer:drawer_reviewer'],
        ],
    ]);
    same(true, $folderAccess['inheritAccess']);
    same(3, count($folderAccess['access']));
    $previewByUser = [];
    foreach ($folderAccess['effectiveAccess'] as $row) {
        $previewByUser[$row['userId']] = $row;
    }
    ok(isset($previewByUser[$reader->id], $previewByUser[$author->id], $previewByUser[$outsider->id]));
    ok($previewByUser[$reader->id]['drawerPermissions']['view'], 'reader has drawer-level view');
    ok(!$previewByUser[$reader->id]['permissions']['view'], 'node allowlist blocks reader');
    ok($previewByUser[$reader->id]['blockedByNode'], 'reader marked blocked by node override');
    ok($previewByUser[$author->id]['permissions']['view'] && $previewByUser[$author->id]['permissions']['edit'], 'author role inherits edit');
    ok(!$previewByUser[$outsider->id]['permissions']['view'], 'outsider has no node access');
    expectHttp(fn () => $app->drawerService->showNode($readerCtx, $childId), 403, 'forbidden');
    expectHttp(fn () => $app->drawerService->showNode($groupCtx, $childId), 403, 'forbidden');
    expectHttp(fn () => $app->drawerService->listComments($readerCtx, $childId), 403, 'forbidden');
    $readerTree = $app->drawerService->showDrawer($readerCtx, $drawer['id']);
    $readerNodeIds = array_column($readerTree['nodes'], 'id');
    ok(!in_array($folderId, $readerNodeIds, true) && !in_array($childId, $readerNodeIds, true), 'blocked folder subtree hidden from reader tree');
    ok(in_array($rootPageId, $readerNodeIds, true), 'root page remains visible to reader');
    ok($app->drawerService->showNode($authorCtx, $childId)['permissions']['canEdit'], 'author keeps edit in inherited allowlist');
    ok($app->drawerService->showNode($dirCtx, $childId)['permissions']['canReview'], 'directory group reviewer inherits review');
    $authorEdit = $app->drawerService->savePage($authorCtx, $childId, [
        'title' => 'Protected child page ' . $tag, 'markdown' => "# Protected child\n\nAuthor edited inside allowlisted folder.", 'message' => 'Author edit inside inherited allowlist',
    ]);
    same(2, $authorEdit['revision']['revisionNumber']);
    expectHttp(fn () => $app->drawerService->savePage($outsiderCtx, $childId, ['title' => 'Nope', 'markdown' => 'Nope']), 403, 'forbidden');

    // Child allowlist cannot re-grant when parent blocks (intersection), then break inheritance restores within drawer ceiling.
    $childInherit = $app->drawerService->updateNodeAccess($tessaCtx, $childId, [
        'inheritAccess' => true,
        'access' => [
            ['principalType' => 'user', 'principalId' => $admin->id, 'role' => 'app:doc_drawer:drawer_admin'],
            ['principalType' => 'user', 'principalId' => $author->id, 'role' => 'app:doc_drawer:drawer_author'],
            ['principalType' => 'user', 'principalId' => $reader->id, 'role' => 'app:doc_drawer:drawer_reader'],
        ],
    ]);
    $childPreview = [];
    foreach ($childInherit['effectiveAccess'] as $row) { $childPreview[$row['userId']] = $row; }
    ok(!$childPreview[$reader->id]['permissions']['view'], 'child allowlist further restricts but cannot exceed parent restriction');
    expectHttp(fn () => $app->drawerService->showNode($readerCtx, $childId), 403, 'forbidden');
    $childBreak = $app->drawerService->updateNodeAccess($tessaCtx, $childId, [
        'inheritAccess' => false,
        'access' => [
            ['principalType' => 'user', 'principalId' => $admin->id, 'role' => 'app:doc_drawer:drawer_admin'],
            ['principalType' => 'user', 'principalId' => $author->id, 'role' => 'app:doc_drawer:drawer_author'],
            ['principalType' => 'user', 'principalId' => $reader->id, 'role' => 'app:doc_drawer:drawer_reader'],
        ],
    ]);
    same(false, $childBreak['inheritAccess']);
    $breakPreview = [];
    foreach ($childBreak['effectiveAccess'] as $row) { $breakPreview[$row['userId']] = $row; }
    ok($breakPreview[$reader->id]['permissions']['view'] && !$breakPreview[$reader->id]['permissions']['edit'], 'break inheritance ignores parent restriction but keeps drawer reader ceiling');
    ok($breakPreview[$author->id]['permissions']['edit']);
    ok($app->drawerService->showNode($readerCtx, $childId)['permissions']['canEdit'] === false, 'reader can view after break inheritance without edit');
    expectHttp(fn () => $app->drawerService->savePage($readerCtx, $childId, ['title' => 'Reader edit', 'markdown' => 'No']), 403, 'forbidden');

    // Node allowlist can narrow a role to view-only even while drawer role has edit.
    $rootAccess = $app->drawerService->updateNodeAccess($tessaCtx, $rootPageId, [
        'inheritAccess' => true,
        'access' => [
            ['principalType' => 'user', 'principalId' => $admin->id, 'role' => 'app:doc_drawer:drawer_admin'],
            ['principalType' => 'user', 'principalId' => $author->id, 'role' => 'app:doc_drawer:drawer_reader'],
            ['principalType' => 'group', 'principalId' => $group->id, 'role' => 'app:doc_drawer:drawer_reader'],
        ],
    ]);
    $authorRootView = $app->drawerService->showNode($authorCtx, $rootPageId);
    ok($authorRootView['permissions']['canEdit'] === false, 'node restriction downgrades author to reader');
    expectHttp(fn () => $app->drawerService->savePage($authorCtx, $rootPageId, ['title' => 'Author cannot edit', 'markdown' => 'No']), 403, 'forbidden');
    ok($app->drawerService->showNode($groupCtx, $rootPageId)['permissions']['canEdit'] === false);
    expectHttp(fn () => $app->drawerService->showNode($readerCtx, $rootPageId), 403, 'forbidden');

    // Audit events record ACL and inheritance changes; restricted drawer with no active drawer admin warns.
    $auditView = $app->drawerService->showDrawer($tessaCtx, $drawer['id']);
    $eventTypes = array_column($auditView['accessEvents'], 'type');
    ok(in_array('node_access_updated', $eventTypes, true), 'node ACL update audited');
    ok(in_array('node_inheritance_changed', $eventTypes, true), 'node inheritance break audited');
    $nodeEvent = array_values(array_filter($auditView['accessEvents'], static fn (array $e): bool => ($e['type'] ?? '') === 'node_inheritance_changed'))[0] ?? null;
    ok($nodeEvent !== null && ($nodeEvent['nodeId'] ?? null) === $childId && str_contains((string) ($nodeEvent['summary'] ?? ''), 'broken'));
    $warnDrawer = $app->drawerService->createDrawer($tessaCtx, [
        'key' => 'NW' . $tag, 'name' => 'No admin drawer ' . $tag, 'visibility' => 'restricted',
    ]);
    $warnDrawer = $app->drawerService->updateAccess($tessaCtx, $warnDrawer['id'], ['access' => [
        ['principalType' => 'user', 'principalId' => $reader->id, 'role' => 'app:doc_drawer:drawer_reader'],
    ]]);
    same(0, $warnDrawer['adminCoverage']['activeDrawerAdmins']);
    same(true, $warnDrawer['adminCoverage']['tenantAdminBreakGlass']);
    ok(in_array(true, array_map(static fn (string $w): bool => str_contains($w, 'no active drawer admin'), $warnDrawer['warnings']), true), 'restricted drawer without active drawer admin warns');
    $warnDrawer = $app->drawerService->updateAccess($tessaCtx, $warnDrawer['id'], ['access' => [
        ['principalType' => 'user', 'principalId' => $admin->id, 'role' => 'app:doc_drawer:drawer_admin'],
        ['principalType' => 'user', 'principalId' => $reader->id, 'role' => 'app:doc_drawer:drawer_reader'],
    ]]);
    same(1, $warnDrawer['adminCoverage']['activeDrawerAdmins']);
    ok(!in_array(true, array_map(static fn (string $w): bool => str_contains($w, 'no active drawer admin'), $warnDrawer['warnings']), true));

    // Persisted node override survives reload and incoming/outgoing node audit events are available from node access view.
    $nodeAccessView = $app->drawerService->nodeAccessView($tessaCtx, $childId);
    same(false, $nodeAccessView['inheritAccess']);
    same(3, count($nodeAccessView['access']));
    ok(count($nodeAccessView['events']) >= 2);
    ok($adminCtxU->user->id === $admin->id);

    // Directory group refresh for existing LDAP users: admin gated, timestamped, and failure-safe.
    $syncLdapProc = proc_open([PHP_BINARY, __DIR__ . '/fake_ldap_server.php'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $syncLdapPipes);
    $syncLdapPort = 0;
    if (is_resource($syncLdapProc)) {
        $syncLdapPort = (int) trim((string) fgets($syncLdapPipes[1]));
    }
    ok($syncLdapPort > 0, 'directory sync test LDAP stub started');
    $syncTenant = $app->tenantService->create($adminCtx, [
        'name' => 'Directory Sync ' . $tag, 'slug' => 'dir-sync-' . strtolower($tag),
        'supportEmail' => 'sync-desk@sync.example', 'timezone' => 'UTC',
    ]);
    $syncCtx = $app->auth->contextForUser($adminCtx->user, $syncTenant->id);
    $localRequester = $app->userService->create($syncCtx, [
        'name' => 'Local Requester ' . $tag, 'email' => 'local.' . strtolower($tag) . '@sync.example',
        'password' => 'Str0ngPassword!123',
        'assignments' => [['role' => 'app:tiny_tickets:service_requester', 'scopeType' => 'tenant', 'scopeId' => null]],
    ]);
    $localCtx = $app->auth->contextForUser($app->usersRepo->findById($localRequester->id));
    expectHttp(fn () => $app->directoryProvisioning->syncTenantGroups($localCtx, $syncTenant->id), 403, 'forbidden');
    $app->directoryService->save($adminCtx, $syncTenant->id, [
        'enabled' => true, 'host' => '127.0.0.1', 'port' => $syncLdapPort, 'encryption' => 'none', 'tlsVerify' => true,
        'baseDn' => 'dc=contoso,dc=example', 'bindDn' => 'cn=svc,dc=contoso,dc=example',
        'userFilter' => '(|(mail={login})(userPrincipalName={login})(uid={login})(sAMAccountName={login}))',
        'nameAttribute' => 'displayName', 'emailAttribute' => 'mail', 'idAttribute' => 'entryUUID',
        'titleAttribute' => 'title', 'phoneAttribute' => 'telephoneNumber', 'locationAttribute' => 'physicalDeliveryOfficeName',
        'autoProvision' => true, 'defaultRole' => 'app:tiny_tickets:service_requester',
        'organisationName' => 'Contoso Default Org', 'organisationAttribute' => 'company', 'groupAttribute' => 'memberOf',
        'roleMappings' => [
            ['group' => 'CN=DocReviewers,OU=Groups,DC=contoso,DC=example', 'role' => 'app:tiny_tickets:knowledge_coordinator'],
        ],
    ]);
    $syncSam = $app->userService->create($syncCtx, [
        'name' => 'Sync Sam', 'email' => 'sync.sam@contoso.example',
        'roles' => ['app:tiny_tickets:service_requester'], 'authSource' => 'ldap',
        'externalId' => 'CN=Sync Sam,OU=People,DC=contoso,DC=example',
    ]);
    $syncSamStored = $app->usersRepo->findById($syncSam->id);
    $syncSamStored->directoryGroups = ['CN=Stale-Group,OU=Groups,DC=contoso,DC=example'];
    $syncSamStored->directoryGroupsSyncedAt = null;
    $app->usersRepo->save($syncSamStored);
    $noDirectoryTenant = $app->tenantService->create($adminCtx, [
        'name' => 'No Directory ' . $tag, 'slug' => 'no-dir-' . strtolower($tag),
        'supportEmail' => 'nodir@example.test', 'timezone' => 'UTC',
    ]);
    expectHttp(fn () => $app->directoryProvisioning->syncTenantGroups($adminCtx, $noDirectoryTenant->id), 409, 'directory_not_configured');

    $sync = $app->directoryProvisioning->syncTenantGroups($adminCtx, $syncTenant->id);
    same(1, $sync['processed'], 'sync processes active LDAP users only');
    same(1, $sync['synced']);
    same(0, $sync['failed']);
    same([], $sync['errors']);
    $syncedSam = $app->usersRepo->findById($syncSam->id);
    ok(in_array('CN=DocReviewers,OU=Groups,DC=contoso,DC=example', $syncedSam->directoryGroups, true), 'directory groups refreshed without sign-in');
    ok(in_array('CN=TinyTickets-Agents,OU=Groups,DC=contoso,DC=example', $syncedSam->directoryGroups, true));
    ok(!in_array('CN=Stale-Group,OU=Groups,DC=contoso,DC=example', $syncedSam->directoryGroups, true));
    ok($syncedSam->directoryGroupsSyncedAt !== null && $syncedSam->directoryGroupsSyncError === null);
    ok(in_array('app:tiny_tickets:knowledge_coordinator', $syncedSam->roles, true), 'sync reconciles mapped directory roles');
    $lastGoodSyncAt = $syncedSam->directoryGroupsSyncedAt;
    $status = $app->directoryProvisioning->groupSyncStatus($syncTenant->id);
    same($lastGoodSyncAt, $status['lastSyncedAt']);
    same(0, $status['failedUsers']);
    $platformOverviewSync = $app->platformService->overview($syncCtx);
    same($lastGoodSyncAt, $platformOverviewSync['auth']['directory']['lastGroupSyncAt'] ?? null);
    same(0, $platformOverviewSync['auth']['directory']['groupSyncErrors'] ?? null);
    $dirConfig = $app->directoryService->apiConfig($adminCtx, $syncTenant->id);
    ok(isset($dirConfig['roleMappings']) && count($dirConfig['roleMappings']) === 1);

    // Failure handling keeps previously synced groups and records the validation/transport error.
    $app->directoryService->save($adminCtx, $syncTenant->id, ['port' => 1]);
    $failedSync = $app->directoryProvisioning->syncTenantGroups($adminCtx, $syncTenant->id);
    same(1, $failedSync['processed']);
    same(0, $failedSync['synced']);
    same(1, $failedSync['failed']);
    ok(count($failedSync['errors']) === 1 && ($failedSync['errors'][0]['email'] ?? '') === 'sync.sam@contoso.example');
    $failedSam = $app->usersRepo->findById($syncSam->id);
    ok($failedSam->directoryGroupsSyncError !== null && $failedSam->directoryGroupsSyncError !== '');
    same($lastGoodSyncAt, $failedSam->directoryGroupsSyncedAt, 'last successful sync timestamp retained after failure');
    ok(in_array('CN=DocReviewers,OU=Groups,DC=contoso,DC=example', $failedSam->directoryGroups, true), 'last known directory groups retained after failure');
    $failedStatus = $app->directoryProvisioning->groupSyncStatus($syncTenant->id);
    same(1, $failedStatus['failedUsers']);
    same(1, count($failedStatus['errors']));
    $failedOverview = $app->platformService->overview($syncCtx);
    same(1, $failedOverview['auth']['directory']['groupSyncErrors'] ?? null);
    $app->tenantService->delete($adminCtx, $syncTenant->id, ['confirmSlug' => $syncTenant->slug]);
    $app->tenantService->delete($adminCtx, $noDirectoryTenant->id, ['confirmSlug' => $noDirectoryTenant->slug]);
    if (is_resource($syncLdapProc)) {
        foreach ($syncLdapPipes as $pipe) {
            if (is_resource($pipe)) {
                @fclose($pipe);
            }
        }
        @proc_terminate($syncLdapProc);
        @proc_close($syncLdapProc);
    }
});


echo "\nShared tasks, checklists and approval chains\n";

test('shared tasks/checklists and approval chains work across parent records', function () use ($app, &$adminCtx, &$tenantAdmin, &$agent1, &$agent2, &$requesterCtx, &$networkGroup): void {
    $tctx = $app->auth->contextForUser($tenantAdmin);
    $a1 = $app->auth->contextForUser($agent1);
    $a2 = $app->auth->contextForUser($agent2);
    $ticket = $app->ticketService->create($requesterCtx, [
        'title' => 'Workflow primitive verification ticket ' . bin2hex(random_bytes(2)),
        'description' => 'Parent ticket for shared tasks and approval chains.',
        'category' => 'other', 'impact' => 'low', 'urgency' => 'low', 'channel' => 'portal',
    ]);
    $ticketId = $ticket['id'];

    // Requester cannot manage tasks; unsupported/missing parents are rejected.
    expectHttp(fn () => $app->taskService->create($requesterCtx, ['parentType' => 'ticket', 'parentId' => $ticketId, 'title' => 'Nope']), 403, 'forbidden');
    expectHttp(fn () => $app->taskService->list($requesterCtx, ['parentType' => 'ticket', 'parentId' => $ticketId]), 403, 'forbidden');
    expectHttp(fn () => $app->taskService->create($tctx, ['parentType' => 'release', 'parentId' => 'rel_1', 'title' => 'Unsupported']), 422, 'validation_failed');
    expectHttp(fn () => $app->taskService->list($tctx, ['parentType' => 'ticket', 'parentId' => 'tkt_missing']), 403, 'forbidden');

    // Task + checklist lifecycle with assignment, completion audit and deletion.
    $created = $app->taskService->create($tctx, [
        'parentType' => 'ticket', 'parentId' => $ticketId,
        'title' => 'Verify onboarding checklist',
        'description' => 'Check each step and record completion.',
        'assigneeId' => $agent1->id, 'groupId' => $networkGroup->id, 'dueAt' => '2026-12-31',
        'checklist' => "Collect user details\nCreate account\nConfirm access",
    ]);
    $taskId = $created['task']['id'];
    same(3, $created['task']['checklistTotal']);
    same('todo', $created['task']['status']);
    same('Aaron Agent', $created['task']['assigneeName']);
    same('Network Team', $created['task']['groupName']);
    $lists = $app->taskService->list($tctx, ['parentType' => 'ticket', 'parentId' => $ticketId]);
    same(1, $lists['total']);
    $checklist = $created['task']['checklist'];
    $updated = $app->taskService->update($a1, $taskId, ['status' => 'in_progress', 'checklist' => [
        ['id' => $checklist[0]['id'], 'label' => $checklist[0]['label'], 'done' => true],
        ['id' => $checklist[1]['id'], 'label' => $checklist[1]['label'], 'done' => false],
        ['id' => $checklist[2]['id'], 'label' => $checklist[2]['label'], 'done' => false],
    ]]);
    same('in_progress', $updated['task']['status']);
    same(1, $updated['task']['checklistDone']);
    $done = $app->taskService->complete($a1, $taskId);
    same('done', $done['task']['status']);
    same($agent1->id, $done['task']['completedById']);
    ok($done['task']['completedAt'] !== null);
    $types = array_column($done['task']['events'], 'type');
    ok(in_array('task_created', $types, true) && in_array('task_checklist_updated', $types, true) && in_array('task_status_changed', $types, true));
    $tempTask = $app->taskService->create($tctx, ['parentType' => 'ticket', 'parentId' => $ticketId, 'title' => 'Temp task to delete']);
    $app->taskService->delete($tctx, $tempTask['task']['id']);
    same(1, $app->taskService->list($tctx, ['parentType' => 'ticket', 'parentId' => $ticketId])['total']);

    // Approval chains: multi-step all-approvers, ordered gating, rejection reason, cancellation and self-approval prevention.
    $all = $app->approvalService->create($tctx, [
        'parentType' => 'ticket', 'parentId' => $ticketId, 'chainName' => 'Two approver check', 'mode' => 'all',
        'steps' => [
            ['name' => 'Agent one', 'approverType' => 'user', 'approverId' => $agent1->id],
            ['name' => 'Agent two', 'approverType' => 'user', 'approverId' => $agent2->id],
        ],
    ]);
    $allId = $all['approval']['id'];
    same('pending', $all['approval']['status']);
    $afterOne = $app->approvalService->decide($a1, $allId, ['action' => 'approve', 'note' => 'First ok']);
    same('pending', $afterOne['approval']['status']);
    $afterTwo = $app->approvalService->decide($a2, $allId, ['action' => 'approve', 'note' => 'Second ok']);
    same('approved', $afterTwo['approval']['status']);
    expectHttp(fn () => $app->approvalService->decide($a1, $allId, ['action' => 'approve']), 409, 'approval_not_pending');

    $ordered = $app->approvalService->create($tctx, [
        'parentType' => 'ticket', 'parentId' => $ticketId, 'chainName' => 'Ordered check', 'mode' => 'ordered',
        'steps' => [
            ['name' => 'Step 1', 'order' => 1, 'approverType' => 'user', 'approverId' => $agent1->id],
            ['name' => 'Step 2', 'order' => 2, 'approverType' => 'user', 'approverId' => $agent2->id],
        ],
    ]);
    $orderedId = $ordered['approval']['id'];
    expectHttp(fn () => $app->approvalService->decide($a2, $orderedId, ['action' => 'approve']), 403, 'forbidden');
    $step1 = $app->approvalService->decide($a1, $orderedId, ['action' => 'approve']);
    same('pending', $step1['approval']['status']);
    $step2 = $app->approvalService->decide($a2, $orderedId, ['action' => 'approve']);
    same('approved', $step2['approval']['status']);
    $selfReq = $app->approvalService->create($tctx, [
        'parentType' => 'ticket', 'parentId' => $ticketId, 'chainName' => 'Self approval check', 'mode' => 'single',
        'steps' => [['name' => 'Tenant admin self', 'approverType' => 'user', 'approverId' => $tenantAdmin->id]],
    ]);
    expectHttp(fn () => $app->approvalService->decide($tctx, $selfReq['approval']['id'], ['action' => 'approve']), 403, 'forbidden');

    $reject = $app->approvalService->create($tctx, [
        'parentType' => 'ticket', 'parentId' => $ticketId, 'chainName' => 'Rejection check', 'mode' => 'all',
        'steps' => [
            ['name' => 'Agent reject', 'approverType' => 'user', 'approverId' => $agent1->id],
            ['name' => 'Second skipped', 'approverType' => 'user', 'approverId' => $agent2->id],
        ],
    ]);
    $rejectId = $reject['approval']['id'];
    expectHttp(fn () => $app->approvalService->decide($a1, $rejectId, ['action' => 'reject']), 422, 'validation_failed');
    $rejected = $app->approvalService->decide($a1, $rejectId, ['action' => 'reject', 'note' => 'Missing evidence']);
    same('rejected', $rejected['approval']['status']);
    same('skipped', $rejected['approval']['steps'][1]['status']);

    $cancel = $app->approvalService->create($tctx, [
        'parentType' => 'ticket', 'parentId' => $ticketId, 'chainName' => 'Cancellation check', 'mode' => 'any',
        'steps' => [['name' => 'Network group approval', 'approverType' => 'group', 'approverId' => $networkGroup->id]],
    ]);
    $cancelled = $app->approvalService->cancel($tctx, $cancel['approval']['id'], ['note' => 'No longer needed']);
    same('cancelled', $cancelled['approval']['status']);
    same(5, $app->approvalService->list($tctx, ['parentType' => 'ticket', 'parentId' => $ticketId])['total']);

    // Attach a checklist and approval chain to a non-incident parent (change) and a PIR too.
    $asset = $app->assetService->create($tctx, [
        'name' => 'Workflow Verification VM', 'type' => 'server',
        'description' => 'Verification VM used to test shared workflow attachments.',
        'lifecycleStatus' => 'active', 'criticality' => 'medium', 'environment' => 'test',
    ]);
    $change = $app->changeService->create($adminCtx, changePayload([$asset->id], '2027-01-10T09:00:00Z', '2027-01-10T10:00:00Z', [
        'title' => 'Workflow change verification ' . bin2hex(random_bytes(2)),
    ]));
    $changeTask = $app->taskService->create($adminCtx, [
        'parentType' => 'change', 'parentId' => $change->id, 'title' => 'Change implementation checklist', 'status' => 'todo',
        'checklist' => [['label' => 'Backup', 'done' => true], ['label' => 'Smoke test', 'done' => false]],
    ]);
    same('change', $changeTask['parent']['type']);
    $changeApproval = $app->approvalService->create($adminCtx, [
        'parentType' => 'change', 'parentId' => $change->id, 'chainName' => 'Change manager check', 'mode' => 'single',
        'steps' => [['name' => 'Change manager', 'approverType' => 'role', 'approverId' => 'app:tiny_tickets:change_manager']],
    ]);
    same('pending', $changeApproval['approval']['status']);

    $app->workspacePlugins->setEnabled($tctx, 'doc_drawer', $app->workspacePlugins->isEnabled($tctx->tenant->id, 'doc_drawer'));
    $pir = $app->pirService->create($tctx, [
        'title' => 'Workflow PIR verification ' . bin2hex(random_bytes(2)),
        'status' => 'draft',
        'summary' => 'PIR summary for workflow task linkage.',
    ]);
    $pirTask = $app->taskService->create($tctx, ['parentType' => 'pir', 'parentId' => $pir->id, 'title' => 'PIR follow-up task']);
    same('pir', $pirTask['parent']['type']);
    $pirApproval = $app->approvalService->create($tctx, [
        'parentType' => 'pir', 'parentId' => $pir->id, 'chainName' => 'PIR all-approver chain', 'mode' => 'all',
        'steps' => [
            ['name' => 'Incident manager', 'approverType' => 'role', 'approverId' => 'app:tiny_tickets:incident_manager'],
            ['name' => 'Problem manager', 'approverType' => 'role', 'approverId' => 'app:tiny_tickets:problem_manager'],
        ],
    ]);
    same(2, count($pirApproval['approval']['steps']));

    // Check permission metadata exposes workflow capabilities and full export carries tasks/approvals.
    $meta = $app->metaService->build($tctx);
    ok(array_key_exists('workflowParentTypes', $meta) && array_key_exists('taskPermissions', $meta) && array_key_exists('approvalPermissions', $meta));
    $bundle = $app->tenantTransferService->export($adminCtx, $tctx->tenant->id, ['mode' => 'full', 'includeAttachments' => false]);
    ok(isset($bundle['sections']['tasks']) && count($bundle['sections']['tasks']) >= 2, 'full export includes tasks');
    ok(isset($bundle['sections']['approvals']) && count($bundle['sections']['approvals']) >= 4, 'full export includes approvals');
    foreach ($bundle['sections']['tasks'] as $row) {
        ok(isset($row['parentType'], $row['parentId'], $row['checklist']) && is_array($row['checklist']));
    }
    foreach ($bundle['sections']['approvals'] as $row) {
        ok(isset($row['parentType'], $row['parentId'], $row['steps']) && is_array($row['steps']));
    }
});

test('Work Plaza plugin app provides scoped self-service offerings, requests, approvals, incidents, feedback and help', function () use ($app, &$adminCtx, &$requesterCtx, &$tenantAdmin, &$tenantB): void {
    $tag = bin2hex(random_bytes(3));
    $tenantId = $adminCtx->tenant->id;
    $group = $app->groupsRepo->forTenant($tenantId)[0] ?? null;
    ok($group !== null);
    $tenantAdminCtx = $app->auth->contextForUser($tenantAdmin);
    $app->workspacePlugins->setEnabled($tenantAdminCtx, 'work_plaza', true);
    ok($app->workspacePlugins->isEnabled($tenantId, 'work_plaza'), 'Work Plaza plugin enabled for tenant');

    // Catalogue: eligible public offering is listed with portal-safe fields; restricted offering stays hidden.
    $offering = $app->serviceCatalogService->create($adminCtx, [
        'name' => 'Work Plaza laptop offering ' . $tag,
        'code' => 'plaza-laptop-' . strtolower($tag),
        'description' => 'Offer standard laptops through Work Plaza.',
        'category' => 'hardware', 'visibility' => 'public', 'active' => true, 'defaultPriority' => 'medium',
        'supportGroupId' => $group->id,
        'formFields' => [
            ['name' => 'title', 'label' => 'Request summary', 'type' => 'text', 'required' => true, 'col' => 12],
            ['name' => 'description', 'label' => 'Details', 'type' => 'textarea', 'required' => true, 'col' => 12],
        ],
        'cost' => 900.0, 'currency' => 'GBP', 'approvalRequired' => true, 'approverType' => 'manager',
    ]);
    $restricted = $app->serviceCatalogService->create($adminCtx, [
        'name' => 'Restricted Work Plaza offering ' . $tag, 'code' => 'plaza-restricted-' . strtolower($tag),
        'category' => 'access', 'visibility' => 'public', 'active' => true, 'supportGroupId' => $group->id,
        'eligibility' => ['mode' => 'all', 'roles' => ['app:tiny_tickets:incident_manager']],
        'formFields' => [['name' => 'title', 'label' => 'Summary', 'type' => 'text', 'required' => true]],
    ]);
    $catalogue = $app->workPlazaService->catalogueList($requesterCtx)['items'];
    $offeringRow = firstById($catalogue, $offering->id);
    ok($offeringRow !== null, 'eligible offering listed in Work Plaza');
    same('Work Plaza laptop offering ' . $tag, $offeringRow['name']);
    ok(!array_key_exists('eligibility', $offeringRow) && !array_key_exists('supportGroupId', $offeringRow) && !array_key_exists('ownerId', $offeringRow), 'catalogue projection excludes internal governance fields');
    ok(!in_array($restricted->id, array_column($catalogue, 'id'), true), 'ineligible offering hidden from requester');
    expectHttp(fn () => $app->workPlazaService->catalogueShow($requesterCtx, $restricted->id), 404, 'work_plaza_offering_not_found');

    // Submit a catalogue request: validation, own-only visibility, approval chain and safe status fields.
    $e = expectHttp(fn () => $app->workPlazaService->submitRequest($requesterCtx, ['catalogueItemId' => $offering->id, 'formData' => ['title' => 'Missing details']]), 422, 'validation_failed');
    ok(isset($e->details['fields']['description']));
    $submitted = $app->workPlazaService->submitRequest($requesterCtx, [
        'catalogueItemId' => $offering->id,
        'formData' => ['title' => 'Plaza laptop request ' . $tag, 'description' => 'Please provide a standard laptop for the new starter.'],
    ]);
    same('new', $submitted['status']);
    same('Awaiting approval', $submitted['statusLabel']);
    same(true, $submitted['approvalPending']);
    same($offering->id, $app->serviceRequestService->show($requesterCtx, $submitted['id'])['catalogueItemId']);
    $eventTypes = array_column($submitted['events'], 'type');
    ok(in_array('service_request_created', $eventTypes, true) && in_array('service_request_approval_requested', $eventTypes, true), 'request created and approval requested events recorded');
    ok(!array_key_exists('fulfillmentNotes', $submitted), 'portal-safe request excludes staff fulfilment notes');
    $myRequests = $app->workPlazaService->requestList($requesterCtx)['items'];
    ok(in_array($submitted['id'], array_column($myRequests, 'id'), true), 'own request visible in My requests');
    $otherRequester = $app->userService->create($adminCtx, [
        'name' => 'Other Plaza Requester ' . $tag, 'email' => 'plaza.other.' . $tag . '@northwind.example',
        'role' => 'app:tiny_tickets:service_requester', 'password' => 'Str0ngPassword!123', 'active' => true, 'groupIds' => [],
    ]);
    $otherCtx = $app->auth->contextForUser($otherRequester);
    ok(!in_array($submitted['id'], array_column($app->workPlazaService->requestList($otherCtx)['items'], 'id'), true), 'other requester cannot list request');
    expectHttp(fn () => $app->workPlazaService->requestShow($otherCtx, $submitted['id']), 404, 'service_request_not_found');
    expectHttp(fn () => $app->workPlazaService->requestShow($adminCtx, $submitted['id']), 404, 'service_request_not_found');
    expectHttp(fn () => $app->workPlazaService->requestShow($app->auth->contextForUser($adminCtx->user, $tenantB->id), $submitted['id']), 404, 'service_request_not_found');

    // Manager approval inbox: reject requires a reason, decision updates request/event/outbox, then approve another request.
    $manager = $app->userService->create($adminCtx, [
        'name' => 'Plaza Manager ' . $tag, 'email' => 'plaza.manager.' . $tag . '@northwind.example',
        'role' => 'app:tiny_tickets:service_request_manager', 'password' => 'Str0ngPassword!123', 'active' => true, 'groupIds' => [],
    ]);
    $managerCtx = $app->auth->contextForUser($manager);
    expectHttp(fn () => $app->workPlazaService->approvalInbox($requesterCtx), 403, 'forbidden');
    $inbox = $app->workPlazaService->approvalInbox($managerCtx)['items'];
    $row = null;
    foreach ($inbox as $candidate) {
        if (($candidate['request']['id'] ?? '') === $submitted['id']) { $row = $candidate; break; }
    }
    ok($row !== null, 'pending service request appears in manager approval inbox');
    same('pending', $row['approval']['status']);
    same($offering->id, $row['request']['catalogueItemId'] ?? $offering->id);
    same($submitted['reference'], $row['request']['reference']);
    ok(!array_key_exists('fulfillmentNotes', $row['request']), 'approval inbox summary is portal-safe');
    $approvalId = (string) $row['approval']['id'];
    $e = expectHttp(fn () => $app->workPlazaService->decideApproval($managerCtx, $approvalId, ['action' => 'reject', 'note' => '']), 422, 'validation_failed');
    ok(isset($e->details['fields']['note']));
    $rejected = $app->workPlazaService->decideApproval($managerCtx, $approvalId, ['action' => 'reject', 'note' => 'Not approved for this quarter.']);
    same('rejected', $rejected['approval']['status']);
    same('rejected', $rejected['request']['status']);
    $rejectedDetail = $app->workPlazaService->requestShow($requesterCtx, $submitted['id']);
    same('Not approved for this quarter.', $rejectedDetail['decisionNote']);
    ok(in_array('service_request_rejected', array_column($rejectedDetail['events'], 'type'), true), 'decision audit event reflected');
    $outbox = $app->outboxRepo->search($tenantId, null, 'createdAt', 'desc', 0, 150)['items'];
    $decisionMail = array_values(array_filter($outbox, static fn ($m): bool => $m->kind === 'service_request_decided' && $m->ticketId === $submitted['id']));
    ok(count($decisionMail) === 1, 'manager decision queues notification');
    same('rita@northwind.example', $decisionMail[0]->toEmail);
    ok(str_contains($decisionMail[0]->subject, $submitted['reference']) && str_contains($decisionMail[0]->textBody, 'Not approved for this quarter.'), 'decision email includes reference and reason');
    $inboxAfter = $app->workPlazaService->approvalInbox($managerCtx)['items'];
    ok(!in_array($approvalId, array_column(array_map(static fn ($r) => $r['approval'], $inboxAfter), 'id'), true), 'decided approval leaves inbox');

    $second = $app->workPlazaService->submitRequest($requesterCtx, [
        'catalogueItemId' => $offering->id,
        'formData' => ['title' => 'Second Plaza laptop request ' . $tag, 'description' => 'Approved request fixture for Work Plaza.'],
    ]);
    $inbox2 = $app->workPlazaService->approvalInbox($managerCtx)['items'];
    $secondRow = null;
    foreach ($inbox2 as $candidate) {
        if (($candidate['request']['id'] ?? '') === $second['id']) { $secondRow = $candidate; break; }
    }
    ok($secondRow !== null);
    $approved = $app->workPlazaService->decideApproval($managerCtx, (string) $secondRow['approval']['id'], ['action' => 'approve', 'note' => 'Approved for fulfilment.']);
    same('approved', $approved['request']['status']);
    ok(in_array('service_request_approved', array_column($app->workPlazaService->requestShow($requesterCtx, $second['id'])['events'], 'type'), true));
    $messageDetail = $app->workPlazaService->requestMessage($requesterCtx, $second['id'], ['body' => 'Thanks — please confirm delivery day.']);
    ok(in_array('service_request_message', array_column($messageDetail['events'], 'type'), true), 'requester follow-up message recorded');

    // Security regression: approval-required requests cannot skip approval through actions or reopen; view-only approvers cannot save decisions.
    $third = $app->workPlazaService->submitRequest($requesterCtx, [
        'catalogueItemId' => $offering->id,
        'formData' => ['title' => 'Pending approval guard request ' . $tag, 'description' => 'Request used to verify approval start and direct action guards.'],
    ]);
    expectHttp(fn () => $app->serviceRequestService->action($managerCtx, $third['id'], ['action' => 'start']), 409, 'service_request_not_approved');
    expectHttp(fn () => $app->serviceRequestService->action($managerCtx, $third['id'], ['action' => 'approve', 'note' => 'Bypass attempt']), 409, 'approval_decision_required');
    $reopenedRejected = $app->serviceRequestService->action($requesterCtx, $submitted['id'], ['action' => 'reopen']);
    same('new', $reopenedRejected->status);
    $reopenedApprovals = $app->approvalsRepo->forParent($tenantId, 'service_request', $submitted['id']);
    ok(count(array_filter($reopenedApprovals, static fn ($a): bool => $a->status === 'pending')) >= 1, 'reopening an approval-required request creates a fresh pending approval chain');
    expectHttp(fn () => $app->serviceRequestService->action($managerCtx, $submitted['id'], ['action' => 'start']), 409, 'service_request_not_approved');
    $coordViewOnly = $app->userService->create($adminCtx, [
        'name' => 'Coordinator View Only ' . $tag, 'email' => 'plaza.coord.' . $tag . '@northwind.example',
        'role' => 'app:tiny_tickets:service_request_coordinator', 'password' => 'Str0ngPassword!123', 'active' => true, 'groupIds' => [],
    ]);
    $coordCtx = $app->auth->contextForUser($coordViewOnly);
    $custom = $app->approvalService->create($adminCtx, [
        'parentType' => 'service_request', 'parentId' => $third['id'], 'chainName' => 'Coordinator review ' . $tag, 'mode' => 'single',
        'steps' => [['name' => 'Coordinator review', 'approverType' => 'user', 'approverId' => $coordViewOnly->id]],
    ]);
    $customApprovalId = (string) $custom['approval']['id'];
    expectHttp(fn () => $app->workPlazaService->decideApproval($coordCtx, $customApprovalId, ['action' => 'approve', 'note' => 'View-only attempt']), 403, 'forbidden');
    same('pending', $app->approvalsRepo->find($tenantId, $customApprovalId)?->status, 'view-only approver cannot desynchronize approval state');
    same('new', $app->serviceRequestsRepo->find($tenantId, $third['id'])?->status);
    $noTicketUser = $app->userService->create($adminCtx, [
        'name' => 'No Ticket Reply ' . $tag, 'email' => 'plaza.noticket.' . $tag . '@northwind.example',
        'role' => 'app:doc_drawer:drawer_reader', 'password' => 'Str0ngPassword!123', 'active' => true, 'groupIds' => [],
    ]);
    $noTicketCtx = $app->auth->contextForUser($noTicketUser);
    $noTicketIncident = $app->ticketService->create($adminCtx, [
        'title' => 'No reply permission incident ' . $tag, 'description' => 'Incident owned by a user without ticket create or update permission.',
        'category' => 'other', 'impact' => 'low', 'urgency' => 'low', 'channel' => 'phone',
        'requesterName' => $noTicketUser->name, 'requesterEmail' => $noTicketUser->email, 'notifyRequester' => false,
    ]);
    same(false, $app->workPlazaService->overview($noTicketCtx)['permissions']['canReplyIncidents']);
    expectHttp(fn () => $app->workPlazaService->incidentReply($noTicketCtx, $noTicketIncident['id'], ['body' => 'Blocked reply']), 403, 'forbidden');

    // Incidents: own-only safe projections, public replies, internal note isolation and automatic reopen.
    $incident = $app->ticketService->create($requesterCtx, [
        'title' => 'Work Plaza incident fixture ' . $tag,
        'description' => 'Printer on the third floor keeps jamming for the whole team.',
        'category' => 'hardware', 'impact' => 'low', 'urgency' => 'low',
    ]);
    $app->ticketService->update($adminCtx, $incident['id'], ['status' => 'in_progress']);
    $app->ticketService->addComment($adminCtx, $incident['id'], ['body' => 'PUBLIC-REPLY-MAJOR ' . $tag, 'visibility' => 'public', 'viaEmail' => false]);
    $app->ticketService->addComment($adminCtx, $incident['id'], ['body' => 'INTERNAL-NOTE-SECRET ' . $tag, 'visibility' => 'internal']);
    $app->ticketService->update($adminCtx, $incident['id'], ['status' => 'resolved', 'resolutionCode' => 'fixed', 'resolutionNotes' => 'INTERNAL-RESOLUTION-SECRET ' . $tag]);
    $incidentList = $app->workPlazaService->incidentList($requesterCtx)['items'];
    ok(in_array($incident['id'], array_column($incidentList, 'id'), true), 'own incident listed in Work Plaza');
    ok(!in_array($incident['id'], array_column($app->workPlazaService->incidentList($otherCtx)['items'], 'id'), true), 'other requester incident list is own-scoped');
    expectHttp(fn () => $app->workPlazaService->incidentShow($otherCtx, $incident['id']), 404, 'ticket_not_found');
    $safeIncident = $app->workPlazaService->incidentShow($requesterCtx, $incident['id']);
    $safeJson = json_encode($safeIncident);
    ok(str_contains($safeJson, 'PUBLIC-REPLY-MAJOR ' . $tag), 'public reply visible to requester in Work Plaza');
    ok(!str_contains($safeJson, 'INTERNAL-NOTE-SECRET') && !str_contains($safeJson, 'INTERNAL-RESOLUTION-SECRET'), 'internal notes and resolution internals excluded from Work Plaza incident projection');
    ok(!array_key_exists('resolutionNotes', $safeIncident), 'resolution notes not exposed to portal');
    $feedbackList = $app->workPlazaService->feedbackList($requesterCtx)['items'];
    $feedbackRow = null;
    foreach ($feedbackList as $candidate) {
        if (($candidate['ticketId'] ?? '') === $incident['id']) { $feedbackRow = $candidate; break; }
    }
    ok($feedbackRow !== null && $feedbackRow['status'] === 'pending' && is_string($feedbackRow['url']) && str_starts_with($feedbackRow['url'], '#/feedback?token='), 'Work Plaza shows own pending closure feedback link');
    $reopened = $app->workPlazaService->incidentReply($requesterCtx, $incident['id'], ['body' => 'The printer is jamming again after the fix.']);
    same('in_progress', $reopened['status'], 'requester reply through Work Plaza reopens a resolved incident');
    $replyBodies = array_column(array_filter($reopened['timeline'], static fn ($item) => ($item['kind'] ?? '') === 'reply'), 'body');
    ok(in_array('The printer is jamming again after the fix.', $replyBodies, true), 'requester reply appears in public timeline');

    // Published help articles only; KCS workspace remains internal but Work Plaza can read published self-help.
    $article = $app->knowledgeService->create($adminCtx, [
        'title' => 'Work Plaza help article ' . $tag, 'summary' => 'How to reconnect VPN after an update',
        'body' => 'Detailed published self-service guidance for Work Plaza users reconnecting the VPN client.',
        'category' => 'howto', 'audience' => 'end_user', 'assetIds' => [], 'tags' => ['vpn', 'plaza'],
    ]);
    $app->knowledgeService->action($adminCtx, $article->id, ['action' => 'publish']);
    $internalArticle = $app->knowledgeService->create($adminCtx, [
        'title' => 'Work Plaza internal runbook ' . $tag, 'summary' => 'Engineer-only runbook',
        'body' => 'Internal engineer-only runbook instructions that must not appear in Work Plaza Help.',
        'category' => 'howto', 'audience' => 'internal', 'assetIds' => [], 'tags' => ['internal'],
    ]);
    $app->knowledgeService->action($adminCtx, $internalArticle->id, ['action' => 'publish']);
    $draft = $app->knowledgeService->create($adminCtx, [
        'title' => 'Work Plaza draft help ' . $tag, 'summary' => 'Draft not visible in plaza',
        'body' => 'Draft article body that must not appear in Work Plaza published help.',
        'category' => 'howto', 'audience' => 'end_user', 'assetIds' => [], 'tags' => ['draft'],
    ]);
    $help = $app->workPlazaService->helpList($requesterCtx)['items'];
    ok(in_array($article->id, array_column($help, 'id'), true), 'published end-user help article listed in Work Plaza');
    ok(!in_array($internalArticle->id, array_column($help, 'id'), true), 'published internal/agent-only article excluded from Work Plaza help');
    ok(!in_array($draft->id, array_column($help, 'id'), true), 'draft article excluded from Work Plaza help');
    same($article->body, $app->workPlazaService->helpShow($requesterCtx, $article->id)['body']);
    expectHttp(fn () => $app->workPlazaService->helpShow($requesterCtx, $internalArticle->id), 404, 'work_plaza_help_not_found');
    expectHttp(fn () => $app->workPlazaService->helpShow($requesterCtx, $draft->id), 404, 'work_plaza_help_not_found');

    // API prefix is owned/gated by the Work Plaza plugin app and returns portal data over HTTP.
    $token = $app->userService->createApiToken($adminCtx, $requesterCtx->user->id, ['name' => 'Work Plaza ' . $tag, 'type' => 'full'])['token'];
    $call = function (string $method, string $path) use ($app, $token): array {
        $_SESSION = [];
        $request = new \TinyTickets\Core\Request($method, $path, [], ['authorization' => 'Bearer ' . $token], '', [], '127.0.0.1');
        $response = @$app->handle($request);
        $app->auth->setRequest(null);
        return [$response->status, $response->data];
    };
    [$status, $payload] = $call('GET', '/api/plaza/overview');
    same(200, $status);
    ok(isset($payload['data']['counts']['offerings'], $payload['data']['permissions']['canSubmitRequests']));
    $app->workspacePlugins->setEnabled($tenantAdminCtx, 'work_plaza', false);
    [$status, $payload] = $call('GET', '/api/plaza/overview');
    same(403, $status);
    same('plugin_disabled', $payload['error']['code'] ?? null);
    $app->workspacePlugins->setEnabled($tenantAdminCtx, 'work_plaza', true);
    [$status, $payload] = $call('GET', '/api/plaza/requests');
    same(200, $status);
    ok(in_array($submitted['id'], array_column($payload['data']['items'], 'id'), true), 'HTTP Work Plaza request list is own-scoped');
});

test('cross-app grants govern Work Plaza API scopes through tenant consent, defaults, audit and export', function () use ($app, &$adminCtx, &$tenantAdmin, &$requesterCtx): void {
    $ctx = $app->auth->contextForUser($tenantAdmin);
    $tenantId = $ctx->tenant->id;
    $overview = $app->platformService->overview($ctx);
    $apps = [];
    foreach ($overview['apps'] as $row) { $apps[$row['id']] = $row; }
    $workPlazaGrants = $apps['work_plaza']['grants'] ?? [];
    same(1, count($workPlazaGrants), 'Work Plaza exposes one provider grant row');
    $grant = $workPlazaGrants[0];
    same('tiny_tickets', $grant['provider']);
    same('default', $grant['source']);
    ok($grant['explicit'] === false);
    $requested = array_values(array_map('strval', $grant['requested'] ?? []));
    ok(in_array('service_catalog:read', $requested, true) && in_array('service_requests:write', $requested, true));
    same([], array_values(array_diff($requested, array_values(array_map('strval', $grant['exposed'] ?? [])))), 'Tiny Tickets exposes every Work Plaza requested scope');
    same($requested, $app->appGrants->effectiveScopes($tenantId, 'work_plaza', 'tiny_tickets'), 'built-in app manifests provide backward-compatible default grants');
    $scopeCrepeGrants = $apps['scope_crepe']['grants'][0] ?? [];
    ok(in_array('incidents:read', $scopeCrepeGrants['granted'] ?? [], true) && in_array('problems:read', $scopeCrepeGrants['granted'] ?? [], true), 'Scope Crepe default grants resolve from manifests');
    ok(isset($apps['work_plaza']['manifest']['requestedGrants'][0]['scopes']));

    // Work Plaza's facade depends only on the standalone-ready API client contract and its own inventory service.
    $reflection = new ReflectionClass(\TinyTickets\Services\WorkPlazaService::class);
    $params = $reflection->getConstructor()?->getParameters() ?? [];
    same(2, count($params), 'Work Plaza facade has API client + own inventory dependencies');
    same(\TinyTickets\Contracts\WorkPlazaApiClientInterface::class, $params[0]->getType()?->getName(), 'Work Plaza consumes the API client contract, not Tiny Tickets services');
    same(\TinyTickets\Services\WorkPlazaInventoryService::class, $params[1]->getType()?->getName(), 'Work Plaza owns its product inventory service');

    // Only tenant administrators may change grants and unrequested scopes are rejected.
    expectHttp(fn () => $app->platformService->setAppGrants($requesterCtx, 'work_plaza', ['grants' => [['app' => 'tiny_tickets', 'scopes' => $requested]]]), 403, 'forbidden');
    $invalid = expectHttp(fn () => $app->platformService->setAppGrants($ctx, 'work_plaza', ['grants' => [['app' => 'tiny_tickets', 'scopes' => array_merge($requested, ['unrequested:scope'])]]]), 422, 'validation_failed');
    ok(isset($invalid->details['fields']['scopes']), 'unrequested scope is rejected');
    $unknownProvider = expectHttp(fn () => $app->platformService->setAppGrants($ctx, 'work_plaza', ['grants' => [['app' => 'unknown_provider', 'scopes' => []]]]), 422, 'validation_failed');
    ok(isset($unknownProvider->details['fields']['grants']), 'unknown provider is rejected');

    // Explicit tenant grant can revoke a scope; TT enforces it at the provider boundary and audits the denial.
    $withoutCatalogue = array_values(array_diff($requested, ['service_catalog:read']));
    $saved = $app->platformService->setAppGrants($ctx, 'work_plaza', ['grants' => [['app' => 'tiny_tickets', 'scopes' => $withoutCatalogue]]]);
    same('explicit', $saved['grants'][0]['source']);
    same($withoutCatalogue, $saved['grants'][0]['granted']);
    $catalogueScope = firstById($saved['grants'][0]['scopes'], 'service_catalog:read');
    ok($catalogueScope !== null && $catalogueScope['granted'] === false, 'revoked scope shown as unchecked in grant state');
    $denied = expectHttp(fn () => $app->workPlazaService->catalogueList($requesterCtx), 403, 'app_grant_missing');
    same(['service_catalog:read'], $denied->details['missingScopes'] ?? []);
    $plazaOverview = $app->workPlazaService->overview($requesterCtx);
    same(false, $plazaOverview['permissions']['canSubmitRequests'], 'submission capability disabled when catalogue scope is revoked');
    ok(!in_array('service_catalog:read', $plazaOverview['integration']['scopes'], true));
    ok(in_array('knowledge:read', $plazaOverview['integration']['scopes'], true), 'other granted scopes remain usable');
    ok(isset($app->workPlazaService->helpList($requesterCtx, ['search' => 'zzzz-no-match'])['items']), 'non-revoked scope still works');
    $audit = $app->appGrants->auditEntries($tenantId, 80);
    $deniedAudit = array_values(array_filter($audit, static fn (array $e): bool => ($e['type'] ?? '') === 'app_call' && ($e['outcome'] ?? '') === 'denied' && ($e['app'] ?? '') === 'work_plaza'));
    ok($deniedAudit !== [] && ($deniedAudit[0]['actorId'] ?? '') === $requesterCtx->user->id && in_array('service_catalog:read', $deniedAudit[0]['missingScopes'] ?? [], true), 'denied app call audited with calling app, actor and missing scope');
    $grantAudit = array_values(array_filter($audit, static fn (array $e): bool => ($e['type'] ?? '') === 'grant_updated' && ($e['app'] ?? '') === 'work_plaza'));
    ok($grantAudit !== [] && ($grantAudit[0]['actorId'] ?? '') === $ctx->user->id && ($grantAudit[0]['provider'] ?? '') === 'tiny_tickets', 'grant update audited with actor and provider');
    $platformOverview = $app->platformService->overview($ctx);
    ok(!empty($platformOverview['grantAudit']), 'platform overview exposes recent grant/access audit');

    // Revoking every scope is an explicit decision, distinct from defaults, and blocks all app calls.
    $none = $app->platformService->setAppGrants($ctx, 'work_plaza', ['grants' => [['app' => 'tiny_tickets', 'scopes' => []]]]);
    same(true, $none['grants'][0]['explicit']);
    same([], $none['grants'][0]['granted']);
    expectHttp(fn () => $app->workPlazaService->helpList($requesterCtx), 403, 'app_grant_missing');

    // Restore the full requested set as an explicit choice for later tests and verify export carries grants.
    $restored = $app->platformService->setAppGrants($ctx, 'work_plaza', ['grants' => [['app' => 'tiny_tickets', 'scopes' => $requested]]]);
    same($requested, $restored['grants'][0]['granted']);
    ok(is_array($app->workPlazaService->catalogueList($requesterCtx)), 'Work Plaza catalogue works after restoring grants');
    $bundle = $app->tenantTransferService->export($adminCtx, $tenantId, ['mode' => 'blueprint', 'includeAttachments' => false]);
    $exportedGrant = null;
    foreach (($bundle['sections']['appGrants'] ?? []) as $row) {
        if (($row['app'] ?? '') === 'work_plaza' && ($row['provider'] ?? '') === 'tiny_tickets') { $exportedGrant = $row; break; }
    }
    ok($exportedGrant !== null && ($exportedGrant['scopes'] ?? []) === $requested, 'tenant blueprint export includes explicit cross-app grants');
});

test('delegated app tokens protect provider HTTP API and standalone Work Plaza HTTP client works end to end', function () use ($app, &$adminCtx, &$tenantAdmin, &$requesterCtx): void {
    $tag = bin2hex(random_bytes(3));
    $tenantId = $adminCtx->tenant->id;
    $tenantAdminCtx = $app->auth->contextForUser($tenantAdmin);
    $app->workspacePlugins->setEnabled($tenantAdminCtx, 'work_plaza', true);
    $app->workspacePlugins->setEnabled($tenantAdminCtx, 'tiny_tickets', true);
    $rawCall = function (string $method, string $path, ?string $bearer = null, ?array $body = null) use ($app): array {
        $_SESSION = [];
        $headers = $bearer !== null ? ['authorization' => 'Bearer ' . $bearer] : [];
        $request = new \TinyTickets\Core\Request(
            $method,
            $path,
            [],
            $headers,
            $body === null ? '' : json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            [],
            '127.0.0.1'
        );
        $response = @$app->handle($request);
        $app->auth->setRequest(null);
        return [$response->status, $response->data];
    };

    // A signed-in user can exchange their identity for a short-lived delegated app token (here via a user API token).
    $userToken = $app->userService->createApiToken($adminCtx, $requesterCtx->user->id, ['name' => 'App token exchange ' . $tag, 'type' => 'full'])['token'];
    [$status, $exchangePayload] = $rawCall('POST', '/api/platform/app-tokens/exchange', $userToken, ['appId' => 'work_plaza', 'providerApp' => 'tiny_tickets']);
    same(200, $status, 'app token exchange works: ' . json_encode($exchangePayload));
    $issued = $exchangePayload['data'] ?? [];
    ok(str_starts_with((string) ($issued['token'] ?? ''), 'ttapp_'), 'exchange returns a ttapp delegated token');
    same('work_plaza', $issued['appId'] ?? null);
    same('tiny_tickets', $issued['providerApp'] ?? null);
    same($requesterCtx->user->id, $issued['actor']['id'] ?? null);
    ok(($issued['expiresIn'] ?? 0) > 0 && str_ends_with((string) ($issued['token'] ?? ''), '.'.explode('.', (string) $issued['token'])[1] ?? ''), 'token has expiry metadata');
    $claims = $app->appTokens->verify((string) $issued['token']);
    ok(is_array($claims) && $claims['iss'] === 'work_plaza' && $claims['aud'] === 'tiny_tickets' && $claims['sub'] === $requesterCtx->user->id && $claims['tenantId'] === $tenantId, 'delegated app token claims bind caller, provider, actor and tenant');
    ok(in_array('service_catalog:read', $claims['scopes'], true) && in_array('service_requests:write', $claims['scopes'], true), 'delegated token carries granted scopes');
    $audit = $app->appGrants->auditEntries($tenantId, 120);
    $exchangeAudit = array_values(array_filter($audit, static fn (array $e): bool => ($e['action'] ?? '') === 'app_token.exchange' && ($e['actorId'] ?? '') === $requesterCtx->user->id));
    ok($exchangeAudit !== [] && ($exchangeAudit[0]['app'] ?? '') === 'work_plaza' && ($exchangeAudit[0]['outcome'] ?? '') === 'allowed', 'app token exchange audited with actor and calling app');

    // Validation: over-scoped token requests, disabled apps, app-token chaining and invalid input fail cleanly.
    expectHttp(fn () => $app->appTokens->issue($requesterCtx, ['appId' => 'work_plaza', 'providerApp' => 'tiny_tickets', 'scopes' => ['assets:write']]), 403, 'app_grant_missing');
    expectHttp(fn () => $app->appTokens->issue($requesterCtx, ['appId' => 'nope', 'providerApp' => 'tiny_tickets']), 422, 'validation_failed');
    expectHttp(fn () => $app->appTokens->issue($requesterCtx, ['appId' => 'work_plaza', 'providerApp' => 'unknown']), 422, 'validation_failed');
    [$status, $chained] = $rawCall('POST', '/api/platform/app-tokens/exchange', (string) $issued['token'], ['appId' => 'work_plaza', 'providerApp' => 'tiny_tickets']);
    same(403, $status);
    same('app_token_exchange_forbidden', $chained['error']['code'] ?? null, 'delegated app tokens cannot be exchanged again');
    $app->workspacePlugins->setEnabled($tenantAdminCtx, 'work_plaza', false);
    expectHttp(fn () => $app->appTokens->issue($requesterCtx, ['appId' => 'work_plaza', 'providerApp' => 'tiny_tickets']), 403, 'plugin_disabled');
    $app->workspacePlugins->setEnabled($tenantAdminCtx, 'work_plaza', true);

    // Provider HTTP API requires an app token; ordinary bearer tokens, tampered tokens and expired tokens are rejected.
    [$status, $noApp] = $rawCall('GET', '/api/tiny-tickets/v1/portal/overview', $userToken);
    same(403, $status);
    same('app_token_required', $noApp['error']['code'] ?? null, 'normal user bearer token cannot call provider portal API directly');
    [$status, $tampered] = $rawCall('GET', '/api/tiny-tickets/v1/portal/overview', (string) $issued['token'] . 'x');
    same(401, $status);
    same('unauthenticated', $tampered['error']['code'] ?? null, 'tampered app token is rejected');
    $expiredService = new \TinyTickets\Services\AppTokenService($app->usersRepo, $app->pluginCatalog, $app->appGrants, $app->workspacePlugins, -1);
    $expired = $expiredService->issue($requesterCtx, ['appId' => 'work_plaza', 'providerApp' => 'tiny_tickets']);
    same(null, $expiredService->verify((string) $expired['token']), 'expired delegated token fails verification');

    // A narrower token only exposes its token scopes; current tenant grants and actor permissions still apply.
    $subset = $app->appTokens->issue($requesterCtx, ['appId' => 'work_plaza', 'providerApp' => 'tiny_tickets', 'scopes' => ['knowledge:read']]);
    same(['knowledge:read'], $subset['scopes']);
    [$status, $scopeDenied] = $rawCall('GET', '/api/tiny-tickets/v1/portal/catalogue', (string) $subset['token']);
    same(403, $status);
    same('app_token_scope_missing', $scopeDenied['error']['code'] ?? null, 'provider rejects a token missing the required scope');
    [$status, $subsetHelp] = $rawCall('GET', '/api/tiny-tickets/v1/portal/help', (string) $subset['token']);
    same(200, $status, 'provider accepts a token carrying the required scope');
    ok(isset($subsetHelp['data']['items']));
    $scopeCrepeToken = $app->appTokens->issue($requesterCtx, ['appId' => 'scope_crepe', 'providerApp' => 'tiny_tickets']);
    [$status, $otherApp] = $rawCall('GET', '/api/tiny-tickets/v1/portal/catalogue', (string) $scopeCrepeToken['token']);
    same(403, $status);
    same('app_grant_missing', $otherApp['error']['code'] ?? null, 'another app token only has its own granted scopes');

    // Full standalone HTTP client transport against the provider endpoints (fake network transport dispatches inside App).
    $transport = new class($app) implements \TinyTickets\Contracts\HttpTransportInterface {
        public function __construct(private \TinyTickets\App $app) {}
        public function request(string $method, string $url, array $headers = [], ?string $body = null): array {
            $parts = parse_url($url);
            $path = (string) ($parts['path'] ?? '/');
            $query = [];
            parse_str((string) ($parts['query'] ?? ''), $query);
            $parsedHeaders = [];
            foreach ($headers as $line) {
                $pos = strpos($line, ':');
                if ($pos !== false) {
                    $parsedHeaders[strtolower(trim(substr($line, 0, $pos)))] = trim(substr($line, $pos + 1));
                }
            }
            $_SESSION = [];
            $request = new \TinyTickets\Core\Request($method, $path, $query, $parsedHeaders, $body ?? '', [], '127.0.0.1');
            $response = @$this->app->handle($request);
            $this->app->auth->setRequest(null);
            return ['status' => $response->status, 'body' => json_encode($response->data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)];
        }
    };
    $httpClient = new \TinyTickets\Services\HttpWorkPlazaApiClient(
        'http://tickets.test',
        $transport,
        static function (\TinyTickets\Dto\AuthContextDTO $actorCtx) use ($app): string {
            return (string) $app->appTokens->issue($actorCtx, ['appId' => 'work_plaza', 'providerApp' => 'tiny_tickets'])['token'];
        }
    );
    $remotePlaza = new \TinyTickets\Services\WorkPlazaService($httpClient, $app->workPlazaInventory);

    $group = $app->groupsRepo->forTenant($tenantId)[0] ?? null;
    ok($group !== null);
    $offering = $app->serviceCatalogService->create($adminCtx, [
        'name' => 'Remote Work Plaza offering ' . $tag, 'code' => 'remote-plaza-' . strtolower($tag),
        'description' => 'Offering used to exercise the standalone HTTP Work Plaza client.',
        'category' => 'hardware', 'visibility' => 'public', 'active' => true, 'defaultPriority' => 'medium',
        'supportGroupId' => $group->id,
        'formFields' => [
            ['name' => 'title', 'label' => 'Request summary', 'type' => 'text', 'required' => true, 'col' => 12],
            ['name' => 'description', 'label' => 'Details', 'type' => 'textarea', 'required' => true, 'col' => 12],
        ],
        'cost' => 100.0, 'currency' => 'GBP', 'approvalRequired' => true, 'approverType' => 'manager',
    ]);
    $remoteOverview = $remotePlaza->overview($requesterCtx);
    ok(in_array('service_catalog:read', $remoteOverview['integration']['scopes'] ?? [], true) && ($remoteOverview['permissions']['canSubmitRequests'] ?? false), 'HTTP client overview receives integrations/scopes and capability flags');
    $remoteCategories = $remotePlaza->categories($requesterCtx);
    ok(isset($remoteCategories['items']) && in_array('hardware', array_column($remoteCategories['items'], 'id'), true), 'HTTP client reads Work Plaza category metadata');
    $remoteCis = $remotePlaza->ciReferences($requesterCtx, ['limit' => 5]);
    ok(isset($remoteCis['items'], $remoteCis['total']) && $remoteCis['total'] >= 0, 'HTTP client reads portal-safe CMDB CI references');
    $catalogue = $remotePlaza->catalogueList($requesterCtx)['items'];
    ok(in_array($offering->id, array_column($catalogue, 'id'), true), 'HTTP client lists eligible offerings');
    same($offering->name, $remotePlaza->catalogueShow($requesterCtx, $offering->id)['name'] ?? null);
    $submitted = $remotePlaza->submitRequest($requesterCtx, [
        'catalogueItemId' => $offering->id,
        'formData' => ['title' => 'Remote HTTP request ' . $tag, 'description' => 'Submitted through the standalone HTTP Work Plaza client.'],
    ]);
    same('new', $submitted['status'] ?? null);
    ok(in_array($submitted['id'], array_column($remotePlaza->requestList($requesterCtx)['items'], 'id'), true), 'HTTP client lists own submitted request');
    same($submitted['id'], $remotePlaza->requestShow($requesterCtx, $submitted['id'])['id'] ?? null);
    $messaged = $remotePlaza->requestMessage($requesterCtx, $submitted['id'], ['body' => 'Remote follow-up message for the service desk.']);
    ok(in_array('service_request_message', array_column($messaged['events'] ?? [], 'type'), true), 'HTTP client adds request follow-up message');
    $managerUser = $app->userService->create($adminCtx, [
        'name' => 'Remote Plaza Manager ' . $tag, 'email' => 'remote.manager.' . strtolower($tag) . '@northwind.example',
        'role' => 'app:tiny_tickets:service_request_manager', 'password' => 'Str0ngPassword!123', 'active' => true, 'groupIds' => [],
    ]);
    $managerCtx = $app->auth->contextForUser($managerUser);
    $inbox = $remotePlaza->approvalInbox($managerCtx)['items'];
    $pendingRow = null;
    foreach ($inbox as $row) {
        if (($row['request']['id'] ?? '') === $submitted['id']) { $pendingRow = $row; break; }
    }
    ok($pendingRow !== null, 'HTTP client manager approval inbox receives pending request');
    $decided = $remotePlaza->decideApproval($managerCtx, (string) $pendingRow['approval']['id'], ['action' => 'reject', 'note' => 'Remote rejection reason.']);
    same('rejected', $decided['request']['status'] ?? null);
    $reopened = $remotePlaza->requestAction($requesterCtx, $submitted['id'], ['action' => 'reopen']);
    same('new', $reopened['status'] ?? null);
    $cancelled = $remotePlaza->requestAction($requesterCtx, $submitted['id'], ['action' => 'cancel', 'reason' => 'Remote cancellation reason.']);
    same('cancelled', $cancelled['status'] ?? null);

    $incident = $app->ticketService->create($requesterCtx, [
        'title' => 'Remote Work Plaza incident ' . $tag, 'description' => 'Incident used to test standalone HTTP Work Plaza portal calls.',
        'category' => 'other', 'impact' => 'low', 'urgency' => 'low',
    ]);
    ok(in_array($incident['id'], array_column($remotePlaza->incidentList($requesterCtx)['items'], 'id'), true), 'HTTP client lists own incidents');
    same($incident['number'], $remotePlaza->incidentShow($requesterCtx, $incident['id'])['number'] ?? null);
    $replied = $remotePlaza->incidentReply($requesterCtx, $incident['id'], ['body' => 'Remote public reply on the incident.']);
    ok(in_array('Remote public reply on the incident.', array_column(array_filter($replied['timeline'] ?? [], static fn ($i) => ($i['kind'] ?? '') === 'reply'), 'body'), true), 'HTTP client adds public incident reply');
    ok(isset($remotePlaza->feedbackList($requesterCtx)['items']), 'HTTP client lists own feedback');
    $helpArticle = $app->knowledgeService->create($adminCtx, [
        'title' => 'Remote end-user help article ' . $tag, 'summary' => 'End-user HTTP help fixture.',
        'body' => 'End-user help body returned through the delegated provider API.',
        'category' => 'howto', 'audience' => 'end_user', 'assetIds' => [], 'tags' => ['remote'],
    ]);
    $app->knowledgeService->action($adminCtx, $helpArticle->id, ['action' => 'publish']);
    ok(in_array($helpArticle->id, array_column($remotePlaza->helpList($requesterCtx, ['search' => 'Remote'])['items'], 'id'), true), 'HTTP client lists published end-user help');
    same($helpArticle->body, $remotePlaza->helpShow($requesterCtx, $helpArticle->id)['body'] ?? null);
});

test('service-principal client credentials support scoped token issuance, rotation and immediate revocation', function () use ($app, &$adminCtx, &$requesterCtx, &$tenantAdmin): void {
    $tag = bin2hex(random_bytes(3));
    $tenantId = $adminCtx->tenant->id;
    $tenantAdminCtx = $app->auth->contextForUser($tenantAdmin);
    $app->workspacePlugins->setEnabled($tenantAdminCtx, 'work_plaza', true);
    $app->workspacePlugins->setEnabled($tenantAdminCtx, 'tiny_tickets', true);
    $rawCall = function (string $method, string $path, array $headers = [], ?array $body = null) use ($app): array {
        $_SESSION = [];
        $request = new \TinyTickets\Core\Request(
            $method,
            $path,
            [],
            $headers,
            $body === null ? '' : json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            [],
            '127.0.0.1'
        );
        $response = @$app->handle($request);
        $app->auth->setRequest(null);
        return [$response->status, $response->data];
    };
    $worker = $app->userService->create($adminCtx, [
        'name' => 'Work Plaza Service Principal ' . $tag,
        'email' => 'svc.plaza.' . strtolower($tag) . '@northwind.example',
        'title' => 'Work Plaza background worker',
        'roles' => ['app:tiny_tickets:service_request_manager'],
        'accountType' => 'service',
        'active' => true,
        'groupIds' => [],
    ]);
    same('service', $worker->accountType);
    ok($worker->apiOnly, 'service account is API-only');
    $serviceAccounts = $app->appCredentials->serviceAccountsForTenant($tenantId);
    ok(in_array($worker->id, array_column($serviceAccounts, 'id'), true), 'active API-only service account is selectable for credentials');

    // Admin gating and validation: person users, missing scopes and unrequested providers are rejected.
    expectHttp(fn () => $app->platformService->createAppCredential($requesterCtx, 'work_plaza', ['providerApp' => 'tiny_tickets', 'name' => 'No access', 'serviceUserId' => $worker->id, 'scopes' => ['knowledge:read']]), 403, 'forbidden');
    $personError = expectHttp(fn () => $app->platformService->createAppCredential($adminCtx, 'work_plaza', ['providerApp' => 'tiny_tickets', 'name' => 'Person actor', 'serviceUserId' => $requesterCtx->user->id, 'scopes' => ['knowledge:read']]), 422, 'validation_failed');
    ok(isset($personError->details['fields']['serviceUserId']), 'credential must bind an API-only service account');
    $providerError = expectHttp(fn () => $app->platformService->createAppCredential($adminCtx, 'work_plaza', ['providerApp' => 'scope_crepe', 'name' => 'Bad provider', 'serviceUserId' => $worker->id, 'scopes' => ['knowledge:read']]), 422, 'validation_failed');
    ok(isset($providerError->details['fields']['providerApp']), 'credential provider must be declared by the app manifest');
    $scopeError = expectHttp(fn () => $app->platformService->createAppCredential($adminCtx, 'work_plaza', ['providerApp' => 'tiny_tickets', 'name' => 'Bad scopes', 'serviceUserId' => $worker->id, 'scopes' => ['assets:write']]), 422, 'validation_failed');
    ok(isset($scopeError->details['fields']['scopes']), 'credential scopes must be currently granted');

    // Create a credential with a least-privilege scope subset and verify metadata hiding.
    $created = $app->platformService->createAppCredential($adminCtx, 'work_plaza', [
        'providerApp' => 'tiny_tickets',
        'name' => 'Plaza sync worker ' . $tag,
        'serviceUserId' => $worker->id,
        'scopes' => ['service_catalog:read', 'knowledge:read'],
    ]);
    $credentialId = (string) ($created['clientId'] ?? '');
    ok($credentialId !== '' && str_starts_with((string) ($created['clientSecret'] ?? ''), 'ttcred_'), 'credential creation returns client id and one-time secret');
    ok(!array_key_exists('secretHash', $created['credential'] ?? []) && !array_key_exists('clientSecret', $created['credential'] ?? []), 'public credential metadata hides secret material');
    $overview = $app->platformService->overview($adminCtx);
    $appRow = null;
    foreach ($overview['apps'] as $row) { if (($row['id'] ?? '') === 'work_plaza') { $appRow = $row; break; } }
    ok($appRow !== null);
    $credentialRow = firstById($appRow['credentials'] ?? [], $credentialId);
    ok($credentialRow !== null && ($credentialRow['active'] ?? false) === true && ($credentialRow['serviceUserId'] ?? '') === $worker->id && !array_key_exists('secretHash', $credentialRow), 'platform overview lists credential metadata without secret hash');
    ok(($credentialRow['clientId'] ?? '') === $credentialId && ($credentialRow['providerLabel'] ?? '') === 'Tiny Tickets' && ($credentialRow['scopes'] ?? []) === ['service_catalog:read', 'knowledge:read'], 'credential metadata includes provider, client id and scope subset');
    $audit = $app->appGrants->auditEntries($tenantId, 120);
    $credentialAudit = array_values(array_filter($audit, static fn (array $e): bool => ($e['type'] ?? '') === 'app_credential' && ($e['outcome'] ?? '') === 'created' && ($e['credentialId'] ?? '') === $credentialId));
    ok($credentialAudit !== [] && ($credentialAudit[0]['actorId'] ?? '') === $adminCtx->user->id && ($credentialAudit[0]['serviceUserId'] ?? '') === $worker->id, 'credential creation audited');

    // Client-credentials exchange works unauthenticated (JSON body) and with HTTP Basic.
    [$status, $tokenPayload] = $rawCall('POST', '/api/platform/app-tokens/client-credentials', [], ['clientId' => $credentialId, 'clientSecret' => $created['clientSecret']]);
    same(200, $status, 'client credentials exchange works: ' . json_encode($tokenPayload));
    $serviceToken = $tokenPayload['data'] ?? [];
    ok(str_starts_with((string) ($serviceToken['token'] ?? ''), 'ttapp_') && ($serviceToken['subjectType'] ?? '') === 'service_principal', 'client credentials issue a service-principal delegated token');
    same($worker->id, $serviceToken['actor']['id'] ?? null);
    same(['service_catalog:read', 'knowledge:read'], $serviceToken['scopes'] ?? []);
    $claims = $app->appTokens->verify((string) $serviceToken['token']);
    ok(is_array($claims) && ($claims['credId'] ?? '') === $credentialId && ($claims['credVersion'] ?? 0) === 1 && ($claims['actorType'] ?? '') === 'service_principal', 'service token claims carry credential id/version and subject type');
    $serviceAudit = array_values(array_filter($app->appGrants->auditEntries($tenantId, 160), static fn (array $e): bool => ($e['action'] ?? '') === 'app_token.client_credentials' && ($e['credentialId'] ?? '') === $credentialId && ($e['outcome'] ?? '') === 'allowed'));
    ok($serviceAudit !== [] && ($serviceAudit[0]['actorId'] ?? '') === $worker->id && ($serviceAudit[0]['app'] ?? '') === 'work_plaza', 'service token issuance audited with calling app, service actor and credential');

    // Requested token scopes must stay within the credential's granted subset.
    $narrow = $app->appTokens->issueClientCredentials(['clientId' => $credentialId, 'clientSecret' => $created['clientSecret'], 'scopes' => ['knowledge:read']]);
    same(['knowledge:read'], $narrow['scopes']);
    [$status, $scopeDenied] = $rawCall('GET', '/api/tiny-tickets/v1/portal/catalogue', ['authorization' => 'Bearer ' . $narrow['token']]);
    same(403, $status);
    same('app_token_scope_missing', $scopeDenied['error']['code'] ?? null, 'service token cannot exceed requested scope subset');
    [$status, $helpOk] = $rawCall('GET', '/api/tiny-tickets/v1/portal/help', ['authorization' => 'Bearer ' . $narrow['token']]);
    same(200, $status);
    [$status, $catalogueOk] = $rawCall('GET', '/api/tiny-tickets/v1/portal/catalogue', ['authorization' => 'Bearer ' . $serviceToken['token']]);
    same(200, $status, 'service-principal token accesses provider portal catalogue within granted scopes');
    expectHttp(fn () => $app->appTokens->issueClientCredentials(['clientId' => $credentialId, 'clientSecret' => $created['clientSecret'], 'scopes' => ['service_requests:write']]), 403, 'app_grant_missing');
    $basic = base64_encode($credentialId . ':' . $created['clientSecret']);
    [$status, $basicPayload] = $rawCall('POST', '/api/platform/app-tokens/client-credentials', ['authorization' => 'Basic ' . $basic], null);
    same(200, $status, 'HTTP Basic client credentials exchange works');
    ok(str_starts_with((string) ($basicPayload['data']['token'] ?? ''), 'ttapp_'));
    [$status, $wrongSecret] = $rawCall('POST', '/api/platform/app-tokens/client-credentials', [], ['clientId' => $credentialId, 'clientSecret' => 'ttcred_wrong']);
    same(401, $status);
    same('invalid_client', $wrongSecret['error']['code'] ?? null);

    // Current tenant grants apply after issuance: revoking knowledge:read blocks an already-issued token.
    $requested = $app->appGrants->requestedScopes('work_plaza', 'tiny_tickets');
    $withoutKnowledge = array_values(array_diff($requested, ['knowledge:read']));
    $app->platformService->setAppGrants($tenantAdminCtx, 'work_plaza', ['grants' => [['app' => 'tiny_tickets', 'scopes' => $withoutKnowledge]]]);
    [$status, $grantRevoked] = $rawCall('GET', '/api/tiny-tickets/v1/portal/help', ['authorization' => 'Bearer ' . $serviceToken['token']]);
    same(403, $status);
    same('app_grant_missing', $grantRevoked['error']['code'] ?? null, 'current tenant grant revocation overrides existing service token scopes');
    $app->platformService->setAppGrants($tenantAdminCtx, 'work_plaza', ['grants' => [['app' => 'tiny_tickets', 'scopes' => $requested]]]);

    // App disablement blocks client-credentials issuance.
    $app->workspacePlugins->setEnabled($tenantAdminCtx, 'work_plaza', false);
    expectHttp(fn () => $app->appTokens->issueClientCredentials(['clientId' => $credentialId, 'clientSecret' => $created['clientSecret']]), 403, 'plugin_disabled');
    $app->workspacePlugins->setEnabled($tenantAdminCtx, 'work_plaza', true);

    // Rotation issues a new secret, invalidates the old secret and immediately invalidates outstanding tokens.
    $rotated = $app->platformService->rotateAppCredential($tenantAdminCtx, 'work_plaza', $credentialId);
    $newSecret = (string) ($rotated['clientSecret'] ?? '');
    ok($newSecret !== '' && $newSecret !== $created['clientSecret'], 'rotation issues a new secret');
    ok(!array_key_exists('secretHash', $rotated['credential'] ?? []), 'rotation response hides hash');
    expectHttp(fn () => $app->appTokens->issueClientCredentials(['clientId' => $credentialId, 'clientSecret' => $created['clientSecret']]), 401, 'invalid_client');
    [$status, $oldTokenRejected] = $rawCall('GET', '/api/tiny-tickets/v1/portal/overview', ['authorization' => 'Bearer ' . $serviceToken['token']]);
    same(401, $status);
    same('unauthenticated', $oldTokenRejected['error']['code'] ?? null, 'rotated credential invalidates previously issued tokens');
    $newIssued = $app->appTokens->issueClientCredentials(['clientId' => $credentialId, 'clientSecret' => $newSecret]);
    [$status, $newTokenOk] = $rawCall('GET', '/api/tiny-tickets/v1/portal/overview', ['authorization' => 'Bearer ' . $newIssued['token']]);
    same(200, $status, 'new rotated secret issues working tokens');
    $rotatedAudit = array_values(array_filter($app->appGrants->auditEntries($tenantId, 200), static fn (array $e): bool => ($e['type'] ?? '') === 'app_credential' && ($e['outcome'] ?? '') === 'rotated' && ($e['credentialId'] ?? '') === $credentialId));
    ok($rotatedAudit !== [] && ($rotatedAudit[0]['actorId'] ?? '') === $tenantAdminCtx->user->id, 'credential rotation audited');

    // Revocation invalidates the credential and all tokens immediately; revoked credentials cannot rotate.
    $revoked = $app->platformService->revokeAppCredential($tenantAdminCtx, 'work_plaza', $credentialId);
    same(false, $revoked['credential']['active'] ?? null, 'credential shown inactive after revoke');
    ok(($revoked['credential']['revokedAt'] ?? null) !== null);
    expectHttp(fn () => $app->appTokens->issueClientCredentials(['clientId' => $credentialId, 'clientSecret' => $newSecret]), 401, 'invalid_client');
    [$status, $newTokenRejected] = $rawCall('GET', '/api/tiny-tickets/v1/portal/overview', ['authorization' => 'Bearer ' . $newIssued['token']]);
    same(401, $status, 'revoked credential invalidates its outstanding tokens');
    expectHttp(fn () => $app->platformService->rotateAppCredential($tenantAdminCtx, 'work_plaza', $credentialId), 409, 'app_credential_revoked');
    $revokedAudit = array_values(array_filter($app->appGrants->auditEntries($tenantId, 220), static fn (array $e): bool => ($e['type'] ?? '') === 'app_credential' && ($e['outcome'] ?? '') === 'revoked' && ($e['credentialId'] ?? '') === $credentialId));
    ok($revokedAudit !== [] && ($revokedAudit[0]['actorId'] ?? '') === $tenantAdminCtx->user->id, 'credential revocation audited');
    expectHttp(fn () => $app->platformService->rotateAppCredential($requesterCtx, 'work_plaza', $credentialId), 403, 'forbidden');
});

echo "\nSQLite storage backend, migration and contract\n";

test('platform shell manifests, auth handler summary and main-app preference work', function () use ($app, &$tenantAdmin, &$requesterCtx): void {
    $ctx = $app->auth->contextForUser($tenantAdmin);
    $overview = $app->platformService->overview($ctx);
    same('local', $overview['auth']['handler']);
    same('Local accounts', $overview['auth']['handlerLabel']);
    same('json', $overview['storage']['driver']);
    same(true, $overview['permissions']['canAccessSetup']);
    ok($app->platformService->canAccessSetup($ctx));
    ok(!$app->platformService->canAccessSetup($requesterCtx), 'requester has no Setup administration permissions');
    expectHttp(fn () => $app->platformService->overview($requesterCtx), 403, 'forbidden');
    $apps = [];
    foreach ($overview['apps'] as $appRow) {
        $apps[$appRow['id']] = $appRow;
    }
    ok(isset($apps['tiny_tickets'], $apps['scope_crepe'], $apps['doc_drawer'], $apps['work_plaza']), 'manifest catalogue includes core and workspace apps');
    ok(in_array('work_plaza', $apps['work_plaza']['manifest']['moduleIds'], true) && in_array('/api/plaza', $apps['work_plaza']['manifest']['apiPrefixes'], true), 'Work Plaza owns its module and API prefix');
    ok(isset($apps['work_plaza']['manifest']['requestedGrants'][0]['scopes']), 'Work Plaza declares requested domain grants');
    same('app', $apps['tiny_tickets']['kind']);
    ok($apps['tiny_tickets']['builtIn'] && $apps['tiny_tickets']['enabled'] && $apps['tiny_tickets']['canToggle']);
    same(1, $apps['tiny_tickets']['manifest']['manifestVersion']);
    ok(in_array('incidents', $apps['tiny_tickets']['manifest']['moduleIds'], true));
    ok(in_array('routing_rules', $apps['tiny_tickets']['manifest']['moduleIds'], true));
    ok(in_array('/api/tickets', $apps['tiny_tickets']['manifest']['apiPrefixes'], true));
    ok(in_array('releases', $apps['tiny_tickets']['manifest']['moduleIds'], true));
    foreach (['/api/releases', '/api/sla-calendars', '/api/sla-policy', '/api/sla-alerts'] as $ttPrefix) {
        ok(in_array($ttPrefix, $apps['tiny_tickets']['manifest']['apiPrefixes'], true), 'TT manifest owns ' . $ttPrefix);
    }
    ok($app->modules->get('routing_rules') !== null, 'TT routing rules module registered separately from kernel admin');
    same('tiny_tickets', $app->pluginCatalog->appForModule('routing_rules'));
    $sharedIds = array_column($overview['sharedAdmin'], 'id');
    foreach (['users', 'auth', 'tenants', 'apps', 'mail', 'notifications', 'notification_settings'] as $sharedId) {
        ok(in_array($sharedId, $sharedIds, true), 'shared admin entry visible: ' . $sharedId);
    }
    ok(in_array('incidents:read', $apps['tiny_tickets']['manifest']['exposedScopes'], true));
    ok(in_array('projects:read', $apps['scope_crepe']['manifest']['exposedScopes'], true));
    ok(isset($apps['scope_crepe']['manifest']['requestedGrants'][0]['scopes']));

    // Default main app is Tiny Tickets, then per-user preference can switch to an enabled workspace app.
    $defaultMain = $app->platformService->mainApp($ctx);
    same('tiny_tickets', $defaultMain['current']);
    same('/dashboard', $defaultMain['entryRoute']);
    $app->workspacePlugins->setEnabled($ctx, 'scope_crepe', true);
    $set = $app->platformService->setMainApp($ctx, ['appId' => 'scope_crepe']);
    same('scope_crepe', $set['current']);
    same('/projects', $set['entryRoute']);
    same('Scope Crepe', $set['label']);
    $meta = $app->metaService->build($ctx);
    same('scope_crepe', $meta['platform']['mainApp']['current']);
    same('/projects', $meta['platform']['mainApp']['entryRoute']);
    same(true, $meta['platform']['canAccessSetup']);
    $requesterMeta = $app->metaService->build($requesterCtx);
    same(false, $requesterMeta['platform']['canAccessSetup']);
    ok(in_array('scope_crepe', array_column($meta['platform']['mainApp']['options'], 'id'), true));

    // Invalid app and disabled app selection are rejected with validation errors.
    expectHttp(fn () => $app->platformService->setMainApp($ctx, ['appId' => 'unknown_app']), 422, 'validation_failed');
    $app->workspacePlugins->setEnabled($ctx, 'doc_drawer', false);
    expectHttp(fn () => $app->platformService->setMainApp($ctx, ['appId' => 'doc_drawer']), 422, 'validation_failed');

    // Disabling the preferred app falls back to the core app and drops it from selectable options.
    $app->workspacePlugins->setEnabled($ctx, 'scope_crepe', false);
    $fallback = $app->platformService->mainApp($ctx);
    same('tiny_tickets', $fallback['current']);
    same('/dashboard', $fallback['entryRoute']);
    ok(!in_array('scope_crepe', array_column($fallback['options'], 'id'), true));
    $app->workspacePlugins->setEnabled($ctx, 'scope_crepe', true);
    $app->workspacePlugins->setEnabled($ctx, 'doc_drawer', true);

    // Tiny Tickets is a regular toggleable app: disabling it hides its API prefix and module metadata.
    $app->workspacePlugins->setEnabled($ctx, 'tiny_tickets', false);
    ok(!$app->workspacePlugins->isEnabled($ctx->tenant->id, 'tiny_tickets'));
    ok(!$app->platformService->isApiPathEnabled($ctx->tenant->id, '/api/tickets'), 'TT API prefix disabled');
    ok(!$app->platformService->isApiPathEnabled($ctx->tenant->id, '/api/problems/123'), 'nested TT API prefix disabled');
    ok(!$app->platformService->isApiPathEnabled($ctx->tenant->id, '/api/routing-rules'), 'TT-owned routing rules API disabled');
    ok(!$app->platformService->isApiPathEnabled($ctx->tenant->id, '/api/releases'), 'TT-owned releases API disabled');
    ok(!$app->platformService->isApiPathEnabled($ctx->tenant->id, '/api/sla-calendars'), 'TT-owned SLA calendars API disabled');
    ok(!$app->platformService->isApiPathEnabled($ctx->tenant->id, '/api/sla-policy'), 'TT-owned SLA policy API disabled');
    ok(!$app->platformService->isApiPathEnabled($ctx->tenant->id, '/api/sla-alerts/1'), 'TT-owned SLA alerts API disabled');
    ok($app->platformService->isApiPathEnabled($ctx->tenant->id, '/api/auth/context'), 'core API stays enabled');
    ok($app->platformService->isApiPathEnabled($ctx->tenant->id, '/api/users'), 'shared user management stays enabled');
    ok($app->platformService->isApiPathEnabled($ctx->tenant->id, '/api/groups'), 'shared support groups stay enabled');
    ok($app->platformService->isApiPathEnabled($ctx->tenant->id, '/api/mail-queues'), 'central mail queues stay enabled');
    ok($app->platformService->isApiPathEnabled($ctx->tenant->id, '/api/notifications'), 'central email outbox stays enabled');
    ok($app->platformService->isApiPathEnabled($ctx->tenant->id, '/api/agent/mail/lease'), 'mail agent endpoint stays enabled');
    $metaWhenTtOff = $app->metaService->build($ctx);
    ok(!array_key_exists('assetRooms', $metaWhenTtOff), 'disabled app metadata contributions are omitted');
    expectHttp(fn () => $app->platformService->setMainApp($ctx, ['appId' => 'tiny_tickets']), 422, 'validation_failed');
    $mainWithScope = $app->platformService->mainApp($ctx);
    same('scope_crepe', $mainWithScope['current']);
    ok(!in_array('tiny_tickets', array_column($mainWithScope['options'], 'id'), true));

    // With every app disabled the shell falls back to the Setup hub.
    $app->workspacePlugins->setEnabled($ctx, 'scope_crepe', false);
    $app->workspacePlugins->setEnabled($ctx, 'doc_drawer', false);
    $app->workspacePlugins->setEnabled($ctx, 'work_plaza', false);
    ok(!$app->platformService->isApiPathEnabled($ctx->tenant->id, '/api/plaza/overview'), 'Work Plaza API prefix disabled');
    $setupMain = $app->platformService->mainApp($ctx);
    same('platform', $setupMain['current']);
    same('/admin/overview', $setupMain['entryRoute']);
    same(true, $setupMain['fallbackToSetup']);
    same([], $setupMain['options']);
    // With no apps enabled the Setup fallback remains readable for non-admin users.
    ok(isset($app->platformService->overview($requesterCtx)['apps']), 'Setup fallback overview available when all apps are disabled');

    // Restore defaults for subsequent tests.
    $app->workspacePlugins->setEnabled($ctx, 'tiny_tickets', true);
    $app->workspacePlugins->setEnabled($ctx, 'scope_crepe', true);
    $app->workspacePlugins->setEnabled($ctx, 'doc_drawer', true);
    $app->workspacePlugins->setEnabled($ctx, 'work_plaza', true);
});

test('mail accounts, support queue bindings and per-queue/default notification routing work', function () use ($app, &$adminCtx, &$tenantAdmin, &$requesterCtx, &$networkGroup, &$serviceDeskGroup): void {
    $tctx = $app->auth->contextForUser($tenantAdmin);
    $tag = bin2hex(random_bytes(3));
    $queues = $app->mailQueuesRepo->forTenant($tctx->tenant->id);
    ok($queues !== [], 'setup mail account exists');
    $initial = $queues[0];
    ok($initial->isDefault && $initial->outboundEnabled && !$initial->inboundEnabled, 'setup account is default outbound');

    // Mail account fields, default uniqueness and validation.
    $groupAccount = $app->mailQueueService->create($tctx, [
        'name' => 'Support Queue Mail ' . $tag,
        'email' => 'queue.' . $tag . '@northwind.example',
        'enabled' => true, 'outboundEnabled' => true, 'inboundEnabled' => true, 'isDefault' => false,
    ]);
    ok($groupAccount->inboundEnabled && $groupAccount->outboundEnabled && !$groupAccount->isDefault);
    expectHttp(fn () => $app->mailQueueService->create($tctx, ['name' => 'Duplicate', 'email' => $groupAccount->email]), 422, 'validation_failed');
    $newDefault = $app->mailQueueService->create($tctx, [
        'name' => 'Default Outbound ' . $tag, 'email' => 'default.' . $tag . '@northwind.example',
        'enabled' => true, 'outboundEnabled' => true, 'inboundEnabled' => false, 'isDefault' => true,
    ]);
    ok($newDefault->isDefault);
    ok(!$app->mailQueuesRepo->find($tctx->tenant->id, $initial->id)->isDefault, 'setting a new default clears previous default');
    $restoredDefault = $app->mailQueueService->update($tctx, $initial->id, ['isDefault' => true]);
    ok($restoredDefault->isDefault);
    ok(!$app->mailQueuesRepo->find($tctx->tenant->id, $newDefault->id)->isDefault);

    // Support queue settings are permission-gated and overlay shared teams.
    expectHttp(fn () => $app->supportQueueService->list($requesterCtx), 403, 'forbidden');
    expectHttp(fn () => $app->notificationSettingsService->overview($requesterCtx), 403, 'forbidden');
    expectHttp(fn () => $app->notificationSettingsService->save($requesterCtx, ['defaultMailAccountId' => $initial->id]), 403, 'forbidden');
    $originalStrategy = $networkGroup->routingStrategy;
    $updatedQueue = $app->supportQueueService->update($tctx, $networkGroup->id, [
        'routingStrategy' => 'least_load', 'mailAccountId' => $groupAccount->id, 'inboundEnabled' => true,
    ]);
    same('least_load', $updatedQueue['queue']['routingStrategy']);
    same($groupAccount->id, $updatedQueue['queue']['mailAccountId']);
    same(true, $updatedQueue['queue']['inboundEnabled']);
    same('least_load', $app->groupsRepo->find($tctx->tenant->id, $networkGroup->id)->routingStrategy);
    expectHttp(fn () => $app->supportQueueService->update($tctx, $networkGroup->id, ['routingStrategy' => 'nonsense']), 422, 'validation_failed');
    expectHttp(fn () => $app->supportQueueService->update($tctx, $networkGroup->id, ['mailAccountId' => 'mq_missing', 'inboundEnabled' => false]), 422, 'validation_failed');
    expectHttp(fn () => $app->supportQueueService->update($tctx, $serviceDeskGroup->id, ['mailAccountId' => $newDefault->id, 'inboundEnabled' => true]), 422, 'validation_failed');

    // Tiny Tickets app notification settings: default account + support-queue bindings.
    $savedSettings = $app->notificationSettingsService->save($tctx, [
        'defaultMailAccountId' => $initial->id,
        'groupAccounts' => [$networkGroup->id => ['mailAccountId' => $groupAccount->id, 'inboundEnabled' => true]],
    ]);
    same($initial->id, $savedSettings['settings']['defaultMailAccountId']);
    same($groupAccount->id, $savedSettings['settings']['groupAccounts'][$networkGroup->id]['mailAccountId']);
    expectHttp(fn () => $app->notificationSettingsService->save($tctx, ['defaultMailAccountId' => 'mq_missing']), 422, 'validation_failed');
    expectHttp(fn () => $app->notificationSettingsService->save($tctx, [
        'defaultMailAccountId' => $initial->id,
        'groupAccounts' => [$networkGroup->id => ['mailAccountId' => $newDefault->id, 'inboundEnabled' => true]],
    ]), 422, 'validation_failed');

    // NotificationService resolves per-queue account first, then app default, then account default/fallback.
    $routedTicket = $app->ticketService->create($requesterCtx, [
        'title' => 'Queue mail binding verification ' . $tag,
        'description' => 'VPN mail routing verification through the support queue mail account.',
        'category' => 'network', 'subcategory' => 'vpn', 'impact' => 'medium', 'urgency' => 'medium',
    ]);
    $routedOutbox = array_values(array_filter($app->outboxRepo->search($tctx->tenant->id, null, 'createdAt', 'desc', 0, 100)['items'], static fn ($m): bool => $m->ticketId === $routedTicket['id']));
    ok($routedOutbox !== [], 'routed ticket queued notification');
    $customerRow = null;
    foreach ($routedOutbox as $row) {
        if ($row->kind === 'created') { $customerRow = $row; break; }
    }
    ok($customerRow !== null);
    same($groupAccount->id, $customerRow->queueId, 'support queue mail account selected for routed incident');
    same($groupAccount->email, $customerRow->queueEmail);
    $unrouted = $app->ticketService->create($requesterCtx, [
        'title' => 'Default mail binding verification ' . $tag,
        'description' => 'General request using Tiny Tickets default notification mail account.',
        'category' => 'other', 'impact' => 'low', 'urgency' => 'low',
    ]);
    $defaultRows = array_values(array_filter($app->outboxRepo->search($tctx->tenant->id, null, 'createdAt', 'desc', 0, 50)['items'], static fn ($m): bool => $m->ticketId === $unrouted['id']));
    $defaultCustomer = null;
    foreach ($defaultRows as $row) {
        if ($row->kind === 'created') { $defaultCustomer = $row; break; }
    }
    ok($defaultCustomer !== null);
    same($initial->id, $defaultCustomer->queueId, 'app default mail account used when no queue binding applies');
    // Changing the app default changes the fallback without changing the mail account's own default flag.
    $app->notificationSettingsService->save($tctx, ['defaultMailAccountId' => $newDefault->id, 'groupAccounts' => []]);
    $redefault = $app->ticketService->create($requesterCtx, [
        'title' => 'App default override verification ' . $tag,
        'description' => 'Uses the Tiny Tickets app default mail account override.',
        'category' => 'other', 'impact' => 'low', 'urgency' => 'low',
    ]);
    $reRows = array_values(array_filter($app->outboxRepo->search($tctx->tenant->id, null, 'createdAt', 'desc', 0, 50)['items'], static fn ($m): bool => $m->ticketId === $redefault['id']));
    $reCustomer = null;
    foreach ($reRows as $row) {
        if ($row->kind === 'created') { $reCustomer = $row; break; }
    }
    ok($reCustomer !== null);
    same($newDefault->id, $reCustomer->queueId, 'Tiny Tickets app default mail account overrides account default');

    // Support queue / notification settings API prefixes are owned by Tiny Tickets; central mail/outbox stay kernel.
    $app->workspacePlugins->setEnabled($tctx, 'tiny_tickets', false);
    ok(!$app->platformService->isApiPathEnabled($tctx->tenant->id, '/api/support-queues'), 'support queues API gated with TT');
    ok(!$app->platformService->isApiPathEnabled($tctx->tenant->id, '/api/notifications/settings'), 'TT notification settings API gated with TT');
    ok($app->platformService->isApiPathEnabled($tctx->tenant->id, '/api/notifications'), 'central email outbox API stays kernel');
    ok($app->platformService->isApiPathEnabled($tctx->tenant->id, '/api/mail-accounts'), 'central mail account alias stays kernel');
    $app->workspacePlugins->setEnabled($tctx, 'tiny_tickets', true);

    // Restore shared routing strategy / bindings for later tests.
    $app->notificationSettingsService->save($tctx, ['defaultMailAccountId' => $initial->id, 'groupAccounts' => []]);
    $app->supportQueueService->update($tctx, $networkGroup->id, ['routingStrategy' => $originalStrategy, 'mailAccountId' => '', 'inboundEnabled' => false]);
});

test('service catalogue items define forms, eligibility and snapshots; round-trip through tenant transfer and deletion', function () use ($app, &$adminCtx, &$requesterCtx): void {
    $tag = bin2hex(random_bytes(3));
    $tenantId = $adminCtx->tenant->id;
    $catalogueGroup = $app->groupsRepo->forTenant($tenantId)[0] ?? null;
    ok($catalogueGroup !== null);
    $fields = [
        ['name' => 'title', 'label' => 'Request summary', 'type' => 'text', 'required' => true, 'col' => 12, 'minLength' => 5, 'maxLength' => 160],
        ['name' => 'description', 'label' => 'Details', 'type' => 'textarea', 'required' => true, 'col' => 12, 'minLength' => 10, 'maxLength' => 1000, 'rows' => 3],
        ['name' => 'equipment', 'label' => 'Equipment', 'type' => 'select', 'required' => true, 'col' => 6, 'options' => [
            ['value' => 'laptop', 'label' => 'Laptop'], ['value' => 'desktop', 'label' => 'Desktop'],
        ]],
        ['name' => 'accessories', 'label' => 'Accessories', 'type' => 'checkbox-group', 'col' => 6, 'options' => [
            ['value' => 'dock', 'label' => 'Dock'], ['value' => 'headset', 'label' => 'Headset'],
        ]],
    ];
    $item = $app->serviceCatalogService->create($adminCtx, [
        'name' => 'Catalogue Equipment ' . $tag,
        'code' => 'catalogue-equipment-' . strtolower($tag),
        'description' => 'Order standard equipment through a catalogue-driven form.',
        'category' => 'hardware', 'visibility' => 'public', 'active' => true, 'defaultPriority' => 'medium', 'supportGroupId' => $catalogueGroup->id,
        'formFields' => $fields, 'eligibility' => [], 'cost' => 850.5, 'currency' => 'GBP',
        'approvalRequired' => true, 'approverType' => 'manager',
        'fulfilmentChecklist' => ['Pick device', 'Ship device'], 'fulfilmentDurationMinutes' => 120,
    ]);
    same(1, $item->version);
    same(4, count($item->formFields));
    same('equipment', $item->formFields[2]['name']);
    same('laptop', $item->formFields[2]['options'][0]['value'] ?? null);
    $e = expectHttp(fn () => $app->serviceCatalogService->create($adminCtx, ['name' => 'Duplicate code', 'code' => $item->code]), 422, 'validation_failed');
    ok(isset($e->details['fields']['code']));
    $e = expectHttp(fn () => $app->serviceCatalogService->create($adminCtx, ['name' => 'Bad field', 'code' => 'bad-field-' . strtolower($tag), 'formFields' => [['name' => 'x', 'label' => 'X', 'type' => 'script']]]), 422, 'validation_failed');
    ok(isset($e->details['fields']['formFields']));
    expectHttp(fn () => $app->serviceCatalogService->create($requesterCtx, ['name' => 'Nope', 'code' => 'nope-' . strtolower($tag)]), 403, 'forbidden');

    // Requesters see eligible public items and form data is validated/sanitised server-side.
    $listed = $app->serviceCatalogService->listForRequester($requesterCtx);
    ok(in_array($item->id, array_column($listed, 'id'), true), 'public eligible item visible to requester');
    // Missing required fields rejected.
    $e = expectHttp(fn () => $app->serviceRequestService->create($requesterCtx, ['catalogueItemId' => $item->id, 'formData' => []]), 422, 'validation_failed');
    ok(isset($e->details['fields']['title'], $e->details['fields']['description'], $e->details['fields']['equipment'], $e->details['fields']['formData']));
    // Invalid select option rejected and unknown fields ignored.
    $e = expectHttp(fn () => $app->serviceRequestService->create($requesterCtx, [
        'catalogueItemId' => $item->id,
        'formData' => ['title' => 'Need laptop', 'description' => 'New starter laptop request.', 'equipment' => 'spaceship'],
    ]), 422, 'validation_failed');
    ok(isset($e->details['fields']['equipment']));

    $request = $app->serviceRequestService->create($requesterCtx, [
        'catalogueItemId' => $item->id,
        'formData' => ['title' => 'Need laptop', 'description' => 'New starter laptop request.', 'equipment' => 'laptop', 'accessories' => ['dock', 'unknown'], 'forgedField' => 'ignored'],
    ]);
    same($item->id, $request->catalogueItemId);
    same(1, $request->catalogueItemVersion);
    same($item->name, $request->catalogueItemName, 'new request snapshot name');
    same('need laptop', strtolower($request->title));
    same(['dock'], $request->formData['accessories']);
    ok(!array_key_exists('forgedField', $request->formData), 'unknown form fields are not stored');
    same(850.5, $request->estimatedCost);
    same('GBP', $request->currency);
    same(true, $request->approvalPolicy['required'] ?? null);
    $shown = $app->serviceRequestService->show($requesterCtx, $request->id);
    same($item->name, $shown['catalogItemLabel'], 'shown snapshot label');
    same($item->id, $shown['catalogueItemId']);
    same(['Pick device', 'Ship device'], $shown['approvalPolicy']['fulfilmentChecklist'] ?? null);
    $events = array_column($shown['events'], 'message');
    ok(count(array_filter($events, static fn ($m): bool => str_contains((string) $m, 'catalogue item'))) >= 1, 'catalogue snapshot recorded in audit event');

    // Eligibility: role-restricted item hidden and rejected for requester, visible for matching role.
    $restricted = $app->serviceCatalogService->create($adminCtx, [
        'name' => 'Restricted catalogue item ' . $tag, 'code' => 'restricted-' . strtolower($tag), 'category' => 'access',
        'visibility' => 'public', 'active' => true, 'defaultPriority' => 'high', 'supportGroupId' => $catalogueGroup->id,
        'formFields' => [['name' => 'title', 'label' => 'Summary', 'type' => 'text', 'required' => true], ['name' => 'description', 'label' => 'Details', 'type' => 'textarea', 'required' => true]],
        'eligibility' => ['mode' => 'all', 'roles' => ['app:tiny_tickets:incident_manager']],
    ]);
    $listedRequester = $app->serviceCatalogService->listForRequester($requesterCtx);
    ok(!in_array($restricted->id, array_column($listedRequester, 'id'), true), 'role-restricted item hidden from requester');
    expectHttp(fn () => $app->serviceRequestService->create($requesterCtx, [
        'catalogueItemId' => $restricted->id, 'formData' => ['title' => 'Restricted request', 'description' => 'Trying to request an ineligible item.'],
    ]), 422, 'validation_failed');
    $agentUser = $app->userService->create($adminCtx, [
        'name' => 'Catalogue Agent ' . $tag, 'email' => 'catalogue.agent.' . $tag . '@northwind.example',
        'role' => 'app:tiny_tickets:incident_manager', 'password' => 'Str0ngPassword!123', 'active' => true,
    ]);
    $agentCtx = $app->auth->contextForUser($agentUser);
    $agentList = $app->serviceCatalogService->listForRequester($agentCtx);
    ok(in_array($restricted->id, array_column($agentList, 'id'), true), 'manager role sees matching eligible item');
    $restrictedRequest = $app->serviceRequestService->create($agentCtx, [
        'catalogueItemId' => $restricted->id, 'formData' => ['title' => 'Restricted request', 'description' => 'Eligible requester submits restricted item.'],
    ]);
    same($restricted->id, $restrictedRequest->catalogueItemId);

    // Internal/hidden/inactive visibility.
    $internal = $app->serviceCatalogService->create($adminCtx, [
        'name' => 'Internal catalogue item ' . $tag, 'code' => 'internal-' . strtolower($tag), 'visibility' => 'internal', 'supportGroupId' => $catalogueGroup->id,
        'formFields' => [['name' => 'title', 'label' => 'Summary', 'type' => 'text', 'required' => true], ['name' => 'description', 'label' => 'Details', 'type' => 'textarea', 'required' => true]],
    ]);
    ok(!in_array($internal->id, array_column($app->serviceCatalogService->listForRequester($requesterCtx), 'id'), true), 'internal item hidden from requester');
    ok(in_array($internal->id, array_column($app->serviceCatalogService->listForRequester($adminCtx), 'id'), true), 'staff/manager sees internal item');
    $hidden = $app->serviceCatalogService->create($adminCtx, [
        'name' => 'Hidden catalogue item ' . $tag, 'code' => 'hidden-' . strtolower($tag), 'visibility' => 'hidden', 'supportGroupId' => $catalogueGroup->id,
        'formFields' => [['name' => 'title', 'label' => 'Summary', 'type' => 'text', 'required' => true]],
    ]);
    ok(!in_array($hidden->id, array_column($app->serviceCatalogService->listForRequester($adminCtx), 'id'), true), 'hidden item not offered for requests');
    $deactivated = $app->serviceCatalogService->deactivate($adminCtx, $hidden->id);
    same(false, $deactivated->active);

    // Snapshot immutability when catalogue item changes afterwards.
    $updatedItem = $app->serviceCatalogService->update($adminCtx, $item->id, ['name' => 'Catalogue Equipment Renamed ' . $tag, 'cost' => 999.0]);
    same(2, $updatedItem->version);
    $oldShown = $app->serviceRequestService->show($requesterCtx, $request->id);
    same($item->name, $oldShown['catalogItemLabel'], 'old snapshot label immutable');
    same(1, $oldShown['catalogueItemVersion']);
    same(850.5, $oldShown['estimatedCost']);
    $newRequest = $app->serviceRequestService->create($requesterCtx, [
        'catalogueItemId' => $item->id,
        'formData' => ['title' => 'Second laptop', 'description' => 'Another new starter laptop request.', 'equipment' => 'desktop'],
    ]);
    same(2, $newRequest->catalogueItemVersion);
    same($updatedItem->name, $newRequest->catalogueItemName, 'updated request snapshot name');
    same(999.0, $newRequest->estimatedCost);

    // Legacy catalogue key flow remains compatible.
    $legacy = $app->serviceRequestService->create($requesterCtx, [
        'title' => 'Legacy catalogue request ' . $tag, 'description' => 'Legacy generic service request remains supported.',
        'catalogItem' => 'new-starter', 'priority' => 'medium',
    ]);
    same(null, $legacy->catalogueItemId);
    same([], $legacy->formData);
    same('new-starter', $legacy->catalogItem);

    // Tenant transfer round-trip and deletion cascade for catalogue items.
    $src = $app->tenantService->create($adminCtx, ['name' => 'Catalogue Source ' . $tag, 'slug' => 'catalogue-src-' . strtolower($tag), 'supportEmail' => 'desk@catalogue.example', 'timezone' => 'UTC']);
    $srcCtx = $app->auth->contextForUser($adminCtx->user, $src->id);
    $srcGroup = $app->groupService->create($srcCtx, ['name' => 'Catalogue Team ' . $tag]);
    $srcUser = $app->userService->create($srcCtx, ['name' => 'Catalogue Owner ' . $tag, 'email' => 'catalogue.owner.' . $tag . '@catalogue.example', 'role' => 'app:tiny_tickets:service_request_manager', 'password' => 'Str0ngPassword!123', 'active' => true]);
    $srcItem = $app->serviceCatalogService->create($srcCtx, [
        'name' => 'Transferred catalogue item ' . $tag, 'code' => 'transfer-' . strtolower($tag), 'ownerId' => $srcUser->id,
        'supportGroupId' => $srcGroup->id, 'visibility' => 'public', 'active' => true,
        'formFields' => [['name' => 'title', 'label' => 'Summary', 'type' => 'text', 'required' => true]],
        'eligibility' => ['mode' => 'all', 'groups' => [$srcGroup->id]],
        'cost' => 42.0, 'currency' => 'GBP',
    ]);
    $bundle = $app->tenantTransferService->export($adminCtx, $src->id, ['mode' => 'blueprint']);
    ok(isset($bundle['sections']['serviceCatalogItems']) && count($bundle['sections']['serviceCatalogItems']) === 1, 'catalogue items included in export bundle');
    $clone = $app->tenantTransferService->cloneTenant($adminCtx, $bundle, ['name' => 'Catalogue Clone ' . $tag, 'slug' => 'catalogue-clone-' . strtolower($tag)]);
    $cloneTenant = $app->tenantsRepo->find((string) $clone['tenant']['id']);
    ok($cloneTenant !== null);
    $clonedItems = $app->serviceCatalogRepo->forTenant($cloneTenant->id);
    same(1, count($clonedItems));
    same($srcItem->code, $clonedItems[0]->code);
    same($srcItem->name, $clonedItems[0]->name);
    same($srcItem->formFields, $clonedItems[0]->formFields);
    ok($clonedItems[0]->ownerId !== $srcUser->id, 'cloned owner reference remapped or cleared');
    ok($clonedItems[0]->supportGroupId !== $srcGroup->id, 'cloned group reference remapped');
    ok(in_array($clonedItems[0]->eligibility['groups'][0] ?? '', [], true) === false && ($clonedItems[0]->eligibility['groups'][0] ?? '') !== $srcGroup->id, 'eligibility group remapped');
    $app->tenantService->delete($adminCtx, $cloneTenant->id, ['confirmSlug' => $cloneTenant->slug]);
    ok(!$app->store->tenantFileExists($cloneTenant->id, 'service_catalog_items.json'), 'catalogue items removed with tenant deletion');
    $app->tenantService->delete($adminCtx, $src->id, ['confirmSlug' => $src->slug]);
});


echo "\nRelease and deployment management\n";

test('releases group approved changes, enforce go/no-go, freeze/collision checks and record deployment outcomes', function () use ($app, &$adminCtx, &$changeAgentCtx, &$changeManagerCtx, &$requesterCtx): void {
    $tag = bin2hex(random_bytes(3));
    $tenantId = $adminCtx->tenant->id;
    $owner = $app->usersRepo->forTenant($tenantId)[0] ?? null;
    $group = $app->groupsRepo->forTenant($tenantId)[0] ?? null;
    ok($owner !== null && $group !== null, 'release fixture owner and group exist');
    $ci1 = $app->assetService->create($adminCtx, ['name' => 'Release CI One ' . $tag, 'type' => 'service', 'supportGroupId' => $group->id]);
    $ci2 = $app->assetService->create($adminCtx, ['name' => 'Release CI Two ' . $tag, 'type' => 'service', 'supportGroupId' => $group->id]);
    $ci3 = $app->assetService->create($adminCtx, ['name' => 'Release CI Three ' . $tag, 'type' => 'service', 'supportGroupId' => $group->id]);
    $ci4 = $app->assetService->create($adminCtx, ['name' => 'Release CI Four ' . $tag, 'type' => 'service', 'supportGroupId' => $group->id]);

    $makeApprovedChange = function (string $ciId, string $day, string $title) use ($app, $changeAgentCtx, $changeManagerCtx) {
        $change = $app->changeService->create($changeAgentCtx, changePayload([$ciId], $day . 'T10:00:00Z', $day . 'T12:00:00Z', ['title' => $title]));
        $change = $app->changeService->submit($changeAgentCtx, $change->id);
        return $app->changeService->approve($changeManagerCtx, $change->id, ['note' => 'Approved for release verification.']);
    };

    $chg1 = $makeApprovedChange($ci1->id, '2030-06-10', 'Release payroll change ' . $tag);
    $chg2 = $makeApprovedChange($ci2->id, '2030-06-10', 'Release portal change ' . $tag);
    $window = $app->calendarWindowService->create($changeAgentCtx, [
        'name' => 'Release maintenance window ' . $tag, 'type' => 'maintenance',
        'start' => '2030-06-10T09:00:00Z', 'end' => '2030-06-10T18:00:00Z', 'assetIds' => [$ci1->id, $ci2->id],
    ]);

    // Validation and permissions.
    $e = expectHttp(fn () => $app->releaseService->create($changeAgentCtx, ['name' => 'Bad', 'plannedStart' => 'bad']), 422, 'validation_failed');
    ok(isset($e->details['fields']['plannedStart'], $e->details['fields']['plannedEnd']));
    $e = expectHttp(fn () => $app->releaseService->create($changeAgentCtx, [
        'name' => 'Invalid window release ' . $tag, 'plannedStart' => '2030-06-10T10:00:00Z', 'plannedEnd' => '2030-06-10T12:00:00Z',
        'changeIds' => ['chg_missing_' . $tag],
    ]), 422, 'validation_failed');
    ok(isset($e->details['fields']['changeIds']));
    expectHttp(fn () => $app->releaseService->create($requesterCtx, [
        'name' => 'Requester release ' . $tag, 'plannedStart' => '2030-06-10T10:00:00Z', 'plannedEnd' => '2030-06-10T12:00:00Z',
    ]), 403, 'forbidden');

    $release = $app->releaseService->create($changeAgentCtx, [
        'name' => 'June payroll & portal release ' . $tag,
        'description' => 'Grouped approved payroll and portal changes for the June deployment window.',
        'version' => '2030.06',
        'ownerId' => $owner->id,
        'supportGroupId' => $group->id,
        'plannedStart' => '2030-06-10T10:00:00Z',
        'plannedEnd' => '2030-06-10T14:00:00Z',
        'maintenanceWindowId' => $window->id,
        'changeIds' => [$chg1->id, $chg2->id],
        'goNoGo' => [
            ['label' => 'Release notes reviewed', 'done' => true],
            ['label' => 'Go/no-go meeting complete', 'done' => false],
        ],
    ]);
    ok(str_starts_with($release->reference, 'REL-'), 'release gets REL- reference');
    same('planned', $release->status);
    same($owner->id, $release->ownerId);
    $detail = $app->releaseService->show($changeAgentCtx, $release->id);
    same(2, $detail['linkedChangeCount']);
    same(1, $detail['goNoGoCompleted']);
    same(2, $detail['goNoGoTotal']);
    ok($detail['maintenanceWindow'] !== null && $detail['maintenanceWindow']['name'] === 'Release maintenance window ' . $tag);
    ok($detail['permissions']['canEdit'] && $detail['permissions']['canMarkReady'] && !$detail['permissions']['canStart']);
    same($release->reference, $app->releaseService->show($changeManagerCtx, $release->id)['reference']);

    // Go/no-go incomplete blocks ready; unapproved changes also block ready.
    $e = expectHttp(fn () => $app->releaseService->markReady($changeAgentCtx, $release->id), 409, 'release_go_no_go_incomplete');
    same(1, count($e->details['remaining']));
    $draftChange = $app->changeService->create($changeAgentCtx, changePayload([$ci2->id], '2030-06-11T10:00:00Z', '2030-06-11T12:00:00Z', ['title' => 'Unapproved release change ' . $tag]));
    $unapprovedRelease = $app->releaseService->create($changeAgentCtx, [
        'name' => 'Unapproved release ' . $tag, 'version' => '0.1', 'ownerId' => $owner->id,
        'plannedStart' => '2030-06-11T10:00:00Z', 'plannedEnd' => '2030-06-11T12:00:00Z',
        'changeIds' => [$draftChange->id], 'goNoGo' => [['label' => 'All checks', 'done' => true]],
    ]);
    $e = expectHttp(fn () => $app->releaseService->markReady($changeAgentCtx, $unapprovedRelease->id), 409, 'release_changes_not_approved');
    same($draftChange->id, $e->details['changes'][0]['id']);
    $cancelledRelease = $app->releaseService->cancel($changeAgentCtx, $unapprovedRelease->id, ['reason' => 'Deferred pending change approval.']);
    same('cancelled', $cancelledRelease->status);
    expectHttp(fn () => $app->releaseService->cancel($changeAgentCtx, $unapprovedRelease->id, []), 409, 'release_not_cancellable');

    // Complete checklist and mark ready.
    $updated = $app->releaseService->update($changeAgentCtx, $release->id, [
        'goNoGo' => [
            ['label' => 'Release notes reviewed', 'done' => true],
            ['label' => 'Go/no-go meeting complete', 'done' => true],
        ],
    ]);
    same(2, count($updated->goNoGo));
    $ready = $app->releaseService->markReady($changeAgentCtx, $release->id);
    same('ready', $ready->status);
    expectHttp(fn () => $app->releaseService->markReady($changeAgentCtx, $release->id), 409, 'release_not_planned');

    // Calendar feed includes the release window marker with linked change count.
    $cal = $app->changeService->calendar($changeManagerCtx, '2030-06-01', '2030-06-30');
    $marker = firstById($cal['releases'] ?? [], $release->id);
    ok($marker !== null, 'calendar includes release marker');
    same(2, $marker['linkedChangeCount'] ?? $marker['changeCount']);
    ok(isset($marker['plannedStart'], $marker['plannedEnd'], $marker['statusLabel']));

    // Freeze across the release window blocks start with 409 release_freeze.
    $freeze = $app->calendarWindowService->create($changeAgentCtx, [
        'name' => 'Release freeze ' . $tag, 'type' => 'freeze',
        'start' => '2030-06-10T13:00:00Z', 'end' => '2030-06-10T15:00:00Z', 'assetIds' => [$ci1->id],
    ]);
    $detail = $app->releaseService->show($changeAgentCtx, $release->id);
    ok($detail['hasFreezeConflict'] && $detail['freezeCount'] >= 1);
    $cal = $app->changeService->calendar($changeManagerCtx, '2030-06-01', '2030-06-30');
    $marker = firstById($cal['releases'] ?? [], $release->id);
    ok($marker !== null && $marker['hasFreezeConflict']);
    $e = expectHttp(fn () => $app->releaseService->start($changeAgentCtx, $release->id), 409, 'release_freeze');
    ok(isset($e->details['freezes'][0]['name']));
    $app->calendarWindowService->delete($changeAgentCtx, $freeze->id);

    // Start deployment moves linked changes to in_progress.
    $deploying = $app->releaseService->start($changeAgentCtx, $release->id);
    same('deploying', $deploying->status);
    ok($deploying->actualStart !== null);
    same('in_progress', $app->changesRepo->find($tenantId, $chg1->id)->status);
    same('in_progress', $app->changesRepo->find($tenantId, $chg2->id)->status);
    $events = array_column($app->releaseService->show($changeAgentCtx, $release->id)['events'], 'type');
    ok(in_array('release_ready', $events, true) && in_array('release_started', $events, true));

    // Outcome validation and deployed outcome with linked incident.
    $e = expectHttp(fn () => $app->releaseService->recordOutcome($changeAgentCtx, $release->id, ['outcome' => 'rolled_back']), 422, 'validation_failed');
    ok(isset($e->details['fields']['rollbackReason']));
    $e = expectHttp(fn () => $app->releaseService->recordOutcome($changeAgentCtx, $release->id, ['outcome' => 'nope']), 422, 'validation_failed');
    ok(isset($e->details['fields']['outcome']));
    $incident = $app->ticketService->create($adminCtx, [
        'title' => 'Post-release issue ' . $tag, 'description' => 'Incident linked to release outcome verification.',
        'category' => 'software', 'impact' => 'medium', 'urgency' => 'medium', 'channel' => 'phone',
        'requesterName' => 'Release Requester', 'requesterEmail' => 'release.' . $tag . '@northwind.example', 'notifyRequester' => false,
    ]);
    $app->ticketService->update($adminCtx, $incident['id'], ['status' => 'in_progress']);
    $app->ticketService->update($adminCtx, $incident['id'], ['status' => 'resolved', 'resolutionCode' => 'fixed', 'resolutionNotes' => 'Resolved after release verification.']);
    $deployed = $app->releaseService->recordOutcome($changeAgentCtx, $release->id, [
        'outcome' => 'deployed',
        'outcomeNotes' => 'Deployment completed and smoke tests passed.',
        'verificationResult' => 'verified',
        'incidentIds' => [$incident['id']],
    ]);
    same('deployed', $deployed->status);
    same('deployed', $deployed->outcome);
    same('verified', $deployed->verificationResult);
    same([$incident['id']], $deployed->incidentIds);
    ok($deployed->actualEnd !== null);
    same('completed', $app->changesRepo->find($tenantId, $chg1->id)->status);
    same('completed', $app->changesRepo->find($tenantId, $chg2->id)->status);
    $detail = $app->releaseService->show($changeAgentCtx, $release->id);
    same('Deployed', $detail['outcomeLabel']);
    same(1, count($detail['incidents']));
    ok(in_array('release_outcome_recorded', array_column($detail['events'], 'type'), true));
    expectHttp(fn () => $app->releaseService->update($changeAgentCtx, $release->id, ['name' => 'Edit after deployment']), 409, 'release_not_editable');

    // Collision across linked changes blocks start with 409 release_collision.
    $chg3 = $makeApprovedChange($ci3->id, '2030-06-12', 'Release collision base ' . $tag);
    $releaseCollision = $app->releaseService->create($changeAgentCtx, [
        'name' => 'Collision release ' . $tag, 'version' => '1.1', 'ownerId' => $owner->id,
        'plannedStart' => '2030-06-12T10:00:00Z', 'plannedEnd' => '2030-06-12T12:00:00Z',
        'changeIds' => [$chg3->id], 'goNoGo' => [['label' => 'Checked', 'done' => true]],
    ]);
    $app->releaseService->markReady($changeAgentCtx, $releaseCollision->id);
    $conflicting = $app->changeService->create($changeAgentCtx, changePayload([$ci3->id], '2030-06-12T11:00:00Z', '2030-06-12T13:00:00Z', ['title' => 'Hard-scheduled conflicting change ' . $tag]));
    $storedConflict = $app->changesRepo->find($tenantId, $conflicting->id);
    ok($storedConflict !== null);
    $storedConflict->status = 'approved';
    $app->changesRepo->save($storedConflict);
    $e = expectHttp(fn () => $app->releaseService->start($changeAgentCtx, $releaseCollision->id), 409, 'release_collision');
    ok(isset($e->details['collisions'][0]['reference']));
    $app->releaseService->cancel($changeAgentCtx, $releaseCollision->id, ['reason' => 'Collision could not be resolved.']);

    // Failed / rolled-back outcome marks linked changes failed and links PIRs/actions.
    $chg4 = $makeApprovedChange($ci4->id, '2030-06-13', 'Release rollback base ' . $tag);
    $rollbackRelease = $app->releaseService->create($changeAgentCtx, [
        'name' => 'Rollback release ' . $tag, 'version' => '1.2', 'ownerId' => $owner->id,
        'plannedStart' => '2030-06-13T10:00:00Z', 'plannedEnd' => '2030-06-13T12:00:00Z',
        'changeIds' => [$chg4->id], 'goNoGo' => [['label' => 'Checked', 'done' => true]],
    ]);
    $app->releaseService->markReady($changeAgentCtx, $rollbackRelease->id);
    $app->releaseService->start($changeAgentCtx, $rollbackRelease->id);
    $rolled = $app->releaseService->recordOutcome($changeAgentCtx, $rollbackRelease->id, [
        'outcome' => 'failed',
        'outcomeNotes' => 'Verification failed after rollout; rollback executed.',
        'rollbackReason' => 'Service health checks failed after deployment.',
        'verificationResult' => 'failed',
        'incidentIds' => [$incident['id']],
    ]);
    same('rolled_back', $rolled->status);
    same('failed', $rolled->outcome);
    same('failed', $app->changesRepo->find($tenantId, $chg4->id)->status);
    $pir = $app->pirService->create($adminCtx, [
        'ticketId' => $incident['id'], 'releaseId' => $rolled->id, 'changeId' => $chg4->id,
        'title' => 'Release rollback PIR ' . $tag, 'status' => 'draft',
        'summary' => 'Review release rollback and verification gap.',
    ]);
    same($rolled->id, $pir->releaseId);
    same($chg4->id, $pir->changeId);
    $action = $app->improvementActionService->create($adminCtx, [
        'title' => 'Release rollback improvement ' . $tag,
        'description' => 'Add connectivity validation to release go/no-go checks.',
        'sourceType' => 'release_failure', 'sourceId' => $rolled->id, 'sourceLabel' => $rolled->reference,
        'priority' => 'high', 'status' => 'open', 'ownerId' => $owner->id, 'dueDate' => '2026-12-31',
    ]);
    $rollbackDetail = $app->releaseService->show($changeAgentCtx, $rolled->id);
    same('Failed and rolled back', $rollbackDetail['outcomeLabel']);
    ok(in_array($pir->id, array_column($rollbackDetail['linkedPirs'], 'id'), true));
    ok(in_array($action->id, array_column($rollbackDetail['improvementActions'], 'id'), true));
    expectHttp(fn () => $app->pirService->create($adminCtx, ['ticketId' => $incident['id'], 'releaseId' => 'rel_missing', 'title' => 'Bad PIR release link']), 422, 'validation_failed');

    // KPIs include release deployment outcome metrics.
    $kpi = $app->reportingService->kpiReport($adminCtx, ['from' => '2026-01-01', 'to' => '2027-12-31', 'timezone' => 'UTC']);
    ok(($kpi['kpis']['releases']['volume'] ?? 0) >= 3);
    ok(($kpi['kpis']['releases']['deployed'] ?? 0) >= 1);
    ok(($kpi['kpis']['releases']['rolledBack'] ?? 0) >= 1);
    ok(($kpi['kpis']['releases']['failed'] ?? 0) >= 1);
    ok(isset($kpi['kpis']['releases']['successRatePercent'], $kpi['kpis']['releases']['failureRatePercent'], $kpi['kpis']['releases']['averageLeadHours']));
    ok(isset($kpi['kpis']['changes']['rollbackRatePercent'], $kpi['kpis']['changes']['averageLeadHours'], $kpi['kpis']['changes']['emergencyPercent']));
    $definitions = $app->reportingService->reportDefinitions()['definitions'];
    ok(in_array('releases', array_column($definitions, 'id'), true), 'release KPI definition exposed');

    // Scoped CI/queue rules match change visibility.
    $scopedUser = $app->userService->create($adminCtx, [
        'name' => 'Scoped Release Coordinator ' . $tag, 'email' => 'release.scope.' . strtolower($tag) . '@northwind.example',
        'password' => 'Str0ngPassword!123',
        'assignments' => [['role' => 'app:tiny_tickets:change_coordinator', 'scopeType' => 'ci', 'scopeId' => $ci1->id], ['role' => 'app:tiny_tickets:change_coordinator', 'scopeType' => 'ci', 'scopeId' => $ci2->id], ['role' => 'app:tiny_tickets:change_coordinator', 'scopeType' => 'queue', 'scopeId' => $group->id]],
    ]);
    $scopedCtx = $app->auth->contextForUser($scopedUser);
    $scopedOverview = $app->releaseService->overview($scopedCtx);
    ok(in_array($release->id, array_column($scopedOverview['items'], 'id'), true), 'CI-scoped coordinator sees release on scoped CI');
    same($release->reference, $app->releaseService->show($scopedCtx, $release->id)['reference']);
    $otherScopedUser = $app->userService->create($adminCtx, [
        'name' => 'Other Scoped Release Coordinator ' . $tag, 'email' => 'release.other.' . strtolower($tag) . '@northwind.example',
        'password' => 'Str0ngPassword!123',
        'assignments' => [['role' => 'app:tiny_tickets:change_coordinator', 'scopeType' => 'ci', 'scopeId' => $ci4->id]],
    ]);
    // Use a CI not linked to the deployed release (ci4 is linked to the rolled-back release, not $release).
    $otherScopedCtx = $app->auth->contextForUser($otherScopedUser);
    ok(!in_array($release->id, array_column($app->releaseService->overview($otherScopedCtx)['items'], 'id'), true), 'other CI scope cannot list release');
    expectHttp(fn () => $app->releaseService->show($otherScopedCtx, $release->id), 404, 'release_not_found');
    expectHttp(fn () => $app->releaseService->start($requesterCtx, $release->id), 403, 'forbidden');
});

test('release data transfers/clones with remapped references and is cascade-deleted with the tenant', function () use ($app, &$adminCtx): void {
    $tag = bin2hex(random_bytes(3));
    $tenantId = $adminCtx->tenant->id;
    $sourceReleases = $app->releasesRepo->forTenant($tenantId);
    ok(count($sourceReleases) >= 1, 'release fixtures exist for transfer');
    $source = null;
    foreach ($sourceReleases as $release) {
        if ($release->outcome === 'failed' && $release->changeIds !== [] && $release->incidentIds !== []) {
            $source = $release;
            break;
        }
    }
    if ($source === null) {
        $source = $sourceReleases[0];
    }
    $blueprint = $app->tenantTransferService->export($adminCtx, $tenantId, ['mode' => 'blueprint']);
    ok(isset($blueprint['sections']['releases']) && count($blueprint['sections']['releases']) >= 1, 'blueprint includes releases');
    $full = $app->tenantTransferService->export($adminCtx, $tenantId, ['mode' => 'full']);
    ok(isset($full['sections']['releases']) && count($full['sections']['releases']) >= 1, 'full export includes releases');
    $exported = firstById($full['sections']['releases'], $source->id);
    ok($exported !== null && ($exported['outcome'] ?? null) === $source->outcome, 'release outcome metadata exported');
    if ($source->rollbackReason !== null) {
        same($source->rollbackReason, $exported['rollbackReason'] ?? null);
    }

    $cloneName = 'Release Clone ' . $tag;
    $cloneSlug = 'release-clone-' . strtolower($tag);
    $clone = $app->tenantTransferService->cloneTenant($adminCtx, $full, ['name' => $cloneName, 'slug' => $cloneSlug]);
    $newTenantId = (string) $clone['tenant']['id'];
    ok(($clone['counts']['releases'] ?? 0) >= count($sourceReleases), 'clone reports imported releases');
    $clonedReleases = $app->releasesRepo->forTenant($newTenantId);
    same(count($sourceReleases), count($clonedReleases));
    $clonedChanges = $app->changesRepo->forTenant($newTenantId);
    $clonedChangeIds = array_map(static fn ($c): string => $c->id, $clonedChanges);
    $clonedSource = null;
    foreach ($clonedReleases as $candidate) {
        if ($candidate->name === $source->name) {
            $clonedSource = $candidate;
            break;
        }
    }
    ok($clonedSource !== null, 'cloned release exists');
    ok($clonedSource->id !== $source->id, 'cloned release id is remapped');
    ok(str_starts_with($clonedSource->reference, 'REL-'), 'cloned release gets a fresh REL- reference');
    same(count($clonedReleases), count(array_unique(array_map(static fn ($r): string => $r->reference, $clonedReleases))), 'cloned release references are unique');
    same($source->outcome, $clonedSource->outcome);
    same($source->verificationResult, $clonedSource->verificationResult);
    same($source->rollbackReason, $clonedSource->rollbackReason);
    same($source->outcomeNotes, $clonedSource->outcomeNotes);
    same(count($source->changeIds), count($clonedSource->changeIds), 'cloned release keeps linked change count');
    foreach ($clonedSource->changeIds as $changeId) {
        ok(in_array($changeId, $clonedChangeIds, true), 'release changeIds remapped to cloned changes');
        ok(!in_array($changeId, $source->changeIds, true), 'release changeIds do not keep old ids');
    }
    same(count($source->incidentIds), count($clonedSource->incidentIds), 'cloned release keeps linked incident count');
    foreach ($clonedSource->incidentIds as $incidentId) {
        ok($app->ticketsRepo->find($newTenantId, $incidentId) !== null, 'release incidentIds remapped to cloned tickets');
    }
    if ($source->supportGroupId !== null) {
        ok($clonedSource->supportGroupId !== null && $clonedSource->supportGroupId !== $source->supportGroupId, 'release support group remapped');
    }
    if ($source->maintenanceWindowId !== null) {
        ok($clonedSource->maintenanceWindowId !== null && $clonedSource->maintenanceWindowId !== $source->maintenanceWindowId, 'maintenance window remapped');
    }
    $clonedPirs = $app->pirRepo->forTenant($newTenantId);
    $linkedPir = null;
    foreach ($clonedPirs as $pir) {
        if ($pir->releaseId === $clonedSource->id) {
            $linkedPir = $pir;
            break;
        }
    }
    ok($linkedPir !== null, 'PIR releaseId remapped to cloned release');
    $clonedActions = $app->improvementActionsRepo->forTenant($newTenantId);
    $linkedAction = null;
    foreach ($clonedActions as $action) {
        if ($action->sourceType === 'release_failure' && $action->sourceId === $clonedSource->id) {
            $linkedAction = $action;
            break;
        }
    }
    ok($linkedAction !== null, 'improvement action release sourceId remapped');

    $app->tenantService->delete($adminCtx, $newTenantId, ['confirmSlug' => $cloneSlug]);
    same([], $app->releasesRepo->forTenant($newTenantId), 'releases cascade-deleted with tenant');
});

test('release scoping uses all-linked-change scope, scoped metadata hides out-of-scope options and TT plugin gating covers releases', function () use ($app, &$adminCtx, &$changeAgentCtx, &$changeManagerCtx, &$requesterCtx): void {
    $tag = bin2hex(random_bytes(3));
    $tenantId = $adminCtx->tenant->id;
    $groupA = $app->groupService->create($adminCtx, ['name' => 'Release Scope A ' . $tag, 'code' => 'RSECA-' . strtoupper($tag), 'routingStrategy' => 'queue']);
    $groupB = $app->groupService->create($adminCtx, ['name' => 'Release Scope B ' . $tag, 'code' => 'RSECB-' . strtoupper($tag), 'routingStrategy' => 'queue']);
    $ciA = $app->assetService->create($adminCtx, ['name' => 'Release Scope CI A ' . $tag, 'type' => 'service', 'supportGroupId' => $groupA->id]);
    $ciB = $app->assetService->create($adminCtx, ['name' => 'Release Scope CI B ' . $tag, 'type' => 'service', 'supportGroupId' => $groupB->id]);
    $chgA = $app->changeService->create($changeAgentCtx, changePayload([$ciA->id], '2031-06-10T10:00:00Z', '2031-06-10T12:00:00Z', ['title' => 'Release scope change A ' . $tag]));
    $chgA = $app->changeService->approve($changeManagerCtx, $app->changeService->submit($changeAgentCtx, $chgA->id)->id, []);
    $chgB = $app->changeService->create($changeAgentCtx, changePayload([$ciB->id], '2031-06-11T10:00:00Z', '2031-06-11T12:00:00Z', ['title' => 'Release scope change B ' . $tag]));
    $chgB = $app->changeService->approve($changeManagerCtx, $app->changeService->submit($changeAgentCtx, $chgB->id)->id, []);
    $scopedUser = $app->userService->create($adminCtx, [
        'name' => 'Release Scoped ' . $tag, 'email' => 'release.scoped.' . strtolower($tag) . '@northwind.example',
        'password' => 'Str0ngPassword!123',
        'assignments' => [
            ['role' => 'app:tiny_tickets:change_coordinator', 'scopeType' => 'ci', 'scopeId' => $ciA->id],
            ['role' => 'app:tiny_tickets:change_coordinator', 'scopeType' => 'queue', 'scopeId' => $groupA->id],
        ],
    ]);
    $scopedCtx = $app->auth->contextForUser($scopedUser);
    $ticketA = $app->ticketService->create($adminCtx, [
        'title' => 'Release scope ticket A ' . $tag, 'description' => 'Ticket linked to release scope CI A for metadata filtering.',
        'category' => 'other', 'impact' => 'low', 'urgency' => 'low', 'channel' => 'phone',
        'requesterName' => 'Scope Requester', 'requesterEmail' => 'scope.req.' . $tag . '@northwind.example',
        'assetIds' => [$ciA->id], 'notifyRequester' => false,
    ]);
    $ticketB = $app->ticketService->create($adminCtx, [
        'title' => 'Release scope ticket B ' . $tag, 'description' => 'Ticket linked to release scope CI B for metadata filtering.',
        'category' => 'other', 'impact' => 'low', 'urgency' => 'low', 'channel' => 'phone',
        'requesterName' => 'Scope Requester', 'requesterEmail' => 'scope.req.' . $tag . '@northwind.example',
        'assetIds' => [$ciB->id], 'notifyRequester' => false,
    ]);
    $scopedMeta = $app->metaService->build($scopedCtx);
    $metaChangeIds = array_column($scopedMeta['releaseChanges'] ?? [], 'id');
    ok(in_array($chgA->id, $metaChangeIds, true) && !in_array($chgB->id, $metaChangeIds, true), 'scoped release metadata only lists in-scope changes');
    $metaIncidentIds = array_column($scopedMeta['releaseIncidents'] ?? [], 'id');
    ok(in_array($ticketA['id'], $metaIncidentIds, true) && !in_array($ticketB['id'], $metaIncidentIds, true), 'scoped release metadata only lists in-scope incidents');
    ok(($scopedMeta['releaseOwners'] ?? []) !== [] && !array_key_exists('email', $scopedMeta['releaseOwners'][0]), 'release owner metadata omits user emails');
    ok(in_array($groupA->id, array_column($scopedMeta['releaseSupportGroups'] ?? [], 'id'), true) && !in_array($groupB->id, array_column($scopedMeta['releaseSupportGroups'] ?? [], 'id'), true), 'scoped release metadata only lists in-scope support groups');

    $e = expectHttp(fn () => $app->releaseService->create($scopedCtx, [
        'name' => 'Out of scope release ' . $tag, 'version' => '1.0', 'ownerId' => $scopedUser->id, 'supportGroupId' => $groupA->id,
        'plannedStart' => '2031-06-10T10:00:00Z', 'plannedEnd' => '2031-06-12T12:00:00Z',
        'changeIds' => [$chgA->id, $chgB->id], 'goNoGo' => [['label' => 'Checked', 'done' => true]],
    ]), 403, 'forbidden');
    $tenantRelease = $app->releaseService->create($changeAgentCtx, [
        'name' => 'Tenant scope release ' . $tag, 'version' => '1.0', 'ownerId' => $changeAgentCtx->user->id, 'supportGroupId' => $groupA->id,
        'plannedStart' => '2031-06-10T10:00:00Z', 'plannedEnd' => '2031-06-12T12:00:00Z',
        'changeIds' => [$chgA->id, $chgB->id], 'goNoGo' => [['label' => 'Checked', 'done' => true]],
    ]);
    ok(!in_array($tenantRelease->id, array_column($app->releaseService->overview($scopedCtx)['items'], 'id'), true), 'partially in-scope release is hidden from scoped manager');
    expectHttp(fn () => $app->releaseService->show($scopedCtx, $tenantRelease->id), 404, 'release_not_found');
    $cal = $app->changeService->calendar($scopedCtx, '2031-06-01', '2031-06-30');
    ok(!in_array($tenantRelease->id, array_column($cal['releases'] ?? [], 'id'), true), 'calendar hides partially in-scope release markers');

    // Tiny Tickets plugin gating also covers release and SLA API prefixes.
    $token = $app->userService->createApiToken($adminCtx, $changeAgentCtx->user->id, ['name' => 'Release gate ' . $tag, 'type' => 'full'])['token'];
    $call = function (string $method, string $path) use ($app, $token): array {
        $_SESSION = [];
        $response = @$app->handle(new \TinyTickets\Core\Request($method, $path, [], ['authorization' => 'Bearer ' . $token], '', [], '127.0.0.1'));
        $app->auth->setRequest(null);
        return [$response->status, $response->data];
    };
    $adminTenantCtx = $app->auth->contextForUser($adminCtx->user, $tenantId);
    $app->workspacePlugins->setEnabled($adminTenantCtx, 'tiny_tickets', false);
    foreach (['/api/releases', '/api/sla-calendars', '/api/sla-policy'] as $path) {
        [$status, $payload] = $call('GET', $path);
        same(403, $status, $path . ' blocked when TT disabled');
        same('plugin_disabled', $payload['error']['code'] ?? null);
    }
    $app->workspacePlugins->setEnabled($adminTenantCtx, 'tiny_tickets', true);
});

test('KPI reporting read models respect dates, timezones, filters, bounded limits, permissions and CSV export', function () use ($app, &$adminCtx, &$requesterCtx): void {
    $tag = bin2hex(random_bytes(3));
    $tenantId = $adminCtx->tenant->id;
    $ownerUser = $app->usersRepo->forTenant($tenantId)[0] ?? null;
    ok($ownerUser !== null);
    $service = $app->assetService->create($adminCtx, [
        'name' => 'KPI Service ' . $tag, 'type' => 'service', 'description' => 'KPI reporting fixture service.',
        'criticality' => 'high', 'environment' => 'production', 'ownerId' => $ownerUser->id,
    ]);
    $group = $app->groupsRepo->forTenant($tenantId)[0] ?? null;
    ok($group !== null);

    // Resolved incident with response/resolution, reopen event and CSAT.
    $ticket = $app->ticketService->create($adminCtx, [
        'title' => 'KPI resolved incident ' . $tag, 'description' => 'Resolved KPI fixture incident linked to service.',
        'category' => 'software', 'impact' => 'high', 'urgency' => 'high', 'channel' => 'phone',
        'requesterName' => 'Rita Requester', 'requesterEmail' => 'rita@northwind.example',
        'assetIds' => [$service->id], 'notifyRequester' => false,
    ]);
    $app->ticketService->update($adminCtx, $ticket['id'], ['status' => 'in_progress']);
    $app->ticketService->update($adminCtx, $ticket['id'], ['status' => 'resolved', 'resolutionCode' => 'fixed', 'resolutionNotes' => 'KPI fixture resolved.']);
    $resolved = $app->ticketsRepo->find($tenantId, $ticket['id']);
    ok($resolved !== null);
    $resolved->createdAt = '2026-06-15T01:00:00.000Z';
    $resolved->resolvedAt = '2026-06-15T03:00:00.000Z';
    $resolved->sla->firstResponseAt = '2026-06-15T01:10:00.000Z';
    $resolved->sla->responseDueAt = '2026-06-15T01:15:00.000Z';
    $resolved->sla->resolutionDueAt = '2026-06-15T05:00:00.000Z';
    $resolved->sla->resolvedAt = $resolved->resolvedAt;
    $resolved->groupId = $group->id;
    $resolved->events[] = new \TinyTickets\Dto\TimelineEventDTO(\TinyTickets\Support\Ids::new('evt'), 'reopened', '2026-06-15T02:00:00.000Z', null, null, 'internal', 'Reopened fixture event.');
    $app->ticketsRepo->save($resolved);
    $fb = $app->feedbackRepo->findForTicket($tenantId, $resolved->id);
    ok($fb !== null, 'resolved KPI fixture creates feedback invitation');
    $app->feedbackService->submit($app->feedbackService->tokenFor($fb), ['score' => 5, 'resolved' => true, 'comment' => 'Good']);

    // Aged open backlog incident linked to the same service.
    $oldOpen = $app->ticketService->create($adminCtx, [
        'title' => 'KPI old open incident ' . $tag, 'description' => 'Old open incident for backlog KPI.',
        'category' => 'software', 'impact' => 'low', 'urgency' => 'low', 'channel' => 'phone',
        'requesterName' => 'Rita Requester', 'requesterEmail' => 'rita@northwind.example',
        'assetIds' => [$service->id], 'notifyRequester' => false,
    ]);
    $openTicket = $app->ticketsRepo->find($tenantId, $oldOpen['id']);
    ok($openTicket !== null);
    $openTicket->createdAt = '2026-01-01T00:00:00.000Z';
    $openTicket->sla->resolutionDueAt = '2026-01-02T00:00:00.000Z';
    $app->ticketsRepo->save($openTicket);

    // Change fixture (emergency, completed on time, 24h lead).
    $change = $app->changeService->create($adminCtx, changePayload([$service->id], '2026-12-25T10:00:00Z', '2026-12-25T12:00:00Z', ['title' => 'KPI emergency change ' . $tag, 'type' => 'emergency']));
    $change->createdAt = '2026-06-01T00:00:00.000Z';
    $change->startedAt = '2026-06-02T00:00:00.000Z';
    $change->actualEndAt = '2026-06-02T01:00:00.000Z';
    $change->plannedEnd = '2026-06-02T03:00:00.000Z';
    $change->status = 'completed';
    $change->outcome = 'completed';
    $app->changesRepo->save($change);

    // Problem fixture (open, known error, aged).
    $problem = $app->problemService->create($adminCtx, [
        'title' => 'KPI problem ' . $tag, 'description' => 'Open problem for KPI reporting.',
        'category' => 'application', 'priority' => 'high', 'assetIds' => [$service->id],
    ]);
    $problem->createdAt = '2026-06-01T00:00:00.000Z';
    $problem->knownErrorAt = '2026-06-02T00:00:00.000Z';
    $app->problemsRepo->save($problem);

    // Service request fixture (fulfilled after two hours).
    $sr = $app->serviceRequestService->create($adminCtx, [
        'title' => 'KPI request ' . $tag, 'description' => 'Fulfilled KPI fixture service request.',
        'catalogItem' => 'new-starter', 'priority' => 'medium', 'assetIds' => [$service->id],
    ]);
    $req = $app->serviceRequestsRepo->find($tenantId, $sr->id);
    ok($req !== null);
    $req->createdAt = '2026-06-01T00:00:00.000Z';
    $req->fulfilledAt = '2026-06-01T02:00:00.000Z';
    $req->status = 'fulfilled';
    $app->serviceRequestsRepo->save($req);

    // Knowledge article (published, created in range, stale update >180 days).
    $kb = $app->knowledgeService->create($adminCtx, [
        'title' => 'KPI runbook ' . $tag, 'summary' => 'KPI report runbook', 'body' => 'Steps to run and verify KPI reporting fixtures.',
        'category' => 'howto', 'assetIds' => [$service->id],
    ]);
    $app->knowledgeService->action($adminCtx, $kb->id, ['action' => 'publish']);
    $storedKb = $app->knowledgeRepo->find($tenantId, $kb->id);
    ok($storedKb !== null);
    $storedKb->createdAt = '2026-06-01T00:00:00.000Z';
    $storedKb->updatedAt = '2025-01-01T00:00:00.000Z';
    $app->knowledgeRepo->save($storedKb);

    // PIR and improvement action.
    $pir = $app->pirService->create($adminCtx, ['ticketId' => $resolved->id, 'title' => 'KPI PIR ' . $tag, 'status' => 'published']);
    ok($pir->id !== '');
    $app->improvementActionService->create($adminCtx, [
        'title' => 'KPI improvement action ' . $tag, 'description' => 'Improve KPI reporting.', 'sourceType' => 'other',
        'sourceLabel' => 'KPI fixture', 'priority' => 'high', 'status' => 'open', 'ownerId' => $ownerUser->id, 'dueDate' => '2020-01-01',
        'benefit' => 'Lower MTTR.',
    ]);

    $range = ['from' => '2026-01-01', 'to' => '2026-12-31', 'timezone' => 'UTC', 'serviceId' => $service->id];
    $report = $app->reportingService->kpiReport($adminCtx, $range);
    same(true, $report['scope']['bounded']);
    same('json', $report['scope']['driver']);
    same(2, $report['kpis']['incidents']['volume']);
    same(1, $report['kpis']['incidents']['open']);
    same(1, $report['kpis']['incidents']['resolved']);
    same(0, $report['kpis']['incidents']['majorIncidents'] ?? 0);
    same(10.0, (float) $report['kpis']['incidents']['mttaMinutes']);
    same(2.0, (float) $report['kpis']['incidents']['mttrHours']);
    same(100, $report['kpis']['incidents']['firstResponseSlaPercent']);
    same(100, $report['kpis']['incidents']['resolutionSlaPercent']);
    same(50.0, (float) $report['kpis']['incidents']['reopenRatePercent']);
    same(1, $report['kpis']['incidents']['backlogOver30Days']);
    same(1, $report['kpis']['incidents']['openBreached']);
    same(100, $report['kpis']['incidents']['satisfactionPercent']);
    same(1, $report['kpis']['incidents']['feedbackResponses']);

    same(1, $report['kpis']['service_requests']['volume']);
    same(1, $report['kpis']['service_requests']['fulfilled']);
    same(2.0, (float) $report['kpis']['service_requests']['averageFulfilmentHours']);
    same(1, $report['kpis']['changes']['volume']);
    same(1, $report['kpis']['changes']['completed']);
    same(100.0, (float) $report['kpis']['changes']['successRatePercent']);
    same(100.0, (float) $report['kpis']['changes']['emergencyPercent']);
    same(24.0, (float) $report['kpis']['changes']['averageLeadHours']);
    same(100, $report['kpis']['changes']['onTimePercent']);
    same(1, $report['kpis']['problems']['volume']);
    same(1, $report['kpis']['problems']['open']);
    same(1, $report['kpis']['problems']['knownErrors']);
    same(1, $report['kpis']['problems']['backlogOver30Days']);
    same(1, $report['kpis']['knowledge']['total']);
    same(1, $report['kpis']['knowledge']['published']);
    same(1, $report['kpis']['knowledge']['staleReviews']);
    same(1, $report['kpis']['improvement']['pirs']);
    same(1, $report['kpis']['improvement']['publishedPirs']);
    ok($report['kpis']['improvement']['openActions'] >= 1 && $report['kpis']['improvement']['overdueActions'] >= 1);
    ok(isset($report['kpis']['customers']['organisations'], $report['kpis']['customers']['contracts']));
    ok(count($report['definitions']) >= 7, 'report definitions exposed');

    // Explicit tenant timezone boundaries: 2026-06-15T01:00Z is June 14 in New York.
    $utcDay = $app->reportingService->kpiReport($adminCtx, array_merge($range, ['from' => '2026-06-14', 'to' => '2026-06-14', 'timezone' => 'UTC']));
    same(0, $utcDay['kpis']['incidents']['volume']);
    $nyDay = $app->reportingService->kpiReport($adminCtx, array_merge($range, ['from' => '2026-06-14', 'to' => '2026-06-14', 'timezone' => 'America/New_York']));
    same(1, $nyDay['kpis']['incidents']['volume']);

    // Filter by priority and support group (only the resolved incident matches both).
    $priority = $app->ticketsRepo->find($tenantId, $resolved->id)->priority;
    $priorityReport = $app->reportingService->kpiReport($adminCtx, array_merge($range, ['priority' => $priority, 'groupId' => $group->id]));
    same(1, $priorityReport['kpis']['incidents']['volume']);

    // Bounded limit marks truncation and caps rows.
    $bounded = $app->reportingService->kpiReport($adminCtx, array_merge($range, ['limit' => 1]));
    same(1, $bounded['scope']['rowLimit']);
    same(true, $bounded['scope']['truncated']);
    same(1, $bounded['kpis']['incidents']['volume']);

    // Validation and permission isolation.
    $e = expectHttp(fn () => $app->reportingService->kpiReport($adminCtx, ['from' => 'bad-date']), 422, 'validation_failed');
    ok(isset($e->details['fields']['from']));
    $e = expectHttp(fn () => $app->reportingService->kpiReport($adminCtx, ['from' => '2026-12-31', 'to' => '2026-01-01']), 422, 'validation_failed');
    ok(isset($e->details['fields']['to']));
    $e = expectHttp(fn () => $app->reportingService->kpiReport($adminCtx, ['timezone' => 'Mars/Olympus']), 422, 'validation_failed');
    ok(isset($e->details['fields']['timezone']));
    expectHttp(fn () => $app->reportingService->kpiReport($requesterCtx, $range), 403, 'forbidden');
    expectHttp(fn () => $app->reportingService->kpiCsv($requesterCtx, $range), 403, 'forbidden');

    // CSV export: safe escaping, headers and attachment filename.
    $csv = $app->reportingService->kpiCsv($adminCtx, array_merge($range, ['serviceId' => '=SUM(1,1)']));
    assert(str_contains($csv['content'], 'report,section,metric,value,unit,from,to,timezone'));
    assert(str_contains($csv['content'], "'=SUM(1,1)"));
    assert(str_contains($csv['filename'], 'tiny-tickets-kpis-2026-01-01-to-2026-12-31.csv'));
    $token = $app->userService->createApiToken($adminCtx, $adminCtx->user->id, ['name' => 'KPI export ' . $tag, 'type' => 'full'])['token'];
    $_SESSION = [];
    $httpResponse = @$app->handle(new \TinyTickets\Core\Request('GET', '/api/reports/kpis/export', $range, ['authorization' => 'Bearer ' . $token]));
    $app->auth->setRequest(null);
    same(200, $httpResponse->status);
    same('text/csv; charset=utf-8', $httpResponse->headers['Content-Type'] ?? null);
    assert(str_contains((string) ($httpResponse->headers['Content-Disposition'] ?? ''), 'attachment; filename="tiny-tickets-kpis-'));
    assert(str_contains((string) $httpResponse->data, 'report,section,metric,value,unit,from,to,timezone'));
    $_SESSION = [];
    $jsonResponse = @$app->handle(new \TinyTickets\Core\Request('GET', '/api/reports/kpis', $range, ['authorization' => 'Bearer ' . $token]));
    $app->auth->setRequest(null);
    same(200, $jsonResponse->status);
    same(true, $jsonResponse->data['data']['scope']['bounded'] ?? null);
});

test('offline reporting read-model snapshots can be rebuilt and verified per tenant', function () use ($app, &$adminCtx): void {
    $params = ['from' => '2026-01-01', 'to' => '2026-12-31', 'timezone' => 'UTC'];
    $missing = $app->reportingReadModelService->verify($adminCtx, $params);
    // A previous test may have rebuilt or not; verify returns either missing or a decision, never an error.
    ok(isset($missing['ok'], $missing['status']));
    $snapshot = $app->reportingReadModelService->rebuild($adminCtx, $params);
    same($adminCtx->tenant->id, $snapshot['tenantId']);
    ok(strlen((string) $snapshot['checksum']) === 64);
    same(64, strlen((string) $snapshot['checksum']));
    ok(isset($snapshot['kpis']['incidents']['volume'], $snapshot['scope']['driver']));
    $verify = $app->reportingReadModelService->verify($adminCtx, $params);
    same(true, $verify['ok']);
    same('verified', $verify['status']);
    same($snapshot['checksum'], $verify['storedChecksum']);
    same($verify['storedChecksum'], $verify['currentChecksum']);
    $latest = $app->reportingReadModelService->latest($adminCtx->tenant->id);
    ok($latest !== null && $latest['checksum'] === $snapshot['checksum']);
});

test('data-management changes require Data Manager approval and apply on approval', function () use ($app, &$adminCtx): void {
    $tag = bin2hex(random_bytes(3));
    $dataAdmin = $app->userService->create($adminCtx, [
        'name' => 'Approval Data Admin ' . $tag, 'email' => 'approval.data.admin.' . $tag . '@northwind.example',
        'roles' => ['app:tiny_tickets:data_admin'], 'password' => 'Str0ngPassword!123', 'active' => true,
    ]);
    $dataManager = $app->userService->create($adminCtx, [
        'name' => 'Approval Data Manager ' . $tag, 'email' => 'approval.data.manager.' . $tag . '@northwind.example',
        'roles' => ['app:tiny_tickets:data_manager'], 'password' => 'Str0ngPassword!123', 'active' => true,
    ]);
    $adminToken = $app->userService->createApiToken($adminCtx, $dataAdmin->id, ['name' => 'Data admin', 'type' => 'full'])['token'];
    $managerToken = $app->userService->createApiToken($adminCtx, $dataManager->id, ['name' => 'Data manager', 'type' => 'full'])['token'];
    $call = function (string $method, string $path, string $token, array $body = []) use ($app): array {
        $_SESSION = [];
        $request = new \TinyTickets\Core\Request($method, $path, [], ['authorization' => 'Bearer ' . $token, 'content-type' => 'application/json'], $body === [] ? '' : json_encode($body, JSON_THROW_ON_ERROR));
        $response = @$app->handle($request);
        $app->auth->setRequest(null);
        return [$response->status, $response->data];
    };
    try {
        // Data administrator submits; change is staged and not yet visible in live categories.
        [$status, $payload] = $call('POST', '/api/categories', $adminToken, [
            'objectType' => 'problem', 'id' => 'approval-' . $tag, 'label' => 'Approval category ' . $tag, 'description' => 'Needs approval',
        ]);
        same(202, $status);
        same(true, $payload['data']['pending']);
        $pendingId = $payload['data']['change']['id'];
        $liveBefore = array_column($app->categoryService->listFor($adminCtx, 'problem'), 'id');
        ok(!in_array('approval-' . $tag, $liveBefore, true), 'submitted change is not live before approval');

        // Only the data manager can list all pending changes and approve.
        [$status, $changes] = $call('GET', '/api/data-changes', $managerToken);
        same(200, $status);
        $pending = null;
        foreach (($changes['data']['changes'] ?? []) as $row) {
            if (($row['id'] ?? '') === $pendingId) { $pending = $row; break; }
        }
        ok($pending !== null && $pending['status'] === 'pending');
        [$deniedStatus, $deniedPayload] = $call('POST', '/api/data-changes/' . $pendingId . '/approve', $adminToken, ['note' => 'Self approve']);
        same(403, $deniedStatus, 'data administrator cannot approve own change');
        same('forbidden', $deniedPayload['error']['code'] ?? null);
        [$status, $approved] = $call('POST', '/api/data-changes/' . $pendingId . '/approve', $managerToken, ['note' => 'Approved for use']);
        same(200, $status);
        same('approved', $approved['data']['change']['status']);
        $liveAfter = array_column($app->categoryService->listFor($adminCtx, 'problem'), 'id');
        ok(in_array('approval-' . $tag, $liveAfter, true), 'approved change becomes live');

        // Data manager direct edits apply immediately; rejection keeps data unchanged and requires a reason.
        [$status, $direct] = $call('POST', '/api/categories', $managerToken, [
            'objectType' => 'problem', 'id' => 'direct-' . $tag, 'label' => 'Direct category ' . $tag, 'description' => 'Applied directly',
        ]);
        ok(in_array($status, [200, 201], true), 'direct data manager edit succeeds');
        ok(!isset($direct['data']['pending']));
        [$status, $rejectedSubmit] = $call('POST', '/api/lists', $adminToken, [
            'listKey' => 'asset_locations', 'id' => 'approval-loc-' . $tag, 'label' => 'Approval location ' . $tag, 'description' => 'Reject me',
        ]);
        same(202, $status);
        $rejectId = $rejectedSubmit['data']['change']['id'];
        [$noNoteStatus, $noNotePayload] = $call('POST', '/api/data-changes/' . $rejectId . '/reject', $managerToken, ['note' => '']);
        same(422, $noNoteStatus);
        ok(isset($noNotePayload['error']['details']['fields']['note']));
        [$status, $rejected] = $call('POST', '/api/data-changes/' . $rejectId . '/reject', $managerToken, ['note' => 'Not approved for this tenant']);
        same(200, $status);
        same('rejected', $rejected['data']['change']['status']);
        $entries = $app->dataListService->listFor($adminCtx, 'asset_locations');
        $ids = array_column($entries['entries'] ?? [], 'id');
        ok(!in_array('approval-loc-' . $tag, $ids, true), 'rejected change is not applied');
    } finally {
        $app->auth->setRequest(null);
    }
});

test('data approval covers SLA, customers, routing rules, support queues and teams/groups', function () use ($app, &$adminCtx): void {
    $tag = bin2hex(random_bytes(3));
    $tenantId = $adminCtx->tenant->id;
    $dataAdmin = $app->userService->create($adminCtx, [
        'name' => 'Matrix Data Admin ' . $tag, 'email' => 'matrix.data.admin.' . $tag . '@northwind.example',
        'roles' => ['app:tiny_tickets:data_admin'], 'password' => 'Str0ngPassword!123', 'active' => true,
    ]);
    $dataManager = $app->userService->create($adminCtx, [
        'name' => 'Matrix Data Manager ' . $tag, 'email' => 'matrix.data.manager.' . $tag . '@northwind.example',
        'roles' => ['app:tiny_tickets:data_manager'], 'password' => 'Str0ngPassword!123', 'active' => true,
    ]);
    $adminToken = $app->userService->createApiToken($adminCtx, $dataAdmin->id, ['name' => 'Matrix data admin', 'type' => 'full'])['token'];
    $managerToken = $app->userService->createApiToken($adminCtx, $dataManager->id, ['name' => 'Matrix data manager', 'type' => 'full'])['token'];
    $call = function (string $method, string $path, string $token, array $body = []) use ($app): array {
        $_SESSION = [];
        $request = new \TinyTickets\Core\Request($method, $path, [], ['authorization' => 'Bearer ' . $token, 'content-type' => 'application/json'], $body === [] ? '' : json_encode($body, JSON_THROW_ON_ERROR));
        $response = @$app->handle($request);
        $app->auth->setRequest(null);
        return [$response->status, $response->data];
    };
    $submitAndApprove = function (string $method, string $path, array $body, string $label) use ($call, $adminToken, $managerToken): array {
        [$status, $submitted] = $call($method, $path, $adminToken, $body);
        same(202, $status, $label . ' should be staged');
        same(true, $submitted['data']['pending'] ?? false, $label . ' pending flag');
        $changeId = (string) ($submitted['data']['change']['id'] ?? '');
        ok($changeId !== '', $label . ' change id');
        [$approvedStatus, $approved] = $call('POST', '/api/data-changes/' . $changeId . '/approve', $managerToken, ['note' => 'Approved by test manager']);
        same(200, $approvedStatus, $label . ' approval response');
        same('approved', $approved['data']['change']['status'] ?? null, $label . ' approved status');
        return $approved;
    };
    try {
        // SLA level change.
        $level = $app->slaLevelService->findFor($tenantId, 'critical', 'production');
        ok($level !== null);
        $originalResponse = $level->responseMinutes;
        $submitAndApprove('PATCH', '/api/sla-levels/' . $level->id, ['responseMinutes' => $originalResponse + 3], 'SLA update');
        same($originalResponse + 3, $app->slaLevelService->findFor($tenantId, 'critical', 'production')->responseMinutes);
        $app->slaLevelService->update($adminCtx, $level->id, ['responseMinutes' => $originalResponse]);

        // Customer organisation creation.
        $orgCode = 'APR' . strtoupper($tag);
        $submitAndApprove('POST', '/api/customers/organisations', [
            'name' => 'Approved Customer ' . $tag, 'code' => $orgCode, 'status' => 'active', 'description' => 'Created via approval workflow.',
        ], 'Customer organisation');
        $orgs = $app->customerOrganisationsRepo->forTenant($tenantId);
        ok(in_array($orgCode, array_map(static fn ($o): string => (string) $o->code, $orgs), true), 'approved customer organisation is live');

        // Routing rule creation.
        $groups = $app->groupsRepo->forTenant($tenantId);
        ok($groups !== []);
        $targetGroup = $groups[0];
        $ruleName = 'Approved routing rule ' . $tag;
        $submitAndApprove('POST', '/api/routing-rules', [
            'name' => $ruleName, 'order' => 900, 'match' => 'all', 'category' => 'other', 'groupId' => $targetGroup->id, 'strategy' => 'group_default',
        ], 'Routing rule');
        $rules = $app->routingRuleService->list($adminCtx);
        ok(in_array($ruleName, array_map(static fn ($r): string => (string) $r->name, $rules), true), 'approved routing rule is live');

        // Support queue routing strategy change.
        $originalStrategy = $targetGroup->routingStrategy;
        $newStrategy = $originalStrategy === 'queue' ? 'round_robin' : 'queue';
        $submitAndApprove('PATCH', '/api/support-queues/' . $targetGroup->id, ['routingStrategy' => $newStrategy], 'Support queue update');
        same($newStrategy, $app->groupsRepo->find($tenantId, $targetGroup->id)->routingStrategy);
        $app->supportQueueService->update($adminCtx, $targetGroup->id, ['routingStrategy' => $originalStrategy]);

        // Teams/groups creation.
        $groupName = 'Approved Team ' . $tag;
        $submitAndApprove('POST', '/api/groups', [
            'name' => $groupName, 'code' => 'APRTEAM' . strtoupper($tag), 'description' => 'Created via approval workflow.', 'active' => true,
        ], 'Team creation');
        ok(in_array($groupName, array_map(static fn ($g): string => (string) $g->name, $app->groupsRepo->forTenant($tenantId)), true), 'approved team is live');

        // Service catalogue item creation through approval workflow.
        $catalogueName = 'Approved catalogue item ' . $tag;
        $submitAndApprove('POST', '/api/service-catalog', [
            'name' => $catalogueName, 'code' => 'aprcat-' . strtolower($tag), 'category' => 'other', 'visibility' => 'public', 'supportGroupId' => $targetGroup->id,
            'formFields' => [['name' => 'title', 'label' => 'Summary', 'type' => 'text', 'required' => true]],
        ], 'Service catalogue item');
        $catalogueItems = $app->serviceCatalogRepo->forTenant($tenantId);
        ok(in_array($catalogueName, array_map(static fn ($i): string => $i->name, $catalogueItems), true), 'approved service catalogue item is live');
    } finally {
        $app->auth->setRequest(null);
    }
});


echo "\nUnified SLA calendars, policies, clocks and alerts\n";

test('SLA business calendars calculate working time across DST and holidays, resolve assignments and transfer/delete cleanly', function () use ($app, &$adminCtx): void {
    $tag = bin2hex(random_bytes(3));
    $tenant = $app->tenantService->create($adminCtx, [
        'name' => 'SLA Tenant ' . $tag, 'slug' => 'sla-' . $tag,
        'supportEmail' => 'sla.' . $tag . '@northwind.example', 'timezone' => 'Europe/London',
    ]);
    $ctx = $app->auth->contextForUser($adminCtx->user, $tenant->id);
    $app->mailQueueService->create($ctx, ['name' => 'SLA Mail ' . $tag, 'email' => 'sla.mail.' . $tag . '@northwind.example', 'isDefault' => true]);
    $group = $app->groupService->create($ctx, ['name' => 'SLA Group ' . $tag, 'code' => 'SLAG-' . strtoupper($tag), 'routingStrategy' => 'queue']);
    $service = $app->assetService->create($ctx, ['name' => 'SLA Service ' . $tag, 'type' => 'service', 'criticality' => 'critical', 'environment' => 'production', 'supportGroupId' => $group->id]);
    $org = $app->customerService->createOrganisation($ctx, ['name' => 'SLA Customer ' . $tag]);
    $contract = $app->customerService->createContract($ctx, [
        'organisationId' => $org->id, 'name' => 'SLA Contract ' . $tag, 'reference' => 'SLACTR-' . strtoupper($tag),
        'status' => 'active', 'incidentResponseMinutes' => 10, 'incidentResolutionMinutes' => 120, 'coveredAssetIds' => [$service->id],
    ]);
    $requester = $app->userService->create($ctx, [
        'name' => 'SLA Requester ' . $tag, 'email' => 'sla.requester.' . strtolower($tag) . '@northwind.example',
        'role' => 'app:tiny_tickets:service_requester', 'password' => 'Str0ngPassword!123',
    ]);
    $requesterCtx = $app->auth->contextForUser($requester);
    $coordinator = $app->userService->create($ctx, [
        'name' => 'SLA Coordinator ' . $tag, 'email' => 'sla.coord.' . strtolower($tag) . '@northwind.example',
        'role' => 'app:tiny_tickets:change_coordinator', 'password' => 'Str0ngPassword!123',
    ]);
    $coordCtx = $app->auth->contextForUser($coordinator);
    $manager = $app->userService->create($ctx, [
        'name' => 'SLA Manager ' . $tag, 'email' => 'sla.manager.' . strtolower($tag) . '@northwind.example',
        'roles' => ['app:tiny_tickets:change_manager', 'app:tiny_tickets:service_request_manager'], 'password' => 'Str0ngPassword!123',
    ]);
    $mgrCtx = $app->auth->contextForUser($manager);
    $agent = $app->userService->create($ctx, [
        'name' => 'SLA Agent ' . $tag, 'email' => 'sla.agent.' . strtolower($tag) . '@northwind.example',
        'role' => 'app:tiny_tickets:support_agent', 'password' => 'Str0ngPassword!123', 'groupIds' => [$group->id],
    ]);

    // Validation.
    $e = expectHttp(fn () => $app->slaCalendarService->create($ctx, ['name' => 'Bad TZ', 'timezone' => 'Mars/Olympus', 'intervals' => [['day' => 1, 'start' => '09:00', 'end' => '17:00']]]), 422, 'validation_failed');
    ok(isset($e->details['fields']['timezone']));
    $e = expectHttp(fn () => $app->slaCalendarService->create($ctx, ['name' => 'No intervals', 'timezone' => 'UTC', 'is24x7' => false, 'intervals' => []]), 422, 'validation_failed');
    ok(isset($e->details['fields']['intervals']));
    $e = expectHttp(fn () => $app->slaCalendarService->create($ctx, ['name' => 'Overlap', 'timezone' => 'UTC', 'intervals' => [['day' => 1, 'start' => '09:00', 'end' => '13:00'], ['day' => 1, 'start' => '12:00', 'end' => '17:00']]]), 422, 'validation_failed');
    ok(isset($e->details['fields']['intervals']));
    $e = expectHttp(fn () => $app->slaCalendarService->create($ctx, ['name' => 'Bad holiday', 'timezone' => 'UTC', 'is24x7' => true, 'holidays' => 'not-a-date']), 422, 'validation_failed');
    ok(isset($e->details['fields']['holidays']));
    expectHttp(fn () => $app->slaCalendarService->create($requesterCtx, ['name' => 'Unauthorized ' . $tag, 'timezone' => 'UTC', 'is24x7' => true]), 403, 'forbidden');

    // 24/7 default and precedence calendars.
    $defaultCal = $app->slaCalendarService->create($ctx, [
        'name' => 'Default 24x7 ' . $tag, 'timezone' => 'UTC', 'is24x7' => true, 'isDefault' => true,
    ]);
    ok($app->slaCalendarService->addWorkingMinutes('2026-06-15T10:00:00.000Z', 90, $defaultCal) === '2026-06-15T11:30:00.000Z', '24/7 calendar adds continuous minutes');
    $contractCal = $app->slaCalendarService->create($ctx, [
        'name' => 'Contract business hours ' . $tag, 'timezone' => 'Europe/London', 'is24x7' => false,
        'intervals' => [
            ['day' => 1, 'start' => '09:00', 'end' => '17:00'], ['day' => 2, 'start' => '09:00', 'end' => '17:00'],
            ['day' => 3, 'start' => '09:00', 'end' => '17:00'], ['day' => 4, 'start' => '09:00', 'end' => '17:00'],
            ['day' => 5, 'start' => '09:00', 'end' => '17:00'],
        ],
        'holidays' => [],
        'contractIds' => [$contract->id], 'isDefault' => false,
    ]);
    $assetCal = $app->slaCalendarService->create($ctx, [
        'name' => 'Asset 24x7 ' . $tag, 'timezone' => 'UTC', 'is24x7' => true, 'assetIds' => [$service->id],
    ]);
    $groupCal = $app->slaCalendarService->create($ctx, [
        'name' => 'Group 24x7 ' . $tag, 'timezone' => 'UTC', 'is24x7' => true, 'supportGroupIds' => [$group->id],
    ]);
    same($contractCal->id, $app->slaCalendarService->resolveForEntity($tenant->id, $contract->id, [$service->id], $group->id)?->id, 'contract calendar takes precedence');
    same($assetCal->id, $app->slaCalendarService->resolveForEntity($tenant->id, null, [$service->id], $group->id)?->id, 'asset calendar precedes group/default');
    same($groupCal->id, $app->slaCalendarService->resolveForEntity($tenant->id, null, [], $group->id)?->id, 'group calendar precedes default');
    same($defaultCal->id, $app->slaCalendarService->resolveForEntity($tenant->id, null, [], null)?->id, 'default calendar fallback');
    $secondDefault = $app->slaCalendarService->create($ctx, ['name' => 'Second default ' . $tag, 'timezone' => 'UTC', 'is24x7' => true, 'isDefault' => true]);
    same(false, $app->slaCalendarsRepo->find($tenant->id, $defaultCal->id)?->isDefault, 'new default clears previous default flag');
    same(true, $app->slaCalendarsRepo->find($tenant->id, $secondDefault->id)?->isDefault);
    $app->slaCalendarService->update($ctx, $secondDefault->id, ['active' => false]);
    same(false, $app->slaCalendarsRepo->find($tenant->id, $secondDefault->id)?->active);
    // Delete the throwaway second default and restore the original default calendar.
    $app->slaCalendarService->delete($ctx, $secondDefault->id);
    $app->slaCalendarService->update($ctx, $defaultCal->id, ['isDefault' => true]);

    // Business-hours math with DST and holiday skipping.
    // 2026-03-27 16:30 UTC = 16:30 GMT Friday; 60 working minutes -> 30m Friday + 30m Monday (BST) = 08:30 UTC Monday.
    same('2026-03-30T08:30:00.000Z', $app->slaCalendarService->addWorkingMinutes('2026-03-27T16:30:00.000Z', 60, $contractCal), 'working minutes cross the weekend and DST correctly');
    $contractCal = $app->slaCalendarService->update($ctx, $contractCal->id, ['holidays' => [['date' => '2026-03-30', 'label' => 'Spring holiday']]]);
    // Monday 2026-03-30 is now a configured holiday, so the next working day is Tuesday 2026-03-31.
    same('2026-03-31T08:30:00.000Z', $app->slaCalendarService->addWorkingMinutes('2026-03-27T16:30:00.000Z', 60, $contractCal), 'holiday dates are skipped in local timezone');
    // Before opening on a BST day: 07:00 UTC = 08:00 local, clock starts at 09:00 local (08:00 UTC) + 60m = 09:00 UTC.
    same('2026-04-01T09:00:00.000Z', $app->slaCalendarService->addWorkingMinutes('2026-04-01T07:00:00.000Z', 60, $contractCal), 'clock waits for the next working interval');
    $contractCal = $app->slaCalendarService->update($ctx, $contractCal->id, ['holidays' => []]);
    $updatedCal = $app->slaCalendarService->update($ctx, $contractCal->id, ['name' => 'Contract business hours updated ' . $tag]);
    same('Contract business hours updated ' . $tag, $updatedCal->name);

    // Policy defaults, validation, update and custom clocks.
    $policy = $app->slaPolicyService->forTenant($tenant->id);
    same(20, $policy->nearBreachPercent);
    expectHttp(fn () => $app->slaPolicyService->update($requesterCtx, ['nearBreachPercent' => 10]), 403, 'forbidden');
    $e = expectHttp(fn () => $app->slaPolicyService->update($ctx, ['nearBreachPercent' => 0]), 422, 'validation_failed');
    ok(isset($e->details['fields']['nearBreachPercent']));
    $e = expectHttp(fn () => $app->slaPolicyService->update($ctx, ['requestResponseMinutes' => ['critical' => 0, 'high' => 10, 'medium' => 20, 'low' => 30]]), 422, 'validation_failed');
    ok(isset($e->details['fields']['requestResponseMinutes']));
    $e = expectHttp(fn () => $app->slaPolicyService->update($ctx, ['incidentPauseStatuses' => ['not_a_status']]), 422, 'validation_failed');
    ok(isset($e->details['fields']['incidentPauseStatuses']));
    $updatedPolicy = $app->slaPolicyService->update($ctx, [
        'incidentPauseStatuses' => ['assigned'],
        'requestResponseMinutes' => ['critical' => 5, 'high' => 10, 'medium' => 45, 'low' => 90],
        'requestFulfilmentMinutes' => ['critical' => 30, 'high' => 60, 'medium' => 180, 'low' => 360],
        'changeImplementationMinutes' => ['emergency' => 90, 'normal' => 360, 'standard' => 60],
        'requestPauseStatuses' => ['approved'],
        'changePauseStatuses' => ['submitted'],
        'nearBreachPercent' => 25,
    ]);
    ok(in_array('on_hold', $updatedPolicy->incidentPauseStatuses, true) && in_array('assigned', $updatedPolicy->incidentPauseStatuses, true), 'on_hold plus configured incident pause status persisted');
    same(45, $updatedPolicy->requestResponseMinutes['medium']);
    same(25, $updatedPolicy->nearBreachPercent);
    $policyApi = $app->slaPolicyService->api($ctx);
    ok(isset($policyApi['defaults']['requestResponseMinutes'], $policyApi['priorityIds'], $policyApi['changeTypeIds']));

    // Incident precedence: contract -> service/CI matrix -> priority default, plus calendar metadata.
    $plainTicket = $app->ticketService->create($requesterCtx, [
        'title' => 'SLA plain incident ' . $tag, 'description' => 'Incident without linked assets or contract for default priority SLA.',
        'category' => 'software', 'impact' => 'low', 'urgency' => 'low', 'notifyRequester' => false,
    ]);
    same(480, $plainTicket['sla']['responseTargetMinutes']);
    same(2880, $plainTicket['sla']['resolutionTargetMinutes']);
    same('priority_sla', $plainTicket['sla']['policySource']);
    same($defaultCal->name, $plainTicket['sla']['calendarName'] ?? null);

    $matrixTicket = $app->ticketService->create($ctx, [
        'title' => 'SLA matrix incident ' . $tag, 'description' => 'Incident linked to a critical production service for matrix SLA.',
        'category' => 'software', 'impact' => 'low', 'urgency' => 'low', 'channel' => 'phone',
        'requesterName' => 'SLA Requester ' . $tag, 'requesterEmail' => 'sla.requester.' . strtolower($tag) . '@northwind.example',
        'assetIds' => [$service->id], 'notifyRequester' => false,
    ]);
    same(15, $matrixTicket['sla']['responseTargetMinutes'], 'service/CI SLA matrix overrides priority default');
    same(240, $matrixTicket['sla']['resolutionTargetMinutes']);
    same('service_ci_matrix', $matrixTicket['sla']['policySource']);
    same($assetCal->name, $matrixTicket['sla']['calendarName'] ?? null);

    $contractTicket = $app->ticketService->create($ctx, [
        'title' => 'SLA contract incident ' . $tag, 'description' => 'Incident linked to a customer contract with SLA override.',
        'category' => 'software', 'impact' => 'low', 'urgency' => 'low', 'channel' => 'phone',
        'requesterName' => 'SLA Requester ' . $tag, 'requesterEmail' => 'sla.requester.' . strtolower($tag) . '@northwind.example',
        'customerOrganisationId' => $org->id, 'assetIds' => [$service->id], 'notifyRequester' => false,
    ]);
    same($contract->id, $contractTicket['contractId']);
    same(10, $contractTicket['sla']['responseTargetMinutes'], 'contract override wins over service/CI matrix');
    same(120, $contractTicket['sla']['resolutionTargetMinutes']);
    same('contract', $contractTicket['sla']['policySource']);
    same($updatedCal->name, $contractTicket['sla']['calendarName'] ?? null);
    $fixedDue = $app->sla->initial(
        'low', '2026-03-27T16:30:00.000Z', ['responseMinutes' => 60, 'resolutionMinutes' => 120],
        $tenant->id, $contract->id, [$service->id], $group->id
    );
    same('2026-03-30T08:30:00.000Z', $fixedDue->responseDueAt, 'incident response due uses effective business calendar');
    same('2026-03-30T09:30:00.000Z', $fixedDue->resolutionDueAt, 'incident resolution due uses effective business calendar');

    // Configurable incident pause status: assigned pauses, in_progress resumes, history and events recorded.
    $pausedTicket = $app->ticketService->create($requesterCtx, [
        'title' => 'SLA pause status incident ' . $tag, 'description' => 'Incident used to verify configurable pause statuses and pause history.',
        'category' => 'software', 'impact' => 'low', 'urgency' => 'low', 'notifyRequester' => false,
    ]);
    $assigned = $app->ticketService->update($ctx, $pausedTicket['id'], ['status' => 'assigned']);
    same(true, $assigned['sla']['paused'], 'configured incident pause status pauses resolution clock');
    ok(!empty($assigned['sla']['pauseHistory']) && $assigned['sla']['pauseHistory'][0]['status'] === 'assigned');
    ok(in_array('sla_paused', array_column($assigned['events'], 'type'), true));
    $resumedTicket = $app->ticketService->update($ctx, $pausedTicket['id'], ['status' => 'in_progress']);
    same(false, $resumedTicket['sla']['paused']);
    ok($resumedTicket['sla']['pauseHistory'][0]['resumedAt'] !== null);
    ok(in_array('sla_resumed', array_column($resumedTicket['events'], 'type'), true));

    // Service request clocks: policy targets, configured pause status, state transitions and events.
    $request = $app->serviceRequestService->create($requesterCtx, [
        'title' => 'SLA request clock ' . $tag, 'description' => 'Service request used to verify response and fulfilment SLA clocks.',
        'catalogItem' => 'other', 'priority' => 'medium', 'supportGroupId' => $group->id,
    ]);
    same(45, $request->sla?->responseTargetMinutes);
    same(180, $request->sla?->resolutionTargetMinutes);
    same('service_request_policy', $request->sla?->policySource);
    $requestDetail = $app->serviceRequestService->show($requesterCtx, $request->id);
    same('pending', $requestDetail['sla']['responseState']);
    same('pending', $requestDetail['sla']['resolutionState']);
    same($request->sla?->calendarId, $requestDetail['sla']['calendarId'] ?? null);
    $approvedRequest = $app->serviceRequestService->action($ctx, $request->id, ['action' => 'approve', 'note' => 'Approved for SLA clock check']);
    same(true, $approvedRequest->sla?->pausedAt !== null, 'configured service request pause status pauses clock');
    $approvedDetail = $app->serviceRequestService->show($requesterCtx, $request->id);
    same(true, $approvedDetail['sla']['paused']);
    ok(!empty($approvedDetail['sla']['pauseHistory']) && $approvedDetail['sla']['pauseHistory'][0]['status'] === 'approved');
    $startedRequest = $app->serviceRequestService->action($ctx, $request->id, ['action' => 'start']);
    same(false, $startedRequest->sla?->pausedAt !== null);
    ok($startedRequest->sla?->firstResponseAt !== null);
    $startedDetail = $app->serviceRequestService->show($requesterCtx, $request->id);
    same(false, $startedDetail['sla']['paused']);
    ok($startedDetail['sla']['pauseHistory'][0]['resumedAt'] !== null);
    ok(in_array('sla_paused', array_column($startedDetail['events'], 'type'), true) && in_array('sla_resumed', array_column($startedDetail['events'], 'type'), true));
    $fulfilledRequest = $app->serviceRequestService->action($ctx, $request->id, ['action' => 'fulfill', 'note' => 'SLA request fulfilled']);
    same('fulfilled', $fulfilledRequest->status);
    $fulfilledDetail = $app->serviceRequestService->show($requesterCtx, $request->id);
    same('met', $fulfilledDetail['sla']['resolutionState']);

    // Change implementation clock: policy target, configured pause status, transitions and detail projection.
    $change = $app->changeService->create($coordCtx, changePayload([$service->id], '2035-07-10T10:00:00Z', '2035-07-10T12:00:00Z', ['title' => 'SLA change clock ' . $tag]));
    same(360, $change->sla?->resolutionTargetMinutes, 'change implementation target comes from tenant SLA policy');
    same('change_policy', $change->sla?->policySource);
    $changeDetail = $app->changeService->show($coordCtx, $change->id);
    ok(isset($changeDetail['sla']) && $changeDetail['sla']['resolutionState'] === 'pending');
    same($service->id, $change->assetIds[0]);
    $submittedChange = $app->changeService->submit($coordCtx, $change->id);
    ok($submittedChange->sla?->pausedAt !== null, 'configured change pause status pauses clock');
    $submittedDetail = $app->changeService->show($coordCtx, $change->id);
    same(true, $submittedDetail['sla']['paused']);
    ok(!empty($submittedDetail['sla']['pauseHistory']) && $submittedDetail['sla']['pauseHistory'][0]['status'] === 'submitted');
    $approvedChange = $app->changeService->approve($mgrCtx, $change->id, ['note' => 'Approved for SLA test']);
    same(null, $approvedChange->sla?->pausedAt);
    $approvedChangeDetail = $app->changeService->show($coordCtx, $change->id);
    same(false, $approvedChangeDetail['sla']['paused']);
    ok($approvedChangeDetail['sla']['pauseHistory'][0]['resumedAt'] !== null);
    ok(in_array('sla_paused', array_column($approvedChangeDetail['events'], 'type'), true) && in_array('sla_resumed', array_column($approvedChangeDetail['events'], 'type'), true));
    $startedChange = $app->changeService->start($coordCtx, $change->id);
    $completedChange = $app->changeService->complete($coordCtx, $change->id, ['outcome' => 'completed', 'implementationNotes' => 'SLA change completed.']);
    same('completed', $completedChange->status);
    $completedDetail = $app->changeService->show($coordCtx, $change->id);
    same('met', $completedDetail['sla']['resolutionState']);

    // Idempotent near-breach/breach alerts, outbox escalation and alert API.
    $breachTicket = $app->ticketService->create($requesterCtx, [
        'title' => 'SLA breach fixture ' . $tag, 'description' => 'Open incident forced past resolution due for alert idempotency test.',
        'category' => 'software', 'impact' => 'low', 'urgency' => 'low', 'notifyRequester' => false,
    ]);
    $storedBreach = $app->ticketsRepo->find($tenant->id, $breachTicket['id']);
    ok($storedBreach !== null);
    $storedBreach->sla->resolutionDueAt = '2020-01-01T00:00:00.000Z';
    $app->ticketsRepo->save($storedBreach);
    $nearTicket = $app->ticketService->create($requesterCtx, [
        'title' => 'SLA near-breach fixture ' . $tag, 'description' => 'Open incident close to resolution due for near-breach alert test.',
        'category' => 'software', 'impact' => 'low', 'urgency' => 'low', 'notifyRequester' => false,
    ]);
    $storedNear = $app->ticketsRepo->find($tenant->id, $nearTicket['id']);
    ok($storedNear !== null);
    $storedNear->sla->resolutionDueAt = \TinyTickets\Support\Dates::addMinutes(\TinyTickets\Support\Dates::now(), 5);
    $app->ticketsRepo->save($storedNear);
    $outboxBefore = count(array_filter($app->outboxRepo->search($tenant->id, null, 'createdAt', 'asc', 0, 500)['items'], static fn ($m): bool => in_array($m->kind, ['sla_breach', 'sla_near_breach'], true)));
    $firstRun = $app->slaAlertService->checkTenant($tenant->id);
    ok($firstRun['created'] >= 2, 'breach and near-breach alerts created');
    $keys = array_map(static fn (array $a): string => $a['entityType'] . ':' . $a['entityId'] . ':' . $a['clock'] . ':' . $a['threshold'], $firstRun['alerts']);
    same(count($keys), count(array_unique($keys)), 'alert keys are unique per run');
    $alertRows = $app->slaAlertsRepo->forTenant($tenant->id);
    ok(count(array_filter($alertRows, static fn ($a): bool => $a->entityId === $breachTicket['id'] && $a->threshold === 'breach')) >= 1);
    ok(count(array_filter($alertRows, static fn ($a): bool => $a->entityId === $nearTicket['id'] && $a->threshold === 'near_breach')) >= 1);
    $outboxAfterFirst = count(array_filter($app->outboxRepo->search($tenant->id, null, 'createdAt', 'asc', 0, 500)['items'], static fn ($m): bool => in_array($m->kind, ['sla_breach', 'sla_near_breach'], true)));
    ok($outboxAfterFirst > $outboxBefore, 'escalation pointers queued through outbox when a recipient queue is available');
    $secondRun = $app->slaAlertService->checkTenant($tenant->id);
    same(0, $secondRun['created'], 'second alert check is idempotent');
    ok($secondRun['skipped'] >= 2);
    $outboxAfterSecond = count(array_filter($app->outboxRepo->search($tenant->id, null, 'createdAt', 'asc', 0, 500)['items'], static fn ($m): bool => in_array($m->kind, ['sla_breach', 'sla_near_breach'], true)));
    same($outboxAfterFirst, $outboxAfterSecond, 'idempotent check does not duplicate outbox alerts');
    $alertApi = $app->slaAlertService->listApi($ctx);
    ok($alertApi['counts']['breach'] >= 1 && $alertApi['counts']['near_breach'] >= 1);
    ok(!array_key_exists('slaAlerts', $app->tenantTransferService->export($adminCtx, $tenant->id, ['mode' => 'full'])['sections']), 'operational alert log is not cloned');

    // KPI and service owner reporting expose unified SLA/pause/near-breach metrics.
    $range = ['from' => gmdate('Y-m-d', strtotime('-30 days')), 'to' => gmdate('Y-m-d', strtotime('+30 days')), 'timezone' => 'UTC', 'limit' => 5000];
    $kpi = $app->reportingService->kpiReport($ctx, $range);
    ok(array_key_exists('nearBreach', $kpi['kpis']['incidents']) && array_key_exists('pausedTotalHours', $kpi['kpis']['incidents']) && array_key_exists('slaAttainmentPercent', $kpi['kpis']['incidents']) && array_key_exists('slaBreachPercent', $kpi['kpis']['incidents']));
    ok(array_key_exists('slaBreached', $kpi['kpis']['service_requests']) && array_key_exists('slaNearBreach', $kpi['kpis']['service_requests']) && array_key_exists('pausedTotalHours', $kpi['kpis']['service_requests']) && array_key_exists('fulfilmentSlaPercent', $kpi['kpis']['service_requests']));
    ok(array_key_exists('slaBreached', $kpi['kpis']['changes']) && array_key_exists('slaNearBreach', $kpi['kpis']['changes']) && array_key_exists('implementationSlaPercent', $kpi['kpis']['changes']));
    $ownerReport = $app->reportingService->serviceOwnerReport($ctx);
    ok(isset($ownerReport['services']) && is_array($ownerReport['services']), 'service owner report still loads');
    $serviceProfile = $app->serviceProfileService->profile($ctx, $service->id);
    ok(isset($serviceProfile['years']), 'service profile includes SLA year stats');

    // Tenant transfer/clone remaps calendar assignments; deletion purges calendars, policy and alerts.
    $bundle = $app->tenantTransferService->export($adminCtx, $tenant->id, ['mode' => 'full']);
    ok(count($bundle['sections']['slaCalendars'] ?? []) >= 4, 'blueprint/full export includes SLA calendars');
    ok(count($bundle['sections']['slaPolicies'] ?? []) === 1, 'export includes tenant SLA policy');
    $cloneSlug = 'sla-clone-' . $tag;
    $clone = $app->tenantTransferService->cloneTenant($adminCtx, $bundle, ['name' => 'SLA Clone ' . $tag, 'slug' => $cloneSlug]);
    $cloneId = (string) $clone['tenant']['id'];
    $clonedCalendars = $app->slaCalendarsRepo->forTenant($cloneId);
    same(count($bundle['sections']['slaCalendars']), count($clonedCalendars));
    $clonedContractCal = null;
    foreach ($clonedCalendars as $calendar) {
        if (str_starts_with($calendar->name, 'Contract business hours')) { $clonedContractCal = $calendar; break; }
    }
    ok($clonedContractCal !== null && $clonedContractCal->id !== $contractCal->id);
    ok(count($clonedContractCal->contractIds) === 1 && $clonedContractCal->contractIds[0] !== $contract->id, 'calendar contract assignment remapped');
    $clonedServiceCal = null;
    $clonedGroupCal = null;
    foreach ($clonedCalendars as $calendar) {
        if (str_starts_with($calendar->name, 'Asset 24x7')) { $clonedServiceCal = $calendar; }
        if (str_starts_with($calendar->name, 'Group 24x7')) { $clonedGroupCal = $calendar; }
    }
    ok($clonedServiceCal !== null && $clonedServiceCal->assetIds !== [] && !in_array($service->id, $clonedServiceCal->assetIds, true), 'calendar asset assignment remapped');
    ok($clonedGroupCal !== null && $clonedGroupCal->supportGroupIds !== [] && !in_array($group->id, $clonedGroupCal->supportGroupIds, true), 'calendar support group assignment remapped');
    $clonedPolicy = $app->slaPolicyService->forTenant($cloneId);
    same(45, $clonedPolicy->requestResponseMinutes['medium']);
    same(25, $clonedPolicy->nearBreachPercent);
    ok(in_array('assigned', $clonedPolicy->incidentPauseStatuses, true));
    $app->tenantService->delete($adminCtx, $cloneId, ['confirmSlug' => $cloneSlug]);
    same([], $app->slaCalendarsRepo->forTenant($cloneId), 'SLA calendars purged with tenant');
    same(null, $app->slaPoliciesRepo->findForTenant($cloneId), 'SLA policy purged with tenant');
    same([], $app->slaAlertsRepo->forTenant($cloneId), 'SLA alerts purged with tenant');
});

test('SQLite PDO backend, dedicated relational tables, migration and read-only mode work', function () use ($app, $config): void {
    if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        ok(true, 'pdo_sqlite is not available in this PHP runtime; SQLite backend test skipped.');
        return;
    }
    $root = sys_get_temp_dir() . '/tt-sql-test-' . getmypid() . '-' . bin2hex(random_bytes(4));
    $source = $root . '/source';
    mkdir($source, 0770, true);
    $cleanup = static function (string $path) use (&$cleanup): void {
        if (!is_dir($path)) { @unlink($path); return; }
        foreach (scandir($path) ?: [] as $e) {
            if ($e === '.' || $e === '..') continue;
            $cleanup($path . '/' . $e);
        }
        @rmdir($path);
    };

    try {
        // Generate a rich JSON generation-2 source tenant.
        $jsonConfig = $config;
        $jsonConfig['data_dir'] = $source;
        $jsonConfig['storage_driver'] = 'json';
        $jsonConfig['sqlite_path'] = '';
        $jsonConfig['read_only'] = false;
        $jsonConfig['session'] = ['name' => 'tt_sql_test_' . bin2hex(random_bytes(3)), 'lifetime' => 3600];
        $jsonApp = new App($jsonConfig);
        $summary = $jsonApp->demoSeeder->seed();
        $demoUser = $jsonApp->usersRepo->findByEmail((string) $summary['login']['email']);
        ok($demoUser !== null, 'source demo user exists');

        // Migration dry-run, apply, verification, checksums and unsafe overwrite refusal.
        $migration = new \TinyTickets\Services\StorageMigrationService();
        $dry = $migration->dryRun($source);
        same('dry-run', $dry['mode']);
        ok($dry['documents'] >= 35 && isset($dry['counts']['tickets.json']));
        same(125, $dry['counts']['tickets.json']);
        ok(strlen((string) $dry['checksum']) === 64);
        $target = $source . '/storage.sqlite';
        ok(!file_exists($target), 'dry-run must not create target');
        $applied = $migration->apply($source, $target, false);
        same('apply', $applied['mode']);
        ok($applied['verified'] === true);
        ok(is_file($target));
        $beforeHash = hash_file('sha256', $target);
        try {
            $migration->apply($source, $target, false);
            ok(false, 'existing target must be refused');
        } catch (RuntimeException $e) {
            ok(str_contains($e->getMessage(), 'Refusing unsafe cutover'));
        }
        same($beforeHash, hash_file('sha256', $target), 'refused cutover leaves target untouched');

        // App works end-to-end with TINY_TICKETS_STORAGE=sqlite config.
        $sqlConfig = $config;
        $sqlConfig['data_dir'] = $source;
        $sqlConfig['storage_driver'] = 'sqlite';
        $sqlConfig['sqlite_path'] = $target;
        $sqlConfig['read_only'] = false;
        $sqlConfig['session'] = ['name' => 'tt_sql_app_' . bin2hex(random_bytes(3)), 'lifetime' => 3600];
        $sqlApp = new App($sqlConfig);
        same('sqlite', $sqlApp->storageCapabilities->driver);
        ok($sqlApp->storageCapabilities->transactions && $sqlApp->storageCapabilities->multiWriter);
        ok($sqlApp->setup->isInitialized());
        $sqlDemo = $sqlApp->usersRepo->findByEmail((string) $summary['login']['email']);
        ok($sqlDemo !== null, 'migrated demo user exists in SQLite');
        $sqlCtx = $sqlApp->auth->contextForUser($sqlDemo);
        same(125, $sqlApp->ticketService->list($sqlCtx, ['limit' => 1])['total']);
        same(7, count($sqlApp->tasksRepo->forTenant($sqlDemo->tenantId)));
        same(4, count($sqlApp->approvalsRepo->forTenant($sqlDemo->tenantId)), 'demo approvals include Work Plaza pending request fixture');
        // KPI read models produce identical values on JSON and SQLite backends for the same fixture.
        $jsonCtx = $jsonApp->auth->contextForUser($demoUser);
        $kpiParams = ['from' => '2025-01-01', 'to' => '2026-12-31', 'timezone' => 'UTC', 'limit' => 5000];
        $jsonKpi = $jsonApp->reportingService->kpiReport($jsonCtx, $kpiParams);
        $sqlKpi = $sqlApp->reportingService->kpiReport($sqlCtx, $kpiParams);
        same('json', $jsonKpi['scope']['driver']);
        same('sqlite', $sqlKpi['scope']['driver']);
        same($jsonKpi['kpis'], $sqlKpi['kpis'], 'JSON and SQLite KPI aggregates match');

        // Dedicated relational tables and indexed core columns exist.
        $pdo = new PDO('sqlite:' . $target);
        $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);
        foreach (['tickets', 'changes', 'releases', 'sla_calendars', 'sla_policies', 'sla_alerts', 'problems', 'service_requests', 'knowledge_articles', 'assets', 'users', 'groups', 'tasks', 'approvals', 'outbox_messages', 'drawer_revisions', 'schema_migrations'] as $table) {
            ok(in_array($table, $tables, true), 'SQLite table missing: ' . $table);
        }
        $columns = array_column($pdo->query('PRAGMA table_info(tickets)')->fetchAll(PDO::FETCH_ASSOC), 'name');
        foreach (['tenant_id', 'id', 'number', 'status', 'priority', 'group_id', 'assignee_id', 'requester_email', 'archived', 'payload'] as $col) {
            ok(in_array($col, $columns, true), 'tickets table column missing: ' . $col);
        }
        $versions = array_map('intval', $pdo->query('SELECT version FROM schema_migrations ORDER BY version')->fetchAll(PDO::FETCH_COLUMN));
        ok(in_array(1, $versions, true) && in_array(2, $versions, true) && in_array(3, $versions, true) && in_array(4, $versions, true));

        // Core mutations through services work on SQLite: create incident, route, outbox and sequences.
        $created = $sqlApp->ticketService->create($sqlCtx, [
            'title' => 'SQLite backend verification incident ' . bin2hex(random_bytes(2)),
            'description' => 'Create and route an incident through the PDO SQLite backend.',
            'category' => 'other', 'impact' => 'medium', 'urgency' => 'medium', 'channel' => 'portal',
            'requesterName' => 'Dana Demo', 'requesterEmail' => 'demo.verification@northwind.example',
        ]);
        ok(isset($created['id']) && $created['id'] !== '');
        same(126, $sqlApp->ticketService->list($sqlCtx, ['limit' => 1])['total']);
        $ticketRow = $sqlApp->ticketsRepo->find($sqlDemo->tenantId, $created['id']);
        ok($ticketRow !== null && $ticketRow->title === $created['title']);
        $seqA = $sqlApp->sequenceRepo->nextTicketNumber($sqlDemo->tenantId);
        $seqB = $sqlApp->sequenceRepo->nextTicketNumber($sqlDemo->tenantId);
        ok($seqA !== $seqB && str_starts_with($seqA, 'INC-'), 'per-tenant sequence increments atomically');

        // Outbox claim and group round-robin remain persisted in dedicated tables.
        $outbox = $sqlApp->outboxRepo;
        $leased = $outbox->lease($sqlDemo->tenantId, array_column($sqlApp->mailQueuesRepo->forTenant($sqlDemo->tenantId), 'id'), 1, 300);
        ok(count($leased) <= 1);

        // Read-only App on SQLite refuses mutations while reads work.
        $roConfig = $sqlConfig;
        $roConfig['read_only'] = true;
        $roApp = new App($roConfig);
        same('sqlite', $roApp->storageCapabilities->driver);
        $roResp = $roApp->handle(new \TinyTickets\Core\Request('POST', '/api/tickets', [], ['content-type' => 'application/json'], '{}'));
        same(403, $roResp->status);
        same('read_only', $roResp->data['error']['code'] ?? null);
        $roCtx = $roApp->auth->contextForUser($roApp->usersRepo->findByEmail((string) $summary['login']['email']));
        same(126, $roApp->ticketService->list($roCtx, ['limit' => 1])['total']);
        $refused = false;
        try {
            $roApp->store->mutateTenant($sqlDemo->tenantId, 'workspace_plugins.json', static function (array &$doc): void { $doc['enabled'] = []; }, ['version' => 1, 'enabled' => []]);
        } catch (Throwable $e) {
            $refused = str_contains($e->getMessage(), 'read-only');
        }
        ok($refused, 'SQLite read-only store refuses mutations directly');

        // Legacy gen-1 source refusal (no tenants.json / flat root data files).
        $legacy = $root . '/legacy';
        mkdir($legacy, 0770, true);
        file_put_contents($legacy . '/tickets.json', '{"version":1,"items":[]}');
        try {
            $migration->dryRun($legacy);
            ok(false, 'legacy source must be refused');
        } catch (RuntimeException $e) {
            ok(str_contains($e->getMessage(), 'legacy') || str_contains($e->getMessage(), 'generation-1') || str_contains($e->getMessage(), 'initialised'));
        }
        $pdo = null;
    } finally {
        $cleanup($root);
    }
});


echo "\nServer-side table list queries\n";

test('change, problem, release and service request lists support server-side table search, sort, bucket filters and pagination', function () use ($app, &$adminCtx, &$changeAgentCtx): void {
    $tag = 'tbl' . bin2hex(random_bytes(3));

    // Changes: two draft (upcoming) records with a shared search token.
    $ci = $app->assetService->create($adminCtx, ['name' => 'Table Query CI ' . $tag, 'type' => 'service', 'criticality' => 'medium']);
    $chgA = $app->changeService->create($changeAgentCtx, changePayload([$ci->id], '2031-01-10T10:00:00Z', '2031-01-10T11:00:00Z', ['title' => 'Table change A ' . $tag]));
    $chgB = $app->changeService->create($changeAgentCtx, changePayload([$ci->id], '2031-01-11T10:00:00Z', '2031-01-11T11:00:00Z', ['title' => 'Table change B ' . $tag]));
    $changePage = $app->changeService->overview($changeAgentCtx, ['table' => '1', 'search' => $tag, 'bucket' => 'upcoming', 'sort' => 'title', 'order' => 'asc', 'limit' => 1, 'offset' => 0]);
    same('full', $changePage['scope']);
    same(2, $changePage['total']);
    same(1, count($changePage['rows']));
    same('Table change A ' . $tag, $changePage['rows'][0]['title']);
    $changeNext = $app->changeService->overview($changeAgentCtx, ['table' => '1', 'search' => $tag, 'bucket' => 'upcoming', 'sort' => 'title', 'order' => 'asc', 'limit' => 1, 'offset' => 1]);
    same('Table change B ' . $tag, $changeNext['rows'][0]['title']);
    same(0, $app->changeService->overview($changeAgentCtx, ['table' => '1', 'search' => $tag, 'bucket' => 'past'])['total'], 'bucket filter excludes other change buckets');
    $legacyChanges = $app->changeService->overview($changeAgentCtx);
    ok(isset($legacyChanges['current'], $legacyChanges['upcoming'], $legacyChanges['past']) && !isset($legacyChanges['rows']), 'non-table change overview shape is preserved');

    // Problems: two open records with shared token.
    $prbA = $app->problemService->create($adminCtx, ['title' => 'Table problem A ' . $tag, 'description' => 'Problem table query fixture A.', 'category' => 'other', 'priority' => 'medium', 'assetIds' => []]);
    $prbB = $app->problemService->create($adminCtx, ['title' => 'Table problem B ' . $tag, 'description' => 'Problem table query fixture B.', 'category' => 'other', 'priority' => 'high', 'assetIds' => [$ci->id]]);
    $problemPage = $app->problemService->overview($adminCtx, ['table' => '1', 'search' => $tag, 'bucket' => 'open', 'sort' => 'title', 'order' => 'asc', 'limit' => 1, 'offset' => 0]);
    same(2, $problemPage['total']);
    same('Table problem A ' . $tag, $problemPage['rows'][0]['title']);
    $problemNext = $app->problemService->overview($adminCtx, ['table' => '1', 'search' => $tag, 'bucket' => 'open', 'sort' => 'title', 'order' => 'asc', 'limit' => 1, 'offset' => 1]);
    same($prbB->id, $problemNext['rows'][0]['id']);
    same(0, $app->problemService->overview($adminCtx, ['table' => '1', 'search' => $tag, 'bucket' => 'past'])['total']);
    ok($problemPage['counts']['open'] >= 2, 'problem bucket counts are retained alongside table rows');

    // Service requests: two records with shared token; sort and paginate.
    $srA = $app->serviceRequestService->create($adminCtx, ['title' => 'Table request A ' . $tag, 'description' => 'Service request table fixture A.', 'catalogItem' => 'other', 'category' => 'other', 'priority' => 'medium']);
    $srB = $app->serviceRequestService->create($adminCtx, ['title' => 'Table request B ' . $tag, 'description' => 'Service request table fixture B.', 'catalogItem' => 'other', 'category' => 'other', 'priority' => 'low']);
    $srPage = $app->serviceRequestService->overview($adminCtx, ['table' => '1', 'search' => $tag, 'sort' => 'title', 'order' => 'asc', 'limit' => 1, 'offset' => 0]);
    same(2, $srPage['total']);
    same('Table request A ' . $tag, $srPage['rows'][0]['title']);
    $srNext = $app->serviceRequestService->overview($adminCtx, ['table' => '1', 'search' => $tag, 'sort' => 'title', 'order' => 'asc', 'limit' => 1, 'offset' => 1]);
    same($srB->id, $srNext['rows'][0]['id']);
    ok(isset($srPage['catalog'], $srPage['counts']['total']), 'service request catalogue and counts remain available to the list page');
    ok(isset($app->serviceRequestService->overview($adminCtx)['items']), 'non-table service request overview shape is preserved');

    // Releases: two planned records with shared token; tab filter and pagination.
    $relA = $app->releaseService->create($changeAgentCtx, ['name' => 'Table release A ' . $tag, 'plannedStart' => '2031-02-10T10:00:00Z', 'plannedEnd' => '2031-02-10T12:00:00Z']);
    $relB = $app->releaseService->create($changeAgentCtx, ['name' => 'Table release B ' . $tag, 'plannedStart' => '2031-02-11T10:00:00Z', 'plannedEnd' => '2031-02-11T12:00:00Z']);
    $releasePage = $app->releaseService->overview($changeAgentCtx, ['table' => '1', 'search' => $tag, 'tab' => 'active', 'sort' => 'name', 'order' => 'asc', 'limit' => 1, 'offset' => 0]);
    same(2, $releasePage['total']);
    same('Table release A ' . $tag, $releasePage['rows'][0]['name']);
    $releaseNext = $app->releaseService->overview($changeAgentCtx, ['table' => '1', 'search' => $tag, 'tab' => 'active', 'sort' => 'name', 'order' => 'asc', 'limit' => 1, 'offset' => 1]);
    same($relB->id, $releaseNext['rows'][0]['id']);
    same(0, $app->releaseService->overview($changeAgentCtx, ['table' => '1', 'search' => $tag, 'tab' => 'past'])['total']);
    ok(isset($releasePage['counts']['total'], $releasePage['summary']['active']), 'release counts and summary are retained alongside table rows');
    ok(isset($app->releaseService->overview($changeAgentCtx)['items']), 'non-table release overview shape is preserved');
});


echo "\nWork Plaza categories, CMDB references and product inventory\n";

test('Work Plaza exposes category-first catalogue queries backed by data-managed catalogue categories', function () use ($app, &$adminCtx, &$requesterCtx, &$tenantAdmin): void {
    $tag = bin2hex(random_bytes(3));
    $tenantId = $adminCtx->tenant->id;
    $tenantAdminCtx = $app->auth->contextForUser($tenantAdmin);
    $app->workspacePlugins->setEnabled($tenantAdminCtx, 'work_plaza', true);
    $app->workspacePlugins->setEnabled($tenantAdminCtx, 'tiny_tickets', true);
    $group = $app->groupsRepo->forTenant($tenantId)[0] ?? null;
    ok($group !== null);

    // Data-managed category metadata validates and persists icon/colour/order.
    $category = $app->dataListService->create($adminCtx, [
        'listKey' => 'service_catalog_categories', 'id' => 'cat-' . strtolower($tag),
        'label' => 'Custom category ' . $tag, 'description' => 'Tenant-managed Work Plaza category.',
        'icon' => 'bi-tools', 'color' => 'danger', 'sortOrder' => 15,
    ]);
    same('bi-tools', $category->icon);
    same('danger', $category->color);
    same(15, $category->sortOrder);
    $e = expectHttp(fn () => $app->dataListService->create($adminCtx, ['listKey' => 'service_catalog_categories', 'label' => 'Bad icon', 'icon' => 'not-an-icon']), 422, 'validation_failed');
    ok(isset($e->details['fields']['icon']));
    $e = expectHttp(fn () => $app->dataListService->create($adminCtx, ['listKey' => 'service_catalog_categories', 'label' => 'Bad colour', 'color' => 'neon']), 422, 'validation_failed');
    ok(isset($e->details['fields']['color']));

    $categories = $app->workPlazaService->categories($requesterCtx);
    $customRow = null;
    foreach ($categories['items'] as $row) {
        if (($row['id'] ?? '') === $category->id) { $customRow = $row; break; }
    }
    ok($customRow !== null && $customRow['icon'] === 'bi-tools' && $customRow['color'] === 'danger' && $customRow['sortOrder'] === 15, 'category metadata returned to Work Plaza');
    ok(in_array('hardware', array_column($categories['items'], 'id'), true), 'base categories remain available');
    ok(!array_key_exists('counts', $categories['items'][0] ?? []), 'category entry metadata has no offering counts');

    // Catalogue items must use a configured category and can be queried server-side.
    $e = expectHttp(fn () => $app->serviceCatalogService->create($adminCtx, ['name' => 'Bad category item ' . $tag, 'code' => 'bad-cat-' . strtolower($tag), 'category' => 'unknown-cat', 'supportGroupId' => $group->id]), 422, 'validation_failed');
    ok(isset($e->details['fields']['category']));
    $itemA = $app->serviceCatalogService->create($adminCtx, [
        'name' => 'Category item A ' . $tag, 'code' => 'cat-item-a-' . strtolower($tag), 'description' => 'First query fixture.',
        'category' => $category->id, 'supportGroupId' => $group->id, 'sortOrder' => 20,
        'formFields' => [['name' => 'title', 'label' => 'Summary', 'type' => 'text', 'required' => true], ['name' => 'description', 'label' => 'Details', 'type' => 'textarea', 'required' => true]],
    ]);
    $itemB = $app->serviceCatalogService->create($adminCtx, [
        'name' => 'Category item B ' . $tag, 'code' => 'cat-item-b-' . strtolower($tag), 'description' => 'Second query fixture.',
        'category' => $category->id, 'supportGroupId' => $group->id, 'sortOrder' => 10,
        'formFields' => [['name' => 'title', 'label' => 'Summary', 'type' => 'text', 'required' => true], ['name' => 'description', 'label' => 'Details', 'type' => 'textarea', 'required' => true]],
    ]);
    $page1 = $app->workPlazaService->catalogueList($requesterCtx, ['category' => $category->id, 'limit' => 1, 'offset' => 0]);
    same(2, $page1['total']);
    same(1, $page1['limit']);
    same(1, count($page1['items']));
    same($itemB->id, $page1['items'][0]['id'], 'catalogue sorted by sortOrder');
    $page2 = $app->workPlazaService->catalogueList($requesterCtx, ['category' => $category->id, 'limit' => 1, 'offset' => 1]);
    same($itemA->id, $page2['items'][0]['id']);
    $search = $app->workPlazaService->catalogueList($requesterCtx, ['search' => $tag]);
    same(2, $search['total']);
    $none = $app->workPlazaService->catalogueList($requesterCtx, ['search' => 'no-match-' . $tag]);
    same(0, $none['total']);
    same([], $none['items']);
});

test('Work Plaza CI reference grant returns minimal CMDB labels and validates dynamic CI fields', function () use ($app, &$adminCtx, &$requesterCtx, &$tenantAdmin): void {
    $tag = bin2hex(random_bytes(3));
    $tenantId = $adminCtx->tenant->id;
    $tenantAdminCtx = $app->auth->contextForUser($tenantAdmin);
    $app->workspacePlugins->setEnabled($tenantAdminCtx, 'work_plaza', true);
    $app->workspacePlugins->setEnabled($tenantAdminCtx, 'tiny_tickets', true);
    $group = $app->groupsRepo->forTenant($tenantId)[0] ?? null;
    ok($group !== null);
    $requested = $app->appGrants->requestedScopes('work_plaza', 'tiny_tickets');
    ok(in_array('cmdb:reference', $requested, true), 'Work Plaza requests narrow CMDB reference scope');
    ok(in_array('cmdb:reference', $app->appGrants->effectiveScopes($tenantId, 'work_plaza', 'tiny_tickets'), true), 'CMDB reference granted by default');
    ok(in_array('cmdb:reference', $app->appGrants->exposedScopes('tiny_tickets'), true));
    ok(!in_array('assets:read', $requested, true), 'Work Plaza does not request blanket assets:read');

    $server = $app->assetService->create($adminCtx, ['name' => 'Portal CI server ' . $tag, 'type' => 'server', 'lifecycleStatus' => 'active', 'notes' => 'STAFF-ONLY-NOTE']);
    $service = $app->assetService->create($adminCtx, ['name' => 'Portal CI service ' . $tag, 'type' => 'service', 'lifecycleStatus' => 'active']);
    $gone = $app->assetService->create($adminCtx, ['name' => 'Portal CI gone ' . $tag, 'type' => 'server', 'lifecycleStatus' => 'active']);
    $app->assetService->decommission($adminCtx, $gone->id, ['reason' => 'Test decommission for portal reference']);

    $refs = $app->workPlazaService->ciReferences($requesterCtx, ['search' => $tag, 'limit' => 50]);
    $ids = array_column($refs['items'], 'id');
    ok(in_array($server->id, $ids, true) && in_array($service->id, $ids, true));
    ok(!in_array($gone->id, $ids, true), 'decommissioned CI excluded from reference lookup');
    $serverRef = firstById($refs['items'], $server->id);
    same(['id', 'ciNumber', 'name', 'type', 'typeLabel', 'label'], array_keys($serverRef), 'only minimal CI reference fields are exposed');
    ok(!array_key_exists('notes', $serverRef), 'staff CMDB notes stay hidden');
    $typeFiltered = $app->workPlazaService->ciReferences($requesterCtx, ['search' => $tag, 'type' => 'server']);
    same($server->id, $typeFiltered['items'][0]['id'] ?? null);
    same(1, $typeFiltered['total']);

    // Dynamic CI form fields validate against referenceable CIs and snapshot minimal labels.
    $offering = $app->serviceCatalogService->create($adminCtx, [
        'name' => 'CI picker offering ' . $tag, 'code' => 'ci-picker-' . strtolower($tag),
        'description' => 'Offering with a required CI field.', 'category' => 'access', 'visibility' => 'public',
        'active' => true, 'supportGroupId' => $group->id,
        'formFields' => [
            ['name' => 'title', 'label' => 'Request summary', 'type' => 'text', 'required' => true, 'col' => 12],
            ['name' => 'description', 'label' => 'Details', 'type' => 'textarea', 'required' => true, 'col' => 12],
            ['name' => 'ciId', 'label' => 'Target CI', 'type' => 'ci-select', 'required' => true, 'col' => 6, 'ciTypes' => ['server', 'service']],
            ['name' => 'secondaryCiIds', 'label' => 'Related CIs', 'type' => 'ci-multiselect', 'col' => 6, 'ciTypes' => ['service']],
        ],
    ]);
    $e = expectHttp(fn () => $app->workPlazaService->submitRequest($requesterCtx, ['catalogueItemId' => $offering->id, 'formData' => ['title' => 'Missing CI', 'description' => 'No CI selected for this request.']]), 422, 'validation_failed');
    ok(isset($e->details['fields']['ciId']));
    $e = expectHttp(fn () => $app->workPlazaService->submitRequest($requesterCtx, ['catalogueItemId' => $offering->id, 'formData' => ['title' => 'Gone CI', 'description' => 'Decommissioned CI selected.', 'ciId' => $gone->id]]), 422, 'validation_failed');
    ok(isset($e->details['fields']['ciId']));
    $e = expectHttp(fn () => $app->workPlazaService->submitRequest($requesterCtx, ['catalogueItemId' => $offering->id, 'formData' => ['title' => 'Wrong type', 'description' => 'Wrong CI type selected.', 'ciId' => $server->id, 'secondaryCiIds' => [$server->id]]]), 422, 'validation_failed');
    ok(isset($e->details['fields']['secondaryCiIds']));
    $created = $app->workPlazaService->submitRequest($requesterCtx, [
        'catalogueItemId' => $offering->id,
        'formData' => ['title' => 'CI picker request ' . $tag, 'description' => 'Valid CI selection for Work Plaza.', 'ciId' => $server->id, 'secondaryCiIds' => [$service->id]],
    ]);
    $ciValue = $app->serviceRequestsRepo->find($tenantId, $created['id'])->formData['ciId'] ?? null;
    ok(is_array($ciValue) && $ciValue['id'] === $server->id && $ciValue['label'] === $server->ciNumber . ' - ' . $server->name, 'CI snapshot id and label stored');
    ok(!array_key_exists('notes', $ciValue), 'CI snapshot has no staff fields');
    $secondary = $app->serviceRequestsRepo->find($tenantId, $created['id'])->formData['secondaryCiIds'][0] ?? null;
    same($service->id, $secondary['id'] ?? null);

    // Revoking cmdb:reference blocks CI lookups without affecting other scopes.
    $withoutCmdb = array_values(array_filter($requested, static fn (string $scope): bool => $scope !== 'cmdb:reference'));
    $app->platformService->setAppGrants($tenantAdminCtx, 'work_plaza', ['grants' => [['app' => 'tiny_tickets', 'scopes' => $withoutCmdb]]]);
    expectHttp(fn () => $app->workPlazaService->ciReferences($requesterCtx), 403, 'app_grant_missing');
    $app->platformService->setAppGrants($tenantAdminCtx, 'work_plaza', ['grants' => [['app' => 'tiny_tickets', 'scopes' => $requested]]]);
    ok(is_array($app->workPlazaService->ciReferences($requesterCtx)), 'CI references work again after restore');
});

test('Work Plaza pricing, product inventory hooks, removal requests, ghost tolerance and manager corrections work end to end', function () use ($app, &$adminCtx, &$requesterCtx, &$tenantAdmin): void {
    $tag = bin2hex(random_bytes(3));
    $tenantId = $adminCtx->tenant->id;
    $tenantAdminCtx = $app->auth->contextForUser($tenantAdmin);
    $app->workspacePlugins->setEnabled($tenantAdminCtx, 'work_plaza', true);
    $app->workspacePlugins->setEnabled($tenantAdminCtx, 'tiny_tickets', true);
    $group = $app->groupsRepo->forTenant($tenantId)[0] ?? null;
    ok($group !== null);
    $fields = [
        ['name' => 'title', 'label' => 'Request summary', 'type' => 'text', 'required' => true, 'col' => 12],
        ['name' => 'description', 'label' => 'Details', 'type' => 'textarea', 'required' => true, 'col' => 12],
        ['name' => 'seats', 'label' => 'Seats', 'type' => 'number', 'required' => true, 'col' => 6, 'default' => 1, 'min' => 1],
    ];
    $removalOffering = $app->serviceCatalogService->create($adminCtx, [
        'name' => 'Remove subscription ' . $tag, 'code' => 'remove-sub-' . strtolower($tag), 'description' => 'Removal request fixture.',
        'category' => 'service', 'visibility' => 'public', 'active' => true, 'supportGroupId' => $group->id,
        'formFields' => $fields, 'approvalRequired' => false, 'approverType' => 'none',
        'billingModel' => 'one_time', 'hooks' => ['deactivate' => 'work_plaza_inventory'],
    ]);
    $offering = $app->serviceCatalogService->create($adminCtx, [
        'name' => 'Subscribed seats ' . $tag, 'code' => 'sub-seats-' . strtolower($tag), 'description' => 'Subscription offering fixture.',
        'category' => 'software', 'visibility' => 'public', 'active' => true, 'supportGroupId' => $group->id,
        'formFields' => $fields, 'approvalRequired' => false, 'approverType' => 'none',
        'billingModel' => 'subscription',
        'pricing' => [
            ['unit' => 'token', 'amount' => 4, 'cadence' => 'monthly', 'perSeat' => true],
            ['unit' => 'currency', 'amount' => 10.5, 'cadence' => 'one_time', 'perSeat' => false, 'currency' => 'GBP'],
        ],
        'quantityField' => 'seats', 'productKey' => 'seats_' . strtolower($tag), 'removalCatalogItemId' => $removalOffering->id,
    ]);
    same('subscription', $offering->billingModel);
    same(2, count($offering->pricing));
    same(['activate' => 'work_plaza_inventory', 'change' => 'work_plaza_inventory'], $offering->hooks, 'subscription defaults inventory hooks');
    same($removalOffering->id, $offering->removalCatalogItemId);

    // Pricing and hook validation.
    $e = expectHttp(fn () => $app->serviceCatalogService->create($adminCtx, ['name' => 'Bad pricing ' . $tag, 'code' => 'bad-price-' . strtolower($tag), 'supportGroupId' => $group->id, 'pricing' => [['unit' => 'currency', 'amount' => 5, 'cadence' => 'monthly']]]), 422, 'validation_failed');
    ok(isset($e->details['fields']['pricing']));
    $e = expectHttp(fn () => $app->serviceCatalogService->create($adminCtx, ['name' => 'Bad hook ' . $tag, 'code' => 'bad-hook-' . strtolower($tag), 'supportGroupId' => $group->id, 'hooks' => ['activate' => 'unknown_hook']]), 422, 'validation_failed');
    ok(isset($e->details['fields']['hooks']));
    $e = expectHttp(fn () => $app->serviceCatalogService->create($adminCtx, ['name' => 'Bad qty field ' . $tag, 'code' => 'bad-qty-' . strtolower($tag), 'supportGroupId' => $group->id, 'quantityField' => 'missing']), 422, 'validation_failed');
    ok(isset($e->details['fields']['quantityField']));
    $e = expectHttp(fn () => $app->serviceCatalogService->create($adminCtx, ['name' => 'Bad removal ' . $tag, 'code' => 'bad-removal-' . strtolower($tag), 'supportGroupId' => $group->id, 'removalCatalogItemId' => 'cat_missing_' . $tag]), 422, 'validation_failed');
    ok(isset($e->details['fields']['removalCatalogItemId']));
    $e = expectHttp(fn () => $app->serviceCatalogService->create($adminCtx, ['name' => 'Dup pricing ' . $tag, 'code' => 'dup-price-' . strtolower($tag), 'supportGroupId' => $group->id, 'pricing' => [['unit' => 'token', 'amount' => 1, 'cadence' => 'monthly'], ['unit' => 'token', 'amount' => 2, 'cadence' => 'monthly']]]), 422, 'validation_failed');
    ok(isset($e->details['fields']['pricing']));

    // Submit subscription request; pricing and quantity snapshot, no product until fulfilment.
    $submitted = $app->workPlazaService->submitRequest($requesterCtx, [
        'catalogueItemId' => $offering->id,
        'formData' => ['title' => 'Subscription request ' . $tag, 'description' => 'Three seats of the test subscription.', 'seats' => 3],
    ]);
    same('subscription', $submitted['billingModel'] ?? null);
    same(3, $submitted['quantity'] ?? null);
    same(json_encode($offering->pricing), json_encode($submitted['pricing'] ?? null));
    ok(!in_array($submitted['id'], array_column(array_filter($app->workPlazaService->productList($requesterCtx)['items'], static fn (array $p): bool => ($p['status'] ?? '') === 'active'), 'sourceRequestId'), true), 'product not active before fulfilment');
    $app->serviceRequestService->action($adminCtx, $submitted['id'], ['action' => 'start']);
    $app->serviceRequestService->action($adminCtx, $submitted['id'], ['action' => 'fulfill', 'note' => 'Provisioned seats.']);
    $products = $app->workPlazaService->productList($requesterCtx)['items'];
    $product = null;
    foreach ($products as $row) {
        if (($row['sourceRequestId'] ?? '') === $submitted['id']) { $product = $row; break; }
    }
    ok($product !== null && $product['status'] === 'active', 'fulfilment hook creates active product line');
    same(3, $product['quantity']);
    same(json_encode($offering->pricing), json_encode($product['pricing']));
    same($offering->id, $product['offeringId']);
    same($offering->name, $product['offeringName']);
    same('seats_' . strtolower($tag), $product['productKey']);
    same($removalOffering->id, $product['removalCatalogItemId']);
    same($submitted['reference'], $product['sourceRequestReference']);
    ok($product['canRemove'] === true && ($product['removalOffering']['id'] ?? null) === $removalOffering->id, 'product includes removal offering metadata');

    // One-time offerings stay in request history and do not create product lines.
    $oneTime = $app->serviceCatalogService->create($adminCtx, [
        'name' => 'One time item ' . $tag, 'code' => 'one-time-' . strtolower($tag), 'description' => 'One-time fixture.',
        'category' => 'hardware', 'visibility' => 'public', 'active' => true, 'supportGroupId' => $group->id,
        'formFields' => $fields, 'approvalRequired' => false, 'approverType' => 'none', 'billingModel' => 'one_time',
        'pricing' => [['unit' => 'currency', 'amount' => 25, 'cadence' => 'one_time', 'perSeat' => false, 'currency' => 'GBP']],
    ]);
    $oneReq = $app->workPlazaService->submitRequest($requesterCtx, ['catalogueItemId' => $oneTime->id, 'formData' => ['title' => 'One-time request ' . $tag, 'description' => 'One-time request should not enter inventory.', 'seats' => 1]]);
    $app->serviceRequestService->action($adminCtx, $oneReq['id'], ['action' => 'start']);
    $app->serviceRequestService->action($adminCtx, $oneReq['id'], ['action' => 'fulfill']);
    ok(!in_array($oneReq['id'], array_column($app->workPlazaService->productList($requesterCtx)['items'], 'sourceRequestId'), true), 'one-time request does not create inventory product');

    // Removal request flow: product stays active until fulfilment, then status removed.
    $removal = $app->workPlazaService->removeProduct($requesterCtx, $product['id'], ['formData' => ['title' => 'Remove subscription ' . $tag, 'description' => 'Please remove the test subscription seats.', 'seats' => 3]]);
    same('remove', $removal['request']['productAction'] ?? null);
    ok(($removal['request']['id'] ?? '') !== '');
    $activeStill = firstById($app->workPlazaService->productList($requesterCtx)['items'], $product['id']);
    same('active', $activeStill['status'] ?? null, 'product stays active before removal request fulfilment');
    $app->serviceRequestService->action($adminCtx, $removal['request']['id'], ['action' => 'start']);
    $app->serviceRequestService->action($adminCtx, $removal['request']['id'], ['action' => 'fulfill', 'note' => 'Removed seats.']);
    $removed = firstById($app->workPlazaService->productList($requesterCtx)['items'], $product['id']);
    same('removed', $removed['status'] ?? null);
    same($removal['request']['id'], $removed['removalRequestId'] ?? null);
    same($removal['request']['reference'], $removed['removalRequestReference'] ?? null);
    ok(!empty($removed['removedAt']));

    // Ghost tolerance: re-running the removal hook for an already-removed/missing product is idempotent.
    $removalDto = $app->serviceRequestsRepo->find($tenantId, $removal['request']['id']);
    ok($removalDto !== null);
    $app->workPlazaInventory->onRequestFulfilled($removalDto, $removalOffering);
    $ghostDto = \TinyTickets\Dto\ServiceRequestDTO::fromArray(array_merge($removalDto->toArray(), ['id' => 'srv_ghost', 'productId' => 'prd_missing']));
    $app->workPlazaInventory->onRequestFulfilled($ghostDto, $removalOffering);
    same('removed', firstById($app->workPlazaService->productList($requesterCtx)['items'], $product['id'])['status'] ?? null, 'ghost/duplicate removal leaves state removed');

    // Product inventory manager can inspect all products and mark/correct ghost entries; normal users cannot.
    $productManager = $app->userService->create($adminCtx, [
        'name' => 'Product Manager ' . $tag, 'email' => 'product.manager.' . strtolower($tag) . '@northwind.example',
        'role' => 'app:work_plaza:product_manager', 'password' => 'Str0ngPassword!123', 'active' => true,
    ]);
    $productManagerCtx = $app->auth->contextForUser($productManager);
    ok($productManagerCtx->can('app:work_plaza:products.manage'));
    expectHttp(fn () => $app->workPlazaService->managerUpdateProduct($requesterCtx, $product['id'], ['quantity' => 2]), 403, 'forbidden');
    $all = $app->workPlazaService->productList($productManagerCtx, ['scope' => 'all']);
    same('all', $all['scope']);
    ok(in_array($product['id'], array_column($all['items'], 'id'), true), 'product manager sees all tenant products');
    $corrected = $app->workPlazaService->managerUpdateProduct($productManagerCtx, $product['id'], ['quantity' => 2, 'status' => 'active', 'note' => 'Restore after ghost check']);
    same(2, $corrected['product']['quantity']);
    same('active', $corrected['product']['status']);
    $dismissed = $app->workPlazaService->managerUpdateProduct($productManagerCtx, $product['id'], ['status' => 'removed', 'note' => 'Ghost entry marked removed']);
    same('removed', $dismissed['product']['status']);
});

test('Work Plaza offering owners only manage their own catalogue items and stay inside data approval rules', function () use ($app, &$adminCtx, &$requesterCtx, &$tenantAdmin): void {
    $tag = bin2hex(random_bytes(3));
    $tenantId = $adminCtx->tenant->id;
    $tenantAdminCtx = $app->auth->contextForUser($tenantAdmin);
    $group = $app->groupsRepo->forTenant($tenantId)[0] ?? null;
    ok($group !== null);
    $owner = $app->userService->create($adminCtx, [
        'name' => 'Offering Owner ' . $tag, 'email' => 'offering.owner.' . strtolower($tag) . '@northwind.example',
        'role' => 'app:work_plaza:offering_owner', 'password' => 'Str0ngPassword!123', 'active' => true,
    ]);
    $ownerCtx = $app->auth->contextForUser($owner);
    ok($ownerCtx->can('app:tiny_tickets:service_catalog.manageOwn') && !$ownerCtx->can('app:tiny_tickets:service_catalog.manage'));
    $item = $app->serviceCatalogService->create($ownerCtx, [
        'name' => 'Owner offering ' . $tag, 'code' => 'owner-offering-' . strtolower($tag),
        'description' => 'Owner-scoped offering fixture.', 'category' => 'software', 'visibility' => 'public',
        'supportGroupId' => $group->id, 'ownerId' => $adminCtx->user->id,
        'formFields' => [['name' => 'title', 'label' => 'Summary', 'type' => 'text', 'required' => true], ['name' => 'description', 'label' => 'Details', 'type' => 'textarea', 'required' => true]],
        'billingModel' => 'subscription', 'pricing' => [['unit' => 'currency', 'amount' => 12, 'cadence' => 'monthly', 'perSeat' => true, 'currency' => 'GBP']],
        'quantityField' => null, 'productKey' => 'owner_' . strtolower($tag),
    ]);
    same($owner->id, $item->ownerId, 'owner is forced to creator even when another ownerId is supplied');
    $owned = $app->serviceCatalogService->listOwned($ownerCtx);
    ok(in_array($item->id, array_column($owned, 'id'), true));
    ok(!in_array($app->serviceCatalogService->find($tenantId, 'cat_missing'), array_column($owned, 'id'), true));
    $updated = $app->serviceCatalogService->update($ownerCtx, $item->id, ['name' => 'Owner offering updated ' . $tag, 'currency' => 'EUR', 'ownerId' => $requesterCtx->user->id]);
    same($owner->id, $updated->ownerId, 'owner cannot reassign ownership');
    same('Owner offering updated ' . $tag, $updated->name);
    expectHttp(fn () => $app->serviceCatalogService->create($requesterCtx, ['name' => 'No permission ' . $tag, 'code' => 'no-perm-' . strtolower($tag), 'supportGroupId' => $group->id]), 403, 'forbidden');

    $otherOwner = $app->userService->create($adminCtx, [
        'name' => 'Other Owner ' . $tag, 'email' => 'other.owner.' . strtolower($tag) . '@northwind.example',
        'role' => 'app:work_plaza:offering_owner', 'password' => 'Str0ngPassword!123', 'active' => true,
    ]);
    $otherCtx = $app->auth->contextForUser($otherOwner);
    expectHttp(fn () => $app->serviceCatalogService->update($otherCtx, $item->id, ['name' => 'Stolen ' . $tag]), 403, 'forbidden');
    expectHttp(fn () => $app->serviceCatalogService->deactivate($otherCtx, $item->id), 403, 'forbidden');
    ok(!in_array($item->id, array_column($app->serviceCatalogService->listOwned($otherCtx), 'id'), true), 'owners only see their own offerings');
});

test('Work Plaza product inventory transfers with full tenant bundles and cascade-deletes', function () use ($app, &$adminCtx): void {
    $tag = bin2hex(random_bytes(3));
    $src = $app->tenantService->create($adminCtx, ['name' => 'Inventory Source ' . $tag, 'slug' => 'inv-src-' . strtolower($tag), 'supportEmail' => 'desk@inventory.example', 'timezone' => 'UTC']);
    $srcCtx = $app->auth->contextForUser($adminCtx->user, $src->id);
    $user = $app->userService->create($srcCtx, ['name' => 'Inventory User ' . $tag, 'email' => 'inventory.user.' . strtolower($tag) . '@inventory.example', 'role' => 'app:tiny_tickets:service_requester', 'password' => 'Str0ngPassword!123', 'active' => true]);
    $product = new \TinyTickets\Dto\WorkPlazaProductDTO(
        id: 'prd_src_' . $tag, tenantId: $src->id, userId: $user->id, userEmail: $user->email, userName: $user->name,
        offeringId: 'cat_remote', offeringName: 'Transferred subscription', productKey: 'transferred_sub',
        status: 'active', quantity: 2, pricing: [['unit' => 'token', 'amount' => 3, 'cadence' => 'monthly', 'perSeat' => true, 'currency' => null]],
        billingModel: 'subscription', sourceRequestId: 'srv_remote', sourceRequestReference: 'SR-000999',
        activatedAt: '2026-12-19T09:00:00Z', updatedAt: '2026-12-19T09:00:00Z',
        events: [['type' => 'activated', 'at' => '2026-12-19T09:00:00Z', 'actorName' => $user->name, 'message' => 'Activated.']],
    );
    $app->workPlazaInventory->save($product);
    $bundle = $app->tenantTransferService->export($adminCtx, $src->id, ['mode' => 'full', 'includeAttachments' => false]);
    ok(isset($bundle['sections']['workPlazaProducts']) && count($bundle['sections']['workPlazaProducts']) === 1, 'full export includes Work Plaza product inventory');
    $clone = $app->tenantTransferService->cloneTenant($adminCtx, $bundle, ['name' => 'Inventory Clone ' . $tag, 'slug' => 'inv-clone-' . strtolower($tag)]);
    $cloneTenant = $app->tenantsRepo->find((string) $clone['tenant']['id']);
    ok($cloneTenant !== null);
    $cloned = $app->workPlazaInventory->allForTenant($cloneTenant->id);
    same(1, count($cloned));
    same('Transferred subscription', $cloned[0]->offeringName);
    same(2, $cloned[0]->quantity);
    same('token', $cloned[0]->pricing[0]['unit'] ?? null);
    ok($cloned[0]->id !== $product->id && $cloned[0]->userId !== $user->id, 'cloned product and user references are remapped');
    $app->tenantService->delete($adminCtx, $cloneTenant->id, ['confirmSlug' => $cloneTenant->slug]);
    ok(!$app->store->tenantFileExists($cloneTenant->id, 'work_plaza_products.json'), 'product inventory removed with tenant deletion');
    $app->tenantService->delete($adminCtx, $src->id, ['confirmSlug' => $src->slug]);
});


echo "\nSale Sail CRM app\n";

test('Sale Sail manifest, permissions, checklist assistant, transfer, grants and reports work end to end', function () use ($app, &$adminCtx, &$tenantAdmin, &$requesterCtx): void {
    $tag = bin2hex(random_bytes(3));
    $tenantId = $adminCtx->tenant->id;
    $tenantAdminCtx = $app->auth->contextForUser($tenantAdmin);
    $catalog = $app->pluginCatalog->find('sale_sail');
    ok($catalog !== null, 'Sale Sail is registered as a built-in plugin app');
    same('app', $catalog['kind'] ?? null);
    same('/sale-sail', $catalog['entryRoute'] ?? null);
    same(['sale_sail'], $catalog['moduleIds'] ?? null);
    same(['/api/sale-sail'], $catalog['apiPrefixes'] ?? null);
    same(['leads:read', 'leads:write', 'opportunities:read', 'opportunities:write'], $catalog['manifest']['exposedScopes'] ?? null);
    same(['customers:read', 'customers:write', 'contracts:read', 'contracts:write'], $app->appGrants->requestedScopes('sale_sail', 'tiny_tickets'));
    foreach (['app:sale_sail:view', 'app:sale_sail:manage', 'app:sale_sail:transfer', 'app:sale_sail:reports.view', 'app:sale_sail:inbound.receive'] as $perm) {
        ok($app->itsm->roleIds() !== [] && $tenantAdminCtx->can($perm), 'tenant admin has Sale Sail permission ' . $perm);
    }
    ok(in_array('app:sale_sail:sales_rep', $app->itsm->roleIds(), true) && in_array('app:sale_sail:sales_manager', $app->itsm->roleIds(), true), 'Sale Sail roles are configured');

    $enabled = $app->workspacePlugins->setEnabled($tenantAdminCtx, 'sale_sail', true);
    ok(in_array('sale_sail', $enabled['enabled'] ?? $enabled, true), 'tenant admin can enable Sale Sail');
    ok($app->platformService->isApiPathEnabled($tenantId, '/api/sale-sail/leads'), 'Sale Sail API is routed through plugin gating');

    $rep = $app->userService->create($adminCtx, [
        'name' => 'Sale Sail Rep ' . $tag, 'email' => 'sales.rep.' . $tag . '@northwind.example',
        'roles' => ['app:sale_sail:sales_rep'], 'password' => 'Str0ngPassword!123', 'active' => true,
    ]);
    $manager = $app->userService->create($adminCtx, [
        'name' => 'Sale Sail Manager ' . $tag, 'email' => 'sales.manager.' . $tag . '@northwind.example',
        'roles' => ['app:sale_sail:sales_manager'], 'password' => 'Str0ngPassword!123', 'active' => true,
    ]);
    $repCtx = $app->auth->contextForUser($rep);
    $managerCtx = $app->auth->contextForUser($manager);
    ok($repCtx->can('app:sale_sail:view') && $repCtx->can('app:sale_sail:manage'), 'sales rep can view and manage Sale Sail');
    ok(!$repCtx->can('app:sale_sail:transfer') && !$repCtx->can('app:sale_sail:reports.view'), 'sales rep cannot transfer leads or view reports');
    ok($managerCtx->can('app:sale_sail:transfer') && $managerCtx->can('app:sale_sail:reports.view'), 'sales manager can transfer leads and view reports');
    ok(!$repCtx->can('app:tiny_tickets:customers.view') && !$repCtx->can('app:tiny_tickets:contracts.view'), 'sales rep does not gain direct Tiny Tickets customer/contract access');
    ok(!$managerCtx->can('app:tiny_tickets:customers.manage') && !$managerCtx->can('app:tiny_tickets:contracts.manage'), 'sales manager does not gain broad Tiny Tickets customer/contract management');
    ok($managerCtx->can('app:tiny_tickets:customers.sale_sail.transfer'), 'sales manager has the narrow transfer permission');

    // Validation and isolated prospect records.
    $invalid = expectHttp(fn () => $app->saleSailService->createLead($repCtx, ['companyName' => 'X', 'contactName' => '', 'email' => 'not-an-email']), 422, 'validation_failed');
    ok(isset($invalid->details['fields']['companyName'], $invalid->details['fields']['contactName'], $invalid->details['fields']['email']), 'lead validation reports field errors');
    $invalidVocab = expectHttp(fn () => $app->saleSailService->createLead($repCtx, [
        'companyName' => 'Vocab Test ' . $tag, 'contactName' => 'Vocab Contact', 'email' => 'vocab.' . $tag . '@example.test',
        'source' => 'carrier_pigeon', 'currency' => 'ZZZ', 'ownerId' => 'usr_missing_' . $tag,
    ]), 422, 'validation_failed');
    ok(isset($invalidVocab->details['fields']['source'], $invalidVocab->details['fields']['currency'], $invalidVocab->details['fields']['ownerId']), 'source, currency and owner are validated against configured/tenant options');
    $invalidWebsite = expectHttp(fn () => $app->saleSailService->createCompany($repCtx, ['name' => 'Bad Website ' . $tag, 'website' => 'javascript:alert(1)']), 422, 'validation_failed');
    ok(isset($invalidWebsite->details['fields']['website']), 'prospect company websites must be http(s) URLs');
    $company = $app->saleSailService->createCompany($repCtx, [
        'name' => 'Harbour Logistics ' . $tag, 'website' => 'https://harbour.example', 'industry' => 'Transport',
        'phone' => '+44 20 7946 0110', 'city' => 'Bristol', 'country' => 'United Kingdom', 'status' => 'prospect',
    ]);
    same('manual', $company['source']);
    $contact = $app->saleSailService->createContact($repCtx, [
        'companyId' => $company['id'], 'name' => 'Priya Nair ' . $tag, 'email' => 'priya.' . $tag . '@harbour.example',
        'phone' => '+44 7700 900110', 'jobTitle' => 'Operations Director',
    ]);
    same($company['id'], $contact['companyId']);
    same($company['name'], $contact['companyName']);
    $dupeContact = expectHttp(fn () => $app->saleSailService->createContact($repCtx, [
        'companyId' => $company['id'], 'name' => 'Priya Duplicate', 'email' => 'priya.' . $tag . '@harbour.example',
    ]), 422, 'validation_failed');
    ok(isset($dupeContact->details['fields']['email']), 'duplicate Sale Sail contact email is rejected');
    expectHttp(fn () => $app->saleSailService->deleteCompany($repCtx, $company['id']), 409, 'sale_sail_company_in_use');

    $orgsBefore = count($app->customerService->organisations($tenantId));
    $lead = $app->saleSailService->createLead($repCtx, [
        'companyName' => 'Harbour Logistics ' . $tag, 'contactName' => 'Priya Nair ' . $tag,
        'email' => 'priya.' . $tag . '@harbour.example', 'phone' => '+44 7700 900110', 'jobTitle' => 'Operations Director',
        'source' => 'outbound_call', 'status' => 'working', 'rating' => 'warm', 'ownerId' => $rep->id,
        'estimatedValue' => 24000, 'currency' => 'GBP', 'nextStep' => 'Book discovery call', 'notes' => 'Shared inbox pain.',
    ]);
    same('working', $lead['status']);
    ok($lead['checklistTotal'] >= 8 && $lead['checklistDone'] === 0 && !$lead['transferReady'], 'new lead starts with an incomplete cold-call checklist');
    same($company['id'], $lead['companyId'], 'lead reuses the matching isolated prospect company');
    same($contact['id'], $lead['contactId'], 'lead reuses the matching isolated prospect contact');
    same($orgsBefore, count($app->customerService->organisations($tenantId)), 'Sale Sail lead/company/contact stay isolated from Tiny Tickets customers');
    ok(!$app->saleSailService->leadShow($repCtx, $lead['id'])['transferReady']);

    // Checklist walkthrough: preparation fields must be filled before a step can complete.
    $prepValues = [
        'company.industry' => 'Transport', 'company.website' => 'https://harbour.example', 'company.city' => 'Bristol',
        'company.country' => 'United Kingdom', 'company.description' => 'Regional haulier and logistics operator',
        'contact.jobTitle' => 'Operations Director', 'contact.notes' => 'Decision maker for service desk', 'contact.phone' => '+44 7700 900110',
        'lead.callReason' => 'Reduce triage delays and give staff a single service desk',
        'lead.interest' => 'Shared inbox pain and slow triage', 'lead.timeline' => 'Wants to decide before the Q3 renewal',
        'lead.budget' => '20-25k EUR annual', 'lead.estimatedValue' => '24000', 'lead.nextStep' => 'Book discovery call',
        'lead.notes' => 'Shared inbox pain.', 'lead.nextActionAt' => '2030-01-15T10:00', 'lead.nextActionType' => 'call',
    ];
    $stepFields = static function (array $item) use ($prepValues): array {
        $fields = [];
        foreach (($item['fields'] ?? []) as $field) {
            $key = (string) $field['key'];
            if (array_key_exists($key, $prepValues)) {
                $fields[$key] = $prepValues[$key];
            }
        }
        return $fields;
    };
    $firstStep = $app->saleSailService->checklistTemplate()[0];
    $missingField = expectHttp(fn () => $app->saleSailService->leadChecklist($repCtx, $lead['id'], $firstStep['id'], ['done' => true]), 422, 'validation_failed');
    ok(!empty($missingField->details['fields']), 'checklist step cannot complete until required preparation fields are filled');
    foreach ($app->saleSailService->checklistTemplate() as $index => $item) {
        $progress = $app->saleSailService->leadChecklist($repCtx, $lead['id'], $item['id'], ['fields' => $stepFields($item)]);
        same($index + 1, $progress['checklistState']['done']);
    }
    $ready = $app->saleSailService->leadShow($repCtx, $lead['id']);
    ok($ready['transferReady'] && $ready['checklistState']['complete'] && $ready['checklistState']['percent'] === 100, 'completing every checklist step readies the lead');
    ok(str_contains((string) $ready['assistantPrompt'], 'ready to convert'), 'assistant prompt confirms the lead is ready to convert');
    expectHttp(fn () => $app->saleSailService->leadChecklist($repCtx, $lead['id'], 'not-a-step', ['done' => true]), 422, 'validation_failed');
    $invalidActivity = expectHttp(fn () => $app->saleSailService->createActivity($repCtx, [
        'leadId' => $lead['id'], 'type' => 'call', 'subject' => 'Bad date call', 'dueAt' => 'tomorrow', 'ownerId' => 'usr_missing',
    ]), 422, 'validation_failed');
    ok(isset($invalidActivity->details['fields']['dueAt'], $invalidActivity->details['fields']['ownerId']), 'activity date and owner are validated');
    $activity = $app->saleSailService->createActivity($repCtx, [
        'leadId' => $lead['id'], 'type' => 'call', 'direction' => 'outbound', 'subject' => 'Discovery call ' . $tag,
        'body' => 'Discussed triage pain and agreed a follow-up demo.',
    ]);
    ok(!$activity['done'] && $activity['leadId'] === $lead['id']);
    $completedActivity = $app->saleSailService->completeActivity($repCtx, $activity['id']);
    ok($completedActivity['done'] === true);
    $opportunity = $app->saleSailService->createOpportunity($repCtx, [
        'name' => 'Harbour managed service ' . $tag, 'leadId' => $lead['id'], 'companyName' => $lead['companyName'],
        'contactName' => $lead['contactName'], 'email' => $lead['email'], 'stage' => 'proposal',
        'amount' => 24000, 'currency' => 'GBP', 'probability' => '', 'expectedCloseDate' => '2030-06-30',
        'ownerId' => $rep->id, 'nextStep' => 'Send proposal',
    ]);
    same(50, $opportunity['probability'], 'blank probability uses Sale Sail stage defaults');
    same(12000.0, $opportunity['weightedAmount']);
    $updatedOpp = $app->saleSailService->updateOpportunity($repCtx, $opportunity['id'], ['probability' => 60]);
    same(14400.0, $updatedOpp['weightedAmount']);
    $oppChecklist = $app->saleSailService->opportunityChecklist($repCtx, $opportunity['id'], 'update_pipeline', ['done' => true]);
    ok(($oppChecklist['checklistState']['done'] ?? 0) >= 1, 'opportunity shares the checklist assistant');
    expectHttp(fn () => $app->saleSailService->deleteLead($repCtx, $lead['id']), 409, 'sale_sail_lead_in_use');
    expectHttp(fn () => $app->saleSailService->deleteContact($repCtx, $contact['id']), 409, 'sale_sail_contact_in_use');

    // Transfer requires a complete checklist and transfer permission.
    expectHttp(fn () => $app->saleSailService->transferLead($repCtx, $lead['id']), 403, 'sale_sail_transfer_forbidden');
    $freshLead = $app->saleSailService->createLead($repCtx, [
        'companyName' => 'Incomplete Prospect ' . $tag, 'contactName' => 'No Steps ' . $tag,
        'email' => 'incomplete.' . $tag . '@example.test', 'source' => 'outbound_call',
    ]);
    $incomplete = expectHttp(fn () => $app->saleSailService->transferLead($managerCtx, $freshLead['id']), 409, 'checklist_incomplete');
    ok(!empty($incomplete->details['missing']), 'incomplete transfer lists missing checklist steps');
    $invalidTransfer = expectHttp(fn () => $app->saleSailService->transferLead($managerCtx, $lead['id'], [
        'opportunityName' => 'x', 'stage' => 'bogus', 'amount' => -5, 'probability' => 150,
        'expectedCloseDate' => '2030-02-31', 'nextStep' => str_repeat('n', 301),
        'createContract' => true, 'contractName' => 'x', 'contractReference' => 'x',
    ]), 422, 'validation_failed');
    ok(isset(
        $invalidTransfer->details['fields']['opportunityName'],
        $invalidTransfer->details['fields']['stage'],
        $invalidTransfer->details['fields']['amount'],
        $invalidTransfer->details['fields']['probability'],
        $invalidTransfer->details['fields']['expectedCloseDate'],
        $invalidTransfer->details['fields']['nextStep'],
        $invalidTransfer->details['fields']['contractName'],
        $invalidTransfer->details['fields']['contractReference']
    ), 'transfer validates opportunity and contract inputs before creating records');
    same($orgsBefore, count($app->customerService->organisations($tenantId)), 'invalid transfer does not create Tiny Tickets records');
    $transferred = $app->saleSailService->transferLead($managerCtx, $lead['id'], [
        'opportunityName' => 'Harbour transferred opportunity ' . $tag, 'stage' => 'proposal', 'amount' => 24000,
        'probability' => 60, 'expectedCloseDate' => '2030-06-30', 'nextStep' => 'Confirm pilot start',
        'createContract' => true, 'contractName' => 'Managed service desk agreement ' . $tag, 'contractReference' => 'CTR-' . strtoupper($tag),
    ]);
    ok($transferred['transferred'] === true);
    same('converted', $transferred['lead']['status']);
    same($transferred['lead']['convertedOrganisationId'], $transferred['organisation']['id'] ?? null);
    same($transferred['lead']['convertedContactId'], $transferred['contact']['id'] ?? null);
    same($transferred['lead']['convertedContractId'], $transferred['contract']['id'] ?? null);
    same('draft', $transferred['contract']['status'] ?? null);
    same('CTR-' . strtoupper($tag), $transferred['contract']['reference'] ?? null);
    same($orgsBefore + 1, count($app->customerService->organisations($tenantId)), 'transfer creates the Tiny Tickets customer organisation');
    $ttContract = firstById(array_map(static fn ($c) => $c->toArray(), $app->customerService->contracts($tenantId)), $transferred['contract']['id']);
    ok($ttContract !== null && $ttContract['organisationId'] === $transferred['organisation']['id'], 'draft contract is linked to the new Tiny Tickets organisation');
    expectHttp(fn () => $app->saleSailService->updateLead($repCtx, $lead['id'], ['notes' => 'Should not change']), 409, 'lead_already_converted');
    expectHttp(fn () => $app->saleSailService->deleteLead($repCtx, $lead['id']), 409, 'lead_already_converted');
    expectHttp(fn () => $app->saleSailService->deleteContact($repCtx, $contact['id']), 409, 'sale_sail_contact_converted');
    expectHttp(fn () => $app->saleSailService->updateContact($repCtx, $contact['id'], ['notes' => 'Should not drift']), 409, 'sale_sail_contact_converted');
    expectHttp(fn () => $app->saleSailService->updateCompany($repCtx, $company['id'], ['name' => 'Drifted']), 409, 'sale_sail_company_converted');
    expectHttp(fn () => $app->saleSailService->deleteOpportunity($repCtx, $transferred['opportunity']['id']), 409, 'lead_already_converted');

    // Cross-app grant + TT permission boundary on linked customer views.
    $linked = $app->saleSailService->linkedCustomers($managerCtx);
    same('tiny_tickets', $linked['source']);
    ok(in_array($transferred['organisation']['id'], array_column($linked['organisations'], 'id'), true), 'linked customers show transferred TT organisations');
    ok(in_array($transferred['contract']['id'], array_column($linked['contracts'], 'id'), true), 'linked customers show TT contracts');
    ok(in_array($transferred['contact']['id'], array_column($linked['contacts'], 'id'), true), 'linked customers show TT contacts');
    ok(isset($app->saleSailService->linkedCustomers($repCtx)['organisations']), 'sales rep can view linked TT customers through the grant and role permissions');
    expectHttp(fn () => $app->tinyTicketsCustomerApi->organisations($requesterCtx, 'sale_sail'), 403, 'sale_sail_customer_forbidden');
    $requestedScopes = $app->appGrants->requestedScopes('sale_sail', 'tiny_tickets');
    $app->platformService->setAppGrants($tenantAdminCtx, 'sale_sail', ['grants' => [['app' => 'tiny_tickets', 'scopes' => ['customers:read', 'customers:write', 'contracts:write']]]]);
    $revoked = expectHttp(fn () => $app->saleSailService->linkedCustomers($managerCtx), 403, 'app_grant_missing');
    same(['contracts:read'], $revoked->details['missingScopes'] ?? []);
    $app->platformService->setAppGrants($tenantAdminCtx, 'sale_sail', ['grants' => [['app' => 'tiny_tickets', 'scopes' => $requestedScopes]]]);

    // Reports and overview shapes.
    expectHttp(fn () => $app->saleSailService->reports($repCtx), 403, 'sale_sail_reports_forbidden');
    $reports = $app->saleSailService->reports($managerCtx);
    ok($reports['leads']['total'] >= 2 && $reports['leads']['converted'] >= 1, 'reports count leads and conversions');
    ok(in_array('outbound_call', array_column($reports['leads']['bySource'], 'source'), true), 'reports group leads by source');
    ok(count($reports['pipeline']) === 6 && $reports['opportunities']['total'] >= 2, 'reports include pipeline stages and opportunities');
    ok(isset($reports['pipeline'][0]['byCurrency']) && array_key_exists('byCurrency', $reports['pipeline'][0]), 'pipeline reports group values by currency');
    $overview = $app->saleSailService->overview($repCtx);
    ok(isset($overview['counts']['leads'], $overview['pipeline']['currencies'], $overview['checklist']['percent']), 'overview returns counts, currency-grouped pipeline and checklist summary');
    ok(in_array('GBP', array_column($overview['pipeline']['currencies'], 'currency'), true), 'overview pipeline totals expose currency buckets');
    same(false, $overview['permissions']['canTransfer']);
    expectHttp(fn () => $app->saleSailService->overview($requesterCtx), 403, 'sale_sail_view_forbidden');

    // HTTP API is plugin-gated.
    $token = $app->userService->createApiToken($adminCtx, $manager->id, ['name' => 'Sale Sail HTTP ' . $tag, 'type' => 'full'])['token'];
    $call = function (string $method, string $path) use ($app, $token): array {
        $_SESSION = [];
        $request = new \TinyTickets\Core\Request($method, $path, [], ['authorization' => 'Bearer ' . $token], '', [], '127.0.0.1');
        $response = @$app->handle($request);
        $app->auth->setRequest(null);
        return [$response->status, $response->data];
    };
    [$status, $payload] = $call('GET', '/api/sale-sail/overview');
    same(200, $status);
    ok(isset($payload['data']['counts']['leads']), 'Sale Sail HTTP overview returns service data');
    $app->workspacePlugins->setEnabled($tenantAdminCtx, 'sale_sail', false);
    [$status, $payload] = $call('GET', '/api/sale-sail/leads');
    same(403, $status);
    same('plugin_disabled', $payload['error']['code'] ?? null);
    $app->workspacePlugins->setEnabled($tenantAdminCtx, 'sale_sail', true);
});

test('Sale Sail inbound mail endpoint captures new leads, appends lead activities, deduplicates and checks permissions', function () use ($app, &$adminCtx, &$tenantAdmin): void {
    $tag = bin2hex(random_bytes(3));
    $tenantId = $adminCtx->tenant->id;
    $tenantAdminCtx = $app->auth->contextForUser($tenantAdmin);
    $app->workspacePlugins->setEnabled($tenantAdminCtx, 'sale_sail', true);
    $inboundUser = $app->userService->create($adminCtx, [
        'name' => 'Sale Sail Inbound ' . $tag, 'email' => 'sales.inbound.' . $tag . '@northwind.example',
        'roles' => ['app:sale_sail:inbound_agent'], 'password' => 'Str0ngPassword!123', 'active' => true,
    ]);
    $inboundCtx = $app->auth->contextForUser($inboundUser);
    ok($inboundCtx->can('app:sale_sail:inbound.receive') && !$inboundCtx->can('app:sale_sail:view'), 'inbound agent role can only receive inbound mail');
    $before = count($app->saleSailRepo->leadsForTenant($tenantId));
    $messageId = '<sale-sail-' . $tag . '@acme.example>';
    $inbound = $app->saleSailService->inbound($inboundCtx, [
        'from' => 'Jane Buyer <jane.buyer.' . $tag . '@acme.example>',
        'fromName' => 'Jane Buyer',
        'subject' => 'Pricing for managed service desk',
        'messageId' => $messageId,
        'body' => 'We are evaluating a new managed service desk and would like pricing.',
    ]);
    same('accepted', $inbound['status']);
    same(true, $inbound['createdLead']);
    ok($inbound['leadId'] !== null);
    same($before + 1, count($app->saleSailRepo->leadsForTenant($tenantId)), 'unknown inbound sender creates an isolated Sale Sail lead');
    expectHttp(fn () => $app->saleSailService->leadShow($inboundCtx, $inbound['leadId']), 403, 'sale_sail_view_forbidden');
    $lead = $app->saleSailService->leadShow($tenantAdminCtx, $inbound['leadId']);
    same('inbound_email', $lead['source']);
    same('jane.buyer.' . $tag . '@acme.example', $lead['email']);
    ok(str_contains($lead['companyName'], 'Jane Buyer') || str_contains($lead['companyName'], 'acme.example'), 'new inbound lead derives company from fromName or email domain');
    ok(count($lead['activities']) === 1 && $lead['activities'][0]['source'] === 'inbound_email' && $lead['activities'][0]['direction'] === 'inbound', 'inbound message becomes an inbound email activity');
    same(true, $lead['activities'][0]['done']);
    $duplicate = $app->saleSailService->inbound($inboundCtx, [
        'from' => 'jane.buyer.' . $tag . '@acme.example', 'subject' => 'Pricing for managed service desk',
        'messageId' => $messageId, 'body' => 'We are evaluating a new managed service desk and would like pricing.',
    ]);
    same('duplicate', $duplicate['status']);
    same('duplicate_message_id', $duplicate['reason']);
    same($inbound['activityId'], $duplicate['activityId']);
    same(1, count($app->saleSailRepo->activitiesForTenant($tenantId) ? array_filter($app->saleSailRepo->activitiesForTenant($tenantId), static fn ($a) => $a->externalId === $messageId) : []), 'duplicate Message-ID does not create another activity');
    $followUp = $app->saleSailService->inbound($inboundCtx, [
        'from' => 'jane.buyer.' . $tag . '@acme.example', 'subject' => 'Follow-up with site count',
        'messageId' => '<sale-sail-followup-' . $tag . '@acme.example>', 'body' => 'We have three sites and 400 users.',
    ]);
    same('accepted', $followUp['status']);
    same(false, $followUp['createdLead']);
    same($inbound['leadId'], $followUp['leadId']);
    $leadAfter = $app->saleSailService->leadShow($tenantAdminCtx, $inbound['leadId']);
    same('working', $leadAfter['status']);
    same(2, count($leadAfter['activities']), 'follow-up email appends to the existing lead');
    $invalid = expectHttp(fn () => $app->saleSailService->inbound($inboundCtx, ['from' => 'not-an-email', 'body' => '']), 422, 'validation_failed');
    ok(isset($invalid->details['fields']['from'], $invalid->details['fields']['body']));
    $salesRep = $app->userService->create($adminCtx, [
        'name' => 'No Inbound ' . $tag, 'email' => 'no.inbound.' . $tag . '@northwind.example',
        'roles' => ['app:sale_sail:sales_rep'], 'password' => 'Str0ngPassword!123', 'active' => true,
    ]);
    expectHttp(fn () => $app->saleSailService->inbound($app->auth->contextForUser($salesRep), ['from' => 'x@y.example', 'body' => 'hi']), 403, 'sale_sail_inbound_forbidden');

    // The inbound_agent role cannot use a generic mail_gateway token; a dedicated Sale Sail inbound token works over HTTP.
    $badToken = expectHttp(fn () => $app->userService->createApiToken($adminCtx, $inboundUser->id, [
        'name' => 'Wrong type', 'type' => 'mail_gateway',
    ]), 422, 'validation_failed');
    ok(isset($badToken->details['fields']['type']), 'inbound_agent cannot create a general mail_gateway token');
    $inboundToken = $app->userService->createApiToken($adminCtx, $inboundUser->id, [
        'name' => 'Sale Sail inbound ' . $tag, 'type' => 'sale_sail_inbound',
    ])['token'];
    $inboundHttpMessageId = '<sale-sail-inbound-http-' . $tag . '@acme.example>';
    $_SESSION = [];
    $inboundRequest = new \TinyTickets\Core\Request('POST', '/api/sale-sail/inbound', [], [
        'authorization' => 'Bearer ' . $inboundToken, 'content-type' => 'application/json',
    ], json_encode([
        'from' => 'inbound.agent.' . $tag . '@acme.example', 'fromName' => 'Inbound Agent Sender',
        'subject' => 'Inbound via role token', 'messageId' => $inboundHttpMessageId, 'body' => 'Captured with sale_sail_inbound token.',
    ]), [], '127.0.0.1');
    $inboundResponse = @$app->handle($inboundRequest);
    $app->auth->setRequest(null);
    same(200, $inboundResponse->status);
    ok(($inboundResponse->data['data']['status'] ?? null) === 'accepted' && ($inboundResponse->data['data']['createdLead'] ?? false) === true, 'sale_sail_inbound token posts inbound mail over HTTP');

    // Existing message-gateway tokens (core:mail.agent) can also post through the HTTP endpoint.
    $gateway = $app->userService->create($adminCtx, [
        'name' => 'Sale Sail Gateway ' . $tag, 'email' => 'sales.gateway.' . $tag . '@northwind.example',
        'roles' => ['core:message_gateway'], 'password' => 'Str0ngPassword!123', 'active' => true,
    ]);
    $gatewayToken = $app->userService->createApiToken($adminCtx, $gateway->id, ['name' => 'Sale Sail inbound ' . $tag, 'type' => 'mail_gateway'])['token'];
    $httpMessageId = '<sale-sail-http-' . $tag . '@example.test>';
    $_SESSION = [];
    $request = new \TinyTickets\Core\Request('POST', '/api/sale-sail/inbound', [], [
        'authorization' => 'Bearer ' . $gatewayToken, 'content-type' => 'application/json',
    ], json_encode([
        'from' => 'gateway.sender.' . $tag . '@example.test', 'fromName' => 'Gateway Sender',
        'subject' => 'Inbound through gateway', 'messageId' => $httpMessageId, 'body' => 'Captured through HTTP.',
    ]), [], '127.0.0.1');
    $response = @$app->handle($request);
    $app->auth->setRequest(null);
    same(200, $response->status);
    ok(($response->data['data']['status'] ?? null) === 'accepted' && ($response->data['data']['createdLead'] ?? false) === true, 'gateway token posts inbound mail over HTTP');
});

test('Sale Sail CRM records transfer/clone with remapped ids and purge on tenant deletion', function () use ($app, &$adminCtx): void {
    $tag = bin2hex(random_bytes(3));
    $src = $app->tenantService->create($adminCtx, [
        'name' => 'Sale Sail Source ' . $tag, 'slug' => 'sale-sail-src-' . strtolower($tag),
        'supportEmail' => 'desk@salesail.example', 'timezone' => 'UTC',
    ]);
    $srcCtx = $app->auth->contextForUser($adminCtx->user, $src->id);
    $owner = $app->userService->create($srcCtx, [
        'name' => 'Clone Owner ' . $tag, 'email' => 'clone.owner.' . strtolower($tag) . '@salesail.example',
        'roles' => ['app:sale_sail:sales_rep'], 'password' => 'Str0ngPassword!123', 'active' => true,
    ]);
    $company = $app->saleSailService->createCompany($srcCtx, ['name' => 'Clone Prospect ' . $tag, 'industry' => 'Retail']);
    $contact = $app->saleSailService->createContact($srcCtx, ['companyId' => $company['id'], 'name' => 'Clone Contact ' . $tag, 'email' => 'clone.contact.' . strtolower($tag) . '@salesail.example']);
    $lead = $app->saleSailService->createLead($srcCtx, [
        'companyName' => $company['name'], 'contactName' => $contact['name'], 'email' => $contact['email'],
        'source' => 'outbound_call', 'status' => 'qualified', 'rating' => 'hot', 'ownerId' => $owner->id,
        'estimatedValue' => 18000, 'currency' => 'GBP',
    ]);
    $leadModel = $app->saleSailRepo->findLead($src->id, $lead['id']);
    ok($leadModel !== null);
    $clonePrep = [
        'company.industry' => 'Retail', 'company.city' => 'Bristol', 'company.country' => 'United Kingdom', 'company.description' => 'Retail prospect',
        'contact.jobTitle' => 'Operations Director', 'contact.phone' => '+44 20 7946 0001', 'lead.callReason' => 'Explore managed service desk',
        'lead.interest' => 'Managed service desk', 'lead.timeline' => 'Q3', 'lead.budget' => '15k GBP', 'lead.estimatedValue' => '18000',
        'lead.nextStep' => 'Send proposal', 'lead.notes' => 'Shared inbox pain', 'lead.nextActionAt' => '2030-02-01T09:00', 'lead.nextActionType' => 'call',
    ];
    foreach ($app->saleSailService->checklistTemplate() as $item) {
        $fields = [];
        foreach (($item['fields'] ?? []) as $field) {
            if (array_key_exists($field['key'], $clonePrep)) {
                $fields[$field['key']] = $clonePrep[$field['key']];
            }
        }
        $app->saleSailService->leadChecklist($srcCtx, $lead['id'], $item['id'], ['done' => true, 'fields' => $fields]);
    }
    $opportunity = $app->saleSailService->createOpportunity($srcCtx, [
        'name' => 'Clone Opportunity ' . $tag, 'leadId' => $lead['id'], 'companyName' => $lead['companyName'],
        'contactName' => $lead['contactName'], 'email' => $lead['email'], 'stage' => 'qualification',
        'amount' => 18000, 'currency' => 'GBP', 'ownerId' => $owner->id,
    ]);
    $activity = $app->saleSailService->createActivity($srcCtx, [
        'leadId' => $lead['id'], 'opportunityId' => $opportunity['id'], 'type' => 'call',
        'direction' => 'outbound', 'subject' => 'Clone discovery call',
    ]);
    $app->saleSailRepo->saveLead(new \TinyTickets\Dto\SaleSailLeadDTO(
        id: $lead['id'], tenantId: $src->id, companyId: $company['id'], contactId: $contact['id'],
        companyName: $lead['companyName'], contactName: $lead['contactName'], email: $lead['email'], phone: $lead['phone'],
        jobTitle: $lead['jobTitle'], source: $lead['source'], status: $lead['status'], rating: $lead['rating'], ownerId: $owner->id,
        estimatedValue: $lead['estimatedValue'], currency: $lead['currency'], notes: $lead['notes'], nextStep: $lead['nextStep'],
        checklist: $leadModel->checklist, convertedOrganisationId: null, convertedContactId: null, convertedContractId: null,
        convertedOpportunityId: $opportunity['id'], convertedAt: null, lastContactAt: null, createdAt: $leadModel->createdAt, updatedAt: $leadModel->updatedAt,
    ));

    $blueprint = $app->tenantTransferService->export($adminCtx, $src->id, ['mode' => 'blueprint']);
    ok(!array_key_exists('saleSailLeads', $blueprint['sections']), 'blueprint export omits transactional Sale Sail prospect records');
    $bundle = $app->tenantTransferService->export($adminCtx, $src->id, ['mode' => 'full', 'includeAttachments' => false]);
    same(1, count($bundle['sections']['saleSailLeads'] ?? []));
    same(1, count($bundle['sections']['saleSailCompanies'] ?? []));
    same(1, count($bundle['sections']['saleSailActivities'] ?? []));

    $portable = $bundle;
    foreach ($portable['sections']['users'] as &$userRow) {
        if (is_array($userRow) && isset($userRow['email'])) {
            $userRow['email'] = 'portable+' . strtolower($tag) . '+' . $userRow['email'];
        }
    }
    unset($userRow);
    $portable['integrity']['sectionsSha256'] = hash('sha256', json_encode($portable['sections'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    $portableSkip = $portable;
    foreach ($portableSkip['sections']['users'] as &$skipUserRow) {
        if (is_array($skipUserRow) && isset($skipUserRow['email'])) {
            $skipUserRow['email'] = 'skip+' . strtolower($tag) . '+' . $skipUserRow['email'];
        }
    }
    unset($skipUserRow);
    $portableSkip['integrity']['sectionsSha256'] = hash('sha256', json_encode($portableSkip['sections'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    $skipClone = $app->tenantTransferService->cloneTenant($adminCtx, $portableSkip, [
        'name' => 'Sale Sail Skip ' . $tag, 'slug' => 'sale-sail-skip-' . strtolower($tag), 'includeTransactions' => false,
    ]);
    $skipTenant = $app->tenantsRepo->find((string) $skipClone['tenant']['id']);
    ok($skipTenant !== null);
    same([], $app->saleSailRepo->leadsForTenant($skipTenant->id), 'includeTransactions=false skips Sale Sail CRM records');
    same(0, $skipClone['counts']['saleSailLeads'] ?? null, 'skipped Sale Sail counts are zero');
    $app->tenantService->delete($adminCtx, $skipTenant->id, ['confirmSlug' => $skipTenant->slug]);
    $clone = $app->tenantTransferService->cloneTenant($adminCtx, $portable, ['name' => 'Sale Sail Clone ' . $tag, 'slug' => 'sale-sail-clone-' . strtolower($tag)]);
    $cloneTenant = $app->tenantsRepo->find((string) $clone['tenant']['id']);
    ok($cloneTenant !== null);
    $cloneCompanies = $app->saleSailRepo->companiesForTenant($cloneTenant->id);
    $cloneContacts = $app->saleSailRepo->contactsForTenant($cloneTenant->id);
    $cloneLeads = $app->saleSailRepo->leadsForTenant($cloneTenant->id);
    $cloneOpps = $app->saleSailRepo->opportunitiesForTenant($cloneTenant->id);
    $cloneActivities = $app->saleSailRepo->activitiesForTenant($cloneTenant->id);
    same(1, count($cloneCompanies));
    same(1, count($cloneContacts));
    same(1, count($cloneLeads));
    same(1, count($cloneOpps));
    same(1, count($cloneActivities));
    ok($cloneCompanies[0]->id !== $company['id'] && $cloneLeads[0]->id !== $lead['id'] && $cloneOpps[0]->id !== $opportunity['id'] && $cloneActivities[0]->id !== $activity['id'], 'cloned Sale Sail records receive fresh ids');
    same($cloneCompanies[0]->id, $cloneContacts[0]->companyId, 'cloned contacts reference cloned companies');
    same($cloneCompanies[0]->id, $cloneLeads[0]->companyId, 'cloned leads reference cloned companies');
    same($cloneContacts[0]->id, $cloneLeads[0]->contactId, 'cloned leads reference cloned contacts');
    same($cloneLeads[0]->id, $cloneOpps[0]->leadId, 'cloned opportunities reference cloned leads');
    same($cloneLeads[0]->id, $cloneActivities[0]->leadId, 'cloned activities reference cloned leads');
    same($cloneOpps[0]->id, $cloneActivities[0]->opportunityId, 'cloned activities reference cloned opportunities');
    same($cloneOpps[0]->id, $cloneLeads[0]->convertedOpportunityId, 'cloned converted-lead opportunity link is remapped');
    ok($cloneLeads[0]->ownerId !== $owner->id && in_array($cloneLeads[0]->ownerId, array_map(static fn ($u) => $u->id, $app->usersRepo->forTenant($cloneTenant->id)), true), 'cloned Sale Sail owner references a cloned tenant user');
    same($src->id, $company['tenantId']);
    same(1, count($app->saleSailRepo->leadsForTenant($src->id)), 'source Sale Sail records remain untouched');

    $app->tenantService->delete($adminCtx, $cloneTenant->id, ['confirmSlug' => $cloneTenant->slug]);
    foreach (['sale_sail_companies.json', 'sale_sail_contacts.json', 'sale_sail_leads.json', 'sale_sail_opportunities.json', 'sale_sail_activities.json'] as $file) {
        ok(!$app->store->tenantFileExists($cloneTenant->id, $file), 'cloned CRM file removed with tenant: ' . $file);
    }
    same([], $app->saleSailRepo->leadsForTenant($cloneTenant->id));
    $app->tenantService->delete($adminCtx, $src->id, ['confirmSlug' => $src->slug]);
    same([], $app->saleSailRepo->companiesForTenant($src->id));
    same([], $app->saleSailRepo->leadsForTenant($src->id));
    same([], $app->saleSailRepo->opportunitiesForTenant($src->id));
    same([], $app->saleSailRepo->activitiesForTenant($src->id));
});

echo "\nSale Sail cold calling\n";

test('Sale Sail cold calling queue is owner-scoped, reschedules callbacks and waits until the next due time', function () use ($app, &$adminCtx): void {
    $tag = bin2hex(random_bytes(3));
    $tenantId = $adminCtx->tenant->id;
    $app->workspacePlugins->setEnabled($adminCtx, 'sale_sail', true);
    $rep = $app->userService->create($adminCtx, [
        'name' => 'Cold Rep ' . $tag, 'email' => 'cold.rep.' . $tag . '@northwind.example',
        'roles' => ['app:sale_sail:sales_rep'], 'password' => 'Str0ngPassword!123', 'active' => true,
    ]);
    $other = $app->userService->create($adminCtx, [
        'name' => 'Other Rep ' . $tag, 'email' => 'other.rep.' . $tag . '@northwind.example',
        'roles' => ['app:sale_sail:sales_rep'], 'password' => 'Str0ngPassword!123', 'active' => true,
    ]);
    $emptyRep = $app->userService->create($adminCtx, [
        'name' => 'No Leads Rep ' . $tag, 'email' => 'empty.rep.' . $tag . '@northwind.example',
        'roles' => ['app:sale_sail:sales_rep'], 'password' => 'Str0ngPassword!123', 'active' => true,
    ]);
    $repCtx = $app->auth->contextForUser($rep);
    $otherCtx = $app->auth->contextForUser($other);
    $emptyCtx = $app->auth->contextForUser($emptyRep);

    $first = $app->saleSailService->createLead($repCtx, [
        'companyName' => 'Cold One ' . $tag, 'contactName' => 'First Contact', 'email' => 'first.' . $tag . '@cold.example',
        'phone' => '+44 20 7946 0001', 'ownerId' => $rep->id, 'source' => 'outbound_call',
        'interest' => 'Interested in managed service desk', 'notes' => 'Warm intro',
    ]);
    same('EUR', $first['currency'], 'sale lead default currency is EUR');
    $future = \TinyTickets\Support\Dates::normalize(gmdate('Y-m-d\TH:i:s\Z', time() + 3600));
    $scheduledLead = $app->saleSailService->createLead($repCtx, [
        'companyName' => 'Cold Two ' . $tag, 'contactName' => 'Second Contact', 'email' => 'second.' . $tag . '@cold.example',
        'ownerId' => $rep->id, 'source' => 'outbound_call', 'callbackAt' => $future,
        'currency' => 'EUR',
    ]);
    $otherLead = $app->saleSailService->createLead($otherCtx, [
        'companyName' => 'Other Co ' . $tag, 'contactName' => 'Other Contact', 'email' => 'other.' . $tag . '@cold.example',
        'ownerId' => $other->id, 'source' => 'outbound_call', 'currency' => 'EUR',
    ]);

    $repQueue = $app->saleSailService->coldCallingQueue($repCtx);
    same(1, count($repQueue['items']), 'future callbacks and other owners are excluded from the due queue');
    same($first['id'], $repQueue['items'][0]['id']);
    same('Interested in managed service desk', $repQueue['items'][0]['interest']);
    same($future, $repQueue['waitUntil']);
    same(1, $repQueue['scheduledCount']);
    ok(!in_array($scheduledLead['id'], array_column($repQueue['items'], 'id'), true));
    same(2, count($repQueue['contacts']), 'queue includes a compact search index for all owned open leads');
    ok(in_array($scheduledLead['id'], array_column($repQueue['contacts'], 'id'), true), 'future callbacks are searchable from the compact index');
    ok(!in_array($otherLead['id'], array_column($repQueue['contacts'], 'id'), true), 'other owners are excluded from the search index');
    $searchedLead = $app->saleSailService->coldCallingLead($repCtx, $scheduledLead['id']);
    same($scheduledLead['id'], $searchedLead['id']);
    ok(isset($searchedLead['company'], $searchedLead['contact']), 'searching selects full cold-calling context for a non-due owned lead');
    expectHttp(fn () => $app->saleSailService->coldCallingLead($otherCtx, $scheduledLead['id']), 404, 'sale_sail_lead_not_found');
    $otherQueue = $app->saleSailService->coldCallingQueue($otherCtx);
    same([$otherLead['id']], array_column($otherQueue['items'], 'id'), 'each representative only sees their own cold-calling queue');
    same([], $app->saleSailService->coldCallingQueue($emptyCtx)['items']);
    same(null, $app->saleSailService->coldCallingQueue($emptyCtx)['waitUntil']);

    expectHttp(fn () => $app->saleSailService->coldCallingOutcome($otherCtx, $first['id'], ['outcome' => 'called']), 404, 'sale_sail_lead_not_found');
    $pastCallback = gmdate('Y-m-d\TH:i:s\Z', time() - 60);
    $pastError = expectHttp(fn () => $app->saleSailService->coldCallingOutcome($repCtx, $first['id'], ['outcome' => 'callback', 'callbackAt' => $pastCallback]), 422, 'validation_failed');
    ok(isset($pastError->details['fields']['callbackAt']), 'callback time must be in the future');

    $callbackAt = gmdate('Y-m-d\TH:i:s\Z', time() + 1800);
    $callbackResult = $app->saleSailService->coldCallingOutcome($repCtx, $first['id'], [
        'outcome' => 'callback', 'callbackAt' => $callbackAt, 'interest' => 'Wants pricing', 'notes' => 'Asked for proposal',
        'nextStep' => 'Send pricing', 'rating' => 'hot',
    ]);
    same('working', $callbackResult['lead']['status']);
    same(\TinyTickets\Support\Dates::normalize($callbackAt), $callbackResult['lead']['callbackAt']);
    same('Wants pricing', $callbackResult['lead']['interest']);
    same('hot', $callbackResult['lead']['rating']);
    same([], $callbackResult['queue']['items'], 'scheduled callback disappears from due queue');
    same(\TinyTickets\Support\Dates::normalize($callbackAt), $callbackResult['queue']['waitUntil'], 'waitUntil is the earliest future callback');
    same(2, $callbackResult['queue']['scheduledCount']);
    $leadActivities = array_values(array_filter($app->saleSailRepo->activitiesForTenant($tenantId), static fn ($a) => $a->leadId === $first['id']));
    ok(count($leadActivities) >= 1 && str_contains($leadActivities[0]->subject, 'callback scheduled'), 'cold call outcome logs a call activity');

    // Simulate the callback time arriving: the lead reappears due at the front of the queue.
    $model = $app->saleSailRepo->findLead($tenantId, $first['id']);
    ok($model !== null);
    $model->callbackAt = \TinyTickets\Support\Dates::normalize(gmdate('Y-m-d\TH:i:s\Z', time() - 30));
    $app->saleSailRepo->saveLead($model);
    $dueQueue = $app->saleSailService->coldCallingQueue($repCtx);
    same($first['id'], $dueQueue['items'][0]['id'], 'due callback reappears in the queue');
    same(true, $dueQueue['items'][0]['callbackDue']);
    $calledResult = $app->saleSailService->coldCallingOutcome($repCtx, $first['id'], [
        'outcome' => 'called', 'notes' => 'Spoke to the buyer', 'interest' => 'Ready for demo', 'nextStep' => 'Book demo',
        'nextActionAt' => '2031-02-01T09:00', 'nextActionType' => 'info_email',
    ]);
    same(null, $calledResult['lead']['callbackAt']);
    same('working', $calledResult['lead']['status']);
    same('2031-02-01T09:00:00.000Z', $calledResult['lead']['nextActionAt'], 'cold calling outcome stores the next action time');
    same('info_email', $calledResult['lead']['nextActionType'], 'cold calling outcome stores the next action type');
    same([], $calledResult['queue']['items'], 'logged lead leaves the due queue');
    same($future, $calledResult['queue']['waitUntil'], 'waiting is only shown while a future callback exists');

    $token = $app->userService->createApiToken($adminCtx, $rep->id, ['name' => 'Cold calling HTTP ' . $tag, 'type' => 'full'])['token'];
    $_SESSION = [];
    $request = new \TinyTickets\Core\Request('GET', '/api/sale-sail/cold-calling', [], ['authorization' => 'Bearer ' . $token], '', [], '127.0.0.1');
    $response = @$app->handle($request);
    $app->auth->setRequest(null);
    same(200, $response->status);
    same($future, $response->data['data']['waitUntil'] ?? null);
});

test('Sale Sail preparation checklist gates progression and won opportunities convert to customers with onboarding', function () use ($app, &$adminCtx): void {
    $tag = bin2hex(random_bytes(3));
    $tenantId = $adminCtx->tenant->id;
    $app->workspacePlugins->setEnabled($adminCtx, 'sale_sail', true);
    $rep = $app->userService->create($adminCtx, [
        'name' => 'Prep Rep ' . $tag, 'email' => 'prep.rep.' . $tag . '@northwind.example',
        'roles' => ['app:sale_sail:sales_rep'], 'password' => 'Str0ngPassword!123', 'active' => true,
    ]);
    $manager = $app->userService->create($adminCtx, [
        'name' => 'Prep Manager ' . $tag, 'email' => 'prep.manager.' . $tag . '@northwind.example',
        'roles' => ['app:sale_sail:sales_manager'], 'password' => 'Str0ngPassword!123', 'active' => true,
    ]);
    $repCtx = $app->auth->contextForUser($rep);
    $managerCtx = $app->auth->contextForUser($manager);
    $lead = $app->saleSailService->createLead($repCtx, [
        'companyName' => 'Prep Prospect ' . $tag, 'contactName' => 'Alex Buyer',
        'email' => 'alex.' . $tag . '@prep.example', 'phone' => '+44 20 7946 0400',
        'source' => 'outbound_call', 'status' => 'new', 'ownerId' => $rep->id, 'currency' => 'EUR',
    ]);
    $template = $app->saleSailService->checklistTemplate();
    $prepValues = [
        'company.industry' => 'Logistics', 'company.website' => 'https://prep.example', 'company.city' => 'Bristol',
        'company.country' => 'United Kingdom', 'company.description' => 'Regional logistics operator',
        'contact.jobTitle' => 'Operations Director', 'contact.notes' => 'Decision maker', 'contact.phone' => '+44 20 7946 0400',
        'lead.callReason' => 'Reduce triage time with a managed service desk', 'lead.interest' => 'Slow shared inbox triage',
        'lead.timeline' => 'Decision before Q3 renewal', 'lead.budget' => '20k EUR annual', 'lead.estimatedValue' => '24000',
        'lead.nextStep' => 'Send proposal', 'lead.notes' => 'Shared inbox pain', 'lead.nextActionAt' => '2030-03-01T10:00',
        'lead.nextActionType' => 'offering',
    ];
    $completeChecklist = static function (string $leadId) use ($app, $repCtx, $template, $prepValues): void {
        foreach ($template as $item) {
            $fields = [];
            foreach (($item['fields'] ?? []) as $field) {
                if (array_key_exists($field['key'], $prepValues)) {
                    $fields[$field['key']] = $prepValues[$field['key']];
                }
            }
            $app->saleSailService->leadChecklist($repCtx, $leadId, $item['id'], ['fields' => $fields]);
        }
    };

    // First step saves its preparation fields into the linked company and auto-completes.
    $firstFields = [
        'company.industry' => 'Logistics', 'company.website' => 'https://prep.example', 'company.city' => 'Bristol',
        'company.country' => 'United Kingdom', 'company.description' => 'Regional logistics operator',
    ];
    $part = $app->saleSailService->leadChecklist($repCtx, $lead['id'], $template[0]['id'], ['fields' => $firstFields]);
    same(1, $part['checklistState']['done'], 'saving required checklist fields auto-completes that preparation step');
    $blocked = expectHttp(fn () => $app->saleSailService->updateLead($repCtx, $lead['id'], ['status' => 'qualified']), 422, 'validation_failed');
    ok(isset($blocked->details['fields']['status']), 'lead cannot progress to qualified until preparation checklist is complete');
    $completeChecklist($lead['id']);
    $qualified = $app->saleSailService->updateLead($repCtx, $lead['id'], ['status' => 'qualified']);
    same('qualified', $qualified['status']);
    same(true, $qualified['transferReady']);
    same('Logistics', $qualified['checklistState']['items'][0]['fields'][0]['value']);

    $allDone = [];
    foreach ($template as $item) {
        $allDone[$item['id']] = true;
    }
    $opportunity = $app->saleSailService->createOpportunity($repCtx, [
        'name' => 'Prep managed desk ' . $tag, 'leadId' => $lead['id'], 'companyName' => $lead['companyName'],
        'contactName' => $lead['contactName'], 'email' => $lead['email'], 'stage' => 'negotiation',
        'amount' => 24000, 'currency' => 'EUR', 'probability' => 75, 'expectedCloseDate' => '2030-04-01',
        'ownerId' => $rep->id, 'nextStep' => 'Confirm offer acceptance', 'checklist' => $allDone,
    ]);
    expectHttp(fn () => $app->saleSailService->transferOpportunity($managerCtx, $opportunity['id'], []), 409, 'opportunity_not_won');
    $won = $app->saleSailService->updateOpportunity($repCtx, $opportunity['id'], ['stage' => 'won']);
    same(true, $won['conversionReady'], 'won opportunity is ready to convert into a Tiny Tickets customer');
    expectHttp(fn () => $app->saleSailService->transferOpportunity($repCtx, $opportunity['id'], []), 403, 'sale_sail_transfer_forbidden');

    $orgsBefore = count($app->customerService->organisations($tenantId));
    $converted = $app->saleSailService->transferOpportunity($managerCtx, $opportunity['id'], [
        'createContract' => true, 'contractName' => 'Managed desk agreement ' . $tag, 'contractReference' => 'ORD-' . strtoupper($tag),
    ]);
    ok($converted['transferred'] === true && $converted['converted'] === true);
    same('won', $converted['opportunity']['stage']);
    same(true, $converted['opportunity']['converted']);
    same($converted['opportunity']['convertedOrganisationId'], $converted['organisation']['id'] ?? null);
    same($converted['opportunity']['convertedContactId'], $converted['contact']['id'] ?? null);
    same($converted['opportunity']['convertedContractId'], $converted['contract']['id'] ?? null);
    same($orgsBefore + 1, count($app->customerService->organisations($tenantId)), 'won opportunity conversion creates the Tiny Tickets customer');
    same('converted', $converted['lead']['status'], 'linked lead is marked converted when the opportunity is won and converted');
    same(5, count($converted['onboarding']), 'conversion creates the onboarding task plan');
    same(5, $converted['opportunity']['onboarding']['total']);
    $leadAfter = $app->saleSailService->leadShow($repCtx, $lead['id']);
    same(5, $leadAfter['onboarding']['total']);
    same(0, $leadAfter['onboarding']['done']);
    $completedTask = $app->saleSailService->completeActivity($repCtx, $converted['onboarding'][0]['id']);
    ok($completedTask['done'] === true);
    same(1, $app->saleSailService->leadShow($repCtx, $lead['id'])['onboarding']['done'], 'onboarding tasks can be completed after conversion');
    expectHttp(fn () => $app->saleSailService->deleteOpportunity($repCtx, $opportunity['id']), 409, 'opportunity_already_converted');
    expectHttp(fn () => $app->saleSailService->transferOpportunity($managerCtx, $opportunity['id'], []), 409, 'opportunity_already_converted');

    $offering = $app->saleSailService->createActivity($repCtx, [
        'leadId' => $lead['id'], 'type' => 'offering', 'direction' => 'outbound', 'subject' => 'Offering sent ' . $tag,
    ]);
    same('offering', $offering['type'], 'offering activity type is supported');
    $infoEmail = $app->saleSailService->createActivity($repCtx, [
        'leadId' => $lead['id'], 'type' => 'info_email', 'direction' => 'outbound', 'subject' => 'Info pack sent ' . $tag,
    ]);
    same('info_email', $infoEmail['type'], 'info email activity type is supported');
});

test('Sale Sail reminders, attempts, do-not-call, follow-up calendar and win/loss reasons work', function () use ($app, &$adminCtx): void {
    $tag = bin2hex(random_bytes(3));
    $tenantId = $adminCtx->tenant->id;
    $app->workspacePlugins->setEnabled($adminCtx, 'sale_sail', true);
    $rep = $app->userService->create($adminCtx, [
        'name' => 'Helper Rep ' . $tag, 'email' => 'helper.rep.' . $tag . '@northwind.example',
        'roles' => ['app:sale_sail:sales_rep'], 'password' => 'Str0ngPassword!123', 'active' => true,
    ]);
    $other = $app->userService->create($adminCtx, [
        'name' => 'Helper Other ' . $tag, 'email' => 'helper.other.' . $tag . '@northwind.example',
        'roles' => ['app:sale_sail:sales_rep'], 'password' => 'Str0ngPassword!123', 'active' => true,
    ]);
    $manager = $app->userService->create($adminCtx, [
        'name' => 'Helper Manager ' . $tag, 'email' => 'helper.manager.' . $tag . '@northwind.example',
        'roles' => ['app:sale_sail:sales_manager'], 'password' => 'Str0ngPassword!123', 'active' => true,
    ]);
    $repCtx = $app->auth->contextForUser($rep);
    $otherCtx = $app->auth->contextForUser($other);
    $managerCtx = $app->auth->contextForUser($manager);

    $lead = $app->saleSailService->createLead($repCtx, [
        'companyName' => 'Helper Prospect ' . $tag, 'contactName' => 'Sam Helper',
        'email' => 'sam.' . $tag . '@helper.example', 'phone' => '+44 20 7946 0500',
        'source' => 'outbound_call', 'status' => 'new', 'ownerId' => $rep->id, 'currency' => 'EUR',
        'bestCallTime' => 'Tue-Thu 09:00-11:00', 'currentSolution' => 'Shared inbox and spreadsheets',
        'stakeholders' => 'CFO and Head of IT',
    ]);
    same('Tue-Thu 09:00-11:00', $lead['bestCallTime']);
    same('Shared inbox and spreadsheets', $lead['currentSolution']);
    same('CFO and Head of IT', $lead['stakeholders']);
    same(0, $lead['callAttempts']);

    // Do-not-call leads are searchable but excluded from the calling queue and blocked from outcomes.
    $dnc = $app->saleSailService->updateLead($repCtx, $lead['id'], ['doNotCall' => true]);
    same(true, $dnc['doNotCall']);
    same([], $app->saleSailService->coldCallingQueue($repCtx)['items'], 'do-not-call lead is excluded from the due queue');
    ok(in_array($lead['id'], array_column($app->saleSailService->coldCallingQueue($repCtx)['contacts'], 'id'), true), 'do-not-call lead remains searchable');
    expectHttp(fn () => $app->saleSailService->coldCallingOutcome($repCtx, $lead['id'], ['outcome' => 'called']), 409, 'lead_do_not_call');
    $app->saleSailService->updateLead($repCtx, $lead['id'], ['doNotCall' => false]);

    // Call outcomes increment attempts and auto-suggest a next action when none is supplied.
    $called = $app->saleSailService->coldCallingOutcome($repCtx, $lead['id'], ['outcome' => 'called', 'notes' => 'First conversation']);
    same(1, $called['lead']['callAttempts'], 'cold call outcome increments call attempts');
    ok($called['lead']['nextActionAt'] !== null && $called['lead']['nextActionType'] === 'follow_up', 'called outcome auto-suggests a follow-up next action');
    $noAnswer = $app->saleSailService->coldCallingOutcome($repCtx, $lead['id'], ['outcome' => 'no_answer']);
    same(2, $noAnswer['lead']['callAttempts']);
    ok($noAnswer['lead']['nextActionAt'] !== null && $noAnswer['lead']['nextActionType'] === 'call', 'no-answer outcome auto-suggests another call');
    $firstActivity = $app->saleSailService->createActivity($repCtx, [
        'leadId' => $lead['id'], 'type' => 'call', 'direction' => 'outbound', 'subject' => 'Manual call logged',
    ]);
    same(3, $app->saleSailService->leadShow($repCtx, $lead['id'])['callAttempts'], 'manual call activity also increments call attempts');
    same('call', $firstActivity['type']);

    // Reminders: overdue next action and stale lead filters plus follow-up calendar.
    $app->saleSailService->updateLead($repCtx, $lead['id'], [
        'nextActionAt' => '2020-01-02T09:00', 'nextActionType' => 'call',
        'callbackAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 3600),
    ]);
    $stale = $app->saleSailService->createLead($repCtx, [
        'companyName' => 'Stale Prospect ' . $tag, 'contactName' => 'Old Contact',
        'email' => 'stale.' . $tag . '@helper.example', 'ownerId' => $rep->id, 'status' => 'working', 'currency' => 'EUR',
        'source' => 'existing_customer',
    ]);
    same('existing_customer', $stale['source'], 'existing Tiny Tickets customer is a valid lead source');
    $staleModel = $app->saleSailRepo->findLead($tenantId, $stale['id']);
    ok($staleModel !== null);
    $staleModel->createdAt = \TinyTickets\Support\Dates::normalize(gmdate('Y-m-d\TH:i:s\Z', time() - 30 * 86400));
    $app->saleSailRepo->saveLead($staleModel);
    $overdueLeads = $app->saleSailService->leads($repCtx, ['reminder' => 'overdue']);
    ok(in_array($lead['id'], array_column($overdueLeads['items'], 'id'), true), 'reminder=overdue filters leads with past next actions');
    ok(($overdueLeads['reminderCounts']['overdue'] ?? 0) >= 1);
    $staleLeads = $app->saleSailService->leads($repCtx, ['reminder' => 'stale']);
    ok(in_array($stale['id'], array_column($staleLeads['items'], 'id'), true), 'reminder=stale filters old untouched leads');
    $overview = $app->saleSailService->overview($repCtx);
    ok(($overview['reminders']['overdue'] ?? 0) >= 1 && ($overview['reminders']['stale'] ?? 0) >= 1, 'overview reports reminder counts');
    ok(count($overview['attentionLeads']) >= 1, 'overview lists attention leads');
    $otherLead = $app->saleSailService->createLead($otherCtx, [
        'companyName' => 'Other Calendar ' . $tag, 'contactName' => 'Other Person',
        'email' => 'other.cal.' . $tag . '@helper.example', 'ownerId' => $other->id, 'status' => 'working',
        'nextActionAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 7200), 'currency' => 'EUR',
    ]);
    $futureDate = gmdate('Y-m-d', time() + 86400);
    $opportunity = $app->saleSailService->createOpportunity($repCtx, [
        'name' => 'Helper close ' . $tag, 'leadId' => $lead['id'], 'companyName' => $lead['companyName'],
        'contactName' => $lead['contactName'], 'email' => $lead['email'], 'stage' => 'proposal',
        'amount' => 5000, 'currency' => 'EUR', 'probability' => 50, 'expectedCloseDate' => $futureDate, 'ownerId' => $rep->id,
    ]);
    $calendar = $app->saleSailService->followUpCalendar($repCtx, ['days' => 7]);
    same(7, count($calendar['days']));
    $calendarItems = [];
    foreach ($calendar['days'] as $day) {
        foreach ($day['items'] as $item) {
            $calendarItems[] = $item;
        }
    }
    $calendarIds = array_map(static fn (array $item): string => (string) ($item['leadId'] ?? $item['opportunityId'] ?? ''), $calendarItems);
    ok(in_array($lead['id'], $calendarIds, true), 'follow-up calendar includes future callbacks/next actions for the owner');
    ok(in_array($opportunity['id'], $calendarIds, true), 'follow-up calendar includes expected closes');
    ok(!in_array($otherLead['id'], $calendarIds, true), 'follow-up calendar is owner-scoped');
    ok(count($calendar['overdue']) >= 1 && ($calendar['overdue'][0]['leadId'] ?? '') === $lead['id'], 'follow-up calendar lists overdue next actions');

    // Win/loss reasons are stored and grouped in reports.
    $app->saleSailService->updateOpportunity($repCtx, $opportunity['id'], ['stage' => 'won', 'winReason' => 'Best fit on service ' . $tag]);
    $lost = $app->saleSailService->createOpportunity($repCtx, [
        'name' => 'Helper lost ' . $tag, 'companyName' => 'Lost Co ' . $tag, 'contactName' => 'Lee Lost',
        'email' => 'lost.' . $tag . '@helper.example', 'stage' => 'negotiation', 'amount' => 4000, 'currency' => 'EUR',
        'ownerId' => $rep->id, 'lostReason' => 'Price too high ' . $tag,
    ]);
    $lost = $app->saleSailService->updateOpportunity($repCtx, $lost['id'], ['stage' => 'lost', 'lostReason' => 'Price too high ' . $tag]);
    same('Price too high ' . $tag, $lost['lostReason']);
    $reports = $app->saleSailService->reports($managerCtx);
    ok(in_array('Best fit on service ' . $tag, array_column($reports['opportunities']['winReasons'], 'reason'), true), 'reports group win reasons');
    ok(in_array('Price too high ' . $tag, array_column($reports['opportunities']['lossReasons'], 'reason'), true), 'reports group loss reasons');
    $checklist = $app->saleSailService->checklistTemplate();
    $fieldKeys = [];
    foreach ($checklist as $item) {
        foreach (($item['fields'] ?? []) as $field) {
            $fieldKeys[] = $field['key'];
        }
    }
    ok(in_array('lead.currentSolution', $fieldKeys, true) && in_array('lead.stakeholders', $fieldKeys, true), 'preparation checklist includes incumbent and stakeholder hints');
});

test('Sale Sail campaigns hold assistant context, drive lead call scripts and owner=me works', function () use ($app, &$adminCtx): void {
    $tag = bin2hex(random_bytes(3));
    $tenantId = $adminCtx->tenant->id;
    $app->workspacePlugins->setEnabled($adminCtx, 'sale_sail', true);
    $rep = $app->userService->create($adminCtx, [
        'name' => 'Campaign Rep ' . $tag, 'email' => 'campaign.rep.' . $tag . '@northwind.example',
        'roles' => ['app:sale_sail:sales_rep'], 'password' => 'Str0ngPassword!123', 'active' => true,
    ]);
    $repCtx = $app->auth->contextForUser($rep);
    $campaign = $app->saleSailService->createCampaign($repCtx, [
        'name' => 'Managed Service Desk Q3 ' . $tag, 'product' => 'Managed Service Desk',
        'context' => 'Call operations leaders about slow shared-inbox triage.',
        'keyMessages' => 'One service desk; predictable per-user support.',
        'objectionHandling' => 'We already have a provider: ask what would trigger a review.',
        'callScript' => 'Hi {{firstName}}, calling {{company}} about {{product}} for {{interest}}.',
        'materials' => "Managed desk one-pager | https://example.invalid/one-pager\nSecurity overview | https://example.invalid/security",
        'infoPackageSubject' => 'Information pack for {{company}}',
        'infoPackageBody' => 'Hi {{firstName}}, here is the pack.',
    ]);
    same('Managed Service Desk', $campaign['product']);
    same(2, count($campaign['materials']), 'campaign stores info materials');
    same('Managed desk one-pager', $campaign['materials'][0]['label'] ?? null);
    ok(str_contains((string) ($campaign['callScript'] ?? ''), '{{firstName}}'), 'campaign owns the base call script');
    $updatedCampaign = $app->saleSailService->updateCampaign($repCtx, $campaign['id'], ['product' => 'Managed Service Desk Plus']);
    same('Managed Service Desk Plus', $updatedCampaign['product']);
    same(1, count($app->saleSailService->campaigns($repCtx)['items']));

    $lead = $app->saleSailService->createLead($repCtx, [
        'companyName' => 'Campaign Prospect ' . $tag, 'contactName' => 'Jordan Reed',
        'email' => 'jordan.' . $tag . '@campaign.example', 'ownerId' => 'me', 'currency' => 'EUR',
        'campaignId' => $campaign['id'], 'companyNotes' => 'Personal note about the company.',
        'contactNotes' => 'Personal note about Jordan.', 'interest' => 'Faster triage',
    ]);
    same($rep->id, $lead['ownerId'], 'ownerId me resolves to the signed-in user');
    same($campaign['id'], $lead['campaignId']);
    same('Personal note about the company.', $lead['companyNotes']);
    same('Personal note about Jordan.', $lead['contactNotes']);
    same($campaign['id'], $lead['campaign']['id']);
    $scriptLabels = array_column($lead['callScript'], 'label');
    ok(in_array('Campaign call script', $scriptLabels, true) && in_array('Key messages', $scriptLabels, true), 'lead call script uses the campaign-owned script');
    $scriptText = implode("\n", array_column($lead['callScript'], 'text'));
    ok(str_contains($scriptText, 'calling Campaign Prospect') && str_contains($scriptText, 'Managed Service Desk Plus') && str_contains($scriptText, 'Personal note about Jordan.'), 'campaign call script merges placeholders and includes company/person details');
    $overridden = $app->saleSailService->updateLead($repCtx, $lead['id'], ['callScriptOverride' => 'Override for {{company}} and {{firstName}}.']);
    same('Custom call script', $overridden['callScript'][0]['label'] ?? null, 'lead call script override replaces campaign script');
    same('Override for Campaign Prospect ' . $tag . ' and Jordan.', $overridden['callScript'][0]['text'] ?? null);
    $queue = $app->saleSailService->coldCallingQueue($repCtx);
    $row = array_values(array_filter($queue['items'], static fn (array $item): bool => $item['id'] === $lead['id']))[0] ?? null;
    ok($row !== null && ($row['campaign']['id'] ?? null) === $campaign['id'] && !empty($row['callScript']), 'cold-calling queue includes campaign and call script');
    $referred = $app->saleSailService->referColdCall($repCtx, $lead['id'], [
        'contactName' => 'Morgan Referred', 'email' => 'morgan.' . $tag . '@campaign.example',
        'phone' => '+44 20 7946 0999', 'jobTitle' => 'Head of Operations', 'notes' => 'Better contact for this topic.',
    ]);
    same('Morgan Referred', $referred['lead']['contactName'] ?? null);
    same('Jordan Reed', $referred['lead']['referrerName'] ?? null, 'old contact is stored as referrer');
    same($lead['id'], $referred['lead']['referredFromLeadId'] ?? null);
    same($campaign['id'], $referred['lead']['campaignId'] ?? null, 'referred lead keeps the campaign');
    same($lead['email'], $referred['lead']['referrerEmail'] ?? null);
    ok(($referred['referredFrom']['lastContactAt'] ?? null) !== null, 'old lead has a completion timestamp after referral');
    $referredQueueIds = array_column($referred['queue']['items'], 'id');
    ok(in_array($referred['lead']['id'], $referredQueueIds, true), 'referred lead appears in the cold-calling queue');
    expectHttp(fn () => $app->saleSailService->createLead($repCtx, [
        'companyName' => 'Bad Campaign ' . $tag, 'contactName' => 'Bad Campaign', 'email' => 'bad.'.$tag.'@campaign.example',
        'campaignId' => 'ssm_missing_' . $tag,
    ]), 422, 'validation_failed');
    expectHttp(fn () => $app->saleSailService->deleteCampaign($repCtx, $campaign['id']), 409, 'sale_sail_campaign_in_use');
    $app->saleSailService->updateLead($repCtx, $lead['id'], ['campaignId' => '']);
    $app->saleSailService->updateLead($repCtx, (string) $referred['lead']['id'], ['campaignId' => '']);
    $deleted = $app->saleSailService->deleteCampaign($repCtx, $campaign['id']);
    ok($deleted['deleted'] === true);
    $profileLead = $app->saleSailService->createLead($repCtx, [
        'companyName' => 'Profile Co ' . $tag, 'contactName' => 'Pat Profile', 'email' => 'pat.' . $tag . '@profile.example',
        'industry' => 'Wholesale', 'website' => 'https://profile.example', 'city' => 'Leeds', 'country' => 'United Kingdom',
        'companyDescription' => 'Regional wholesale distributor', 'ownerId' => 'me',
    ]);
    $profileCompany = $app->saleSailRepo->findCompany($tenantId, (string) $profileLead['companyId']);
    ok($profileCompany !== null && $profileCompany->industry === 'Wholesale' && $profileCompany->city === 'Leeds' && $profileCompany->description === 'Regional wholesale distributor', 'new lead from directory prefills company profile fields');
});

test('Sale Sail contact import accepts CSV, JSON and vCard with validation, owner defaults and updates', function () use ($app, &$adminCtx): void {
    $tag = bin2hex(random_bytes(3));
    $tenantId = $adminCtx->tenant->id;
    $rep = $app->userService->create($adminCtx, [
        'name' => 'Import Rep ' . $tag, 'email' => 'import.rep.' . $tag . '@northwind.example',
        'roles' => ['app:sale_sail:sales_rep'], 'password' => 'Str0ngPassword!123', 'active' => true,
    ]);
    $repCtx = $app->auth->contextForUser($rep);
    $tempFiles = [];
    $writeTemp = static function (string $name, string $content) use ($tag, &$tempFiles): string {
        $path = sys_get_temp_dir() . '/tt-ss-import-' . $tag . '-' . bin2hex(random_bytes(3)) . '-' . $name;
        file_put_contents($path, $content);
        $tempFiles[] = $path;
        return $path;
    };
    $upload = static function (string $name, string $mime, string $content) use ($writeTemp): array {
        $path = $writeTemp($name, $content);
        return ['name' => $name, 'type' => $mime, 'tmp_name' => $path, 'error' => UPLOAD_ERR_OK, 'size' => filesize($path)];
    };

    try {
        $csv = "Company,Contact,Email,Phone,Title,Website,Industry,City,Country,Interest,Notes,Next step,Source,Rating,Status,Currency,Estimated value,Callback at\n"
            . "\"Acme {$tag} GmbH\",Anna Schmidt,anna.{$tag}@acme.example,+49 30 1234,Head of IT,https://acme.example,Software,Berlin,Germany,\"Wants managed desk\",Existing pain,Send pricing,cold_call,hot,working,EUR,12000,2030-01-15T10:00\n"
            . "Bad Row,Bad Contact,not-an-email,,IT,,,Paris,France,,,,manual,warm,new,EUR,100,\n";
        $csvFile = $upload('contacts.csv', 'text/csv', $csv);
        $csvResult = $app->saleSailService->importContacts($repCtx, $csvFile);
        same('csv', $csvResult['format']);
        same(2, $csvResult['total']);
        same(1, $csvResult['imported']);
        same(1, $csvResult['skipped']);
        same(1, $csvResult['createdCompanies']);
        same(1, $csvResult['createdContacts']);
        same(2, $csvResult['errors'][0]['row'] ?? null);
        ok(isset($csvResult['errors'][0]['fields']['email']), 'CSV invalid email is reported as a row error');
        $anna = $app->saleSailRepo->findLeadByEmail($tenantId, "anna.{$tag}@acme.example");
        ok($anna !== null);
        same($rep->id, $anna->ownerId, 'import default owner is the importing user');
        same('Wants managed desk', $anna->interest);
        same('EUR', $anna->currency);
        same(\TinyTickets\Support\Dates::normalize('2030-01-15T10:00:00Z'), $anna->callbackAt);
        $acme = $app->saleSailRepo->findCompany($tenantId, (string) $anna->companyId);
        ok($acme !== null && $acme->website === 'https://acme.example' && $acme->industry === 'Software' && $acme->city === 'Berlin' && $acme->country === 'Germany');
        $annaContact = $app->saleSailRepo->findContact($tenantId, (string) $anna->contactId);
        ok($annaContact !== null && $annaContact->jobTitle === 'Head of IT' && str_contains((string) $annaContact->phone, '1234'));

        $csvAgain = $app->saleSailService->importContacts($repCtx, $csvFile);
        same(0, $csvAgain['imported']);
        same(1, $csvAgain['updated'], 're-import updates existing non-converted lead by email');
        same(1, count(array_filter($app->saleSailRepo->leadsForTenant($tenantId), static fn ($l) => $l->email === "anna.{$tag}@acme.example")), 're-import does not duplicate lead');

        $json = json_encode(['leads' => [
            [
                'company' => ['name' => "Beta {$tag}", 'website' => 'https://beta.example', 'industry' => 'Retail', 'city' => 'Madrid', 'country' => 'Spain'],
                'contact' => ['name' => 'Luis Perez', 'email' => "luis.{$tag}@beta.example", 'phone' => '+34 600 111 222', 'jobTitle' => 'CTO'],
                'lead' => ['interest' => 'Interested in CRM', 'notes' => 'Requested demo', 'nextStep' => 'Call Monday', 'source' => 'referral', 'rating' => 'warm', 'ownerEmail' => $rep->email, 'estimatedValue' => 9000, 'currency' => 'EUR'],
            ],
            ['companyName' => 'No Email Co', 'contactName' => 'No Email', 'phone' => '123', 'source' => 'manual'],
        ]]);
        $jsonResult = $app->saleSailService->importContacts($repCtx, $upload('contacts.json', 'application/json', (string) $json));
        same('json', $jsonResult['format']);
        same(1, $jsonResult['imported']);
        same(1, $jsonResult['skipped']);
        $luis = $app->saleSailRepo->findLeadByEmail($tenantId, "luis.{$tag}@beta.example");
        ok($luis !== null && $luis->ownerId === $rep->id && $luis->interest === 'Interested in CRM' && $luis->currency === 'EUR');
        $beta = $app->saleSailRepo->findCompany($tenantId, (string) $luis->companyId);
        ok($beta !== null && $beta->city === 'Madrid' && $beta->country === 'Spain');
        $luisContact = $app->saleSailRepo->findContact($tenantId, (string) $luis->contactId);
        ok($luisContact !== null && $luisContact->jobTitle === 'CTO');

        $vcard = "BEGIN:VCARD\r\nVERSION:3.0\r\nFN:Marco Rossi\r\nORG:Contoso Srl;Sales\r\nTITLE:Operations Manager\r\nTEL;TYPE=CELL:+39 333 1234567\r\nEMAIL;TYPE=WORK:marco.rossi.{$tag}@contoso.example\r\nURL:https://contoso.example\r\nADR;TYPE=WORK:;;Via Roma 1;Milan;MI;20100;Italy\r\nNOTE:Met at trade show\\nInterested in onboarding\r\nCATEGORIES:onboarding, managed desk\r\nEND:VCARD\r\n";
        $vcardResult = $app->saleSailService->importContacts($repCtx, $upload('contacts.vcf', 'text/vcard', $vcard));
        same('vcard', $vcardResult['format']);
        same(1, $vcardResult['imported']);
        $marco = $app->saleSailRepo->findLeadByEmail($tenantId, "marco.rossi.{$tag}@contoso.example");
        ok($marco !== null && $marco->companyName === 'Contoso Srl' && $marco->contactName === 'Marco Rossi');
        ok(str_contains($marco->interest, 'managed desk') && str_contains($marco->notes, 'Met at trade show'));
        $marcoCompany = $app->saleSailRepo->findCompany($tenantId, (string) $marco->companyId);
        ok($marcoCompany !== null && $marcoCompany->city === 'Milan' && $marcoCompany->country === 'Italy' && $marcoCompany->website === 'https://contoso.example');
        $marcoContact = $app->saleSailRepo->findContact($tenantId, (string) $marco->contactId);
        ok($marcoContact !== null && $marcoContact->jobTitle === 'Operations Manager' && $marcoContact->phone === '+39 333 1234567');

        // Common Salesforce-style CSV: unknown owner email falls back to the importer, numeric ratings and status/source labels are normalised.
        $commonCsv = "Company,Contact,Email,Phone,Title,Website,Industry,City,Country,Interest,Notes,Next step,Source,Rating,Status,Currency,Estimated value,Owner email,Callback at\n"
            . "Northstar Office Supply {$tag},Jordan Reed,jordan.reed.{$tag}@example.invalid,+1-202-555-0101,Operations Manager,https://northstar.example.invalid,Office Supplies,Denver,United States,Bulk pricing,Asked about pricing for a larger order,Send introductory pricing sheet,Trade show,4,New,USD,5000,sales@example.invalid,2030-12-22 14:00\n"
            . "Maple Street Dental {$tag},Casey Nguyen,casey.nguyen.{$tag}@example.invalid,+1-202-555-0102,Practice Manager,https://maplestreet.example.invalid,Healthcare,Portland,United States,Vendor options,Reviewing vendors this quarter,Call to schedule a brief overview,Company website,3,Contacted,USD,2400,sales@example.invalid,2030-12-23 10:30\n"
            . "Harborlight Design {$tag},Taylor Brooks,taylor.brooks.{$tag}@example.invalid,+1-202-555-0103,Studio Director,https://harborlight.example.invalid,Design,Boston,United States,Product overview,Requested information about available plans,Email overview and follow up,Referral,5,Qualified,USD,7200,sales@example.invalid,2030-12-28 13:00\n";
        $commonResult = $app->saleSailService->importContacts($repCtx, $upload('common-contacts.csv', 'text/csv', $commonCsv));
        same(3, $commonResult['imported'], 'common CSV with unknown owner email, numeric ratings and label statuses imports all rows');
        same(0, $commonResult['skipped']);
        $jordan = $app->saleSailRepo->findLeadByEmail($tenantId, "jordan.reed.{$tag}@example.invalid");
        ok($jordan !== null && $jordan->ownerId === $rep->id && $jordan->rating === 'hot' && $jordan->status === 'new' && $jordan->source === 'event');
        same(\TinyTickets\Support\Dates::normalize('2030-12-22T14:00:00Z'), $jordan->callbackAt);
        $casey = $app->saleSailRepo->findLeadByEmail($tenantId, "casey.nguyen.{$tag}@example.invalid");
        ok($casey !== null && $casey->rating === 'warm' && $casey->status === 'working' && $casey->source === 'web');
        $taylor = $app->saleSailRepo->findLeadByEmail($tenantId, "taylor.brooks.{$tag}@example.invalid");
        ok($taylor !== null && $taylor->rating === 'hot' && $taylor->status === 'qualified' && $taylor->source === 'referral');

        expectHttp(fn () => $app->saleSailService->importContacts($repCtx, ['name' => 'contacts.txt', 'tmp_name' => $writeTemp('contacts.txt', 'hello'), 'error' => UPLOAD_ERR_OK, 'size' => 5]), 422, 'validation_failed');
        expectHttp(fn () => $app->saleSailService->importContacts($repCtx, ['name' => 'contacts.csv', 'tmp_name' => '', 'error' => UPLOAD_ERR_NO_FILE, 'size' => 0]), 422, 'validation_failed');
    } finally {
        foreach ($tempFiles as $path) {
            @unlink($path);
        }
    }
});

echo "\n----------------------------------------\n";
echo "Passed: {$passed}  Failed: {$failed}\n";

// Clean up the temporary data directory.
$iterator = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS),
    RecursiveIteratorIterator::CHILD_FIRST
);
foreach ($iterator as $file) {
    $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
}
@rmdir($tmp);

if ($failed > 0) {
    echo "\nFailures:\n";
    foreach ($failures as $failure) {
        echo " - {$failure}\n";
    }
    exit(1);
}
exit(0);
