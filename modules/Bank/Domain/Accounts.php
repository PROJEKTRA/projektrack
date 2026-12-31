<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Bank\Domain;

use App\Audit\AuditLog;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Iban;
use App\Tenancy\TenantContext;
use Brick\Money\Exception\UnknownCurrencyException;
use Brick\Money\IsoCurrencyProvider;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** The bank accounts of the company (S-1727). */
final class Accounts
{
    public function __construct(private readonly AuditLog $audit, private readonly TenantContext $tenant) {}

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

        return DB::transaction(function () use ($data, $by, $iban, $domestic, $currency): BankAccount {
            // Two requests at once with the same number: the second one sees the first.
            Tenant::query()->whereKey($this->tenant->id())->lockForUpdate()->first();
            $hash = $iban !== null ? BankAccount::hash($iban) : null;
            if ($hash !== null && BankAccount::query()->where('iban_hash', $hash)->exists()) {
                throw ValidationException::withMessages(['iban' => __('bank:problem.iban_taken')]);
            }

            // A number typed twice, with other spaces or inside its IBAN: its payments would stand twice. With an IBAN each, the IBAN has decided.
            $numbers = self::numbers($iban, $domestic);
            if (BankAccount::query()->where('currency', $currency)->get()->contains(fn (BankAccount $a): bool => ($iban === null || $a->iban_enc === null) && array_intersect($numbers, self::numbers(self::open($a), $a->domestic_number)) !== [])) {
                throw ValidationException::withMessages([$iban === null ? 'domestic_number' : 'iban' => __('bank:problem.iban_taken')]);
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
                throw ValidationException::withMessages(['iban' => __('bank:problem.iban_taken')]);
            }

            // The account number itself is not written to the log.
            $this->audit->record('bank.account_created', $account, ['currency' => $currency], $by);

            return $account;
        });
    }

    /** @return list<string> the domestic number, and the one that follows the first four characters of an IBAN of Bosnia and Herzegovina */
    private static function numbers(?string $iban, ?string $domestic): array
    {
        return array_values(array_filter([$domestic === null ? '' : self::digits($domestic), str_starts_with($iban ?? '', 'BA') ? substr((string) $iban, 4) : '']));
    }

    /** Nothing for an account without an IBAN, or with one no key opens any more. */
    private static function open(BankAccount $account): ?string
    {
        try {
            return $account->iban();
        } catch (DecryptException) {
            return null;
        }
    }

    /** A domestic number without what only makes it readable. */
    private static function digits(string $number): string
    {
        return strtoupper((string) preg_replace('/[^\pL\pN]/u', '', $number));
    }
}
