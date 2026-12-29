<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Product\Domain;

use App\Models\User;
use App\Notifications\NoticeGuard;

/** Asks again before a notice about an idea is mailed hours later. */
final class IdeaGuard implements NoticeGuard
{
    public function __construct(private readonly Access $access) {}

    public function subject(): string
    {
        return 'product_ideas';
    }

    public function mayOpen(User $user, string $subjectId): bool
    {
        return $this->access->may($user, 'product.view') && Idea::query()->whereKey($subjectId)->exists();
    }
}
