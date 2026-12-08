<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

/**
 * How long issued documents are kept, per country of the seller (S-0972,
 * ADR-0004, ADR-0008). The period starts at the end of the calendar year of issue.
 */
final class Retention
{
    /**
     * Years per country.
     * DE: 8 years for invoices issued from 2025 (section 14b UStG, section 147 AO).
     * BA: 10 years, provisional until the accountant confirms it (BL-034).
     */
    public const array YEARS = ['DE' => 8, 'BA' => 10];

    /** Any other country. */
    public const int OTHER_YEARS = 10;

    /** The last day the document must be kept, as Y-m-d. */
    public static function end(string $country, string $issueDate): string
    {
        $years = self::YEARS[strtoupper($country)] ?? self::OTHER_YEARS;

        return sprintf('%04d-12-31', (int) substr($issueDate, 0, 4) + $years);
    }
}
