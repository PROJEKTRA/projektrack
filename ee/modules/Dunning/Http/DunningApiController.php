<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Dunning\Http;

use App\Api\ApiOperation;
use App\Audit\AuditLog;
use App\Http\Controllers\Controller;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Dunning\Domain\Dunning;
use Modules\Dunning\Domain\DunningNotice;
use Modules\Dunning\Domain\NoticePdf;

class DunningApiController extends Controller
{
    private const array DATE = ['type' => 'string', 'format' => 'date'];

    private const array OVERDUE = ['type' => 'object', 'required' => ['invoice_id', 'number', 'due_date', 'overdue_days', 'open_minor', 'currency', 'ready'], 'properties' => ['invoice_id' => ['type' => 'string'], 'number' => ['type' => 'string'], 'company' => ['type' => 'string'], 'due_date' => self::DATE, 'overdue_days' => ['type' => 'integer'], 'open_minor' => ['type' => 'integer'], 'currency' => ['type' => 'string'], 'last' => ['type' => ['object', 'null'], 'properties' => ['level_no' => ['type' => 'integer'], 'issued_on' => self::DATE]], 'next' => ['type' => ['integer', 'null']], 'next_on' => ['type' => ['string', 'null']], 'ready' => ['type' => 'boolean'], 'undelivered' => ['type' => 'boolean', 'description' => 'Nothing shows that the client got the invoice: no handover is noted, or every mail failed.'], 'hold' => ['type' => ['object', 'null'], 'properties' => ['reason' => ['type' => 'string'], 'until' => ['type' => ['string', 'null']]]]]];

