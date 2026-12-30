<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Contracts;

use App\Models\User;

/**
 * Sales value and cost of approved time, answered by the rates module
 * (S-0942, S-0944). Without it nobody sees values.
 */
interface WorkValues
{
    /** @return array{sales: bool, cost: bool} which values the user may see in the project */
    public function sees(User $user, string $projectId): array;

    /**
     * Frozen values in the currency given, per work package: the valued
     * minutes summed by the database per rate, each sum rounded once as an
     * invoice line from time is. Entries without a value in that currency are
     * counted, never guessed: without_sales only for entries with billable
     * minutes. Under contracts the same for the time booked on each contract
     * (P-4): each value per package and rate split over the contracts, so the
     * parts add up to it (FIN-11 of 0.11).
     *
     * @param  string|list<string>  $projectIds  one project or several
     * @param  string|null  $from  first and last day of work (Y-m-d), both included; null for all
     * @return array<string, array{sales_minor: int, cost_minor: int, without_sales: int, without_cost: int, contracts: array<string, array{sales_minor: int, cost_minor: int, without_sales: int, without_cost: int}>}> work package id => sums
     */
    public function byWorkPackage(string|array $projectIds, string $currency, ?string $from = null, ?string $to = null): array;

    /**
     * First and last day (Y-m-d) of the approved time of a project, and of what of it has no value or no cost in the
     * currency: where to look for it (S-2045).
     *
     * @return array{all: array{0: string, 1: string}|null, sales: array{0: string, 1: string}|null, cost: array{0: string, 1: string}|null}
     */
    public function days(string $projectId, string $currency): array;
}
