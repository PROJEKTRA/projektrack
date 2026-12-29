<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use App\Branding\Brand;
use App\I18n\Strings;
use App\Models\User;
use App\Notifications\AppNotice;
use App\Notifications\InvitationLink;
use App\Notifications\ResetPasswordLink;
use Illuminate\Notifications\Messages\MailMessage;
use SensitiveParameter;

/**
 * Invites a contact to the portal (S-1893): with a link to set a password, or, for somebody who has an account
 * already, with one to confirm the new customer after signing in. It names the company and nothing of the program.
 */
class PortalInvitation extends ResetPasswordLink
{
    public function __construct(#[SensitiveParameter] ?string $token, private readonly string $inviter, private readonly string $company, private readonly ?string $confirm = null)
    {
        parent::__construct((string) $token);
    }

    /** @return list<string> */
    public function via($notifiable): array
    {
        return [CustomerChannel::class];
    }

    /** @param  User  $notifiable */
    public function toMail($notifiable): MailMessage
    {
        return AppNotice::mailAs($notifiable, function () use ($notifiable): MailMessage {
            $strings = app(Strings::class);
            $locale = $notifiable->preferredLocale();
            $brand = app(Brand::class)->forCustomers()['name'];
            $words = AppNotice::escapeMarkdown(['name' => $notifiable->name, 'inviter' => $this->inviter, 'company' => $this->company, 'brand' => $brand]);
            $mail = (new MailMessage)
                ->subject($strings->get('servicedesk:portal.mail.invitation.subject', ['brand' => $brand], $locale))
                ->greeting($strings->get('servicedesk:portal.mail.greeting', $words, $locale))
                ->line($strings->get($this->confirm === null ? 'servicedesk:portal.mail.invitation.body' : 'servicedesk:portal.mail.invitation.second', $words, $locale))
                ->action($strings->get($this->confirm === null ? 'servicedesk:portal.mail.invitation.action' : 'servicedesk:portal.mail.invitation.confirm', [], $locale), $this->confirm === null ? $this->resetUrl($notifiable).'&invite=1' : url($this->confirm));
            if ($this->confirm === null) {
                $mail->line($strings->get('servicedesk:portal.mail.invitation.days', ['count' => InvitationLink::DAYS, ...$words], $locale));
            }

            return $mail->salutation(is_string($words['brand']) ? $words['brand'] : '');
        });
    }
}
