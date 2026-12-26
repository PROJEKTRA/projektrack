<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Crm\Contracts;

use App\Models\User;

/**
 * What a module knows of a client for the history of the client (S-1834). Each module answers for its own
 * tables and by its own rights. Tagged with self::TAG.
 */
interface ClientEvents
{
    public const string TAG = 'crm.client_events';

    /** The key of the module; also what the history can be filtered by, and the scope a token needs ("invoices:read"). */
    public function module(): string;

    /**
     * Every event of the client the user may see, in any order.
     *
     * @return list<ClientEvent>|null null for who may see none of this kind at all
     */
    public function of(string $companyId, User $user): ?array;
}
