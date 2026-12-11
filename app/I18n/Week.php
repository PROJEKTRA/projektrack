<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\I18n;

use App\Settings\Settings;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;

/**
 * On which day the week of the company begins (PRD-US-01): as set in Admin >
 * Settings, else Sunday in the United States and Canada and Monday elsewhere.
 */
final class Week
{
    /** Days from the first day of the week to Monday: 0 or 1. */
    private static function offset(): int
    {
        $tenants = app(TenantContext::class);
        if (! $tenants->has()) {
            return 0;
        }
        $chosen = app(Settings::class)->get('core.week_start');

        return $chosen === 'sunday' || ($chosen !== 'monday' && in_array($tenants->current()->country_code, ['US', 'CA'], true)) ? 1 : 0;
    }

    public static function first(CarbonImmutable $day): CarbonImmutable
    {
        return $day->subDays(($day->dayOfWeekIso - 1 + self::offset()) % 7);
    }
}
