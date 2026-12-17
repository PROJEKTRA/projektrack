<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Timesheets\Http;

use App\Authorization\Permissions;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Projects\Contracts\ProjectDirectory;
use Modules\Timesheets\Contracts\BookingRoles;
use Modules\Timesheets\Contracts\RatesSetByHand;
use Modules\Timesheets\Domain\TimeEntry;
use Modules\Timesheets\Domain\Timesheets;

/**
 * Submitted time the user may decide on (S-0947). Never the own.
 */
class ApprovalController extends Controller
{
    public function index(Request $request, Timesheets $timesheets, ProjectDirectory $projects, Permissions $permissions): Response
    {
        $user = $this->currentUser($request);
        abort_unless(in_array('timesheets.approve', $permissions->anywhere($user), true), 403);
        $entries = $timesheets->pendingFor($user)->orderBy('user_id')->orderBy('work_date')->orderBy('id')->limit(500)->get();
        $names = User::query()->whereIn('id', $entries->pluck('user_id')->unique()->values())->get()->keyBy('id');
        $packages = $projects->workPackages(array_values($entries->map(fn (TimeEntry $e): string => $e->work_package_id)->unique()->all()));

        $byHand = array_flip(app(RatesSetByHand::class)->among(array_values($entries->map(fn (TimeEntry $e): string => $e->id)->all())));

        // Which job it was changes the price, so the approver sees its name (BL-113).
        // Time without one is priced at the main job when approved.
        $roles = app(BookingRoles::class);
        $main = [];
        foreach ($entries as $e) {
            // Asked once per person and project, also where there is no job.
            if (! array_key_exists("{$e->user_id}:{$e->project_id}", $main)) {
                $main["{$e->user_id}:{$e->project_id}"] = $roles->of($e->user_id, $e->project_id)[0]['id'] ?? null;
            }
        }
        $jobOf = fn (TimeEntry $e): ?string => $e->job_role_id ?? $main["{$e->user_id}:{$e->project_id}"];
        $jobs = $roles->names($entries->map($jobOf)->all());

        return Inertia::render('Timesheets::Approvals', [
            'entries' => $entries->map(fn (TimeEntry $e): array => [
                ...$e->only(['id', 'duration_minutes', 'billable_minutes', 'description']),
                'date' => $e->work_date->toDateString(),
                'user' => $names->get($e->user_id)->name ?? '',
                'package' => ($packages[$e->work_package_id]['code'] ?? '').' '.($packages[$e->work_package_id]['name'] ?? ''),
                'project' => $packages[$e->work_package_id]['project'] ?? '',
                'rate_by_hand' => isset($byHand[$e->id]),
                'role' => $jobs[$jobOf($e) ?? ''] ?? null,
            ])->all(),
        ]);
    }

    public function decide(Request $request, Timesheets $timesheets, Permissions $permissions): RedirectResponse
    {
        $user = $this->currentUser($request);
        abort_unless(in_array('timesheets.approve', $permissions->anywhere($user), true), 403);
        /** @var array{ids: list<string>, decision: string, reason?: string|null} $data */
        $data = Validator::make($request->all(), [
            'ids' => ['required', 'list', 'min:1', 'max:500'],
            'ids.*' => ['ulid'],
            'decision' => ['required', Rule::in(['approve', 'reject'])],
            'reason' => ['nullable', 'required_if:decision,reject', 'string', 'max:500'],
        ])->validate();

        $count = $data['decision'] === 'approve' ? $timesheets->approve($user, $data['ids']) : $timesheets->reject($user, $data['ids'], $data['reason'] ?? '');
        Inertia::flash('toast', ['type' => 'success', 'message' => __('timesheets:decided', ['count' => $count])]);

        return to_route('timesheets.approvals.index');
    }
}
