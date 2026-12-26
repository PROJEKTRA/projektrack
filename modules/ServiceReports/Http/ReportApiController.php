<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\ServiceReports\Http;

use App\Api\ApiOperation;
use App\Audit\AuditLog;
use App\Authorization\Permissions;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Modules\Projects\Contracts\ProjectDirectory;
use Modules\ServiceReports\Domain\ReportAccess;
use Modules\ServiceReports\Domain\ReportBatch;
use Modules\ServiceReports\Domain\ReportDelivery;
use Modules\ServiceReports\Domain\ReportFiles;
use Modules\ServiceReports\Domain\ReportLook;
use Modules\ServiceReports\Domain\ReportMails;
use Modules\ServiceReports\Domain\Reports;
use Modules\ServiceReports\Domain\ServiceReport;
use Modules\ServiceReports\Domain\ServiceReportFile;

/** Approval and versions of service reports (S-0957), as in the user interface. */
class ReportApiController extends Controller
{
    private const array SCHEMA = [
        'type' => 'object',
        'required' => ['id', 'number', 'version', 'status', 'left_out', 'files'],
        'properties' => [
            'id' => ['type' => 'string'], 'number' => ['type' => 'string'], 'version' => ['type' => 'integer'],
            'status' => ['type' => 'string', 'enum' => ['draft', 'approved', 'outdated']],
            'left_out' => ['type' => 'integer', 'description' => 'Projects with time a report for a company does not hold, because its author may not make reports in them; 1 for a report on a person that misses time in others. Such a report is not approved.'],
            'files' => ['type' => 'object', 'description' => 'SHA-256 of each stored file by format, once approved', 'additionalProperties' => ['type' => 'string']],
        ],
    ];

    private const array TYPES = [
        'pdf' => 'application/pdf', 'csv' => 'text/csv; charset=UTF-8',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    ];

