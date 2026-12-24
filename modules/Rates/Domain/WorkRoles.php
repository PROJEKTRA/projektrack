<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Rates\Domain;

use App\Audit\AuditLog;
use App\Models\User;
use App\Support\Lists;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Projects\Contracts\ProjectDirectory;
use Modules\Rates\Contracts\JobRoleUse;

/**
 * The work roles with who holds them and what names them, and the deletion of a role
 * without history (S-1746). Rates answers for its own tables, other modules through JobRoleUse.
 *
 * @phpstan-type Person array{id: string, user_id: string, user: string, valid_from: string, valid_to: string|null}
 * @phpstan-type InProject array{id: string, project_id: string, project: string, user_id: string, user: string}
 * @phpstan-type Row array{id: string, name: string, retired: bool, deletable: bool, people: list<Person>, projects: list<InProject>, work_packages: int, use: array<string, int>}
 */
final class WorkRoles
{
    public function __construct(private readonly AuditLog $audit) {}

    /** @return list<Row> by name */
    public function overview(ProjectDirectory $projects, User $viewer): array
    {
        $roles = JobRole::query()->orderBy('name')->orderBy('id')->get();
        $ids = Lists::strings($roles->pluck('id'));
        $people = UserJobRole::query()->whereIn('job_role_id', $ids)->orderByDesc('valid_from')->orderBy('id')->get();
        $inProjects = ProjectJobRole::query()->whereIn('job_role_id', $ids)->whereNull('removed_at')->orderBy('id')->get();
        $users = User::query()->whereIn('id', [...$people->pluck('user_id')->all(), ...$inProjects->pluck('user_id')->all()])->pluck('name', 'id');
        $names = $projects->projects(Lists::strings($inProjects->pluck('project_id')->unique()->values()));
        $user = function (string $id) use ($users): string {
            $name = $users->get($id);

            return is_string($name) ? $name : '';
        };
        $held = [];
        foreach ($people as $row) {
            $held[$row->job_role_id][] = self::period($row);
        }
        $history = $this->history($ids, $held, $this->everIn($ids));
        $costs = $viewer->can('rates.view_cost');
        $costRules = $costs ? [] : $this->costRules($ids);
        $assigned = [];
        foreach ($this->uses() as $use) {
            foreach ($use->assignments($ids) as $role => $kinds) {
                $assigned[$role] = ($assigned[$role] ?? 0) + ($kinds['work_packages'] ?? 0);
            }
        }
        $rows = [];
        foreach ($roles as $role) {
            $ofRole = [];
            foreach ($people->where('job_role_id', $role->id) as $row) {
                $ofRole[] = ['id' => $row->id, 'user_id' => $row->user_id, 'user' => $user($row->user_id), 'valid_from' => $row->valid_from->toDateString(), 'valid_to' => $row->valid_to?->toDateString()];
            }
            $working = [];
            foreach ($inProjects->where('job_role_id', $role->id) as $row) {
                $working[] = ['id' => $row->id, 'project_id' => $row->project_id, 'project' => $names[$row->project_id]['name'] ?? '', 'user_id' => $row->user_id, 'user' => $user($row->user_id)];
            }
            usort($working, fn (array $a, array $b): int => [$a['project'], $a['user'], $a['id']] <=> [$b['project'], $b['user'], $b['id']]);
            // Who may not see costs is not told how many cost rates there are; the role stays kept all the same.
            $use = $history[$role->id] ?? [];
            if (isset($use['rates']) && ($use['rates'] -= $costRules[$role->id] ?? 0) <= 0) {
                unset($use['rates']);
            }
            $rows[] = [
                'id' => $role->id, 'name' => $role->name, 'retired' => $role->retired_at !== null, 'deletable' => ! isset($history[$role->id]),
                'people' => $ofRole, 'projects' => $working, 'work_packages' => $assigned[$role->id] ?? 0, 'use' => $use,
            ];
        }

        return $rows;
    }

