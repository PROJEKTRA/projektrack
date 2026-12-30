<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Automation;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/**
 * What one module brings to rules (ADR-0007): the triggers it raises, the
 * steps it can take, and answers about its items. Everything a module does
 * for a rule it does as the person the rule belongs to, with the same checks
 * as for that person at the screen.
 *
 * Keys are kept in the rules of companies, so they never change. An "amount" is kept with a point, or holds words
 * that are filled in later; what can be read is up to wrong().
 *
 * An amount with "currency_of" is in the currency of the option chosen in that setting. "none" names what an empty
 * choice means; a setting with "when" counts only while another one has one of these values. A "list" holds up to "max"
 * entries, each with the settings of "each".
 *
 * @phpstan-type Option array{value: string, text: string, projects?: list<string>, currency?: string}
 * @phpstan-type Setting array{key: string, label: string, name?: string, kind: 'text'|'long'|'number'|'decimal'|'amount'|'choice'|'choices'|'query'|'steps'|'list', required: bool, options?: list<Option>, words?: false, keeps?: true, currency_of?: string, range?: array{min: string, max: string, digits: int, error: string}, none?: string, when?: array{0: string, 1: list<string>}, max?: int, each?: list<array<string, mixed>>}
 * @phpstan-type Trigger array{key: string, label: string, items: string|null, permission: string, also?: list<string>, settings: list<Setting>, values: list<string>, manual?: bool}
 * @phpstan-type Action array{key: string, label: string, items: string|null, settings: list<Setting>}
 * @phpstan-type Field array{key: string, label: string, kind: 'money'|'number'|'choices'|'window', unit?: int, options?: list<Option>}
 * @phpstan-type Condition array{field: string, op: string, value: string|list<string>, currency?: string, from?: string, to?: string, holidays?: bool}
 * @phpstan-type Step array{do: string, settings: array<string, mixed>, item?: string}
 * @phpstan-type Template array{name: string, hint: string, content: array{trigger: string, on: array<string, mixed>, query: string, conditions?: list<Condition>, steps: list<Step>}}
 */
abstract class AutomationSource
{
    /**
     * "items" names the module whose items it is about; "values" are the words a
     * text may use besides those of the item. "label" is a string id. Settings
     * of a trigger are compared with the facts of what happened; empty ones hold always.
     *
     * @return list<Trigger>
     */
    public function triggers(): array
    {
        return [];
    }

    /**
     * What a rule on this trigger can ask for besides a query (S-1760), of what `Happened::$data` says. Only fields
     * the person may know, asked again whenever a rule runs. "unit" is how many of the numbers in the data make one;
     * the options of an amount are its currencies.
     *
     * @return list<Field>
     */
    public function fields(string $trigger, User $user, ?string $projectId): array
    {
        return [];
    }

    /** @return list<Action> with the choices this person has */
    public function actions(User $user, ?string $projectId): array
    {
        return [];
    }

    /** @return list<string> words a text may use for an item of this module */
    public function words(): array
    {
        return [];
    }

    /** @return list<string> words a text may use after a step of this module, empty before it */
    public function answers(): array
    {
        return [];
    }

    /** @return list<string> steps whose texts leave the company or move money: what AI wrote needs a person first */
    public function outward(): array
    {
        return [];
    }

    /** @return list<string> steps that ask a person: they get as "sends" what the steps in their part for yes would send */
    public function asks(): array
    {
        return [];
    }

    /**
     * Texts of a step that asks people which leave the company by themselves, such as a question to a customer (S-2000).
     *
     * @param  array<string, mixed>  $settings
     * @return list<string>
     */
    public function leaves(string $action, array $settings): array
    {
        return [];
    }

    /**
     * The name under which a step keeps a value for those after it, which use it as the word "kept.<name>" (S-1889).
     *
     * @param  array<string, mixed>  $settings
     */
    public function keeps(string $action, array $settings): ?string
    {
        return null;
    }

    /** @return array<string, string> these words for one item, in the language set now */
    public function values(string $itemId, User $as): array
    {
        return [];
    }

    /** @return list<Template> rules to start from; what is empty in them, the person chooses */
    public function templates(): array
    {
        return [];
    }

    /** @return list<Option> how items hang together, for example the sub-tasks of a task */
    public function relations(): array
    {
        return [];
    }

    /** @return list<string> ids of the items a person may see that hang together with one this way */
    public function related(string $itemId, string $relation, User $as): array
    {
        return [];
    }

    /** @return list<Option> roles people have on an item, for example its assignee */
    public function roles(): array
    {
        return [];
    }

    /** @return list<string> ids of the users who have a role on an item */
    public function people(string $itemId, string $role): array
    {
        return [];
    }

    /**
     * Items a query finds among those the person may see. An empty query finds all.
     *
     * @param  string|null  $itemId  only ask about this one
     * @return list<string>
     *
     * @throws ValidationException for a query that cannot be read
     */
    public function find(string $query, User $as, ?string $projectId, ?string $itemId, int $limit): array
    {
        return [];
    }

    /** @return array{id: string, project_id: string}|null an item as somebody writes it, or its id */
    public function item(string $text, User $user): ?array
    {
        return null;
    }

    /** Where an item is shown. */
    public function link(string $itemId): ?string
    {
        return null;
    }

    /**
     * The right that the words of a step need which stand in the log, and the name of the step for who does not have it.
     *
     * @return array{right: string, label: string}|null null when anybody who reads the log may read them
     */
    public function reads(string $action): ?array
    {
        return null;
    }

    /** A sentence for the page of a rule on how the steps of this module did for it (S-1913); null when there is nothing to say to this person. */
    public function figure(string $ruleId, User $user): ?string
    {
        return null;
    }

    /** When a trigger that follows the clock is due next; null for all others. */
    public function next(string $trigger, mixed $settings, CarbonImmutable $after): ?CarbonImmutable
    {
        return null;
    }

    /**
     * What does not fit together in the settings of a step, asked when the rule is saved, and again wherever a rule
     * from before is shown.
     *
     * @param  array<string, mixed>  $settings
     * @return array{0: string, 1: string}|null setting and message
     */
    public function wrong(string $action, array $settings): ?array
    {
        return null;
    }

    /**
     * Take a step, or only say what it would do. What is not allowed or not
     * possible is an exception, as everywhere.
     *
     * @param  array<string, mixed>  $settings  as checked when the rule was saved, texts filled in
     */
    public function act(string $action, array $settings, Happened $happened, User $as, bool $trial): Done
    {
        throw new \LogicException("No action {$action}.");
    }
}
