<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Crm\Contracts;

use App\Models\User;

/**
 * The data of a prospect is being erased; who keeps a copy of it clears it
 * (GS-02). Sealed documents stay as they were.
 */
final readonly class ProspectErased
{
    /** @param list<string> $emails addresses of its contacts, which are gone already */
    public function __construct(public string $companyId, public ?User $actor, public array $emails = []) {}
}
