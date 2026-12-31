<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Update;

use HashContext;

/** Counts and hashes rows one by one, for Kept (S-1878). */
final class Tally
{
    private int $count = 0;

    private readonly HashContext $hash;

    public function __construct()
    {
        $this->hash = hash_init('sha256');
    }

    /** @param iterable<object> $rows in a fixed order */
    public static function of(iterable $rows): string
    {
        $tally = new self;
        foreach ($rows as $row) {
            $tally->add($row);
        }

        return $tally->say();
    }

    public function add(object $row): void
    {
        $this->count++;
        hash_update($this->hash, json_encode($row, JSON_THROW_ON_ERROR)."\n");
    }

    public function say(): string
    {
        return $this->count.' / '.substr(hash_final($this->hash), 0, 16);
    }
}
