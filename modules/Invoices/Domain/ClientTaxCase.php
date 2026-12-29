<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

use App\Documents\Pdf;
use App\Domain\Money\Amount;
use App\Domain\Tax\TaxCase;
use App\Domain\Tax\TaxContext;
use App\Domain\Tax\TaxDecision;
use App\Domain\Tax\TaxEngine;
use App\Domain\Tax\TaxReviewRequired;
use App\Modules\TenantModules;
use App\Tenancy\TenantContext;
use Modules\Crm\Contracts\ClientTax;

/**
 * The tax case of a client in one sentence (S-1791), by the decision of quotes and invoices and
 * without a rule of its own. A preview: an invoice decides again on its own day.
 */
final class ClientTaxCase implements ClientTax
{
    public function __construct(
        private readonly TenantModules $modules,
        private readonly TenantContext $tenant,
        private readonly Seller $seller,
        private readonly SalesTaxes $salesTaxes,
        private readonly TaxEngine $tax,
    ) {}

    public function of(array $tax, ?array $address, string $companyId): ?array
    {
        if (! $this->writesDocuments()) {
            return null;
        }
        $date = now($this->tenant->current()->timezone)->toDateString();
        $seller = $this->seller->data($date);
        $place = $seller['country'] === 'US' ? $this->salesTaxes->at($address, $companyId, $date) : null;
        try {
            $d = $this->tax->decide(new TaxContext($seller['country'], $seller['vat_status'], $tax['country_code'], $tax['tax_status'], ($tax['vat_id'] ?? '') !== '', 'standard', $date, $place));
        } catch (TaxReviewRequired $e) {
            return ['case' => null, 'reason' => $e->reason, 'text' => __('invoices:client_tax.open', ['reason' => __("invoices:problem.tax_{$e->reason}")])];
        }

        // No tax either way, but the document cannot name who owes it, and an e-invoice is refused.
        $missing = $d->case === TaxCase::BaNotRegistered && ($tax['vat_id'] ?? '') === '' && $tax['tax_status'] !== 'private' && TaxEngine::inEu($tax['country_code']);

        return ['case' => $d->case->value, 'reason' => null, 'text' => self::sentence($d, $tax).($missing ? ' '.__('invoices:client_tax.vat_id_missing') : '')];
    }

    public function ownVatId(): string
    {
        return $this->writesDocuments() ? $this->seller->data(now($this->tenant->current()->timezone)->toDateString())['vat_id'] : '';
    }

    public function ownName(): string
    {
        return $this->seller->data(now($this->tenant->current()->timezone)->toDateString())['name'];
    }

    private function writesDocuments(): bool
    {
        return $this->modules->isEnabled('invoices') || $this->modules->isEnabled('quotes');
    }

    /** @param array{tax_status: string, country_code: string, vat_id: string|null} $tax */
    private static function sentence(TaxDecision $d, array $tax): string
    {
        // The sentence printed on the document says why there is no tax; US cases print none.
        $why = TaxEngine::notices($d, $tax['country_code'], $tax['tax_status'])[0] ?? 'invoices:case.'.strtolower($d->case->value);

        return $d->ratePpm > 0
            ? __('invoices:client_tax.taxed', ['rate' => Pdf::decimal(Amount::percent($d->ratePpm), 0, app()->getLocale()), 'case' => __($why)])
            : __('invoices:client_tax.free', ['reason' => __($why)]);
    }
}
