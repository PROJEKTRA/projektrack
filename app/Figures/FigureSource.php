<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Figures;

use App\Models\User;

/**
 * What a module knows about its figures. It answers for one stretch of days; the list splits months and adds up.
 *
 * @phpstan-type FigureRow array{figure: string, of: array<string, array{id: string, name: string}>, currency: string|null, value: int|null, missing: int}
 */
interface FigureSource
{
    /**
     * Values as fine as the source has them: "of" names the project, its customer and, when asked by person, the
     * person. "value" is null where it is not known, "missing" counts the entries that lack something.
     *
     * Only what the user may see: a row left out is not there, and nothing says so.
     *
     * @param  list<string>  $keys  figures of this source
     * @param  bool  $people  whether it is asked by person
     * @return list<FigureRow>
     */
    public function rows(array $keys, bool $people, string $from, string $to, User $user): array;
}
