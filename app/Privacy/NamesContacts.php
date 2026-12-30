<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Privacy;

/** An area that knows how the person behind an address is called. */
interface NamesContacts
{
    /**
     * @param  string  $email  in small letters
     * @return list<string>
     */
    public function names(string $email): array;
}
