<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

use App\Settings\SettingsSaving;
use Illuminate\Validation\ValidationException;

/** Mails of invoices are not kept longer than the invoices of the country (S-1845). */
final class CheckMailMonths
{
    public function __construct(private readonly InvoiceMails $mails) {}

    public function handle(SettingsSaving $saving): void
    {
        $months = $saving->component === 'invoices' ? $saving->values['mail_months'] ?? null : null;
        if (is_int($months) && $months > $this->mails->most()) {
            throw ValidationException::withMessages(['mail_months' => __('invoices:settings.mail_months_most', ['months' => $this->mails->most()])]);
        }
    }
}
