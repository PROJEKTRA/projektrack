<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

use App\Settings\Settings;
use App\Settings\SettingsSaving;
use App\Support\Iban;
use Illuminate\Validation\ValidationException;

/**
 * The bank details and the mail address of the seller are checked by their own rules (S-1709).
 * Only a value that is being changed is checked: one stored before the check existed
 * does not block saving the rest of the profile.
 */
final class CheckSellerData
{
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
        return Iban::valid($value);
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
