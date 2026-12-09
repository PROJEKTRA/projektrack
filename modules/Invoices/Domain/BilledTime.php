<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

use App\Authorization\Permissions;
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
        $rows = $query->select('t.work_package_id')->selectRaw('sum(t.billable_minutes) as minutes, sum(s.amount_minor) as sales')
            ->groupBy('t.work_package_id')->get();

        $result = [];
        foreach ($rows as $row) {
            if (is_string($row->work_package_id ?? null)) {
                // Some databases hand sums back as strings, an empty sum as null.
                $result[$row->work_package_id] = ['minutes' => is_numeric($row->minutes ?? null) ? (int) $row->minutes : 0, 'sales_minor' => is_numeric($row->sales ?? null) ? (int) $row->sales : 0];
            }
        }

        return $result;
    }
}
