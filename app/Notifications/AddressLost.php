<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Notifications;

/** An own address of the workspace that leads to another server (S-1780, SGN-4). */
class AddressLost extends AppNotice
{
    public function __construct(private readonly string $host) {}

    public function type(): string
    {
        return 'core.address_lost';
    }

    public function message(): string
    {
        return 'core:addresses.lost_notice';
    }

    public function arguments(): array
    {
        return ['host' => $this->host];
    }

    public function url(): ?string
    {
        return '/admin/addresses';
    }
}
