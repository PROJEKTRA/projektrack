<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Bank\Domain;

use App\Installation\HashedByKey;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Accounts and remembered payers are looked up by a hash made with the key of the application (S-1882).
 * For all companies at once, and past the models: these refuse a change of an account.
 */
class BankHashes implements HashedByKey
{
    public function hashAnew(): ?string
    {
        $earlier = array_values(array_filter(config()->array('app.previous_keys'), is_string(...)));
        if ($earlier === []) {
            return null;
        }
        $twice = 0;
        DB::table('bank_accounts')->whereNotNull('iban_enc')->chunkById(200, function (Collection $accounts) use (&$twice): void {
            foreach ($accounts as $account) {
                $iban = self::open($account->iban_enc);
                $hash = $iban === null ? null : BankAccount::hash($iban);
                if ($hash === null || $hash === $account->iban_hash) {
                    continue;
                }
                // Entered twice since a change by hand: one of the two is found, and somebody has to look at both.
                if (DB::table('bank_accounts')->where('tenant_id', $account->tenant_id)->where('iban_hash', $hash)->exists()) {
                    $twice++;
                } else {
                    DB::table('bank_accounts')->where('id', $account->id)->update(['iban_hash' => $hash]);
                }
            }
        });

        $lost = $stay = 0;
        foreach (DB::table('bank_rules')->distinct()->pluck('tenant_id') as $tenant) {
            if (is_string($tenant)) {
                ['lost' => $forgotten, 'stay' => $unknown] = $this->payers($tenant, $earlier);
                $lost += $forgotten;
                $stay += $unknown;
            }
        }
        $said = array_filter([
            $lost === 0 ? '' : "Remembered payers that stand in no bank statement and were forgotten: {$lost}. The next payment asks for the customer again.",
            $stay === 0 ? '' : "Remembered payers that stay as they are: {$stay}. No key opens the account of some payments, so they could not be looked up. Is an earlier key missing in APP_PREVIOUS_KEYS? Then add it and run this once more.",
            $twice === 0 ? '' : "Bank accounts that were entered twice: {$twice}. The same number stands in two accounts of a company, so a statement could be taken in twice. Look at the list of bank accounts.",
        ]);

        return $said === [] ? null : implode(PHP_EOL, $said);
    }

    /**
     * A rule holds no account, only its hash: the account is looked for among the payments.
     *
     * @param  list<string>  $earlier
     * @return array{lost: int, stay: int} the second while there is a payment no key opens: it may be one of theirs
     */
    private function payers(string $tenant, array $earlier): array
    {
        $closed = false;
        /** @var array<string, string> $left hash => id of the rule */
        $left = DB::table('bank_rules')->where('tenant_id', $tenant)->pluck('id', 'iban_hash')->all();
        DB::table('bank_transactions')->where('tenant_id', $tenant)->whereNotNull('counterparty_iban_enc')
            ->select(['id', 'counterparty_iban_enc'])->chunkById(500, function (Collection $transactions) use ($tenant, $earlier, &$left, &$closed): bool {
                foreach ($transactions as $transaction) {
                    $iban = self::open($transaction->counterparty_iban_enc);
                    if ($iban === null) {
                        $closed = true;

                        continue;
                    }
                    $hash = BankAccount::hash($tenant.'|'.$iban);
                    $known = isset($left[$hash]);
                    unset($left[$hash]);
                    foreach ($earlier as $key) {
                        $old = BankAccount::hash($tenant.'|'.$iban, $key);
                        if (! isset($left[$old])) {
                            continue;
                        }
                        $rule = DB::table('bank_rules')->where('id', $left[$old]);
                        // Taught again since a change by hand: the newer one counts.
                        if ($known || DB::table('bank_rules')->where('tenant_id', $tenant)->where('iban_hash', $hash)->exists()) {
                            $rule->delete();
                        } else {
                            $rule->update(['iban_hash' => $hash]);
                        }
                        unset($left[$old]);
                    }
                }

                return $left !== [];
            });

        if ($left === [] || $closed) {
            return ['lost' => 0, 'stay' => count($left)];
        }

        return ['lost' => DB::table('bank_rules')->whereIn('id', array_values($left))->delete(), 'stay' => 0];
    }

    private static function open(#[\SensitiveParameter] mixed $value): ?string
    {
        try {
            return is_string($value) ? Crypt::decryptString($value) : null;
        } catch (DecryptException) {
            return null;
        }
    }
}
