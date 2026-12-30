<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Figures;

/**
 * Which sums must stay hidden so that nobody learns the figure of one person (S-2036, S-2037): a group of too
 * few people, and as many more as it takes that the hidden one cannot be found by taking the shown ones from the sum
 * of all. Behind a figure stand only those who have something in it: who is there and has nothing hides nobody. Where
 * nobody has anything the figure tells of each of them that it is nothing, so it is hidden as well.
 */
final class SmallGroups
{
    /** Never lower, whatever a company sets. */
    public const int LEAST = 3;

    /**
     * @param  array<string, list<string>>  $people  who stands behind the figure of each group, maybe in several; the groups make up the sum
     * @return array{groups: list<string>, all: bool} the hidden groups, and whether the sum of all is hidden too
     */
    public static function hidden(array $people, int $least = self::LEAST): array
    {
        $least = max(self::LEAST, $least);
        uasort($people, fn (array $a, array $b): int => count($a) <=> count($b));
        $hidden = [];
        foreach ($people as $group => $list) {
            // What is hidden can be found together, as the sum less the rest: so it needs enough people as well.
            if (count($list) < $least || ($hidden !== [] && (count($hidden) === 1 || self::together($hidden) < $least))) {
                $hidden[$group] = $list;
            }
        }

        return ['groups' => array_map(strval(...), array_keys($hidden)), 'all' => self::together($people) < $least];
    }

    /** @param array<string, list<string>> $groups */
    private static function together(array $groups): int
    {
        return count(array_unique(array_merge(...array_values($groups))));
    }
}
