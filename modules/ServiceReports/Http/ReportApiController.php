<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\ServiceReports\Http;

use App\Api\ApiOperation;
use App\Authorization\Permissions;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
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

    public function __construct(private readonly Permissions $permissions) {}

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
}
