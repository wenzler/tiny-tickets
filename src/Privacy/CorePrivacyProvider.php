<?php

declare(strict_types=1);

namespace TinyTickets\Privacy;

use TinyTickets\Contracts\PrivacySubjectProviderInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\UserDTO;
use TinyTickets\Support\Dates;

/** Core user-account privacy provider (profile, credentials and role assignments). */
final class CorePrivacyProvider implements PrivacySubjectProviderInterface
{
    public function __construct(private readonly UserRepositoryInterface $users)
    {
    }

    public function id(): string
    {
        return 'core';
    }

    public function label(): string
    {
        return 'Accounts & directory';
    }

    public function capabilities(): array
    {
        return ['lookup', 'export', 'erase', 'rectify'];
    }

    public function preview(PrivacySubject $subject): array
    {
        $matched = $this->matches($subject);
        $items = array_map(static fn (UserDTO $user): array => [
            'type' => 'account', 'id' => $user->id, 'label' => $user->name, 'email' => $user->email,
            'active' => $user->active,
        ], $matched);
        return [
            'counts' => ['users' => count($matched)],
            'items' => $items,
            'holds' => [],
            'links' => [],
        ];
    }

    public function export(PrivacySubject $subject, bool $includeInternal): array
    {
        $matched = $this->matches($subject);
        $profile = null;
        if ($matched !== []) {
            $profile = $this->profile($matched[0]);
        }
        return [
            'counts' => ['users' => count($matched)],
            'summary' => ['account' => $profile !== null ? 1 : 0],
            'sections' => ['account' => $profile],
        ];
    }

    public function erase(AuthContextDTO $ctx, PrivacySubject $subject, array $options = []): array
    {
        $now = Dates::now();
        $count = 0;
        foreach ($this->matches($subject) as $user) {
            $user->name = 'Deleted user';
            $user->email = PrivacyPayload::deletedEmail($user->id, 'deleted-user');
            $user->title = '';
            $user->phone = null;
            $user->location = null;
            $user->passwordHash = '';
            $user->active = false;
            $user->apiTokens = [];
            $user->groupIds = [];
            $user->directoryGroups = [];
            $user->directoryRoleKeys = [];
            $user->directoryGroupsSyncError = null;
            $user->assignments = [];
            $user->roles = [];
            $user->updatedAt = $now;
            $this->users->save($user);
            $count++;
        }
        return ['counts' => ['users' => $count]];
    }

    public function rectify(AuthContextDTO $ctx, PrivacySubject $subject, array $changes, array $options = []): array
    {
        $now = Dates::now();
        $count = 0;
        $before = [];
        $after = [];
        foreach ($this->matches($subject) as $user) {
            $before = $before ?: ['name' => $user->name, 'email' => $user->email, 'phone' => $user->phone, 'jobTitle' => $user->title, 'location' => $user->location];
            if (isset($changes['name'])) { $user->name = $changes['name']; }
            if (isset($changes['email'])) { $user->email = strtolower($changes['email']); }
            if (array_key_exists('phone', $changes)) { $user->phone = $changes['phone'] !== '' ? $changes['phone'] : null; }
            if (array_key_exists('jobTitle', $changes)) { $user->title = $changes['jobTitle']; }
            if (array_key_exists('location', $changes)) { $user->location = $changes['location'] !== '' ? $changes['location'] : null; }
            $user->updatedAt = $now;
            $this->users->save($user);
            $after = $after ?: ['name' => $user->name, 'email' => $user->email, 'phone' => $user->phone, 'jobTitle' => $user->title, 'location' => $user->location];
            $count++;
        }
        return ['counts' => ['users' => $count], 'before' => $before, 'after' => $after];
    }

    public function restrict(AuthContextDTO $ctx, PrivacySubject $subject, bool $restricted, string $reference = '', array $options = []): array
    {
        return ['counts' => []];
    }

    public function withdrawConsent(AuthContextDTO $ctx, PrivacySubject $subject, string $reference = '', array $options = []): array
    {
        return ['counts' => []];
    }

    /** @return UserDTO[] */
    private function matches(PrivacySubject $subject): array
    {
        $out = [];
        foreach ($this->users->forTenant($subject->tenantId) as $user) {
            if (strtolower($user->email) === $subject->email || $subject->hasUserId($user->id)) {
                $out[] = $user;
            }
        }
        return $out;
    }

    /** @return array<string,mixed> */
    private function profile(UserDTO $user): array
    {
        return [
            'id' => $user->id, 'name' => $user->name, 'email' => $user->email, 'title' => $user->title,
            'phone' => $user->phone, 'location' => $user->location, 'active' => $user->active,
            'accountType' => $user->accountType, 'authSource' => $user->authSource,
            'roles' => array_values($user->roles), 'groupIds' => array_values($user->groupIds),
            'createdAt' => $user->createdAt, 'lastLoginAt' => $user->lastLoginAt,
        ];
    }
}
