<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Privacy;

use App\Models\User;
use Illuminate\Support\Str;

/** Finds a person in texts (S-1766): the whole name or the address, in any case, never as a part of a longer word. */
final class Mentions
{
    public static function in(string $text, User $person): bool
    {
        return preg_match(self::pattern($person), $text) === 1;
    }

    public static function replace(string $text, User $person, string $former): string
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

    private static function pattern(User $person): string
    {
        return '/(?<![\p{L}\p{N}])(?:'.preg_quote($person->name, '/').'|'.preg_quote($person->email, '/').')(?![\p{L}\p{N}])/iu';
    }
}
