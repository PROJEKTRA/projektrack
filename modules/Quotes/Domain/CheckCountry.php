<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Quotes\Domain;

use App\Domain\Tax\TaxEngine;
use App\Settings\CountryChanging;
use Illuminate\Validation\ValidationException;

/** Before the company moves to another country (S-1787): draft quotes with a tax class that country does not know are changed first. */
final class CheckCountry
{
    public function handle(CountryChanging $changing): void
    {
        $unknown = QuoteLine::query()->whereNotIn('rate_class', TaxEngine::rateClasses($changing->country))->whereIn('quote_version_id', QuoteVersion::query()->where('status', 'draft')->select('id'))->orderBy('id')->limit(5)->get()
            ->map(fn (QuoteLine $line): string => mb_strimwidth($line->description, 0, 60, '…'))->unique();
        if ($unknown->isNotEmpty()) {
            throw ValidationException::withMessages(['country' => __('invoices:errors.country_classes', ['names' => $unknown->implode(', ')])]);
        }
    }
}