    /**
     * Delete a role that nothing with history names; its assignments to people, projects and work
     * packages go with it.
     *
     * @return array<string, int> how many assignments of each kind were removed
     *
     * @throws ValidationException the role has history
     */
    public function delete(string $id, User $actor): array
    {
        $found = JobRole::query()->findOrFail(strtolower($id));
        // Read before the transaction: its first read has to be a locking one.
        $holders = $this->holders($found->id);

        return DB::transaction(function () use ($found, $holders, $actor): array {
            // People first, then the role, as an assignment takes them. Whoever holds the role is locked,
            // so no booking, timer or approval of theirs names it while this runs.
            $this->lock($holders);
            $role = JobRole::query()->whereKey($found->id)->lockForUpdate()->firstOrFail();
            $people = UserJobRole::query()->where('job_role_id', $role->id)->lockForUpdate()->get();
            $inProjects = ProjectJobRole::query()->where('job_role_id', $role->id)->lockForUpdate()->get();
            $this->lock(array_values(array_diff(Lists::strings([...$people->pluck('user_id'), ...$inProjects->pluck('user_id')]), $holders)));

            $held = $people->isEmpty() ? [] : [$role->id => array_values($people->map(self::period(...))->all())];
            $history = $this->history([$role->id], $held, $this->everIn([$role->id]))[$role->id] ?? [];
            if ($history !== []) {
                // Who may not see costs learns neither how many cost rates there are nor that there are any.
                if (! $actor->can('rates.view_cost') && isset($history['rates']) && ($history['rates'] -= $this->costRules([$role->id])[$role->id] ?? 0) <= 0) {
                    unset($history['rates']);
                }
                if ($history === []) {
                    throw ValidationException::withMessages(['role' => __('rates:errors.role_in_use_hidden')]);
                }
                $where = [];
                foreach ($history as $kind => $count) {
                    $where[] = __("rates:roles.used.{$kind}", ['count' => $count]);
                }

                throw ValidationException::withMessages(['role' => __('rates:errors.role_in_use', ['use' => implode(', ', $where)])]);
            }

            $removed = [
                'people' => Lists::strings($people->pluck('id')),
                'projects' => Lists::strings($inProjects->pluck('id')),
            ];
            foreach ($this->uses() as $use) {
                $removed = [...$removed, ...$use->release($role->id)];
            }
            UserJobRole::query()->where('job_role_id', $role->id)->delete();
            ProjectJobRole::query()->where('job_role_id', $role->id)->delete();
            $counts = array_map(count(...), $removed);
            $this->audit->record('rates.job_role.deleted', $role, ['name' => $role->name, 'counts' => $counts, 'removed' => $removed], $actor);
            $role->delete();

            return $counts;
        }, 3);
    }

    /** @return list<string> ids of the people who have or had the role, alone or in a project */
    private function holders(string $roleId): array
    {
        return array_values(array_unique(Lists::strings([
            ...UserJobRole::query()->where('job_role_id', $roleId)->pluck('user_id'),
            ...ProjectJobRole::query()->where('job_role_id', $roleId)->pluck('user_id'),
        ])));
    }

    /** @param list<string> $userIds */
    private function lock(array $userIds): void
    {
        User::query()->whereIn('id', $userIds)->orderBy('id')->lockForUpdate()->get(['id', 'tenant_id']);
    }

    /** @return array{user_id: string, from: string, to: string|null} */
    private static function period(UserJobRole $row): array
    {
        return ['user_id' => $row->user_id, 'from' => $row->valid_from->toDateString(), 'to' => $row->valid_to?->toDateString()];
    }

    /**
     * @param  list<string>  $roleIds
     * @param  array<string, list<array{user_id: string, from: string, to: string|null}>>  $held
     * @param  array<string, list<array{user_id: string, project_id: string}>>  $inProjects
     * @return array<string, array<string, int>> role id => kind => how many
     */
    private function history(array $roleIds, array $held, array $inProjects): array
    {
        $counts = [];
        // A rate of the role itself, or one that holds for it only; sales or cost, running or ended.
        $rules = RateRule::query()->where(fn (Builder $q) => $q->whereIn('job_role_id', $roleIds)
            ->orWhere(fn (Builder $own) => $own->where('scope', 'job_role')->whereIn('scope_id', $roleIds)))->get();
        foreach ($rules as $rule) {
            $role = $rule->job_role_id ?? (string) $rule->scope_id;
            $counts[$role]['rates'] = ($counts[$role]['rates'] ?? 0) + 1;
        }
        foreach ($this->uses() as $use) {
            foreach ($use->history($roleIds, $held, $inProjects) as $role => $kinds) {
                foreach ($kinds as $kind => $count) {
                    $counts[$role][$kind] = ($counts[$role][$kind] ?? 0) + $count;
                }
            }
        }

        return $counts;
    }

    /**
     * Where each role was ever given in a project, removed assignments too.
     *
     * @param  list<string>  $roleIds
     * @return array<string, list<array{user_id: string, project_id: string}>>
     */
    private function everIn(array $roleIds): array
    {
        $in = [];
        foreach (ProjectJobRole::query()->whereIn('job_role_id', $roleIds)->get() as $row) {
            $in[$row->job_role_id][] = ['user_id' => $row->user_id, 'project_id' => $row->project_id];
        }

        return $in;
    }

    /**
     * @param  list<string>  $roleIds
     * @return array<string, int> role id => how many cost rates name it
     */
    private function costRules(array $roleIds): array
    {
        $counts = [];
        foreach (RateRule::query()->where('kind', 'cost')->where(fn (Builder $q) => $q->whereIn('job_role_id', $roleIds)
            ->orWhere(fn (Builder $own) => $own->where('scope', 'job_role')->whereIn('scope_id', $roleIds)))->get() as $rule) {
            $role = $rule->job_role_id ?? (string) $rule->scope_id;
            $counts[$role] = ($counts[$role] ?? 0) + 1;
        }

        return $counts;
    }

    /** @return iterable<JobRoleUse> */
    private function uses(): iterable
    {
        /** @var iterable<JobRoleUse> $uses */
        $uses = app()->tagged(JobRoleUse::TAG);

        return $uses;
    }
}
