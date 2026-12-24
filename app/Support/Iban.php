<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Support;

/**
 * The check of an IBAN, shared by every module that holds bank details (S-1709, S-1727):
 * the length of its country and the check digits (ISO 7064, modulo 97).
 */
final class Iban
{
    /** Length of an IBAN by country; another country is held to the general limits. */
    private const array LENGTHS = [
        'AL' => 28, 'AT' => 20, 'BA' => 20, 'BE' => 16, 'BG' => 22, 'CH' => 21, 'CY' => 28, 'CZ' => 24, 'DE' => 22, 'DK' => 18, 'EE' => 20,
        'ES' => 24, 'FI' => 18, 'FR' => 27, 'GB' => 22, 'GR' => 27, 'HR' => 21, 'HU' => 28, 'IE' => 22, 'IS' => 26, 'IT' => 27, 'LI' => 21,
        'LT' => 20, 'LU' => 20, 'LV' => 21, 'MC' => 27, 'ME' => 22, 'MK' => 19, 'MT' => 31, 'NL' => 18, 'NO' => 15, 'PL' => 28, 'PT' => 25,
        'RO' => 24, 'RS' => 22, 'SE' => 24, 'SI' => 19, 'SK' => 24, 'SM' => 27, 'TR' => 26, 'XK' => 20,
    ];

    /** Countries a euro transfer by the common scheme reaches (BiH has applied and is not one). */
    public const array SEPA = ['AT', 'BE', 'BG', 'CH', 'CY', 'CZ', 'DE', 'DK', 'EE', 'ES', 'FI', 'FR', 'GB', 'GR', 'HR', 'HU', 'IE', 'IS', 'IT', 'LI', 'LT', 'LU', 'LV', 'MC', 'MT', 'NL', 'NO', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK', 'SM', 'VA', 'AD'];

    /** Spaces and case do not matter. */
    public static function valid(string $value): bool
    {
        $iban = self::plain($value);
        if (preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]{11,30}$/', $iban) !== 1 || strlen($iban) !== (self::LENGTHS[substr($iban, 0, 2)] ?? strlen($iban))) {
            return false;
        }
        $rest = 0;
        foreach (str_split(substr($iban, 4).substr($iban, 0, 4)) as $char) {
            // A letter counts as two digits (A is 10), a digit as one.
            $digit = ctype_alpha($char) ? ord($char) - 55 : (int) $char;
            $rest = ($rest * ($digit > 9 ? 100 : 10) + $digit) % 97;
        }

        return $rest === 1;
    }

    /** Without spaces and in capitals: the form to store and to compare. */
    public static function plain(string $value): string
    {
        return strtoupper((string) preg_replace('/\s+/', '', $value));
    }
}
