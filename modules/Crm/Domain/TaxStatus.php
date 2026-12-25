<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Crm\Domain;

use Illuminate\Database\Eloquent\Builder;

/**
 * Whether the tax status of a client goes with its country, and which one would (S-1791). A suggestion
 * only: whether somebody is a business, a private person or exempt is for a person to say.
 */
final class TaxStatus
{
    /** The statuses that say where the client is; the others go with every country. */
    private const array PLACED = ['domestic', 'eu_business', 'non_eu_business'];

    public static function fits(string $status, string $country, string $home): bool
    {
        return ! in_array($status, self::PLACED, true) || $status === self::placed($country, $home);
    }

    /**
     * @return array{status: string|null, ask: string|null} the status that would fit, or what to ask: "vat_id" or "kind"
     */
    public static function suggest(string $status, string $country, ?string $vatId, string $home): array
    {
        $placed = self::placed($country, $home);
        $numbered = $placed === 'eu_business' && VatId::isValid(VatId::normalize((string) $vatId), $country);
        if (self::fits($status, $country, $home)) {
            // A private person with a VAT ID of another country is most likely a business.
            return ['status' => $status === 'private' && $numbered ? $placed : null, 'ask' => null];
        }

        return match (true) {
            $placed === 'domestic', $numbered => ['status' => $placed, 'ask' => null],
            default => ['status' => null, 'ask' => $placed === 'eu_business' ? 'vat_id' : 'kind'],
        };
    }

    /**
     * Keep the clients whose tax status does not go with their country, for example after the company moved.
     *
     * @param  Builder<Company>  $companies
     * @return Builder<Company>
     */
    public static function misfits(Builder $companies, string $home): Builder
    {
        $eu = array_values(array_diff(VatId::euCountries(), [$home]));

        return $companies->whereHas('taxProfiles', fn ($tax) => $tax->whereNull('valid_to')->where(fn ($q) => $q
            ->where(fn ($w) => $w->where('tax_status', 'domestic')->where('country_code', '!=', $home))
            ->orWhere(fn ($w) => $w->where('tax_status', 'eu_business')->whereNotIn('country_code', $eu))
            ->orWhere(fn ($w) => $w->where('tax_status', 'non_eu_business')->whereIn('country_code', [$home, ...$eu]))));
    }

    private static function placed(string $country, string $home): string
    {
        return match (true) {
            $country === $home => 'domestic',
            in_array($country, VatId::euCountries(), true) => 'eu_business',
            default => 'non_eu_business',
        };
    }
}
