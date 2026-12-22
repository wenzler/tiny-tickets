<?php

declare(strict_types=1);

namespace TinyTickets\Privacy;

use TinyTickets\Contracts\CeremonySessionRepositoryInterface;
use TinyTickets\Contracts\PrivacySubjectProviderInterface;
use TinyTickets\Contracts\ProjectHistoryRepositoryInterface;
use TinyTickets\Contracts\ProjectRepositoryInterface;
use TinyTickets\Contracts\SprintRepositoryInterface;
use TinyTickets\Contracts\StandupRepositoryInterface;
use TinyTickets\Contracts\WorkItemRepositoryInterface;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\CeremonySessionDTO;
use TinyTickets\Dto\DeliveryHistoryEventDTO;
use TinyTickets\Dto\ProjectDTO;
use TinyTickets\Dto\SprintDTO;
use TinyTickets\Dto\StandupDTO;
use TinyTickets\Dto\WorkItemDTO;
use TinyTickets\Support\Dates;

/** Scope Crepe project/delivery privacy provider. */
final class ScopeCrepePrivacyProvider implements PrivacySubjectProviderInterface
{
    public function __construct(
        private readonly ProjectRepositoryInterface $projects,
        private readonly WorkItemRepositoryInterface $workItems,
        private readonly SprintRepositoryInterface $sprints,
        private readonly StandupRepositoryInterface $standups,
        private readonly CeremonySessionRepositoryInterface $ceremonies,
        private readonly ProjectHistoryRepositoryInterface $history,
    ) {
    }

    public function id(): string
    {
        return 'scope_crepe';
    }

    public function label(): string
    {
        return 'Scope Crepe projects & delivery records';
    }

    public function capabilities(): array
    {
        return ['lookup', 'export', 'erase', 'rectify'];
    }

    public function preview(PrivacySubject $subject): array
    {
        $matches = $this->matched($subject);
        $items = [];
        foreach ($matches['projects'] as $row) {
            $items[] = ['type' => 'project', 'id' => $row->id, 'label' => $row->key . ' · ' . $row->name];
        }
        foreach ($matches['workItems'] as $row) {
            $items[] = ['type' => 'work_item', 'id' => $row->id, 'label' => $row->reference . ' · ' . $row->title];
        }
        foreach ($matches['sprints'] as $row) {
            $items[] = ['type' => 'sprint', 'id' => $row->id, 'label' => $row->name];
        }
        foreach ($matches['standups'] as $row) {
            $items[] = ['type' => 'standup', 'id' => $row->id, 'label' => $row->date];
        }
        foreach ($matches['ceremonySessions'] as $row) {
            $items[] = ['type' => 'ceremony_session', 'id' => $row->id, 'label' => $row->ceremonyId . ' · ' . $row->contextId];
        }
        foreach ($matches['projectHistoryEvents'] as $row) {
            $items[] = ['type' => 'project_history_event', 'id' => $row->id, 'label' => $row->type];
        }
        return [
            'counts' => $this->counts($matches),
            'items' => $items,
            'holds' => [],
            'links' => [],
        ];
    }

    public function export(PrivacySubject $subject, bool $includeInternal): array
    {
        $matches = $this->matched($subject);
        $counts = $this->counts($matches);
        $section = [
            'projects' => array_map(static fn (ProjectDTO $row): array => $row->toArray(), $matches['projects']),
            'workItems' => array_map(static fn (WorkItemDTO $row): array => $row->toArray(), $matches['workItems']),
            'sprints' => array_map(static fn (SprintDTO $row): array => $row->toArray(), $matches['sprints']),
            'standups' => array_map(static fn (StandupDTO $row): array => $row->toArray(), $matches['standups']),
            'ceremonySessions' => array_map(static fn (CeremonySessionDTO $row): array => $row->toArray(), $matches['ceremonySessions']),
            'projectHistoryEvents' => array_map(static fn (DeliveryHistoryEventDTO $row): array => $row->toArray(), $matches['projectHistoryEvents']),
            'counts' => $counts,
        ];
        return [
            'counts' => $counts,
            'summary' => $counts,
            'sections' => ['scopeCrepe' => $section],
        ];
    }

    public function erase(AuthContextDTO $ctx, PrivacySubject $subject, array $options = []): array
    {
        $matches = $this->matched($subject);
        $now = Dates::now();
        foreach ($matches['projects'] as $project) {
            $payload = $project->toArray();
            PrivacyPayload::redact($payload, $subject->name, $subject->email);
            PrivacyPayload::blankIds($payload, $subject->userIds);
            $rebuilt = ProjectDTO::fromArray($payload);
            $rebuilt->updatedAt = $now;
            $this->projects->save($rebuilt);
        }
        foreach ($matches['workItems'] as $item) {
            $payload = $item->toArray();
            PrivacyPayload::redact($payload, $subject->name, $subject->email);
            PrivacyPayload::blankIds($payload, $subject->userIds);
            $rebuilt = WorkItemDTO::fromArray($payload);
            $rebuilt->updatedAt = $now;
            $this->workItems->save($rebuilt);
        }
        foreach ($matches['sprints'] as $sprint) {
            $payload = $sprint->toArray();
            PrivacyPayload::redact($payload, $subject->name, $subject->email);
            PrivacyPayload::blankIds($payload, $subject->userIds);
            $rebuilt = SprintDTO::fromArray($payload);
            $rebuilt->updatedAt = $now;
            $this->sprints->save($rebuilt);
        }
        foreach ($matches['standups'] as $standup) {
            $payload = $standup->toArray();
            PrivacyPayload::redact($payload, $subject->name, $subject->email);
            PrivacyPayload::blankIds($payload, $subject->userIds);
            $rebuilt = StandupDTO::fromArray($payload);
            $rebuilt->updatedAt = $now;
            $this->standups->save($rebuilt);
        }
        foreach ($matches['ceremonySessions'] as $session) {
            $payload = $session->toArray();
            PrivacyPayload::redact($payload, $subject->name, $subject->email);
            PrivacyPayload::blankIds($payload, $subject->userIds);
            $rebuilt = CeremonySessionDTO::fromArray($payload);
            $rebuilt->updatedAt = $now;
            $this->ceremonies->save($rebuilt);
        }
        foreach ($matches['projectHistoryEvents'] as $event) {
            $payload = $event->toArray();
            PrivacyPayload::redact($payload, $subject->name, $subject->email);
            PrivacyPayload::blankIds($payload, $subject->userIds);
            $this->history->saveEvent(DeliveryHistoryEventDTO::fromArray($payload));
        }
        return ['counts' => $this->counts($matches)];
    }

