<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

use App\Tenancy\BelongsToTenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * What a customer pays every period. Each period gets one invoice draft.
 *
 * @phpstan-import-type LineData from Invoices
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $company_id
 * @property string $title
 * @property Carbon $starts_on
 * @property int $months
 * @property Carbon|null $ends_on
 * @property bool $in_advance
 * @property string $currency
 * @property list<LineData> $lines
 * @property int $periods_done
 * @property string|null $problem
 * @property string $created_by
 * @property string|null $contract_id
 */
#[Fillable(['company_id', 'title', 'starts_on', 'months', 'ends_on', 'in_advance', 'currency', 'lines', 'periods_done', 'problem', 'created_by', 'contract_id'])]
class RecurringInvoice extends Model
{
    use BelongsToTenant, HasUlids;

    /**
     * A period counted from the first day, so one that begins on the 31st comes
     * back to the 31st after a short month.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable} first and last day
     */
    public function period(int $index): array
    {
        $start = CarbonImmutable::parse($this->starts_on->toDateString(), 'UTC');

        return [$start->addMonthsNoOverflow($index * $this->months), $start->addMonthsNoOverflow(($index + 1) * $this->months)->subDay()];
    }

    /** The day the next draft is made, or null after the last period. */
    public function nextOn(): ?string
    {
        [$from, $to] = $this->period($this->periods_done);
        if ($this->ends_on !== null && $from->toDateString() > $this->ends_on->toDateString()) {
            return null;
        }

        return ($this->in_advance ? $from : $to->addDay())->toDateString();
    }

    protected function casts(): array
    {
        return ['starts_on' => 'date', 'ends_on' => 'date', 'months' => 'integer', 'in_advance' => 'boolean', 'lines' => 'array', 'periods_done' => 'integer'];
    }
}
