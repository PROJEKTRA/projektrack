<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Contracts;

/**
 * What other modules may ask about projects of the current tenant.
 *
 * @phpstan-type Bookable array{id: string, code: string, name: string, billable: bool, project_id: string, project: string, company_id: string, category: string|null}
 */
interface ProjectDirectory
{
    /** @return list<Bookable> open work packages in active projects the user is a member of */
    public function bookable(string $userId, string $onDate): array;

    /** @return list<Bookable> what can be booked on any day of these, each package once */
    public function bookableBetween(string $userId, string $from, string $to): array;

    /** Whether the user may book on this work package on that day. */
    public function mayBook(string $userId, string $workPackageId, string $onDate): bool;

    /** @return list<string> the work roles a package is assigned to; empty means it is open to everybody who may book (S-1710) */
    public function packageRoles(string $workPackageId): array;

    /**
     * Any work package, open or not, for display.
     *
     * @param  list<string>  $ids
     * @return array<string, Bookable>
     */
    public function workPackages(array $ids): array;

    /**
     * @param  list<string>  $ids
     * @return array<string, array{id: string, name: string, number: string, company_id: string, currency: string, billing_model: string}>
     */
    public function projects(array $ids): array;

    /** @return list<array{id: string, name: string, number: string, company_id: string, currency: string, billing_model: string}> active projects by name */
    public function active(): array;

    /** @return list<array{id: string, name: string, number: string, company_id: string, currency: string, billing_model: string}> every project, also closed ones, by name */
    public function all(): array;

    /** The contract of a work package, if any. */
    public function contractOf(string $workPackageId): ?string;

    /** @return array{id: string, number: string, project_id: string, budget_minutes: int|null}|null */
    public function contract(string $id): ?array;

    /** @return list<string> ids of the contracts of a project with an agreed price: their hours are not billed one by one */
    public function agreedContracts(string $projectId): array;

    /**
     * Retainer and maintenance contracts, for their monthly invoice (S-1722): with ids those contracts
     * whatever their status, without them every active one, by number.
     *
     * @param  list<string>|null  $ids
     * @return array<string, array{id: string, number: string, company_id: string, active: bool, start_date: string|null, end_date: string|null}> by id
     */
    public function retainers(?array $ids = null): array;

    /**
     * Contracts of every type, by number: with ids those, whatever their status (S-1899).
     *
     * @param  list<string>|null  $ids
     * @return array<string, array{id: string, number: string, company_id: string, active: bool, start_date: string|null, end_date: string|null}> by id
     */
    public function contracts(?array $ids = null): array;

    /**
     * What a service report of a project can be made for (S-0953): its work packages
     * in the order of the tree, its contracts and everyone who was ever a member.
     *
     * @param  list<string>  $projectIds
     * @return array<string, array{packages: list<array{id: string, code: string, name: string}>, contracts: list<array{id: string, number: string}>, members: list<string>}> by project
     */
    public function outline(array $projectIds): array;

    /** @return list<string> the work package and every package below it */
    public function packageTree(string $workPackageId): array;

    /**
     * The rounding and the minimum for time of a project booked on a contract (P-4, FIN-12 of 0.11) or on
     * none: each from the contract, else its client, else the company (S-1836).
     *
     * @param  list<array{project: string, contract: string|null}>  $of
     * @return list<array{rounding: int, minimum: int}> minutes, in the same order
     */
    public function roundings(array $of): array;

    /**
     * Lock the project row until the transaction ends, so work of other modules
     * on the same project waits (for example a service report and a correction
     * of its time). Call it inside a transaction.
     */
    public function lockForUpdate(string $projectId): void;
}
