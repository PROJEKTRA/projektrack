<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Quotes\Domain;

use Illuminate\Validation\ValidationException;

/** A quote is not sent because it is no longer what the person saw (S-1946). */
final class QuoteChanged extends ValidationException
{
    /** @var list<string> quote, customer, seller, tax, total or document; empty when the mark cannot tell */
    public array $parts = [];

    /** @param list<string> $parts */
    public static function of(array $parts): self
    {
        $names = implode(', ', array_map(fn (string $p): string => (string) __("quotes:changed.{$p}"), $parts));
        $e = self::withMessages(['quote' => $parts === [] ? __('quotes:errors.changed') : __('quotes:errors.changed_parts', ['parts' => $names])]);
        $e->parts = $parts;

        return $e;
    }
}
