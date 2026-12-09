<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Domain;

use App\Support\Lists;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The tree of work packages of one project: order, nesting and numbering. The
 * ids never change, so everything booked on a package keeps its link.
 */
final class WorkBreakdown
{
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
     * Move a package under a parent (null: top level) at a place among its
     * siblings, counted from 0.
     */
    public function move(Project $project, WorkPackage $package, ?string $parentId, int $place): void
    {
        DB::transaction(function () use ($project, $package, $parentId, $place): void {
            $this->lock($project);
            for ($id = $parentId; $id !== null; $id = WorkPackage::query()->findOrFail($id)->parent_id) {
                if ($id === $package->id) {
                    throw ValidationException::withMessages(['parent_id' => __('projects:errors.wbs_cycle')]);
                }
            }

            $siblings = WorkPackage::query()->where('project_id', $project->id)->where('parent_id', $parentId)->whereKeyNot($package->id)->orderBy('sort_order')->orderBy('id')->get()->all();
            array_splice($siblings, max(0, min($place, count($siblings))), 0, [$package]);
            $package->parent_id = $parentId;
            foreach ($siblings as $i => $sibling) {
                $sibling->sort_order = $i + 1;
                $sibling->save();
            }
            $this->renumber($project);
        }, 3);
    }

    /**
     * Owner and assignees of a package (S-0942); each must be a member of the
     * project. Returns the names of what changed: owner_id, assignee_ids.
     *
     * @param  list<string>  $assigneeIds
     * @return list<string>
     *
     * @throws ValidationException
     */
    public function people(WorkPackage $package, ?string $ownerId, array $assigneeIds): array
    {
        return DB::transaction(function () use ($package, $ownerId, $assigneeIds): array {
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

            return $changed;
        }, 3);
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
            $package->save();
            $this->number($children, $package->id, $package->wbs_code.'.', $package->path.'/', $depth + 1);
        }
    }
}
