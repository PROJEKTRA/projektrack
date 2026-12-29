<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use App\Models\User;
use App\Notifications\NoticeGuard;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Whether somebody may still open the request a notice is about, before a digest mails it. */
final readonly class RequestGuard implements NoticeGuard
{
    public function __construct(private RequestReader $reader) {}

    public function subject(): string
    {
        return 'service_requests';
    }

    public function mayOpen(User $user, string $subjectId): bool
    {
        try {
            return $user->can(RequestReader::VIEW) && $this->reader->find($subjectId, $user)->exists;
        } catch (HttpException) {
            return false;
        }
    }
}
