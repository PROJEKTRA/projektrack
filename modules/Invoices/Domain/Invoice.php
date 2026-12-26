<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

use App\Tenancy\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * An invoice or the cancellation of one.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $kind
 * @property string $status
 * @property string|null $number
 * @property string $company_id
 * @property string|null $project_id
 * @property string|null $cancels_id
 * @property string|null $official_check what the official rules for e-invoices said at the issue: passed, or missing without an answer; null when nobody was asked (S-1838)
 * @property CarbonInterface|null $issue_date
 * @property CarbonInterface $service_from
 * @property CarbonInterface $service_to
 * @property CarbonInterface|null $due_date
 * @property string $currency
 * @property string $locale
 * @property int $net_minor
 * @property int $tax_minor
 * @property int $gross_minor
 * @property int $paid_minor
 * @property string|null $snapshot
 * @property string|null $content_hash
 * @property CarbonInterface|null $finalized_at
 * @property string|null $finalized_by
 * @property string|null $fiscal_reference
 * @property string|null $override_case
 * @property string|null $override_reason
 * @property string|null $override_by
 * @property string|null $credits_id
 * @property int $credited_minor
 * @property string|null $service_report_id the approved service report version it was drafted from (S-0961)
 * @property string|null $report_active_key that version while the invoice stands; emptied when it is cancelled
 * @property string|null $exchange_from the rate a draft was converted with, as printed: "1 exchange_from = exchange_rate exchange_to"
 * @property string|null $exchange_to
 * @property string|null $exchange_rate
 * @property CarbonInterface|null $exchange_date the day of that rate
 * @property string|null $replaces_id the cancelled invoice a correction replaces
 * @property string|null $origin what a draft was made for: "quote" with an agreed price, "order" whose currency it keeps (S-1830)
 * @property string|null $copied_from_id the invoice a draft was copied from
 * @property string|null $recurring_invoice_id the recurring invoice it was drafted by
 * @property string|null $po_number the purchase order of the customer
 * @property string|null $contract_number the contract it is for (BT-12)
 * @property array{line1: string, line2: string|null, postal_code: string|null, city: string, region: string|null, country_code: string}|null $ship_to another place than the billing address
 * @property string|null $intro opening text; null = the one of the design, empty = none
 * @property string|null $closing closing text, like $intro
 * @property string|null $internal_note for the team only, never on the document
 * @property int $discount_ppm discount on the whole invoice, in millionths
 * @property string|null $bank_charges who bears the costs of the bank transfer: payer, shared, payee; null = not stated
 * @property bool $billed_in_advance its service period may still run when it is issued
 * @property int|null $payment_days the term of payment of this draft in days; null = the one of the client
 * @property bool $advance a down payment, which a final invoice takes off (S-1823)
 * @property string|null $taken_off_by_id the final invoice that takes this down payment off
 * @property string|null $document_look_id the look chosen for this draft (S-1853); null = that of the customer
 * @property array<string, string>|null $custom_values the own fields filled in (BL-068), field key => value
 */
#[Fillable(['origin', 'kind', 'status', 'number', 'series_period', 'series_value', 'company_id', 'project_id', 'cancels_id', 'issue_date', 'service_from', 'service_to', 'due_date', 'currency', 'locale', 'net_minor', 'tax_minor', 'gross_minor', 'paid_minor', 'snapshot', 'content_hash', 'finalized_at', 'finalized_by', 'fiscal_reference', 'override_case', 'override_reason', 'override_by', 'credits_id', 'credited_minor', 'service_report_id', 'report_active_key', 'exchange_from', 'exchange_to', 'exchange_rate', 'exchange_date', 'replaces_id', 'copied_from_id', 'recurring_invoice_id', 'billed_in_advance', 'po_number', 'contract_number', 'ship_to', 'custom_values', 'intro', 'closing', 'internal_note', 'discount_ppm', 'bank_charges', 'payment_days', 'advance', 'taken_off_by_id', 'official_check', 'document_look_id'])]
class Invoice extends Model
{
    use BelongsToTenant, HasUlids;

    protected $attributes = ['discount_ppm' => 0, 'advance' => false];

    /** What may still change on a finalized invoice: payments, the cancelled state, the fiscal reference. */
    private const array AFTER_FINALIZATION = ['status', 'paid_minor', 'credited_minor', 'fiscal_reference', 'report_active_key', 'internal_note', 'taken_off_by_id', 'updated_at'];

    public function isDraft(): bool
    {
        return $this->status === 'draft';
    }

    /** @return HasMany<InvoiceLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(InvoiceLine::class)->orderBy('position');
    }

    /** What is still to be paid: credit notes reduce it like payments do. */
    public function openMinor(): int
    {
        return $this->kind === 'invoice' && $this->status === 'finalized' ? $this->gross_minor - $this->paid_minor + $this->credited_minor : 0;
    }

    /** @return array<mixed> the document as issued, checked against its hash */
    public function content(): array
    {
        if ($this->snapshot === null || $this->content_hash === null || ! hash_equals($this->content_hash, hash('sha256', $this->snapshot))) {
            throw new LogicException("The content of {$this->number} was changed.");
        }
        $content = json_decode($this->snapshot, true, flags: JSON_THROW_ON_ERROR);

        return is_array($content) ? $content : [];
    }

    protected static function booted(): void
    {
        static::updating(function (Invoice $invoice): void {
            if ($invoice->getOriginal('status') !== 'draft' && array_diff(array_keys($invoice->getDirty()), self::AFTER_FINALIZATION) !== []) {
                throw new LogicException('Finalized invoices do not change.');
            }
            // An issued invoice only gives its report version back.
            if ($invoice->getOriginal('status') !== 'draft' && $invoice->isDirty('report_active_key') && $invoice->report_active_key !== null) {
                throw new LogicException('Finalized invoices do not change.');
            }
            if ($invoice->getOriginal('status') !== 'draft' && $invoice->status === 'draft') {
                throw new LogicException('A finalized invoice never becomes a draft again.');
            }
        });
        static::deleting(function (Invoice $invoice): void {
            if ($invoice->getOriginal('status') !== 'draft') {
                throw new LogicException('Finalized invoices are not deleted.');
            }
        });
    }

    protected function casts(): array
    {
        return ['advance' => 'boolean', 'issue_date' => 'date', 'service_from' => 'date', 'service_to' => 'date', 'due_date' => 'date', 'net_minor' => 'integer', 'tax_minor' => 'integer', 'gross_minor' => 'integer', 'paid_minor' => 'integer', 'credited_minor' => 'integer', 'finalized_at' => 'datetime', 'exchange_rate' => 'decimal:10', 'exchange_date' => 'date', 'billed_in_advance' => 'boolean', 'ship_to' => 'array', 'custom_values' => 'array', 'discount_ppm' => 'integer', 'series_value' => 'integer', 'payment_days' => 'integer'];
    }

    /** Whether the price of it was agreed before: in a quote or a recurring invoice. */
    public function agreed(): bool
    {
        return $this->origin === 'quote' || $this->recurring_invoice_id !== null || ($this->replaces_id !== null && self::query()->findOrFail($this->replaces_id)->agreed());
    }
}
