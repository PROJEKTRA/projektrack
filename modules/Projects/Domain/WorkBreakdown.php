<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Domain;

use App\Audit\AuditLog;
use App\Models\User;
use App\Support\Lists;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Projects\Contracts\JobRoleCatalog;
use Modules\Projects\Contracts\PackageReferences;
use Modules\Projects\Contracts\PackageUse;
use Modules\Projects\Contracts\ProjectDirectory;

/**
 * The tree of work packages of one project: order, nesting and numbering. The
 * ids never change, so everything booked on a package keeps its link.
 */
final class WorkBreakdown
{
    /** How long after a paste it can be undone, in hours (BL-102). */
    public const int UNDO_HOURS = 24;

    /** @param array<string, mixed> $values */
    public function add(Project $project, array $values, ?string $parentId): WorkPackage
    {
        return DB::transaction(function () use ($project, $values, $parentId): WorkPackage {
            $this->lock($project);
            $last = WorkPackage::query()->where('project_id', $project->id)->where('parent_id', $parentId)->max('sort_order');
            $package = WorkPackage::query()->create([...$values, 'project_id' => $project->id, 'parent_id' => $parentId, 'wbs_code' => '', 'path' => '', 'sort_order' => (is_numeric($last) ? (int) $last : 0) + 1, 'status' => 'open']);
            $this->renumber($project);

            return $package->refresh();
        }, 3);
    }

