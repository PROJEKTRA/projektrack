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
     * BA: 10 years from the end of the business year (confirmed by the accountant, 16.12.2026).
     */
    public const array YEARS = ['DE' => 8, 'BA' => 10];

    /** Any other country. */
    public const int OTHER_YEARS = 10;

    /**
     * The last day the document must be kept, as Y-m-d. In Bosnia and Herzegovina the years count
     * from the end of the business year; elsewhere from the end of the calendar year.
     */
    public static function end(string $country, string $issueDate, int $yearStart = 1): string
    {
        $years = self::YEARS[strtoupper($country)] ?? self::OTHER_YEARS;
        $start = strtoupper($country) === 'BA' && $yearStart >= 2 && $yearStart <= 12 ? $yearStart : 1;
        // A business year that starts in April 2026 ends in March 2027.
        $ends = (int) substr($issueDate, 0, 4) + ($start > 1 && (int) substr($issueDate, 5, 2) >= $start ? 1 : 0);

        return (new \DateTimeImmutable(sprintf('%04d-%02d-01', $ends + $years, $start === 1 ? 12 : $start - 1)))->format('Y-m-t');
    }
}
