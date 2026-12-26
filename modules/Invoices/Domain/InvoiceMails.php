<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

use App\Audit\AuditLog;
use App\Files\FileStore;
use App\Models\StoredFile;
use App\Settings\Settings;
use App\Support\Lists;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Modules\Crm\Contracts\CompanyDirectory;

/**
 * To whom an invoice goes and how long the words and the extra file of its mails are kept (S-1845). A mail is
 * not part of the invoice: the document, its XML and the notes of a handover are never touched here.
 */
final class InvoiceMails
{
    public const int LEAST_MONTHS = 6;

    public function __construct(
        private readonly CompanyDirectory $companies,
        private readonly Settings $settings,
        private readonly TenantContext $tenant,
        private readonly FileStore $files,
        private readonly AuditLog $audit,
    ) {}

    /**
     * Addresses that are no contact of the customer and never got an invoice of theirs.
     *
     * @param  list<string>  $addresses  in small letters
     * @return list<string>
     */
    public function unknown(Invoice $invoice, array $addresses): array
    {
        $contacts = array_map(mb_strtolower(...), [...$this->companies->contactAddresses($invoice->company_id), ...$this->companies->invoiceRecipients($invoice->company_id)]);
        $left = array_values(array_diff($addresses, $contacts));
        if ($left === []) {
            return [];
        }
        $before = InvoiceDelivery::query()->whereIn('recipient', $left)->where('status', 'sent')->whereIn('invoice_id', Invoice::query()->where('company_id', $invoice->company_id)->select('id'))->pluck('recipient');

        return array_values(array_diff($left, Lists::strings($before)));
    }

    /** After how many months words and extra files are deleted; null keeps them. */
    public function months(): ?int
    {
        $months = $this->settings->get('invoices.mail_months');

        return is_int($months) ? min($this->most(), max(self::LEAST_MONTHS, $months)) : null;
    }

    /** As long as an invoice is kept in the country of the company. */
    public function most(): int
    {
        return 12 * (Retention::YEARS[strtoupper((string) $this->tenant->current()->country_code)] ?? Retention::OTHER_YEARS);
    }

    /** @return array{mails: int, files: int} */
    public function clear(): array
    {
        $done = ['mails' => 0, 'files' => 0];
        $months = $this->months();
        if ($months === null) {
            return $done;
        }
        $old = fn () => InvoiceDelivery::query()->whereNull('cleared_at')->whereIn('status', ['sent', 'failed'])->where('created_at', '<', now()->subMonthsNoOverflow($months))
            ->where(fn ($q) => $q->whereNotNull('subject')->orWhereNotNull('message')->orWhereNotNull('attachment_file_id'));
        while (($ids = Lists::strings($old()->orderBy('id')->limit(500)->pluck('id'))) !== []) {
            DB::transaction(function () use ($ids, &$done): void {
                $files = Lists::strings(InvoiceDelivery::query()->whereIn('id', $ids)->whereNotNull('attachment_file_id')->distinct()->pluck('attachment_file_id'));
                $mails = InvoiceDelivery::query()->whereIn('id', $ids)->update(['subject' => null, 'message' => null, 'attachment_file_id' => null, 'cleared_at' => now()]);
                // One file goes with all mails of a send; the last of them takes it along.
                $used = InvoiceDelivery::query()->whereIn('attachment_file_id', $files)->pluck('attachment_file_id');
                $gone = StoredFile::query()->whereIn('id', array_diff($files, Lists::strings($used)))->get();
                $gone->each(fn (StoredFile $file) => $this->files->delete($file, null));
                $done = ['mails' => $done['mails'] + $mails, 'files' => $done['files'] + $gone->count()];
            });
        }
        if ($done['mails'] > 0) {
            $this->audit->record('invoices.mails_cleared', null, $done);
        }

        return $done;
    }
}
