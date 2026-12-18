<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Http;

use App\Audit\AuditLog;
use App\Http\Controllers\Controller;
use App\I18n\Formats;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\StatusReport;
use Modules\Projects\Domain\StatusReportPdf;
use Modules\Projects\Domain\StatusReports;

/**
 * The status reports of a project (BL-060). The route middleware holds the
 * rights: projects.view to read, projects.reports.manage to write and
 * projects.reports.approve to approve, each in the project.
 */
class StatusReportController extends Controller
{
    /** The days a period may lie between: a typing error is refused, not stored. */
    public const string FIRST_DAY = '2000-01-01';

    public const string LAST_DAY = '2100-12-31';

    private const array TEXTS = [
        'highlights' => ['sometimes', 'nullable', 'string', 'max:4000', 'not_regex:/\x00/'],
        'risks' => ['sometimes', 'nullable', 'string', 'max:4000', 'not_regex:/\x00/'],
        'next_steps' => ['sometimes', 'nullable', 'string', 'max:4000', 'not_regex:/\x00/'],
    ];

    public function index(Request $request, string $project, StatusReports $reports): Response
    {
        $model = Project::query()->findOrFail($project);
        $user = $this->currentUser($request);

        return Inertia::render('Projects::StatusReports', [
            'project' => $model->only(['id', 'name', 'number']),
            'reports' => $reports->rows($model),
            'can' => ['manage' => $user->can('projects.reports.manage', $model), 'approve' => $user->can('projects.reports.approve', $model)],
        ]);
    }

    public function store(Request $request, string $project, StatusReports $reports): RedirectResponse
    {
        self::create($request, $project, $reports, $this->currentUser($request));

        return back();
    }

    public function update(Request $request, string $project, string $report, StatusReports $reports): RedirectResponse
    {
        self::change($request, $project, $report, $reports, $this->currentUser($request));

        return back();
    }

    public function destroy(Request $request, string $project, string $report, StatusReports $reports): RedirectResponse
    {
        $reports->delete(Project::query()->findOrFail($project), strtolower($report), $this->currentUser($request));

        return back();
    }

    public function approve(Request $request, string $project, string $report, StatusReports $reports): RedirectResponse
    {
        $reports->approve(Project::query()->findOrFail($project), strtolower($report), $this->currentUser($request));

        return back();
    }

    public function newVersion(Request $request, string $project, string $report, StatusReports $reports): RedirectResponse
    {
        $reports->newVersion(Project::query()->findOrFail($project), strtolower($report), $this->currentUser($request));

        return back();
    }

    public function pdf(Request $request, string $project, string $report, StatusReportPdf $pdf, AuditLog $audit, Formats $formats): HttpResponse
    {
        return self::pdfFile($project, $report, $pdf, $audit, $formats, $this->currentUser($request));
    }

    /** The PDF of an approved report; a draft has none yet, so it is not found (as the Word file of a quote draft). */
    public static function pdfFile(string $project, string $report, StatusReportPdf $pdf, AuditLog $audit, Formats $formats, User $user): HttpResponse
    {
        $model = Project::query()->findOrFail($project);
        $row = StatusReport::query()->where('project_id', $model->id)->findOrFail(strtolower($report));
        abort_unless($row->status === 'approved', 404);
        $audit->record('projects.status_report.exported', $row, ['project_id' => $model->id, 'period_from' => $row->period_from->toDateString(), 'period_to' => $row->period_to->toDateString(), 'version' => $row->version, 'as' => 'pdf'], $user);

        return response($pdf->render($model, $row, app()->getLocale(), $formats->for($user)->locale), 200, [
            'Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="'.StatusReportPdf::fileName($model, $row).'"', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public static function create(Request $request, string $project, StatusReports $reports, User $user): StatusReport
    {
        $model = Project::query()->findOrFail($project);
        /** @var array{period_from: string, period_to: string, health?: string|null, highlights?: string|null, risks?: string|null, next_steps?: string|null} $values */
        $values = $request->validate([
            'period_from' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.self::FIRST_DAY, 'before_or_equal:'.self::LAST_DAY],
            'period_to' => ['required', 'date_format:Y-m-d', 'after_or_equal:period_from', 'after_or_equal:'.self::FIRST_DAY, 'before_or_equal:'.self::LAST_DAY],
            'health' => ['nullable', Rule::in(StatusReport::HEALTH)],
            ...self::TEXTS,
        ]);

        return $reports->create($model, $values, $user);
    }

    /** Text and health only: the period of a report never changes. */
    public static function change(Request $request, string $project, string $report, StatusReports $reports, User $user): StatusReport
    {
        $model = Project::query()->findOrFail($project);
        /** @var array{health?: string, highlights?: string|null, risks?: string|null, next_steps?: string|null} $values */
        $values = $request->validate(['health' => ['sometimes', Rule::in(StatusReport::HEALTH)], ...self::TEXTS]);

        return $reports->update($model, strtolower($report), $values, $user);
    }
}