    /**
     * Several packages at once (BL-055), all or none: each row names a parent by its
     * code in this project, or none for the top level. The rows share one paste
     * identifier and are numbered in one pass. A row with an unknown parent
     * refuses the whole paste.
     *
     * @param  list<array{name: string, planned_minutes: int|null, parent_code: string|null}>  $rows
     * @return list<WorkPackage> in the order of the tree
     *
     * @throws ValidationException
     */
    public function paste(Project $project, array $rows, string $pasteId): array
    {
        return DB::transaction(function () use ($project, $rows, $pasteId): array {
            $this->lock($project);
            $parents = [];
            foreach (WorkPackage::query()->where('project_id', $project->id)->get(['id', 'wbs_code']) as $package) {
                $parents[$package->wbs_code] = $package->id;
            }
            $errors = [];
            foreach ($rows as $i => $row) {
                if ($row['parent_code'] !== null && ! isset($parents[$row['parent_code']])) {
                    $errors["rows.{$i}.parent_code"] = __('projects:errors.paste_parent');
                }
            }
            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }

            $last = [];
            $ids = [];
            foreach ($rows as $row) {
                $parentId = $row['parent_code'] === null ? null : $parents[$row['parent_code']];
                if (! isset($last[$parentId ?? ''])) {
                    $max = WorkPackage::query()->where('project_id', $project->id)->where('parent_id', $parentId)->max('sort_order');
                    $last[$parentId ?? ''] = is_numeric($max) ? (int) $max : 0;
                }
                $ids[] = WorkPackage::query()->create([
                    'name' => $row['name'], 'planned_minutes' => $row['planned_minutes'], 'billable' => true, 'project_id' => $project->id, 'parent_id' => $parentId,
                    'wbs_code' => '', 'path' => '', 'sort_order' => ++$last[$parentId ?? ''], 'status' => 'open', 'paste_id' => $pasteId,
                ])->id;
            }
            $this->renumber($project);

            return array_values(WorkPackage::query()->whereIn('id', $ids)->orderBy('path')->get()->all());
        }, 3);
    }

    /**
     * Takes back a paste (BL-055): exactly its packages, and only while nothing hangs
     * on them: no package below them that came from elsewhere, no milestone,
     * dependency, booked time, timer or recurring booking, no rate rule or service
     * report made for one of them, nothing else that refers to them. It is refused
     * after UNDO_HOURS hours and once a package was edited since the paste. Otherwise
     * nothing is removed. Returns the ids and the codes the packages had.
     *
     * @return array{ids: list<string>, codes: list<string>}
     *
     * @throws ValidationException
     */
    public function undoPaste(Project $project, string $pasteId): array
    {
        return DB::transaction(function () use ($project, $pasteId): array {
            $this->lock($project);
            // The first read of the transaction, and a locking one: a timer or recurring booking that is started
            // meanwhile waits for it (or is seen by the use check below), so it is not removed with the packages.
            $batch = WorkPackage::query()->where('project_id', $project->id)->where('paste_id', $pasteId)->orderBy('path')->lockForUpdate()->get();
            abort_if($batch->isEmpty(), 404);
            $ids = Lists::strings($batch->pluck('id'));
            $refuse = fn (string $message): ValidationException => ValidationException::withMessages(['paste_id' => $message]);

            $limit = now()->subHours(self::UNDO_HOURS);
            if ($batch->contains(fn (WorkPackage $p): bool => $p->created_at->lt($limit))) {
                throw $refuse(__('projects:errors.paste_expired', ['hours' => self::UNDO_HOURS]));
            }
            if ($batch->contains(fn (WorkPackage $p): bool => ! $p->updated_at->equalTo($p->created_at))) {
                throw $refuse(__('projects:errors.paste_edited'));
            }

            $linked = array_map(fn (string $id): string => "package:{$id}", $ids);
            if (WorkPackage::query()->whereIn('parent_id', $ids)->where(fn ($q) => $q->whereNull('paste_id')->orWhere('paste_id', '!=', $pasteId))->exists()
                || Milestone::query()->whereIn('work_package_id', $ids)->exists()
                || PlanDependency::query()->where('project_id', $project->id)->where(fn ($q) => $q->whereIn('predecessor', $linked)->orWhereIn('successor', $linked))->exists()
                || app(PackageUse::class)->used($ids) !== []) {
                throw $refuse(__('projects:errors.paste_used'));
            }
            // Records without a foreign key to a package: nothing else would refuse the removal.
            foreach (app()->tagged(PackageReferences::TAG) as $references) {
                /** @var PackageReferences $references */
                $reason = $references->reason($ids);
                if ($reason !== null) {
                    throw $refuse($reason === 'rates' ? __('projects:errors.paste_rates') : ($reason === 'reports' ? __('projects:errors.paste_reports') : __('projects:errors.paste_used')));
                }
            }

            try {
                WorkPackageAssignee::query()->whereIn('work_package_id', $ids)->delete();
                WorkPackageRole::query()->whereIn('work_package_id', $ids)->delete();
                // The packages below first: a parent is only removed once its children are gone.
                foreach ($batch->reverse() as $package) {
                    $package->delete();
                }
            } catch (QueryException $e) {
                // Something of another module refers to a package (a task, an allocated purchase): the database refuses.
                if (! str_starts_with((string) $e->getCode(), '23')) {
                    throw $e;
                }

                throw $refuse(__('projects:errors.paste_used'));
            }
            $this->renumber($project);

            return ['ids' => $ids, 'codes' => Lists::strings($batch->pluck('wbs_code'))];
        }, 3);
    }

    /**
     * What a person saw of the order of the packages, new and removed ones included.
     *
     * @param  Collection<int, WorkPackage>  $packages  all of a project
     */
    public static function order(Collection $packages): string
    {
        return hash('sha256', $packages->sortBy('id')->map(fn (WorkPackage $p): string => "{$p->id}|{$p->parent_id}|{$p->sort_order}")->implode("\n"));
    }

    /**
     * Move a package under a parent (null: top level) at a place among its
     * siblings, counted from 0.
     *
     * @param  string|null  $seen  order() as the person saw it; refused when somebody moved one since
     */
    public function move(Project $project, WorkPackage $package, ?string $parentId, int $place, ?string $seen = null, ?User $actor = null): void
    {
        DB::transaction(function () use ($project, $package, $parentId, $place, $seen, $actor): void {
            $this->lock($project);
            if ($seen !== null && ! hash_equals(self::order(WorkPackage::query()->where('project_id', $project->id)->get()), $seen)) {
                throw ValidationException::withMessages(['seen' => __('projects:errors.wbs_moved')]);
            }
            for ($id = $parentId; $id !== null; $id = WorkPackage::query()->findOrFail($id)->parent_id) {
                if ($id === $package->id) {
                    throw ValidationException::withMessages(['parent_id' => __('projects:errors.wbs_cycle')]);
                }
            }

            // As it is now, and not as it was before somebody else moved it.
            $package->refresh();
            $from = ['parent_id' => $package->parent_id, 'code' => $package->wbs_code];
            $siblings = WorkPackage::query()->where('project_id', $project->id)->where('parent_id', $parentId)->whereKeyNot($package->id)->orderBy('sort_order')->orderBy('id')->get()->all();
            array_splice($siblings, max(0, min($place, count($siblings))), 0, [$package]);
            $package->parent_id = $parentId;
            foreach ($siblings as $i => $sibling) {
                $sibling->sort_order = $i + 1;
                $sibling->save();
            }
            $this->renumber($project);
            app(AuditLog::class)->record('projects.work_package.moved', $package, ['from' => $from, 'to' => ['parent_id' => $parentId, 'code' => $package->refresh()->wbs_code]], $actor);
        }, 3);
    }

    /**
     * Owner and assignees of a package (S-0942); each must be a member of the
     * project. Returns the names of what changed: owner_id, assignee_ids.
     *
     * @param  list<string>  $assigneeIds
     * @param  list<string>|null  $roleIds  work roles of the package (S-1710); null leaves them as they are
     * @return list<string>
     *
     * @throws ValidationException
     */
    public function people(WorkPackage $package, ?string $ownerId, array $assigneeIds, ?array $roleIds = null): array
    {
        return DB::transaction(function () use ($package, $ownerId, $assigneeIds, $roleIds): array {
            // One change of the people of a package at a time, and the members as they are under the lock.
            WorkPackage::query()->whereKey($package->id)->lockForUpdate()->firstOrFail();
            $members = app(Memberships::class)->memberIds($package->project_id);
            if ($ownerId !== null && ! in_array($ownerId, $members, true)) {
                throw ValidationException::withMessages(['owner_id' => __('projects:errors.not_member')]);
            }
            if (array_diff($assigneeIds, $members) !== []) {
                throw ValidationException::withMessages(['assignee_ids' => __('projects:errors.not_member')]);
            }

            $changed = [];
            if ($package->owner_id !== $ownerId) {
                $package->forceFill(['owner_id' => $ownerId])->save();
                $changed[] = 'owner_id';
            }
            $before = $this->assigneeIds($package->id);
            $assigneeIds = array_values(array_unique($assigneeIds));
            $gone = array_diff($before, $assigneeIds);
            $new = array_diff($assigneeIds, $before);
            if ($gone !== []) {
                WorkPackageAssignee::query()->where('work_package_id', $package->id)->whereIn('user_id', $gone)->delete();
            }
            foreach ($new as $userId) {
                WorkPackageAssignee::query()->create(['work_package_id' => $package->id, 'user_id' => $userId]);
            }
            if ($gone !== [] || $new !== []) {
                $changed[] = 'assignee_ids';
            }
            if ($roleIds !== null && $this->setRoles($package, $roleIds)) {
                $changed[] = 'role_ids';
            }

            return $changed;
        }, 3);
    }

    /**
     * Puts one person on a package beside those who are there; anybody who is there already stays (S-1926).
     *
     * @return bool whether the person is new there
     *
     * @throws ValidationException when the person is not a member of the project
     */
    public function assign(WorkPackage $package, string $userId): bool
    {
        return DB::transaction(function () use ($package, $userId): bool {
            WorkPackage::query()->whereKey($package->id)->lockForUpdate()->firstOrFail();
            if (! in_array($userId, app(Memberships::class)->memberIds($package->project_id), true)) {
                throw ValidationException::withMessages(['user_id' => __('projects:errors.not_member')]);
            }

            return WorkPackageAssignee::query()->firstOrCreate(['work_package_id' => $package->id, 'user_id' => $userId])->wasRecentlyCreated;
        }, 3);
    }

    /** @return list<string> role ids, in a stable order */
    public function roleIds(string $packageId): array
    {
        return app(ProjectDirectory::class)->packageRoles($packageId);
    }

    /**
     * @param  list<string>  $roleIds
     * @return bool whether the roles changed
     *
     * @throws ValidationException a role the rates module does not know
     */
    private function setRoles(WorkPackage $package, array $roleIds): bool
    {
        $roleIds = array_values(array_unique($roleIds));
        $known = array_column(app(JobRoleCatalog::class)->options(), 'id');
        $before = $this->roleIds($package->id);
        // A role that is already on the package may stay, also one the rates module no longer lists.
        if (array_diff($roleIds, $known, $before) !== []) {
            throw ValidationException::withMessages(['role_ids' => __('projects:errors.unknown_role')]);
        }
        $gone = array_diff($before, $roleIds);
        $new = array_values(array_diff($roleIds, $before));
        // Held until the end, so none of them is deleted while the package takes it (S-1746).
        if ($new !== [] && count(app(JobRoleCatalog::class)->hold($new)) !== count($new)) {
            throw ValidationException::withMessages(['role_ids' => __('projects:errors.unknown_role')]);
        }
        if ($gone !== []) {
            WorkPackageRole::query()->where('work_package_id', $package->id)->whereIn('job_role_id', $gone)->delete();
        }
        foreach ($new as $id) {
            WorkPackageRole::query()->create(['work_package_id' => $package->id, 'job_role_id' => $id]);
        }

        return $gone !== [] || $new !== [];
    }

    /** @return list<string> user ids, in a stable order */
    public function assigneeIds(string $packageId): array
    {
        return Lists::strings(WorkPackageAssignee::query()->where('work_package_id', $packageId)->orderBy('user_id')->pluck('user_id'));
    }

    /**
     * A user who is no longer a member of the project owns and works on none of
     * its packages any more (S-0942).
     */
    public function release(string $projectId, string $userId): void
    {
        if (in_array($userId, app(Memberships::class)->memberIds($projectId), true)) {
            return;
        }
        // Waits for a change of owner or assignees that is running (people()), so it is released after it.
        WorkPackage::query()->where('project_id', $projectId)->lockForUpdate()->pluck('id');
        $packages = WorkPackage::query()->where('project_id', $projectId)->select('id');
        WorkPackage::query()->where('project_id', $projectId)->where('owner_id', $userId)->update(['owner_id' => null]);
        WorkPackageAssignee::query()->whereIn('work_package_id', $packages)->where('user_id', $userId)->delete();
    }

    /** One change of the tree at a time per project. */
    private function lock(Project $project): void
    {
        Project::query()->whereKey($project->id)->lockForUpdate()->firstOrFail();
    }

    private function renumber(Project $project): void
    {
        /** @var array<string, list<WorkPackage>> $children */
        $children = [];
        foreach (WorkPackage::query()->where('project_id', $project->id)->orderBy('sort_order')->orderBy('id')->get() as $package) {
            $children[$package->parent_id ?? ''][] = $package;
        }
        $this->number($children, '', '', '', 1);
    }

    /** @param array<string, list<WorkPackage>> $children */
    private function number(array $children, string $parent, string $code, string $path, int $depth): void
    {
        if ($depth > WorkPackage::MAX_DEPTH && isset($children[$parent])) {
            throw ValidationException::withMessages(['parent_id' => __('projects:errors.wbs_depth')]);
        }
        foreach ($children[$parent] ?? [] as $i => $package) {
            $package->wbs_code = $code.($i + 1);
            $package->path = $path.sprintf('%04d', $i + 1);
            // A new number is no edit of the package: updated_at stays what the user last changed (BL-102).
            $package->timestamps = false;
            $package->save();
            $this->number($children, $package->id, $package->wbs_code.'.', $package->path.'/', $depth + 1);
        }
    }
}
