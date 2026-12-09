<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Rates\Domain;

use App\Authorization\Permissions;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Modules\Projects\Contracts\WorkValues;
use Modules\Rates\Contracts\TimeValues;
use Modules\Timesheets\Contracts\ApprovedTime;

/**
 * Sales value and cost of the approved time of a project per work package
 * (S-0942, S-0944), from the values frozen at approval. Sales values only
 * with rates.view_sales, cost only with rates.view_cost.
 */
final class PackageValues implements WorkValues
{
    public function __construct(
        private readonly ApprovedTime $time,
        private readonly TimeValues $values,
        private readonly Permissions $permissions,
    ) {}

    public function sees(User $user, string $projectId): array
    {
        return ['sales' => $this->permissions->allows($user, 'rates.view_sales', $projectId), 'cost' => $this->permissions->allows($user, 'rates.view_cost', $projectId)];
    }

    public function byWorkPackage(string $projectId, string $currency): array
    {
        $query = DB::query()->fromSub($this->time->approvedQuery($projectId), 't')
            ->leftJoinSub($this->values->amounts('sales', $currency), 's', 's.time_entry_id', '=', 't.id')
            ->leftJoinSub($this->values->amounts('cost', $currency), 'c', 'c.time_entry_id', '=', 't.id');
        // One row per work package, summed by the database; a value in another currency is no value here.
        $rows = $query->select('t.work_package_id')
            ->selectRaw('sum(s.amount_minor) as sales, sum(c.amount_minor) as cost')
            ->selectRaw('sum(case when s.time_entry_id is null and t.billable_minutes <> 0 then 1 else 0 end) as without_sales')
            ->selectRaw('sum(case when c.time_entry_id is null then 1 else 0 end) as without_cost')
            ->groupBy('t.work_package_id')->get();

        $result = [];
        foreach ($rows as $row) {
            if (! is_string($row->work_package_id ?? null)) {
                continue;
            }
            // Whole minor units; some databases hand sums back as strings, an empty sum as null.
            $int = fn (mixed $value): int => is_numeric($value) ? (int) $value : 0;
            $result[$row->work_package_id] = ['sales_minor' => $int($row->sales ?? null), 'cost_minor' => $int($row->cost ?? null), 'without_sales' => $int($row->without_sales ?? null), 'without_cost' => $int($row->without_cost ?? null)];
        }

        return $result;
    }
}
