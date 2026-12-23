<?php

declare(strict_types=1);

use TinyTickets\Dto\AttachmentDTO;
use TinyTickets\Dto\GroupDTO;
use TinyTickets\Dto\ImprovementActionDTO;
use TinyTickets\Dto\JobDTO;
use TinyTickets\Dto\OutboxMessageDTO;
use TinyTickets\Dto\StorageCapabilitiesDTO;
use TinyTickets\Dto\TicketDTO;
use TinyTickets\Dto\TicketFilterDTO;
use TinyTickets\Dto\ViewDTO;

/**
 * Backend-neutral repository contract scenarios. `$factory` must return an
 * array with keys: capabilities, tickets, groups, sequences, outbox, views,
 * improvementActions, attachments, optional fresh (callable returning the same
 * keys from a new connection/repository set) and optional cleanup.
 */
function registerStorageContractTests(string $label, callable $factory): void
{
    test("storage repository contract ({$label})", function () use ($label, $factory): void {
        $ctx = $factory();
        try {
            $caps = $ctx['capabilities'];
            ok($caps instanceof StorageCapabilitiesDTO, 'capabilities DTO expected');
            $capArray = $caps->toArray();
            ok(is_string($capArray['driver']) && $capArray['driver'] !== '');
            ok(array_key_exists('transactions', $capArray) && array_key_exists('fullTextHistorySearch', $capArray));

            $ticket = static fn (string $id, string $tenant, string $number, string $title, string $status, string $group, string $updated): TicketDTO => TicketDTO::fromArray([
                'id' => $id, 'tenantId' => $tenant, 'number' => $number, 'type' => 'incident',
                'title' => $title, 'description' => 'Contract fixture ' . $title, 'status' => $status,
                'priority' => 'medium', 'impact' => 'medium', 'urgency' => 'medium', 'category' => 'other',
                'channel' => 'portal', 'groupId' => $group,
                'requester' => ['name' => 'Contract User', 'email' => 'contract@example.test', 'notifyRequester' => true],
                'createdAt' => $updated, 'updatedAt' => $updated, 'version' => 1,
            ]);
            $tickets = $ctx['tickets'];
            $tickets->save($ticket('tkt_a1', 'ten_a', 'INC-000001', 'Alpha VPN outage', 'new', 'grp_a', '2026-01-03T10:00:00.000Z'));
            $tickets->save($ticket('tkt_a2', 'ten_a', 'INC-000002', 'Beta printer jam', 'assigned', 'grp_b', '2026-01-02T10:00:00.000Z'));
            $tickets->save($ticket('tkt_a3', 'ten_a', 'INC-000003', 'Gamma VPN slow', 'new', 'grp_a', '2026-01-01T10:00:00.000Z'));
            $tickets->save($ticket('tkt_b1', 'ten_b', 'INC-000001', 'Other tenant VPN', 'new', 'grp_other', '2026-01-01T10:00:00.000Z'));

            $page1 = $tickets->search(new TicketFilterDTO(tenantId: 'ten_a', scope: 'all', sort: 'number', order: 'asc'), 0, 2);
            same(3, $page1->total);
            same(['INC-000001', 'INC-000002'], array_map(static fn (TicketDTO $t): string => $t->number, $page1->items));
            $page2 = $tickets->search(new TicketFilterDTO(tenantId: 'ten_a', scope: 'all', sort: 'number', order: 'asc'), 2, 2);
            same(['INC-000003'], array_map(static fn (TicketDTO $t): string => $t->number, $page2->items));
            same(2, $tickets->search(new TicketFilterDTO(tenantId: 'ten_a', search: 'vpn'), 0, 10)->total);
            same(2, $tickets->search(new TicketFilterDTO(tenantId: 'ten_a', search: 'VPN'), 0, 10)->total, 'term search is case-insensitive');
            same(1, $tickets->search(new TicketFilterDTO(tenantId: 'ten_a', search: 'INC-000001', exactLookup: true), 0, 10)->total, 'exact reference lookup matches one incident');
            same(1, $tickets->search(new TicketFilterDTO(tenantId: 'ten_a', search: 'inc-000001', exactLookup: true), 0, 10)->total, 'exact reference lookup is case-insensitive');
            same(1, $tickets->search(new TicketFilterDTO(tenantId: 'ten_a', search: 'TKT_A1', exactLookup: true), 0, 10)->total, 'exact id lookup is case-insensitive');
            same(2, $tickets->search(new TicketFilterDTO(tenantId: 'ten_a', dateFrom: '2026-01-02T00:00:00.000Z', dateTo: '2026-01-03T23:59:59.999Z'), 0, 10)->total, 'date bounds filter structured queries');
            same(2, $tickets->search(new TicketFilterDTO(tenantId: 'ten_a', searchSince: '2026-01-02T00:00:00.000Z'), 0, 10)->total, 'recent search window bounds active results');
            same(2, $tickets->search(new TicketFilterDTO(tenantId: 'ten_a', filterGroupIds: ['grp_a'], status: 'new'), 0, 10)->total);
            same(1, $tickets->search(new TicketFilterDTO(tenantId: 'ten_a', statuses: ['assigned']), 0, 10)->total);
            same(1, $tickets->search(new TicketFilterDTO(tenantId: 'ten_b'), 0, 10)->total);
            same('Alpha VPN outage', $tickets->find('ten_a', 'tkt_a1')?->title);
            same(null, $tickets->find('ten_b', 'tkt_a1'), 'tenant isolation on find');

            $groups = $ctx['groups'];
            $groups->save(new GroupDTO('grp_a', 'ten_a', 'Queue A', 'QUEUE-A', 'A', null, 'round_robin', 0, true, '2026-01-01T00:00:00.000Z', '2026-01-01T00:00:00.000Z'));
            $groups->save(new GroupDTO('grp_b1', 'ten_b', 'Queue B', 'QUEUE-B', 'B', null, 'round_robin', 0, true, '2026-01-01T00:00:00.000Z', '2026-01-01T00:00:00.000Z'));
            same(0, $groups->claimRoundRobinIndex('ten_a', 'grp_a', 3));
            same(1, $groups->claimRoundRobinIndex('ten_a', 'grp_a', 3));
            same(2, $groups->claimRoundRobinIndex('ten_a', 'grp_a', 3));
            same(0, $groups->claimRoundRobinIndex('ten_a', 'grp_a', 3));
            same(0, $groups->claimRoundRobinIndex('ten_b', 'grp_b1', 2), 'cursors independent per tenant');

            $sequences = $ctx['sequences'];
            same('INC-000001', $sequences->nextTicketNumber('ten_a'));
            same('INC-000002', $sequences->nextTicketNumber('ten_a'));
            same('INC-000001', $sequences->nextTicketNumber('ten_b'));
            same('CI-000001', $sequences->nextAssetNumber('ten_a'));

            $outbox = $ctx['outbox'];
            $message = static fn (string $id, string $tenant, string $created): OutboxMessageDTO => new OutboxMessageDTO(
                $id, $tenant, 'tkt', 'INC-000001', 'update', 'user@example.test', 'User', null,
                'Subject', 'Text', '<p>Text</p>', OutboxMessageDTO::STATUS_QUEUED, null, null, 0,
                $created, $created, null, 'mq_' . $tenant, 'queue@example.test'
            );
            $outbox->save($message('msg_a1', 'ten_a', '2026-01-01T00:00:00.000Z'));
            $outbox->save($message('msg_a2', 'ten_a', '2026-01-02T00:00:00.000Z'));
            $outbox->save($message('msg_b1', 'ten_b', '2026-01-01T00:00:00.000Z'));
            $leased1 = $outbox->lease('ten_a', ['mq_ten_a'], 1, 300);
            same(['msg_a1'], array_map(static fn (OutboxMessageDTO $m): string => $m->id, $leased1));
            same(1, $leased1[0]->attempts);
            $leased2 = $outbox->lease('ten_a', ['mq_ten_a'], 10, 300);
            same(['msg_a2'], array_map(static fn (OutboxMessageDTO $m): string => $m->id, $leased2));
            same([], $outbox->lease('ten_a', ['mq_ten_a'], 10, 300), 'leased messages are not re-leased');
            $leasedB = $outbox->lease('ten_b', ['mq_ten_b'], 10, 300);
            same(['msg_b1'], array_map(static fn (OutboxMessageDTO $m): string => $m->id, $leasedB));
            same(null, $outbox->findByMessageId('ten_a', ''), 'empty message id lookup is null-safe');
            $leased2[0]->messageId = '<msg-a2@example.test>';
            $outbox->save($leased2[0]);
            same('msg_a2', $outbox->findByMessageId('ten_a', '<msg-a2@example.test>')?->id);
            same(null, $outbox->findByMessageId('ten_b', '<msg-a2@example.test>'), 'message id lookup is tenant-scoped');

            $views = $ctx['views'];
            $views->save(new ViewDTO('view_a', 'ten_a', 'usr_a', 'Alpha view', '', 'bi-collection', 'shared', false, [], '2026-01-01T00:00:00.000Z', '2026-01-01T00:00:00.000Z'));
            $views->save(new ViewDTO('view_b', 'ten_b', 'usr_b', 'Beta view', '', 'bi-collection', 'private', false, [], '2026-01-01T00:00:00.000Z', '2026-01-01T00:00:00.000Z'));
            same(['view_a'], array_map(static fn (ViewDTO $v): string => $v->id, $views->forTenant('ten_a')));
            same('Beta view', $views->find('ten_b', 'view_b')?->name);
            same(null, $views->find('ten_a', 'view_b'));
            $views->delete('ten_a', 'view_a');
            same([], $views->forTenant('ten_a'));
            same(['view_b'], array_map(static fn (ViewDTO $v): string => $v->id, $views->forTenant('ten_b')));

            $actions = $ctx['improvementActions'];
            $actions->save(new ImprovementActionDTO('act_a1', 'ten_a', 'Fix root cause', 'Details', 'other', null, '', 'medium', 'open', null, null, '', '', null, 'usr_a', '2026-01-01T00:00:00.000Z', '2026-01-01T00:00:00.000Z'));
            $actions->save(new ImprovementActionDTO('act_b1', 'ten_b', 'Tenant B action', 'Details', 'other', null, '', 'medium', 'open', null, null, '', '', null, 'usr_b', '2026-01-01T00:00:00.000Z', '2026-01-01T00:00:00.000Z'));
            same(1, count($actions->forTenant('ten_a')));
            $actions->delete('ten_a', 'act_a1');
            same([], $actions->forTenant('ten_a'));
            same(1, count($actions->forTenant('ten_b')));

            $attachments = $ctx['attachments'];
            $attachments->save(new AttachmentDTO('att_a1', 'ten_a', 'ticket', 'tkt_a1', 'note.txt', 'text/plain', 'txt', 4, hash('sha256', 'note'), '', 'usr_a', 'User A', '2026-01-01T00:00:00.000Z'));
            $attachments->save(new AttachmentDTO('att_b1', 'ten_b', 'ticket', 'tkt_b1', 'note.txt', 'text/plain', 'txt', 4, hash('sha256', 'note'), '', 'usr_b', 'User B', '2026-01-01T00:00:00.000Z'));
            same(['att_a1'], array_map(static fn (AttachmentDTO $a): string => $a->id, $attachments->forEntity('ten_a', 'ticket', 'tkt_a1')));
            $attachments->delete('ten_a', 'att_a1');
            same([], $attachments->forEntity('ten_a', 'ticket', 'tkt_a1'));
            same(1, count($attachments->forEntity('ten_b', 'ticket', 'tkt_b1')));

            if (isset($ctx['jobs'])) {
                $jobs = $ctx['jobs'];
                $makeJob = static fn (string $id, ?string $tenant, string $type, array $payload, ?string $idem, string $availableAt = '2020-01-01T00:00:00.000Z'): JobDTO => new JobDTO(
                    $id, $tenant, $type, $payload, JobDTO::STATUS_QUEUED, 0, 3, $availableAt,
                    null, null, null, $idem, [], '2026-01-01T00:00:00.000Z', '2026-01-01T00:00:00.000Z'
                );
                $jobA = $makeJob('job_a1', 'ten_a', 'contract_test', ['safe' => true], 'idem-a');
                $createdA = $jobs->create($jobA);
                same(true, $createdA['created']);
                $dupA = $jobs->create($makeJob('job_a2', 'ten_a', 'contract_test', ['dup' => true], 'idem-a'));
                same(false, $dupA['created'], 'idempotency key prevents duplicate in same tenant');
                same('job_a1', $dupA['job']->id);
                $createdB = $jobs->create($makeJob('job_b1', 'ten_b', 'contract_test', ['safe' => false], 'idem-a'));
                same(true, $createdB['created'], 'idempotency key is scoped per tenant');
                $createdGlobal = $jobs->create($makeJob('job_g1', null, 'contract_test', ['global' => true], 'idem-g'));
                same(true, $createdGlobal['created']);
                $claimed1 = $jobs->claim('contract-w1', 2, 300);
                same(2, count($claimed1), 'bounded claim returns at most limit');
                $claimedIds1 = array_map(static fn (JobDTO $j): string => $j->id, $claimed1);
                ok(in_array('job_a1', $claimedIds1, true) && in_array('job_b1', $claimedIds1, true));
                same(1, $claimed1[0]->attempts);
                $claimed2 = $jobs->claim('contract-w2', 10, 300);
                same(['job_g1'], array_map(static fn (JobDTO $j): string => $j->id, $claimed2), 'leased jobs are not re-leased');
                $expired = $jobs->find('job_a1');
                ok($expired !== null);
                $expired->leasedUntil = '2020-01-01T00:00:00.000Z';
                $jobs->save($expired);
                $reclaimed = $jobs->claim('contract-w3', 10, 300);
                same(['job_a1'], array_map(static fn (JobDTO $j): string => $j->id, $reclaimed));
                same(2, $reclaimed[0]->attempts);
                same('contract-w3', $reclaimed[0]->leasedBy);
                same(1, $jobs->list(['tenantId' => 'ten_a'])['total']);
                same(1, $jobs->list(['tenantId' => 'ten_a', 'status' => JobDTO::STATUS_LEASED])['total']);
                same(1, $jobs->purgeTenant('ten_b'));
                same(null, $jobs->find('job_b1'));
                ok($jobs->find('job_a1') !== null);
                same(true, $jobs->delete('job_g1'));
                same(null, $jobs->find('job_g1'));
            }
            if (isset($ctx['fresh']) && is_callable($ctx['fresh'])) {
                $fresh = ($ctx['fresh'])();
                same('Alpha VPN outage', $fresh['tickets']->find('ten_a', 'tkt_a1')?->title, 'data persists across fresh repository instances');
                same('INC-000003', $fresh['sequences']->nextTicketNumber('ten_a'), 'counters persist across fresh repository instances');
            }
        } finally {
            if (isset($ctx['cleanup']) && is_callable($ctx['cleanup'])) {
                ($ctx['cleanup'])();
            }
        }
    });
}
