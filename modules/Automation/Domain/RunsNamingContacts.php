<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Automation\Domain;

use App\Privacy\ContactMentions;
use App\Privacy\MentionsContacts;

/** What rules heard and wrote about a contact of a client (S-1783), such as who accepted a quote. */
final readonly class RunsNamingContacts implements MentionsContacts
{
    public function __construct(private ContactMentions $mentions) {}

    public function area(): string
    {
        return 'automation';
    }

    public function label(): string
    {
        return __('automation:title');
    }

    /** Times and kinds only: the texts tell of others too. */
    public function export(string $email): array
    {
        $person = $this->mentions->of($email);

        return [
            'events' => array_values(Mentioned::events($person)->map(fn (Heard $h): array => ['at' => $h->occurred_at->toIso8601ZuluString(), 'what' => $h->trigger])->all()),
            'runs' => array_values(Mentioned::runs($person)->map(fn (Run $r): array => ['at' => $r->created_at->toIso8601ZuluString()])->all()),
        ];
    }

    public function forget(string $email): void
    {
        Mentioned::forget($this->mentions->of($email), $this->mentions->former());
    }
}
