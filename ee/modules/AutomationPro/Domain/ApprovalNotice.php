<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\AutomationPro\Domain;

use App\Notifications\AppNotice;

/**
 * Asks a person for an approval.
 */
class ApprovalNotice extends AppNotice
{
    public function __construct(private readonly string $subject) {}

    public function type(): string
    {
        return 'automation_pro.approval';
    }

    public function message(): string
    {
        return 'automation_pro:notice.asked';
    }

    /** @return array<string, scalar> */
    public function arguments(): array
    {
        return ['subject' => $this->subject];
    }

    public function url(): string
    {
        return '/approvals';
    }
}
