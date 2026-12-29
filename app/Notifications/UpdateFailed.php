<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Notifications;

/** An update took itself back, to the administrators of the operator (S-1880). Only the step: no message of an error, no data. */
class UpdateFailed extends AppNotice
{
    public function __construct(private readonly string $from, private readonly string $to, private readonly string $step) {}

    public function type(): string
    {
        return 'core.update_failed';
    }

    public function message(): string
    {
        return 'core:updates.failed_mail';
    }

    public function arguments(): array
    {
        return ['from' => $this->from, 'to' => $this->to, 'step' => $this->step];
    }

    public function url(): ?string
    {
        return '/admin/updates';
    }
}
