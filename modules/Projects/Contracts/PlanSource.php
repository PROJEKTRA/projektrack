<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Contracts;

use App\Models\User;

/**
 * What another module puts into the plan of a project (PRD-GANTT-01), for
 * example its tasks. A key is "type:id"; "parent" is the key of the item above.
 *
 * @phpstan-type Piece array{key: string, type: string, id: string, parent: string|null, code: string, name: string, start: string|null, end: string|null, done: bool, people: list<string>, href: string|null, editable: bool}
 */
interface PlanSource
{
    /** @return list<Piece> in their order, only what the person may see */
    public function pieces(string $projectId, User $user): array;

    /** New days for one of them. Checks the permission itself. */
    public function plan(string $id, ?string $start, ?string $end, User $user): void;
}
