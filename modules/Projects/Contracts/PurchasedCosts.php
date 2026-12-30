<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Contracts;

/**
 * What was bought for a project, answered by the module of incoming invoices
 * (PRD-INV-14). Without it nothing was bought.
 */
interface PurchasedCosts
{
    /**
     * @param  string|list<string>  $projectIds  one project or several
     * @param  string|null  $from  first and last day of issue (Y-m-d), both included; null for all
     * @return array<string, int> work package id => minor units in the currency given; a credit note lowers it
     */
    public function byWorkPackage(string|array $projectIds, string $currency, ?string $from = null, ?string $to = null): array;

    /** Whether anything was ever bought for the project, also while the module is off. */
    public function exist(string $projectId): bool;
}
