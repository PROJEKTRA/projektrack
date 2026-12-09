<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

use App\Authorization\Permissions;
use App\Domain\Money\Amount;
use App\Models\User;
use Illuminate\Database\Query\JoinClause;
use Modules\Projects\Contracts\BilledWork;
use Modules\Rates\Contracts\TimeValues;
use Modules\Timesheets\Contracts\ApprovedTime;

/**
 * Approved time of a project on issued invoices, per work package (S-0945),
 * for those who may see invoices. An entry counts while an issued invoice
 * holds it; a cancelled invoice gives it back, a draft has not billed it yet.
 */
final class BilledTime implements BilledWork
{
    public function __construct(
        private readonly ApprovedTime $time,
        private readonly TimeValues $values,
        private readonly Permissions $permissions,
    ) {}

    public function seenBy(User $user, string $projectId): bool
    {
        return $this->permissions->allows($user, 'invoices.view', $projectId);
    }

    public function byWorkPackage(string $projectId, string $currency): array
    {
        // The tenant scope of the held time comes first; the invoice must be of the same tenant.
        $query = InvoiceTime::query()
            ->joinSub($this->time->approvedQuery($projectId), 't', 't.id', '=', 'invoice_times.active_key')
            ->join('invoices', fn (JoinClause $join) => $join->on('invoices.id', '=', 'invoice_times.invoice_id')->on('invoices.tenant_id', '=', 'invoice_times.tenant_id'))
            ->leftJoinSub($this->values->amounts('sales', $currency), 's', 's.time_entry_id', '=', 't.id')
            ->where('invoices.status', 'finalized')
            ->toBase();
        // One row per invoice, work package, contract booked on (P-4) and rate: the lines of an invoice from time (FIN-08), split by contract.
        $rows = $query->select(['t.work_package_id', 't.contract_id', 'invoice_times.invoice_id', 's.rate'])
            ->selectRaw('sum(t.billable_minutes) as minutes, sum(s.minutes_valued) as valued')
            ->selectRaw('sum(case when s.time_entry_id is null and t.billable_minutes <> 0 then 1 else 0 end) as without_sales')
            ->groupBy('t.work_package_id', 't.contract_id', 'invoice_times.invoice_id', 's.rate')->get();

        // Some databases hand sums back as strings, an empty sum as null.
        $int = fn (mixed $value): int => is_numeric($value) ? (int) $value : 0;
        // The work package as a whole rounds per invoice line; its part per contract on its own.
        $lines = [];
        foreach ($rows as $row) {
            if (! is_string($row->work_package_id ?? null)) {
                continue;
            }
            $rate = $row->rate ?? null;
            // SQLite hands decimals back as numbers.
            $rate = is_string($rate) ? $rate : (is_int($rate) || is_float($rate) ? number_format($rate, 4, '.', '') : '');
            $key = (is_string($row->invoice_id ?? null) ? $row->invoice_id : '').'|'.$rate;
            $contract = $row->contract_id ?? null;
            foreach (is_string($contract) ? ['', $contract] : [''] as $part) {
                $line = $lines[$row->work_package_id][$part][$key] ?? ['minutes' => 0, 'valued' => 0, 'without_sales' => 0, 'rate' => $rate];
                $line['minutes'] += $int($row->minutes ?? null);
                $line['valued'] += $int($row->valued ?? null);
                $line['without_sales'] += $int($row->without_sales ?? null);
                $lines[$row->work_package_id][$part][$key] = $line;
            }
        }

        $result = [];
        foreach ($lines as $package => $parts) {
            $sums = [];
            foreach ($parts as $part => $byLine) {
                $sum = ['minutes' => 0, 'sales_minor' => 0, 'without_sales' => 0];
                foreach ($byLine as $line) {
                    $sum['minutes'] += $line['minutes'];
                    $sum['without_sales'] += $line['without_sales'];
                    $sum['sales_minor'] += $line['rate'] === '' ? 0 : Amount::time($line['valued'], $line['rate'], $currency);
                }
                $sums[$part] = $sum;
            }
            $own = $sums[''];
            unset($sums['']);
            $result[$package] = [...$own, 'contracts' => $sums];
        }

        return $result;
    }

    public function hasInvoices(string $projectId): bool
    {
        return Invoice::query()->where('project_id', $projectId)->exists();
    }
}
