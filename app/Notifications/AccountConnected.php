<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Notifications;

/** An account elsewhere can now sign in as this person (PRD-INT-06). Always e-mailed, so somebody else's is noticed. */
class AccountConnected extends AppNotice
{
    public function __construct(private readonly string $provider) {}

    public function type(): string
    {
        return 'core.account_connected';
    }

    public function message(): string
    {
        return 'core:sso.connected_notice';
    }

    /** @return array<string, scalar> */
    public function arguments(): array
    {
        return ['provider' => $this->provider];
    }

    public function url(): string
    {
        return '/settings/apps';
    }
}
