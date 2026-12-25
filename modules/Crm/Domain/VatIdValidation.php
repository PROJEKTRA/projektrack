<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Crm\Domain;

use App\Tenancy\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * One answer of a public register about a VAT number (S-1799): written once and never changed.
 *
 * @property string $id
 * @property string $company_id
 * @property string $vat_id
 * @property string|null $own_vat_id
 * @property string $register "vies" or "bzst"
 * @property bool $qualified name and address were asked as well
 * @property bool $valid
 * @property array<string, string|null> $about name, street, postal_code and city of the client at that moment
 * @property array{name?: string, address?: string, matches?: array<string, string>, valid_from?: string, valid_to?: string, special?: bool} $told
 * @property string|null $reference
 * @property string|null $checked_by
 * @property CarbonInterface $checked_at
 * @property string $answer
 * @property string $answer_hash
 */
#[Fillable(['company_id', 'vat_id', 'own_vat_id', 'register', 'qualified', 'valid', 'about', 'told', 'reference', 'checked_by', 'checked_at', 'answer', 'answer_hash'])]
class VatIdValidation extends Model
{
    use BelongsToTenant, HasUlids;

    public $timestamps = false;

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('An answer of a register is not changed.'));
    }

    protected function casts(): array
    {
        return ['qualified' => 'boolean', 'valid' => 'boolean', 'about' => 'array', 'told' => 'array', 'checked_at' => 'datetime'];
    }

    /** Valid on a day (Y-m-d): by the days the register names, else by its answer. */
    public function validOn(string $day): bool
    {
        [$from, $to] = [$this->told['valid_from'] ?? null, $this->told['valid_to'] ?? null];

        return $from === null && $to === null ? $this->valid : ($from === null || $from <= $day) && ($to === null || $day <= $to);
    }

    /** The register knows the number by another name. */
    public function nameDiffers(): bool
    {
        return ($this->told['matches']['name'] ?? null) === 'differs';
    }
}
