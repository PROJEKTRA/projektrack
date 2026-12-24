<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\EinvoiceInbound\Domain;

use App\Tenancy\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

/**
 * An invoice of a supplier. What was read from it or typed in never changes; only what
 * the company makes of it does.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string|null $file_id only an invoice typed in may have no file
 * @property string|null $original_sha256 null for one typed in
 * @property string $syntax cii, ubl or manual (typed in by a person)
 * @property string $kind invoice or credit_note
 * @property string $number
 * @property string $supplier_name
 * @property string $supplier_key
 * @property string|null $supplier_company_id
 * @property CarbonInterface $issue_date
 * @property CarbonInterface|null $due_date
 * @property string $currency
 * @property int $net_minor
 * @property int $tax_minor
 * @property int $gross_minor
 * @property int $cost_minor
 * @property string $content
 * @property string $content_hash
 * @property list<string> $problems
 * @property string $status received, assigned or rejected
 * @property string|null $reason
 * @property string $received_by
 * @property string|null $sender who mailed it, as the mail claims; null for an upload
 * @property string|null $decided_by
 * @property CarbonInterface $created_at
 *
 * @phpstan-import-type Parsed from InvoiceReader
 */
#[Fillable(['file_id', 'original_sha256', 'syntax', 'kind', 'number', 'supplier_name', 'supplier_key', 'supplier_company_id', 'issue_date', 'due_date', 'currency', 'net_minor', 'tax_minor', 'gross_minor', 'cost_minor', 'content', 'content_hash', 'problems', 'status', 'reason', 'received_by', 'sender', 'decided_by'])]
class IncomingInvoice extends Model
{
    use BelongsToTenant, HasUlids;

    private const array DECISIONS = ['supplier_company_id', 'status', 'reason', 'decided_by', 'updated_at'];

    /** @return Parsed the invoice as read, checked against its hash */
    public function parsed(): array
    {
        if (! hash_equals($this->content_hash, hash('sha256', $this->content))) {
            throw new LogicException('The content of an incoming invoice was changed.');
        }

        /** @var Parsed */
        return json_decode($this->content, true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * The same bill once more, for the warning and for the result alike: of the same supplier, of the same kind,
     * issued in the same year and with the same number, whatever its letters and spaces look like.
     */
    public function sameBill(self $other): bool
    {
        return $this->billKey() === $other->billKey() && $this->sameSupplier($other);
    }

    /** What two entries of one bill have in common besides the supplier. */
    public function billKey(): string
    {
        return $this->kind.' '.$this->issue_date->year.' '.mb_strtoupper((string) preg_replace('/\s+/u', '', $this->number));
    }

    /** By VAT ID or the company in the list. One typed in may be known by its name only, so that counts as well. */
    private function sameSupplier(self $other): bool
    {
        $name = fn (string $text): string => mb_strtoupper((string) preg_replace('/[^\p{L}\p{N}]+/u', '', $text));

        return $this->supplier_key === $other->supplier_key || ($this->supplier_company_id !== null && $this->supplier_company_id === $other->supplier_company_id)
            || (in_array('manual', [$this->syntax, $other->syntax], true) && $name($this->supplier_name) === $name($other->supplier_name));
    }

    /** @return HasMany<IncomingAllocation, $this> */
    public function allocations(): HasMany
    {
        return $this->hasMany(IncomingAllocation::class)->orderBy('id');
    }

    /** @return HasOne<IncomingPayment, $this> the one that counts, not one taken back */
    public function payment(): HasOne
    {
        return $this->hasOne(IncomingPayment::class)->whereNull('reversed_at');
    }

    /** Something the company pays: not rejected, no credit note, a total above zero. */
    public function payable(): bool
    {
        return $this->kind === 'invoice' && $this->status !== 'rejected' && $this->gross_minor > 0;
    }

    /**
     * Payable and not paid. One that was paid in advance is still among them; due() tells.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function open(Builder $query): void
    {
        $query->where('kind', 'invoice')->where('status', '!=', 'rejected')->where('gross_minor', '>', 0)->whereDoesntHave('payment');
    }

    /** What is to pay, as the invoice says it: without what was paid before. */
    public function due(): int
    {
        $i = $this->parsed();

        return $i['due_minor'] !== 0 ? $i['due_minor'] : $i['gross_minor'] - $i['paid_minor'];
    }

    protected static function booted(): void
    {
        static::updating(function (IncomingInvoice $invoice): void {
            if (array_diff(array_keys($invoice->getDirty()), self::DECISIONS) !== []) {
                throw new LogicException('An incoming invoice does not change.');
            }
        });
        static::deleting(fn () => throw new LogicException('Incoming invoices are not deleted.'));
    }

    protected function casts(): array
    {
        return ['sender' => 'encrypted', 'reason' => 'encrypted', 'issue_date' => 'date', 'due_date' => 'date', 'net_minor' => 'integer', 'tax_minor' => 'integer', 'gross_minor' => 'integer', 'cost_minor' => 'integer', 'problems' => 'array'];
    }
}
