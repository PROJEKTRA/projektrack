<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\EinvoiceInbound\Contracts;

/** A part of the program that reads a mailbox of the company. No other part may read the same one. */
interface ReadsMailbox
{
    public const string TAG = 'mailboxes.readers';

    public function reads(string $host, string $username): bool;
}
