<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Dunning\Domain;

use App\Tenancy\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * A reminder as it was issued. It never changes.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $invoice_id
 * @property string $company_id
 * @property string $invoice_number
 * @property int $level_no
 * @property int $days_after_due of the level when it was issued
 * @property CarbonInterface $issued_on
 * @property CarbonInterface $pay_until
 * @property CarbonInterface|null $created_at
 * @property string $currency
 * @property int $open_minor
 * @property int $fee_minor of this reminder, without the earlier ones
 * @property int $interest_minor
 * @property int $total_minor
 * @property string $snapshot
 * @property string $content_hash
 * @property string $issued_by
 */
#[Fillable(['invoice_id', 'company_id', 'invoice_number', 'level_no', 'days_after_due', 'issued_on', 'pay_until', 'currency', 'open_minor', 'fee_minor', 'interest_minor', 'total_minor', 'snapshot', 'content_hash', 'issued_by'])]
class DunningNotice extends Model
{
    use BelongsToTenant, HasUlids;

    /** @return array<mixed> the letter as issued, checked against its hash */
    public function content(): array
    {
        if (! hash_equals($this->content_hash, hash('sha256', $this->snapshot))) {
            throw new LogicException('The content of a reminder was changed.');
        }
        $content = json_decode($this->snapshot, true, flags: JSON_THROW_ON_ERROR);

        return is_array($content) ? $content : [];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('A reminder does not change.'));
        static::deleting(fn () => throw new LogicException('A reminder is not deleted.'));
    }

    protected function casts(): array
    {
        return ['level_no' => 'integer', 'days_after_due' => 'integer', 'issued_on' => 'date', 'pay_until' => 'date', 'open_minor' => 'integer', 'fee_minor' => 'integer', 'interest_minor' => 'integer', 'total_minor' => 'integer'];
    }
}
