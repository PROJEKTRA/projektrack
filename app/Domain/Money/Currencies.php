<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Domain\Money;

/**
 * Currencies a user picks from. Same list as resources/js/lib/currencies.ts.
 * A currency already in use (the tenant's base currency, the stored value of
 * the record) stays valid, so older records can still be edited.
 */
final class Currencies
{
    /** @var list<string> */
    public const array OFFERED = ['BAM', 'EUR', 'USD'];

    /** @return list<string> the offered currencies and the ones kept */
    public static function allowed(?string ...$kept): array
    {
        $allowed = self::OFFERED;
        foreach ($kept as $code) {
            if ($code !== null && $code !== '' && ! in_array($code, $allowed, true)) {
                $allowed[] = $code;
            }
        }

        return $allowed;
    }
}
