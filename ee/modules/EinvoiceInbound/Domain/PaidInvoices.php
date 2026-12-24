<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\EinvoiceInbound\Domain;

use App\Audit\AuditLog;
use App\Models\ApiToken;
use App\Models\User;
use App\Modules\TenantModules;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Bank\Contracts\SupplierInvoices;

/** What the bank may ask of the incoming invoices and mark on them (S-1749). */
final class PaidInvoices implements SupplierInvoices
{
    public function __construct(private readonly TenantModules $modules, private readonly AuditLog $audit) {}

    public function allowed(User $by): bool
    {
        return $this->modules->isEnabled('einvoice_inbound') && $by->can('einvoice_inbound.view') && $by->can('einvoice_inbound.assign') && self::scope($by, 'einvoice_inbound:read');
    }

    public function unpaid(User $by, string $currency): array
    {
        $this->authorize($by);

        return array_values($this->open()->where('currency', $currency)->orderBy('id')->get(['id', 'number', 'supplier_name'])
            ->map(fn (IncomingInvoice $i): array => ['id' => $i->id, 'number' => $i->number, 'supplier' => $i->supplier_name])->all());
    }

    public function due(User $by, array $ids): array
    {
        $this->authorize($by);
        $due = [];
        foreach ($this->open()->whereKey($ids)->get() as $invoice) {
            $due[$invoice->id] = $invoice->due();
        }

        return $due;
    }

    public function pay(string $id, string $currency, int $minor, string $on, User $by): string
    {
        $this->authorize($by, true);

        return DB::transaction(function () use ($id, $currency, $minor, $on, $by): string {
            // The invoice is locked before it is asked for a payment, so two at once pay it only once.
            IncomingInvoice::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            $invoice = $this->open()->whereKey($id)->where('currency', $currency)->first();
            if ($invoice === null || $minor <= 0 || $invoice->due() !== $minor) {
                throw ValidationException::withMessages(['invoice_id' => __('einvoice_inbound:errors.not_open')]);
            }
            $payment = IncomingPayment::query()->create(['incoming_invoice_id' => $invoice->id, 'amount_minor' => $minor, 'paid_on' => $on, 'recorded_by' => $by->id]);
            $this->audit->record('einvoice_inbound.paid', $invoice, ['number' => $invoice->number, 'payment' => $payment->id, 'amount_minor' => $minor, 'currency' => $currency, 'paid_on' => $on], $by);

            return $payment->id;
        }, 3);
    }

    public function takeBack(string $paymentId, User $by): void
    {
        $this->authorize($by, true);
        DB::transaction(function () use ($paymentId, $by): void {
            $payment = IncomingPayment::query()->whereKey($paymentId)->lockForUpdate()->firstOrFail();
            $payment->update(['reversed_at' => now(), 'reversed_by' => $by->id]);
            $invoice = IncomingInvoice::query()->findOrFail($payment->incoming_invoice_id);
            $this->audit->record('einvoice_inbound.payment_taken_back', $invoice, ['number' => $invoice->number, 'payment' => $payment->id], $by);
        }, 3);
    }

    /**
     * Not rejected, not paid, and nothing the supplier owes the company.
     *
     * @return Builder<IncomingInvoice>
     */
    private function open(): Builder
    {
        return IncomingInvoice::query()->where('kind', 'invoice')->where('status', '!=', 'rejected')->whereDoesntHave('payment');
    }

    private function authorize(User $by, bool $write = false): void
    {
        if (! $this->allowed($by) || ($write && ! self::scope($by, 'einvoice_inbound:write'))) {
            throw new AuthorizationException;
        }
    }

    /** A token that may only work with the bank does not reach these invoices through it. */
    private static function scope(User $by, string $scope): bool
    {
        return ! $by->currentAccessToken() instanceof ApiToken || $by->tokenCan($scope);
    }
}
