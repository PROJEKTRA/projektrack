<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Assistant;

/** What a command stands in: the page it was typed on, and what earlier steps of it would make (S-1863). */
final class Context
{
    /** @var array<string, list<array{value: string, text: string, names: list<string>}>> */
    private array $made = [];

    /** @param array<string, string> $page ids of what the page shows, by the name of its parameter: "project", "issue", "company" */
    public function __construct(private array $page = []) {}

    public function page(string $parameter): ?string
    {
        return $this->page[$parameter] ?? null;
    }

    /** What the page means besides what its address names, such as the project of a task. */
    public function assume(string $parameter, ?string $id): void
    {
        if ($id !== null) {
            $this->page[$parameter] ??= $id;
        }
    }

    /** @param string|null $called what the document calls it */
    public function add(int $step, Step $made, ?string $called = null): void
    {
        if ($made->makes !== null && $made->name !== null) {
            // "@0" stands for what the first step makes, until it is made. A document can call one that is there by another name.
            $this->made[$made->makes][] = $made->id !== null ? ['value' => $made->id, 'text' => $made->name, 'names' => array_values(array_filter([$made->name, $called]))]
                : ['value' => "@{$step}", 'text' => (string) __('core:assistant.new', ['name' => $made->name]), 'names' => [$made->name]];
        }
    }

    /**
     * A required choice among what earlier steps make and what the person sees.
     * Without a name what was just made is meant, else what the page shows; the
     * others stay to choose from.
     *
     * @param  string  $kind  "company" or "project": both the made kind and the parameter of a page
     * @param  list<array{value: string, text: string, names: list<string>}>  $known
     * @param  string  $none  id of the string that says that nothing fits
     *
     * @throws Refused
     */
    public function choice(string $kind, string $name, string $label, ?string $wanted, array $known, string $none): Field
    {
        $made = $this->made[$kind] ?? [];
        $all = [...$made, ...array_filter($known, fn (array $one): bool => ! in_array($one['value'], array_column($made, 'value'), true))];
        $found = Names::matching($wanted, $all, fn (array $one): array => $one['names']);
        if ($found === []) {
            throw Refused::noMatch($none);
        }
        $value = null;
        if ($wanted === null) {
            $here = $this->page($kind);
            $value = count($made) === 1 ? $made[0]['value'] : ($made === [] && in_array($here, array_column($known, 'value'), true) ? $here : null);
        }

        return Field::choice($name, $label, array_map(fn (array $one): array => ['value' => $one['value'], 'text' => $one['text']], $found), value: $value);
    }
}
