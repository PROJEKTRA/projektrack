<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** One mail about a request, built by the job that sends it. */
class CustomerMail extends Notification
{
    public function __construct(private readonly MailMessage $mail) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return [CustomerChannel::class];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return $this->mail;
    }
}
