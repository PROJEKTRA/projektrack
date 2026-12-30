<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Automation\Domain;

use App\Models\User;
use App\Privacy\Mentions;
use Illuminate\Support\LazyCollection;

/** What happened and what rules did about a person: somebody with an account, or the address and the names of a contact. */
final class Mentioned
{
    /**
     * @param  User|list<string>  $person
     * @return LazyCollection<int, Heard>
     */
    public static function events(User|array $person): LazyCollection
    {
        return Heard::query()->lazyById(200)->filter(fn (Heard $h): bool => Mentions::in($h->happened, $person));
    }

    /**
     * @param  User|list<string>  $person
     * @return LazyCollection<int, Run>
     */
    public static function runs(User|array $person): LazyCollection
    {
        return Run::query()->lazyById(200)->filter(fn (Run $r): bool => self::names($r, $person));
    }

    /** @param User|list<string> $person */
    public static function names(Run $run, User|array $person): bool
    {
        return Mentions::in(self::text($run->state).' '.self::text($run->log).' '.$run->item, $person);
    }

    /**
     * What the runs of the last weeks did was written down with names, and so was what happened.
     *
     * @param  User|list<string>  $person
     */
    public static function forget(User|array $person, string $former): void
    {
        // Kept only to try rules on: without the name it would be of no use.
        self::events($person)->each(fn (Heard $h) => $h->delete());
        self::runs($person)->each(fn (Run $r) => $r->update([
            ...($r->finished_at === null ? ['status' => 'stopped', 'state' => null, 'wake' => null, 'resume_at' => null, 'finished_at' => now()] : []),
            'item' => $r->item === null ? null : mb_substr(Mentions::replace($r->item, $person, $former), 0, 300),
            'log' => array_map(fn (array $entry): array => [...$entry, 'what' => Mentions::replace($entry['what'], $person, $former)], $r->log),
        ]));
    }

    /** @param  array<array-key, mixed>|null  $value */
    private static function text(?array $value): string
    {
        return json_encode($value ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
