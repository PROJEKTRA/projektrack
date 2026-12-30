<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Planning\Domain;

use App\Notifications\AppNotice;

/** Tells who plans in a project that a person left and how many planned hours are open now (S-1926). */
class OpenWorkNotice extends AppNotice
{
    public function __construct(private readonly string $projectId, private readonly string $project, private readonly string $person, private readonly int $minutes) {}

    public function type(): string
    {
        return 'planning.open';
    }

    public function message(): string
    {
        return 'planning:notice.open';
    }

    /** @return array<string, scalar> */
    public function arguments(): array
    {
        return ['name' => $this->person, 'project' => $this->project, 'hours' => sprintf('%d:%02d', intdiv($this->minutes, 60), $this->minutes % 60)];
    }

    public function url(): string
    {
        return "/planning/projects/{$this->projectId}";
    }

    /** @return array{0: string, 1: string} */
    public function subject(): array
    {
        return ['projects', $this->projectId];
    }
}
