<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

use Modules\Invoices\Contracts\SavedTexts;

/** The saved texts for other modules (S-1740). */
class SavedTextReader implements SavedTexts
{
    public function forLocale(string $locale): array
    {
        return TextBlock::forDraft($locale);
    }
}
