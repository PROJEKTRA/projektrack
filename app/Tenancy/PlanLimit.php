<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Tenancy;

use App\Authorization\UserType;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/** How many people a workspace holds, and how many mails it sends: the free plan of a sign-up (S-1776). */
final class PlanLimit
{
    /** To how many addresses it may write in a day, so no stranger sends spam with the mail server of the operator. */
    public const int MAILS_A_DAY = 50;

    public function __construct(private readonly TenantContext $tenants) {}

    /** Whether nobody pays for this workspace: a company opened it by itself. */
    public function free(): bool
    {
        return $this->tenants->has() && $this->tenants->current()->max_users !== null;
    }

    /**
     * Before a person sends something, so they are told instead of a mail that never leaves.
     *
     * @throws ValidationException
     */
    public function ensureMails(string $field, int $count = 1): void
    {
        if ($this->free() && RateLimiter::remaining($this->mailKey(), self::MAILS_A_DAY) < $count) {
            throw ValidationException::withMessages([$field => __('core:users.mails_full', ['count' => self::MAILS_A_DAY])]);
        }
    }

    /** Counts a mail that is about to leave, whoever wrote it; false when it may not. */
    public function countMail(int $addresses): bool
    {
        return ! $this->free() || RateLimiter::increment($this->mailKey(), 86_400, $addresses) <= self::MAILS_A_DAY;
    }

    private function mailKey(): string
    {
        return "free-mail:{$this->tenants->id()}";
    }

    /**
     * Call it in the transaction that adds a person: the lock keeps two from taking the last place.
     *
     * @throws ValidationException
     */
    public function ensureRoom(string $field = 'email', int $count = 1): void
    {
        $limit = Tenant::query()->whereKey($this->tenants->id())->lockForUpdate()->firstOrFail()->max_users;
        $missing = $this->missing($count, $limit);
        if ($missing > 0) {
            throw ValidationException::withMessages([$field => $count === 1 ? __('core:users.plan_full', ['count' => $limit]) : __('core:users.plan_short', ['count' => $missing])]);
        }
    }

    /** How many places are missing for so many new people; 0 without a limit. */
    public function missing(int $count, ?int $limit = null): int
    {
        $limit ??= $this->tenants->current()->max_users;

        // Clients who only see a shared project are not counted.
        return $limit === null ? 0 : max(0, $count + User::query()->whereNull('deactivated_at')->whereNotIn('user_type', [UserType::Portal, UserType::Service])->count() - $limit);
    }
}
