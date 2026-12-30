<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Contracts;

use App\Models\User;
use Modules\Projects\Domain\Project;

/** What projects will cost in the end when they go on like this (S-1918), for the light of a project (S-1921). */
interface CompletionCost
{
    /** Whether the company has it at all. */
    public function available(): bool;

    /** Whether the person may read it, in a project or in the whole company, a token with its scope. The right to cost comes on top. */
    public function seenBy(User $user, ?Project $project): bool;

    /**
     * Of every project, whoever asks: only a light may be told from it, never the amounts.
     *
     * @param  list<string>  $projectIds
     * @return array<string, array{planned_minor: int, at_completion_minor: int|null}> by project; one without a planned cost, or where nothing was spent yet, is left out, null where a part is not known
     */
    public function of(array $projectIds): array;
}
