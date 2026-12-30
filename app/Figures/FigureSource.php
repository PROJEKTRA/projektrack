<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Figures;

use App\Models\User;

/**
 * What a module knows about its figures. The list splits months and adds up; a source gets all stretches of days at once, so that it reads only once what is the same in each.
 *
 * @phpstan-type FigureRow array{figure: string, of: array<string, array{id: string, name: string}>, currency: string|null, value: int|null, missing: int, left_out?: true}
 */
interface FigureSource
{
    /**
     * Values as fine as the source has them: "of" names the project, its customer and, when asked by person, the
     * person. "value" is null where it is not known, "missing" counts the entries that lack something.
     *
     * Only what the user may see. Of a project the user knows but whose figure the user may not see there is a row with
     * "left_out" and no value, so that a sum over projects can say how many are not in it.
     *
     * @param  list<string>  $keys  figures of this source
     * @param  bool  $people  whether it is asked by person
     * @param  non-empty-list<array{0: string, 1: string}>  $periods  first and last day of each (Y-m-d), both included
     * @return list<list<FigureRow>> for each period, in the same order
     */
    public function rows(array $keys, bool $people, array $periods, User $user): array;
}
