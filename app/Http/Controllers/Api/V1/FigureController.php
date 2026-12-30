<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Controllers\Api\V1;

use App\Api\ApiOperation;
use App\Figures\FigureList;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Every figure of the program from one list (S-2044). */
class FigureController extends Controller
{
    private const array OF = ['type' => 'object', 'required' => ['id', 'name'], 'properties' => ['id' => ['type' => 'string'], 'name' => ['type' => 'string']]];

    private const array UNIT = ['type' => 'string', 'enum' => ['minutes', 'amount', 'percent', 'number'], 'description' => 'Amounts are minor units.'];

    private const array LIST = ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['key', 'unit', 'by', 'period', 'name', 'formula'], 'properties' => [
        'key' => ['type' => 'string'], 'unit' => self::UNIT, 'by' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => FigureList::BY]],
        'period' => ['type' => 'boolean', 'description' => 'False when it says how things stand today, whatever the period.'],
        'name' => ['type' => 'string'], 'formula' => ['type' => 'string'],
    ]]]]];

    private const array VALUES = ['type' => 'object', 'required' => ['from', 'to', 'by', 'data'], 'properties' => [
        'from' => ['type' => 'string', 'format' => 'date'], 'to' => ['type' => 'string', 'format' => 'date'], 'by' => ['type' => 'array', 'items' => ['type' => 'string']],
        'data' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['figure', 'unit', 'state', 'value', 'missing'], 'properties' => [
            'figure' => ['type' => 'string'], 'unit' => self::UNIT, 'project' => self::OF, 'customer' => self::OF, 'person' => self::OF, 'month' => ['type' => 'string', 'description' => 'YYYY-MM'],
            'currency' => ['type' => 'string', 'description' => 'Of an amount; amounts in several currencies are never added.'],
            'state' => ['type' => 'string', 'enum' => ['known', 'not_known']], 'value' => ['type' => ['integer', 'null']],
            'missing' => ['type' => 'integer', 'description' => 'Entries that lack a value or a cost.'],
        ]]],
    ]];

    #[ApiOperation(summary: 'The list of all figures the token user may read: key, unit, what each can be asked by (project, customer, person, month), its name and its formula in the language of the token user. A figure that needs a right or a scope the token lacks is not in it: values of time and cost need the scope rates:read, what was invoiced invoices:read.', scope: 'projects:read', response: self::LIST)]
    public function index(Request $request, FigureList $figures): JsonResponse
    {
        return response()->json(['data' => $figures->for($this->currentUser($request))]);
    }

    #[ApiOperation(summary: 'Values of figures (query): "figures" and "by" are lists with commas, "by" is project without anything else, "from" and "to" are days, both included. Only projects the token user may open count, and of these only those whose figure the user may see; by customer, month or person their values are added, each currency for itself. A value is "not_known" (null) when something in it is missing. By person needs the scope timesheets:read; it has the user and, in projects whose time the user approves, those whose figures the company shows to the user (each look is written down and shown to them). Ten years at most, by month or person two; not more than 10,000 rows.', scope: 'projects:read', response: self::VALUES, invalid: true)]
    public function values(Request $request, FigureList $figures): JsonResponse
    {
        $lists = ['figures' => self::commas($request->query('figures')), 'by' => self::commas($request->query('by', 'project'))];
        $request->merge($lists);
        $request->validate([
            'figures' => ['required', 'array', 'max:20'], 'figures.*' => ['string', 'max:60'],
            'by' => ['required', 'array'], 'by.*' => [Rule::in(FigureList::BY)],
            'from' => ['required', 'date_format:Y-m-d'], 'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        [$from, $to] = [$request->string('from')->toString(), $request->string('to')->toString()];

        return response()->json(['from' => $from, 'to' => $to, 'by' => $lists['by'], 'data' => $figures->values($this->currentUser($request), $lists['figures'], $lists['by'], $from, $to)]);
    }

    /** @return list<string> */
    private static function commas(mixed $value): array
    {
        return is_string($value) ? array_values(array_unique(array_filter(array_map(trim(...), explode(',', $value)), fn (string $part): bool => $part !== ''))) : [];
    }
}
