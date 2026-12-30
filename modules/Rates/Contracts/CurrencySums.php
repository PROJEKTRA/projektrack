<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Rates\Contracts;

/**
 * Amounts of several currencies in one sum (S-2033): the one place that adds them up, for reports and never for a
 * document.
 *
 * @phpstan-type CurrencySum array{currency: string, minor: int, sealed_minor: int, base_minor: int|null, rate: string|null, rate_date: string|null}
 */
interface CurrencySums
{
    /**
     * A sum for each currency, and one of all in the currency of the company. The sum of a currency is converted once,
     * half up, at the rate of the day; what has a counter value of its own (the one sealed in an issued invoice) keeps
     * it. Without a rate for one of them there is no sum of all: nothing is ever added without one.
     *
     * @param  list<array{currency: string, minor: int, base_minor?: int|null}>  $amounts  minor units, "base_minor" the sealed value in the currency of the company
     * @param  string  $day  Y-m-d, whose rate counts; see day()
     * @param  bool  $complete  false when the reader may not see one of the amounts: then there is no sum of all
     * @return array{base: string, day: string, total_minor: int|null, converted: bool, sums: list<CurrencySum>, missing: list<string>} currencies in order, that of the company first; "sealed_minor" is the part of a sum with a value of its own, "rate" null when none was used; "missing" the currencies without a rate
     */
    public function of(array $amounts, string $day, bool $complete = true): array;

    /** The day whose rate counts for a period: its last one when it is over, else today. */
    public function day(string $to): string;
}
