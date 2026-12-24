<?php

// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only

namespace Modules\Invoices\Contracts;

use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * The stock of catalogue items for who hands goods over (S-1741). The caller checks the right to make or
 * take back its document and calls inside the transaction of that document. Nothing leaves while
 * invoicing is switched off; what a note took is put back all the same.
 */
interface DeliveryStock
{
    /**
     * Takes the quantities of a delivery note off the stock of the items that keep one; others are left out,
     * and so is a line in another unit than its item: hours of a course are no goods from the store.
     *
     * @param  list<array{item: string, quantity: string, unit: string}>  $lines  quantities as decimal texts with at most four places
     *
     * @throws ValidationException on "quantities" when an item would go below zero and may not
     */
    public function deliver(string $noteId, string $noteNumber, array $lines, User $actor): void;

    /** Adds the reversing movements of a note that was taken back. */
    public function takeBack(string $noteId, User $actor): void;
}
