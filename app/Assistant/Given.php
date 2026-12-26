<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Assistant;

/** What a command says for one action, checked for its kind; nothing where it says nothing. */
final readonly class Given
{
    /** @param array<string, string|true|list<array<string, string|null>>|null> $values */
    public function __construct(private array $values) {}

    /** Also days, times and numbers. */
    public function text(string $key): ?string
    {
        $value = $this->values[$key] ?? null;

        return is_string($value) ? $value : null;
    }

    public function yes(string $key): bool
    {
        return ($this->values[$key] ?? null) === true;
    }

    /** @param list<string> $known */
    public function one(string $key, array $known): ?string
    {
        $value = $this->text($key);

        return in_array($value, $known, true) ? $value : null;
    }

    /** @return list<array<string, string|null>> description, quantity, unit, price */
    public function lines(string $key): array
    {
        $value = $this->values[$key] ?? null;

        return is_array($value) ? $value : [];
    }

    /** Whether one of them was said. */
    public function any(string ...$keys): bool
    {
        return array_any($keys, fn (string $key): bool => isset($this->values[$key]));
    }
}
