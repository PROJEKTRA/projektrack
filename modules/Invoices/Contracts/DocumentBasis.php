<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Contracts;

/**
 * What every document of the company needs: who issues it, how it looks and
 * which tax applies. For documents of other modules, for example quotes.
 */
interface DocumentBasis
{
    /** @return array{name: string, street: string, postal_code: string, city: string, region: string, country: string, tax_number: string, vat_id: string, vat_status: string, bank: string, iban: string, bic: string, contact: string, contact_name: string, contact_phone: string, contact_email: string} */
    public function seller(): array;

    /** @return array{accent: string, text_accent: string, on_accent: string} colors of the document */
    public function colors(): array;

    /** The logo as a data address, so nothing is fetched. */
    public function logo(): ?string;

    /**
     * The tax of amounts on a day, as an invoice would show it.
     *
     * @param  array{tax_status: string, country_code: string, vat_id: string|null, tax_number: string|null}|null  $customer
     * @param  list<array{net_minor: int, rate_class: string}>  $lines
     * @param  int  $discountPpm  taken off the sum and spread over the tax rates
     * @param  array{postal_code: string|null, region: string|null, country_code: string, ...}|null  $address  where the customer is, for US sales tax
     * @return array{groups: list<array{case: string, category: string, rate_ppm: int, net_minor: int, tax_minor: int, parts?: list<array{name: string, level: string, rate_ppm: int, tax_minor: int}>}>, net_minor: int, tax_minor: int, notices: list<string>}|null null when no rule decides; then only the net is known
     */
    public function tax(?array $customer, array $lines, int $discountPpm, string $date, ?array $address = null, string $companyId = ''): ?array;
}
