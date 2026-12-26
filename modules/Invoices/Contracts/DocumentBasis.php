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
    /**
     * The view of the company data fixed at the foot of every page (S-1744). Include it with the
     * sealed content as $i (its seller and, among its labels, footerLabels()) and $sellerPlace.
     */
    public const string FOOTER = 'invoices::designs.footer';

    /** Document types that can have a look of their own (S-1704); any other value is that of invoices. */
    public const string QUOTES = 'quotes';

    public const string REPORTS = 'reports';

    /**
     * @param  string|null  $on  the day (Y-m-d) whose VAT status counts; today without one
     * @return array{name: string, street: string, postal_code: string, city: string, region: string, country: string, tax_number: string, vat_id: string, vat_status: string, bank: string, iban: string, bic: string, contact: string, contact_name: string, contact_phone: string, contact_email: string}
     */
    public function seller(?string $on = null): array;

    /**
     * @param  string|null  $companyId  the customer, whose look comes before that of the company (S-1853)
     * @param  string|null  $lookId  the look chosen for the document itself, which comes first
     * @return array{accent: string, text_accent: string, on_accent: string} colors of the document
     */
    public function colors(string $document = 'invoices', ?string $companyId = null, ?string $lookId = null): array;

    /**
     * The look of a document type, to seal with it (S-1704): the look chosen for it or for its customer
     * (S-1853), else the choices of the invoice design, or
     * its own where the company chose one; an own header or footer text left empty is that of
     * invoices. A default is left out.
     *
     * @return array{font?: string, size?: int, logo_position?: 'center'|'end', logo_height?: int, header_line?: string, footer_line?: string} font of the PDF library, size in points, height in millimetres, plain text of up to four lines each
     */
    public function design(string $document = 'invoices', ?string $companyId = null, ?string $lookId = null): array;

    /**
     * What a draft can choose as its look (S-1853); null while the company has no look with a name.
     *
     * @return array{value: string, options: list<array{value: string, text: string}>, follows: string|null, url: string}|null
     */
    public function lookChoice(string $companyId, ?string $lookId, string $url): ?array;

    /** The id of a look that is there, null for none; anything else is refused under the field "look". */
    public function knownLook(mixed $id): ?string;

    /** @return array<string, string> the words of the footer in the language of the document */
    public function footerLabels(string $locale): array;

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
