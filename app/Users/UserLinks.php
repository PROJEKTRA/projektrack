<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Users;

use App\Models\User;
use App\Modules\TenantModules;
use Closure;

/**
 * Links of modules next to a person in Admin > Users (BL-071), for example the
 * hourly rate right after an invitation. Each link answers only for an actor
 * who may use it; a switched-off module adds nothing.
 */
final class UserLinks
{
    /** @var list<array{module: string, label: string, href: Closure(User, User): ?string}> */
    private array $links = [];

    /** @param Closure(User $actor, User $person): ?string $href null when the actor may not use it */
    public function add(string $module, string $label, Closure $href): void
    {
        $this->links[] = ['module' => $module, 'label' => $label, 'href' => $href];
    }

    /** @return list<array{label: string, href: string}> */
    public function for(User $actor, User $person): array
    {
        $modules = app(TenantModules::class);
        $out = [];
        foreach ($this->links as $link) {
            if (! $modules->isEnabled($link['module'])) {
                continue;
            }
            $href = ($link['href'])($actor, $person);
            if ($href !== null) {
                $out[] = ['label' => $link['label'], 'href' => $href];
            }
        }

        return $out;
    }
}
