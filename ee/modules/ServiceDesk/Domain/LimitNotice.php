<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use App\Notifications\AppNotice;

/** Tells who may change the limits of the service desk that one was reached (S-1992). */
class LimitNotice extends AppNotice
{
    /** @param array<string, scalar> $arguments */
    public function __construct(private readonly string $kind, private readonly array $arguments) {}

    public function type(): string
    {
        return 'servicedesk.limits';
    }

    public function message(): string
    {
        return "servicedesk:notice.limits_{$this->kind}";
    }

    public function arguments(): array
    {
        return $this->arguments;
    }

    public function url(): string
    {
        return $this->kind === 'mails' ? '/service-desk/mails' : '/service-desk/settings';
    }
}
