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

    private ?string $starter = null;

    private bool $unread = false;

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

    /** Who pressed the button of that rule; null when it ran by itself. */
    public function starter(): ?string
    {
        return $this->starter;
    }

    /** Whether the step writes words of AI that no person has read, or follows from such a step (AUT-3). */
    public function unread(): bool
    {
        return $this->unread;
    }

    /**
     * @template T
     *
     * @param  list<string>  $rules
     * @param  Closure(): T  $callback
     * @return T
     */
    public function within(array $rules, Closure $callback, ?string $rule = null, ?string $starter = null, bool $unread = false): mixed
    {
        [$before, $named, $by, $free] = [$this->rules, $this->rule, $this->starter, $this->unread];
        [$this->rules, $this->rule, $this->starter, $this->unread] = [$rules, $rule, $starter, $unread];
        try {
            return $callback();
        } finally {
            [$this->rules, $this->rule, $this->starter, $this->unread] = [$before, $named, $by, $free];
        }
    }
}
