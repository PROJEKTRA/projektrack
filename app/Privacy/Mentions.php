<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Privacy;

use App\Models\User;
use Illuminate\Support\Str;

/**
 * Finds a person in texts (S-1766): the whole name or the address, in any case, never as a part of a longer word. Somebody
 * without an account is given as the list of both.
 */
final class Mentions
{
    /** @param User|list<string> $person */
    public static function in(string $text, User|array $person): bool
    {
        return preg_match(self::pattern($person), $text) === 1;
    }

    /** @param User|list<string> $person */
    public static function replace(string $text, User|array $person, string $former): string
    {
        return (string) preg_replace_callback(self::pattern($person), fn (): string => $former, $text);
    }

    /** A part of the name, also without its marks or with the ending of a case, such as "Hodzica" for "Hodžić". */
    public static function hinted(string $text, User $person): bool
    {
        $words = fn (string $t): array => preg_split('/[^a-z0-9]+/', Str::lower(Str::ascii($t)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        foreach ($words($person->name) as $part) {
            foreach ($words($text) as $word) {
                if (strlen($part) > 2 && ($word === $part || (strlen($part) > 3 && str_starts_with($word, $part) && strlen($word) - strlen($part) <= 4))) {
                    return true;
                }
            }
        }

        return self::in($text, $person);
    }

    /** @param User|list<string> $person */
    private static function pattern(User|array $person): string
    {
        $words = array_map(fn (string $word): string => preg_quote($word, '/'), is_array($person) ? $person : [$person->name, $person->email]);

        return '/(?<![\p{L}\p{N}])(?:'.implode('|', $words).')(?![\p{L}\p{N}])/iu';
    }
}
