<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Notifications;

use App\I18n\Strings;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** The address of a workspace that was just opened (S-1776): it is random, so nobody could find it again without this mail. */
class WorkspaceOpened extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public function __construct(public readonly string $url)
    {
        // The workspace is saved first.
        $this->afterCommit();
    }

    /** @return list<string> */
    public function via(): array
    {
        return ['mail'];
    }

    public function toMail(User $user): MailMessage
    {
        return AppNotice::mailAs($user, function () use ($user): MailMessage {
            $strings = app(Strings::class);
            $locale = $user->preferredLocale();

            return (new MailMessage)
                ->subject($strings->get('core:sign_up.mail_opened.subject', [], $locale))
                ->greeting($strings->get('core:two_factor.reset_mail.greeting', AppNotice::escapeMarkdown(['name' => $user->name]), $locale))
                ->line($strings->get('core:sign_up.mail_opened.body', [], $locale))
                ->action($strings->get('core:sign_up.mail_opened.action', [], $locale), $this->url)
                ->line($strings->get('core:sign_up.mail_opened.password', [], $locale))
                ->salutation($strings->get('core:two_factor.reset_mail.salutation', [], $locale));
        });
    }
}
