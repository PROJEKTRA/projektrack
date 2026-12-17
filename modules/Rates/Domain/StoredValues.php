<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Rates\Domain;

use App\Models\User;
use Illuminate\Database\Query\Builder;
use Modules\Rates\Contracts\TimeValues;
use Modules\Timesheets\Contracts\TimeApproved;

final class StoredValues implements TimeValues
{
    public function __construct(private readonly Rates $rates, private readonly Surcharges $surcharges) {}

    public function valueMissing(array $rows, User $actor): int
    {
        // Originals first: a correction takes the rate of its entry.
        usort($rows, fn (array $a, array $b): int => ($a['corrects'] === null ? 0 : 1) <=> ($b['corrects'] === null ? 0 : 1));

        return $this->rates->valueMissing(array_map(fn (array $r): TimeApproved => new TimeApproved($r['id'], $r['user_id'], $r['work_package_id'], $r['project_id'], $r['date'], $r['billable_minutes'], $r['minutes'], $r['corrects'], $r['contract_id'] ?? null, $r['job_role_id'] ?? null), $rows), $actor);
    }

    public function amounts(string $kind, string $currency): Builder
    {
        // One row per entry and kind (unique key); the tenant scope comes with the query.
        return Valuation::query()->where('kind', $kind)->where('currency', $currency)->select(['time_entry_id', 'amount_minor', 'rate', 'minutes_valued'])->toBase();
    }

    public function tooLarge(): array
    {
        return $this->rates->tooLargeEntries();
    }

    public function of(array $entryIds): array
    {
        $values = [];
        foreach (array_chunk($entryIds, 500) as $ids) {
            foreach (Valuation::query()->where('kind', 'sales')->whereIn('time_entry_id', $ids)->get() as $v) {
                $values[$v->time_entry_id] = ['rate' => $v->rate, 'currency' => $v->currency, 'minutes' => $v->minutes_valued, 'amount_minor' => $v->amount_minor, 'source' => $v->source, ...($v->surcharges === null ? [] : ['surcharges' => $v->surcharges])];
            }
        }

        return $values;
    }

    public function surchargeLabel(array $surcharges, string $locale): string
    {
        return $this->surcharges->label($surcharges, $locale);
    }

    public function jobRoles(array $days): array
    {
        $held = [];
        foreach (array_chunk(array_values(array_unique(array_column($days, 'user_id'))), 500) as $ids) {
            // Latest start first, as Rates::jobRole picks it.
            foreach (UserJobRole::query()->whereIn('user_id', $ids)->orderByDesc('valid_from')->get() as $row) {
                $held[$row->user_id][] = $row;
            }
        }
        $names = JobRole::query()->whereIn('id', array_values(array_unique(array_map(fn (UserJobRole $r): string => $r->job_role_id, array_merge([], ...array_values($held))))))->pluck('name', 'id');
        $roles = [];
        foreach ($days as $day) {
            foreach ($held[$day['user_id']] ?? [] as $role) {
                if ($role->valid_from->toDateString() <= $day['date'] && ($role->valid_to === null || $role->valid_to->toDateString() >= $day['date'])) {
                    $name = $names->get($role->job_role_id);
                    if (is_string($name)) {
                        $roles[$day['user_id']][$day['date']] = $name;
                    }
                    break;
                }
            }
        }

        return $roles;
    }
}
