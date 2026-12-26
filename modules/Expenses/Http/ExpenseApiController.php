<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Expenses\Http;

use App\Api\ApiOperation;
use App\Audit\AuditLog;
use App\Files\FileStore;
use App\Http\Controllers\Controller;
use App\SavedViews\MovingMonth;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Modules\Expenses\Domain\Expense;
use Modules\Expenses\Domain\Expenses;
use Modules\Projects\Contracts\ProjectDirectory;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ExpenseApiController extends Controller
{
    private const array ROW = [
        'type' => 'object',
        'required' => ['id', 'project_id', 'type', 'spent_on', 'amount_minor', 'currency', 'status'],
        'properties' => ['id' => ['type' => 'string'], 'project_id' => ['type' => 'string'], 'project' => ['type' => 'string'], 'person' => ['type' => 'string'], 'type' => ['type' => 'string', 'enum' => Expense::TYPES], 'spent_on' => ['type' => 'string', 'format' => 'date'], 'description' => ['type' => 'string'], 'quantity' => ['type' => ['string', 'null']], 'unit_rate' => ['type' => ['string', 'null']], 'amount_minor' => ['type' => 'integer'], 'tax_minor' => ['type' => 'integer'], 'currency' => ['type' => 'string'], 'rebillable' => ['type' => 'boolean'], 'receipt' => ['type' => 'boolean'], 'status' => ['type' => 'string', 'enum' => ['draft', 'submitted', 'approved', 'rejected']], 'reject_reason' => ['type' => ['string', 'null']], 'paid_back_on' => ['type' => ['string', 'null'], 'format' => 'date'], 'paid_reference' => ['type' => ['string', 'null'], 'maxLength' => 120], 'for' => ['type' => ['string', 'null'], 'description' => 'Only of what waits: whose deputy the token user is for this expense (S-1844).'], 'decided' => ['type' => ['object', 'null'], 'description' => 'Of an approved expense: who approved it, and whose deputy that was.', 'properties' => ['by' => ['type' => 'string'], 'for' => ['type' => ['string', 'null']]]], 'undone_payments' => ['type' => 'array', 'description' => 'Only in the list of the approver.', 'items' => ['type' => 'object']]],
    ];

    private const array ROWS = ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => ['type' => 'array', 'items' => self::ROW]]];

    private const array INPUT = ['type' => 'object', 'required' => ['project_id', 'type', 'spent_on', 'description'], 'properties' => ['project_id' => ['type' => 'string'], 'type' => ['type' => 'string', 'enum' => Expense::TYPES], 'spent_on' => ['type' => 'string', 'format' => 'date'], 'description' => ['type' => 'string'], 'quantity' => ['type' => ['string', 'null']], 'rate_id' => ['type' => ['string', 'null']], 'amount' => ['type' => ['string', 'null']], 'tax' => ['type' => ['string', 'null']], 'currency' => ['type' => ['string', 'null']], 'rebillable' => ['type' => 'boolean'], 'receipt' => ['type' => 'string', 'contentMediaType' => 'application/octet-stream']]];

    private const array SAVED = ['type' => 'object', 'required' => ['id', 'amount_minor', 'currency', 'status'], 'properties' => ['id' => ['type' => 'string'], 'amount_minor' => ['type' => 'integer'], 'currency' => ['type' => 'string'], 'status' => ['type' => 'string']]];

    private const array IDS = ['type' => 'array', 'items' => ['type' => 'string']];

    private const array RATE = ['type' => 'object', 'required' => ['id', 'type', 'name', 'rate', 'currency', 'valid_from'], 'properties' => ['id' => ['type' => 'string'], 'type' => ['type' => 'string'], 'name' => ['type' => 'string'], 'rate' => ['type' => 'string'], 'currency' => ['type' => 'string'], 'valid_from' => ['type' => 'string', 'format' => 'date'], 'valid_to' => ['type' => ['string', 'null']]]];

    #[ApiOperation(summary: 'Expenses of the token user in a month ("month", YYYY-MM, "this" or "last", default this one).', scope: 'expenses:read', permission: 'expenses.view', response: self::ROWS, tag: 'expenses')]
    public function index(Request $request, Expenses $expenses, ProjectDirectory $projects): JsonResponse
    {
        return response()->json(['data' => ExpenseController::own($this->currentUser($request), ExpenseController::month($request, $expenses), $projects)]);
    }

    #[ApiOperation(summary: 'Enter an expense. Mileage and per diems take a quantity and a rate, all others an amount with tax. "rebillable" is true when left out. A receipt (PDF or image) is sent as multipart/form-data.', scope: 'expenses:write', permission: 'expenses.submit', response: self::SAVED, request: self::INPUT, tag: 'expenses')]
    public function store(Request $request, Expenses $expenses): JsonResponse
    {
        [$data, $receipt] = ExpenseController::input($request);

        return response()->json($expenses->enter($this->currentUser($request), $data, $receipt)->only(['id', 'amount_minor', 'currency', 'status']));
    }

    #[ApiOperation(summary: 'Change the own draft or a returned expense; a new receipt replaces the old one.', scope: 'expenses:write', permission: 'expenses.submit', response: self::SAVED, request: self::INPUT, tag: 'expenses')]
    public function update(Request $request, string $expense, Expenses $expenses): JsonResponse
    {
        [$data, $receipt] = ExpenseController::input($request);

        return response()->json($expenses->change(Expense::query()->findOrFail($expense), $this->currentUser($request), $data, $receipt)->only(['id', 'amount_minor', 'currency', 'status']));
    }

    #[ApiOperation(summary: 'Delete the own draft or a returned expense with its receipt; one that was approved before stays.', scope: 'expenses:write', permission: 'expenses.submit', response: ['type' => 'object', 'required' => ['removed'], 'properties' => ['removed' => ['type' => 'boolean']]], tag: 'expenses')]
    public function destroy(Request $request, string $expense, Expenses $expenses): JsonResponse
    {
        $expenses->remove(Expense::query()->findOrFail($expense), $this->currentUser($request));

        return response()->json(['removed' => true]);
    }

    #[ApiOperation(summary: 'Hand own drafts in for approval.', scope: 'expenses:write', permission: 'expenses.submit', response: ['type' => 'object', 'required' => ['submitted'], 'properties' => ['submitted' => ['type' => 'integer']]], request: ['type' => 'object', 'required' => ['ids'], 'properties' => ['ids' => self::IDS]], tag: 'expenses')]
    public function submit(Request $request, Expenses $expenses): JsonResponse
    {
        return response()->json(['submitted' => $expenses->submit($this->currentUser($request), ExpenseController::ids($request))]);
    }

    #[ApiOperation(summary: 'Expenses of others that wait for a decision of the token user; "month" (YYYY-MM, "this" or "last"), "user_id" and "project_id" narrow the list.', scope: 'expenses:read', response: self::ROWS, tag: 'expenses')]
    public function approvals(Request $request, Expenses $expenses, ProjectDirectory $projects): JsonResponse
    {
        $user = $this->currentUser($request);
        ExpenseController::ensureApprover($user);
        $request->validate(['month' => ['nullable', MovingMonth::RULE]]);

        return response()->json(['data' => ExpenseController::waiting($user, $expenses, $projects, [...ExpenseController::only($request), ...($request->filled('month') ? ['state' => 'waiting', 'month' => $request->string('month')->toString()] : [])])]);
    }

    #[ApiOperation(summary: 'Approve waiting expenses, or reject them (also approved ones that no invoice holds) with a reason. With "seen", the time the list was read, expenses handed in again since are skipped. Ids the token user does not decide on are skipped.', scope: 'expenses:write', response: ['type' => 'object', 'required' => ['decided'], 'properties' => ['decided' => ['type' => 'integer']]], request: ['type' => 'object', 'required' => ['ids', 'decision'], 'properties' => ['ids' => self::IDS, 'decision' => ['type' => 'string', 'enum' => ['approve', 'reject']], 'reason' => ['type' => ['string', 'null']], 'seen' => ['type' => ['string', 'null'], 'format' => 'date-time']]], tag: 'expenses')]
    public function decide(Request $request, Expenses $expenses): JsonResponse
    {
        return response()->json(['decided' => ExpenseController::decision($request, $this->currentUser($request), $expenses)]);
    }

    #[ApiOperation(summary: 'Approved expenses of others the token user decides on, with the day they were paid back to the person and the reference of the payment, if they were; "undone_payments" lists the payments taken back, with who, when and why, the latest first. "payment" is "open" or "paid"; left out, all. All of them are of the month ("month", YYYY-MM, "this" or "last", default this one) they were spent in, the paid back ones of the month they were paid back in, and the open ones are of every month. "user_id" and "project_id" narrow the list. Needs the company wide right to approve.', scope: 'expenses:read', permission: 'expenses.approve', response: self::ROWS, tag: 'expenses')]
    public function approved(Request $request, Expenses $expenses, ProjectDirectory $projects): JsonResponse
    {
        return response()->json(['data' => ExpenseController::approved($this->currentUser($request), ExpenseController::month($request, $expenses), ExpenseController::payment($request), $expenses, $projects, ExpenseController::only($request))]);
    }

    #[ApiOperation(summary: 'The list of approved expenses as a CSV file ("format" csv or xlsx), with the same "month", "payment", "user_id" and "project_id" filters as the list. Amounts in minor units and as decimals of the currency; with the id, quantity and rate, who approved and who paid back, the receipt and the reference of the payment.', scope: 'expenses:read', permission: 'expenses.approve', response: ['type' => 'string', 'contentMediaType' => 'text/csv'], tag: 'expenses')]
    public function export(Request $request, Expenses $expenses, ProjectDirectory $projects, AuditLog $audit): Response
    {
        return ExpenseController::exportFile($request, $this->currentUser($request), $expenses, $projects, $audit);
    }

    #[ApiOperation(summary: 'Mark approved expenses of others as paid back to the person on a day ("paid_back_on", not in the future and not before the approval) with an optional "reference" (plain text, up to 120 characters, such as the reference of the bank transfer). Ids that cannot be marked (not approved, not of others, paid back already) are skipped and not counted; none left is refused; one approved after the day refuses all. The expense and its amounts do not change. Needs the company wide right to approve.', scope: 'expenses:write', permission: 'expenses.approve', response: ['type' => 'object', 'required' => ['paid_back'], 'properties' => ['paid_back' => ['type' => 'integer']]], request: ['type' => 'object', 'required' => ['ids', 'paid_back_on'], 'properties' => ['ids' => self::IDS, 'paid_back_on' => ['type' => 'string', 'format' => 'date'], 'reference' => ['type' => ['string', 'null'], 'maxLength' => 120]]], tag: 'expenses', invalid: true)]
    public function payBack(Request $request, Expenses $expenses): JsonResponse
    {
        return response()->json(['paid_back' => ExpenseController::paying($request, $this->currentUser($request), $expenses)]);
    }

    #[ApiOperation(summary: 'Take the mark "paid back" off expenses again. The payment stays in the records as undone, with who, when and the reason (up to 500 characters).', scope: 'expenses:write', permission: 'expenses.approve', response: ['type' => 'object', 'required' => ['undone'], 'properties' => ['undone' => ['type' => 'integer']]], request: ['type' => 'object', 'required' => ['ids', 'reason'], 'properties' => ['ids' => self::IDS, 'reason' => ['type' => 'string', 'maxLength' => 500]]], tag: 'expenses', invalid: true)]
    public function undoPayBack(Request $request, Expenses $expenses): JsonResponse
    {
        return response()->json(['undone' => ExpenseController::undoing($request, $this->currentUser($request), $expenses)]);
    }

    #[ApiOperation(summary: 'The receipt of an own expense or of one the token user decides on.', scope: 'expenses:read', response: ['type' => 'string', 'contentMediaType' => 'application/octet-stream'], tag: 'expenses')]
    public function receipt(Request $request, string $expense, Expenses $expenses, FileStore $files): StreamedResponse
    {
        return $files->download($expenses->receipt(Expense::query()->findOrFail($expense), $this->currentUser($request)), false);
    }

    #[ApiOperation(summary: 'Rates for mileage and per diems, also ended ones.', scope: 'expenses:read', permission: 'expenses.submit', response: ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => ['type' => 'array', 'items' => self::RATE]]], tag: 'expenses')]
    public function rates(): JsonResponse
    {
        return response()->json(['data' => ExpenseRateController::all()]);
    }

    #[ApiOperation(summary: 'Add a rate for mileage or per diems.', scope: 'expenses:write', permission: 'expenses.types.manage', response: self::RATE, request: ['type' => 'object', 'required' => ['type', 'name', 'rate', 'currency', 'valid_from'], 'properties' => ['type' => ['type' => 'string', 'enum' => Expense::RATED], 'name' => ['type' => 'string'], 'rate' => ['type' => 'string'], 'currency' => ['type' => 'string'], 'valid_from' => ['type' => 'string', 'format' => 'date']]], tag: 'expenses')]
    public function storeRate(Request $request, AuditLog $audit): JsonResponse
    {
        return response()->json(ExpenseController::rate(ExpenseRateController::add($request, $this->currentUser($request), $audit)));
    }

    #[ApiOperation(summary: 'Delete a rate no expense was counted at.', scope: 'expenses:write', permission: 'expenses.types.manage', response: ['type' => 'object', 'required' => ['removed'], 'properties' => ['removed' => ['type' => 'boolean']]], tag: 'expenses')]
    public function destroyRate(Request $request, string $expense_rate, AuditLog $audit): JsonResponse
    {
        ExpenseRateController::delete($expense_rate, $this->currentUser($request), $audit);

        return response()->json(['removed' => true]);
    }

    #[ApiOperation(summary: 'End a rate on a day. Expenses entered with it stay as they are.', scope: 'expenses:write', permission: 'expenses.types.manage', response: self::RATE, request: ['type' => 'object', 'required' => ['valid_to'], 'properties' => ['valid_to' => ['type' => 'string', 'format' => 'date']]], tag: 'expenses')]
    public function endRate(Request $request, string $expense_rate, AuditLog $audit): JsonResponse
    {
        return response()->json(ExpenseController::rate(ExpenseRateController::stop($request, $expense_rate, $this->currentUser($request), $audit)));
    }
}
