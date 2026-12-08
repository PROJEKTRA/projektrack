<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Console;

use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Modules\Invoices\Domain\Invoice;
use Modules\Invoices\Domain\InvoiceOriginal;

/**
 * Checks every stored original of issued documents against its hash (S-0972).
 * Documents issued before originals were stored are listed, not failed: their
 * original is stored on the next download.
 */
class VerifyArchive extends Command
{
    protected $signature = 'projektrack:archive:verify {--tenant= : Check only this tenant (slug or id)}';

    protected $description = 'Check the stored originals of issued invoices against their SHA-256 hash';

    public function handle(TenantContext $context): int
    {
        $only = $this->option('tenant');
        $query = Tenant::query()->orderBy('slug');
        if (is_string($only) && $only !== '') {
            $query->where(fn ($q) => $q->where('slug', $only)->orWhere('id', strtolower($only)));
        }
        $tenants = $query->get();
        if ($tenants->isEmpty() && is_string($only) && $only !== '') {
            $this->error(__('invoices:archive.verify.unknown_tenant'));

            return self::FAILURE;
        }

        $failures = 0;
        foreach ($tenants as $tenant) {
            $failures += $context->run($tenant, fn (Tenant $tenant): int => $this->tenant($tenant));
        }

        return $failures === 0 ? self::SUCCESS : self::FAILURE;
    }

    /** @return int how many files failed */
    private function tenant(Tenant $tenant): int
    {
        $failures = 0;
        $checked = 0;
        $kept = [];
        foreach (InvoiceOriginal::query()->lazyById(200) as $original) {
            $checked++;
            $kept[$original->invoice_id][] = $original->kind;
            $number = Invoice::query()->whereKey($original->invoice_id)->value('number');
            $number = is_string($number) ? $number : '';
            $args = ['tenant' => $tenant->slug, 'number' => $number, 'kind' => $original->kind];
            $bytes = Storage::disk($original->disk)->get($original->path);
            if ($bytes === null) {
                $failures++;
                $this->error(__('invoices:archive.verify.missing', $args));
            } elseif (! hash_equals($original->sha256, hash('sha256', $bytes))) {
                $failures++;
                $this->error(__('invoices:archive.verify.mismatch', $args));
            }
        }
        foreach (Invoice::query()->where('status', '!=', 'draft')->orderBy('number')->get(['id', 'number']) as $invoice) {
            if (! in_array('pdf', $kept[$invoice->id] ?? [], true)) {
                $this->warn(__('invoices:archive.verify.no_original', ['tenant' => $tenant->slug, 'number' => (string) $invoice->number]));
            }
        }
        $this->line(__('invoices:archive.verify.done', ['tenant' => $tenant->slug, 'count' => $checked, 'failed' => $failures]));

        return $failures;
    }
}
