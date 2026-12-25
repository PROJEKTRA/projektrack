<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Samples;

use App\Models\User;

/**
 * The samples of a module (S-1798). Each module makes and removes its own and knows no table of another
 * one; what it needs of the others are their ids. Sources run in the order of place(), removing backwards.
 *
 * No sample may hold hours, amounts, documents or people, and making one tells nobody.
 */
interface SampleSource
{
    public const string TAG = 'samples';

    public function module(): string;

    public function place(): int;

    /** Who makes such a record otherwise: samples give nobody more than that. */
    public function right(): string;

    /** @return list<string> tables whose rows are samples; the first one has the names people see */
    public function tables(): array;

    /** @return list<string> tables that only describe these records and go with them, whoever wrote the rows */
    public function parts(): array;

    /**
     * @param  array<string, list<string>>  $ids  what the sources before made, by table
     * @return array<string, array<string, string|null>> by table and id, with a name where another one makes it the company's own
     */
    public function make(array $ids, User $actor, string $locale): array;

    /**
     * @param  array<string, list<string>>  $ids  by table
     * @return array<string, string> the names they have now, of every record that was given one
     */
    public function names(array $ids): array;

    /** @param array<string, list<string>> $ids by table, of all sources */
    public function remove(array $ids, User $actor): void;
}
