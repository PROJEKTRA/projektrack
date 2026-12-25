<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Samples;

use RuntimeException;

/** Something of the company hangs on a sample, so none is removed (S-1798). */
final class SamplesInUse extends RuntimeException
{
    /**
     * @param  list<string>  $renamed  names people gave to samples
     * @param  array<string, int>  $areas  records by area of the data (DataAreas)
     */
    public function __construct(public readonly array $renamed, public readonly array $areas)
    {
        parent::__construct('Samples are in use.');
    }
}
