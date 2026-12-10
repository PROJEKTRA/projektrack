<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Quotes\Domain;

use App\Notifications\AppNotice;

/** Tells the people behind a quote that the customer decided online. */
class QuoteNotice extends AppNotice
{
    public function __construct(
        private readonly bool $accepted,
        private readonly string $quoteId,
        private readonly string $number,
        private readonly string $name,
    ) {}

    public function type(): string
    {
        return 'quotes.decided';
    }

    public function message(): string
    {
        return $this->accepted ? 'quotes:notice.accepted' : 'quotes:notice.declined';
    }

    /** @return array<string, scalar> */
    public function arguments(): array
    {
        return ['number' => $this->number, 'name' => $this->name];
    }

    public function url(): string
    {
        return "/quotes/{$this->quoteId}";
    }
}
