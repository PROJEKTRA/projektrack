<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use App\Branding\Brand;
use Illuminate\Notifications\Channels\MailChannel;
use Illuminate\Notifications\Notification;

/** Mails to customers carry the brand of the company and no other name (S-1975), in the frame and as the sender. */
final readonly class CustomerChannel
{
    public function __construct(private MailChannel $mail, private Brand $brand) {}

    public function send(object $notifiable, Notification $notification): void
    {
        $this->brand->toCustomers(fn () => $this->mail->send($notifiable, $notification));
    }
}
