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

/**
 * The rate of one jurisdiction from a day on (PRD-US-02). The row of a state
 * says that the company has nexus there.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $state
 * @property string $level state, county, city or special
 * @property string $name
 * @property string|null $postal_codes codes or their first digits, separated by spaces
 * @property int $rate_ppm
 * @property bool $taxes_services
 * @property CarbonInterface $valid_from
 * @property CarbonInterface|null $valid_to
 */
#[Fillable(['state', 'level', 'name', 'postal_codes', 'rate_ppm', 'taxes_services', 'valid_from', 'valid_to'])]
class SalesTaxRate extends Model
{
    use BelongsToTenant, HasUlids;

    public const array LEVELS = ['state', 'county', 'city', 'special'];

    /** Whether a place with this postal code lies in the jurisdiction. */
    public function covers(string $postalCode): bool
    {
        if ($this->level === 'state') {
            return true;
        }

        return array_any(explode(' ', (string) $this->postal_codes), fn (string $code): bool => $code !== '' && str_starts_with($postalCode, $code));
    }

    protected function casts(): array
    {
        return ['rate_ppm' => 'integer', 'taxes_services' => 'boolean', 'valid_from' => 'date', 'valid_to' => 'date'];
    }
}
