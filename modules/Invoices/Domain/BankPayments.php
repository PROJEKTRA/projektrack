<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Modules\Invoices\Contracts\InvoicePayments;

final class BankPayments implements InvoicePayments
{
    private const int LIMIT = 1000;

    public function __construct(private readonly Invoices $invoices) {}

    public function open(string $currency): array
    {
        return array_values(Invoice::query()->where('kind', 'invoice')->where('status', 'finalized')->where('currency', $currency)->whereRaw('paid_minor < gross_minor + credited_minor')
            ->orderBy('issue_date')->orderBy('id')->limit(self::LIMIT)->get()
            ->map(fn (Invoice $i): array => ['id' => $i->id, 'number' => (string) $i->number, 'company_id' => $i->company_id, 'currency' => $i->currency, 'gross_minor' => $i->gross_minor, 'open_minor' => $i->openMinor()])->all());
    }

    public function record(string $invoiceId, string $currency, string $paidOn, int $amountMinor, string $note, User $actor): string
    {
        if (! $actor->can('invoices.payments.record')) {
            throw new AuthorizationException;
        }
        $invoice = Invoice::query()->findOrFail($invoiceId);
        if ($invoice->currency !== $currency) {
            throw ValidationException::withMessages(['amount' => __('invoices:errors.amount')]);
        }

        return $this->invoices->pay($invoice, $paidOn, $amountMinor, mb_substr($note, 0, 191), $actor);
    }
}
