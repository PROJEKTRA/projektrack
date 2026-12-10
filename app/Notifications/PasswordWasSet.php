<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Notifications;

use App\I18n\Strings;
use App\Models\User;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells the person that an administrator set a temporary password for them
 * (QA-62). Never contains the password.
 */
class PasswordWasSet extends Notification
{
    public function __construct(private readonly User $user) {}

    /** @return list<string> */
    public function via(): array
    {
        return ['mail'];
    }

    public function toMail(): MailMessage
    {
        return AppNotice::mailAs($this->user, function (): MailMessage {
            $strings = app(Strings::class);
            $locale = $this->user->preferredLocale();

            return (new MailMessage)
                ->subject($strings->get('core:password_set_mail.subject', [], $locale))
                ->greeting($strings->get('core:two_factor.reset_mail.greeting', AppNotice::escapeMarkdown(['name' => $this->user->name]), $locale))
                ->line($strings->get('core:password_set_mail.body', [], $locale))
                ->line($strings->get('core:two_factor.reset_mail.not_you', [], $locale))
                ->salutation($strings->get('core:two_factor.reset_mail.salutation', [], $locale));
        });
    }
}
