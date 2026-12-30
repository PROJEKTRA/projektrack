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
use Modules\ServiceDesk\Domain\RatingReport;

/** The page "Satisfaction" for programs (S-2005). */
class RatingReportApiController extends Controller
{
    private const array DAY = ['type' => 'string', 'format' => 'date'];

    private const array NONE = ['type' => ['string', 'null']];

    private const array NUMBER = ['type' => 'integer'];

    private const array FIGURE = [
        'satisfied' => ['type' => 'integer', 'description' => 'Answers of 4 or 5.'], 'answers' => self::NUMBER, 'questions' => ['type' => 'integer', 'description' => 'Questions that went out, answered or not.'],
        'percent' => ['type' => ['integer', 'null'], 'description' => 'Satisfied of the answers in whole percent; null of fewer than 10 answers.'],
    ];

    private const array ROWS = ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['id' => ['type' => 'string'], 'name' => ['type' => 'string'], ...self::FIGURE]]];

    private const array OUTPUT = ['type' => 'object', 'required' => ['from', 'to', 'total', 'months', 'customers', 'kinds', 'answers'], 'properties' => [
        'from' => self::DAY, 'to' => self::DAY, 'only' => ['type' => 'object', 'description' => 'What it was narrowed to.', 'properties' => ['company_id' => self::NONE, 'request_type_id' => self::NONE]],
        'total' => ['type' => 'object', 'properties' => self::FIGURE], 'months' => self::ROWS, 'customers' => self::ROWS, 'kinds' => self::ROWS,
        'answers' => ['type' => 'array', 'description' => 'At most 200, the least satisfied first.', 'items' => ['type' => 'object', 'properties' => [
            'id' => ['type' => 'string', 'description' => 'Of the request.'], 'number' => ['type' => 'string'], 'company' => ['type' => 'string'], 'kind' => self::NONE, 'closed_at' => ['type' => 'string', 'format' => 'date-time'], 'score' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 5], 'comment' => self::NONE,
        ]]],
    ]];

    #[ApiOperation(summary: 'How satisfied customers are, of the requests you see: "from" and "to" are days in the time zone of the company, without them this month. A question counts on the day its request was closed, with its last answer. "company_id" and "request_type_id" narrow it. No figures by person.', scope: 'servicedesk:read', permission: RatingReport::PERMISSION, response: self::OUTPUT, tag: 'servicedesk')]
    public function index(Request $request, RatingReport $report): JsonResponse
    {
        return response()->json(RatingReportController::figures($request, $report, $this->currentUser($request)));
    }

    #[ApiOperation(summary: 'The numbers as a file, a row for each month, customer and kind, without comments: "format" is xlsx (the usual) or csv, the rest as in the list.', scope: 'servicedesk:read', permission: RatingReport::PERMISSION, response: ['type' => 'string', 'contentMediaType' => 'application/octet-stream'], tag: 'servicedesk')]
    public function export(Request $request, RatingReport $report, TenantContext $tenant, AuditLog $audit): Response
    {
        return RatingReportController::file($request, $report, $tenant, $audit, $this->currentUser($request));
    }
}
