<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

use Illuminate\Database\Eloquent\Builder;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Invoices\Contracts\OpenInvoices;

final class Receivables implements OpenInvoices
{
    private const int LIMIT = 500;

    public function __construct(private readonly Originals $originals, private readonly CompanyDirectory $companies, private readonly InvoiceMails $mails) {}

    public function overdue(string $day, ?string $id = null): array
    {
        return array_values($this->query($day)->when($id !== null, fn (Builder $q) => $q->whereKey($id))->orderBy('due_date')->orderBy('id')->limit(self::LIMIT)->get()->map($this->row(...))->all());
    }

    public function lock(string $id, string $day): ?array
    {
        $invoice = $this->query($day)->whereKey($id)->lockForUpdate()->first();

        return $invoice === null ? null : $this->row($invoice);
    }

    public function undelivered(array $invoices): array
    {
        $byHand = array_flip($this->companies->byHand(array_values(array_unique(array_column($invoices, 'company_id')))));
        // A copy for somebody else is no delivery to the client.
        $states = InvoiceDelivery::query()->whereIn('invoice_id', array_column($invoices, 'id'))->whereNotIn('kind', ['cc', 'bcc'])->toBase()->get(['invoice_id', 'status'])->groupBy('invoice_id');

        return array_column(array_filter($invoices, function (array $i) use ($byHand, $states): bool {
            $of = $states->get($i['id'])?->pluck('status') ?? collect();

            // With mail nothing is said before one was tried: the invoice may have gone out in another way.
            return isset($byHand[$i['company_id']])
                ? $of->intersect(['sent', 'delivered'])->isEmpty()
                : $of->isNotEmpty() && $of->intersect(['sent', 'delivered', 'queued'])->isEmpty();
        }), 'id');
    }

    public function newRecipients(array $to): array
    {
        $new = [];
        foreach ($to as $companyId => $addresses) {
            array_push($new, ...$this->mails->unknown((string) $companyId, array_map(mb_strtolower(...), $addresses)));
        }

        return array_values(array_unique($new));
    }

    public function ensureConfirmed(array $new, array $confirmed): void
    {
        $this->mails->ensureConfirmed($new, $confirmed);
    }

    public function pdf(string $id): string
    {
        return $this->originals->pdf(Invoice::query()->where('status', '!=', 'draft')->findOrFail($id));
    }

    /** @return Builder<Invoice> */
    private function query(string $day): Builder
    {
        return Invoice::query()->where('kind', 'invoice')->where('status', 'finalized')->whereRaw('paid_minor < gross_minor + credited_minor')->whereDate('due_date', '<', $day);
    }

    /** @return array{id: string, number: string, company_id: string, currency: string, locale: string, issue_date: string, due_date: string, gross_minor: int, open_minor: int} */
    private function row(Invoice $i): array
    {
        return [
            'id' => $i->id, 'number' => (string) $i->number, 'company_id' => $i->company_id, 'currency' => $i->currency, 'locale' => $i->locale,
            'issue_date' => (string) $i->issue_date?->toDateString(), 'due_date' => (string) $i->due_date?->toDateString(), 'gross_minor' => $i->gross_minor, 'open_minor' => $i->openMinor(),
        ];
    }
}
