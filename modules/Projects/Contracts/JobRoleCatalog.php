<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Contracts;

/**
 * The work roles a package can be assigned to and the ones a person holds in a project (S-1710). The rates module
 * answers; where it is off nothing is offered and nothing narrows booking.
 */
interface JobRoleCatalog
{
    public function enabled(): bool;

    /** @return list<array{id: string, name: string}> by name */
    public function options(): array;

    /**
     * @param  list<string>  $ids
     * @return array<string, string> id => name, also of roles that are no longer offered
     */
    public function names(array $ids): array;

    /** @return list<string> role ids the person holds in the project now */
    public function held(string $userId, string $projectId): array;

    /**
     * @param  list<string>  $projectIds
     * @return list<string> people who hold the role in one of these projects now (S-1925)
     */
    public function holders(string $roleId, array $projectIds): array;

    /**
     * Holds these roles until the end of the transaction, so none is deleted while it is being named (S-1746).
     *
     * @param  list<string>  $roleIds
     * @return list<string> those that exist
     */
    public function hold(array $roleIds): array;
}
