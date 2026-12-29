<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Http;

use App\Http\Controllers\Controller;
use App\I18n\Formats;
use App\I18n\TenantLanguages;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as Download;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Projects\Domain\Milestone;
use Modules\Projects\Domain\Plan;
use Modules\Projects\Domain\PlanDependency;
use Modules\Projects\Domain\PlanSheet;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\WorkPackage;

/**
 * The plan of a project as a chart over time (PRD-GANTT-01, PRD-GANTT-02,
 * PRD-GANTT-06, PRD-GANTT-08).
 */
class PlanController extends Controller
{
    public function show(Request $request, string $project, Plan $plan): Response
    {
        $model = Project::query()->findOrFail($project);

        return Inertia::render('Projects::Plan', [
            'project' => $model->only(['id', 'name', 'number']),
            ...$plan->read($model, $this->currentUser($request)),
            'milestones' => Milestone::query()->where('project_id', $model->id)->get()->keyBy('id')->map(fn (Milestone $m): array => $m->only(['name', 'work_package_id', 'status', 'billing_relevant'])),
            'today' => $this->today(),
        ]);
    }

    public function plan(Request $request, string $project, string $type, string $item, Plan $plan): RedirectResponse
    {
        self::shift($request, $project, $type, $item, $plan, $this->currentUser($request));

        return back();
    }

    public function storeMilestone(Request $request, string $project, Plan $plan): RedirectResponse
    {
        self::milestone($request, $project, null, $plan, $this->currentUser($request));

        return back();
    }

    public function updateMilestone(Request $request, string $project, string $milestone, Plan $plan): RedirectResponse
    {
        self::milestone($request, $project, $milestone, $plan, $this->currentUser($request));

        return back();
    }

    public function destroyMilestone(Request $request, string $project, string $milestone, Plan $plan): RedirectResponse
    {
        $plan->dropMilestone(Project::query()->findOrFail($project), $milestone, $this->currentUser($request));

        return back();
    }

    public function link(Request $request, string $project, Plan $plan): RedirectResponse
    {
        self::connect($request, $project, $plan, $this->currentUser($request));

        return back();
    }

    public function unlink(Request $request, string $project, string $link, Plan $plan): RedirectResponse
    {
        $plan->unlink(Project::query()->findOrFail($project), $link, $this->currentUser($request));

        return back();
    }

    public function export(Request $request, string $project, Plan $plan, PlanSheet $sheet, Formats $formats): Download
    {
        return self::file($request, $project, $this->currentUser($request), $plan, $sheet, $formats);
    }

    /** Shared by the page and the API: without tasks where a token may not read them. */
    public static function file(Request $request, string $project, User $user, Plan $plan, PlanSheet $sheet, Formats $formats, bool $tasks = true): Download
    {
        $model = Project::query()->findOrFail($project);
        $request->validate(['paper' => ['required', Rule::in(array_keys(PlanSheet::PAPERS))], 'landscape' => ['required', 'boolean']]);
        ['items' => $items, 'links' => $links] = $plan->read($model, $user, $tasks);
        $bytes = $sheet->pdf($model->name, $items, $links, $request->string('paper')->toString(), $request->boolean('landscape'), self::today(), app(TenantLanguages::class)->official(app()->getLocale()), $formats->forDocuments($user)->locale);
        $name = Str::slug($model->number.' '.$model->name).'.pdf';

        return response($bytes, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => "attachment; filename=\"{$name}\"", 'Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff']);
    }

    public static function shift(Request $request, string $project, string $type, string $item, Plan $plan, User $user): void
    {
        $request->validate(['start' => ['nullable', 'date_format:Y-m-d'], 'end' => ['nullable', 'date_format:Y-m-d']]);
        $day = fn (string $key): ?string => $request->filled($key) ? $request->string($key)->toString() : null;
        $plan->plan(Project::query()->findOrFail($project), $type, strtolower($item), $day('start'), $day('end'), $user);
    }

    public static function milestone(Request $request, string $project, ?string $id, Plan $plan, User $user): Milestone
    {
        $model = Project::query()->findOrFail($project);
        if (is_string($request->input('work_package_id'))) {
            $request->merge(['work_package_id' => strtolower($request->input('work_package_id'))]);
        }
        /** @var array<string, mixed> $values */
        $values = $request->validate([
            'name' => ['required', 'string', 'max:191'],
            'due_date' => ['required', 'date_format:Y-m-d'],
            'status' => ['sometimes', Rule::in(Milestone::STATUSES)],
            'billing_relevant' => ['sometimes', 'boolean'],
            'work_package_id' => ['sometimes', 'nullable', 'ulid', function (string $attribute, mixed $value, callable $fail) use ($model): void {
                if (! WorkPackage::query()->where('project_id', $model->id)->whereKey($value)->exists()) {
                    $fail(__('projects:errors.plan_item'));
                }
            }],
        ]);

        return $plan->milestone($model, $values, $id === null ? null : strtolower($id), $user);
    }

    public static function connect(Request $request, string $project, Plan $plan, User $user): PlanDependency
    {
        $item = ['required', 'string', 'max:60', 'regex:/\A[a-z]+:[0-9a-z]{26}\z/'];
        $request->validate(['from' => $item, 'to' => $item, 'kind' => ['required', Rule::in(PlanDependency::KINDS)], 'lag' => ['sometimes', 'integer', 'between:-'.PlanDependency::MAX_LAG.','.PlanDependency::MAX_LAG]]);

        return $plan->link(Project::query()->findOrFail($project), $request->string('from')->toString(), $request->string('to')->toString(), $request->string('kind')->toString(), $request->integer('lag'), $user);
    }

    private static function today(): string
    {
        return now()->setTimezone(app(TenantContext::class)->current()->timezone)->toDateString();
    }
}
