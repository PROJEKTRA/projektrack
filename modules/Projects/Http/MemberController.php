<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Http;

use App\Audit\AuditLog;
use App\Authorization\Permissions;
use App\Authorization\RoleManager;
use App\Http\Controllers\Controller;
use App\Models\ProjectRole;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Projects\Domain\Members;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\WorkBreakdown;

class MemberController extends Controller
{
    public function store(Request $request, string $project, Members $members): RedirectResponse
    {
        $actor = $this->currentUser($request);
        $model = Project::query()->findOrFail($project);
        $request->validate(['user_id' => ['required', 'ulid'], 'project_role_id' => ['required', 'ulid']]);
        $user = User::query()->findOrFail($request->string('user_id')->toString());
        $role = ProjectRole::query()->findOrFail($request->string('project_role_id')->toString());
        abort_unless($members->mayGive($actor, $model->id, $role), 403);

        // A leaver joins no project (BL-071).
        if ($user->deactivated_at !== null) {
            throw ValidationException::withMessages(['user_id' => __('projects:errors.member_inactive')]);
        }
        if (ProjectMember::query()->where('project_id', $model->id)->where('user_id', $user->id)->where('project_role_id', $role->id)->exists()) {
            throw ValidationException::withMessages(['user_id' => __('projects:errors.member_exists')]);
        }
        $members->add($model, $user, $role, $actor);

        return to_route('projects.show', $project);
    }

    public function destroy(Request $request, string $project, string $member, AuditLog $audit, Permissions $permissions, RoleManager $roles, Members $members): RedirectResponse
    {
        $actor = $this->currentUser($request);
        $model = Project::query()->findOrFail($project);
        $row = ProjectMember::query()->where('project_id', $model->id)->findOrFail($member);
        abort_unless($members->mayGive($actor, $model->id, ProjectRole::query()->findOrFail($row->project_role_id)), 403);
        DB::transaction(function () use ($row, $model, $audit, $actor, $permissions, $roles): void {
            $audit->record('projects.member.removed', $row, ['project' => $model->number, 'user' => $row->user_id], $actor);
            $row->delete();
            // A user who left the team owns and works on none of its packages (S-0942).
            app(WorkBreakdown::class)->release($model->id, $row->user_id);
            $permissions->flush();
            $roles->refreshUserType(User::query()->findOrFail($row->user_id));
        });

        return to_route('projects.show', $project);
    }
}
