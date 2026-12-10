<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Rates\Contracts;

use Brick\Math\BigRational;

/**
 * Exchange rates for other modules, for example to convert a draft invoice.
 */
interface CurrencyRates
{
    /** What one unit of $from is worth in $to on the day, exact; null when no rate is known for it. */
    public function on(string $from, string $to, string $date): ?BigRational;

    /**
     * As on(), with the day of the stored rate it took; null for the fixed one, which has no day.
     *
     * @return array{rate: BigRational, date: string|null}|null
     */
    public function quote(string $from, string $to, string $date): ?array;
}
