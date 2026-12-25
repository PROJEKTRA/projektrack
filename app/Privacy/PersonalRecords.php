<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Privacy;

use App\Models\User;

/**
 * What one area holds about a person (S-1765, S-1766). Each module speaks for its own
 * tables, also while it is switched off. Tagged with self::TAG.
 */
interface PersonalRecords
{
    public const string TAG = 'privacy.records';

    /** Name of the file in the export. */
    public function area(): string;

    /**
     * Everything about the person, readable without this software: no ids, no secrets and no
     * names of other people.
     *
     * @return array<string, list<array<string, mixed>>> by kind of record
     */
    public function export(User $person): array;

    /** @return list<string> what has to be finished before the person can be made anonymous, as sentences */
    public function open(User $person): array;

    /** Delete what only served the person, and empty texts about them. Runs inside a transaction. */
    public function forget(User $person): void;
}
