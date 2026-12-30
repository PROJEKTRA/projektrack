<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Http;

use App\Ai\Gateway;
use App\Audit\AuditLog;
use App\Http\Controllers\Controller;
use App\I18n\Formats;
use App\I18n\TenantLanguages;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Projects\Contracts\BookedTime;
use Modules\Projects\Domain\HealthRules;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\StatusReport;
use Modules\Projects\Domain\StatusReportDraft;
use Modules\Projects\Domain\StatusReportMails;
use Modules\Projects\Domain\StatusReportPdf;
use Modules\Projects\Domain\StatusReports;

/**
 * The status reports of a project (BL-060). The route middleware holds the
 * rights: projects.view to read, projects.reports.manage to write and
 * projects.reports.approve to approve and projects.reports.send to mail an
 * approved report, each in the project.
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

    /** The addresses of the customer's contacts the page offers to whoever may send, at most. */
    private const int MAX_CONTACTS = 50;

    public function index(Request $request, string $project, StatusReports $reports, CompanyDirectory $companies, Gateway $gateway, HealthRules $health, BookedTime $time): Response
    {
        $model = Project::query()->findOrFail($project);
        $user = $this->currentUser($request);
        $send = $user->can('projects.reports.send', $model);
        $manage = $user->can('projects.reports.manage', $model);
        $budget = $user->can('projects.budget.view', $model);
        $rows = $reports->rows($model);
        $rows = $budget ? $rows : array_map(StatusReports::withoutBudget(...), $rows);

        return Inertia::render('Projects::StatusReports', [
            'project' => $model->only(['id', 'name', 'number']),
            'reports' => $rows,
            // For the author: what decides the light the report takes, and what is not counted in it.
            'light' => $manage && $budget ? ['by_rules' => $health->wider($model), 'unknown' => $health->lights([$model], $time->minutesByProject([$model->id]), $user)[$model->id]['unknown']] : null,
            'can' => ['manage' => $manage, 'approve' => $user->can('projects.reports.approve', $model), 'send' => $send, 'budget' => $budget],
            // Whether a draft can get a suggestion of text: only whoever edits drafts, and only when there is one.
            'ai' => $manage && array_filter($rows, fn (array $r): bool => $r['status'] === 'draft') !== [] && $gateway->available($user, StatusReportDraft::USE),
            // Addresses of people: only for whoever may mail an approved report to them.
            'contacts' => $send && array_filter($rows, fn (array $r): bool => $r['status'] === 'approved') !== [] ? array_slice($companies->contactAddresses($model->company_id), 0, self::MAX_CONTACTS) : [],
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

    /** A suggestion of text for a draft; nothing is saved (BL-060, ADR-0009). */
    public function suggest(Request $request, string $project, string $report, StatusReportDraft $draft): JsonResponse
    {
        return response()->json($draft->suggest(Project::query()->findOrFail($project), $report, $this->currentUser($request)));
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

        return response($pdf->render($model, $row, app(TenantLanguages::class)->official(app()->getLocale()), $formats->forDocuments($user)->locale), 200, [
            'Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="'.StatusReportPdf::fileName($model, $row).'"', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function send(Request $request, string $project, string $report, StatusReportMails $mails): RedirectResponse
    {
        self::mail($request, $project, $report, $mails, $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('projects:reports.toast_sent')]);

        return back();
    }

    /**
     * Mails an approved report: a draft is not found, whatever the body holds. At most five addresses, each valid,
     * one line and different from the others; more than that is for the domain: contacts of the customer only.
     *
     * @return int the number of mails queued
     */
    public static function mail(Request $request, string $project, string $report, StatusReportMails $mails, User $user): int
    {
        $model = Project::query()->findOrFail($project);
        $row = StatusReport::query()->where('project_id', $model->id)->findOrFail(strtolower($report));
        abort_unless($row->status === 'approved', 404);
        /** @var array{recipients: list<string>, note?: string|null} $values */
        $values = $request->validate([
            'recipients' => ['required', 'list', 'min:1', 'max:5'],
            'recipients.*' => ['string', 'distinct:ignore_case', 'email:rfc', 'max:191', 'not_regex:/[\r\n]/'],
            'note' => ['nullable', 'string', 'max:1000', 'not_regex:/\x00/'],
        ]);

        return $mails->send($model, $row, $values['recipients'], isset($values['note']) && trim($values['note']) !== '' ? trim($values['note']) : null, $user);
    }

    public static function create(Request $request, string $project, StatusReports $reports, User $user): StatusReport
    {
        $model = Project::query()->findOrFail($project);
        /** @var array{period_from: string, period_to: string, health?: string|null, highlights?: string|null, risks?: string|null, next_steps?: string|null} $values */
        $values = $request->validate([
            'period_from' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.self::FIRST_DAY, 'before_or_equal:'.self::LAST_DAY],
            'period_to' => ['required', 'date_format:Y-m-d', 'after_or_equal:period_from', 'after_or_equal:'.self::FIRST_DAY, 'before_or_equal:'.self::LAST_DAY],
            // Without the permission the health is chosen: the one of the project would tell the budget (BL-124).
            'health' => [$user->can('projects.budget.view', Project::query()->findOrFail($project)) ? 'nullable' : 'required', Rule::in(StatusReport::HEALTH)],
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
