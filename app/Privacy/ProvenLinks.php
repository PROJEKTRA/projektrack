<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Privacy;

/** Beside ContactRecords: links whose address is proof, because of what happened or may still happen through them (S-1783). */
interface ProvenLinks
{
    /**
     * @param  list<string>  $linkIds
     * @return list<string> those of its own that keep their address
     */
    public function proven(array $linkIds): array;
}
