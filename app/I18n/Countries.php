<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\I18n;

use DateTimeZone;

/**
 * Country codes a user picks from: the ISO 3166-1 alpha-2 codes plus XK
 * (Kosovo, user-assigned and used by the EU). Same list as
 * resources/js/lib/countries.ts (checked by countries.test.ts).
 */
final class Countries
{
    /** @var list<string> */
    public const array CODES = [
        'AD', 'AE', 'AF', 'AG', 'AI', 'AL', 'AM', 'AO', 'AQ', 'AR', 'AS', 'AT', 'AU', 'AW', 'AX', 'AZ',
        'BA', 'BB', 'BD', 'BE', 'BF', 'BG', 'BH', 'BI', 'BJ', 'BL', 'BM', 'BN', 'BO', 'BQ', 'BR', 'BS', 'BT', 'BV', 'BW', 'BY', 'BZ',
        'CA', 'CC', 'CD', 'CF', 'CG', 'CH', 'CI', 'CK', 'CL', 'CM', 'CN', 'CO', 'CR', 'CU', 'CV', 'CW', 'CX', 'CY', 'CZ',
        'DE', 'DJ', 'DK', 'DM', 'DO', 'DZ',
        'EC', 'EE', 'EG', 'EH', 'ER', 'ES', 'ET',
        'FI', 'FJ', 'FK', 'FM', 'FO', 'FR',
        'GA', 'GB', 'GD', 'GE', 'GF', 'GG', 'GH', 'GI', 'GL', 'GM', 'GN', 'GP', 'GQ', 'GR', 'GS', 'GT', 'GU', 'GW', 'GY',
        'HK', 'HM', 'HN', 'HR', 'HT', 'HU',
        'ID', 'IE', 'IL', 'IM', 'IN', 'IO', 'IQ', 'IR', 'IS', 'IT',
        'JE', 'JM', 'JO', 'JP',
        'KE', 'KG', 'KH', 'KI', 'KM', 'KN', 'KP', 'KR', 'KW', 'KY', 'KZ',
        'LA', 'LB', 'LC', 'LI', 'LK', 'LR', 'LS', 'LT', 'LU', 'LV', 'LY',
        'MA', 'MC', 'MD', 'ME', 'MF', 'MG', 'MH', 'MK', 'ML', 'MM', 'MN', 'MO', 'MP', 'MQ', 'MR', 'MS', 'MT', 'MU', 'MV', 'MW', 'MX', 'MY', 'MZ',
        'NA', 'NC', 'NE', 'NF', 'NG', 'NI', 'NL', 'NO', 'NP', 'NR', 'NU', 'NZ',
        'OM',
        'PA', 'PE', 'PF', 'PG', 'PH', 'PK', 'PL', 'PM', 'PN', 'PR', 'PS', 'PT', 'PW', 'PY',
        'QA',
        'RE', 'RO', 'RS', 'RU', 'RW',
        'SA', 'SB', 'SC', 'SD', 'SE', 'SG', 'SH', 'SI', 'SJ', 'SK', 'SL', 'SM', 'SN', 'SO', 'SR', 'SS', 'ST', 'SV', 'SX', 'SY', 'SZ',
        'TC', 'TD', 'TF', 'TG', 'TH', 'TJ', 'TK', 'TL', 'TM', 'TN', 'TO', 'TR', 'TT', 'TV', 'TW', 'TZ',
        'UA', 'UG', 'UM', 'US', 'UY', 'UZ',
        'VA', 'VC', 'VE', 'VG', 'VI', 'VN', 'VU',
        'WF', 'WS',
        'XK',
        'YE', 'YT',
        'ZA', 'ZM', 'ZW',
    ];

    /**
     * Names that replace the locale data: Palestine is a state, not "territories"
     * (product owner, 10.12.2026, QA-68). By language; same as countries.ts.
     *
     * @var array<string, array<string, string>>
     */
    public const array NAMES = [
        'PS' => ['bs' => 'Palestina', 'en' => 'Palestine', 'de' => 'Palästina', 'fr' => 'Palestine', 'es' => 'Palestina', 'ar' => 'فلسطين', 'fa' => 'فلسطین'],
    ];

    /** Where the first zone of the country by the alphabet is not that of most people; Kosovo has none of its own. */
    private const array ZONES = [
        'AU' => 'Australia/Sydney', 'BR' => 'America/Sao_Paulo', 'CA' => 'America/Toronto', 'CL' => 'America/Santiago', 'CY' => 'Asia/Nicosia', 'ES' => 'Europe/Madrid',
        'GL' => 'America/Nuuk', 'MN' => 'Asia/Ulaanbaatar', 'MX' => 'America/Mexico_City', 'PF' => 'Pacific/Tahiti', 'PG' => 'Pacific/Port_Moresby', 'PT' => 'Europe/Lisbon',
        'RU' => 'Europe/Moscow', 'US' => 'America/New_York', 'UZ' => 'Asia/Tashkent', 'XK' => 'Europe/Belgrade',
    ];

    /** The currency a company there starts with, one of those offered. */
    public static function currency(string $code): string
    {
        return match ($code) {
            'BA' => 'BAM', 'US' => 'USD', default => 'EUR'
        };
    }

    public static function timezone(string $code): string
    {
        return self::ZONES[$code] ?? DateTimeZone::listIdentifiers(DateTimeZone::PER_COUNTRY, $code)[0] ?? 'UTC';
    }

    public static function isCountry(string $code): bool
    {
        return in_array($code, self::CODES, true);
    }

    /** A country as its name in the locale, the code when none is known. */
    public static function name(string $code, string $locale): string
    {
        if ($code === '') {
            return '';
        }
        $language = strtolower((string) preg_replace('/[-_].*$/', '', $locale));

        return self::NAMES[$code][$language] ?? self::NAMES[$code]['en'] ?? (\Locale::getDisplayRegion('und-'.$code, $locale) ?: $code);
    }
}
