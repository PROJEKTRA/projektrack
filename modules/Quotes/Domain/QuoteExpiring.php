<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Quotes\Domain;

use App\Notifications\AppNotice;

/** Tells the people behind a quote that the offer runs out soon and nobody has decided. */
class QuoteExpiring extends AppNotice
{
    public function __construct(
        private readonly string $quoteId,
        private readonly string $number,
        private readonly string $date,
    ) {}

    public function type(): string
    {
        return 'quotes.expiring';
    }

    public function message(): string
    {
        return 'quotes:notice.expiring';
    }

    /** @return array<string, scalar> */
    public function arguments(): array
    {
        return ['number' => $this->number, 'date' => $this->date];
    }

    public function url(): string
    {
        return "/quotes/{$this->quoteId}";
    }
}
