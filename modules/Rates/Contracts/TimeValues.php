<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Rates\Contracts;

use App\Models\User;
use Illuminate\Database\Query\Builder;

/**
 * Frozen values of approved time, for service reports and invoices.
 */
interface TimeValues
{
    /**
     * Value approved time without a value, by the rates of its days.
     *
     * @param  list<array{id: string, user_id: string, work_package_id: string, project_id: string, date: string, billable_minutes: int, minutes: int, corrects: string|null, contract_id?: string|null, job_role_id?: string|null}>  $rows  with the contract the time was booked on (P-4)
     */
    public function valueMissing(array $rows, User $actor): int;

    /**
     * @param  list<string>  $entryIds
     * @return array<string, array{rate: string, currency: string, minutes: int, amount_minor: int, source: string, surcharges?: list<array{rule: string, kind: string, mode: string, value: string, currency: string|null}>}> entry id => value; entries without a rate are missing
     */
    public function of(array $entryIds): array;

    /**
     * Surcharges of a value as a customer reads them, for example "Sunday +50 %" (PRD-RATE-05).
     *
     * @param  list<array{rule: string, kind: string, mode: string, value: string, currency: string|null}>  $surcharges
     */
    public function surchargeLabel(array $surcharges, string $locale): string;

    /**
     * Entries that valueMissing() of this instance left without a value because it was too large.
     *
     * @return list<string>
     */
    public function tooLarge(): array;

    /**
     * The job role each person held on each day, as rates find it.
     *
     * @param  list<array{user_id: string, date: string}>  $days
     * @return array<string, array<string, string>> user id => date => job role name; days without a job role are missing
     */
    public function jobRoles(array $days): array;

    /**
     * Frozen values of one kind ("sales" or "cost") in one currency, as a
     * query for other modules to join and sum in the database: columns
     * time_entry_id, amount_minor, rate and minutes_valued (to round once per
     * rate as an invoice line does), at most one row per entry, of the
     * current tenant.
     */
    public function amounts(string $kind, string $currency): Builder;
}
