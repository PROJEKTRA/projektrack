<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Automation\Domain;

use App\Models\User;
use App\Modules\TenantModules;
use App\Privacy\Mentions;
use App\Privacy\PersonalRecords;

/** Rules a person owns (S-1765, S-1766). A rule of somebody who left does not run; it stays for the next owner. */
final class PersonalRules implements PersonalRecords
{
    public function __construct(private readonly TenantModules $modules) {}

    public function area(): string
    {
        return 'automation';
    }

    public function export(User $person): array
    {
        return ['rules' => array_values(Rule::query()->where('owner_id', $person->id)->orderBy('id')->get()->map(fn (Rule $r): array => ['name' => $r->name, 'on' => $r->trigger, 'switched_on' => $r->enabled, 'created' => $r->created_at?->toIso8601ZuluString()])->all())];
    }

    /** A run that waits goes on with what it knew when it began, the name included. With the module off it never goes on. */
    public function open(User $person): array
    {
        $count = Run::query()->whereNull('finished_at')->lazyById(200)->filter(fn (Run $r): bool => self::names($r, $person))->count();

        return $count === 0 ? [] : [['text' => __('automation:privacy.open', ['count' => $count]), 'waits' => $this->modules->isEnabled('automation')]];
    }

    /** What the runs of the last weeks did was written down with names, and so was what happened. */
    public function forget(User $person, string $former): void
    {
        // Kept only to try rules on: without the name it would be of no use.
        Heard::query()->lazyById(200)->filter(fn (Heard $h): bool => Mentions::in($h->happened, $person))->each(fn (Heard $h) => $h->delete());
        Run::query()->lazyById(200)
            ->filter(fn (Run $r): bool => self::names($r, $person))
            ->each(fn (Run $r) => $r->update([
                ...($r->finished_at === null ? ['status' => 'stopped', 'state' => null, 'wake' => null, 'resume_at' => null, 'finished_at' => now()] : []),
                'item' => $r->item === null ? null : Mentions::replace($r->item, $person, $former),
                'log' => array_map(fn (array $entry): array => [...$entry, 'what' => Mentions::replace($entry['what'], $person, $former)], $r->log),
            ]));
    }

    private static function names(Run $run, User $person): bool
    {
        return Mentions::in(self::text($run->state).' '.self::text($run->log).' '.$run->item, $person);
    }

    /** @param  array<array-key, mixed>|null  $value */
    private static function text(?array $value): string
    {
        return json_encode($value ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
