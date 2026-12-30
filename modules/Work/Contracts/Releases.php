<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work\Contracts;

/**
 * Releases tasks can be put into, and the larger plan a task belongs to. A module with products answers; without one no task shows a release (ADR-0014).
 */
interface Releases
{
    /** Whether the person at work sees releases at all. */
    public function shown(): bool;

    /** @return list<array{id: string, name: string}> open releases a task of the project can go to */
    public function choices(string $projectId): array;

    /** Whether the product of the project counts in sizes, so that its tasks are asked for one (S-1939). */
    public function sized(string $projectId): bool;

    /**
     * @param  list<string>  $ids
     * @return array<string, string> id => name
     */
    public function names(array $ids): array;

    /**
     * The initiative that holds one of the tasks, for the page of a task and its epic; null when there is none to see.
     *
     * @param  list<string>  $issueIds
     * @return array{id: string, name: string, href: string}|null
     */
    public function initiative(array $issueIds): ?array;

    /**
     * The idea a task or an epic was made of; null when there is none to see. Customers are a number, never a name.
     *
     * @return array{name: string, votes: int, customers: int, href: string}|null
     */
    public function idea(string $issueId): ?array;

    /**
     * Where the open tasks of a project can take over the order of a product; null when there is none to see.
     *
     * @return array{name: string, href: string}|null
     */
    public function order(string $projectId): ?array;

    /** Why a task of the project cannot go to the release, in the language of the person; null when it can. */
    public function problem(string $releaseId, string $projectId): ?string;
}
