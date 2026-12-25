<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Licensing\Contracts;

use Illuminate\Http\Request;
use Modules\Licensing\Domain\InvalidMessage;
use Modules\Licensing\Domain\LicenseCheckout;
use Modules\Licensing\Domain\ProviderUnavailable;

/**
 * The company that sells to the customer in its own name and pays the licensor
 * (ADR-0003 section 8). Another provider is another class behind this contract.
 */
interface MerchantOfRecord
{
    public function configured(): bool;

    /** Test payments: no money moves, so nothing is signed for them by itself. */
    public function test(): bool;

    /**
     * @param  string  $product  the product of the plan at the provider
     * @param  string  $return  where the buyer goes after paying
     * @return string address of the payment page of the provider
     *
     * @throws ProviderUnavailable
     */
    public function checkout(LicenseCheckout $checkout, string $product, string $return): string;

    /**
     * A message of the provider, or null when it does not concern licenses.
     *
     * @throws InvalidMessage when it was not sent by the provider, or is too old
     */
    public function read(Request $request): ?PaymentMessage;
}
