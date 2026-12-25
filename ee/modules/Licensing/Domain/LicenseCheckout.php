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
 * What somebody is about to buy online, until it is paid and becomes an order.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $license_plan_id
 * @property string|null $license_order_id
 * @property string $secret_hash
 * @property int $full_seats
 * @property int $light_seats
 * @property string $instance_id
 * @property string $domain
 * @property string $customer_name
 * @property string $email
 * @property string $locale
 * @property string $full_price
 * @property string $light_price
 * @property string $currency
 * @property int $net_minor
 * @property CarbonInterface|null $created_at
 */
#[Fillable(['license_plan_id', 'license_order_id', 'secret_hash', 'full_seats', 'light_seats', 'instance_id', 'domain', 'customer_name', 'email', 'locale', 'full_price', 'light_price', 'currency', 'net_minor'])]
class LicenseCheckout extends Model
{
    use BelongsToTenant, HasUlids;

    protected function casts(): array
    {
        return ['full_seats' => 'integer', 'light_seats' => 'integer', 'net_minor' => 'integer', 'full_price' => 'decimal:4', 'light_price' => 'decimal:4'];
    }
}
