<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use Modules\ServiceDesk\Contracts\PortalQuestions;

/** Without a module that asks. */
final class NoQuestions implements PortalQuestions
{
    public function open(array $contacts, string $address): array
    {
        return [];
    }

    public function answer(string $id, array $contacts, string $address, bool $approved, ?string $comment, string $seen, string $name, ?string $ip, ?string $userAgent): void
    {
        abort(404);
    }
}
