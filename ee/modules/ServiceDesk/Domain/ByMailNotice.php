<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use App\Notifications\AppNotice;

/** Tells somebody of the company that a mail of theirs reached no customer: answers are written in the program (S-1999). */
class ByMailNotice extends AppNotice
{
    public function __construct(private readonly ?string $requestId) {}

    public function type(): string
    {
        return 'servicedesk.by_mail';
    }

    public function message(): string
    {
        return 'servicedesk:notice.by_mail';
    }

    public function url(): string
    {
        return $this->requestId === null ? '/service-desk' : "/service-desk/requests/{$this->requestId}";
    }

    public function subject(): ?array
    {
        return $this->requestId === null ? null : ['service_requests', $this->requestId];
    }
}
