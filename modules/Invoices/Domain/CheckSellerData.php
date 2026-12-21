<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

use App\Settings\Settings;
use App\Settings\SettingsSaving;
use Illuminate\Validation\ValidationException;

/**
 * The bank details and the mail address of the seller are checked by their own rules (S-1709).
 * Only a value that is being changed is checked: one stored before the check existed
 * does not block saving the rest of the profile.
 */
final class CheckSellerData
{
    /** Length of an IBAN by country; another country is held to the general limits. */
    private const array LENGTHS = [
        'AL' => 28, 'AT' => 20, 'BA' => 20, 'BE' => 16, 'BG' => 22, 'CH' => 21, 'CY' => 28, 'CZ' => 24, 'DE' => 22, 'DK' => 18, 'EE' => 20,
        'ES' => 24, 'FI' => 18, 'FR' => 27, 'GB' => 22, 'GR' => 27, 'HR' => 21, 'HU' => 28, 'IE' => 22, 'IS' => 26, 'IT' => 27, 'LI' => 21,
        'LT' => 20, 'LU' => 20, 'LV' => 21, 'MC' => 27, 'ME' => 22, 'MK' => 19, 'MT' => 31, 'NL' => 18, 'NO' => 15, 'PL' => 28, 'PT' => 25,
        'RO' => 24, 'RS' => 22, 'SE' => 24, 'SI' => 19, 'SK' => 24, 'SM' => 27, 'TR' => 26, 'XK' => 20,
    ];

    public function __construct(private readonly Settings $settings) {}

    public function handle(SettingsSaving $saving): void
    {
        if ($saving->component !== 'invoices') {
            return;
        }
        foreach (['iban' => self::iban(...), 'bic' => self::bic(...), 'contact_email' => self::email(...)] as $name => $valid) {
            $value = $saving->values[$name] ?? null;
            if (is_string($value) && $value !== '' && self::plain($value) !== self::plain($this->settings->get("invoices.{$name}")) && ! $valid($value)) {
                throw ValidationException::withMessages([$name => __("invoices:problem.{$name}")]);
            }
        }
    }

    /** A value without spaces and in capitals: two spellings of one IBAN or BIC are no change. */
    private static function plain(mixed $value): string
    {
        return is_string($value) ? strtoupper((string) preg_replace('/\s+/', '', $value)) : '';
    }

    /** By the length of its country and the check digits (ISO 7064, modulo 97); spaces and case do not matter. */
    public static function iban(string $value): bool
    {
        $iban = strtoupper((string) preg_replace('/\s+/', '', $value));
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

    public static function bic(string $value): bool
    {
        return preg_match('/^[A-Za-z]{4}[A-Za-z]{2}[A-Za-z0-9]{2}([A-Za-z0-9]{3})?$/', trim($value)) === 1;
    }

    public static function email(string $value): bool
    {
        return filter_var($value, FILTER_VALIDATE_EMAIL, FILTER_FLAG_EMAIL_UNICODE) !== false;
    }
}
