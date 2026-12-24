<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Bank\Http;

use App\Api\ApiOperation;
use App\Audit\AuditLog;
use App\Documents\Pdf;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Modules\Bank\Domain\CashBook;
use Modules\Bank\Domain\CashEntry;

/** The cash book over the API (S-1733). Amounts are signed integer minor units: money put in is positive. */
class CashApiController extends Controller
{
    private const array ENTRY = ['type' => 'object', 'required' => ['id', 'number', 'day', 'amount_minor', 'balance_minor', 'description'], 'properties' => ['id' => ['type' => 'string'], 'number' => ['type' => 'string'], 'day' => ['type' => 'string', 'format' => 'date'], 'amount_minor' => ['type' => 'integer'], 'balance_minor' => ['type' => 'integer', 'description' => 'The balance after this entry.'], 'description' => ['type' => 'string'], 'reference' => ['type' => ['string', 'null']], 'reverses' => ['type' => ['string', 'null'], 'description' => 'The number of the entry this one takes back.'], 'reason' => ['type' => ['string', 'null']]]];

    private const array REPORT = ['type' => 'object', 'required' => ['month', 'currency', 'opening_minor', 'closing_minor', 'entries', 'sealed'], 'properties' => ['month' => ['type' => 'string'], 'company' => ['type' => 'string'], 'currency' => ['type' => 'string'], 'opening_minor' => ['type' => 'integer'], 'closing_minor' => ['type' => 'integer'], 'balance_minor' => ['type' => 'integer', 'description' => 'The balance of the whole book.'], 'sealed' => ['type' => 'boolean'], 'hash' => ['type' => ['string', 'null']], 'entries' => ['type' => 'array', 'items' => self::ENTRY]]];

    private const array NEW_ENTRY = ['day' => ['type' => 'string', 'format' => 'date'], 'amount_minor' => ['type' => 'integer'], 'description' => ['type' => 'string', 'maxLength' => 200], 'document_no' => ['type' => ['string', 'null'], 'maxLength' => 64]];

    private const array DONE = ['type' => 'object', 'required' => ['done'], 'properties' => ['done' => ['type' => 'boolean']]];

    #[ApiOperation(summary: 'The cash book of one month (query "month" as YYYY-MM, else the current one): opening balance, entries with the balance after each, closing balance. A sealed month is what was sealed.', scope: 'bank:read', permission: 'bank.view', response: ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => self::REPORT]], tag: 'bank')]
    public function index(Request $request, CashBook $book): JsonResponse
    {
        $month = $request->filled('month') ? CashController::chosenMonth($request) : substr($book->today(), 0, 7);

        return response()->json(['data' => [...$book->month($month), 'balance_minor' => $book->balance()]]);
    }

    #[ApiOperation(summary: 'Enter cash put in (positive) or taken out (negative). Refused with 422 for a day in the future or in a sealed month, and when a balance would go below zero. An entry is never changed afterwards.', scope: 'bank:write', permission: 'bank.cash.write', response: ['type' => 'object', 'required' => ['id', 'number'], 'properties' => ['id' => ['type' => 'string'], 'number' => ['type' => 'string']]], status: 201, request: ['type' => 'object', 'required' => ['day', 'amount_minor', 'description'], 'properties' => self::NEW_ENTRY], tag: 'bank')]
    public function store(Request $request, CashBook $book): JsonResponse
    {
        $entry = $book->enter(self::entry($request), $this->currentUser($request));

        return response()->json(['id' => $entry->id, 'number' => $entry->number], 201);
    }

    #[ApiOperation(summary: 'Correct an entry: a reversing entry is written and, with "with_new", the right entry given in the same body. The first entry stays.', scope: 'bank:write', permission: 'bank.cash.write', response: self::DONE, request: ['type' => 'object', 'required' => ['reason'], 'properties' => ['reason' => ['type' => 'string', 'maxLength' => 200], 'with_new' => ['type' => 'boolean'], ...self::NEW_ENTRY]], tag: 'bank')]
    public function correct(Request $request, string $cash, CashBook $book): JsonResponse
    {
        $request->validate(['reason' => ['required', 'string', 'max:200'], 'with_new' => ['nullable', 'boolean']]);
        $entry = CashEntry::query()->findOrFail($cash);
        $book->correct($entry->id, $request->string('reason')->toString(), $request->boolean('with_new') ? self::entry($request) : null, $this->currentUser($request));

        return response()->json(['done' => true]);
    }

    #[ApiOperation(summary: 'Seal an ended month ("month" as YYYY-MM): its report is kept as it is with a hash, and nothing is dated into the month or before it afterwards. It can not be undone.', scope: 'bank:write', permission: 'bank.cash.write', response: self::DONE, request: ['type' => 'object', 'required' => ['month'], 'properties' => ['month' => ['type' => 'string']]], tag: 'bank')]
    public function seal(Request $request, CashBook $book): JsonResponse
    {
        $book->seal(CashController::chosenMonth($request), $this->currentUser($request));

        return response()->json(['done' => true]);
    }

    #[ApiOperation(summary: 'A month of the cash book as a file (query "month" as YYYY-MM and "format" csv or pdf).', scope: 'bank:read', permission: 'bank.view', response: ['type' => 'string', 'contentMediaType' => 'application/octet-stream'], tag: 'bank')]
    public function export(Request $request, CashBook $book, Pdf $pdf, AuditLog $audit): HttpResponse
    {
        return CashController::file($request, $book, $pdf, $audit, $this->currentUser($request));
    }

    /** @return array{day: string, amount_minor: int, description: string, reference: string|null} */
    private static function entry(Request $request): array
    {
        $request->validate([
            'day' => ['required', 'string', 'date_format:Y-m-d'],
            'amount_minor' => ['required', 'integer'],
            'description' => ['required', 'string', 'max:200'],
            'document_no' => ['nullable', 'string', 'max:64'],
        ]);

        return [
            'day' => $request->string('day')->toString(),
            'amount_minor' => $request->integer('amount_minor'),
            'description' => $request->string('description')->toString(),
            'reference' => $request->filled('document_no') ? $request->string('document_no')->toString() : null,
        ];
    }
}
