<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Notifications;

use App\I18n\Strings;
use App\Models\User;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * Tells a person that a passkey was added to or removed from their account, or that there may be a copy of one (S-1802):
 * it opens the account for good, so one they did not make is noticed at once. A
 * security notice: always e-mailed (S-0912).
 */
class PasskeyChanged extends AppNotice
{
    /** @param  'added'|'removed'|'all_removed'|'copied'  $what */
    public function __construct(private readonly string $what, private readonly string $name = '', private readonly string $address = '', private readonly int $count = 1) {}

    public function type(): string
    {
        return 'core.passkey';
    }

    public function message(): string
    {
        return "core:passkeys.{$this->what}_notice";
    }

    /** @return array<string, scalar> */
    public function arguments(): array
    {
        return ['name' => $this->name, 'count' => $this->count];
    }

    public function url(): ?string
    {
        return '/settings/security';
    }

    public function toMail(User $notifiable): MailMessage
    {
        return self::mailAs($notifiable, fn (): MailMessage => $this->mail($notifiable));
    }

    private function mail(User $notifiable): MailMessage
    {
        $strings = app(Strings::class);
        $locale = $notifiable->preferredLocale();

        return (new MailMessage)
            ->subject($strings->get("core:passkeys.mail.{$this->what}_subject", [], $locale))
            ->greeting($strings->get('core:two_factor.reset_mail.greeting', ['name' => $notifiable->name], $locale))
            ->line($strings->get("core:passkeys.mail.{$this->what}", ['count' => $this->count, ...self::escapeMarkdown(['name' => $this->name, 'address' => $this->address])], $locale))
            ->line($strings->get('core:passkeys.mail.not_you', [], $locale))
            ->salutation($strings->get('core:two_factor.reset_mail.salutation', [], $locale));
    }
}
