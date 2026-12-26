<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Domain;

use App\Settings\CountryChanging;
use Illuminate\Validation\ValidationException;

/** Before the company moves to another country (S-1829): a category with a tax class that country does not know gets another one first. */
final class CheckCountry
{
    public function __construct(private readonly Categories $categories) {}

    public function handle(CountryChanging $changing): void
    {
        $unknown = array_filter($this->categories->all(), fn (array $c): bool => ! in_array($c['rate_class'], Categories::classes($changing->country), true));
        if ($unknown !== []) {
            throw ValidationException::withMessages(['country' => __('projects:categories.country', ['names' => implode(', ', array_map(fn (array $c): string => (string) $this->categories->name($c['key']), $unknown))])]);
        }
    }
}
