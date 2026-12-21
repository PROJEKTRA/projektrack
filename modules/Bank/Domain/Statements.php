<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Bank\Domain;

use App\Audit\AuditLog;
use App\Files\FileStore;
use App\Models\User;
use Brick\Money\Money;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Takes a statement file into an account (S-1727). Nothing is changed in a transaction that was imported;
 * a file that does not fit is refused as a whole and leaves nothing behind.
 *
 * @phpstan-import-type Statement from Camt053
 */
final class Statements
{
    public function __construct(private readonly FileStore $files, private readonly AuditLog $audit) {}

    /**
     * @return array{statements: int, added: int, duplicates: int}
     *
     * @throws StatementRefused
     */
    public function import(BankAccount $account, UploadedFile $upload, User $by): array
    {
        $path = $upload->getRealPath();
        $content = $path !== false ? (string) file_get_contents($path, false, null, 0, Camt053::MAX_BYTES + 1) : '';
        $parsed = Camt053::parse($content);
        $hash = hash('sha256', $content);

        return DB::transaction(function () use ($account, $upload, $by, $parsed, $hash): array {
            // One import at a time per account: the balances are checked against what is there.
            $locked = BankAccount::query()->lockForUpdate()->findOrFail($account->id);

            if (BankStatement::query()->where('account_id', $locked->id)->where('file_sha256', $hash)->exists()) {
                return ['statements' => 0, 'added' => 0, 'duplicates' => array_sum(array_map(static fn (array $s): int => count($s['entries']), $parsed))];
            }

            $file = $this->files->store($upload, 'bank_statements', $by, 'file');
            $added = $duplicates = 0;
            foreach ($parsed as $statement) {
                $this->assertFits($locked, $statement);
                $row = BankStatement::query()->create([
                    'account_id' => $locked->id,
                    'statement_id' => $statement['statement_id'],
                    'file_sha256' => $hash,
                    'format' => 'camt053',
                    'from_on' => $statement['from_on'],
                    'to_on' => $statement['to_on'],
                    'opening_minor' => $statement['opening_minor'],
                    'closing_minor' => $statement['closing_minor'],
                    'file_id' => $file->id,
                    'imported_by' => $by->id,
                ]);
                [$new, $known] = $this->transactions($locked, $row, $statement);
                $added += $new;
                $duplicates += $known;
            }
            // Counts only: the statement holds personal data of third parties.
            $this->audit->record('bank.statement_imported', $locked, ['statements' => count($parsed), 'added' => $added, 'duplicates' => $duplicates], $by);

            return ['statements' => count($parsed), 'added' => $added, 'duplicates' => $duplicates];
        });
    }

    /**
     * @param  Statement  $statement
     *
     * @throws StatementRefused
     */
    private function assertFits(BankAccount $account, array $statement): void
    {
        if ($statement['iban'] !== null && $account->iban_hash !== null && ! hash_equals($account->iban_hash, BankAccount::hash($statement['iban']))) {
            throw new StatementRefused('other_account');
        }
        if ($statement['currency'] !== $account->currency) {
            throw new StatementRefused('other_currency', ['file' => $statement['currency'], 'account' => $account->currency]);
        }
        if (BankStatement::query()->where('account_id', $account->id)->where('statement_id', $statement['statement_id'])->exists()) {
            // A corrected statement under the same identity is not taken in silently.
            throw new StatementRefused('statement_conflict', ['id' => $statement['statement_id']]);
        }

        $sum = array_sum(array_column($statement['entries'], 'amount_minor'));
        if ($statement['opening_minor'] !== null && $statement['closing_minor'] !== null && $statement['closing_minor'] !== $statement['opening_minor'] + $sum) {
            throw new StatementRefused('balance_mismatch', ['difference' => $this->money($statement['closing_minor'] - $statement['opening_minor'] - $sum, $account->currency)]);
        }

        $others = BankStatement::query()->where('account_id', $account->id);
        $overlap = (clone $others)->where('from_on', '<', $statement['to_on'])->where('to_on', '>', $statement['from_on'])->exists();
        if ($overlap) {
            throw new StatementRefused('overlap');
        }

        // Chained by date, not by the order of import: an older statement may come later.
        $before = (clone $others)->where('to_on', '<=', $statement['from_on'])->whereNotNull('closing_minor')->orderByDesc('to_on')->first();
        if ($before !== null && $statement['opening_minor'] !== null && $before->closing_minor !== $statement['opening_minor']) {
            throw new StatementRefused('balance_gap', ['difference' => $this->money($statement['opening_minor'] - (int) $before->closing_minor, $account->currency), 'day' => $before->to_on->toDateString()]);
        }
        $after = (clone $others)->where('from_on', '>=', $statement['to_on'])->whereNotNull('opening_minor')->orderBy('from_on')->first();
        if ($after !== null && $statement['closing_minor'] !== null && $after->opening_minor !== $statement['closing_minor']) {
            throw new StatementRefused('balance_gap', ['difference' => $this->money((int) $after->opening_minor - $statement['closing_minor'], $account->currency), 'day' => $after->from_on->toDateString()]);
        }
    }

    /**
     * @param  Statement  $statement
     * @return array{0: int, 1: int} added and already known
     */
    private function transactions(BankAccount $account, BankStatement $row, array $statement): array
    {
        $keyed = [];
        foreach ($statement['entries'] as $entry) {
            // The bank's own reference when there is one, else the place in the statement.
            $key = $entry['bank_ref'] !== null
                ? hash('sha256', implode('|', [$account->id, 'ref', $entry['bank_ref'], $entry['booked_on'], $entry['amount_minor']]))
                : hash('sha256', implode('|', [$account->id, 'pos', $statement['statement_id'], $entry['position']]));
            $keyed[$key] = $entry;
        }
        $known = BankTransaction::query()->where('account_id', $account->id)->whereIn('dedupe_key', array_keys($keyed))->pluck('dedupe_key')->all();

        $added = 0;
        foreach ($keyed as $key => $entry) {
            if (in_array($key, $known, true)) {
                continue;
            }
            BankTransaction::query()->create([
                'statement_id' => $row->id,
                'account_id' => $account->id,
                'booked_on' => $entry['booked_on'],
                'value_on' => $entry['value_on'],
                'amount_minor' => $entry['amount_minor'],
                'currency' => $entry['currency'],
                'reversal' => $entry['reversal'],
                'counterparty_name' => $entry['counterparty_name'] !== null ? mb_substr($entry['counterparty_name'], 0, 140) : null,
                'counterparty_iban_enc' => $entry['counterparty_iban'] !== null ? Crypt::encryptString($entry['counterparty_iban']) : null,
                'reference' => $entry['reference'],
                'bank_ref' => $entry['bank_ref'],
                'dedupe_key' => $key,
                'status' => 'open',
            ]);
            $added++;
        }

        return [$added, count($statement['entries']) - $added];
    }

    private function money(int $minor, string $currency): string
    {
        return Money::ofMinor($minor, $currency)->getAmount()->__toString().' '.$currency;
    }
}
