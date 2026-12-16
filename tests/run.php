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
        $failures[] = $name . ': ' . $e->getMessage();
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
    same(['master_admin'], $setupResult['user']->roles);
    same([$setupResult['group']->id], $setupResult['user']->groupIds);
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
    ok($adminCtx->can('admin.tenants'), 'master has wildcard permission');
    ok($adminCtx->isMasterAdmin());
    $serviceDeskGroup = $setupResult['group'];
});

test('setup cannot run twice', function () use ($app): void {
    expectHttp(fn () => $app->setup->complete([
        'tenantName' => 'Another', 'adminName' => 'Another Admin', 'adminEmail' => 'another@example.com',
        'adminPassword' => 'Str0ngPassword!123', 'groupName' => 'Another Group',
    ]), 409, 'already_initialized');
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
        'role' => 'tenant_admin', 'password' => 'Str0ngPassword!123', 'groupIds' => [$serviceDeskGroup->id],
    ]);
    $agent1 = $app->userService->create($adminCtx, [
        'name' => 'Aaron Agent', 'email' => 'aaron@northwind.example', 'title' => 'Network Analyst',
        'role' => 'agent', 'password' => 'Str0ngPassword!123', 'groupIds' => [$networkGroup->id],
    ]);
    $agent2 = $app->userService->create($adminCtx, [
        'name' => 'Bianca Agent', 'email' => 'bianca@northwind.example', 'title' => 'Network Analyst',
        'role' => 'agent', 'password' => 'Str0ngPassword!123', 'groupIds' => [$networkGroup->id],
    ]);
    $requester = $app->userService->create($adminCtx, [
        'name' => 'Rita Requester', 'email' => 'rita@northwind.example', 'role' => 'requester',
        'password' => 'Str0ngPassword!123', 'groupIds' => [],
    ]);
    same('tenant_admin', $tenantAdmin->primaryRole());
    same([$networkGroup->id], $agent1->groupIds);
    same('requester', $requester->primaryRole());
    ok(password_verify('Str0ngPassword!123', $agent1->passwordHash));
});

test('duplicate email and weak password are rejected', function () use ($app, &$adminCtx): void {
    $e = expectHttp(fn () => $app->userService->create($adminCtx, [
        'name' => 'Duplicate', 'email' => 'AARON@northwind.example', 'role' => 'agent', 'password' => 'Str0ngPassword!123',
    ]), 422, 'validation_failed');
    ok(isset($e->details['fields']['email']));
    $e2 = expectHttp(fn () => $app->userService->create($adminCtx, [
        'name' => 'Weak', 'email' => 'weak@northwind.example', 'role' => 'agent', 'password' => 'password',
    ]), 422, 'validation_failed');
    ok(isset($e2->details['fields']['password']));
});

test('tenant admin cannot create or edit master administrators', function () use ($app, &$tenantAdmin): void {
    $ctx = $app->auth->contextForUser($tenantAdmin);
    $e = expectHttp(fn () => $app->userService->create($ctx, [
        'name' => 'Evil Master', 'email' => 'evil@northwind.example', 'role' => 'master_admin', 'password' => 'Str0ngPassword!123',
    ]), 422, 'validation_failed');
    ok(isset($e->details['fields']['role']));
});

test('user transformer never exposes passwordHash', function () use ($app, &$adminCtx, &$agent1): void {
    $transformer = new UserTransformer($app->itsm);
    $data = $transformer->toApi($agent1);
    ok(!array_key_exists('passwordHash', $data), 'passwordHash must not be transformed into API output');
    same('agent', $data['role']);
    same('Aaron Agent', $data['name']);
});

test('agent cannot manage users or groups', function () use ($app, &$agent1): void {
    $ctx = $app->auth->contextForUser($agent1);
    expectHttp(fn () => $app->userService->list($ctx), 403, 'forbidden');
    expectHttp(fn () => $app->groupService->create($ctx, ['name' => 'Rogue Group']), 403, 'forbidden');
});

