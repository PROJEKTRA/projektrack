<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Signoff\Domain;

use App\Notifications\AppNotice;

/** The customer approved a report or wrote a comment. */
class AnswerNotice extends AppNotice
{
    public function __construct(private readonly bool $approved, private readonly string $report, private readonly string $name) {}

    public function type(): string
    {
        return 'signoff.answered';
    }

    public function message(): string
    {
        return $this->approved ? 'signoff:notice.approved' : 'signoff:notice.commented';
    }

    /** @return array<string, scalar> */
    public function arguments(): array
    {
        return ['report' => $this->report, 'name' => $this->name];
    }

    public function url(): string
    {
        return '/signoffs';
    }
}
