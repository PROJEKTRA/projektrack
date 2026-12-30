<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Controlling\Http;

use App\Api\ApiOperation;
use App\Http\Controllers\Controller;
use App\Models\ApiToken;
use App\Modules\TenantModules;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Controlling\Domain\Revenue;
use Modules\Controlling\Domain\RevenueForecast;
use Modules\Projects\Domain\Project;
use Modules\Quotes\Contracts\ComingQuotes;

/** What will probably be invoiced in the next months, and why (S-2032). */
class RevenueForecastController extends Controller
{
    private const array INT = ['type' => 'integer'];

    private const array PARTS = [
        'approved_minor' => ['type' => 'integer', 'description' => 'Approved time by the hour on no issued invoice, less down payments that no invoice has taken off yet, in the first month; it can be negative.'],
        'repeated_minor' => ['type' => 'integer', 'description' => 'Repeated invoices in the month of their day, and their drafts that wait.'],
        'planned_minor' => ['type' => 'integer', 'description' => 'Planned less approved hours of open work packages by the hour, over the working days that are left, at the rate of the day.'],
        'agreed_minor' => ['type' => 'integer', 'description' => 'Agreed prices less what was invoiced, in the month the contract ends.'],
        'late_minor' => ['type' => 'integer', 'description' => 'The part of the sum that should have come before.'], 'sum_minor' => self::INT,
    ];

    private const array MONEY = ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['currency', 'minor'], 'properties' => ['currency' => ['type' => 'string'], 'count' => self::INT, 'minor' => self::INT]]];

    private const array FORECAST = ['type' => 'object', 'required' => ['months', 'rows', 'sums', 'total', 'beside', 'quotes'], 'properties' => [
        'months' => ['type' => 'array', 'items' => ['type' => 'string', 'description' => 'YYYY-MM']],
        'rows' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['month', 'currency'], 'properties' => ['month' => ['type' => 'string'], 'currency' => ['type' => 'string'], ...self::PARTS]]],
        'sums' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['currency'], 'properties' => ['currency' => ['type' => 'string'], ...self::PARTS]]],
        'total' => ['type' => 'object', 'description' => 'All currencies in that of the company, null without an exchange rate for one of them.', 'required' => ['currency', 'minor', 'months', 'converted', 'missing'], 'properties' => [
            'currency' => ['type' => 'string'], 'minor' => ['type' => ['integer', 'null']], 'months' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['month' => ['type' => 'string'], 'minor' => ['type' => ['integer', 'null']]]]],
            'converted' => ['type' => 'boolean'], 'missing' => ['type' => 'array', 'items' => ['type' => 'string']],
        ]],
        'beside' => ['type' => 'object', 'description' => 'What is in no sum: hours without a rate, hours without days, and rests of agreed prices whose contract has no end or whose invoices name no contract.', 'properties' => [
            'without_rate_minutes' => self::INT, 'without_days_minutes' => self::INT, 'agreed' => self::MONEY, 'agreed_hidden' => ['type' => 'boolean', 'description' => 'Agreed prices are left out, as the budget may not be seen.'],
        ]],
        'quotes' => ['type' => ['object', 'null'], 'description' => 'Never in a sum; null without the right to see quotes or for one project.', 'properties' => ['open' => self::MONEY, 'accepted' => self::MONEY]],
    ]];

    public function __construct(private readonly Revenue $revenue, private readonly RevenueForecast $forecast, private readonly TenantModules $modules, private readonly TenantContext $tenant) {}

    public function index(Request $request): Response
    {
        return Inertia::render('Controlling::RevenueForecast', ['forecast' => $this->asked($request)]);
    }

    #[ApiOperation(summary: 'What will probably be invoiced in the next six months, by month and currency, each part by itself; quotes stand beside and are never in a sum. Query: "project_id" for one project. Only projects in which the token user may see invoices and the value of time count; repeated invoices for no project only for who may see all of them. Needs the scopes invoices:read and rates:read as well, and quotes:read for quotes.', scope: 'controlling:read', permission: 'controlling.view', response: self::FORECAST, tag: 'controlling', notFound: true, invalid: true)]
    public function show(Request $request): JsonResponse
    {
        return response()->json($this->asked($request));
    }

    /** @return array<string, mixed> */
    private function asked(Request $request): array
    {
        abort_unless($this->modules->isEnabled('invoices'), 404);
        $user = $this->currentUser($request);
        $whole = $this->revenue->whole($user);
        $projects = $this->revenue->visible($user);
        abort_if(! $whole && $projects === [], 403);
        $request->validate(['project_id' => ['nullable', 'string']]);
        if ($request->filled('project_id')) {
            $id = $request->string('project_id')->lower()->toString();
            abort_unless(isset($projects[$id]), 404);
            [$projects, $whole] = [[$id => $projects[$id]], false];
        }
        $budgets = array_keys(array_filter($projects, fn (Project $p): bool => $user->can('projects.budget.view', $p)));
        $quotes = $whole && $this->modules->isEnabled('quotes') && $user->can('quotes.view') && (! $user->currentAccessToken() instanceof ApiToken || $user->tokenCan('quotes:read'));

        return [
            ...$this->forecast->of($projects, $whole, $budgets, now($this->tenant->current()->timezone)->toDateString()),
            'quotes' => $quotes ? app(ComingQuotes::class)->sums() : null,
        ];
    }
}