test('last master admin cannot be demoted or deactivated', function () use ($app, &$setupResult): void {
    $ctx = $app->auth->contextForUser($setupResult['user'], $setupResult['tenant']->id);
    expectHttp(fn () => $app->userService->update($ctx, $setupResult['user']->id, ['role' => 'agent']), 422, 'validation_failed');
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
    ok(!$requesterCtx->can('tickets.update'));
    ok($requesterCtx->can('tickets.create'));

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
    ok(in_array('notification_sent', $types, true));

    // Requester-facing detail hides internal events and internal comments.
    $requesterTypes = array_column($firstTicket['events'], 'type');
    same(['created'], $requesterTypes);
    $requesterTimeline = array_column($firstTicket['timeline'], 'type');
    ok(!in_array('routed', $requesterTimeline, true), 'routing details should not be shown to requester');
    ok(!in_array('notification_sent', $requesterTimeline, true), 'email transport events should not be shown to requester');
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
    $matching = array_values(array_filter($outbox['items'], fn ($m): bool => str_contains($m->subject, '[' . $firstTicket['number'] . ']')));
    ok(count($matching) === 1, 'exactly one email for the first incident');
    $message = $matching[0];
    same(OutboxMessageDTO::STATUS_SENT, $message->status);
    same('log', $message->transport);
    same('rita@northwind.example', $message->toEmail);
    ok(str_contains($message->subject, '[' . $firstTicket['number'] . ']'));
    ok(str_contains($message->textBody, '#/unsubscribe?token='), 'unsubscribe link expected');
    ok(str_contains($message->textBody, '#/privacy'), 'privacy link expected');
    ok(str_contains($message->htmlBody, 'Why did you receive this email?'));
    ok(!str_contains($message->textBody, 'routed'), 'email must not reveal routing details');
    ok(is_file($app->store->directory() . '/mail.log'), 'log transport writes mail.log');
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
    $afterStart = $app->outboxRepo->search($tenantId, null, 'createdAt', 'asc', 0, 100)['total'];
    same($before + 1, $afterStart, 'status change should send one email');
    $latest = $app->outboxRepo->search($tenantId, null, 'createdAt', 'desc', 0, 1)['items'][0];
    same('status_changed', $latest->kind);
    ok(str_contains($latest->textBody, 'A support agent is now working on your incident.'));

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
        'visibility' => 'public', 'body' => 'Could you please reconnect the VPN client and confirm?',
    ]);
    $afterPublic = $app->outboxRepo->search($tenantId, null, 'createdAt', 'desc', 0, 10);
    same($afterStart + 1, $afterPublic['total']);
    same('comment', $afterPublic['items'][0]->kind);
    ok(str_contains($afterPublic['items'][0]->textBody, 'Could you please reconnect the VPN client'));
    ok(!str_contains($afterPublic['items'][0]->textBody, 'INTERNAL-SECRET'));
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
    $after = $app->outboxRepo->search($adminCtx->tenant->id, null, 'createdAt', 'desc', 0, 20);
    same($before + 1, $after['total'], 'one resolution email should be queued');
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
    $beforeCount = $app->outboxRepo->search($adminCtx->tenant->id, null, 'createdAt', 'asc', 0, 100)['total'];
    $after = $app->ticketService->addComment($requesterCtx, $firstTicket['id'], [
        'visibility' => 'public', 'body' => 'The problem came back this afternoon.',
    ]);
    same('in_progress', $after['status']);
    same(null, $after['resolvedAt']);
    same(null, $after['resolutionNotes']);
    ok(in_array('reopened', array_column($after['timeline'], 'type'), true), 'requester should see the reopen event');
    same($beforeCount, $app->outboxRepo->search($adminCtx->tenant->id, null, 'createdAt', 'asc', 0, 100)['total'], 'requester is not emailed about their own reply');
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

    $before = $app->outboxRepo->search($adminCtx->tenant->id, null, 'createdAt', 'asc', 0, 100)['total'];
    $updated = $app->ticketService->addComment($adminCtx, $firstTicket['id'], [
        'visibility' => 'public', 'body' => 'This reply must not be emailed because the requester opted out.',
    ]);
    same($before, $app->outboxRepo->search($adminCtx->tenant->id, null, 'createdAt', 'asc', 0, 100)['total']);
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
        'name' => 'Carla Contoso', 'email' => 'carla@contoso.example', 'role' => 'tenant_admin', 'password' => 'Str0ngPassword!123', 'groupIds' => [$groupB->id],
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
    expectHttp(fn () => $app->notifications->retry($adminCtx->tenant->id, $outbox['items'][0]->id), 409, 'already_sent');
});

