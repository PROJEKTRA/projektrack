<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Bank\Domain;

use App\Audit\AuditLog;
use App\Files\FileStore;
use App\Models\User;
use App\Support\Iban;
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
     * @param  array<array-key, mixed>|null  $mapping  the columns of a CSV file; the ones remembered for the account when none are sent
     * @return array{statements: int, added: int, duplicates: int}
     *
     * @throws StatementRefused
     */
    public function import(BankAccount $account, UploadedFile $upload, User $by, ?array $mapping = null): array
    {
        $path = $upload->getRealPath();
        $content = $path !== false ? (string) file_get_contents($path, false, null, 0, Camt053::MAX_BYTES + 1) : '';
        $read = StatementFile::parse($content, $mapping ?? $account->csv_mapping, $account->currency);
        $parsed = $read['statements'];
        $format = $read['format'];
        $hash = hash('sha256', $content);

        return DB::transaction(function () use ($account, $upload, $by, $parsed, $hash, $format, $mapping): array {
            // One import at a time per account: the balances are checked against what is there.
            $locked = BankAccount::query()->lockForUpdate()->findOrFail($account->id);

            if (BankStatement::query()->where('account_id', $locked->id)->where('file_sha256', $hash)->exists()) {
                return ['statements' => 0, 'added' => 0, 'duplicates' => array_sum(array_map(static fn (array $s): int => count($s['entries']), $parsed))];
            }

            // A CSV file does not name its account: the person chose it. It has no balances either.
            if ($format === 'csv') {
                $parsed = array_map(fn (array $s): array => [...$s, 'iban' => $locked->iban() !== null ? Iban::plain($locked->iban()) : null, 'account_number' => $locked->domestic_number !== null ? preg_replace('/\s+/', '', $locked->domestic_number) : null], $parsed);
            }
            // Everything is checked before the file is kept: a refused file leaves nothing behind.
            foreach ($parsed as $statement) {
                $this->assertFits($locked, $statement, $format);
            }
            $file = $this->files->store($upload, 'bank_statements', $by, 'file');
            $added = $duplicates = 0;
            foreach ($parsed as $statement) {
                // Again: two statements of one file may not overlap each other.
                $this->assertFits($locked, $statement, $format);
                $row = BankStatement::query()->create([
                    'account_id' => $locked->id,
                    'statement_id' => $statement['statement_id'],
                    'file_sha256' => $hash,
                    'format' => $format,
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
            $changed = false;
            if ($format === 'csv' && $mapping !== null) {
                $new = Csv::mapping($mapping);
                $changed = $locked->csv_mapping !== $new;
                $locked->update(['csv_mapping' => $new]);
            }
            // Counts only: the statement holds personal data of third parties.
            $this->audit->record('bank.statement_imported', $locked, ['statements' => count($parsed), 'added' => $added, 'duplicates' => $duplicates, 'format' => $format, 'file' => substr($hash, 0, 16), 'mapping_changed' => $changed], $by);

            return ['statements' => count($parsed), 'added' => $added, 'duplicates' => $duplicates];
        });
    }

    /**
     * @param  Statement  $statement
     *
     * @throws StatementRefused
     */
    private function assertFits(BankAccount $account, array $statement, string $format): void
    {
        // The file must name the account it belongs to: by the IBAN, or by the domestic number where the account has no IBAN.
        $iban = $account->iban();
        if ($iban !== null) {
            if ($statement['iban'] === null || ! hash_equals(Iban::plain($iban), $statement['iban'])) {
                throw new StatementRefused('other_account');
            }
        } elseif ($statement['account_number'] === null || $account->domestic_number === null || ! hash_equals(preg_replace('/\s+/', '', $account->domestic_number) ?? '', $statement['account_number'])) {
            throw new StatementRefused('other_account');
        }
        if ($statement['currency'] !== $account->currency) {
            throw new StatementRefused('other_currency', ['file' => $statement['currency'], 'account' => $account->currency]);
        }
        if (BankStatement::query()->where('account_id', $account->id)->where('statement_id', $statement['statement_id'])->exists()) {
            // A corrected statement under the same identity is not taken in silently.
            throw new StatementRefused('statement_conflict', ['id' => $statement['statement_id']]);
        }

        $sum = 0;
        foreach ($statement['entries'] as $entry) {
            // An amount in another currency has another scale: it cannot be added to the balance.
            if ($entry['currency'] !== $account->currency) {
                throw new StatementRefused('other_currency', ['file' => $entry['currency'], 'account' => $account->currency]);
            }
            $amount = $entry['amount_minor'];
            // Never silently turn into a float.
            if ($amount > 0 ? $sum > PHP_INT_MAX - $amount : $sum < PHP_INT_MIN - $amount) {
                throw new StatementRefused('entry_amount', ['position' => $entry['position']]);
            }
            $sum += $amount;
        }
        if ($statement['opening_minor'] !== null && $statement['closing_minor'] !== null && $statement['closing_minor'] !== $statement['opening_minor'] + $sum) {
            throw new StatementRefused('balance_mismatch', ['difference' => $this->money($statement['closing_minor'] - $statement['opening_minor'] - $sum, $account->currency)]);
        }

        $others = BankStatement::query()->where('account_id', $account->id);
        // A CSV file may overlap another CSV file (the entries that came twice are known by their fields), never a statement with balances.
        $overlap = $format === 'csv'
            ? (clone $others)->where('format', '!=', 'csv')->whereDate('from_on', '<=', $statement['to_on'])->whereDate('to_on', '>=', $statement['from_on'])->exists()
            : (clone $others)->where(fn ($q) => $q->where('format', '!=', 'csv')->whereDate('from_on', '<', $statement['to_on'])->whereDate('to_on', '>', $statement['from_on'])
                ->orWhere(fn ($c) => $c->where('format', 'csv')->whereDate('from_on', '<=', $statement['to_on'])->whereDate('to_on', '>=', $statement['from_on'])))->exists();
        if ($overlap) {
            throw new StatementRefused('overlap');
        }

        // Chained by date, not by the order of import: an older statement may come later.
        // Only against the neighbour: across a CSV statement, which has no balances, nothing can be compared.
        $before = (clone $others)->whereDate('to_on', '<=', $statement['from_on'])->orderByDesc('to_on')->orderByDesc('from_on')->first();
        if ($before?->closing_minor !== null && $statement['opening_minor'] !== null && $before->closing_minor !== $statement['opening_minor']) {
            throw new StatementRefused('balance_gap', ['difference' => $this->money($statement['opening_minor'] - (int) $before->closing_minor, $account->currency), 'day' => $before->to_on->toDateString()]);
        }
        $after = (clone $others)->whereDate('from_on', '>=', $statement['to_on'])->orderBy('from_on')->orderBy('to_on')->first();
        if ($after?->opening_minor !== null && $statement['closing_minor'] !== null && $after->opening_minor !== $statement['closing_minor']) {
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
        $seen = [];
        foreach ($statement['entries'] as $entry) {
            // The bank's own reference when there is one, else the place in the statement.
            $base = $entry['bank_ref'] !== null
                ? implode('|', [$account->id, 'ref', $entry['bank_ref'], $entry['booked_on'], $entry['amount_minor']])
                : implode('|', [$account->id, 'pos', $statement['statement_id'], $entry['position']]);
            // A bank that repeats a reference with the same day and amount: the second one is not the first again.
            $n = $seen[$base] = ($seen[$base] ?? -1) + 1;
            $keyed[hash('sha256', $n === 0 ? $base : "{$base}|{$n}")] = $entry;
        }
        $known = [];
        foreach (BankTransaction::query()->where('account_id', $account->id)->whereIn('dedupe_key', array_keys($keyed))->pluck('dedupe_key') as $existing) {
            $known[is_string($existing) ? $existing : ''] = true;
        }

        $added = 0;
        foreach ($keyed as $key => $entry) {
            if (isset($known[$key])) {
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
