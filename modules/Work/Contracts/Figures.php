<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work\Contracts;

use Carbon\CarbonImmutable;

/**
 * How much work there is and how much of it is done, counted in one place for all (ADR-0014). Epics and sub-tasks do
 * not count, as in a sprint. The answers are by project, because not everybody may open each of them. Points are
 * whole tenths, time is whole minutes and sizes are counted by size: no float, and no measure is turned into another.
 * "first" and "last" are the first and the last day among the starts and due days of the tasks.
 *
 * @phpstan-type Sum array{count: int, tenths: int, minutes: int, sizes: array<string, int>, with_points: int, with_minutes: int}
 * @phpstan-type Figure array{all: Sum, done: Sum, first: string|null, last: string|null}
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

    /**
     * What of the work of a release was finished since then, wherever it was at that time.
     *
     * @return array<string, Figure> by project
     */
    public function finished(string $releaseId, CarbonImmutable $since): array;

    /**
     * A release day by day, rebuilt backwards from the history of the tasks: who was in it at the end of each day, with
     * the estimate and the state of that moment. A day ends as in the time zone of $until. At most 400 days.
     *
     * @param  string  $from  first day (Y-m-d)
     * @return array<string, array<string, Figure>>|null day => project => figure, the oldest first; null when so much was in it that it is not rebuilt
     */
    public function days(string $releaseId, CarbonImmutable $until, string $from): ?array;

    /**
     * What the last three closed sprints of each project reached, as it was kept when they were closed.
     *
     * @param  list<string>  $projectIds
     * @return array<string, list<array{days: int, tenths: int, count: int}>> project => length in days and what was done; a project without a closed sprint is missing
     */
    public function sprints(array $projectIds): array;
}
