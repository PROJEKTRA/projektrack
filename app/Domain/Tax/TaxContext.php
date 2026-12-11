<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Domain\Tax;

/**
 * What the decision depends on. Plain values, no database.
 */
final readonly class TaxContext
{
    /**
     * @param  string  $rateClass  standard, reduced, goods or exempt
     * @param  SalesTax|null  $salesTax  only for sellers in the United States; null when the state is not known
     */
    public function __construct(
        public string $sellerCountry,
        public string $sellerStatus,
        public string $customerCountry,
        public string $customerStatus,
        public bool $customerHasVatId,
        public string $rateClass,
        public string $date,
        public ?SalesTax $salesTax = null,
    ) {}
}
