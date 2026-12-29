<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Domain;

use App\Authorization\ProjectMemberships;
use App\Models\User;
use App\Support\Lists;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;

/**
 * Project roles of a user, from project_members of the current tenant.
 */
final class Memberships implements ProjectMemberships
{
    public function __construct(private readonly TenantContext $tenant) {}

    public function projectRoleIds(User $user, string $projectId): array
    {
        return $this->ids($user, $projectId);
    }

    public function rolesByProject(User $user): array
    {
        $roles = [];
        foreach ($this->current($user)->distinct()->get(['project_id', 'project_role_id']) as $member) {
            $roles[$member->project_id][] = $member->project_role_id;
        }

        return $roles;
    }

    public function allProjectRoleIds(User $user): array
    {
        return $this->ids($user, null);
    }

    /**
     * Users who are members of the project and have not left it (S-0942);
     * a member who joins later counts already, a deactivated user does not.
     *
     * @return list<string>
     */
    public function memberIds(string $projectId): array
    {
        return $this->membersOf([$projectId]);
    }

    public function membersOf(array $projectIds): array
    {
        $today = now($this->tenant->current()->timezone)->toDateString();

        return Lists::strings(ProjectMember::query()->whereIn('project_id', $projectIds)
            ->where(fn ($q) => $q->whereNull('left_on')->orWhereDate('left_on', '>=', $today))
            ->whereIn('user_id', User::query()->whereNull('deactivated_at')->select('id'))
            ->distinct()->pluck('user_id'));
    }

    public function membersBetween(array $projectIds, string $from, string $to): array
    {
        $members = [];
        foreach (ProjectMember::query()->whereIn('project_id', $projectIds)
            ->where(fn ($q) => $q->whereNull('joined_on')->orWhereDate('joined_on', '<=', $to))
            ->where(fn ($q) => $q->whereNull('left_on')->orWhereDate('left_on', '>=', $from))->orderBy('id')->get() as $member) {
            $members[$member->user_id][] = [max($from, $member->joined_on?->toDateString() ?? $from), min($to, $member->left_on?->toDateString() ?? $to)];
        }

        return $members;
    }

    public function projectIds(User $user): array
    {
        return Lists::strings($this->current($user)->distinct()->pluck('project_id'));
    }

    public function holding(?string $projectId, array $projectRoleIds): array
    {
        return Lists::strings($this->today()->when($projectId !== null, fn ($q) => $q->where('project_id', $projectId))->whereIn('project_role_id', $projectRoleIds)->distinct()->pluck('user_id'));
    }

    public function entrusted(?string $userId = null, ?array $projectIds = null, ?string $projectRoleId = null): array
    {
        $places = $this->today()->where('added_in_project', false)
            ->when($userId !== null, fn ($q) => $q->where('user_id', $userId))
            ->when($projectIds !== null, fn ($q) => $q->whereIn('project_id', $projectIds ?? []))
            ->when($projectRoleId !== null, fn ($q) => $q->where('project_role_id', $projectRoleId));

        return array_values($places->distinct()->get(['project_id', 'user_id'])->map(fn (ProjectMember $m): array => ['project' => $m->project_id, 'user' => $m->user_id])->all());
    }

    /** @return list<string> */
    private function ids(User $user, ?string $projectId): array
    {
        $query = $this->current($user);
        if ($projectId !== null) {
            $query->where('project_id', $projectId);
        }

        return Lists::strings($query->distinct()->pluck('project_role_id'));
    }

    /** @return Builder<ProjectMember> memberships of the user that count today */
    private function current(User $user): Builder
    {
        return $this->today()->where('user_id', $user->id);
    }

    /** @return Builder<ProjectMember> memberships that count today */
    private function today(): Builder
    {
        $today = now($this->tenant->current()->timezone)->toDateString();

        return ProjectMember::query()
            ->where(fn ($q) => $q->whereNull('joined_on')->orWhereDate('joined_on', '<=', $today))
            ->where(fn ($q) => $q->whereNull('left_on')->orWhereDate('left_on', '>=', $today));
    }
}
