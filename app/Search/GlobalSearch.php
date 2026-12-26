<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Search;

use App\Models\User;
use App\Modules\TenantModules;
use Closure;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The global search over what modules register as a SearchSource (PRD-CORE-08).
 * It asks the sources of the modules that are switched on for the company;
 * what each one returns is what the person may open on its list page.
 */
final class GlobalSearch
{
    public const int MIN_LENGTH = 2;

    public const int MAX_LENGTH = 100;

    public const int LIMIT = 8;

    public function __construct(private readonly TenantModules $modules) {}

    /**
     * @param  (Closure(string): bool)|null  $mayRead  whether a token scope is held; null for a signed-in person
     * @return list<array{key: string, label: string, hits: list<array{id: string, title: string, code: string|null, url: string, action?: array{url: string, data: array<string, mixed>, done: string, undone: string}}>}>
     */
    public function run(User $user, string $term, ?Closure $mayRead = null): array
    {
        $term = mb_substr(trim($term), 0, self::MAX_LENGTH);
        if (mb_strlen($term) < self::MIN_LENGTH) {
            return [];
        }

        $groups = [];
        foreach (app()->tagged(SearchSource::TAG) as $source) {
            if (! $source instanceof SearchSource || ! $this->modules->isEnabled($source->module()) || ($mayRead !== null && ! $mayRead($source->scope()))) {
                continue;
            }
            // One group that fails must not take the others down.
            try {
                $hits = array_map(fn (SearchHit $hit): array => $hit->toArray($mayRead === null), array_slice($source->search($user, $term, self::LIMIT), 0, self::LIMIT));
            } catch (Throwable $e) {
                // Only the class and code: a query exception carries the typed term in its SQL bindings.
                Log::error('Search: a source failed.', ['source' => $source::class, 'exception' => $e::class, 'code' => $e->getCode()]);

                continue;
            }
            if ($hits !== []) {
                $groups[] = ['key' => $source->key(), 'label' => __($source->label()), 'hits' => $hits];
            }
        }

        return $groups;
    }
}
