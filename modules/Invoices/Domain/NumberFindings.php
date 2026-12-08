<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

use App\Doctor\CheckResults;
use App\Doctor\Finding;
use App\Doctor\FindingSource;
use Modules\Invoices\Console\CheckNumbers;

/**
 * The last nightly check of invoice numbers and content, for the doctor (BL-031).
 * A gap, a double or a changed document is critical, and so is a check that has
 * not run for more than a day; before the first run there is nothing to report.
 */
final readonly class NumberFindings implements FindingSource
{
    /** The check runs nightly; a little more than a day lets one run be late. */
    private const int STALE_HOURS = 26;

    public function __construct(private CheckResults $results) {}

    public function findings(): array
    {
        $last = $this->results->get(CheckNumbers::RESULT_KEY);
        $failed = $last['result']['failed'] ?? null;
        if ($last === null || ! is_int($failed)) {
            return [];
        }
        $findings = [new Finding('invoice_numbers', Finding::CRITICAL, $failed === 0, $failed === 0 ? null : (string) $failed)];
        if ($last['at']->addHours(self::STALE_HOURS)->isPast()) {
            $findings[] = new Finding('invoice_numbers_stale', Finding::CRITICAL, false, $last['at']->toIso8601ZuluString());
        }

        return $findings;
    }
}
