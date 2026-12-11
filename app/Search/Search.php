<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Search;

use App\Models\User;
use App\Modules\TenantModules;
use Closure;

/**
 * What the command palette finds (S-0914). Modules add their own source; each
 * answers only with what the person may open, and a switched-off module answers
 * nothing.
 *
 * @phpstan-type Hit array{id: string, title: string, hint: string, href: string|null}
 */
final class Search
{
    /** Hits of one source. */
    public const int MOST = 6;

    /** @var list<array{module: string, find: Closure(User, string): list<Hit>}> */
    private array $sources = [];

    /** @param Closure(User, string): list<Hit> $find at most MOST hits for the words */
    public function add(string $module, Closure $find): void
    {
        $this->sources[] = ['module' => $module, 'find' => $find];
    }

    /** @return list<array{module: string, hits: list<Hit>}> */
    public function for(User $user, string $words): array
    {
        $modules = app(TenantModules::class);
        $groups = [];
        foreach ($this->sources as $source) {
            if ($modules->isEnabled($source['module']) && ($hits = ($source['find'])($user, $words)) !== []) {
                $groups[] = ['module' => $source['module'], 'hits' => $hits];
            }
        }

        return $groups;
    }

    /** The words as a pattern for "like ? escape '!'", in lower case; SQLite knows no escape of its own. */
    public static function like(string $words): string
    {
        return '%'.strtr(mb_strtolower($words), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
    }
}
