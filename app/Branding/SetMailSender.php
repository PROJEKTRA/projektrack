<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Branding;

use App\Tenancy\PlanLimit;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Mime\Address;

/**
 * Every e-mail shows the tenant's sender name (S-0911, ADR-0006 section 9).
 * The address stays the instance's until custom sender domains are verified.
 * A workspace a stranger opened keeps the instance's name too, and sends only
 * so many mails a day (S-1776).
 */
final class SetMailSender
{
    public function __construct(private readonly Brand $brand, private readonly PlanLimit $plan) {}

    /** False stops the mail. */
    public function handle(MessageSending $event): ?false
    {
        $message = $event->message;
        if (! $this->plan->countMail(count($message->getTo()) + count($message->getCc()) + count($message->getBcc()))) {
            Log::warning('A mail of a free workspace was not sent: the limit of the day is reached');

            return false;
        }
        $from = $event->message->getFrom();
        $address = $from[0] ?? null;

        if ($address instanceof Address) {
            $event->message->from(new Address($address->getAddress(), $this->plan->free() ? Brand::instanceName() : $this->brand->current()['senderName']));
        }

        return null;
    }
}
