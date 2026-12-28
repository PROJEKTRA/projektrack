<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Bank\Domain;

use App\Audit\AuditLog;
use App\Models\User;
use App\Support\Iban;
use Brick\Money\Exception\UnknownCurrencyException;
use Brick\Money\IsoCurrencyProvider;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\ValidationException;

/** The bank accounts of the company (S-1727). */
final class Accounts
{
    public function __construct(private readonly AuditLog $audit) {}

    /** @param array{name: string, currency: string, iban?: string|null, domestic_number?: string|null} $data */
    public function create(array $data, User $by): BankAccount
    {
        $iban = isset($data['iban']) && trim($data['iban']) !== '' ? Iban::plain($data['iban']) : null;
        $domestic = isset($data['domestic_number']) && trim($data['domestic_number']) !== '' ? trim($data['domestic_number']) : null;
        $currency = strtoupper(trim($data['currency']));

        if ($iban === null && $domestic === null) {
            throw ValidationException::withMessages(['iban' => __('bank:problem.account_number')]);
        }
        if ($iban !== null && ! Iban::valid($iban)) {
            throw ValidationException::withMessages(['iban' => __('bank:problem.iban')]);
        }
        try {
            IsoCurrencyProvider::getInstance()->getCurrency($currency);
        } catch (UnknownCurrencyException) {
            throw ValidationException::withMessages(['currency' => __('bank:problem.currency')]);
        }
        $hash = $iban !== null ? BankAccount::hash($iban) : null;
        if ($hash !== null && BankAccount::query()->where('iban_hash', $hash)->exists()) {
            throw ValidationException::withMessages(['iban' => __('bank:problem.iban_taken')]);
        }

        // A number typed twice, with other spaces: its payments would stand twice.
        if ($iban === null && BankAccount::query()->where('currency', $currency)->whereNotNull('domestic_number')->pluck('domestic_number')->contains(fn (mixed $n): bool => is_string($n) && self::digits($n) === self::digits((string) $domestic))) {
            throw ValidationException::withMessages(['domestic_number' => __('bank:problem.iban_taken')]);
        }

        try {
            $account = BankAccount::query()->create([
                'name' => trim($data['name']),
                'currency' => $currency,
                'iban_enc' => $iban !== null ? Crypt::encryptString($iban) : null,
                'iban_hash' => $hash,
                'domestic_number' => $domestic,
            ]);
        } catch (UniqueConstraintViolationException) {
            // Two requests at once with the same IBAN.
            throw ValidationException::withMessages(['iban' => __('bank:problem.iban_taken')]);
        }

        // The account number itself is not written to the log.
        $this->audit->record('bank.account_created', $account, ['currency' => $currency], $by);

        return $account;
    }

    /** A domestic number without what only makes it readable. */
    private static function digits(string $number): string
    {
        return strtoupper((string) preg_replace('/[^\pL\pN]/u', '', $number));
    }
}
