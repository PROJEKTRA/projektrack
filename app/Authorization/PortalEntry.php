<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Authorization;

/** An entry a module adds to the menu of the portal of customers (S-2071). Tagged with self::TAG. */
interface PortalEntry
{
    public const string TAG = 'portal.entries';

    /** @return array{href: string, text: string}|null null when there is nothing for who stands there */
    public function entry(): ?array;
}
