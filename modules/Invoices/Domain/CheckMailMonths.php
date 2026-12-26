<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

use App\Settings\SettingsSaving;
use Illuminate\Validation\ValidationException;

/** Mails of invoices are kept as long as letters have to be, and not longer than the invoices of the country (S-1845). */
final class CheckMailMonths
{
    public function __construct(private readonly InvoiceMails $mails) {}

    public function handle(SettingsSaving $saving): void
    {
        $months = $saving->component === 'invoices' ? $saving->values['mail_months'] ?? null : null;
        [$least, $most] = [$this->mails->least(), $this->mails->most()];
        if (is_int($months) && ($months < $least || $months > $most)) {
            throw ValidationException::withMessages(['mail_months' => __('invoices:settings.mail_months_range', ['least' => $least, 'most' => $most])]);
        }
    }
}
