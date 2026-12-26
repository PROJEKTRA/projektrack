<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Signoff\Http;

use App\Api\ApiOperation;
use App\Authorization\Permissions;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Projects\Contracts\ProjectDirectory;
use Modules\ServiceReports\Contracts\ReportDocuments;
use Modules\Signoff\Domain\Signoffs;

class SignoffApiController extends Controller
{
    private const array DATE = ['type' => 'string', 'format' => 'date'];

    private const array TEXT = ['type' => ['string', 'null']];

    private const array ROW = ['type' => 'object', 'required' => ['id', 'label', 'project_id', 'from', 'to', 'current', 'status'], 'properties' => [
        'id' => ['type' => 'string'], 'label' => ['type' => 'string'], 'project_id' => ['type' => ['string', 'null'], 'description' => 'null for a report over all projects of a company'], 'company_id' => ['type' => ['string', 'null']], 'project' => ['type' => 'string', 'description' => 'The name of the project, or of the company'], 'from' => self::DATE, 'to' => self::DATE, 'current' => ['type' => 'boolean'],
        'status' => ['type' => ['string', 'null'], 'enum' => ['open', 'approved', 'withdrawn', null]],
        'events' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['kind' => ['type' => 'string', 'enum' => ['requested', 'withdrawn', 'commented', 'approved']], 'name' => ['type' => 'string'], 'at' => ['type' => 'string', 'format' => 'date-time'], 'comment' => self::TEXT, 'mailed_to' => self::TEXT, 'handed_by' => self::TEXT, 'ip' => self::TEXT, 'browser' => self::TEXT, 'hash' => self::TEXT]]],
        'mails' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['recipient' => ['type' => 'string'], 'status' => ['type' => 'string', 'enum' => ['queued', 'sent', 'failed']]]]],
    ]];

    #[ApiOperation(summary: 'Approved service reports with the approval of the customer. Address, browser and hash need signoff.view_evidence.', scope: 'signoff:read', permission: 'signoff.request', response: ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => ['type' => 'array', 'items' => self::ROW]]], tag: 'signoff')]
    public function index(Request $request, ReportDocuments $reports, ProjectDirectory $projects, CompanyDirectory $companies, Permissions $permissions): JsonResponse
    {
        return response()->json(['data' => SignoffController::rows($this->currentUser($request), $reports, $projects, $companies, $permissions)]);
    }

    #[ApiOperation(summary: 'Ask contacts of the customer by e-mail to approve a report; each gets a link of their own.', scope: 'signoff:write', permission: 'signoff.request', response: ['type' => 'object', 'required' => ['recipients'], 'properties' => ['recipients' => ['type' => 'integer']]], request: ['type' => 'object', 'required' => ['recipients'], 'properties' => ['recipients' => ['type' => 'array', 'items' => ['type' => 'string', 'format' => 'email']]]], tag: 'signoff')]
    public function send(Request $request, string $report, ReportDocuments $reports, Signoffs $signoffs, ProjectDirectory $projects, CompanyDirectory $companies): JsonResponse
    {
        return response()->json(['recipients' => SignoffController::mail($request, $report, $reports, $signoffs, $projects, $companies, $this->currentUser($request))]);
    }

    #[ApiOperation(summary: 'A link to approve a report, for handing it over yourself. Its address is shown only once. While the policy for external sharing is on, "recipient" names the address the link is meant for.', scope: 'signoff:write', permission: 'signoff.request', response: ['type' => 'object', 'required' => ['url', 'until'], 'properties' => ['url' => ['type' => 'string'], 'until' => self::DATE]], request: ['type' => 'object', 'properties' => ['recipient' => ['type' => 'string', 'format' => 'email']]], tag: 'signoff')]
    public function link(Request $request, string $report, ReportDocuments $reports, Signoffs $signoffs): JsonResponse
    {
        return response()->json(SignoffController::newLink($request, $report, $reports, $signoffs, $this->currentUser($request)));
    }

    #[ApiOperation(summary: 'Stop asking for an approval and end every link to it.', scope: 'signoff:write', permission: 'signoff.request', response: ['type' => 'object', 'required' => ['withdrawn'], 'properties' => ['withdrawn' => ['type' => 'boolean']]], tag: 'signoff')]
    public function withdraw(Request $request, string $report, ReportDocuments $reports, Signoffs $signoffs): JsonResponse
    {
        $user = $this->currentUser($request);
        $signoffs->withdraw($reports->get($report, $user, Signoffs::PERMISSION)['id'], $user);

        return response()->json(['withdrawn' => true]);
    }
}
