<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Console;

use App\Documents\NumberSequence;
use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Log;
use Modules\Invoices\Domain\Invoice;

/**
 * Nightly check of issued documents (BL-031): every number of a series and year
 * is there once, without a gap up to the last number taken, and every sealed
 * document still matches its hash. The result is kept for the doctor.
 */
class CheckNumbers extends Command
{
    public const string CACHE_KEY = 'invoices.number_check';

    /** Series and the kinds of documents that take their numbers. */
    private const array SERIES = ['invoice' => ['invoice'], 'cancellation' => ['cancellation', 'credit_note']];

    protected $signature = 'projektrack:invoices:check';

    protected $description = 'Check issued invoices for gaps and doubles in their numbers and for changed content';

    public function handle(TenantContext $context, Repository $cache): int
    {
        $failures = 0;
        foreach (Tenant::query()->orderBy('slug')->get() as $tenant) {
            $failures += $context->run($tenant, fn (Tenant $tenant): int => $this->tenant($tenant));
        }
        $cache->forever(self::CACHE_KEY, ['at' => now()->toIso8601ZuluString(), 'failed' => $failures]);
        if ($failures > 0) {
            Log::critical('Invoice numbers or content failed the check', ['failed' => $failures]);
        }

        return $failures === 0 ? self::SUCCESS : self::FAILURE;
    }

    /** @return int how many problems */
    private function tenant(Tenant $tenant): int
    {
        $problems = [];
        foreach (self::SERIES as $type => $kinds) {
            $taken = [];
            foreach (Invoice::query()->whereIn('kind', $kinds)->where('status', '!=', 'draft')->get(['id', 'number', 'snapshot', 'content_hash']) as $invoice) {
                $number = (string) $invoice->number;
                $parts = explode('-', $number);
                $year = $parts[1] ?? '';
                $value = (int) end($parts);
                if (isset($taken[$year][$value])) {
                    $problems[] = ['problem' => 'double', 'number' => $number];
                }
                $taken[$year][$value] = true;
                if ($invoice->snapshot === null || $invoice->content_hash === null || ! hash_equals($invoice->content_hash, hash('sha256', $invoice->snapshot))) {
                    $problems[] = ['problem' => 'hash', 'number' => $number];
                }
            }
            $years = NumberSequence::query()->where('document_type', $type)->orderBy('period_key')->get(['period_key', 'next_value']);
            foreach ($years as $index => $sequence) {
                $values = array_keys($taken[$sequence->period_key] ?? []);
                // The very first year may start at a number taken over from an earlier system.
                $first = $index === 0 && $values !== [] ? min($values) : 1;
                for ($value = $first; $value < $sequence->next_value; $value++) {
                    if (! isset($taken[$sequence->period_key][$value])) {
                        $problems[] = ['problem' => 'gap', 'number' => "{$type} {$sequence->period_key} {$value}"];
                    }
                }
            }
        }
        foreach ($problems as $problem) {
            $this->error(__("invoices:number_check.{$problem['problem']}", ['tenant' => $tenant->slug, 'number' => $problem['number']]));
        }
        $this->line(__('invoices:number_check.done', ['tenant' => $tenant->slug, 'failed' => count($problems)]));

        return count($problems);
    }
}
