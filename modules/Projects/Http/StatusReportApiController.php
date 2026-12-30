<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Http;

use App\Api\ApiOperation;
use App\Audit\AuditLog;
use App\Http\Controllers\Controller;
use App\I18n\Formats;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\Gate;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\StatusReport;
use Modules\Projects\Domain\StatusReportDraft;
use Modules\Projects\Domain\StatusReportMails;
use Modules\Projects\Domain\StatusReportPdf;
use Modules\Projects\Domain\StatusReports;

/**
 * The status reports of a project over the API (BL-060), as in the user interface.
 */
class StatusReportApiController extends Controller
{
    private const array TEXT = ['type' => ['string', 'null'], 'maxLength' => 4000];

    private const array HEALTH = ['type' => 'string', 'enum' => ['green', 'amber', 'red']];

    private const array INT_OR_NULL = ['type' => ['integer', 'null']];

    /** The figures: no money. A draft has them live, an approved report as they were at approval. The hour budget and the health only for those who hold projects.budget.view on the project. */
    private const array FIGURES = ['type' => 'object', 'required' => ['as_of', 'booked_minutes', 'approved_minutes', 'planned_minutes', 'milestones', 'milestones_truncated'], 'properties' => [
        'as_of' => ['type' => 'string', 'format' => 'date-time'],
        'health' => self::HEALTH,
        'booked_minutes' => ['type' => 'integer'],
        'approved_minutes' => ['type' => 'integer'],
        'period_booked_minutes' => ['type' => 'integer', 'description' => 'Minutes booked on the days of the period, both ends included; absent in reports approved before this figure existed'],
        'period_approved_minutes' => ['type' => 'integer', 'description' => 'Approved minutes (corrections included) on the days of the period, both ends included; absent in reports approved before this figure existed'],
        'open_entries' => ['type' => 'integer', 'description' => 'Entries of the period that are not approved yet (drafts, submitted, returned); only in the figures of a draft, never in sealed ones'],
        'booked_to_end_minutes' => ['type' => 'integer', 'description' => 'Minutes booked on all days up to the last day of the period, whatever the state of the entries; only in the figures of a draft, never in sealed ones'],
        'late_entries' => ['type' => 'integer', 'description' => 'Entries among them that were first entered after the period had closed (the start of the day after its last day in the time zone of the company), by the entry date of each entry: an entry merged or edited later keeps its first entry date, and one in the place of time that was taken away counts in late_added_minutes or late_taken_minutes instead; only in the figures of a draft, never in sealed ones'],
        'late_minutes' => ['type' => 'integer', 'description' => 'The minutes of the entries entered late, corrections with their sign, so it can be zero or negative while late_entries is above zero; only in the figures of a draft, never in sealed ones'],
        'late_added_minutes' => ['type' => 'integer', 'description' => 'Minutes that came to entries of that time after the period had closed, also by moving; added up by person, day and work package, so what was put back or entered again counts only by the difference; only in the figures of a draft, never in sealed ones'],
        'late_taken_minutes' => ['type' => 'integer', 'description' => 'Minutes that were taken from entries of that time after the period had closed, also by moving; added up in the same way; only in the figures of a draft, never in sealed ones'],
        'late_known_from' => ['type' => ['string', 'null'], 'format' => 'date', 'description' => 'Changes before this day are not known; null when none can be missing; only in the figures of a draft, never in sealed ones'],
        'planned_minutes' => self::INT_OR_NULL,
        'budget_minutes' => self::INT_OR_NULL,
        'milestones_truncated' => ['type' => 'boolean', 'description' => 'More milestones qualify than the 200 listed'],
        'milestones' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['name', 'due_date', 'status'], 'properties' => ['name' => ['type' => 'string'], 'due_date' => ['type' => 'string', 'format' => 'date'], 'status' => ['type' => 'string', 'enum' => ['open', 'reached']]]]],
    ]];

    private const array REPORT = ['type' => 'object', 'required' => ['id', 'period_from', 'period_to', 'version', 'health', 'highlights', 'risks', 'next_steps', 'status', 'approved_at', 'approved_by', 'created_by', 'figures'], 'properties' => [
        'id' => ['type' => 'string'],
        'period_from' => ['type' => 'string', 'format' => 'date'],
        'period_to' => ['type' => 'string', 'format' => 'date'],
        'version' => ['type' => 'integer'],
        'health' => self::HEALTH,
        'highlights' => self::TEXT,
        'risks' => self::TEXT,
        'next_steps' => self::TEXT,
        'status' => ['type' => 'string', 'enum' => ['draft', 'approved']],
        'approved_at' => ['type' => ['string', 'null'], 'format' => 'date-time'],
        'approved_by' => ['type' => ['string', 'null']],
        'created_by' => ['type' => 'string'],
        'figures' => self::FIGURES,
        'mails_sent' => ['type' => 'integer', 'description' => 'Mails of an approved report that went out (a delivery that has not left the queue is not counted); 0 for a draft'],
        'mails_failed' => ['type' => 'integer', 'description' => 'Mails of an approved report that could not be sent; 0 for a draft'],
        'last_sent_at' => ['type' => ['string', 'null'], 'format' => 'date-time', 'description' => 'When the last mail that went out was queued'],
    ]];

    private const array EDIT = ['health' => self::HEALTH, 'highlights' => self::TEXT, 'risks' => self::TEXT, 'next_steps' => self::TEXT];

    #[ApiOperation(
        summary: 'The status reports of a project, the newest period first and the last version of a period first, at most 200. A draft carries its figures live, an approved report the figures written at approval: booked and approved minutes of the project to date and within the period, the plan, the hour budget, the health as the project list shows it, and the milestones due in the period or still open (at most 200 each, "milestones_truncated" says there are more). The hour budget and the health in the figures only with projects.budget.view on the project. No money.',
        scope: 'projects:read',
        permission: 'projects.view,project',
        response: ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => ['type' => 'array', 'items' => self::REPORT]]],
        tag: 'projects',
    )]
    public function index(Request $request, string $project, StatusReports $reports): JsonResponse
    {
        $model = Project::query()->findOrFail($project);
        $rows = $reports->rows($model);

        return response()->json(['data' => $this->currentUser($request)->can('projects.budget.view', $model) ? $rows : array_map(StatusReports::withoutBudget(...), $rows)]);
    }

    #[ApiOperation(
        summary: 'Start a draft status report for a period. A period has one report; a change of an approved one is a new version. Without "health" the health of the project is taken; a user without projects.budget.view on the project has to send it. Texts up to 4000 characters, without NUL bytes. A project holds at most 20 open drafts. Also needs projects.view in the project.',
        scope: 'projects:write',
        permission: 'projects.reports.manage,project',
        response: self::REPORT,
        request: ['type' => 'object', 'required' => ['period_from', 'period_to'], 'properties' => ['period_from' => ['type' => 'string', 'format' => 'date', 'description' => 'From 2000-01-01 to 2100-12-31'], 'period_to' => ['type' => 'string', 'format' => 'date', 'description' => 'Not before period_from; up to 2100-12-31'], ...self::EDIT]],
        status: 201,
        tag: 'projects',
    )]
    public function store(Request $request, string $project, StatusReports $reports): JsonResponse
    {
        return $this->one($project, StatusReportController::create($request, $project, $reports, $this->currentUser($request)), $reports, 201);
    }

    #[ApiOperation(
        summary: 'Change the health and the texts of a draft; a field that is not sent stays as it is. The period never changes. An approved report is refused with 422: make a new version. Also needs projects.view in the project.',
        scope: 'projects:write',
        permission: 'projects.reports.manage,project',
        response: self::REPORT,
        request: ['type' => 'object', 'properties' => self::EDIT],
        tag: 'projects',
    )]
    public function update(Request $request, string $project, string $report, StatusReports $reports): JsonResponse
    {
        return $this->one($project, StatusReportController::change($request, $project, $report, $reports, $this->currentUser($request)), $reports);
    }

    #[ApiOperation(summary: 'Delete a draft. An approved report is refused with 422. Also needs projects.view in the project.', scope: 'projects:write', permission: 'projects.reports.manage,project', response: ['type' => 'null'], status: 204, tag: 'projects', invalid: true)]
    public function destroy(Request $request, string $project, string $report, StatusReports $reports): JsonResponse
    {
        $reports->delete(Project::query()->findOrFail($project), strtolower($report), $this->currentUser($request));

        return response()->json(null, 204);
    }

    #[ApiOperation(summary: 'Approve a draft: its figures are written once and the report is sealed. Needs its own right and projects.view in the project; an approved report is refused with 422.', scope: 'projects:write', permission: 'projects.reports.approve,project', response: self::REPORT, tag: 'projects', invalid: true)]
    public function approve(Request $request, string $project, string $report, StatusReports $reports): JsonResponse
    {
        return $this->one($project, $reports->approve(Project::query()->findOrFail($project), strtolower($report), $this->currentUser($request)), $reports);
    }

    #[ApiOperation(summary: 'Copy the text of the approved last version of a period into a draft of the next version. Older versions stay as they are; any other report is refused with 422, as is a project with 20 open drafts. Also needs projects.view in the project.', scope: 'projects:write', permission: 'projects.reports.manage,project', response: self::REPORT, status: 201, tag: 'projects', invalid: true)]
    public function newVersion(Request $request, string $project, string $report, StatusReports $reports): JsonResponse
    {
        return $this->one($project, $reports->newVersion(Project::query()->findOrFail($project), strtolower($report), $this->currentUser($request)), $reports, 201);
    }

    #[ApiOperation(
        summary: 'Suggest the three texts of a draft status report with AI: nothing is saved, the person edits the texts and saves them with the update. Needs AI switched on for the company and for this use, ai.use of the user, and projects.view in the project. The input is the period, the health, the figures of the draft (hours, plan and, with projects.budget.view, the hour budget; no money), the milestones (at most 30) and the texts of the report before, each kind only when the administrator allowed it; names are hidden only by a heuristic of the gateway (whole matches of the project, the customer and the users, not parts of names, declined forms or contacts) and only while the company keeps its setting to hide personal data on (the default); with it off everything goes as written. The texts are plain text up to 4000 characters. "request" is the id to tell with POST /api/v1/ai/requests/{id} whether the suggestion was taken. An approved report is refused with 422, as is AI that is off or not allowed for the person (the same message as elsewhere). The token needs the scopes projects:write and ai:write; ai:write is also what tells whether the suggestion was taken.',
        scope: 'projects:write',
        permission: 'projects.reports.manage,project',
        response: ['type' => 'object', 'required' => ['request', 'highlights', 'risks', 'next_steps'], 'properties' => ['request' => ['type' => 'string'], 'highlights' => self::TEXT, 'risks' => self::TEXT, 'next_steps' => self::TEXT]],
        tag: 'projects',
        invalid: true,
    )]
    public function suggest(Request $request, string $project, string $report, StatusReportDraft $draft): JsonResponse
    {
        return response()->json($draft->suggest(Project::query()->findOrFail($project), $report, $this->currentUser($request)));
    }

    #[ApiOperation(
        summary: 'The PDF of an approved status report: its sealed text and sealed figures, no money, in the language and format of the user. A draft has none and is not found (404). Also needs projects.view in the project.',
        scope: 'projects:read',
        permission: 'projects.view,project',
        response: ['type' => 'string', 'contentMediaType' => 'application/pdf'],
        tag: 'projects',
    )]
    public function pdf(Request $request, string $project, string $report, StatusReportPdf $pdf, AuditLog $audit, Formats $formats): HttpResponse
    {
        return StatusReportController::pdfFile($project, $report, $pdf, $audit, $formats, $this->currentUser($request));
    }

    #[ApiOperation(
        summary: 'Mail an approved status report with its PDF (made from the sealed text and figures) to one to five contacts of the customer of the project, as a queued mail; answers 202 and the number of mails. The addresses must be addresses of contacts of the customer, valid, different from each other and on one line; the optional note is text up to 1000 characters. A draft is not found (404). 422 for an address that is not a contact, outside the domains the company allows for sharing, or when the report took 50 mails or the user 100 mails within a day (mails are counted, not sends). Needs its own right and projects.view in the project.',
        scope: 'projects:write',
        permission: 'projects.reports.send,project',
        response: ['type' => 'object', 'required' => ['recipients'], 'properties' => ['recipients' => ['type' => 'integer', 'description' => 'Mails queued']]],
        request: ['type' => 'object', 'required' => ['recipients'], 'properties' => ['recipients' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 5, 'items' => ['type' => 'string', 'format' => 'email', 'maxLength' => 191]], 'note' => ['type' => ['string', 'null'], 'maxLength' => 1000]]],
        status: 202,
        tag: 'projects',
    )]
    public function send(Request $request, string $project, string $report, StatusReportMails $mails): JsonResponse
    {
        return response()->json(['recipients' => StatusReportController::mail($request, $project, $report, $mails, $this->currentUser($request))], 202);
    }

    private function one(string $project, StatusReport $report, StatusReports $reports, int $status = 200): JsonResponse
    {
        $model = Project::query()->findOrFail($project);
        $row = $reports->row($model, $report);

        return response()->json(Gate::allows('projects.budget.view', $model) ? $row : StatusReports::withoutBudget($row), $status);
    }
}
