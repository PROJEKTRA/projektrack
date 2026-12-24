<?php

// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only

namespace Modules\Invoices\Contracts;

/**
 * The catalogue of products and services (S-1739), for modules whose lines can
 * be taken from it, such as quotes. A line copies the values.
 */
interface CatalogItems
{
    /**
     * The items in a language and a currency, by name; at most 300.
     *
     * @return list<array{id: string, name: string, description: string, unit: string, unit_price: string, currency: string, locale: string, rate_class: string}>
     */
    public function forDraft(string $locale, string $currency): array;

    /**
     * Which of these ids are items of this tenant.
     *
     * @param  list<string>  $ids
     * @return list<string>
     */
    public function known(array $ids): array;
}
