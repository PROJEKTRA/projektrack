<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Notifications;

/** Somebody else can approve now, so nobody approves their own time any more (S-1822); told to both. */
class OwnApprovalEnded extends AppNotice
{
    public function __construct(private readonly string $name, private readonly bool $before = false) {}

    public function type(): string
    {
        return 'core.own_approval_ended';
    }

    public function message(): string
    {
        return $this->before ? 'core:admin_settings.own_approval.before' : 'core:admin_settings.own_approval.ended';
    }

    public function arguments(): array
    {
        return ['name' => $this->name];
    }

    public function url(): ?string
    {
        return $this->before ? null : '/admin/settings';
    }
}
