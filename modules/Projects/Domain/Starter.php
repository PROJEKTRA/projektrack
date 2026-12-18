<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Domain;

use App\Audit\AuditLog;
use App\Models\ProjectRole;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Projects\Contracts\ProjectStarter;

final class Starter implements ProjectStarter
{
    public function __construct(private readonly Projects $projects, private readonly WorkBreakdown $packages, private readonly AuditLog $audit, private readonly ProjectFields $fields) {}

    public function fields(User $actor): array
    {
        return ProjectFields::meta($this->fields->visible($actor, null));
    }

    public function start(array $project, array $packages, User $actor): array
    {
        // The own fields are checked before anything is made (BL-104).
        $custom = $this->fields->readForStart($project['fields'] ?? null, $actor);

        return DB::transaction(function () use ($project, $packages, $actor, $custom): array {
            if (Contract::query()->where('number', $project['contract_number'])->exists()) {
                throw ValidationException::withMessages(['name' => __('validation.unique', ['attribute' => $project['contract_number']])]);
            }
            $lead = ProjectRole::query()->where('key', 'project_lead')->firstOrFail();
            $row = $this->projects->create([
                ...array_intersect_key($project, array_flip(['name', 'company_id', 'currency', 'billing_model', 'start_date', 'budget_minutes', 'budget_minor'])),
            ], $actor, $lead->id, $custom);
            $contract = Contract::query()->create([
                'project_id' => $row->id, 'number' => $project['contract_number'], 'contract_type' => $project['billing_model'] === 'fixed_price' ? 'fixed_price' : 'time_and_material',
                'status' => 'active', 'start_date' => $project['start_date'], 'budget_minutes' => $project['budget_minutes'], 'rounding_minutes' => 1, 'minimum_minutes' => 0,
            ]);
            $this->audit->record('projects.contract.created', $contract, ['number' => $contract->number], $actor);
            $ids = [];
            foreach ($packages as $package) {
                $ids[] = $this->packages->add($row, [...$package, 'contract_id' => $contract->id], null)->id;
            }

            return ['id' => $row->id, 'number' => $row->number, 'packages' => $ids];
        }, 3);
    }
}
