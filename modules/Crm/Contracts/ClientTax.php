<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Crm\Contracts;

/**
 * Which tax case an invoice for a client would have today (S-1791). The module that writes
 * documents with tax answers with the decision it uses itself.
 */
interface ClientTax
{
    /**
     * @param  array{tax_status: string, country_code: string, vat_id: string|null}  $tax
     * @param  array{postal_code: string|null, region: string|null, country_code: string}|null  $address
     * @param  string  $companyId  empty for a new client
     * @return array{case: string|null, reason: string|null, text: string}|null the case, or the reason why none is decided; null where no such document is written
     */
    public function of(array $tax, ?array $address, string $companyId): ?array;

    /** The VAT number of the company itself, empty when it has none; a public register asks who wants to know (S-1799). */
    public function ownVatId(): string;

    /** The legal name of the company itself, empty where it is not entered. */
    public function ownName(): string;
}
