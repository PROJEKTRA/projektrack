<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work\Domain;

use App\Notifications\AppNotice;

/**
 * Tells a person about a task: given to them, named in it, or changed.
 */
class IssueNotice extends AppNotice
{
    public function __construct(private readonly string $kind, private readonly string $key, private readonly string $title, private readonly string $issueId, private readonly string $actor, private readonly ?string $status) {}

    public function type(): string
    {
        return $this->kind;
    }

    public function message(): string
    {
        return match (true) {
            $this->kind === 'work.assigned' => 'work:notice.assigned',
            $this->kind === 'work.mentioned' => 'work:notice.mentioned',
            $this->status !== null => 'work:notice.moved',
            default => 'work:notice.commented',
        };
    }

    /** @return array<string, scalar> */
    public function arguments(): array
    {
        return ['key' => $this->key, 'title' => $this->title, 'name' => $this->actor, 'status' => (string) $this->status];
    }

    public function url(): string
    {
        return "/tasks/{$this->issueId}";
    }

    /** @return array{0: string, 1: string} */
    public function subject(): array
    {
        return ['issues', $this->issueId];
    }
}
