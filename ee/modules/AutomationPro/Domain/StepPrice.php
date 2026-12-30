<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\AutomationPro\Domain;

use Brick\Money\Currency;
use Modules\Crm\Contracts\CompanyDirectory;

/** The price in a step that drafts an invoice or a quote: read in the currency of the chosen customer (S-1944). */
final class StepPrice
{
    /** What is wrong with a price as it is kept, with a point; null when it can be taken. */
    public static function problem(string $customer, string $price): ?string
    {
        $currency = app(CompanyDirectory::class)->currencies()[$customer] ?? null;
        $digits = $currency === null ? 2 : Currency::of($currency)->getDefaultFractionDigits();
        if (preg_match('/^\d{1,9}'.($digits === 0 ? '' : '(?:\.\d{1,'.$digits.'})?').'\z/', $price) === 1) {
            return null;
        }

        return $digits === 2 ? (string) __('automation_pro:errors.price_unread') : (string) __('automation_pro:errors.price_currency', ['currency' => $currency, 'digits' => (string) $digits]);
    }

    /**
     * The customers to choose from, each with its currency for the field beside it.
     *
     * @return list<array{value: string, text: string, currency: string}>
     */
    public static function customers(): array
    {
        $companies = app(CompanyDirectory::class);
        $currencies = $companies->currencies();

        return array_map(fn (array $c): array => ['value' => $c['id'], 'text' => $c['name'], 'currency' => $currencies[$c['id']] ?? ''], $companies->choices());
    }
}
