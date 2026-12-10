<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Notifications;

use App\I18n\Formats;
use App\I18n\Strings;
use App\Models\ApiToken;
use App\Models\User;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells the owner that a token which may issue documents was made for their
 * account (BL-076). Always sent; never contains the secret.
 */
class IssueTokenCreated extends Notification
{
    public function __construct(private readonly User $user, private readonly ApiToken $token) {}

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
            $until = app(Formats::class)->for($this->user)->date($this->token->expires_at);

            return (new MailMessage)
                ->subject($strings->get('core:api_tokens.issue_mail.subject', [], $locale))
                ->greeting($strings->get('core:two_factor.reset_mail.greeting', AppNotice::escapeMarkdown(['name' => $this->user->name]), $locale))
                ->line($strings->get('core:api_tokens.issue_mail.body', AppNotice::escapeMarkdown(['name' => $this->token->name, 'date' => $until]), $locale))
                ->line($strings->get('core:api_tokens.issue_mail.not_you', [], $locale))
                ->salutation($strings->get('core:two_factor.reset_mail.salutation', [], $locale));
        });
    }
}
