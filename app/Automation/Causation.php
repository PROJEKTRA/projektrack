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

    private ?string $run = null;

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

    /** The run whose step is taken now. */
    public function run(): ?string
    {
        return $this->run;
    }

    /** Whether the step writes a title of AI that no person has read (AUT-3). */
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
    public function within(array $rules, Closure $callback, ?string $rule = null, ?string $starter = null, bool $unread = false, ?string $run = null): mixed
    {
        [$before, $named, $by, $free, $of] = [$this->rules, $this->rule, $this->starter, $this->unread, $this->run];
        [$this->rules, $this->rule, $this->starter, $this->unread, $this->run] = [$rules, $rule, $starter, $unread, $run];
        try {
            return $callback();
        } finally {
            [$this->rules, $this->rule, $this->starter, $this->unread, $this->run] = [$before, $named, $by, $free, $of];
        }
    }
}
