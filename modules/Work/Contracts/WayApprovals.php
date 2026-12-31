<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work\Contracts;

use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Who asks for the approval that a way of a workflow needs (S-1915). Given, the task moves by Tasks::approved(); nothing
 * else opens the way.
 *
 * @phpstan-type AskedWay array{task: string, project: string, workflow: string, key: string, name: string, from: string, to: string}
 */
interface WayApprovals
{
    /** Whether somebody can be asked here at all. */
    public function offered(): bool;

    /**
     * Whom to ask is set up in the module that asks.
     *
     * @param  AskedWay  $way
     *
     * @throws ValidationException when nobody can be asked, or somebody is asked already
     */
    public function ask(array $way, User $by): void;
}
