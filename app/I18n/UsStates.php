<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\I18n;

/**
 * States of the United States, with the District of Columbia and the
 * territories that use US addresses. Addresses hold the two letters.
 */
final class UsStates
{
    /** @var array<string, string> */
    public const array NAMES = [
        'AL' => 'Alabama', 'AK' => 'Alaska', 'AZ' => 'Arizona', 'AR' => 'Arkansas', 'CA' => 'California', 'CO' => 'Colorado', 'CT' => 'Connecticut', 'DE' => 'Delaware', 'DC' => 'District of Columbia', 'FL' => 'Florida',
        'GA' => 'Georgia', 'HI' => 'Hawaii', 'ID' => 'Idaho', 'IL' => 'Illinois', 'IN' => 'Indiana', 'IA' => 'Iowa', 'KS' => 'Kansas', 'KY' => 'Kentucky', 'LA' => 'Louisiana', 'ME' => 'Maine', 'MD' => 'Maryland',
        'MA' => 'Massachusetts', 'MI' => 'Michigan', 'MN' => 'Minnesota', 'MS' => 'Mississippi', 'MO' => 'Missouri', 'MT' => 'Montana', 'NE' => 'Nebraska', 'NV' => 'Nevada', 'NH' => 'New Hampshire', 'NJ' => 'New Jersey',
        'NM' => 'New Mexico', 'NY' => 'New York', 'NC' => 'North Carolina', 'ND' => 'North Dakota', 'OH' => 'Ohio', 'OK' => 'Oklahoma', 'OR' => 'Oregon', 'PA' => 'Pennsylvania', 'PR' => 'Puerto Rico', 'RI' => 'Rhode Island',
        'SC' => 'South Carolina', 'SD' => 'South Dakota', 'TN' => 'Tennessee', 'TX' => 'Texas', 'UT' => 'Utah', 'VT' => 'Vermont', 'VA' => 'Virginia', 'WA' => 'Washington', 'WV' => 'West Virginia', 'WI' => 'Wisconsin', 'WY' => 'Wyoming',
    ];

    /** The two letters of a state written as letters or as its name; null when it is none. */
    public static function code(?string $region): ?string
    {
        $region = trim((string) $region);
        if (isset(self::NAMES[strtoupper($region)])) {
            return strtoupper($region);
        }
        $code = array_search(strtolower($region), array_map(strtolower(...), self::NAMES), true);

        return $code === false ? null : $code;
    }

    /**
     * City, region and postal code in the order of the country: "Austin, TX 78701"
     * in the United States and Canada, "72270 Baiersbronn" elsewhere.
     */
    public static function place(?string $postalCode, ?string $city, ?string $region, string $country): string
    {
        if (! in_array($country, ['US', 'CA'], true)) {
            return trim($postalCode.' '.$city);
        }
        $state = $country === 'US' ? self::code($region) ?? trim((string) $region) : trim((string) $region);

        return trim(trim((string) $city).($state === '' ? '' : ', '.$state).' '.$postalCode);
    }
}
