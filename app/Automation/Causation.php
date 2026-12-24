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

    private ?string $rule = null;

    /** @return list<string> ids, the first one first */
    public function rules(): array
    {
        return $this->rules;
    }

    /** The name of the rule whose step is taken now. */
    public function rule(): ?string
    {
        return $this->rule;
    }

    /**
     * @template T
     *
     * @param  list<string>  $rules
     * @param  Closure(): T  $callback
     * @return T
     */
    public function within(array $rules, Closure $callback, ?string $rule = null): mixed
    {
        [$before, $named] = [$this->rules, $this->rule];
        [$this->rules, $this->rule] = [$rules, $rule];
        try {
            return $callback();
        } finally {
            [$this->rules, $this->rule] = [$before, $named];
        }
    }
}
