<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Quotes\Contracts;

/** Quotes that may become work, as sums without names (S-2032). */
interface ComingQuotes
{
    /** @return array{open: list<array{currency: string, count: int, minor: int}>, accepted: list<array{currency: string, count: int, minor: int}>} net: sent and still valid; accepted without a project or an invoice */
    public function sums(): array;
}
