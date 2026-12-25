<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\SavedViews;

use App\Models\User;
use Illuminate\Support\Facades\Validator;

/**
 * A list whose address can be saved under a name (S-1808, S-1809), owned by a
 * module and registered with the tag below: the core never reads module tables.
 * Everything is asked again each time, for the person who looks.
 *
 * @phpstan-type Address array<string, string|array<string, string>>
 */
abstract class ListSource
{
    public const string TAG = 'saved_views.lists';

    /** Name of the list, such as "invoices". */
    abstract public function list(): string;

    /** Key of the module; the views are gone while it is switched off. */
    abstract public function module(): string;

    /** Token scope that reads the list over the API. */
    abstract public function scope(): string;

    /** Whether the person may open the list; $of is what it is a list of, "" for a list there is once. */
    abstract public function may(User $user, string $of): bool;

    /**
     * What of an address the list understands and the person may use now; the rest is left out.
     *
     * @param  array<array-key, mixed>  $given
     * @return Address
     */
    abstract public function fit(array $given, User $user, string $of): array;

    /** @param  Address  $address */
    abstract public function url(array $address, string $of): string;

    /**
     * How many entries the person sees; null for a list that does not go on the dashboard.
     *
     * @param  Address  $address
     */
    abstract public function count(array $address, User $user): ?int;

    /**
     * The parts that keep the rules of the list, each looked at alone.
     *
     * @param  array<array-key, mixed>  $given
     * @param  array<string, list<mixed>>  $rules
     * @return array<string, string>
     */
    protected static function keeping(array $given, array $rules): array
    {
        $kept = [];
        foreach ($rules as $name => $rule) {
            $value = $given[$name] ?? null;
            $value = is_string($value) ? trim($value) : '';
            if ($value !== '' && Validator::make([$name => $value], [$name => $rule])->passes()) {
                $kept[$name] = $value;
            }
        }

        return $kept;
    }
}
