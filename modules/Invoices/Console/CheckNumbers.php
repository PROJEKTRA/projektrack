<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Console;

use App\Doctor\CheckResults;
use App\Documents\NumberSequence;
use App\Models\AuditEntry;
use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use JsonException;
use Modules\Invoices\Domain\Invoice;

/**
 * Nightly check of issued documents (BL-031): every number of a series and year
 * is there once, from the first number of the series without a gap up to the
 * last number taken and none beyond it; every sealed document still matches its
 * hash, its row matches its seal, and every document the hash-chained audit
 * names as issued is there with the hash it was issued with. The result is kept
 * in the database for the doctor.
 */
class CheckNumbers extends Command
{
    public const string RESULT_KEY = 'invoices.number_check';

    /** Series and the kinds of documents that take their numbers. */
    private const array SERIES = ['invoice' => ['invoice'], 'cancellation' => ['cancellation', 'credit_note']];

    /** Audit actions of issued documents: which context key holds the number of the new document. */
    private const array ISSUED = ['invoices.finalized' => 'number', 'invoices.cancelled' => 'cancellation', 'invoices.credited' => 'credit_note', 'invoices.credit_note_cancelled' => 'cancellation'];

    /** Columns that must say what the seal says. */
    private const array COLUMNS = ['number', 'net_minor', 'tax_minor', 'gross_minor', 'issue_date'];

    protected $signature = 'projektrack:invoices:check';

    protected $description = 'Check issued invoices for gaps and doubles in their numbers and for changed content';

    public function handle(TenantContext $context, CheckResults $results): int
    {
        $failures = 0;
        foreach (Tenant::query()->orderBy('slug')->get() as $tenant) {
            $failures += $context->run($tenant, fn (Tenant $tenant): int => $this->tenant($tenant));
        }
        $results->put(self::RESULT_KEY, ['failed' => $failures]);
        if ($failures > 0) {
            Log::critical('Invoice numbers or content failed the check', ['failed' => $failures]);
        }

        return $failures === 0 ? self::SUCCESS : self::FAILURE;
    }

    /** @return int how many problems */
    private function tenant(Tenant $tenant): int
    {
        $problems = [];
        $hashes = [];
        foreach (self::SERIES as $type => $kinds) {
            $taken = [];
            // One row at a time: snapshots are large and plain hosting has little memory.
            $rows = Invoice::query()->whereIn('kind', $kinds)->where('status', '!=', 'draft')->orderBy('number')->toBase()
                ->select(['id', 'number', 'series_period', 'series_value', 'snapshot', 'content_hash', ...array_values(array_diff(self::COLUMNS, ['number']))])->cursor();
            foreach ($rows as $row) {
                $number = is_string($row->number) ? $row->number : '';
                // The kept series counts for the number that was sealed. Anything else is read from the number
                // itself, as for documents from before it was kept, which all have one format.
                $sealed = is_string($row->snapshot) ? json_decode($row->snapshot, true) : null;
                $kept = is_string($row->series_period) && is_numeric($row->series_value) && is_array($sealed) && ($sealed['number'] ?? null) === $number;
                $parts = explode('-', $number);
                $year = $kept ? $row->series_period : ($parts[1] ?? '');
                $value = $kept ? (int) $row->series_value : (int) end($parts);
                if (isset($taken[$year][$value])) {
                    $problems[] = ['problem' => 'double', 'number' => $number];
                }
                $taken[$year][$value] = $number;
                $hash = is_string($row->content_hash) ? $row->content_hash : null;
                if (! is_string($row->snapshot) || $hash === null || ! hash_equals($hash, hash('sha256', $row->snapshot))) {
                    $problems[] = ['problem' => 'hash', 'number' => $number];

                    continue;
                }
                $hashes[$number] = $hash;
                if (! self::matches($row, $row->snapshot)) {
                    $problems[] = ['problem' => 'columns', 'number' => $number];
                }
            }
            $years = NumberSequence::query()->where('document_type', $type)->orderBy('period_key')->get(['id', 'tenant_id', 'period_key', 'next_value', 'first_value']);
            $known = [];
            foreach ($years as $index => $sequence) {
                $known[$sequence->period_key] = true;
                $values = array_keys($taken[$sequence->period_key] ?? []);
                // Series from before the first number was kept start at their lowest number in their first year.
                $first = $sequence->first_value ?? ($index === 0 && $values !== [] ? min($values) : 1);
                for ($value = $first; $value < $sequence->next_value; $value++) {
                    if (! isset($taken[$sequence->period_key][$value])) {
                        $problems[] = ['problem' => 'gap', 'number' => "{$type} {$sequence->period_key} {$value}"];
                    }
                }
                foreach ($taken[$sequence->period_key] ?? [] as $value => $number) {
                    if ($value >= $sequence->next_value || $value < $first) {
                        $problems[] = ['problem' => 'beyond', 'number' => $number];
                    }
                }
            }
            foreach (array_diff_key($taken, $known) as $numbers) {
                foreach ($numbers as $number) {
                    $problems[] = ['problem' => 'beyond', 'number' => $number];
                }
            }
        }
        // What the audit says was issued is there, with the hash it was issued with.
        foreach (AuditEntry::query()->whereIn('action', array_keys(self::ISSUED))->orderBy('id')->lazyById(500) as $entry) {
            $context = $entry->contextData();
            $number = $context[self::ISSUED[$entry->action]] ?? null;
            $hash = $context['hash'] ?? null;
            if (is_string($number) && is_string($hash) && ! hash_equals($hashes[$number] ?? '', $hash)) {
                $problems[] = ['problem' => 'audit', 'number' => $number];
            }
        }
        foreach ($problems as $problem) {
            $this->error(__("invoices:number_check.{$problem['problem']}", ['tenant' => $tenant->slug, 'number' => $problem['number']]));
        }
        $this->line(__('invoices:number_check.done', ['tenant' => $tenant->slug, 'failed' => count($problems)]));

        return count($problems);
    }

    /** Number, amounts and issue date of the row say what the seal says. */
    private static function matches(object $row, string $snapshot): bool
    {
        try {
            $sealed = json_decode($snapshot, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return false;
        }
        if (! is_array($sealed)) {
            return false;
        }
        foreach (self::COLUMNS as $column) {
            $value = $row->{$column} ?? null;
            $value = $column === 'issue_date' && is_string($value) ? substr($value, 0, 10) : $value;
            if ((string) (is_scalar($value) ? $value : '') !== (string) (is_scalar($sealed[$column] ?? null) ? $sealed[$column] : '')) {
                return false;
            }
        }

        return true;
    }
}
