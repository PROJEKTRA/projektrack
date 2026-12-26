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

    /** @var array<string, string> of customers that are not made yet */
    private array $currencies = [];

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
            $currency = array_find($made->fields, fn (Field $f): bool => $f->name === 'currency')?->value;
            if (is_string($currency)) {
                $this->currencies["@{$step}"] = $currency;
            }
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

        $field = Field::choice($name, $label, array_map(fn (array $one): array => ['value' => $one['value'], 'text' => $one['text']], $found), value: $value);
        if ($wanted !== null && count($found) === 1 && ! Names::whole($wanted, $found[0]['names'])) {
            $field->note = (string) __('core:assistant.partly');
        }

        return $field;
    }

    /**
     * The items of a quote or invoice for the chosen customer, whose prices are without tax and in their currency:
     * others are left for the person, and the note says so.
     *
     * @param  array<string, string>  $currencies  by customer
     * @return array{list<array<string, string|null>>, string}
     */
    public function items(Given $given, Field $company, array $currencies): array
    {
        $lines = $given->lines('lines');
        if ($lines === []) {
            return [[], ''];
        }
        $said = $given->text('currency');
        $currencies += $this->currencies;
        $possible = array_unique(array_map(fn (string $id): string => $currencies[$id] ?? '', is_string($company->value) ? [$company->value] : array_column($company->options, 'value')));
        $notes = [
            ...($given->yes('with_tax') ? [__('core:assistant.with_tax')] : []),
            ...($given->doubt('currency') !== null ? [__('core:assistant.currency_unsure')] : []),
            ...($said !== null && array_values($possible) !== [$said] ? [__('core:assistant.other_currency', ['currency' => $said])] : []),
        ];
        if ($notes !== []) {
            $lines = array_map(fn (array $line): array => [...$line, 'price' => null], $lines);
        }

        return [$lines, ' '.implode(' ', array_filter([...$notes, ...($given->doubt('discount') !== null ? [__('core:assistant.discount_unsure')] : []), __('core:assistant.standard_rate')], is_string(...)))];
    }
}
