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
use App\Users\OwnApproval;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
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
        $members->join($model, $request->string('user_id')->toString(), $request->string('project_role_id')->toString(), $actor);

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
            app(OwnApproval::class)->settle();
            $row->delete();
            // A user who left the team owns and works on none of its packages (S-0942).
            app(WorkBreakdown::class)->release($model->id, $row->user_id);
            $permissions->flush();
            $roles->refreshUserType(User::query()->findOrFail($row->user_id));
        });

        return to_route('projects.show', $project);
    }
}