    private const array NOTICE = ['type' => 'object', 'required' => ['id', 'number', 'level_no', 'issued_on', 'pay_until', 'total_minor', 'currency'], 'properties' => ['id' => ['type' => 'string'], 'number' => ['type' => 'string'], 'company' => ['type' => 'string'], 'level_no' => ['type' => 'integer'], 'issued_on' => self::DATE, 'pay_until' => self::DATE, 'total_minor' => ['type' => 'integer'], 'currency' => ['type' => 'string'], 'mails' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['recipient' => ['type' => 'string'], 'status' => ['type' => 'string', 'enum' => ['queued', 'sent', 'failed']]]]]]];

    private const array TEXTS = ['type' => 'object', 'additionalProperties' => ['type' => 'object', 'properties' => ['title' => ['type' => ['string', 'null']], 'text' => ['type' => ['string', 'null']]]]];

    private const array LEVELS = ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['days_after_due', 'pay_within_days', 'fee', 'interest'], 'properties' => ['days_after_due' => ['type' => 'integer'], 'pay_within_days' => ['type' => 'integer'], 'fee' => ['type' => 'string'], 'interest' => ['type' => 'string'], 'interest_private' => ['type' => 'string'], 'texts' => self::TEXTS]]];

    #[ApiOperation(summary: 'Overdue invoices with their last reminder, the next level and whether it may go out today.', scope: 'dunning:read', permission: 'dunning.view', response: ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => ['type' => 'array', 'items' => self::OVERDUE]]], tag: 'dunning')]
    public function index(Dunning $dunning, CompanyDirectory $companies): JsonResponse
    {
        return response()->json(['data' => DunningController::overdue($dunning, $companies)]);
    }

    #[ApiOperation(summary: 'Issue reminders, all or none. Each item names the level shown as next; "send" mails them to the contacts that get the invoices.', scope: 'dunning:write', permission: 'dunning.run', response: ['type' => 'object', 'required' => ['ids'], 'properties' => ['ids' => ['type' => 'array', 'items' => ['type' => 'string']]]], request: ['type' => 'object', 'required' => ['items'], 'properties' => ['items' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['invoice_id', 'level_no'], 'properties' => ['invoice_id' => ['type' => 'string'], 'level_no' => ['type' => 'integer']]]], 'send' => ['type' => 'boolean'], 'confirmed_recipients' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Addresses that are new for the customer: refused unless they are named here.']]], tag: 'dunning')]
    public function issue(Request $request, Dunning $dunning): JsonResponse
    {
        return response()->json(['ids' => array_map(fn (DunningNotice $n): string => $n->id, DunningController::run($request, $dunning, $this->currentUser($request)))]);
    }

    #[ApiOperation(summary: 'The last 100 reminders with the state of their mails.', scope: 'dunning:read', permission: 'dunning.view', response: ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => ['type' => 'array', 'items' => self::NOTICE]]], tag: 'dunning')]
    public function notices(CompanyDirectory $companies): JsonResponse
    {
        return response()->json(['data' => DunningController::issued($companies)]);
    }

    #[ApiOperation(summary: 'A reminder as PDF, as it was issued.', scope: 'dunning:read', permission: 'dunning.view', response: ['type' => 'string', 'contentMediaType' => 'application/pdf'], tag: 'dunning')]
    public function pdf(Request $request, string $notice, NoticePdf $pdf, AuditLog $audit): Response
    {
        return DunningController::file(DunningNotice::query()->findOrFail($notice), $pdf, $audit, $this->currentUser($request));
    }

    #[ApiOperation(summary: 'Mail a reminder again to the contacts that get the invoices.', scope: 'dunning:write', permission: 'dunning.run', response: ['type' => 'object', 'required' => ['recipients'], 'properties' => ['recipients' => ['type' => 'integer']]], request: ['type' => 'object', 'properties' => ['confirmed_recipients' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Addresses that are new for the customer: refused unless they are named here.']]], tag: 'dunning')]
    public function send(Request $request, string $notice, Dunning $dunning): JsonResponse
    {
        $model = DunningNotice::query()->findOrFail($notice);
        $recipients = $dunning->recipients($model);
        $dunning->send($model, $recipients, $this->currentUser($request), DunningController::confirmed($request));

        return response()->json(['recipients' => count($recipients)]);
    }

    #[ApiOperation(summary: 'Stop reminding of an invoice, until a day or until it is released.', scope: 'dunning:write', permission: 'dunning.run', response: ['type' => 'object', 'required' => ['held'], 'properties' => ['held' => ['type' => 'boolean']]], request: ['type' => 'object', 'required' => ['reason'], 'properties' => ['reason' => ['type' => 'string'], 'until' => ['type' => ['string', 'null'], 'format' => 'date']]], tag: 'dunning')]
    public function hold(Request $request, string $invoice, Dunning $dunning): JsonResponse
    {
        DunningController::setHold($request, $invoice, $dunning, $this->currentUser($request));

        return response()->json(['held' => true]);
    }

    #[ApiOperation(summary: 'Remind of an invoice again.', scope: 'dunning:write', permission: 'dunning.run', response: ['type' => 'object', 'required' => ['held'], 'properties' => ['held' => ['type' => 'boolean']]], tag: 'dunning')]
    public function release(Request $request, string $invoice, Dunning $dunning): JsonResponse
    {
        $dunning->release($invoice, $this->currentUser($request));

        return response()->json(['held' => false]);
    }

    #[ApiOperation(summary: 'The levels of reminders: days after the due date, fee in the base currency, interest in percent a year (interest_private for private customers, none when left out), texts by language.', scope: 'dunning:read', permission: 'dunning.levels.manage', response: ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => self::LEVELS]], tag: 'dunning')]
    public function levels(Dunning $dunning, TenantContext $tenant): JsonResponse
    {
        return response()->json(['data' => DunningController::describe($dunning->levels()->all(), $dunning, $tenant)]);
    }

    #[ApiOperation(summary: 'Replace all levels, at most five, in the order of their days. Issued reminders stay as they are.', scope: 'dunning:write', permission: 'dunning.levels.manage', response: ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => self::LEVELS]], request: ['type' => 'object', 'required' => ['levels'], 'properties' => ['levels' => self::LEVELS]], tag: 'dunning')]
    public function saveLevels(Request $request, Dunning $dunning, TenantContext $tenant): JsonResponse
    {
        $dunning->saveLevels(DunningController::input($request, $tenant), $this->currentUser($request));

        return $this->levels($dunning, $tenant);
    }
}
