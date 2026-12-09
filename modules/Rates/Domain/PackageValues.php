<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Rates\Domain;

use App\Authorization\Permissions;
use App\Domain\Money\Amount;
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
        // Minutes per work package and rate, summed by the database; a value in another currency is no value here.
        $rows = $query->select(['t.work_package_id', 's.rate as sales_rate', 'c.rate as cost_rate'])
            ->selectRaw('sum(s.minutes_valued) as sales_minutes, sum(c.minutes_valued) as cost_minutes')
            ->selectRaw('sum(case when s.time_entry_id is null and t.billable_minutes <> 0 then 1 else 0 end) as without_sales')
            ->selectRaw('sum(case when c.time_entry_id is null then 1 else 0 end) as without_cost')
            ->groupBy('t.work_package_id', 's.rate', 'c.rate')->get();

        // Some databases hand sums back as strings, an empty sum as null.
        $int = fn (mixed $value): int => is_numeric($value) ? (int) $value : 0;
        $minutes = [];
        $missing = [];
        foreach ($rows as $row) {
            if (! is_string($row->work_package_id ?? null)) {
                continue;
            }
            $package = $row->work_package_id;
            $missing[$package]['sales'] = ($missing[$package]['sales'] ?? 0) + $int($row->without_sales ?? null);
            $missing[$package]['cost'] = ($missing[$package]['cost'] ?? 0) + $int($row->without_cost ?? null);
            foreach (['sales', 'cost'] as $kind) {
                $rate = self::rate($row->{$kind.'_rate'} ?? null);
                if ($rate !== null) {
                    $minutes[$package][$kind][$rate] = ($minutes[$package][$kind][$rate] ?? 0) + $int($row->{$kind.'_minutes'} ?? null);
                }
            }
        }

        $result = [];
        foreach ($missing as $package => $without) {
            // Rounded once per work package and rate, as an invoice from time rounds its lines (FIN-08).
            $value = fn (string $kind): int => array_sum(array_map(fn (string|int $rate, int $sum): int => Amount::time($sum, (string) $rate, $currency), array_keys($minutes[$package][$kind] ?? []), $minutes[$package][$kind] ?? []));
            $result[$package] = ['sales_minor' => $value('sales'), 'cost_minor' => $value('cost'), 'without_sales' => $without['sales'], 'without_cost' => $without['cost']];
        }

        return $result;
    }

    /** A stored rate as a decimal string; SQLite hands decimals back as numbers. */
    private static function rate(mixed $rate): ?string
    {
        return match (true) {
            is_string($rate) => $rate,
            is_int($rate), is_float($rate) => number_format($rate, 4, '.', ''),
            default => null,
        };
    }
}
