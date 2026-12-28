<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Assistant;

/** What a command says for one action, checked for its kind; nothing where it says nothing. */
final readonly class Given
{
    /**
     * @param  array<string, string|true|list<array<string, string|null>>|null>  $values
     * @param  array<string, string>|null  $sources  the line of the document each value is from; null for a typed command
     * @param  string  $document  all its text
     * @param  array<string, string>  $doubts  what was named but could not be found there
     */
    public function __construct(private array $values, private ?array $sources = null, private string $document = '', private array $doubts = []) {}

    /** From a document: what it does not say stays empty, also where a form would begin with the usual (S-1864). */
    public function document(): bool
    {
        return $this->sources !== null;
    }

    /** Whether the document says something no key asks for. */
    public function says(string $pattern): bool
    {
        return preg_match($pattern, $this->document) === 1;
    }

    /** What was read for it but does not stand there for certain; null when nothing was. */
    public function doubt(string $key): ?string
    {
        return $this->doubts[$key] ?? null;
    }

    /**
     * Names what was read but does not stand there for certain, where no field can say it.
     *
     * @param  array<string, string>  $labels  id of the name by key
     */
    public function unsure(array $labels): ?string
    {
        $fields = array_map(fn (string $label): string => (string) __($label), array_values(array_intersect_key($labels, $this->doubts)));

        return $fields === [] ? null : (string) __('core:assistant.unsure_about', ['fields' => implode(', ', $fields)]);
    }

    public function source(string $key): ?string
    {
        return $this->sources[$key] ?? null;
    }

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

    /** @return list<array<string, string|null>> description, quantity, unit, price, and of a document the source */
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
