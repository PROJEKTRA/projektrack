<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

use App\Models\User;
use App\Modules\TenantModules;
use App\Support\Lists;
use Modules\Projects\Contracts\ContractBilling;
use Modules\Projects\Contracts\ProjectDirectory;
use Modules\Timesheets\Contracts\ApprovedTime;

/** The monthly invoice of a retainer or maintenance contract, offered at the contract (S-1722). */
final class ContractPlans implements ContractBilling
{
    public function __construct(
        private readonly ProjectDirectory $projects,
        private readonly TenantModules $modules,
        private readonly ApprovedTime $time,
    ) {}

    /**
     * The contracts with a recurring invoice whose time a draft holds, so the same work is not billed
     * twice unnoticed.
     *
     * @return list<string> their numbers
     */
    public function recurringIn(Invoice $draft): array
    {
        $entries = InvoiceTime::query()->where('invoice_id', $draft->id)->pluck('time_entry_id')->all();
        if ($draft->project_id === null || $entries === []) {
            return [];
        }
        $contracts = $this->time->approvedQuery($draft->project_id)->whereIn('id', $entries)->whereNotNull('contract_id')->distinct()->pluck('contract_id')->all();
        $recurring = Lists::strings(RecurringInvoice::query()->whereIn('contract_id', $contracts)->pluck('contract_id'));

        return $recurring === [] ? [] : array_column($this->projects->retainers($recurring), 'number');
    }

    public function setUpUrls(array $contractIds, User $user): array
    {
        if ($contractIds === [] || ! $this->modules->isEnabled('invoices') || ! $user->can('invoices.create')) {
            return [];
        }
        $taken = RecurringInvoice::query()->whereIn('contract_id', $contractIds)->pluck('contract_id')->all();
        $urls = [];
        foreach ($this->projects->retainers($contractIds) as $contract) {
            if ($contract['active'] && ! in_array($contract['id'], $taken, true)) {
                $urls[$contract['id']] = route('invoices.recurring.index', ['contract' => $contract['id']], absolute: false);
            }
        }

        return $urls;
    }
}
