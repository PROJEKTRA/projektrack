<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Rates\Http;

use App\Api\ApiOperation;
use App\Audit\AuditLog;
use App\Http\Controllers\Controller;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Projects\Contracts\ProjectDirectory;
use Modules\Rates\Contracts\TimeValues;
use Modules\Rates\Domain\ExchangeRate;
use Modules\Rates\Domain\Margins;
use Modules\Rates\Domain\ProjectJobRole;
use Modules\Rates\Domain\RateRule;
use Modules\Rates\Domain\Rates;
use Modules\Rates\Domain\SurchargeRule;
use Modules\Rates\Domain\Surcharges;
use Modules\Rates\Domain\UserJobRole;
use Modules\Rates\Domain\WorkRoles;
use Modules\Timesheets\Contracts\ApprovedTime;

/** Rates of single entries and the end of job roles (BL-038), as in the user interface. */
class RateApiController extends Controller
{
    private const array RULE = ['type' => 'object', 'required' => ['id', 'scope', 'rate', 'currency', 'valid_from'], 'properties' => ['id' => ['type' => 'string'], 'kind' => ['type' => 'string'], 'scope' => ['type' => 'string'], 'scope_id' => ['type' => ['string', 'null']], 'job_role_id' => ['type' => ['string', 'null']], 'rate' => ['type' => 'string'], 'currency' => ['type' => 'string'], 'valid_from' => ['type' => 'string', 'format' => 'date'], 'valid_to' => ['type' => ['string', 'null']]]];

