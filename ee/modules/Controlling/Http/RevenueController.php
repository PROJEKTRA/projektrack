<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Controlling\Http;

use App\Api\ApiOperation;
use App\Http\Controllers\Controller;
use App\Modules\TenantModules;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Controlling\Domain\Revenue;
use Modules\Crm\Contracts\CompanyDirectory;

/** What was invoiced, what can be and what is open (S-1920). */
class RevenueController extends Controller
{
    private const array INT = ['type' => 'integer'];

    private const array WORK = [
        'open_minor' => ['type' => 'integer', 'description' => 'Value of approved time on no issued invoice, only of contracts by the hour; hours without a rate are not in it.'],
        'open_minutes' => self::INT, 'draft_minutes' => ['type' => 'integer', 'description' => 'Of these the ones on a draft.'], 'without_rate_minutes' => ['type' => 'integer', 'description' => 'Of these the ones without a rate.'],
        'agreed_minutes' => ['type' => 'integer', 'description' => 'Approved hours on contracts with an agreed price and on no invoice; they have no value of their own.'],
        'submitted_minor' => ['type' => 'integer', 'description' => 'About what time that is handed in and not approved yet will bring, at the rate of the day of work by the rules of today.'], 'submitted_minutes' => self::INT, 'submitted_without_rate_minutes' => self::INT,
        'submitted_agreed_minutes' => ['type' => 'integer', 'description' => 'Hours on contracts with an agreed price that are handed in and not approved yet.'],
    ];

    private const array CELL = ['currency' => ['type' => 'string'], 'invoiced_minor' => ['type' => 'integer', 'description' => 'Net of the documents issued, credit notes and cancellations with their sign in the month they were issued, without expenses passed on.'], 'expenses_minor' => ['type' => 'integer', 'description' => 'Expenses passed on in these documents.'], ...self::WORK];

    private const array AMOUNT = ['type' => ['integer', 'null'], 'description' => 'Null without an exchange rate for one of the currencies.'];

    private const array REVENUE = ['type' => 'object', 'required' => ['from', 'to', 'by', 'whole', 'earlier_minutes', 'rows', 'sums', 'total'], 'properties' => [
        'from' => ['type' => 'string', 'description' => 'YYYY-MM'], 'to' => ['type' => 'string', 'description' => 'YYYY-MM'], 'by' => ['type' => 'string', 'enum' => Revenue::BY],
        'whole' => ['type' => 'boolean', 'description' => 'False when only some projects are in it, as the person may not see the others.'], 'earlier_minutes' => ['type' => 'integer', 'description' => 'Approved hours by the hour from before the period that no issued invoice holds; in no sum.'],
        'rows' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['id', 'name', 'currency'], 'properties' => ['id' => ['type' => ['string', 'null'], 'description' => 'Of the customer or the project, or the month; null for what belongs to no project.'], 'name' => ['type' => ['string', 'null']], ...self::CELL]]],
        'sums' => ['type' => 'array', 'description' => 'One for each currency.', 'items' => ['type' => 'object', 'required' => ['currency'], 'properties' => self::CELL]],
        'total' => ['type' => 'object', 'description' => 'All currencies in that of the company.', 'required' => ['currency', 'invoiced_minor', 'expenses_minor', 'open_minor', 'submitted_minor', 'converted', 'missing'], 'properties' => [
            'currency' => ['type' => 'string'], 'invoiced_minor' => self::AMOUNT, 'expenses_minor' => self::AMOUNT, 'open_minor' => self::AMOUNT, 'submitted_minor' => self::AMOUNT, 'converted' => ['type' => 'boolean'], 'missing' => ['type' => 'array', 'items' => ['type' => 'string']],
            'rates' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['currency', 'rate', 'date'], 'properties' => ['currency' => ['type' => 'string'], 'rate' => ['type' => 'string', 'description' => 'Of one unit in the currency of the company.'], 'date' => ['type' => ['string', 'null'], 'description' => 'Day of the rate, null for one fixed by law.']]]],
        ]],
        'packages' => ['type' => 'array', 'description' => 'Only with "project_id": the hours behind it.', 'items' => ['type' => 'object', 'required' => ['id', 'name', 'currency'], 'properties' => ['id' => ['type' => 'string'], 'name' => ['type' => 'string'], 'currency' => ['type' => 'string'], ...self::WORK]]],
    ]];

    public function __construct(private readonly Revenue $revenue, private readonly TenantModules $modules, private readonly TenantContext $tenant, private readonly CompanyDirectory $companies) {}

    public function index(Request $request): Response
    {
        $user = $this->currentUser($request);
        $revenue = $this->asked($request);

        return Inertia::render('Controlling::Revenue', [
            'revenue' => $revenue, 'canInvoice' => $user->can('invoices.create'),
            'only' => [
                'customer' => is_string($id = $request->query('customer_id')) ? ['id' => strtolower($id), 'name' => $this->companies->names([strtolower($id)])[strtolower($id)] ?? ''] : null,
                'project' => is_string($id = $request->query('project_id')) ? ['id' => strtolower($id), 'name' => $this->revenue->visible($user)[strtolower($id)]->name ?? ''] : null,
            ],
        ]);
    }

    #[ApiOperation(summary: 'What was invoiced, what is approved and on no issued invoice, and about how much is handed in and not approved yet, by customer, project or month (query: "by", without it customer; "from" and "to" as YYYY-MM, at most 24 months, without them the last three; "customer_id", "project_id"). Only projects in which the token user may see invoices and the value of time count, also in the sums; invoices for no project only for who may see all of them. Needs the scopes invoices:read and rates:read as well.', scope: 'controlling:read', permission: 'controlling.view', response: self::REVENUE, tag: 'controlling', notFound: true, invalid: true)]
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
        $request->validate(['from' => ['nullable', 'date_format:Y-m'], 'to' => ['nullable', 'date_format:Y-m'], 'by' => ['nullable', Rule::in(Revenue::BY)], 'customer_id' => ['nullable', 'string'], 'project_id' => ['nullable', 'string']]);
        $now = CarbonImmutable::parse(now($this->tenant->current()->timezone)->toDateString(), 'UTC')->startOfMonth();
        $to = $request->string('to')->toString() ?: $now->format('Y-m');
        $from = $request->string('from')->toString() ?: CarbonImmutable::parse("{$to}-01", 'UTC')->subMonths(2)->format('Y-m');
        $last = CarbonImmutable::parse("{$from}-01", 'UTC')->addMonths(Revenue::MONTHS - 1)->format('Y-m');
        if ($to < $from || $to > $last) {
            $request->merge(['to' => $to])->validate(['to' => [fn (string $field, mixed $value, \Closure $fail) => $fail(__($to < $from ? 'controlling:revenue.order' : 'controlling:revenue.too_long', ['months' => Revenue::MONTHS]))]]);
        }
        $project = $request->filled('project_id') ? $request->string('project_id')->lower()->toString() : null;
        $customer = $request->filled('customer_id') ? $request->string('customer_id')->lower()->toString() : null;
        abort_if($project !== null && ! isset($projects[$project]), 404);
        $by = $request->string('by')->toString();

        $revenue = $this->revenue->of($projects, $whole, $from, $to, in_array($by, Revenue::BY, true) ? $by : 'customer', $customer, $project);
        // Not there: a customer of nobody here, or one the person has nothing to do with. An earlier customer of a project has its invoices.
        abort_if($customer !== null && ! ($whole ? $this->companies->names([$customer]) !== [] : $revenue['sums'] !== [] || in_array($customer, array_column($projects, 'company_id'), true)), 404);

        return $revenue;
    }
}
