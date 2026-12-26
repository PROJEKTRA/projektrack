<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Notifications;

use App\Auth\Passkeys\Passkeys;
use App\I18n\Strings;
use App\Models\User;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * Tells a user that their two-factor sign-in moved to a new authenticator app
 * (BL-077), so a change they did not make is noticed at once. A security
 * notice: always e-mailed (S-0912).
 */
class TwoFactorAppReplaced extends AppNotice
{
    public function type(): string
    {
        return 'core.two_factor_replaced';
    }

    public function message(): string
    {
        return 'core:two_factor.replaced_notice';
    }

    public function url(): ?string
    {
        return '/settings/security';
    }

    public function toMail(User $notifiable): MailMessage
    {
        return self::mailAs($notifiable, fn (): MailMessage => $this->replacedMail($notifiable));
    }

    private function replacedMail(User $notifiable): MailMessage
    {
        $strings = app(Strings::class);
        $locale = $notifiable->preferredLocale();

        $passkeys = Passkeys::count($notifiable);

        return (new MailMessage)
            ->subject($strings->get('core:two_factor.replaced_mail.subject', [], $locale))
            ->greeting($strings->get('core:two_factor.reset_mail.greeting', ['name' => $notifiable->name], $locale))
            ->line($strings->get('core:two_factor.replaced_mail.body', [], $locale))
            ->lines($passkeys === 0 ? [] : [$strings->get('core:passkeys.stay', ['count' => $passkeys], $locale)])
            ->line($strings->get('core:two_factor.replaced_mail.not_you', [], $locale))
            ->salutation($strings->get('core:two_factor.reset_mail.salutation', [], $locale));
    }
}
