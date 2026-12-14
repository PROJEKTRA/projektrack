<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Domain\Tax;

use App\Domain\Money\Amount;
use Brick\Math\BigInteger;

/**
 * Totals of a document, VAT rounded once per rate and category (ADR-0004
 * section 2, EN 16931 rule BR-CO-17). US sales tax is rounded once at the
 * combined rate and then split over its jurisdictions, so the parts add up.
 *
 * @phpstan-type Part array{name: string, level: string, rate_ppm: int, tax_minor: int}
 * @phpstan-type Group array{case: string, category: string, rate_ppm: int, net_minor: int, tax_minor: int, discount_minor?: int, parts?: list<Part>}
 */
final readonly class TaxTotals
{
    /** @param list<Group> $groups */
    private function __construct(
        public array $groups,
        public int $netMinor,
        public int $taxMinor,
    ) {}

    /**
     * A line marked "discount" is a share of a discount on the whole document,
     * with a negative amount; the group also says how much was taken off.
     *
     * @param  list<array{decision: TaxDecision, net_minor: int, discount?: bool}>  $lines
     */
    public static function of(array $lines): self
    {
        $groups = [];
        $parts = [];
        foreach ($lines as $line) {
            $d = $line['decision'];
            $key = sprintf('%07d|%s|%s', 1_000_000 - $d->ratePpm, $d->category, $d->case->value);
            $groups[$key] ??= ['case' => $d->case->value, 'category' => $d->category, 'rate_ppm' => $d->ratePpm, 'net_minor' => 0, 'tax_minor' => 0];
            $groups[$key]['net_minor'] += $line['net_minor'];
            if (($line['discount'] ?? false) && $line['net_minor'] !== 0) {
                $groups[$key]['discount_minor'] = ($groups[$key]['discount_minor'] ?? 0) - $line['net_minor'];
            }
            $parts[$key] = $d->parts;
        }
        ksort($groups);
        $totals = [];
        foreach ($groups as $key => $g) {
            $tax = Amount::share($g['net_minor'], $g['rate_ppm']);
            $totals[] = [...$g, 'tax_minor' => $tax, ...($parts[$key] === [] ? [] : ['parts' => self::split($tax, $parts[$key])])];
        }
        $groups = $totals;

        return new self($groups, array_sum(array_column($groups, 'net_minor')), array_sum(array_column($groups, 'tax_minor')));
    }

    /**
     * The tax of a group on its jurisdictions by their rates, the rest to the
     * largest remainders, so they add up to the tax.
     *
     * @param  list<array{name: string, level: string, rate_ppm: int}>  $parts
     * @return list<Part>
     */
    public static function split(int $tax, array $parts): array
    {
        $sum = array_sum(array_column($parts, 'rate_ppm'));
        $shares = [];
        $rest = [];
        foreach ($parts as $i => $part) {
            $exact = BigInteger::of(abs($tax))->multipliedBy($part['rate_ppm']);
            $shares[$i] = $sum === 0 ? 0 : $exact->quotient($sum)->toInt();
            $rest[$i] = $sum === 0 ? 0 : $exact->remainder($sum)->toInt();
        }
        arsort($rest);
        foreach (array_slice(array_keys($rest), 0, $sum === 0 ? 0 : abs($tax) - array_sum($shares)) as $i) {
            $shares[$i]++;
        }

        return array_map(fn (array $part, int $share): array => ['name' => $part['name'], 'level' => $part['level'], 'rate_ppm' => $part['rate_ppm'], 'tax_minor' => $tax < 0 ? -$share : $share], $parts, $shares);
    }

    public function grossMinor(): int
    {
        return $this->netMinor + $this->taxMinor;
    }
}
