<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Quotes\Domain;

use App\Documents\Numbers;
use App\Settings\Settings;
use App\Settings\SettingsSaving;
use App\Tenancy\TenantContext;
use Illuminate\Validation\ValidationException;

/**
 * The first number of a year is fixed once a quote of that year has one (S-1711).
 */
final class CheckNumbering
{
    public function __construct(private readonly Settings $settings, private readonly Numbers $numbers, private readonly TenantContext $tenant) {}

    public function handle(SettingsSaving $saving): void
    {
        if ($saving->component !== 'quotes') {
            return;
        }
        $start = $saving->values['number_start'] ?? null;
        $year = is_int($saving->values['number_start_year'] ?? null) ? $saving->values['number_start_year'] : null;
        $refusal = $this->numbers->startRefusal('quote', $start, $year, $start !== $this->settings->get('quotes.number_start'), $year !== $this->settings->get('quotes.number_start_year'), $this->tenant->current()->timezone);

        if ($refusal === 'taken') {
            throw ValidationException::withMessages(['number_start' => __('quotes:errors.number_start_taken', ['year' => $year])]);
        }
        if ($refusal === 'issued') {
            throw ValidationException::withMessages(['number_start' => __('quotes:errors.number_start_issued')]);
        }
        if ($refusal === 'year') {
            throw ValidationException::withMessages(['number_start_year' => __('quotes:errors.number_start_year')]);
        }
    }
}
