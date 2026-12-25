<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Notifications;

use App\I18n\Strings;
use App\Models\User;
use Illuminate\Notifications\Messages\MailMessage;
use SensitiveParameter;

/**
 * The invitation of a new user (S-0931, BL-071): who invited, the roles, and a
 * link to set the password that is valid for 7 days and only once. Sent from
 * the queue and encrypted there, like the password reset link.
 */
class InvitationLink extends ResetPasswordLink
{
    public const int DAYS = 7;

    /**
     * @param  list<string>  $roles  string identifiers or keys of the roles
     * @param  list<array{0: string, 1: array<string, string>}>  $lines  what modules add, such as the projects (S-1789): string and arguments
     */
    public function __construct(#[SensitiveParameter] $token, public readonly string $inviter, public readonly array $roles, public readonly array $lines = [])
    {
        parent::__construct($token);
    }

    /** @param  mixed  $notifiable */
    public function toMail($notifiable): MailMessage
    {
        $build = function () use ($notifiable): MailMessage {
            $strings = app(Strings::class);
            $locale = $notifiable instanceof User ? $notifiable->preferredLocale() : null;
            $name = $notifiable instanceof User ? $notifiable->name : '';
            $roles = implode(', ', array_map(fn (string $role): string => $strings->has($role) ? $strings->get($role, [], $locale) : $role, $this->roles));
            $who = AppNotice::escapeMarkdown(['name' => $name, 'inviter' => $this->inviter, 'roles' => $roles]);

            $mail = (new MailMessage)
                ->subject($strings->get('core:email.invitation.subject', [], $locale))
                ->greeting($strings->get('core:two_factor.reset_mail.greeting', ['name' => $who['name']], $locale))
                ->line($strings->get('core:email.invitation.body', ['inviter' => $who['inviter'], 'roles' => $who['roles']], $locale));
            foreach ($this->lines as [$line, $arguments]) {
                $mail->line($strings->get($line, AppNotice::escapeMarkdown($arguments), $locale));
            }

            return $mail->action($strings->get('core:email.invitation.action', [], $locale), $this->resetUrl($notifiable).'&invite=1')
                ->line($strings->get('core:email.invitation.expires', ['count' => self::DAYS, 'inviter' => $who['inviter']], $locale))
                ->line($strings->get('core:email.invitation.two_factor', [], $locale))
                ->salutation($strings->get('core:two_factor.reset_mail.salutation', [], $locale));
        };

        return $notifiable instanceof User ? AppNotice::mailAs($notifiable, $build) : $build();
    }
}
