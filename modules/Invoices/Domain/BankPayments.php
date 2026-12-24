<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Invoices\Contracts\InvoicePayments;

final class BankPayments implements InvoicePayments
{
    private const int LIMIT = 1000;

    public function __construct(private readonly Invoices $invoices, private readonly CompanyDirectory $companies) {}

    public function open(string $currency): array
    {
        $invoices = Invoice::query()->where('kind', 'invoice')->where('status', 'finalized')->where('currency', $currency)->whereRaw('paid_minor < gross_minor + credited_minor')
            ->orderBy('issue_date')->orderBy('id')->limit(self::LIMIT)->get();
        $today = now()->toDateString();
        $names = [];
        foreach ($invoices as $i) {
            $names[$i->company_id] ??= (string) ($this->companies->billing($i->company_id, $today)['name'] ?? '');
        }

        return array_values($invoices->map(fn (Invoice $i): array => ['id' => $i->id, 'number' => (string) $i->number, 'company_id' => $i->company_id, 'customer' => $names[$i->company_id] ?? '', 'currency' => $i->currency, 'issue_date' => (string) $i->issue_date?->toDateString(), 'gross_minor' => $i->gross_minor, 'open_minor' => $i->openMinor()])->all());
    }

    public function numbers(): array
    {
        return array_values(array_filter(array_map(static fn (Invoice $i): string => (string) $i->number, Invoice::query()->where('status', '!=', 'draft')->whereNotNull('number')->limit(5000)->get(['id', 'number'])->all()), static fn (string $n): bool => $n !== ''));
    }

    public function isClosed(string $invoiceId): bool
    {
        return Invoice::query()->whereKey($invoiceId)->where('status', 'cancelled')->where('paid_minor', 0)->exists();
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
