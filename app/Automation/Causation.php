<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Automation;

use Closure;

/**
 * The rules whose steps led to what happens now, so that rules cannot set
 * off each other without end.
 */
final class Causation
{
    /** @var list<string> */
    private array $rules = [];

    /** @return list<string> ids, the first one first */
    public function rules(): array
    {
        return $this->rules;
    }

    /**
     * @template T
     *
     * @param  list<string>  $rules
     * @param  Closure(): T  $callback
     * @return T
     */
    public function within(array $rules, Closure $callback): mixed
    {
        $before = $this->rules;
        $this->rules = $rules;
        try {
            return $callback();
        } finally {
            $this->rules = $before;
        }
    }
}
