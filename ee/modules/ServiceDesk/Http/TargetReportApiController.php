<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Http;

use App\Api\ApiOperation;
use App\Audit\AuditLog;
use App\Http\Controllers\Controller;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Modules\ServiceDesk\Domain\TargetReport;

/** The page "Targets met" for programs (S-1907). */
class TargetReportApiController extends Controller
{
    private const array DAY = ['type' => 'string', 'format' => 'date'];

    private const array NONE = ['type' => ['string', 'null']];

    private const array FIGURE = ['type' => 'object', 'properties' => ['met' => ['type' => 'integer'], 'due' => ['type' => 'integer', 'description' => 'Met and late together.'], 'late' => ['type' => 'integer', 'description' => 'Also open ones whose time has run out.'], 'percent' => ['type' => ['number', 'null'], 'description' => 'With one decimal; null of fewer than 10.']]];

    private const array OUTPUT = ['type' => 'object', 'required' => ['from', 'to', 'rows', 'late'], 'properties' => [
        'from' => self::DAY, 'to' => self::DAY,
        'rows' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['company_id' => ['type' => 'string'], 'company' => ['type' => 'string'], 'contract_id' => self::NONE, 'contract' => self::NONE, 'reply' => self::FIGURE, 'solve' => self::FIGURE, 'median_reply_minutes' => ['type' => ['integer', 'null'], 'description' => 'Minutes of service until the first reply, of the one in the middle.']]]],
        'late' => ['type' => ['object', 'null'], 'description' => 'Only when "late" was asked for.', 'properties' => ['company_id' => ['type' => 'string'], 'contract_id' => self::NONE, 'kind' => ['type' => 'string', 'enum' => ['reply', 'solve']], 'most' => ['type' => 'integer', 'description' => 'At most so many are listed, the latest first.'], 'requests' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
            'id' => ['type' => 'string'], 'number' => ['type' => 'string'], 'subject' => ['type' => 'string'], 'target_minutes' => ['type' => 'integer'], 'used_minutes' => ['type' => 'integer'], 'late_minutes' => ['type' => 'integer', 'description' => 'In minutes of service.'], 'missed_at' => ['type' => 'string', 'format' => 'date-time'], 'ended_at' => ['type' => ['string', 'null'], 'format' => 'date-time', 'description' => 'null while it is open.'],
            'pauses' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['why' => ['type' => 'string', 'enum' => ['waiting', 'said_solved', 'status'], 'description' => 'Waited for the customer, the customer had said it is solved, or its status stops the time.'], 'status' => self::NONE, 'from' => ['type' => 'string', 'format' => 'date-time'], 'to' => ['type' => ['string', 'null'], 'format' => 'date-time']]]],
        ]]]]],
    ]];

    #[ApiOperation(summary: 'How many targets were met, by customer and contract, of the requests you see: "from" and "to" are days in the time zone of the company, without them this month. A target counts on the day it was met or ran out; an open one with time left counts nowhere. With "late" (reply or solve), "company_id" and "contract_id" also the late requests of that row. No figures by person.', scope: 'servicedesk:read', permission: TargetReport::PERMISSION, response: self::OUTPUT, tag: 'servicedesk')]
    public function index(Request $request, TargetReport $report): JsonResponse
    {
        return response()->json(TargetReportController::figures($request, $report, $this->currentUser($request)));
    }

    #[ApiOperation(summary: 'The same rows as a file: "format" is xlsx (the usual) or csv, "from" and "to" as in the list.', scope: 'servicedesk:read', permission: TargetReport::PERMISSION, response: ['type' => 'string', 'contentMediaType' => 'application/octet-stream'], tag: 'servicedesk')]
    public function export(Request $request, TargetReport $report, TenantContext $tenant, AuditLog $audit): Response
    {
        return TargetReportController::file($request, $report, $tenant, $audit, $this->currentUser($request));
    }
}
