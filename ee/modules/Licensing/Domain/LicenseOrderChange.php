<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Licensing\Domain;

use App\Tenancy\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * More users ("seats") or the next term ("renewal") of a sold license: open
 * until its invoice is paid, then applied, or withdrawn.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $license_order_id
 * @property string|null $invoice_id
 * @property string $kind
 * @property string $status
 * @property int $full_seats
 * @property int $light_seats
 * @property string $full_price
 * @property string $light_price
 * @property CarbonInterface $ends_on
 * @property int $net_minor
 */
#[Fillable(['license_order_id', 'invoice_id', 'kind', 'status', 'full_seats', 'light_seats', 'full_price', 'light_price', 'ends_on', 'net_minor'])]
class LicenseOrderChange extends Model
{
    use BelongsToTenant, HasUlids;

    protected function casts(): array
    {
        return ['full_seats' => 'integer', 'light_seats' => 'integer', 'net_minor' => 'integer', 'ends_on' => 'date', 'full_price' => 'decimal:4', 'light_price' => 'decimal:4'];
    }
}
