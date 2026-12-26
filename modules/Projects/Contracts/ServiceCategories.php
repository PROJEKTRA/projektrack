<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Contracts;

/** The kinds of service work packages can have (S-1829), named by their key. */
interface ServiceCategories
{
    /** The name in a language, that of the reader by default; null for a key nobody knows. */
    public function name(string $key, ?string $locale = null): ?string;

    /** The tax class of the category; "standard" without one. */
    public function rateClass(?string $key): string;
}
