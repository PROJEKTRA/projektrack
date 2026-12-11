<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\EinvoiceInbound\Domain;

use App\Tenancy\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * An e-invoice of a supplier. What was read from it never changes; only what
 * the company makes of it does.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $file_id
 * @property string $original_sha256
 * @property string $syntax cii or ubl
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

    /** @return HasMany<IncomingAllocation, $this> */
    public function allocations(): HasMany
    {
        return $this->hasMany(IncomingAllocation::class)->orderBy('id');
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
