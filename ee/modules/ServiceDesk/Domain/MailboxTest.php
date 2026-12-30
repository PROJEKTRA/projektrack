<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use App\I18n\Strings;
use App\Notifications\AppNotice;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** The mail that shows whether a mailbox takes in what is sent to it (S-1976). Its subject carries a word only this test knows. */
class MailboxTest extends Notification
{
    public function __construct(private readonly string $mailbox, private readonly string $word) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $strings = app(Strings::class);

        return (new MailMessage)
            ->subject($strings->get('servicedesk:mailbox.test_subject', [], $this->locale)." {$this->word}")
            ->line($strings->get('servicedesk:mailbox.test_body', AppNotice::escapeMarkdown(['name' => $this->mailbox]), $this->locale));
    }
}
