<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Rates\Domain;

use App\Domain\Money\Amount;
use App\Tenancy\TenantContext;
use Brick\Math\RoundingMode;
use Modules\Rates\Contracts\CurrencyRates;
use Modules\Rates\Contracts\CurrencySums;

/** Adds up amounts of several currencies, each converted once at the rate of a named day (S-2033). */
final readonly class ConvertedSums implements CurrencySums
{
    /** Digits of a rate as the page shows it, as a rate is kept. */
    private const int SHOWN = 10;

    public function __construct(private CurrencyRates $rates, private TenantContext $tenant) {}

    public function of(array $amounts, string $day, bool $complete = true): array
    {
        $base = $this->tenant->current()->base_currency;
        $sums = [];
        foreach ($amounts as $amount) {
            $sum = $sums[$amount['currency']] ?? ['minor' => 0, 'open' => 0, 'sealed' => 0, 'value' => 0];
            $sum['minor'] += $amount['minor'];
            if ($amount['currency'] !== $base && isset($amount['base_minor'])) {
                $sum['sealed'] += $amount['minor'];
                $sum['value'] += $amount['base_minor'];
            } else {
                $sum['open'] += $amount['minor'];
            }
            $sums[$amount['currency']] = $sum;
        }
        uksort($sums, fn (string $a, string $b): int => [$a !== $base, $a] <=> [$b !== $base, $b]);

        $rows = [];
        $missing = [];
        $total = 0;
        foreach ($sums as $currency => $sum) {
            $value = $sum['value'];
            $quote = null;
            if ($currency === $base) {
                $value = $sum['open'];
            } elseif ($sum['open'] !== 0) {
                $quote = $this->rates->quote($currency, $base, $day);
                if ($quote === null) {
                    $missing[] = $currency;
                    $value = null;
                } else {
                    $value += Amount::convert($sum['open'], $currency, $base, (string) $quote['rate']);
                }
            }
            $rows[] = [
                'currency' => $currency, 'minor' => $sum['minor'], 'sealed_minor' => $sum['sealed'], 'base_minor' => $value,
                'rate' => $quote === null ? null : (string) $quote['rate']->toScale(self::SHOWN, RoundingMode::HalfUp)->strippedOfTrailingZeros(), 'rate_date' => $quote['date'] ?? null,
            ];
            $total += $value ?? 0;
        }

        return ['base' => $base, 'day' => $day, 'total_minor' => $complete && $missing === [] ? $total : null, 'converted' => array_any($rows, fn (array $row): bool => $row['currency'] !== $base && $row['base_minor'] !== null), 'sums' => $rows, 'missing' => $missing];
    }

    public function day(string $to): string
    {
        return min($to, now($this->tenant->current()->timezone)->toDateString());
    }
}
