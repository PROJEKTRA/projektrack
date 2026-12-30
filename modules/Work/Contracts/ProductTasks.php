<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work\Contracts;

use App\Models\User;

/**
 * Tasks for the module with products (ADR-0014). Every method asks for the rights of the person itself, except where
 * it says otherwise; a task the person may not open is treated as one that is not there.
 *
 * @phpstan-type Row array{id: string, key: string, title: string, project_id: string, project: string, type: string, level: int, parent_id: string|null, release_id: string|null, status_name: string, category: string, assignee: string|null, points: string|null, size: string|null, minutes: int|null, due_date: string|null}
 */
interface ProductTasks
{
    /** @return list<string>|null projects whose tasks the person may open; null for all */
    public function projectIds(User $user): ?array;

    /**
     * @param  list<string>  $ids
     * @return array<string, Row> by id, in the given order, only those the person may open
     */
    public function rows(array $ids, User $user): array;

    /**
     * The tasks of epics, for counting and comparing; it says nothing about them and asks for no right.
     *
     * @param  list<string>  $epicIds
     * @return array<string, string> task => epic
     */
    public function under(array $epicIds): array;

    /** The epic of a task now; asks for no right. */
    public function parent(string $id): ?string;

    /**
     * Tasks and epics of some projects by key or by words of the title, open ones first.
     *
     * @param  list<string>  $projectIds
     * @return list<Row>
     */
    public function search(array $projectIds, string $text, User $user, int $most = 20): array;

    /**
     * The open tasks of projects, each project in its own order; it says nothing about them and asks for no right.
     *
     * @param  list<string>  $projectIds
     * @return list<array{id: string, project_id: string}>
     */
    public function open(array $projectIds): array;

    /** @return array{description: bool, checklist: bool} what a task has; asks for no right */
    public function described(string $id): array;

    /** Whether the person may order the tasks of a project. */
    public function mayOrder(User $user, string $projectId): bool;

    /**
     * Gives the open tasks of a project the order of this list; those that are not in it come after them. Done tasks
     * and tasks of other levels keep their place.
     *
     * @param  list<string>  $ids
     * @return list<string> the order before
     */
    public function reorder(string $projectId, array $ids, User $actor): array;

    /**
     * The tasks and epics that are in a release themselves, and the tasks that are in it through their epic. At most
     * 500 rows; "total" says how many there are.
     *
     * @return array{rows: list<Row>, total: int}
     */
    public function inRelease(string $releaseId, User $user): array;

    /** @return list<array{id: string, name: string, level: int}> what a new task of the project can be: epics (1) and tasks (0) */
    public function types(string $projectId): array;

    /** Makes a task or an epic; for a person who may do so in the project ({@see TaskChoices::projects()}). */
    public function create(string $projectId, string $typeId, string $title, ?string $description, User $actor): string;

    /**
     * The finished tasks of a release the person may open, for its notes.
     *
     * @return list<array{id: string, title: string, kind: string|null, labels: list<string>}> kind is story, task or bug; null for a type of the company
     */
    public function finished(string $releaseId, User $user): array;

    /**
     * Puts tasks into a release or, with null, out of the one they are in. Needs the right to change each task.
     *
     * @param  list<string>  $ids
     */
    public function release(array $ids, ?string $releaseId, User $actor): void;

    /**
     * What is open in a release goes to another one, or with null to the backlog; what is done stays. For who may
     * decide about the release: the rights for single tasks are not asked.
     *
     * @return list<string> the tasks and epics that went
     */
    public function moveOpen(string $releaseId, ?string $to, User $actor): array;

    /**
     * Brings tasks back into a release that left it for another one, or for none; who has gone on since stays.
     *
     * @param  list<string>  $ids
     */
    public function bringBack(array $ids, ?string $from, string $releaseId, User $actor): void;

    /**
     * @param  list<string>  $releaseIds
     * @param  list<string>  $projectIds
     * @return array<string, int> project => how many of its tasks and epics are in one of the releases themselves
     */
    public function releasedFrom(array $releaseIds, array $projectIds): array;
}
