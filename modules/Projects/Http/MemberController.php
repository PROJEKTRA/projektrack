<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Http;

use App\Api\ApiOperation;
use App\Audit\AuditLog;
use App\Authorization\Permissions;
use App\Authorization\RoleManager;
use App\Http\Controllers\Controller;
use App\Models\ProjectRole;
use App\Models\User;
use App\Users\OwnApproval;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Modules\Projects\Domain\Members;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\WorkBreakdown;

class MemberController extends Controller
{
    public function store(Request $request, string $project, Members $members): RedirectResponse
    {
        $this->add($request, $project, $members);

        return to_route('projects.show', $project);
    }

    #[ApiOperation(summary: 'Add a person to a project with a project role. Nobody gives a role that holds more than they have in the project themselves (403); a person who has left, or who has the role already, is refused.', scope: 'projects:write', permission: 'projects.members.manage,project', response: ['type' => 'object', 'required' => ['id'], 'properties' => ['id' => ['type' => 'string', 'description' => 'Of the membership, to take it away again.']]], status: 201, request: ['type' => 'object', 'required' => ['user_id', 'project_role_id'], 'properties' => ['user_id' => ['type' => 'string'], 'project_role_id' => ['type' => 'string']]], tag: 'projects')]
    public function apiStore(Request $request, string $project, Members $members): JsonResponse
    {
        return response()->json(['id' => $this->add($request, $project, $members)], 201);
    }

    private function add(Request $request, string $project, Members $members): string
    {
        $actor = $this->currentUser($request);
        $model = Project::query()->findOrFail($project);
        $request->validate(['user_id' => ['required', 'ulid'], 'project_role_id' => ['required', 'ulid']]);
        $members->join($model, $request->string('user_id')->toString(), $request->string('project_role_id')->toString(), $actor);

        return ProjectMember::query()->where('project_id', $model->id)->where('user_id', strtolower($request->string('user_id')->toString()))->where('project_role_id', strtolower($request->string('project_role_id')->toString()))->firstOrFail()->id;
    }

    public function destroy(Request $request, string $project, string $member, AuditLog $audit, Permissions $permissions, RoleManager $roles, Members $members): RedirectResponse
    {
        $this->remove($request, $project, $member, $audit, $permissions, $roles, $members);

        return to_route('projects.show', $project);
    }

    #[ApiOperation(summary: 'Take a project role away from a person. Somebody who leaves the project owns and works on none of its packages any more.', scope: 'projects:write', permission: 'projects.members.manage,project', status: 204, tag: 'projects', invalid: true)]
    public function apiDestroy(Request $request, string $project, string $member, AuditLog $audit, Permissions $permissions, RoleManager $roles, Members $members): Response
    {
        $this->remove($request, $project, $member, $audit, $permissions, $roles, $members);

        return response()->noContent();
    }

    private function remove(Request $request, string $project, string $member, AuditLog $audit, Permissions $permissions, RoleManager $roles, Members $members): void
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
    }
}
