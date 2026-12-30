<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work\Contracts;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/**
 * Tasks for a module that keeps a record of its own beside them (ADR-0012), such as the requests of customers.
 * What a person may see and do is asked with "sees" and "may"; the other methods do as they are told. That a
 * task moved or changed is told by the events "work.moved", "work.changed" and "work.commented"
 * (App\Automation\Happened), that it was deleted or came back by TaskGone.
 *
 * @phpstan-type Facts array{id: string, key: string, title: string, project_id: string, workflow_id: string, status: string, status_name: string, category: string, priority: string, assignee_id: string|null, assignee: string|null, work_package_id: string|null}
 * @phpstan-type NewTask array{title: string, issue_type_id: string|null, priority: string, work_package_id: string|null, fields: array<string, mixed>}
 */
interface Tasks
{
    public const array PRIORITIES = ['highest', 'high', 'normal', 'low', 'lowest'];

    /**
     * A new task at the start of its workflow. Without a type it gets the usual one of the project.
     *
     * @param  NewTask  $task  fields: values of own fields by their id; what the project does not ask for or take is left out, and nothing is required: staff add it
     * @return string its id
     *
     * @throws ValidationException when the project does not take it like this
     */
    public function create(string $projectId, array $task, User $author): string;

    /**
     * @param  list<string>  $ids
     * @return array<string, Facts> by id, without those that were deleted
     */
    public function facts(array $ids): array;

    /** @return list<string>|null projects in which the person sees the tasks; null for all of them */
    public function projectIds(User $user): ?array;

    /** Whether the person holds a right of Work in the project, for example "work.create". */
    public function may(User $user, string $permission, string $projectId): bool;

    /** Takes the way of the workflow to this status; false when there is none for the person now. */
    public function move(string $id, string $status, User $actor): bool;

    public function attach(string $id, UploadedFile $file, User $actor): void;

    /**
     * Takes back what the module once wrote for somebody whose words must go (S-1982): the title and own fields that
     * still stand as $author made them, their copies in the history, and notices that name the title. What a person changed since stays, and so do
     * comments, files, time and the texts of time that was handed in.
     *
     * @param  string  $written  the title as it was made
     * @param  string  $title  stands there from now on
     */
    public function forget(string $id, string $written, string $title, User $author): void;

    /** @return list<array{id: string, name: string}> types a request can become: no epics and nothing that needs a task above it */
    public function types(): array;

    /** @return list<array{id: string, name: string, kind: string, options: list<array{id: string, name: string}>}> own fields in use */
    public function fields(): array;

    /** @return list<array{id: string, name: string, statuses: list<array{key: string, name: string, category: string}>}> workflows of these types */
    public function workflows(): array;
}
