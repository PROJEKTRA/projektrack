<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use App\Models\User;
use App\Notifications\AppNotice;
use App\Notifications\InAppChannel;

/** What is new for a contact in the portal (S-1974). Its mail goes its own way, with the brand of the company and a link to stop it. */
class PortalNotice extends AppNotice
{
    public const string TYPE = 'servicedesk.portal';

    public function __construct(private readonly string $kind, private readonly ServiceRequest $request) {}

    public function type(): string
    {
        return self::TYPE;
    }

    public function message(): string
    {
        return "servicedesk:portal.news.{$this->kind}";
    }

    public function arguments(): array
    {
        return ['number' => $this->request->label()];
    }

    public function url(): string
    {
        return "/portal/requests/{$this->request->number}";
    }

    public function subject(): array
    {
        return ['service_requests', $this->request->id];
    }

    /** @return list<string> */
    public function via(User $notifiable): array
    {
        return [InAppChannel::class];
    }
}
