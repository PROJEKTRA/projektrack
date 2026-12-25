<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Privacy;

/**
 * What one area holds about somebody outside the company, a contact of a client for example
 * (S-1783). They have no account, so the e-mail address says who is meant. Each module speaks
 * for its own tables, also while it is switched off. Tagged with self::TAG.
 */
interface ContactRecords
{
    public const string TAG = 'privacy.contacts';

    /** Name of the file in the export. */
    public function area(): string;

    /** The area for the reader. */
    public function label(): string;

    /**
     * Everything about the person, readable without this software: no ids and no names of others.
     *
     * @param  string  $email  in small letters
     * @return array<string, list<array<string, mixed>>> by kind of record
     */
    public function export(string $email): array;

    /**
     * Remove what no law wants kept. What went out with an invoice, a reminder, an open or accepted quote
     * or a signature is proof and stays. Runs inside a transaction.
     *
     * @param  string  $email  in small letters
     */
    public function forget(string $email): void;
}
