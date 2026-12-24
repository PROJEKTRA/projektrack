<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\EinvoiceInbound\Domain;

use App\Audit\AuditLog;
use App\Licensing\EditionGate;
use App\Models\ApiToken;
use App\Models\User;
use App\Modules\Edition;
use App\Modules\TenantModules;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Bank\Contracts\SupplierInvoices;

/**
 * Which incoming invoices are paid: by a payment confirmed at the bank (S-1749) or marked by hand (S-1754).
 * Both write the same record and pass the same checks; nothing here moves money.
 */
final class PaidInvoices implements SupplierInvoices
{
    public function __construct(private readonly TenantModules $modules, private readonly EditionGate $editions, private readonly TenantContext $tenant, private readonly AuditLog $audit) {}

    /** The rights on these invoices, and a license: without one the module can only be read. */
    public function writable(User $by): bool
    {
        return $this->modules->isEnabled('einvoice_inbound') && $this->editions->allows(Edition::Business) && $by->can('einvoice_inbound.view') && $by->can('einvoice_inbound.assign');
    }

    public function allowed(User $by): bool
    {
        return $this->writable($by) && self::scope($by, 'einvoice_inbound:read');
    }

    public function unpaid(User $by, string $currency): array
    {
        self::authorize($this->allowed($by));

        return array_values(IncomingInvoice::query()->open()->where('currency', $currency)->orderBy('id')->get(['id', 'number', 'supplier_name'])
            ->map(fn (IncomingInvoice $i): array => ['id' => $i->id, 'number' => $i->number, 'supplier' => $i->supplier_name])->all());
    }

    public function due(User $by, array $ids): array
    {
        self::authorize($this->allowed($by));
        $due = [];
        foreach (IncomingInvoice::query()->open()->whereKey($ids)->get() as $invoice) {
            $due[$invoice->id] = $invoice->due();
        }

        return $due;
    }

    public function pay(string $id, string $currency, int $minor, string $on, User $by): string
    {
        self::authorize($this->allowed($by) && self::scope($by, 'einvoice_inbound:write'));

        return $this->settle('invoice_id', [$id], $on, 'bank', null, $by, fn (IncomingInvoice $i): bool => $i->currency === $currency && $i->due() === $minor)[0];
    }

    public function takeBack(string $paymentId, User $by): void
    {
        self::authorize($this->allowed($by) && self::scope($by, 'einvoice_inbound:write'));
        $this->reopen(IncomingPayment::query()->findOrFail($paymentId)->incoming_invoice_id, 'bank', $by, $paymentId);
    }

    /**
     * Marks invoices paid that the bank here never sees: in cash, by card, from another account or long ago.
     * Always the whole open amount; all of them or none.
     *
     * @param  list<string>  $ids
     */
    public function mark(array $ids, string $on, ?string $note, User $by): void
    {
        self::authorize($this->writable($by));
        if ($on > now($this->tenant->current()->timezone)->toDateString()) {
            throw ValidationException::withMessages(['paid_on' => __('einvoice_inbound:errors.future')]);
        }
        $this->settle('ids', $ids, $on, 'manual', $note, $by);
    }

    /** Opens an invoice again that was marked by hand. */
    public function unmark(string $invoiceId, User $by): void
    {
        self::authorize($this->writable($by));
        $this->reopen($invoiceId, 'manual', $by);
    }

    /**
     * @param  list<string>  $ids
     * @param  Closure(IncomingInvoice): bool|null  $fits  what the caller asks of an invoice besides
     * @return list<string> the ids of the payments
     */
    private function settle(string $field, array $ids, string $on, string $source, ?string $note, User $by, ?Closure $fits = null): array
    {
        // The same order everywhere, so that two at once cannot wait for each other.
        sort($ids);
        $number = '';
        try {
            return DB::transaction(function () use ($field, $ids, $on, $source, $note, $by, $fits, &$number): array {
                $payments = [];
                foreach ($ids as $id) {
                    // Decided from what the locks read: another read in this transaction may show the state of before.
                    $invoice = IncomingInvoice::query()->whereKey($id)->lockForUpdate()->firstOrFail();
                    $number = $invoice->number;
                    if (! $invoice->payable() || $this->active($id) !== null || $invoice->due() <= 0 || ($fits !== null && ! $fits($invoice))) {
                        self::refuse($field, $number);
                    }
                    $payment = IncomingPayment::query()->create(['incoming_invoice_id' => $invoice->id, 'active_key' => $invoice->id, 'amount_minor' => $invoice->due(), 'paid_on' => $on, 'source' => $source, 'note' => $note, 'recorded_by' => $by->id]);
                    // Without the note: it may name a person.
                    $this->audit->record('einvoice_inbound.paid', $invoice, ['number' => $number, 'payment' => $payment->id, 'amount_minor' => $payment->amount_minor, 'currency' => $invoice->currency, 'paid_on' => $on, 'source' => $source], $by);
                    $payments[] = $payment->id;
                }

                return $payments;
            }, 3);
        } catch (UniqueConstraintViolationException) {
            self::refuse($field, $number);
        }
    }

    /**
     * The payment stays as a record; the invoice is open again.
     *
     * @param  string|null  $only  not another payment than this one
     */
    private function reopen(string $invoiceId, string $source, User $by, ?string $only = null): void
    {
        DB::transaction(function () use ($invoiceId, $source, $by, $only): void {
            $invoice = IncomingInvoice::query()->whereKey($invoiceId)->lockForUpdate()->firstOrFail();
            $payment = $this->active($invoiceId);
            if ($payment === null || $payment->source !== $source || ($only !== null && $payment->id !== $only)) {
                throw ValidationException::withMessages(['payment' => __('einvoice_inbound:errors.'.($payment?->source === 'bank' ? 'paid_by_bank' : 'not_paid'))]);
            }
            $payment->update(['active_key' => null, 'reversed_at' => now(), 'reversed_by' => $by->id]);
            $this->audit->record('einvoice_inbound.payment_taken_back', $invoice, ['number' => $invoice->number, 'payment' => $payment->id, 'source' => $source], $by);
        }, 3);
    }

    private function active(string $invoiceId): ?IncomingPayment
    {
        return IncomingPayment::query()->where('incoming_invoice_id', $invoiceId)->whereNotNull('active_key')->lockForUpdate()->first();
    }

    private static function authorize(bool $allowed): void
    {
        if (! $allowed) {
            throw new AuthorizationException;
        }
    }

    /** A token that may only work with the bank does not reach these invoices through it. */
    private static function scope(User $by, string $scope): bool
    {
        return ! $by->currentAccessToken() instanceof ApiToken || $by->tokenCan($scope);
    }

    private static function refuse(string $field, string $number): never
    {
        throw ValidationException::withMessages([$field => __('einvoice_inbound:errors.not_open', ['number' => $number])]);
    }
}