    public function rectify(AuthContextDTO $ctx, PrivacySubject $subject, array $changes, array $options = []): array
    {
        $matches = $this->matched($subject);
        foreach ($matches['projects'] as $project) {
            $payload = $project->toArray();
            PrivacyPayload::rectify($payload, $subject->name, $subject->email, $changes);
            $this->projects->save(ProjectDTO::fromArray($payload));
        }
        foreach ($matches['workItems'] as $item) {
            $payload = $item->toArray();
            PrivacyPayload::rectify($payload, $subject->name, $subject->email, $changes);
            $this->workItems->save(WorkItemDTO::fromArray($payload));
        }
        foreach ($matches['sprints'] as $sprint) {
            $payload = $sprint->toArray();
            PrivacyPayload::rectify($payload, $subject->name, $subject->email, $changes);
            $this->sprints->save(SprintDTO::fromArray($payload));
        }
        foreach ($matches['standups'] as $standup) {
            $payload = $standup->toArray();
            PrivacyPayload::rectify($payload, $subject->name, $subject->email, $changes);
            $this->standups->save(StandupDTO::fromArray($payload));
        }
        foreach ($matches['ceremonySessions'] as $session) {
            $payload = $session->toArray();
            PrivacyPayload::rectify($payload, $subject->name, $subject->email, $changes);
            $this->ceremonies->save(CeremonySessionDTO::fromArray($payload));
        }
        foreach ($matches['projectHistoryEvents'] as $event) {
            $payload = $event->toArray();
            PrivacyPayload::rectify($payload, $subject->name, $subject->email, $changes);
            $this->history->saveEvent(DeliveryHistoryEventDTO::fromArray($payload));
        }
        return ['counts' => $this->counts($matches)];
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
     * @return array{
     *   projects:ProjectDTO[],workItems:WorkItemDTO[],sprints:SprintDTO[],standups:StandupDTO[],
     *   ceremonySessions:CeremonySessionDTO[],projectHistoryEvents:DeliveryHistoryEventDTO[]
     * }
     */
    private function matched(PrivacySubject $subject): array
    {
        $tenantId = $subject->tenantId;
        $projects = [];
        foreach ($this->projects->forTenant($tenantId) as $project) {
            $linked = ($project->leadId !== null && $subject->hasUserId($project->leadId))
                || array_intersect($project->memberIds, $subject->userIds) !== []
                || PrivacyPayload::contains($project->toArray(), $subject->name, $subject->email);
            if ($linked) {
                $projects[] = $project;
            }
        }
        $workItems = [];
        foreach ($this->workItems->forTenant($tenantId) as $item) {
            $linked = ($item->assigneeId !== null && $subject->hasUserId($item->assigneeId))
                || $subject->hasUserId($item->reporterId)
                || PrivacyPayload::contains($item->toArray(), $subject->name, $subject->email);
            if ($linked) {
                $workItems[] = $item;
            }
        }
        $sprints = [];
        foreach ($this->sprints->forTenant($tenantId) as $sprint) {
            if (PrivacyPayload::contains($sprint->toArray(), $subject->name, $subject->email)) {
                $sprints[] = $sprint;
            }
        }
        $standups = [];
        foreach ($this->standups->forTenant($tenantId) as $standup) {
            if ($subject->hasUserId($standup->userId) || PrivacyPayload::contains($standup->toArray(), $subject->name, $subject->email)) {
                $standups[] = $standup;
            }
        }
        $ceremonies = [];
        foreach ($this->ceremonies->forTenant($tenantId) as $session) {
            if (($session->facilitatorId !== null && $subject->hasUserId($session->facilitatorId))
                || PrivacyPayload::contains($session->toArray(), $subject->name, $subject->email)) {
                $ceremonies[] = $session;
            }
        }
        $events = [];
        foreach ($this->history->eventsForTenant($tenantId) as $event) {
            if (($event->actorId !== null && $subject->hasUserId($event->actorId))
                || PrivacyPayload::contains($event->toArray(), $subject->name, $subject->email)) {
                $events[] = $event;
            }
        }
        return [
            'projects' => $projects, 'workItems' => $workItems, 'sprints' => $sprints,
            'standups' => $standups, 'ceremonySessions' => $ceremonies, 'projectHistoryEvents' => $events,
        ];
    }

    /** @param array<string,mixed> $matches @return array<string,int> */
    private function counts(array $matches): array
    {
        return [
            'projects' => count($matches['projects'] ?? []),
            'workItems' => count($matches['workItems'] ?? []),
            'sprints' => count($matches['sprints'] ?? []),
            'standups' => count($matches['standups'] ?? []),
            'ceremonySessions' => count($matches['ceremonySessions'] ?? []),
            'projectHistoryEvents' => count($matches['projectHistoryEvents'] ?? []),
        ];
    }
}
