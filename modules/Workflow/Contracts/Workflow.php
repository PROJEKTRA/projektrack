<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Workflow\Contracts;

use InvalidArgumentException;

/**
 * A published workflow: its statuses in order, the first one is where an item
 * starts, and the transitions between them. Names are already in the language
 * of the reader.
 *
 * @phpstan-type Status array{key: string, name: string, category: string}
 * @phpstan-type Transition array{key: string, name: string, from: list<string>, to: string, who: string, require: list<string>, assign: string}
 */
final readonly class Workflow
{
    public const array CATEGORIES = ['todo', 'in_progress', 'done'];

    /** Who may take a transition: anyone who may move items, the assignee, or who manages the project. */
    public const array WHO = ['anyone', 'assignee', 'lead'];

    /** What an item needs first. */
    public const array REQUIRE = ['assignee', 'estimate', 'due_date', 'work_package', 'comment', 'children_done'];

    /** Who has it afterwards: nobody else, the person who moves it, its reporter, or nobody. */
    public const array ASSIGN = ['keep', 'actor', 'reporter', 'none'];

    /**
     * @param  list<Status>  $statuses
     * @param  list<Transition>  $transitions  an empty "from" means from everywhere
     */
    public function __construct(
        public string $id,
        public string $name,
        public array $statuses,
        public array $transitions,
    ) {}

    /** @return Status */
    public function initial(): array
    {
        return $this->statuses[0];
    }

    /** @return Status|null */
    public function status(string $key): ?array
    {
        return array_find($this->statuses, fn (array $s): bool => $s['key'] === $key);
    }

    /** @return list<Transition> the ways out of a status, whoever asks */
    public function from(string $status): array
    {
        return array_values(array_filter($this->transitions, fn (array $t): bool => $t['to'] !== $status && ($t['from'] === [] || in_array($status, $t['from'], true))));
    }

    /**
     * The ways out of a status for a person.
     *
     * @return list<Transition>
     */
    public function available(string $status, bool $assignee, bool $lead): array
    {
        return array_values(array_filter($this->from($status), fn (array $t): bool => match ($t['who']) {
            'assignee' => $assignee || $lead,
            'lead' => $lead,
            default => true,
        }));
    }

    /**
     * What is missing before a transition can be taken.
     *
     * @param  Transition  $transition
     * @param  array<string, bool>  $present  entries of REQUIRE the item has
     * @return list<string>
     */
    public static function missing(array $transition, array $present): array
    {
        return array_values(array_filter($transition['require'], fn (string $need): bool => ($present[$need] ?? false) === false));
    }

    /** @return Transition */
    public function transition(string $key): array
    {
        return array_find($this->transitions, fn (array $t): bool => $t['key'] === $key) ?? throw new InvalidArgumentException("No transition {$key}.");
    }
}
