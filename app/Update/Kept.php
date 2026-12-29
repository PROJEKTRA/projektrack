<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Update;

/**
 * What has to be the same after an update was taken back (S-1878): a module
 * says it of its own tables, of all companies together. Tagged with self::TAG.
 */
interface Kept
{
    public const string TAG = 'update.kept';

    /** @return array<string, string> identifier of the name => how many, and a hash of them */
    public function kept(): array;
}
