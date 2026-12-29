<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work\Contracts;

/**
 * How much work there is and how much of it is done, counted in one place for all (ADR-0014). Epics and sub-tasks do
 * not count, as in a sprint. The answers are by project, because not everybody may open each of them. Points are
 * whole tenths and time is whole minutes: no float, and no measure is turned into another.
 *
 * @phpstan-type Sum array{count: int, tenths: int, minutes: int, with_points: int, with_minutes: int}
 * @phpstan-type Figure array{all: Sum, done: Sum}
 */
interface Figures
{
    /**
     * @param  array<string, list<string>>  $sets  name => ids of tasks and epics; an epic stands for its tasks, and a task counts once in a set
     * @return array<string, array<string, Figure>> name => project => figure
     */
    public function of(array $sets): array;

    /**
     * Releases with the tasks that are in them now. A task without a release of its own counts with that of its epic.
     *
     * @param  list<string>  $releaseIds
     * @return array<string, array<string, Figure>> release => project => figure
     */
    public function releases(array $releaseIds): array;
}
