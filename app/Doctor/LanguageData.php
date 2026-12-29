<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Doctor;

use Locale;
use NumberFormatter;

/**
 * Whether the server knows how other languages write numbers and names. Some systems ship ICU
 * with English only (Alpine without icu-data-full): documents then show English amounts and dates.
 * Kept apart so the doctor can be tested both ways.
 */
class LanguageData
{
    public function complete(): bool
    {
        return (new NumberFormatter('de', NumberFormatter::DECIMAL))->format(1234.5) === '1.234,5'
            && (new NumberFormatter('bs', NumberFormatter::DECIMAL))->format(1234.5) === '1.234,5'
            && Locale::getDisplayLanguage('de', 'bs') === 'njemački';
    }
}
