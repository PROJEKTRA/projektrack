<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Licensing\Domain;

use App\Privacy\ContactRecords;
use App\Privacy\OneAddress;

/** Licenses bought with an address (S-1783). An order is proof and stays; what nobody paid is forgotten by itself. */
final class ContactOrders implements ContactRecords
{
    public function area(): string
    {
        return 'license_orders';
    }

    public function label(): string
    {
        return __('licensing:title');
    }

    public function export(string $email): array
    {
        return [
            'orders' => array_values(OneAddress::rows(LicenseOrder::query(), 'buyer_email', $email)->map(fn (LicenseOrder $o): array => ['number' => $o->number, 'at' => $o->created_at?->toIso8601ZuluString(), 'status' => $o->status, 'customer' => $o->customer_name, 'domain' => $o->domain])->all()),
            'purchases_begun' => array_values(OneAddress::rows(LicenseCheckout::query(), 'email', $email)->map(fn (LicenseCheckout $c): array => ['at' => $c->created_at?->toIso8601ZuluString(), 'customer' => $c->customer_name, 'domain' => $c->domain])->all()),
        ];
    }

    public function forget(string $email): void {}
}
