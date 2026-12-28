<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Assistant;

use Illuminate\Support\Str;

/** Finds what a person means by a name, a number or some of its words. */
final class Names
{
    /**
     * Whole number or name first; else every one that has each typed word at the
     * start of one of its words. Without a name all of them: the person chooses.
     *
     * @template T
     *
     * @param  list<T>  $all
     * @param  callable(T): list<string>  $names
     * @return list<T>
     */
    public static function matching(?string $wanted, array $all, callable $names): array
    {
        if ($wanted === null) {
            return $all;
        }
        $exact = array_values(array_filter($all, fn (mixed $one): bool => self::whole($wanted, $names($one))));
        $words = self::words(self::fold($wanted));
        if ($exact !== [] || $words === []) {
            return $exact;
        }

        return array_values(array_filter($all, fn (mixed $one): bool => array_any($names($one), function (string $name) use ($words): bool {
            $have = self::words(self::fold($name));

            return array_all($words, fn (string $word): bool => array_any($have, fn (string $h): bool => str_starts_with($h, $word)));
        })));
    }

    /**
     * Those that fit, and all of them with these first: a wrong match can be put right.
     *
     * @template T
     *
     * @param  list<T>  $all
     * @param  callable(T): list<string>  $names
     * @return array{list<T>, list<T>}
     */
    public static function first(?string $wanted, array $all, callable $names): array
    {
        $found = self::matching($wanted, $all, $names);

        return [$found, [...$found, ...array_values(array_filter($all, fn (mixed $one): bool => ! in_array($one, $found, true)))]];
    }

    /**
     * Whether it is a whole number or name, not only some of its words.
     *
     * @param  list<string>  $names
     */
    public static function whole(string $wanted, array $names): bool
    {
        return in_array(self::fold($wanted), array_map(self::fold(...), $names), true);
    }

    /** Whether each typed word is a word of the name, not only the beginning of one. */
    public static function said(string $wanted, string $name): bool
    {
        return array_diff(self::words(self::fold($wanted)), self::words(self::fold($name))) === [];
    }

    /** @return array{value: string, text: string, names: list<string>} something to choose, and what it can be called */
    public static function option(string $id, string $text, string ...$names): array
    {
        return ['value' => $id, 'text' => $text, 'names' => array_values($names)];
    }

    /** Without case and, where the letters have a plain form, without diacritics. */
    private static function fold(string $text): string
    {
        $plain = Str::ascii($text);

        return mb_strtolower(trim($plain === '' ? $text : $plain));
    }

    /** @return list<string> */
    private static function words(string $text): array
    {
        return preg_split('/[^\p{L}\p{N}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }
}
