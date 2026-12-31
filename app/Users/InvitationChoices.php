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
 * What modules add to an invitation, such as the projects of the new person (S-1789). The core shows the
 * choice and hands the answer back; it never reads the tables of the module. A module that is switched
 * off adds nothing.
 *
 * @phpstan-type Offer array{label: string, option: string, add: string, items: list<array{value: string, text: string, options: list<array{value: string, text: string}>}>}
 */
final class InvitationChoices
{
    /** @var array<string, array{module: string, offer: Closure(User): ?Offer, give: Closure(User, User, mixed): ?array{0: string, 1: array<string, string>}}> */
    private array $choices = [];

    /**
     * @param  string  $name  the field of the invitation
     * @param  Closure(User $actor): ?Offer  $offer  null when the actor has nothing to choose from
     * @param  Closure(User $actor, User $person, mixed $chosen): ?array{0: string, 1: array<string, string>}  $give  gives the person what was chosen, or refuses the whole invitation; returns a line for the mail: string and arguments
     */
    public function add(string $module, string $name, Closure $offer, Closure $give): void
    {
        $this->choices[$name] = ['module' => $module, 'offer' => $offer, 'give' => $give];
    }

    /** @return array<string, Offer> by field */
    public function offers(User $actor): array
    {
        return array_filter(array_map(fn (array $choice): ?array => ($choice['offer'])($actor), $this->active()), fn (?array $offer): bool => $offer !== null);
    }

    /**
     * Whether the invitation hands out more than roles.
     *
     * @param  array<mixed>  $input
     */
    public function anyIn(array $input): bool
    {
        return array_any(array_keys($this->active()), fn (string $name): bool => ! in_array($input[$name] ?? null, [null, []], true));
    }

    /**
     * @param  array<mixed>  $input  of the whole invitation
     * @return list<array{0: string, 1: array<string, string>}>
     */
    public function give(User $actor, User $person, array $input): array
    {
        $lines = [];
        foreach ($this->active() as $name => $choice) {
            $line = in_array($input[$name] ?? null, [null, []], true) ? null : ($choice['give'])($actor, $person, $input[$name]);
            if ($line !== null) {
                $lines[] = $line;
            }
        }

        return $lines;
    }

    /** @return array<string, array{module: string, offer: Closure(User): ?Offer, give: Closure(User, User, mixed): ?array{0: string, 1: array<string, string>}}> */
    private function active(): array
    {
        $modules = app(TenantModules::class);

        return array_filter($this->choices, fn (array $choice): bool => $modules->isEnabled($choice['module']));
    }
}
