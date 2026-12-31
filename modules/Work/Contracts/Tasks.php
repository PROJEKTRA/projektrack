<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work\Contracts;

use App\Models\User;
use Illuminate\Database\Query\Builder;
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

    /**
     * The ids of tasks for a query of the module that asks, such as whereIn('issue_id', ...). Whose projects it may
     * be is not asked here.
     *
     * @param  array{assignee?: string, priorities?: list<string>, text?: string}  $by  assignee: a person, or "none" for tasks nobody holds; text: in the title, the description or a comment
     */
    public function matching(array $by): Builder;

    /** What to order a query by: 1 for the highest priority, 5 for the lowest. The column of the query holds the id of the task. */
    public function rank(string $column): Builder;

    /** @return list<string>|null projects in which the person sees the tasks; null for all of them */
    public function projectIds(User $user): ?array;

    /** Whether the person holds a right of Work in the project, for example "work.create". */
    public function may(User $user, string $permission, string $projectId): bool;

    /** Takes the way of the workflow to this status; false when there is none for the person now. */
    public function move(string $id, string $status, User $actor): bool;

    /**
     * The way of the workflow that needed an approval, after the yes (S-1915): whoever calls it answers for that.
     *
     * @param  string  $workflow  the workflow in which it was asked for
     * @param  string  $from  the status in which it was asked for
     *
     * @throws ValidationException when the task has moved on, or the way is another one by now
     */
    public function approved(string $id, string $workflow, string $way, string $from, string $to, User $by): void;

    /**
     * Gives the task to the person, unless somebody holds it already.
     *
     * @param  User|null  $by  who gives it, when it is not the person
     * @return string|null who holds it instead; null when it is with the person now
     */
    public function take(string $id, User $user, ?User $by = null): ?string;

    /**
     * Gives the task to somebody of its project, or to nobody.
     *
     * @param  bool  $quiet  the person hears of it in another way
     *
     * @throws ValidationException when the person is not in the project
     */
    public function assign(string $id, ?string $userId, User $actor, bool $quiet = false): void;

    /** Sets the priority, one of PRIORITIES. Whoever calls this has asked for "work.edit". */
    public function prioritize(string $id, string $priority, User $actor): void;

    /** @return list<array{to: string, name: string}> the steps the person can take now that ask for nothing more */
    public function steps(string $id, User $user): array;

    /**
     * The time of a task with its parts, and what the person may choose when booking some. Without a task yet: nothing
     * booked, and the same choice as before a package is known.
     *
     * @return array{minutes: int, book: bool, today: string, roles: list<array{id: string, name: string}>}
     */
    public function time(?string $id, User $user): array;

    /**
     * Books minutes of the person on the task, under all rules of the timesheet.
     *
     * @throws ValidationException when the day, the package or the month takes no time
     */
    public function book(string $id, string $date, int $minutes, ?string $note, ?string $jobRoleId, User $user): void;

    public function attach(string $id, UploadedFile $file, User $actor): void;

    /**
     * Takes back what the module once wrote for somebody whose words must go (S-1982): the title and own fields that
     * still stand as $author made them, their copies in the history, and notices that name the title. What a person changed since stays, and so do
     * comments, files, time and the texts of time that was handed in.
     *
     * @param  string  $written  the title as it was made
     * @param  string  $title  stands there from now on
     * @param  string|null  $label  the name its booked time stands under (TimeLabels); in time that can still change it stays alone
     */
    public function forget(string $id, string $written, string $title, User $author, ?string $label = null): void;

    /** @return list<array{id: string, name: string}> types a request can become: no epics and nothing that needs a task above it */
    public function types(): array;

    /** @return list<array{id: string, name: string, kind: string, options: list<array{id: string, name: string}>}> own fields in use */
    public function fields(): array;

    /** @return list<array{id: string, name: string, statuses: list<array{key: string, name: string, category: string}>}> workflows of these types */
    public function workflows(): array;
}
