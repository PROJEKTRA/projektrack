<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Quotes\Contracts;

/** What a module that helps with writing quotes may know. The caller checks the permissions. */
interface QuoteMaterial
{
    /** @return array{title: string, company: string, locale: string}|null */
    public function about(string $quoteId): ?array;

    /** @return list<array{value: string, text: string}> quotes customers got, the newest first */
    public function past(): array;

    /**
     * A past quote without its prices: they are never part of it.
     *
     * @return array{title: string, company: string, project_id: string|null, lines: list<array{kind: string, description: string, quantity: string, unit: string}>}|null
     */
    public function content(string $quoteId): ?array;
}
