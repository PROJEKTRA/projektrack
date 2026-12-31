<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Installation;

/**
 * A module that finds something by a hash made with the key of the application (S-1882): after the key was
 * changed it makes these hashes anew. Encrypted values need no word, KeyChange finds them itself. Tagged with self::TAG.
 */
interface HashedByKey
{
    public const string TAG = 'installation.hashed_by_key';

    /** Safe to run again and at any time. Returns what the operator has to know, in English, or null. */
    public function hashAnew(): ?string;
}
