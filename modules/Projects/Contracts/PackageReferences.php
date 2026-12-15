<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Contracts;

/**
 * Whether records of other modules point at work packages without a foreign key:
 * rate and surcharge rules, service reports (BL-102). Each such module tags its
 * answer with TAG; a paste is taken back only while none of them refers to it.
 */
interface PackageReferences
{
    public const string TAG = 'projects.package_references';

    /**
     * @param  list<string>  $packageIds
     * @return string|null what refers to one of them, "rates" or "reports"; null when nothing does
     */
    public function reason(array $packageIds): ?string;
}
