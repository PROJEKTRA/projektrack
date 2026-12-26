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
use Modules\ServiceReports\Domain\ReportAccess;
use Modules\ServiceReports\Domain\ReportBatch;
use Modules\ServiceReports\Domain\ReportFiles;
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

    /** Body of a new report: project, period, amounts and the preset (S-0953). */
    private const array GENERATE = [
        'type' => 'object',
        'required' => ['period_from', 'period_to'],
        'properties' => [
            'project_id' => ['type' => ['string', 'null'], 'description' => 'Required unless the scope is company or person'], 'period_from' => ['type' => 'string', 'format' => 'date'], 'period_to' => ['type' => 'string', 'format' => 'date', 'description' => 'At most 366 days after period_from'],
            'with_amounts' => ['type' => 'boolean', 'description' => 'Rates and amounts; needs service_reports.view_amounts in the project, for a company or person in every project of the report'],
            'scope' => ['type' => 'string', 'enum' => ['project', 'work_package', 'contract', 'user', 'company', 'person'], 'description' => 'The whole project (default), a work package with the packages below it, a contract or a person of the project; a company (all its projects) or a person (all projects, for the inside only) over the projects in which the caller may make reports (S-1827)'],
            'scope_id' => ['type' => ['string', 'null'], 'description' => 'The work package, contract, user, company or person; required unless the scope is project'],
        ],
    ];

    public function __construct(private readonly Permissions $permissions, private readonly ReportAccess $access) {}

    #[ApiOperation(summary: 'Service reports you may see, newest first, 50 a page (query: page). "project_ids" names every project of a report; "left_out" how many projects with time a report for a company or on a person does not hold, because its author may not report on them. Such a report is never approved.', scope: 'service_reports:read', response: self::PAGE, tag: 'service_reports')]
    public function index(Request $request): JsonResponse
    {
        $request->validate(['page' => ['nullable', 'integer', 'min:1']]);
        $page = $this->access->visible(ServiceReport::query()->select(['id', 'tenant_id', 'number', 'version', 'project_id', 'project_ids', 'left_out', 'period_from', 'period_to', 'with_amounts', 'approved_at', 'outdated_at', 'created_at', 'scope', 'scope_id']), $this->currentUser($request))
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

    #[ApiOperation(summary: 'The last version of every report inside a period as one ZIP, at most 40. Query: period_from, period_to, format (pdf, docx, xlsx, csv), part (from 1, when there are more than 40).', scope: 'service_reports:read', permission: 'service_reports.view', response: ['type' => 'string', 'contentMediaType' => 'application/zip'], tag: 'service_reports')]
    public function batchZip(Request $request, ReportBatch $batch): Response
    {
        return app(ReportController::class)->batchZip($request, $batch);
    }
}
