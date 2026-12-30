<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\EinvoiceInbound\Domain;

use App\Modules\TenantModules;
use Illuminate\Database\Eloquent\Builder;
use Modules\Expenses\Contracts\ExpenseCosts;
use Modules\Projects\Contracts\PurchasedCosts;

/** Confirmed costs of suppliers for project controlling. */
final class ProjectPurchases implements PurchasedCosts
{
    public function __construct(private readonly TenantModules $modules, private readonly ExpenseCosts $expenses) {}

    public function byWorkPackage(string|array $projectIds, string $currency, ?string $from = null, ?string $to = null): array
    {
        if (! $this->modules->isEnabled('einvoice_inbound')) {
            return [];
        }
        $sums = [];
        // An expense the customer pays is in no income (it is passed on as it is), so its invoice is in no cost either.
        $same = SameCost::query()->where('same', true)->pluck('incoming_invoice_id', 'expense_id')->all();
        $passedOn = array_values(array_intersect_key($same, array_flip($this->expenses->passedOn(array_map(strval(...), array_keys($same))))));
        // Some databases hand sums back as strings.
        foreach (IncomingAllocation::query()->whereIn('project_id', (array) $projectIds)->where('project_currency', $currency)
            ->when($passedOn !== [], fn (Builder $q) => $q->whereNotIn('incoming_invoice_id', $passedOn))
            ->when($from !== null, fn (Builder $q) => $q->whereIn('incoming_invoice_id', IncomingInvoice::query()->whereDate('issue_date', '>=', $from)->whereDate('issue_date', '<=', $to)->select('id')))->groupBy('work_package_id')->selectRaw('work_package_id, sum(project_amount_minor) as minor')->toBase()->get() as $row) {
            if (is_string($row->work_package_id) && is_numeric($row->minor)) {
                $sums[$row->work_package_id] = (int) $row->minor;
            }
        }

        return $sums;
    }

    public function exist(string $projectId): bool
    {
        return IncomingAllocation::query()->where('project_id', $projectId)->exists();
    }
}
