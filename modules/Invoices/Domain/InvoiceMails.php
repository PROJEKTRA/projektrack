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
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Crm\Contracts\CompanyDirectory;

/**
 * To whom an invoice goes and how long the words and the extra file of its mails are kept (S-1845). A mail is
 * not part of the invoice: the document, its XML and the notes of a handover are never touched here.
 */
final class InvoiceMails
{
    /** Months a letter of the business is kept at least; another country: as long as an invoice, until somebody who knows its law says less. */
    private const array LETTERS = ['DE' => 72];

    /** For so many hours an address of a contact counts as new. */
    private const int NEW_HOURS = 24;

    public function __construct(
        private readonly CompanyDirectory $companies,
        private readonly Settings $settings,
        private readonly TenantContext $tenant,
        private readonly FileStore $files,
        private readonly AuditLog $audit,
    ) {}

    /**
     * Addresses that never got an invoice of the customer and are no contact of theirs, or only since a moment ago:
     * whoever may send may often add a contact as well.
     *
     * @param  list<string>  $addresses  in small letters
     * @return list<string>
     */
    public function unknown(string $companyId, array $addresses): array
    {
        $contacts = array_map(mb_strtolower(...), $this->companies->contactAddresses($companyId, now()->subHours(self::NEW_HOURS)));
        $left = array_values(array_diff($addresses, $contacts));
        if ($left === []) {
            return [];
        }
        $before = InvoiceDelivery::query()->whereIn('recipient', $left)->where('status', 'sent')->whereIn('invoice_id', Invoice::query()->where('company_id', $companyId)->select('id'))->pluck('recipient');

        return array_values(array_diff($left, Lists::strings($before)));
    }

    /**
     * @param  list<string>  $new  what unknown() found
     * @param  list<string>  $confirmed  the addresses the sender says they looked at
     */
    public function ensureConfirmed(array $new, array $confirmed): void
    {
        $open = array_diff($new, array_map(fn (string $a): string => mb_strtolower(trim($a)), $confirmed));
        if ($open !== []) {
            throw ValidationException::withMessages(['confirmed_recipients' => __('invoices:send.new_address', ['addresses' => implode(', ', array_map(fn (string $a): string => preg_match('/[^\x21-\x7E]/', $a) === 1 ? $a.' ('.__('invoices:send.unusual').')' : $a, $open))])]);
        }
    }

    /** After how many months words and extra files are deleted; null keeps them. */
    public function months(): ?int
    {
        $months = $this->settings->get('invoices.mail_months');

        return is_int($months) ? min($this->most(), max($this->least(), $months)) : null;
    }

    public function least(): int
    {
        return self::LETTERS[strtoupper((string) $this->tenant->current()->country_code)] ?? $this->most();
    }

    /** The years count from the end of the year the mail went out in, in Bosnia and Herzegovina of the business year, as those of an invoice. */
    private function end(int $months): CarbonImmutable
    {
        // A mail of New Year's night belongs to the year the company was in.
        $day = CarbonImmutable::now($this->tenant->current()->timezone)->subMonthsNoOverflow($months);
        $first = strtoupper((string) $this->tenant->current()->country_code) === 'BA' && is_int($start = $this->settings->get('core.fiscal_year_start')) ? $start : 1;
        $year = $day->setDate($day->year, $first, 1)->startOfDay();

        return ($year > $day ? $year->subYear() : $year)->utc();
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
        // By when a mail went out, or last failed. One that waits since then never goes out any more.
        $old = fn () => InvoiceDelivery::query()->whereNull('cleared_at')->whereIn('status', ['sent', 'failed', 'queued'])->where('updated_at', '<', $this->end($months))
            ->where(fn ($q) => $q->whereNotNull('subject')->orWhereNotNull('message')->orWhereNotNull('attachment_file_id'));
        while (($ids = Lists::strings($old()->orderBy('id')->limit(500)->pluck('id'))) !== []) {
            DB::transaction(function () use ($old, $ids, &$done): void {
                // Read again: one of them may have been sent again meanwhile, and goes out with its words and file.
                $rows = $old()->whereIn('id', $ids)->lockForUpdate()->get();
                $ids = array_values($rows->map(fn (InvoiceDelivery $d): string => $d->id)->all());
                $files = Lists::strings($rows->pluck('attachment_file_id')->filter()->unique()->values());
                // Past the model, so the day it went out stays on the row.
                InvoiceDelivery::query()->whereIn('id', $ids)->where('status', 'queued')->toBase()->update(['status' => 'failed']);
                $mails = InvoiceDelivery::query()->whereIn('id', $ids)->toBase()->update(['subject' => null, 'message' => null, 'attachment_file_id' => null, 'cleared_at' => now()]);
                // One file goes with all mails of a send; the last of them takes it along.
                $used = InvoiceDelivery::query()->whereIn('attachment_file_id', $files)->pluck('attachment_file_id');
                $gone = StoredFile::query()->whereIn('id', array_diff($files, Lists::strings($used)))->get();
                $gone->each(fn (StoredFile $file) => $this->files->delete($file, null));
                if ($mails > 0) {
                    // With each step, and with what tells which file went along.
                    $this->audit->record('invoices.mails_cleared', null, ['mails' => $mails, 'files' => $gone->count(), ...($gone->isEmpty() ? [] : ['sha256' => array_values($gone->map(fn (StoredFile $f): string => $f->sha256)->all())])]);
                }
                $done = ['mails' => $done['mails'] + $mails, 'files' => $done['files'] + $gone->count()];
            });
        }

        return $done;
    }
}
