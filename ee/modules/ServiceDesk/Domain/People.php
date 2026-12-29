<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use App\Models\User;

/** Names of accounts, read when they are shown: whoever is made anonymous is so here too. */
final class People
{
    /**
     * @param  array<array-key, mixed>  $ids
     * @return array<string, string>
     */
    public static function names(array $ids): array
    {
        /** @var array<string, string> $names */
        $names = User::query()->whereIn('id', array_values(array_unique(array_filter($ids, is_string(...)))))->pluck('name', 'id')->all();

        return $names;
    }
}
