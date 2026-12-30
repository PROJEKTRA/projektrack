<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Notifications;

/** The operator went back to the version before: what a company entered since is gone, and which numbers it gave (S-1878). */
class UpdateTakenBack extends AppNotice
{
    /** More stand in the audit log only. */
    private const int NAMED = 30;

    /** @param list<string>|null $numbers null when they could not be read */
    public function __construct(private readonly string $from, private readonly string $since, private readonly ?array $numbers) {}

    public function type(): string
    {
        return 'core.update_taken_back';
    }

    public function message(): string
    {
        return 'core:updates.taken_back_mail';
    }

    public function arguments(): array
    {
        $numbers = $this->numbers ?? [];

        return [
            'version' => $this->from, 'date' => $this->since,
            'known' => match ($this->numbers) {
                null => 'no', [] => 'none', default => 'some'
            },
            'numbers' => implode(', ', array_slice($numbers, 0, self::NAMED)), 'rest' => count($numbers) > self::NAMED ? 'yes' : 'no', 'more' => count($numbers) - self::NAMED,
        ];
    }

    public function url(): ?string
    {
        return '/admin/audit';
    }
}
