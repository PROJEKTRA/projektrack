<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work\Contracts;

use App\Models\User;

/**
 * Where a person may make a task, and which task they may give to whom, for a
 * module that proposes it (S-1723). It only reads: the action itself goes
 * through the routes of the tasks, which check again.
 */
interface TaskChoices
{
    /** @return list<array{id: string, name: string, number: string}> active projects the person may create tasks in, by name */
    public function projects(User $user): array;

    /** The type a plain new task of the project gets; null when it offers none. */
    public function type(string $projectId): ?string;

    /**
     * Tasks of active projects the person sees, by key such as "PORT-12" or by words of the title, at most ten.
     *
     * @return list<array{id: string, key: string, title: string, people: array<string, string>, others: bool}> people: id => name the person may give it to; others: may give it to other people
     */
    public function find(User $user, string $text): array;
}
