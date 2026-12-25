<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Notifications;

use App\I18n\Strings;
use App\Models\SignUp;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The link that opens a workspace (S-1776). Holds nothing that was typed into
 * the form: anybody can type any address, so the mail must not carry a message.
 */
class SignUpLink extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public function __construct(public readonly string $url, private readonly string $language) {}

    /** @return list<string> */
    public function via(): array
    {
        return ['mail'];
    }

    public function toMail(): MailMessage
    {
        $text = fn (string $key): string => app(Strings::class)->get("core:sign_up.mail.{$key}", ['hours' => SignUp::HOURS], $this->language);

        return (new MailMessage)
            ->subject($text('subject'))
            ->greeting($text('greeting'))
            ->line($text('body'))
            ->action($text('action'), $this->url)
            ->line($text('expires'))
            ->line($text('not_you'))
            ->salutation(app(Strings::class)->get('core:two_factor.reset_mail.salutation', [], $this->language));
    }
}
