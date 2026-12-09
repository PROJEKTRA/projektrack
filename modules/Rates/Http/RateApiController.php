<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Rates\Http;

use App\Api\ApiOperation;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Rates\Domain\Rates;
use Modules\Rates\Domain\UserJobRole;

/** Rates of single entries and the end of job roles (BL-038), as in the user interface. */
class RateApiController extends Controller
{
    #[ApiOperation(
        summary: 'Set the sales rate of one time entry before its approval. It wins over every rate rule when the entry is valued at approval; an approved entry keeps its frozen value (422). Audited with the reason. Needs rates.view_sales as well, as in the web.',
        scope: 'rates:write',
        permission: 'rates.override_entry',
        response: ['type' => 'object', 'required' => ['entry', 'rate', 'currency'], 'properties' => ['entry' => ['type' => 'string'], 'rate' => ['type' => 'string'], 'currency' => ['type' => 'string']]],
        request: ['type' => 'object', 'required' => ['rate', 'currency', 'reason'], 'properties' => ['rate' => ['type' => 'string'], 'currency' => ['type' => 'string'], 'reason' => ['type' => 'string', 'minLength' => 10, 'maxLength' => 500]]],
        tag: 'rates',
    )]
    public function entryRate(Request $request, string $entry, Rates $rates): JsonResponse
    {
        RateController::setEntryRate($request, $entry, $rates, $this->currentUser($request));

        return response()->json(['entry' => strtolower($entry), 'rate' => str_replace(',', '.', $request->string('rate')->toString()), 'currency' => $request->string('currency')->toString()]);
    }

    #[ApiOperation(
        summary: 'End the job role of a person on a day (valid_to, Y-m-d). Time after it takes the rates without the role; values already frozen stay. Needs rates.view_sales as well, as in the web.',
        scope: 'rates:write',
        permission: 'rates.manage',
        response: ['type' => 'object', 'required' => ['id', 'valid_to'], 'properties' => ['id' => ['type' => 'string'], 'valid_to' => ['type' => 'string']]],
        request: ['type' => 'object', 'required' => ['valid_to'], 'properties' => ['valid_to' => ['type' => 'string', 'format' => 'date']]],
        tag: 'rates',
    )]
    public function endRole(Request $request, string $assignment, Rates $rates): JsonResponse
    {
        $request->validate(['valid_to' => ['required', 'date_format:Y-m-d']]);
        $row = UserJobRole::query()->findOrFail(strtolower($assignment));
        $rates->endJobRole($row, $request->string('valid_to')->toString(), $this->currentUser($request));

        return response()->json(['id' => $row->id, 'valid_to' => $request->string('valid_to')->toString()]);
    }
}
