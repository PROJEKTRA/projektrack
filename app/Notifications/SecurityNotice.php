<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Notifications;

/** A hole in the version that runs, to the administrators of the operator (S-1876). */
class SecurityNotice extends AppNotice
{
    public function __construct(private readonly string $number, private readonly string $version) {}

    public function type(): string
    {
        return 'core.security_notice';
    }

    public function message(): string
    {
        return 'core:updates.security_mail';
    }

    public function arguments(): array
    {
        return ['number' => $this->number, 'version' => $this->version];
    }

    public function url(): ?string
    {
        return '/admin/updates';
    }
}
