<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Http;

use App\Api\ApiOperation;
use App\Audit\AuditLog;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Modules\Projects\Contracts\ApprovedMinutes;
use Modules\Projects\Contracts\BudgetWatch;
use Modules\Projects\Domain\Contract;
use Modules\Projects\Domain\ContractBudgetAlert;
use Modules\Projects\Domain\Figures;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectFields;
use Modules\Projects\Domain\Roundings;

class ContractController extends Controller
{
    /** All of the dialog; "budget_minutes" on a contract that is there needs projects.budget.view, "budget_minor" also rates.view_sales and rates:read. */
    private const array INPUT = ['type' => 'object', 'required' => ['number', 'contract_type', 'status'], 'properties' => [
        'number' => ['type' => 'string', 'maxLength' => 60],
        'contract_type' => ['type' => 'string', 'enum' => Contract::TYPES],
        'status' => ['type' => 'string', 'enum' => ['active', 'closed']],
        'start_date' => ['type' => ['string', 'null'], 'format' => 'date'],
        'end_date' => ['type' => ['string', 'null'], 'format' => 'date'],
        'budget_minutes' => ['type' => ['integer', 'null'], 'minimum' => 0, 'maximum' => 60000000],
        'budget_minor' => ['type' => ['integer', 'null'], 'minimum' => 0, 'maximum' => 1000000000000],
        'budget_warnings' => ['type' => ['array', 'null'], 'maxItems' => 5, 'uniqueItems' => true, 'items' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200]],
        'rounding_minutes' => ['type' => ['integer', 'null'], 'enum' => [...Roundings::STEPS, null], 'description' => 'null: as the customer'],
        'minimum_minutes' => ['type' => ['integer', 'null'], 'minimum' => 0, 'maximum' => Roundings::LONGEST, 'description' => 'null: as the customer'],
        'fields' => ['type' => 'object', 'additionalProperties' => ['type' => ['string', 'null']]],
    ]];

    private const array ID = ['type' => 'object', 'required' => ['id'], 'properties' => ['id' => ['type' => 'string']]];

    public function __construct(private readonly AuditLog $audit, private readonly TenantContext $tenant, private readonly ProjectFields $fields, private readonly Figures $figures, private readonly BudgetWatch $watch) {}

    public function store(Request $request, string $project): RedirectResponse
    {
        $this->add($request, $project);

        return to_route('projects.show', $project);
    }

    public function update(Request $request, string $project, string $contract): RedirectResponse
    {
        $this->change($request, $project, $contract);

        return to_route('projects.show', $project);
    }

    #[ApiOperation(summary: 'Add a contract to a project (S-1826). Hours as whole minutes, money in minor units of the project currency. "budget_warnings" are up to five percentages at which both budgets warn: null for 70, 90 and 100, an empty list for none. A budget of money needs projects.budget.view, rates.view_sales and the scope rates:read.', scope: 'projects:write', permission: 'projects.contracts.manage,project', response: self::ID, request: self::INPUT, status: 201, tag: 'projects')]
    public function apiStore(Request $request, string $project): JsonResponse
    {
        return response()->json(['id' => $this->add($request, $project)->id], 201);
    }

    #[ApiOperation(summary: 'Change a contract. A budget, the warnings, the days, the rounding and the minimum that are not sent stay as they are; null for the rounding or the minimum means as the customer (S-1836). A new budget warns again from its first percentage on. The hour budget needs projects.budget.view, the budget of money also rates.view_sales and the scope rates:read.', scope: 'projects:write', permission: 'projects.contracts.manage,project', response: self::ID, request: self::INPUT, tag: 'projects')]
    public function apiUpdate(Request $request, string $project, string $contract): JsonResponse
    {
        return response()->json(['id' => $this->change($request, $project, $contract)->id]);
    }

    private function add(Request $request, string $project): Contract
    {
        $user = $this->currentUser($request);
        $model = Project::query()->findOrFail($project);
        $this->ensureMoney($request, $user, $model);
        $values = $this->values($request, null);
        $own = $this->fields->of('contract')->read($request->input('fields'), $user, $model);

        return DB::transaction(function () use ($model, $values, $user, $own): Contract {
            if (isset($values['budget_minor'])) {
                Project::holdCurrency($model->id);
            }
            $contract = Contract::query()->create([...$values, 'project_id' => $model->id]);
            $this->audit->record('projects.contract.created', $contract, ['number' => $contract->number], $user);
            $this->fields->of('contract')->put($contract, $own, $user);
            if ($contract->budget_minor !== null) {
                $this->watch->spent($model->id);
            }

            return $contract;
        });
    }

    private function change(Request $request, string $project, string $contract): Contract
    {
        $user = $this->currentUser($request);
        $model = Project::query()->findOrFail($project);
        $row = Contract::query()->where('project_id', $model->id)->findOrFail($contract);
        // A budget and warnings one may not see are not overwritten either (BL-124).
        abort_if($request->hasAny(['budget_minutes', 'budget_warnings']) && ! $user->can('projects.budget.view', $model), 403);
        $this->ensureMoney($request, $user, $model);
        $row->fill($this->values($request, $row));
        $changed = array_keys($row->getDirty());
        $own = $this->fields->of('contract')->read($request->input('fields'), $user, $model, $row->id);
        DB::transaction(function () use ($row, $changed, $user, $own): void {
            if (in_array('budget_minor', $changed, true)) {
                Project::holdCurrency($row->project_id);
            }
            $row->save();
            // A new budget warns again at its thresholds.
            $new = array_keys(array_intersect(['hours' => 'budget_minutes', 'hours_rules' => 'budget_minutes', 'money' => 'budget_minor', 'money_rules' => 'budget_minor'], $changed));
            ContractBudgetAlert::query()->where('contract_id', $row->id)->whereIn('budget', $new)->delete();
            $this->audit->record('projects.contract.updated', $row, ['fields' => $changed], $user);
            $this->fields->of('contract')->put($row, $own, $user);
            // A budget may be used up already when it is entered.
            if (array_intersect(['budget_minutes', 'budget_minor', 'budget_warnings'], $changed) !== []) {
                $this->watch->approved($row->id, fn (): int => array_sum(array_map(fn (array $p): int => $p['contracts'][$row->id]['minutes'] ?? 0, app(ApprovedMinutes::class)->byWorkPackage($row->project_id))));
            }
        });

        return $row;
    }

    /** A budget of money is set only by who may see it and what is used of it. */
    private function ensureMoney(Request $request, User $user, Project $project): void
    {
        abort_if($request->has('budget_minor') && ! ($user->can('projects.budget.view', $project) && $this->figures->sees($user, $project->id)['sales']), 403);
    }

    /** @return array<string, mixed> */
    private function values(Request $request, ?Contract $contract): array
    {
        /** @var array<string, mixed> $values */
        $values = Validator::make($request->all(), [
            'number' => ['required', 'string', 'max:60', Rule::unique('contracts', 'number')->where('tenant_id', $this->tenant->id())->ignore($contract?->id)],
            'contract_type' => ['required', Rule::in(Contract::TYPES)],
            'status' => ['required', Rule::in(['active', 'closed'])],
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'budget_minutes' => ['nullable', 'integer', 'between:0,60000000'],
            'budget_minor' => ['nullable', 'integer', 'between:0,1000000000000'],
            'budget_warnings' => ['nullable', function (string $attribute, mixed $value, callable $fail): void {
                $whole = is_array($value) && array_is_list($value) && count($value) <= 5 && array_all($value, fn (mixed $v): bool => (is_int($v) || (is_string($v) && ctype_digit($v))) && (int) $v >= 1 && (int) $v <= 200);
                if (! $whole || count(array_unique(array_map(fn (mixed $v): int => is_numeric($v) ? (int) $v : 0, $value))) !== count($value)) {
                    $fail(__('projects:errors.budget_warnings'));
                }
            }],
            'rounding_minutes' => ['nullable', 'integer', Rule::in(Roundings::STEPS)],
            'minimum_minutes' => ['nullable', 'integer', 'between:0,'.Roundings::LONGEST],
        ])->validate();
        if (is_array($values['budget_warnings'] ?? null)) {
            $values['budget_warnings'] = array_map(fn (mixed $v): int => is_numeric($v) ? (int) $v : 0, $values['budget_warnings']);
            sort($values['budget_warnings']);
        }

        return $values;
    }
}
