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
        'required' => ['id', 'number', 'version', 'status', 'files'],
        'properties' => [
            'id' => ['type' => 'string'], 'number' => ['type' => 'string'], 'version' => ['type' => 'integer'],
            'status' => ['type' => 'string', 'enum' => ['draft', 'approved', 'outdated']],
            'files' => ['type' => 'object', 'description' => 'SHA-256 of each stored file by format, once approved', 'additionalProperties' => ['type' => 'string']],
        ],
    ];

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
        'required' => ['project_id', 'period_from', 'period_to'],
        'properties' => [
            'project_id' => ['type' => 'string'], 'period_from' => ['type' => 'string', 'format' => 'date'], 'period_to' => ['type' => 'string', 'format' => 'date', 'description' => 'At most 366 days after period_from'],
            'with_amounts' => ['type' => 'boolean', 'description' => 'Rates and amounts; needs service_reports.view_amounts in the project'],
            'scope' => ['type' => 'string', 'enum' => ['project', 'work_package', 'contract', 'user'], 'description' => 'The whole project (default), a work package with the packages below it, a contract or a person of the project'],
            'scope_id' => ['type' => ['string', 'null'], 'description' => 'The work package, contract or user; required unless the scope is project'],
        ],
    ];

    public function __construct(private readonly Permissions $permissions) {}

    // The right is checked in the project of the report, not by the route.
    #[ApiOperation(summary: 'Generate a service report of a project from approved time, for the whole project, a work package, a contract or a person. service_reports.generate in the project.', scope: 'service_reports:write', request: self::GENERATE, response: self::SCHEMA, status: 201, tag: 'service_reports', notFound: true)]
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
        abort_unless($this->permissions->allows($user, 'service_reports.view', $model->project_id) && (! $model->with_amounts || $this->permissions->allows($user, 'service_reports.view_amounts', $model->project_id)), 404);

        return response()->json($model->figures());
    }

    private function approvable(Request $request, string $id, string ...$also): ServiceReport
    {
        $user = $this->currentUser($request);
        $report = ServiceReport::query()->findOrFail($id);
        // Hidden reports look like missing ones.
        abort_unless($this->permissions->allows($user, 'service_reports.view', $report->project_id) && (! $report->with_amounts || $this->permissions->allows($user, 'service_reports.view_amounts', $report->project_id)), 404);
        foreach (['service_reports.approve', ...$also] as $permission) {
            abort_unless($this->permissions->allows($user, $permission, $report->project_id), 403);
        }

        return $report;
    }

    /** @return array<string, mixed> */
    private function row(ServiceReport $report): array
    {
        return [
            'id' => $report->id, 'number' => $report->number, 'version' => $report->version, 'status' => $report->status(),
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
