<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

use App\Models\User;
use App\Modules\TenantModules;
use Modules\ServiceReports\Contracts\ReportInvoices;

/** The invoice of each service report version, for the list of reports (S-0961). */
final class ReportLinks implements ReportInvoices
{
    public function __construct(private readonly TenantModules $modules) {}

    public function of(array $reportIds, User $user): array
    {
        if ($reportIds === [] || ! $this->modules->isEnabled('invoices') || ! $user->can('invoices.view')) {
            return [];
        }
        $links = [];
        // Oldest first: the standing invoice wins, else the newest cancelled one.
        foreach (Invoice::query()->whereIn('service_report_id', $reportIds)->orderBy('created_at')->orderBy('id')->get(['id', 'tenant_id', 'service_report_id', 'report_active_key']) as $invoice) {
            if ($invoice->service_report_id !== null && ! ($links[$invoice->service_report_id]['standing'] ?? false)) {
                $links[$invoice->service_report_id] = ['url' => route('invoices.show', $invoice->id, false), 'standing' => $invoice->report_active_key !== null];
            }
        }

        return $links;
    }

    public function createUrl(User $user): ?string
    {
        return $this->modules->isEnabled('invoices') && $user->can('invoices.create') ? route('invoices.from_report', absolute: false) : null;
    }
}