    private const array MARGIN = ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['id', 'number', 'name', 'currency', 'minutes', 'sales_minor', 'cost_minor', 'margin_minor', 'without_sales', 'without_cost'], 'properties' => ['id' => ['type' => 'string'], 'number' => ['type' => 'string'], 'name' => ['type' => 'string'], 'currency' => ['type' => 'string'], 'minutes' => ['type' => 'integer'], 'sales_minor' => ['type' => 'integer'], 'cost_minor' => ['type' => 'integer'], 'margin_minor' => ['type' => ['integer', 'null']], 'without_sales' => ['type' => 'integer'], 'without_cost' => ['type' => 'integer']]]]]];

    #[ApiOperation(
        summary: 'A rate per hour from a day on; the one before on the same level ends the day before. scope_id names the client, contract, project, person or job role; job_role_id limits a rate of a project, client or contract to one role. A rate agreed on a work package stays above a contract rate. Values already frozen stay. A sales rate is above 0 (work that is not charged is marked as not billable), a cost rate may be 0. A cost rate needs rates.view_cost, and every call rates.view_sales, as in the web.',
        scope: 'rates:write',
        permission: 'rates.manage',
        response: self::RULE,
        status: 201,
        request: ['type' => 'object', 'required' => ['scope', 'rate', 'currency', 'valid_from'], 'properties' => ['kind' => ['type' => 'string', 'enum' => ['sales', 'cost']], 'scope' => ['type' => 'string', 'enum' => ['tenant', 'job_role', 'user', 'company', 'project', 'contract']], 'scope_id' => ['type' => ['string', 'null']], 'job_role_id' => ['type' => ['string', 'null']], 'rate' => ['type' => 'string'], 'currency' => ['type' => 'string'], 'valid_from' => ['type' => 'string', 'format' => 'date']]],
        tag: 'rates',
    )]
    public function addRule(Request $request, Rates $rates, CompanyDirectory $companies, ProjectDirectory $projects): JsonResponse
    {
        // A new rate is open; an end sent along must not be dropped without a word.
        $request->validate(['valid_to' => ['prohibited']]);

        return response()->json(self::ruleRow(RateController::addRule($request, $rates, $companies, $projects, $this->currentUser($request))), 201);
    }

    #[ApiOperation(summary: 'Every rate per hour with its level, days and amount, also those that ended, the latest first, 100 per page ("page"); kind=sales or kind=cost keeps one kind. Cost rates only with rates.view_cost. Which one counts: the rate set for one entry, then work_package, contract, project, company, user, job_role, tenant. Needs rates.view_sales as well.', scope: 'rates:read', permission: 'rates.manage', response: ['type' => 'object', 'required' => ['data', 'page', 'pages'], 'properties' => ['data' => ['type' => 'array', 'items' => self::RULE], 'page' => ['type' => 'integer'], 'pages' => ['type' => 'integer']]], tag: 'rates')]
    public function rules(Request $request): JsonResponse
    {
        $request->validate(['kind' => ['sometimes', Rule::in(['sales', 'cost'])]]);
        $page = RateRule::query()->when(! $this->currentUser($request)->can('rates.view_cost'), fn ($q) => $q->where('kind', 'sales'))
            ->when($request->filled('kind'), fn ($q) => $q->where('kind', $request->string('kind')->toString()))
            ->orderByDesc('valid_from')->orderByDesc('id')->paginate(100);

        return response()->json(['data' => array_map(self::ruleRow(...), array_values($page->items())), 'page' => $page->currentPage(), 'pages' => $page->lastPage()]);
    }

    private const array EXCHANGE = ['type' => 'object', 'required' => ['id', 'from_currency', 'to_currency', 'rate', 'rate_date'], 'properties' => ['id' => ['type' => 'string'], 'from_currency' => ['type' => 'string'], 'to_currency' => ['type' => 'string'], 'rate' => ['type' => 'string'], 'rate_date' => ['type' => 'string', 'format' => 'date']]];

    #[ApiOperation(summary: 'The stored exchange rates, the latest day first, 100 per page ("page"). One unit of from_currency is rate units of to_currency. EUR and BAM are fixed (1 EUR = 1.95583 BAM) and not in the list. Needs rates.view_sales as well.', scope: 'rates:read', permission: 'rates.manage', response: ['type' => 'object', 'required' => ['data', 'page', 'pages'], 'properties' => ['data' => ['type' => 'array', 'items' => self::EXCHANGE], 'page' => ['type' => 'integer'], 'pages' => ['type' => 'integer']]], tag: 'rates')]
    public function exchangeRates(): JsonResponse
    {
        $page = ExchangeRate::query()->orderByDesc('rate_date')->orderByDesc('id')->paginate(100);

        return response()->json(['data' => array_map(self::exchangeRow(...), array_values($page->items())), 'page' => $page->currentPage(), 'pages' => $page->lastPage()]);
    }

    #[ApiOperation(summary: 'Store the exchange rate of a day, today or before. One of the same pair and day is replaced; values already frozen and issued invoices stay. Needs rates.view_sales as well.', scope: 'rates:write', permission: 'rates.manage', response: self::EXCHANGE, status: 201, request: ['type' => 'object', 'required' => ['from_currency', 'to_currency', 'rate', 'rate_date'], 'properties' => ['from_currency' => ['type' => 'string'], 'to_currency' => ['type' => 'string'], 'rate' => ['type' => 'string'], 'rate_date' => ['type' => 'string', 'format' => 'date']]], tag: 'rates')]
    public function addExchangeRate(Request $request, TenantContext $tenant, AuditLog $audit): JsonResponse
    {
        return response()->json(self::exchangeRow(RateController::addExchange($request, $tenant, $audit, $this->currentUser($request))), 201);
    }

    /** @return array<string, string> */
    private static function exchangeRow(ExchangeRate $row): array
    {
        return ['id' => $row->id, 'from_currency' => $row->from_currency, 'to_currency' => $row->to_currency, 'rate' => $row->rate, 'rate_date' => $row->rate_date->toDateString()];
    }

    #[ApiOperation(summary: 'End a rate on a day (valid_to, Y-m-d). Values already frozen stay. Needs rates.view_sales as well, and rates.view_cost for a cost rate.', scope: 'rates:write', permission: 'rates.manage', response: self::RULE, request: ['type' => 'object', 'required' => ['valid_to'], 'properties' => ['valid_to' => ['type' => 'string', 'format' => 'date']]], tag: 'rates')]
    public function endRule(Request $request, string $rule, Rates $rates): JsonResponse
    {
        return response()->json(self::ruleRow(RateController::endRule($request, $rule, $rates, $this->currentUser($request))));
    }

    #[ApiOperation(summary: 'Approved time of a period (query: from and to, Y-m-d) for each project: minutes, sales value, cost and margin in minor units of the currency of the project. margin_minor is null for a project that is not billed by time, and while without_sales or without_cost is above 0. Needs rates.view_cost and rates.view_sales.', scope: 'rates:read', permission: 'rates.view_cost', response: self::MARGIN, tag: 'rates', invalid: true)]
    public function margin(Request $request, Margins $margins): JsonResponse
    {
        $request->validate(['from' => ['required', 'date_format:Y-m-d'], 'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from']]);

        return response()->json(['data' => $margins->between($request->string('from')->toString(), $request->string('to')->toString())]);
    }

    #[ApiOperation(summary: 'Give a value to approved time of a period ("from", "to") that has none, by the rates of its days. What has a value keeps it, so sending it twice changes nothing more. Needs rates.view_cost and rates.view_sales as well.', scope: 'rates:write', permission: 'rates.manage', response: ['type' => 'object', 'required' => ['valued'], 'properties' => ['valued' => ['type' => 'integer', 'description' => 'How many values were given now: the sale and the cost of an entry count each. What still has none is told by the margin (without_sales, without_cost).']]], request: ['type' => 'object', 'required' => ['from', 'to'], 'properties' => ['from' => ['type' => 'string', 'format' => 'date'], 'to' => ['type' => 'string', 'format' => 'date']]], tag: 'rates')]
    public function valueMissing(Request $request, ProjectDirectory $projects, ApprovedTime $time, TimeValues $values): JsonResponse
    {
        return response()->json(['valued' => RateController::value($request, $projects, $time, $values, $this->currentUser($request))]);
    }

    #[ApiOperation(summary: 'Add a job role to the list of the company. Needs rates.view_sales as well.', scope: 'rates:write', permission: 'rates.manage', response: ['type' => 'object', 'required' => ['id', 'name'], 'properties' => ['id' => ['type' => 'string'], 'name' => ['type' => 'string']]], status: 201, request: ['type' => 'object', 'required' => ['name'], 'properties' => ['name' => ['type' => 'string', 'maxLength' => 120]]], tag: 'rates')]
    public function addJobRole(Request $request, TenantContext $tenant, AuditLog $audit): JsonResponse
    {
        $role = RateController::addJobRole($request, $tenant, $audit, $this->currentUser($request));

        return response()->json(['id' => $role->id, 'name' => $role->name], 201);
    }

    #[ApiOperation(summary: 'Rename a job role or retire it (retired true) or bring it back (retired false). A retired role is offered nowhere for new entries; what was booked, priced and issued with it stays. Needs rates.view_sales as well.', scope: 'rates:write', permission: 'rates.manage', response: ['type' => 'object', 'required' => ['id', 'name', 'retired'], 'properties' => ['id' => ['type' => 'string'], 'name' => ['type' => 'string'], 'retired' => ['type' => 'boolean']]], request: ['type' => 'object', 'required' => ['name'], 'properties' => ['name' => ['type' => 'string', 'maxLength' => 120], 'retired' => ['type' => 'boolean']]], tag: 'rates')]
    public function updateJobRole(Request $request, string $role, TenantContext $tenant, AuditLog $audit): JsonResponse
    {
        $row = RateController::changeJobRole($request, $role, $tenant, $audit, $this->currentUser($request));

        return response()->json(['id' => $row->id, 'name' => $row->name, 'retired' => $row->retired_at !== null]);
    }

    private const array WORK_ROLE = ['type' => 'object', 'required' => ['id', 'name', 'retired', 'deletable', 'people', 'projects', 'work_packages', 'use'], 'properties' => [
        'id' => ['type' => 'string'], 'name' => ['type' => 'string'], 'retired' => ['type' => 'boolean'], 'deletable' => ['type' => 'boolean'],
        'people' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['id' => ['type' => 'string'], 'user_id' => ['type' => 'string'], 'user' => ['type' => 'string'], 'valid_from' => ['type' => 'string', 'format' => 'date'], 'valid_to' => ['type' => ['string', 'null']]]]],
        'projects' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['id' => ['type' => 'string'], 'project_id' => ['type' => 'string'], 'project' => ['type' => 'string'], 'user_id' => ['type' => 'string'], 'user' => ['type' => 'string']]]],
        'work_packages' => ['type' => 'integer'],
        'use' => ['type' => 'object', 'additionalProperties' => ['type' => 'integer']],
    ]];

    #[ApiOperation(summary: 'Every job role with the people who hold it, the projects where somebody works in it, the number of work packages assigned to it and what else names it (use: rates, time_entries, timers, recurring_bookings, quote_lines). A role with deletable false cannot be deleted. Needs rates.view_sales as well.', scope: 'rates:read', permission: 'rates.manage', response: ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => ['type' => 'array', 'items' => self::WORK_ROLE]]], tag: 'rates')]
    public function jobRoles(Request $request, WorkRoles $roles, ProjectDirectory $projects): JsonResponse
    {
        // Without what names it, "use" is an empty object, never an empty list.
        return response()->json(['data' => array_map(fn (array $r): array => [...$r, 'use' => (object) $r['use']], $roles->overview($projects, $this->currentUser($request)))]);
    }

    #[ApiOperation(summary: 'Delete a job role that has no history; its assignments to people, projects and work packages are removed with it, and a work package without another role is open to all members again. A role named by a rate, time entry, timer, recurring booking, quote line or approved time of a person who held it is not deleted (422, field role): retire it instead. Needs rates.view_sales as well.', scope: 'rates:write', permission: 'rates.manage', response: ['type' => 'object', 'required' => ['id', 'removed'], 'properties' => ['id' => ['type' => 'string'], 'removed' => ['type' => 'object', 'additionalProperties' => ['type' => 'integer']]]], tag: 'rates')]
    public function deleteJobRole(Request $request, string $role, WorkRoles $roles): JsonResponse
    {
        return response()->json(['id' => strtolower($role), 'removed' => $roles->delete($role, $this->currentUser($request))]);
    }

    /** @return array<string, string|null> */
    private static function ruleRow(RateRule $rule): array
    {
        return ['id' => $rule->id, 'kind' => $rule->kind, 'scope' => $rule->scope, 'scope_id' => $rule->scope_id, 'job_role_id' => $rule->job_role_id, 'rate' => $rule->rate, 'currency' => $rule->currency, 'valid_from' => $rule->valid_from->toDateString(), 'valid_to' => $rule->valid_to?->toDateString()];
    }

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
        $request->validate(['valid_to' => ['required', 'date_format:Y-m-d', 'before:2100-01-01']]);
        $row = UserJobRole::query()->findOrFail(strtolower($assignment));
        $rates->endJobRole($row, $request->string('valid_to')->toString(), $this->currentUser($request));

        return response()->json(['id' => $row->id, 'valid_to' => $request->string('valid_to')->toString()]);
    }

    #[ApiOperation(summary: 'Give a person a job role from a day on; the one before ends the day before. Refused (422) when a later one is there already, or the role is retired. Needs rates.view_sales as well.', scope: 'rates:write', permission: 'rates.manage', response: ['type' => 'object', 'required' => ['id', 'user_id', 'job_role_id', 'valid_from'], 'properties' => ['id' => ['type' => 'string'], 'user_id' => ['type' => 'string'], 'job_role_id' => ['type' => 'string'], 'valid_from' => ['type' => 'string', 'format' => 'date']]], status: 201, request: ['type' => 'object', 'required' => ['user_id', 'job_role_id', 'valid_from'], 'properties' => ['user_id' => ['type' => 'string'], 'job_role_id' => ['type' => 'string'], 'valid_from' => ['type' => 'string', 'format' => 'date']]], tag: 'rates')]
    public function assign(Request $request, AuditLog $audit): JsonResponse
    {
        $row = RateController::assignRole($request, $audit, $this->currentUser($request));

        return response()->json(['id' => $row->id, 'user_id' => $row->user_id, 'job_role_id' => $row->job_role_id, 'valid_from' => $request->string('valid_from')->toString()], 201);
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
