<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Expenses\Domain;

use Modules\Expenses\Contracts\ReplacedExpenses;

final class NothingReplaced implements ReplacedExpenses
{
    public function amounts(bool $assigned = false): array
    {
        return [];
    }
}
