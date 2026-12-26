<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Authorization;

use App\Models\User;
use App\Support\Lists;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Decisions a deputy makes for who is away (S-1844): what that person may decide on, never more, never what is
 * the deputy's own, and only for the two rights below. The right is asked for on each use, so it ends with the absence.
 */
final class OnBehalf
{
    public const array RIGHTS = ['timesheets.approve', 'expenses.approve'];

    public function __construct(private readonly StandIns $standIns, private readonly Permissions $permissions) {}

    /** @return list<StandIn> of whom a right is held anywhere, today */
    public function people(User $deputy, string $right): array
    {
        // Who looks as somebody else sees what their role shows.
        if (! in_array($right, self::RIGHTS, true) || $this->permissions->looksAs($deputy)) {
            return [];
        }

        return array_values(array_filter($this->standIns->of($deputy), fn (StandIn $s): bool => in_array($right, $this->permissions->anywhere($s->person), true)));
    }

    /** Whether the user decides at all: by an own right anywhere, or for somebody else. */
    public function decides(User $user, string $right): bool
    {
        return in_array($right, $this->permissions->anywhere($user), true) || $this->people($user, $right) !== [];
    }

    /** @return list<string> rights the user has only for somebody else; for the menu */
    public function lent(User $user): array
    {
        return array_values(array_filter(self::RIGHTS, fn (string $right): bool => $this->people($user, $right) !== []));
    }

    /**
     * What the user may decide on, with what they may for others.
     *
     * @template T of Model
     *
     * @param  Builder<T>  $all  the same records without a limit to what somebody may decide on
     * @param  Closure(User): Builder<T>  $may  what a person may decide on by the own right
     * @return Builder<T>
     */
    public function query(User $user, string $right, Builder $all, Closure $may): Builder
    {
        $others = $this->people($user, $right);
        if ($others === []) {
            return $may($user);
        }

        return $all->where(function (Builder $any) use ($user, $others, $may): void {
            $any->whereIn('id', $may($user)->select('id'));
            foreach ($others as $other) {
                $any->orWhereIn('id', $may($other->person)->where('user_id', '!=', $user->id)->select('id'));
            }
        });
    }

    /**
     * For whom the user decides on each of the records; what they may decide on by the own right is left out.
     *
     * @template T of Model
     *
     * @param  list<string>  $ids
     * @param  Closure(User): Builder<T>  $may
     * @return array<string, User> by record
     */
    public function of(User $user, string $right, array $ids, Closure $may): array
    {
        $others = $this->people($user, $right);
        if ($others === [] || $ids === []) {
            return [];
        }
        $left = array_diff($ids, Lists::strings($may($user)->whereIn('id', $ids)->pluck('id')));
        $for = [];
        foreach ($others as $other) {
            $found = Lists::strings($may($other->person)->where('user_id', '!=', $user->id)->whereIn('id', $left)->pluck('id'));
            $for += array_fill_keys($found, $other->person);
            $left = array_diff($left, $found);
        }

        return $for;
    }
}
