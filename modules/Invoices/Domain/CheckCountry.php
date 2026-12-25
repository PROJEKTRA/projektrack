<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

use App\Domain\Tax\TaxEngine;
use App\Settings\CountryChanging;
use App\Settings\Settings;
use Illuminate\Validation\ValidationException;

/**
 * Before the company moves to another country (S-1787): tax classes that country does not know would
 * be decided wrongly later, so they are changed first. The legal texts are read and confirmed again.
 */
final class CheckCountry
{
    public function __construct(private readonly Settings $settings) {}

    public function handle(CountryChanging $changing): void
    {
        $known = TaxEngine::rateClasses($changing->country);
        $unknown = CatalogItem::query()->whereNotIn('rate_class', $known)->pluck('name')
            ->merge(InvoiceLine::query()->whereNotIn('rate_class', $known)->whereIn('invoice_id', Invoice::query()->where('status', 'draft')->select('id'))->pluck('description'))
            ->merge(RecurringInvoice::query()->get(['title', 'lines'])->filter(fn (RecurringInvoice $r): bool => array_diff(array_column($r->lines, 'rate_class'), $known) !== [])->pluck('title'))
            ->map(fn (mixed $name): string => mb_strimwidth(is_string($name) ? $name : '', 0, 60, '…'))->unique()->take(5);
        if ($unknown->isNotEmpty()) {
            throw ValidationException::withMessages(['country' => __('invoices:errors.country_classes', ['names' => $unknown->implode(', ')])]);
        }
        if (! isset($this->settings->definitions()['invoices'])) {
            return;
        }
        $status = $changing->answers['vat_status'] ?? $this->settings->get('invoices.vat_status');
        if (is_string($status) && ! VatStatus::fits($changing->country, $status)) {
            throw ValidationException::withMessages(['vat_status' => __('invoices:errors.vat_status_country')]);
        }
        // Nothing was issued, so the former statuses belong to the old country only.
        VatStatusChange::query()->delete();
        $this->settings->save('invoices', ['legal_texts_confirmed' => false], $changing->actor, only: true);
    }
}
