<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Notifications;

use App\I18n\Strings;
use App\Models\AppNotification;
use App\Models\User;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The daily digest e-mail (PRD-CORE-07): the notices grouped by type, written
 * in the recipient's language from the stored identifiers. Sent at once by
 * Digests, never queued with its text. No tracking pixel; links only into the
 * recipient's tenant.
 */
final class NotificationDigest extends Notification
{
    /** @param list<AppNotification> $notices */
    public function __construct(private readonly array $notices) {}

    /** @return list<string> */
    public function via(User $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(User $notifiable): MailMessage
    {
        return AppNotice::mailAs($notifiable, fn (): MailMessage => $this->buildMail($notifiable));
    }

    private function buildMail(User $notifiable): MailMessage
    {
        $strings = app(Strings::class);
        $types = app(NotificationTypes::class);
        $locale = $notifiable->preferredLocale();
        $mail = (new MailMessage)
            ->subject($strings->get('core:notifications.digest.subject', ['count' => count($this->notices)], $locale))
            ->greeting($strings->get('core:notifications.mail.greeting', ['name' => $notifiable->name], $locale))
            ->line($strings->get('core:notifications.digest.intro', [], $locale));

        $groups = [];
        foreach ($this->notices as $notice) {
            $groups[$notice->type][] = $notice;
        }

        foreach ($groups as $type => $notices) {
            $label = $strings->get($types->get($type)['label'] ?? 'core:notifications.types.other', [], $locale);
            $mail->line('**'.AppNotice::escapeMarkdown(['label' => $label])['label'].'**');

            foreach ($notices as $notice) {
                $text = $strings->get($notice->data['message'], AppNotice::escapeMarkdown(AppNotice::dated($notice->data['args'] ?? [], $notifiable)), $locale);
                $path = $notice->data['url'] ?? null;

                // Only paths inside the application, as when a notification is opened.
                $mail->line(is_string($path) && preg_match('#^/(?!/)[A-Za-z0-9\-._~/?=&%\#]*\z#', $path) === 1 ? '['.$text.']('.url($path).')' : $text);
            }
        }

        return $mail
            ->line($strings->get('core:notifications.mail.settings', [], $locale))
            ->salutation($strings->get('core:notifications.mail.salutation', [], $locale));
    }
}
