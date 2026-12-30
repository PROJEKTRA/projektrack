<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Planning\Domain;

use App\Notifications\AppNotice;

/** Tells a person once what was planned for them: the package, the days and the hours (S-1926). */
class PlannedNotice extends AppNotice
{
    public function __construct(private readonly string $projectId, private readonly string $package, private readonly int $minutes, private readonly string $from, private readonly string $to, private readonly string $actor) {}

    public function type(): string
    {
        return 'planning.planned';
    }

    public function message(): string
    {
        return 'planning:notice.planned';
    }

    /** @return array<string, scalar> */
    public function arguments(): array
    {
        return ['package' => $this->package, 'hours' => sprintf('%d:%02d', intdiv($this->minutes, 60), $this->minutes % 60), 'from' => $this->from, 'to' => $this->to, 'name' => $this->actor];
    }

    /** The project, which a member may open; the plan needs a right of its own. */
    public function url(): string
    {
        return "/projects/{$this->projectId}";
    }

    /** @return array{0: string, 1: string} */
    public function subject(): array
    {
        return ['projects', $this->projectId];
    }
}