    private const array PAGE = ['type' => 'object', 'required' => ['data', 'page', 'pages'], 'properties' => [
        'data' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['id', 'number', 'version', 'status', 'scope', 'scope_id', 'project_ids', 'left_out', 'period_from', 'period_to', 'with_amounts'], 'properties' => [
            'id' => ['type' => 'string'], 'number' => ['type' => 'string'], 'version' => ['type' => 'integer'], 'status' => ['type' => 'string', 'enum' => ['draft', 'approved', 'outdated']],
            'scope' => ['type' => 'string', 'enum' => ['project', 'work_package', 'contract', 'user', 'company', 'person']], 'scope_id' => ['type' => ['string', 'null']],
            'project_ids' => ['type' => 'array', 'items' => ['type' => 'string']], 'left_out' => ['type' => 'integer'],
            'period_from' => ['type' => 'string', 'format' => 'date'], 'period_to' => ['type' => 'string', 'format' => 'date'], 'with_amounts' => ['type' => 'boolean'],
        ]]],
        'page' => ['type' => 'integer'], 'pages' => ['type' => 'integer'],
    ]];

    /** Minutes of a report per person and per work package. */
    private const array FIGURES = [
        'type' => 'object',
        'required' => ['minutes', 'people', 'packages'],
        'properties' => [
            'minutes' => ['type' => 'integer'],
            'people' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['label', 'minutes'], 'properties' => ['label' => ['type' => 'string'], 'minutes' => ['type' => 'integer']]]],
            'packages' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['label', 'minutes'], 'properties' => ['label' => ['type' => 'string'], 'minutes' => ['type' => 'integer']]]],
        ],
    ];

    /** What a report shows (S-1840). */
    private const array LOOK = [
        'columns' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ReportLook::COLUMNS], 'description' => 'Beside date, hours and description, which are always there. The names of people are in no column and in no figure when "user" is missing; a description somebody wrote stays as it is. "package" stays with amounts and in a report over several projects, "user" in a report on a person.'],
        'group' => ['type' => ['string', 'null'], 'enum' => [...ReportLook::GROUPS, null], 'description' => '"project" only groups a report over several projects.'],
        'order' => ['type' => 'string', 'enum' => ReportLook::ORDERS],
        'locale' => ['type' => ['string', 'null'], 'description' => 'Null: the language of the customer. With amounts in another language no invoice can be made from the report.'],
    ];

    private const array KEPT = ['type' => 'object', 'required' => ['columns', 'group', 'order', 'locale', 'kept'], 'properties' => self::LOOK + ['kept' => ['type' => 'boolean', 'description' => 'False for the usual look, which stands for every customer without one of its own.']]];

    /** Body of a new report: project, period, amounts and the preset (S-0953). */
    private const array GENERATE = [
        'type' => 'object',
        'required' => ['period_from', 'period_to'],
        'properties' => [
            'project_id' => ['type' => ['string', 'null'], 'description' => 'Required unless the scope is company or person'], 'period_from' => ['type' => 'string', 'format' => 'date'], 'period_to' => ['type' => 'string', 'format' => 'date', 'description' => 'At most 366 days after period_from'],
            'with_amounts' => ['type' => 'boolean', 'description' => 'Rates and amounts; needs service_reports.view_amounts in the project, for a company or person in every project of the report'],
            'scope' => ['type' => 'string', 'enum' => ['project', 'work_package', 'contract', 'user', 'company', 'person'], 'description' => 'The whole project (default), a work package with the packages below it, a contract or a person of the project; a company (all its projects) or a person (all projects, for the inside only) over the projects in which the caller may make reports (S-1827)'],
            'scope_id' => ['type' => ['string', 'null'], 'description' => 'The work package, contract, user, company or person; required unless the scope is project'],
            'look' => ['type' => ['object', 'null'], 'properties' => self::LOOK, 'description' => 'Without it the look kept for the customer. It changes no sum.'],
        ],
    ];

    private const array MAILS = ['type' => 'object', 'required' => ['customers', 'left_out'], 'properties' => [
        'customers' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
            'id' => ['type' => 'string'], 'name' => ['type' => 'string'], 'contacts' => ['type' => 'array', 'items' => ['type' => 'string']], 'chosen' => ['type' => 'array', 'items' => ['type' => 'string']],
            'reports' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['id' => ['type' => 'string'], 'label' => ['type' => 'string'], 'project' => ['type' => 'string'], 'from' => ['type' => 'string'], 'to' => ['type' => 'string'], 'with_amounts' => ['type' => 'boolean'], 'chosen' => ['type' => 'boolean'], 'sent' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['to' => ['type' => 'string', 'description' => 'Empty once the address was erased.'], 'at' => ['type' => 'string', 'format' => 'date-time'], 'status' => ['type' => 'string', 'enum' => ['queued', 'sent', 'failed']]]]]]]],
        ]]],
        'left_out' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['label' => ['type' => 'string'], 'project' => ['type' => 'string'], 'reason' => ['type' => 'string', 'enum' => ['draft', 'outdated', 'inside', 'no_right', 'inactive', 'other_customer', 'no_contact', 'not_allowed']]]]],
    ]];

    private const array SEND = ['type' => 'object', 'required' => ['mails'], 'properties' => ['mails' => ['type' => 'array', 'maxItems' => 100, 'items' => ['type' => 'object', 'required' => ['company_id', 'recipients', 'report_ids'], 'properties' => [
        'company_id' => ['type' => 'string', 'description' => 'Each customer once.'], 'recipients' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 5, 'items' => ['type' => 'string', 'format' => 'email'], 'description' => 'Addresses of contacts of this customer.'], 'report_ids' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 50, 'items' => ['type' => 'string']],
    ]]]]];

    private const array DELIVERIES = ['type' => 'object', 'required' => ['data', 'page', 'pages'], 'properties' => ['data' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['id' => ['type' => 'string'], 'mail_id' => ['type' => 'string'], 'report_id' => ['type' => 'string'], 'number' => ['type' => 'string'], 'version' => ['type' => 'integer'], 'recipient' => ['type' => ['string', 'null']], 'status' => ['type' => 'string', 'enum' => ['queued', 'sent', 'failed']], 'at' => ['type' => 'string', 'format' => 'date-time']]]], 'page' => ['type' => 'integer'], 'pages' => ['type' => 'integer']]];

    public function __construct(private readonly Permissions $permissions, private readonly ReportAccess $access) {}

    #[ApiOperation(summary: 'Service reports you may see, newest first, 50 a page (query: page), narrowed by "status" (draft, approved, outdated), "company_id", "project_id" and "month" (YYYY-MM, "this" or "last": every report whose period touches it). "project_ids" names every project of a report; "left_out" how many projects with time a report for a company or on a person does not hold, because its author may not report on them. Such a report is never approved.', scope: 'service_reports:read', response: self::PAGE, tag: 'service_reports')]
    public function index(Request $request, ReportViews $views): JsonResponse
    {
        $request->validate(['page' => ['nullable', 'integer', 'min:1']]);
        /** @var array<string, mixed> $filters */
        $filters = $request->validate(ReportViews::rules());
        $page = $views->filtered(ServiceReport::query()->select(['id', 'tenant_id', 'number', 'version', 'project_id', 'project_ids', 'left_out', 'period_from', 'period_to', 'with_amounts', 'approved_at', 'outdated_at', 'created_at', 'scope', 'scope_id']), array_filter($filters, is_string(...)), $this->currentUser($request))
            ->orderByDesc('created_at')->orderByDesc('number')->orderByDesc('version')->paginate(50);

        return response()->json([
            'data' => $page->getCollection()->map(fn (ServiceReport $r): array => [
                'id' => $r->id, 'number' => $r->number, 'version' => $r->version, 'status' => $r->status(), 'scope' => $r->scope, 'scope_id' => $r->scope_id, 'project_ids' => $r->projectIds(), 'left_out' => $r->left_out,
                'period_from' => $r->period_from->toDateString(), 'period_to' => $r->period_to->toDateString(), 'with_amounts' => $r->with_amounts,
            ])->values()->all(),
            'page' => $page->currentPage(),
            'pages' => $page->lastPage(),
        ]);
    }

    #[ApiOperation(summary: 'A service report as pdf, docx, xlsx or csv; of an approved one the file stored at its approval. Allowed as on the page: service_reports.view in every project of the report, and service_reports.view_amounts for a report with amounts; else 404.', scope: 'service_reports:read', response: ['type' => 'string', 'contentMediaType' => 'application/octet-stream'], tag: 'service_reports', notFound: true)]
    public function download(Request $request, string $report, string $format, ReportFiles $files, AuditLog $audit): Response
    {
        $user = $this->currentUser($request);
        $model = ServiceReport::query()->findOrFail($report);
        abort_unless($this->access->sees($user, $model), 404);
        $bytes = $files->bytes($model, $format, $user);
        $audit->record($format === 'pdf' ? 'service_reports.downloaded' : 'service_reports.exported', $model, ['number' => $model->number, 'as' => $format], $user);

        return response($bytes, 200, ['Content-Type' => self::TYPES[$format], 'Content-Disposition' => "attachment; filename=\"{$model->fileName($format)}\"", 'Cache-Control' => 'private, no-store']);
    }

    // The right is checked in the project of the report, not by the route.
    #[ApiOperation(summary: 'Generate a service report of a project from approved time, for the whole project, a work package, a contract or a person; or over several projects, for a company or on a person. service_reports.generate in the project.', scope: 'service_reports:write', request: self::GENERATE, response: self::SCHEMA, status: 201, tag: 'service_reports', notFound: true)]
    public function store(Request $request, Reports $reports): JsonResponse
    {
        return response()->json($this->row(ReportController::generate($request, $this->currentUser($request), $reports, $this->permissions)), 201);
    }

    #[ApiOperation(summary: 'The report that the same body would generate, as a PDF under a "Draft" mark. Nothing of it is stored, audited or numbered. One preview of a person at a time (429 with Retry-After). service_reports.generate in the project, and service_reports.view_amounts for amounts; 422 where generating would refuse.', scope: 'service_reports:write', permission: 'service_reports.generate', request: self::GENERATE, response: ['type' => 'string', 'contentMediaType' => 'application/pdf'], tag: 'service_reports', notFound: true)]
    public function livePreview(Request $request, Reports $reports, ReportFiles $files, AuditLog $audit): Response
    {
        return app(ReportController::class)->livePreview($request, $reports, $files, $audit);
    }

    #[ApiOperation(summary: 'The look with which the reports of a customer start. service_reports.generate in one of its projects; else 404.', scope: 'service_reports:read', permission: 'service_reports.generate', response: self::KEPT, tag: 'service_reports', notFound: true)]
    public function look(Request $request, string $company, ReportLook $looks, ProjectDirectory $projects): JsonResponse
    {
        $this->reports($request, $company, $projects);
        $look = $looks->kept(strtolower($company));

        return response()->json([...$look, 'kept' => $look !== ReportLook::USUAL]);
    }

    #[ApiOperation(summary: 'Set the look with which the reports of a customer start, also those of "batch" and of automations. What is left out of the body is as usual; the usual look is no longer kept. Reports that exist stay as they are.', scope: 'service_reports:write', permission: 'service_reports.generate', request: ['type' => 'object', 'properties' => self::LOOK], response: self::KEPT, tag: 'service_reports', notFound: true)]
    public function keepLook(Request $request, string $company, ReportLook $looks, ProjectDirectory $projects): JsonResponse
    {
        $this->reports($request, $company, $projects);
        $looks->keep(strtolower($company), $looks->from($request) ?? ReportLook::USUAL, $this->currentUser($request));

        return $this->look($request, $company, $looks, $projects);
    }

    /** Somebody who may make reports for the customer: in one of its projects. */
    private function reports(Request $request, string $company, ProjectDirectory $projects): void
    {
        $user = $this->currentUser($request);
        abort_unless(array_any($projects->all(), fn (array $p): bool => $p['company_id'] === strtolower($company) && $this->permissions->allows($user, 'service_reports.generate', $p['id'])), 404);
    }

    // The right is checked in the project of the report, not by the route.
    #[ApiOperation(summary: 'Approve a service report: its PDF, DOCX, XLSX and CSV are stored unchanged with their SHA-256. For the project lead of the project or a role with service_reports.approve.', scope: 'service_reports:write', response: self::SCHEMA, tag: 'service_reports')]
    public function approve(Request $request, string $report, Reports $reports): JsonResponse
    {
        return response()->json($this->row($reports->approve($this->approvable($request, $report), $this->currentUser($request))));
    }

    #[ApiOperation(summary: 'Generate the approved last version of a service report again from the time as it is now, as the next version of its number. The right of the approval and service_reports.generate in the project.', scope: 'service_reports:write', response: self::SCHEMA, status: 201, tag: 'service_reports')]
    public function version(Request $request, string $report, Reports $reports): JsonResponse
    {
        return response()->json($this->row($reports->newVersion($this->approvable($request, $report, 'service_reports.generate'), $this->currentUser($request))), 201);
    }

    #[ApiOperation(summary: 'Billed minutes of a service report in total, per person and per work package, from its frozen content, most minutes first. Allowed as its files: service_reports.view in the project, and service_reports.view_amounts for a report with amounts; else 404.', scope: 'service_reports:read', response: self::FIGURES, tag: 'service_reports', notFound: true)]
    public function figures(Request $request, string $report): JsonResponse
    {
        $user = $this->currentUser($request);
        $model = ServiceReport::query()->findOrFail($report);
        abort_unless($this->access->sees($user, $model), 404);

        return response()->json($model->figures());
    }

    private function approvable(Request $request, string $id, string ...$also): ServiceReport
    {
        $user = $this->currentUser($request);
        $report = ServiceReport::query()->findOrFail($id);
        // Hidden reports look like missing ones.
        abort_unless($this->access->sees($user, $report), 404);
        foreach (['service_reports.approve', ...$also] as $permission) {
            abort_unless($this->access->allows($user, $permission, $report), 403);
        }

        return $report;
    }

    /** @return array<string, mixed> */
    private function row(ServiceReport $report): array
    {
        return [
            'id' => $report->id, 'number' => $report->number, 'version' => $report->version, 'status' => $report->status(), 'left_out' => $report->left_out,
            'files' => (object) ServiceReportFile::query()->where('service_report_id', $report->id)->pluck('sha256', 'format')->all(),
        ];
    }

    #[ApiOperation(summary: 'One report per project with approved time in the period that has none yet, and the next version of approved ones that are out of date, at most 40 at a time. "left" says how many remain for the next call.', scope: 'service_reports:write', permission: 'service_reports.generate', response: ['type' => 'object', 'required' => ['ids', 'failed', 'left'], 'properties' => ['ids' => ['type' => 'array', 'items' => ['type' => 'string']], 'failed' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['project' => ['type' => 'string'], 'reason' => ['type' => 'string']]]], 'left' => ['type' => 'integer']]], request: ['type' => 'object', 'required' => ['period_from', 'period_to'], 'properties' => ['period_from' => ['type' => 'string', 'format' => 'date'], 'period_to' => ['type' => 'string', 'format' => 'date'], 'with_amounts' => ['type' => 'boolean']]], tag: 'service_reports')]
    public function batch(Request $request, ReportBatch $batch): JsonResponse
    {
        [$from, $to] = ReportController::period($request);
        $result = $batch->generate($from, $to, $request->boolean('with_amounts'), $this->currentUser($request));

        return response()->json(['ids' => array_map(fn (ServiceReport $r): string => $r->id, $result['created']), 'failed' => $result['failed'], 'left' => $result['left']]);
    }

    #[ApiOperation(summary: 'Who would get which approved report of a period by mail, and why others stay here (query: period_from, period_to). Nothing is sent. "chosen" is what the page proposes: reports that did not go out yet, to the contacts of the last mail or those that get invoices. Reasons: draft, outdated, inside, no_right, inactive, other_customer (the report names another customer than the project has now), no_contact, not_allowed.', scope: 'service_reports:read', permission: 'service_reports.send', response: self::MAILS, tag: 'service_reports')]
    public function mails(Request $request, ReportMails $mails): JsonResponse
    {
        return app(ReportController::class)->mails($request, $mails);
    }

    #[ApiOperation(summary: 'Mail approved reports to contacts of their customers: for each customer one mail to each address, with all of its reports as PDF. Refused as a whole (422, "mails") when one of them may not go out. Answers with the number of mails that wait; "deliveries" says what became of them.', scope: 'service_reports:write', permission: 'service_reports.send', status: 202, response: ['type' => 'object', 'required' => ['mails'], 'properties' => ['mails' => ['type' => 'integer']]], request: self::SEND, tag: 'service_reports', notFound: true)]
    public function send(Request $request, ReportMails $mails): JsonResponse
    {
        return response()->json(['mails' => $mails->send(ReportController::mailInput($request), $this->currentUser($request))], 202);
    }

    #[ApiOperation(summary: 'Mailed reports, newest first, 100 a page (query: page): one row for each report and address, only of reports you may send. Rows of one mail share "mail_id". An address is erased after a year.', scope: 'service_reports:read', permission: 'service_reports.send', response: self::DELIVERIES, tag: 'service_reports')]
    public function deliveries(Request $request): JsonResponse
    {
        $request->validate(['page' => ['nullable', 'integer', 'min:1']]);
        $page = ReportDelivery::query()->whereIn('service_report_id', $this->access->visible(ServiceReport::query()->select('id'), $this->currentUser($request), 'service_reports.send'))->orderByDesc('id')->paginate(100);
        $reports = ServiceReport::query()->whereIn('id', $page->getCollection()->pluck('service_report_id'))->get(['id', 'tenant_id', 'number', 'version'])->keyBy('id');

        return response()->json([
            'data' => $page->getCollection()->map(fn (ReportDelivery $d): array => ['id' => $d->id, 'mail_id' => $d->mail_id, 'report_id' => $d->service_report_id, 'number' => $reports->get($d->service_report_id)?->number, 'version' => $reports->get($d->service_report_id)?->version, 'recipient' => $d->recipient === ReportDelivery::ERASED ? null : $d->recipient, 'status' => $d->status, 'at' => $d->created_at?->toIso8601ZuluString()])->values()->all(),
            'page' => $page->currentPage(), 'pages' => $page->lastPage(),
        ]);
    }

    #[ApiOperation(summary: 'The last version of every report inside a period as one ZIP, at most 40. Query: period_from, period_to, format (pdf, docx, xlsx, csv), part (from 1, when there are more than 40).', scope: 'service_reports:read', permission: 'service_reports.view', response: ['type' => 'string', 'contentMediaType' => 'application/zip'], tag: 'service_reports')]
    public function batchZip(Request $request, ReportBatch $batch): Response
    {
        return app(ReportController::class)->batchZip($request, $batch);
    }
}
