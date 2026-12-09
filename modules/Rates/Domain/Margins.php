<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Rates\Domain;

use Modules\Projects\Contracts\ProjectDirectory;
use Modules\Timesheets\Contracts\ApprovedTime;
use Modules\Timesheets\Contracts\TimeEntryState;

/**
 * Value, cost and contribution margin of approved time (S-0950). Entries
 * without a value or a cost are counted, never guessed.
 */
final class Margins
{
    /** @var list<array{id: string, name: string, number: string, company_id: string, currency: string, billing_model: string}>|null the projects of the request, read once for both tables of the page */
    private ?array $projects = null;

    public function __construct(
        private readonly ProjectDirectory $directory,
        private readonly ApprovedTime $time,
        private readonly TimeEntryState $entries,
    ) {}

    /** @return list<array{id: string, name: string, number: string, currency: string, minutes: int, sales_minor: int, cost_minor: int, margin_minor: int|null, without_sales: int, without_cost: int}> */
    public function between(string $from, string $to): array
    {
        $result = [];
        $time = $this->time->sums($from, $to);
        $values = $this->values($time === [] ? [] : array_column(array_merge(...array_values($time)), 'id'));
        foreach ($this->projects() as $project) {
            $rows = $time[$project['id']] ?? [];
            if ($rows === []) {
                continue;
            }
            $sums = ['sales' => 0, 'cost' => 0];
            $found = ['sales' => [], 'cost' => []];
            foreach ($rows as $row) {
                foreach ($values[$row['id']] ?? [] as [$kind, $currency, $minor]) {
                    // One currency per project; a value in another one cannot be added.
                    if ($currency === $project['currency']) {
                        $sums[$kind] += $minor;
                        $found[$kind][$row['id']] = true;
                    }
                }
            }
            $withoutSales = count(array_filter($rows, fn (array $r): bool => $r['billable_minutes'] !== 0 && ! isset($found['sales'][$r['id']])));
            $withoutCost = count(array_filter($rows, fn (array $r): bool => ! isset($found['cost'][$r['id']])));
            // Hours times rate is no revenue at a fixed price, and a sum with gaps is no margin.
            $known = in_array($project['billing_model'], ['time_and_material', 'mixed'], true) && $withoutSales === 0 && $withoutCost === 0;
            $result[] = [
                'id' => $project['id'], 'name' => $project['name'], 'number' => $project['number'], 'currency' => $project['currency'],
                'minutes' => array_sum(array_column($rows, 'minutes')), 'sales_minor' => $sums['sales'], 'cost_minor' => $sums['cost'], 'margin_minor' => $known ? $sums['sales'] - $sums['cost'] : null,
                'without_sales' => $withoutSales, 'without_cost' => $withoutCost,
            ];
        }

        return $result;
    }

    /**
     * Value, cost and margin of every approved entry of the period (BL-038), at most $limit.
     * A margin is shown only where both are known in the currency of the project.
     *
     * @return list<array{id: string, date: string, user: string, project: string, currency: string, minutes: int, sales_minor: int|null, cost_minor: int|null, margin_minor: int|null, source: string|null}>
     */
    public function entries(string $from, string $to, int $limit = 500): array
    {
        $result = [];
        // One query with the limit in the database, whatever the number of projects (100,000 entries budget).
        $rows = $this->time->first($from, $to, $limit);
        $values = $this->values(array_column($rows, 'id'));
        $projects = array_column($this->projects(), null, 'id');
        foreach ($rows as $row) {
            $project = $projects[$row['project_id']] ?? null;
            if ($project === null) {
                continue;
            }
            $sums = ['sales' => null, 'cost' => null];
            $source = null;
            foreach ($values[$row['id']] ?? [] as [$kind, $currency, $minor, $origin]) {
                if ($currency === $project['currency']) {
                    $sums[$kind] = ($sums[$kind] ?? 0) + $minor;
                    // Where the sales rate came from, as stored at the approval (S-0950).
                    $source = $kind === 'sales' ? $origin : $source;
                }
            }
            $result[] = [
                'id' => $row['id'], 'date' => $row['date'], 'user' => $row['user'], 'project' => $project['number'], 'currency' => $project['currency'], 'minutes' => $row['minutes'],
                'sales_minor' => $sums['sales'], 'cost_minor' => $sums['cost'], 'margin_minor' => $sums['sales'] === null || $sums['cost'] === null ? null : $sums['sales'] - $sums['cost'],
                'source' => $source,
            ];
        }

        return $result;
    }

    /**
     * Entries not approved yet, with the rate set for one of them (BL-038), at most $limit.
     *
     * @return list<array{id: string, date: string, user: string, project: string, currency: string, minutes: int, status: string, rate: string|null, rate_currency: string|null, reason: string|null}>
     */
    public function open(string $from, string $to, int $limit = 200): array
    {
        $result = [];
        $rows = $this->entries->open($from, $to, $limit);
        $rates = EntryRate::query()->whereIn('time_entry_id', array_column($rows, 'id'))->get()->keyBy('time_entry_id');
        $projects = array_column($this->projects(), null, 'id');
        foreach ($rows as $row) {
            $project = $projects[$row['project_id']] ?? null;
            if ($project === null) {
                continue;
            }
            $own = $rates->get($row['id']);
            $result[] = [
                'id' => $row['id'], 'date' => $row['date'], 'user' => $row['user'], 'project' => $project['number'], 'currency' => $project['currency'], 'minutes' => $row['minutes'], 'status' => $row['status'],
                'rate' => $own?->rate, 'rate_currency' => $own?->currency, 'reason' => $own?->reason,
            ];
        }

        return $result;
    }

    /** @return list<array{id: string, name: string, number: string, company_id: string, currency: string, billing_model: string}> */
    private function projects(): array
    {
        return $this->projects ??= $this->directory->all();
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, list<array{'cost'|'sales', string, int, string|null}>> by time entry, the source of the rate last
     */
    private function values(array $ids): array
    {
        $values = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            foreach (Valuation::query()->whereIn('time_entry_id', $chunk)->toBase()->get(['time_entry_id', 'kind', 'currency', 'amount_minor', 'source']) as $v) {
                if (is_string($v->time_entry_id) && is_string($v->currency) && is_numeric($v->amount_minor)) {
                    $values[$v->time_entry_id][] = [$v->kind === 'cost' ? 'cost' : 'sales', $v->currency, (int) $v->amount_minor, is_string($v->source) ? $v->source : null];
                }
            }
        }

        return $values;
    }
}
