<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Privacy;

/** Beside ContactRecords: what stops working when the person is removed (S-1783). */
interface WarnsOfRemoval
{
    /**
     * @param  string  $email  in small letters
     * @return list<string> sentences for the reader
     */
    public function warnings(string $email): array;
}
