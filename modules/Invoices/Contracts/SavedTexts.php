<?php

// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only

namespace Modules\Invoices\Contracts;

/**
 * The saved opening and closing texts (S-1740), for modules whose documents
 * use them too, such as quotes.
 */
interface SavedTexts
{
    /**
     * The texts written in a language, by kind and name; at most 200.
     *
     * @return list<array{id: string, kind: string, locale: string, name: string, body: string}>
     */
    public function forLocale(string $locale): array;
}
