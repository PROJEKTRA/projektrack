<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Rates\Http;

use App\Api\ApiOperation;
use App\Audit\AuditLog;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Projects\Contracts\ProjectDirectory;
use Modules\Rates\Domain\ProjectJobRole;
use Modules\Rates\Domain\Rates;
use Modules\Rates\Domain\SurchargeRule;
use Modules\Rates\Domain\Surcharges;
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

    #[ApiOperation(summary: 'Who works in which job in which project. Time booked there takes the rate of the job. Needs rates.view_sales as well.', scope: 'rates:read', permission: 'rates.manage', response: ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => ['type' => 'array', 'items' => self::PROJECT_ROLE]]], tag: 'rates')]
    public function projectRoles(): JsonResponse
    {
        return response()->json(['data' => ProjectJobRole::query()->whereNull('removed_at')->orderByDesc('id')->limit(1000)->get()->map(self::projectRoleRow(...))->all()]);
    }

    #[ApiOperation(summary: 'Give a person a job in a project; a person can have several, and the first is taken where a booking names none. Needs rates.view_sales as well.', scope: 'rates:write', permission: 'rates.manage', response: self::PROJECT_ROLE, status: 201, request: ['type' => 'object', 'required' => ['project_id', 'user_id', 'job_role_id'], 'properties' => ['project_id' => ['type' => 'string'], 'user_id' => ['type' => 'string'], 'job_role_id' => ['type' => 'string']]], tag: 'rates')]
    public function addProjectRole(Request $request, ProjectDirectory $projects, AuditLog $audit): JsonResponse
    {
        return response()->json(self::projectRoleRow(RateController::addProjectRole($request, $projects, $audit, $this->currentUser($request))), 201);
    }

    #[ApiOperation(summary: 'Take a job in a project away. Booked time keeps it, with its rate. Needs rates.view_sales as well.', scope: 'rates:write', permission: 'rates.manage', response: self::PROJECT_ROLE, tag: 'rates')]
    public function removeProjectRole(Request $request, string $assignment, AuditLog $audit): JsonResponse
    {
        return response()->json(self::projectRoleRow(RateController::dropProjectRole($assignment, $audit, $this->currentUser($request))));
    }

    /** @return array<string, string> */
    private static function projectRoleRow(ProjectJobRole $row): array
    {
        return ['id' => $row->id, 'project_id' => $row->project_id, 'user_id' => $row->user_id, 'job_role_id' => $row->job_role_id];
    }

    private const array PROJECT_ROLE = ['type' => 'object', 'required' => ['id', 'project_id', 'user_id', 'job_role_id'], 'properties' => ['id' => ['type' => 'string'], 'project_id' => ['type' => 'string'], 'user_id' => ['type' => 'string'], 'job_role_id' => ['type' => 'string']]];

    private const array SURCHARGE = ['kind' => ['type' => 'string', 'enum' => ['saturday', 'sunday', 'holiday', 'night', 'on_call']], 'scope' => ['type' => 'string', 'enum' => ['tenant', 'company', 'project', 'work_package']], 'scope_id' => ['type' => ['string', 'null']], 'mode' => ['type' => 'string', 'enum' => ['percent', 'amount']], 'value' => ['type' => 'string'], 'currency' => ['type' => ['string', 'null']], 'valid_from' => ['type' => 'string', 'format' => 'date']];

    #[ApiOperation(summary: 'Surcharges on the sales rate, past ones too.', scope: 'rates:read', permission: 'rates.manage', response: ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['id' => ['type' => 'string'], ...self::SURCHARGE, 'name' => ['type' => 'string'], 'valid_to' => ['type' => ['string', 'null']]]]]]], tag: 'rates')]
    public function surcharges(CompanyDirectory $companies, ProjectDirectory $projects): JsonResponse
    {
        return response()->json(['data' => SurchargeController::rows($companies, $projects)]);
    }

    #[ApiOperation(summary: 'A surcharge from a day on: percent of the rate, or an amount per hour with a currency. Night and on-call need the scope work_package. Values already frozen stay.', scope: 'rates:write', permission: 'rates.manage', response: ['type' => 'object', 'required' => ['id'], 'properties' => ['id' => ['type' => 'string']]], status: 201, request: ['type' => 'object', 'required' => ['kind', 'scope', 'mode', 'value', 'valid_from'], 'properties' => self::SURCHARGE], tag: 'rates')]
    public function addSurcharge(Request $request, Surcharges $surcharges): JsonResponse
    {
        return response()->json(['id' => $surcharges->add(SurchargeController::input($request), $this->currentUser($request))->id], 201);
    }

    #[ApiOperation(summary: 'End a surcharge on a day (valid_to). Values already frozen keep it.', scope: 'rates:write', permission: 'rates.manage', response: ['type' => 'object', 'required' => ['id', 'valid_to'], 'properties' => ['id' => ['type' => 'string'], 'valid_to' => ['type' => 'string']]], request: ['type' => 'object', 'required' => ['valid_to'], 'properties' => ['valid_to' => ['type' => 'string', 'format' => 'date']]], tag: 'rates')]
    public function endSurcharge(Request $request, string $surcharge, Surcharges $surcharges): JsonResponse
    {
        $request->validate(['valid_to' => ['required', 'date_format:Y-m-d']]);
        $rule = SurchargeRule::query()->findOrFail($surcharge);
        $surcharges->end($rule, $request->string('valid_to')->toString(), $this->currentUser($request));

        return response()->json(['id' => $rule->id, 'valid_to' => $request->string('valid_to')->toString()]);
    }
}
