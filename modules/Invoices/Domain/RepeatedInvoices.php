<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

use Brick\Math\Exception\MathException;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Invoices\Contracts\ComingInvoices;
use Modules\Projects\Contracts\ProjectDirectory;

final readonly class RepeatedInvoices implements ComingInvoices
{
    public function __construct(private ProjectDirectory $projects, private CompanyDirectory $companies) {}

    public function until(string $until): array
    {
        $plans = RecurringInvoice::query()->orderBy('id')->get();
        $contracts = $this->projects->retainers(array_values(array_filter($plans->pluck('contract_id')->unique()->all(), is_string(...))));
        $coming = [];
        foreach (Invoice::query()->where('status', 'draft')->whereNotNull('recurring_invoice_id')->orderBy('id')->get() as $draft) {
            $plan = $plans->firstWhere('id', $draft->recurring_invoice_id);
            $coming[] = ['company_id' => $draft->company_id, 'contract_id' => $plan?->contract_id, 'day' => ($draft->billed_in_advance ? $draft->service_from : $draft->service_to->addDay())->toDateString(), 'currency' => $draft->currency, 'net_minor' => $draft->net_minor];
        }
        foreach ($plans as $plan) {
            $contract = $contracts[$plan->contract_id ?? ''] ?? null;
            if (! $this->companies->isActive($plan->company_id) || ($plan->contract_id !== null && ($contract === null || (! $contract['active'] && $contract['end_date'] === null)))) {
                continue;
            }
            try {
                $net = array_sum(array_map(fn (array $line): int => Invoices::lineNet($line['quantity'], $line['unit_price'], $line['discount_ppm'] ?? 0, $plan->currency), $plan->lines));
            } catch (MathException) {
                continue;
            }
            while (($day = $plan->nextOn()) !== null && $day <= $until) {
                // Never saved: the plan only counts on, to say its next day.
                if (($contract['end_date'] ?? null) !== null && $plan->period($plan->periods_done)[1]->toDateString() > $contract['end_date']) {
                    break;
                }
                $coming[] = ['company_id' => $plan->company_id, 'contract_id' => $plan->contract_id, 'day' => $day, 'currency' => $plan->currency, 'net_minor' => $net];
                $plan->periods_done++;
            }
        }

        return $coming;
    }

    public function contracts(): array
    {
        return array_values(array_filter(RecurringInvoice::query()->whereNotNull('contract_id')->pluck('contract_id')->all(), is_string(...)));
    }
}
