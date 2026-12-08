<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

use App\Doctor\Finding;
use App\Doctor\FindingSource;
use Illuminate\Contracts\Cache\Repository;
use Modules\Invoices\Console\CheckNumbers;

/**
 * The last nightly check of invoice numbers and content, for the doctor (BL-031).
 * Not run yet counts as a warning; a gap, a double or a changed document as critical.
 */
final readonly class NumberFindings implements FindingSource
{
    public function __construct(private Repository $cache) {}

    public function findings(): array
    {
        $last = $this->cache->get(CheckNumbers::CACHE_KEY);
        if (! is_array($last) || ! is_int($last['failed'] ?? null)) {
            return [new Finding('invoice_numbers_run', Finding::WARNING, false)];
        }

        return [new Finding('invoice_numbers', Finding::CRITICAL, $last['failed'] === 0, $last['failed'] === 0 ? null : (string) $last['failed'])];
    }
}
