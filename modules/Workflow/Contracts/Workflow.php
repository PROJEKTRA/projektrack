<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Workflow\Contracts;

use Closure;
use InvalidArgumentException;

/**
 * A published workflow: its statuses in order, the first one is where an item
 * starts, and the transitions between them. Names are already in the language
 * of the reader.
 *
 * A status that was placed in the drawing by hand has "x" and "y".
 *
 * @phpstan-type Status array{key: string, name: string, category: string, x?: int, y?: int}
 * @phpstan-type Transition array{key: string, name: string, from: list<string>, to: string, who: string, roles: list<string>, other: bool, require: list<string>, assign: string, tell: list<string>}
 * @phpstan-type Person array{assignee: bool, reporter: bool, lead: bool, roles: list<string>, before: bool}
 */
final readonly class Workflow
{
    public const array CATEGORIES = ['todo', 'in_progress', 'done'];

    /**
     * Who may take a transition: anyone who may move items, the assignee, the reporter, people with one of
     * its roles in the project, or who manages the project; the last one may take each of them.
     */
    public const array WHO = ['anyone', 'assignee', 'reporter', 'role', 'lead'];

    /** What an item needs first; besides these what WorkflowItems::needs() names. */
    public const array REQUIRE = ['assignee', 'estimate', 'due_date', 'work_package', 'comment', 'children_done', 'description', 'start_date', 'sprint', 'label', 'time'];

    /** What only a module that asks people can meet (S-1915); a way with it is closed until it says so. */
    public const string APPROVAL = 'approval';

    /** Who has it afterwards: nobody else, the person who moves it, its reporter, or nobody. */
    public const array ASSIGN = ['keep', 'actor', 'reporter', 'none'];

    /** Who is told of the transition; besides these "role:{id}" for people with a role in the project. */
    public const array TELL = ['assignee', 'reporter', 'lead'];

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
     * Whether a way takes the look of somebody else: a second person or an approval.
     *
     * @param  Transition  $transition
     */
    public static function closed(array $transition): bool
    {
        return $transition['other'] || in_array(self::APPROVAL, $transition['require'], true);
    }

    /** Whether a status is reached only past a step for other eyes. */
    public function checked(string $status): bool
    {
        return $this->behind($status, self::closed(...));
    }

    /** Whether a status is reached only past an approval: whoever gives it is named for this workflow. */
    public function approved(string $status): bool
    {
        return $this->behind($status, fn (array $t): bool => in_array(self::APPROVAL, $t['require'], true));
    }

    /** @param Closure(Transition): bool $closed */
    private function behind(string $status, Closure $closed): bool
    {
        if (! array_any($this->transitions, $closed)) {
            return false;
        }
        $free = [$this->initial()['key']];
        for ($i = 0; isset($free[$i]); $i++) {
            foreach ($this->from($free[$i]) as $way) {
                if (! $closed($way) && ! in_array($way['to'], $free, true)) {
                    $free[] = $way['to'];
                }
            }
        }

        return ! in_array($status, $free, true);
    }

    /**
     * The ways out of a status for a person. "before" says that the person took the step before:
     * a transition for other eyes is then closed, also to who manages the project.
     *
     * @param  Person  $person
     * @return list<Transition>
     */
    public function available(string $status, array $person): array
    {
        return array_values(array_filter($this->from($status), fn (array $t): bool => ! ($t['other'] && $person['before']) && ($person['lead'] || match ($t['who']) {
            'anyone' => true,
            'assignee' => $person['assignee'],
            'reporter' => $person['reporter'],
            'role' => array_intersect($t['roles'], $person['roles']) !== [],
            default => false,
        })));
    }

    /**
     * What is missing before a transition can be taken.
     *
     * @param  Transition  $transition
     * @param  array<string, bool>  $present  entries of REQUIRE the item has; what the module names itself is missing only when it says so
     * @return list<string>
     */
    public static function missing(array $transition, array $present): array
    {
        return array_values(array_filter($transition['require'], fn (string $need): bool => ($present[$need] ?? ! in_array($need, [...self::REQUIRE, self::APPROVAL], true)) === false));
    }

    /** @return Transition */
    public function transition(string $key): array
    {
        return array_find($this->transitions, fn (array $t): bool => $t['key'] === $key) ?? throw new InvalidArgumentException("No transition {$key}.");
    }
}
