<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Http;

use App\Audit\AuditLog;
use App\Http\Controllers\Controller;
use App\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Modules\Projects\Domain\Contract;
use Modules\Projects\Domain\ContractBudgetAlert;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectFields;

class ContractController extends Controller
{
    public function store(Request $request, string $project, AuditLog $audit, TenantContext $tenant, ProjectFields $fields): RedirectResponse
    {
        $model = Project::query()->findOrFail($project);
        $values = $this->values($request, $tenant, null);
        $own = $fields->of('contract')->read($request->input('fields'), $this->currentUser($request), $model);
        DB::transaction(function () use ($model, $values, $audit, $request, $fields, $own): void {
            $contract = Contract::query()->create([...$values, 'project_id' => $model->id]);
            $audit->record('projects.contract.created', $contract, ['number' => $contract->number], $this->currentUser($request));
            $fields->of('contract')->put($contract, $own, $this->currentUser($request));
        });

        return to_route('projects.show', $project);
    }

    public function update(Request $request, string $project, string $contract, AuditLog $audit, TenantContext $tenant, ProjectFields $fields): RedirectResponse
    {
        $model = Project::query()->findOrFail($project);
        $row = Contract::query()->where('project_id', $model->id)->findOrFail($contract);
        // An hour budget one may not see is not overwritten either (BL-124).
        abort_if($request->has('budget_minutes') && ! $this->currentUser($request)->can('projects.budget.view', $model), 403);
        $row->fill($this->values($request, $tenant, $row));
        $changed = array_keys($row->getDirty());
        $own = $fields->of('contract')->read($request->input('fields'), $this->currentUser($request), $model, $row->id);
        DB::transaction(function () use ($row, $changed, $audit, $request, $fields, $own): void {
            $row->save();
            if (in_array('budget_minutes', $changed, true)) {
                // A new budget warns again at its thresholds.
                ContractBudgetAlert::query()->where('contract_id', $row->id)->delete();
            }
            $audit->record('projects.contract.updated', $row, ['fields' => $changed], $this->currentUser($request));
            $fields->of('contract')->put($row, $own, $this->currentUser($request));
        });

        return to_route('projects.show', $project);
    }

    /** @return array<string, mixed> */
    private function values(Request $request, TenantContext $tenant, ?Contract $contract): array
    {
        /** @var array<string, mixed> $values */
        $values = Validator::make($request->all(), [
            'number' => ['required', 'string', 'max:60', Rule::unique('contracts', 'number')->where('tenant_id', $tenant->id())->ignore($contract?->id)],
            'contract_type' => ['required', Rule::in(Contract::TYPES)],
            'status' => ['required', Rule::in(['active', 'closed'])],
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'budget_minutes' => ['nullable', 'integer', 'between:0,60000000'],
            'rounding_minutes' => ['required', 'integer', Rule::in([1, 5, 6, 10, 15, 30, 60])],
            'minimum_minutes' => ['required', 'integer', 'between:0,480'],
        ])->validate();

        return $values;
    }
}
