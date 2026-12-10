<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Rates\Domain;

use Brick\Math\BigRational;
use Carbon\CarbonImmutable;
use Modules\Rates\Contracts\CurrencyRates;

/**
 * The exchange rate of a day: the fixed one of BAM and EUR, else the newest
 * stored one up to that day, in either direction. None is never guessed.
 */
final class ExchangeRates implements CurrencyRates
{
    /** Currency board of Bosnia and Herzegovina: 1 EUR in BAM. */
    public const string EUR_BAM = '1.95583';

    /** An older rate says nothing about the day; the value waits instead. */
    public const int MAX_AGE_DAYS = 31;

    public function on(string $from, string $to, string $date): ?BigRational
    {
        return $this->quote($from, $to, $date)['rate'] ?? null;
    }

    /** @return array{rate: BigRational, date: string|null}|null */
    public function quote(string $from, string $to, string $date): ?array
    {
        if ($from === $to) {
            return ['rate' => BigRational::one(), 'date' => null];
        }
        if ([$from, $to] === ['EUR', 'BAM']) {
            return ['rate' => BigRational::of(self::EUR_BAM), 'date' => null];
        }
        if ([$from, $to] === ['BAM', 'EUR']) {
            return ['rate' => BigRational::one()->dividedBy(self::EUR_BAM), 'date' => null];
        }
        $direct = $this->stored($from, $to, $date);
        $inverse = $this->stored($to, $from, $date);
        if ($direct !== null && ($inverse === null || $direct->rate_date >= $inverse->rate_date)) {
            return ['rate' => BigRational::of($direct->rate), 'date' => $direct->rate_date->toDateString()];
        }

        return $inverse === null ? null : ['rate' => BigRational::one()->dividedBy($inverse->rate), 'date' => $inverse->rate_date->toDateString()];
    }

    private function stored(string $from, string $to, string $date): ?ExchangeRate
    {
        return ExchangeRate::query()->where('from_currency', $from)->where('to_currency', $to)->whereDate('rate_date', '<=', $date)
            ->whereDate('rate_date', '>=', CarbonImmutable::parse($date, 'UTC')->subDays(self::MAX_AGE_DAYS)->toDateString())->orderByDesc('rate_date')->first();
    }
}
