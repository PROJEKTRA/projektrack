<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

use App\Settings\CompanyBasics;
use App\Settings\Settings;
use App\Settings\SettingsSaving;
use App\Support\Lists;
use App\Tenancy\TenantContext;
use Illuminate\Validation\ValidationException;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Invoices\Contracts\VatStatusChanged;
use Modules\Invoices\Contracts\VatStatusChanging;

/**
 * Another VAT status needs its first day once documents exist: services before it keep the old one
 * (S-1787). While there is nothing yet, the answer counts from the beginning.
 */
final class KeepVatStatus
{
    public function __construct(private readonly Settings $settings, private readonly CompanyBasics $basics, private readonly VatStatus $status, private readonly TenantContext $tenant, private readonly CompanyDirectory $companies) {}

    public function handle(SettingsSaving $saving): void
    {
        $status = $saving->values['vat_status'] ?? null;
        $before = $saving->component === 'invoices' ? $this->settings->get('invoices.vat_status') : null;
        if (! is_string($status) || ! is_string($before)) {
            return;
        }
        if ($status === $before) {
            $latest = $this->status->latest();
            // Never silently nothing: another day for the same status is taken back first.
            if ($saving->from !== null && $saving->from !== ($latest['from'] ?? null)) {
                throw ValidationException::withMessages(['vat_status_from' => __($latest === null ? 'invoices:errors.vat_status_beginning' : 'invoices:errors.vat_status_same')]);
            }

            return;
        }
        if (! VatStatus::fits($this->tenant->current()->country_code, $status)) {
            throw ValidationException::withMessages(['vat_status' => __('invoices:errors.vat_status_country')]);
        }
        // The country changed in the same step: what counted there means nothing here.
        if (! VatStatus::fits($this->tenant->current()->country_code, $before)) {
            return;
        }
        if ($saving->from !== null) {
            $affected = [...$this->documents($saving->from, $status), ...tap(new VatStatusChanging($saving->from, $status), event(...))->affected];
            if ($affected !== [] && ! $saving->confirmed) {
                throw ValidationException::withMessages(['vat_status_confirm' => __('invoices:errors.vat_status_confirm', ['documents' => implode(', ', array_slice($affected, 0, 20)).(count($affected) > 20 ? ' …' : '')])]);
            }
            $this->status->change($before, $status, $saving->from, $saving->actor);
            event(new VatStatusChanged($saving->from, $status, $saving->actor));
        } elseif ($this->basics->locked()['country'] !== null || $this->status->latest() !== null) {
            throw ValidationException::withMessages(['vat_status_from' => __('invoices:errors.vat_status_from'), 'vat_status' => __('invoices:errors.vat_status_from')]);
        }
    }

    /**
     * Issued invoices for a service on or after the day that carry another status, and drafts that bill
     * expenses of that time: their price was taken with or without tax by the old status.
     *
     * @return list<string>
     */
    private function documents(string $from, string $status): array
    {
        $issued = Invoice::query()->where('kind', 'invoice')->where('status', 'finalized')->whereDate('service_to', '>=', $from)->orderBy('number')->get()
            ->filter(function (Invoice $i) use ($status): bool {
                $seller = $i->content()['seller'] ?? null;

                return is_array($seller) && ($seller['vat_status'] ?? null) !== $status;
            })->map(fn (Invoice $i): string => (string) $i->number);
        $drafts = Invoice::query()->where('status', 'draft')->whereIn('id', InvoiceExpense::query()->whereNotNull('active_key')->whereDate('spent_on', '>=', $from)->select('invoice_id'))->pluck('company_id');
        $names = $this->companies->names(array_values(array_unique(Lists::strings($drafts))));

        return [...Lists::strings($issued), ...array_values(array_map(fn (string $name): string => (string) __('invoices:errors.vat_status_draft', ['company' => $name]), $names))];
    }
}