echo "\nAsset management (CMDB)\n";

$serviceAsset = null;
$softwareAsset = null;
$serverAsset = null;
$legacyAsset = null;
$linkedAssetTicket = null;

test('asset register creates service, software and server CIs with ITIL fields', function () use ($app, &$adminCtx, &$serviceAsset, &$softwareAsset, &$serverAsset, &$legacyAsset): void {
    $tessa = $app->usersRepo->findByEmail('tessa@northwind.example');
    $serviceAsset = $app->assetService->create($adminCtx, [
        'name' => 'Payroll Service',
        'type' => 'service',
        'description' => 'Monthly payroll processing for all staff.',
        'criticality' => 'critical',
        'environment' => 'production',
        'ownerId' => $tessa->id,
        'supportGroupId' => $adminCtx->user->groupIds[0],
        'location' => 'HQ / Finance',
        'serviceHours' => 'Mon–Fri 08:00–18:00',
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
        'vendor' => 'Acme Cloud Ltd',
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
        'vendor' => 'HP',
        'hostname' => 'print-old.corp.example',
        'ipAddress' => '10.20.0.99',
        'operatingSystem' => 'Windows Server 2012 R2',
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
    $e = expectHttp(fn () => $app->assetService->create($adminCtx, ['name' => 'Unknown class', 'type' => 'database', 'criticality' => 'medium', 'environment' => 'production', 'lifecycleStatus' => 'active']), 422, 'validation_failed');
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
        'availabilityTarget' => '95%',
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

    // Requesters without assets.view only see CIs they personally own.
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
    ok(isset($e->headers['WWW-Authenticate']), '401 Basic challenges carry WWW-Authenticate');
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
    // A session does not bypass password matching: changed/wrong Basic credentials fail.
    $app->auth->setRequest($makeRequest('rita@northwind.example', 'WrongPassword!456', 'rita@northwind.example', '10.9.9.10'));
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
        'roles' => ['agent', 'change_agent'], 'password' => 'Str0ngPassword!123',
    ]);
    same(['agent', 'change_agent'], $hybrid->roles);
    $hybridCtx = $app->auth->contextForUser($hybrid);
    ok($hybridCtx->can('tickets.update') && $hybridCtx->can('assets.view'));
    ok($hybridCtx->can('changes.manage') && $hybridCtx->can('changes.viewAll') && !$hybridCtx->can('changes.approve'));

    $tessaCtx = $app->auth->contextForUser($tenantAdmin);
    $e = expectHttp(fn () => $app->userService->create($tessaCtx, [
        'name' => 'Bad Master', 'email' => 'badmaster@northwind.example', 'roles' => ['master_admin'], 'password' => 'Str0ngPassword!123',
    ]), 422, 'validation_failed');
    ok(isset($e->details['fields']['roles']), 'tenant admin cannot grant master_admin through multi-role input');
    $e = expectHttp(fn () => $app->userService->create($adminCtx, [
        'name' => 'No Roles', 'email' => 'noroles@northwind.example', 'roles' => [], 'password' => 'Str0ngPassword!123',
    ]), 422, 'validation_failed');
    ok(isset($e->details['fields']['roles']));

    $changeAgentUser = $app->userService->create($adminCtx, [
        'name' => 'Cara Change Agent', 'email' => 'cara@northwind.example', 'title' => 'Change Coordinator',
        'role' => 'change_agent', 'password' => 'Str0ngPassword!123',
    ]);
    $changeManagerUser = $app->userService->create($adminCtx, [
        'name' => 'Miles Change Manager', 'email' => 'miles@northwind.example', 'title' => 'Change Manager',
        'role' => 'change_manager', 'password' => 'Str0ngPassword!123',
    ]);
    $changeAgentCtx = $app->auth->contextForUser($changeAgentUser);
    $changeManagerCtx = $app->auth->contextForUser($changeManagerUser);
    ok($changeAgentCtx->can('changes.manage') && $changeAgentCtx->can('changes.viewAll') && !$changeAgentCtx->can('changes.approve'));
    ok($changeManagerCtx->can('changes.manage') && $changeManagerCtx->can('changes.approve') && $changeManagerCtx->can('changes.viewAll'));
    ok(!$changeAgentCtx->can('tickets.update') && !$changeAgentCtx->can('assets.manage'));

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
