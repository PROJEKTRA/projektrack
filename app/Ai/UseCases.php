<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Ai;

use App\Modules\TenantModules;

/** What modules use AI for; only modules the company has switched on count. */
final class UseCases
{
    /** @var array<string, UseCase> */
    private array $cases = [];

    public function add(UseCase $case): void
    {
        $this->cases[$case->key] = $case;
    }

    /** @return list<UseCase> */
    public function all(): array
    {
        return array_values(array_filter($this->cases, fn (UseCase $c): bool => app(TenantModules::class)->isEnabled($c->module)));
    }

    public function find(string $key): ?UseCase
    {
        return array_find($this->all(), fn (UseCase $c): bool => $c->key === $key);
    }
}
