<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Assistant;

use App\Models\User;

/** A module that reads a kind of file exactly, so that no model is asked, such as an e-invoice (S-1864). */
interface ExactReader
{
    public const string TAG = 'assistant.exact_readers';

    /** The module it belongs to: while that is off, nobody reads for it. */
    public function module(): string;

    /**
     * What the file is, and where the page sends it to be taken in; null when it is another kind of file.
     *
     * @return array{text: string, url: string|null}|null
     */
    public function recognize(User $user, string $bytes): ?array;
}
