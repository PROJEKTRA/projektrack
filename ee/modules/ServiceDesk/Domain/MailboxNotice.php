<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use App\Notifications\AppNotice;

/** Tells who may change a mailbox that it cannot be read, or that it can again (S-1976). */
class MailboxNotice extends AppNotice
{
    private readonly string $name;

    private readonly string $mailboxId;

    public function __construct(private readonly string $kind, ServiceMailbox $mailbox)
    {
        $this->name = $mailbox->name;
        $this->mailboxId = $mailbox->id;
    }

    public function type(): string
    {
        return 'servicedesk.mailbox';
    }

    public function message(): string
    {
        return "servicedesk:notice.{$this->kind}";
    }

    public function arguments(): array
    {
        return ['name' => $this->name];
    }

    public function url(): string
    {
        return '/service-desk/settings/mailboxes';
    }

    public function subject(): array
    {
        return ['service_mailboxes', $this->mailboxId];
    }
}
