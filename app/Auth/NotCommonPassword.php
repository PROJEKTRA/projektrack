<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Auth;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Str;

/**
 * Refuses passwords that are easy to guess despite their length (S-0903,
 * security baseline section 2): entries of the bundled list, one repeated
 * character, straight runs such as "123456789012" or "abcdefghijkl", and one
 * or two common words with easy digits and signs around them, such as
 * "Sunshine2026!" (S-1796). Works offline; the optional breach check is a
 * separate, opt-in rule.
 */
final class NotCommonPassword implements ValidationRule
{
    /** What people put in front of or behind a word: signs, and digits that are short, a year, a date, one digit again and again or a run. */
    private const string EASY = '(?:[^a-z0-9]*(?:(?:19|20)\d\d|(?:0?[1-9]|[12]\d|3[01])[.\/-]?(?:0?[1-9]|1[0-2])[.\/-]?(?:(?:19|20)\d\d|\d\d)|(\d)\g{-1}*|0?1234567890?|0?12345678|0?1234567|0?123456|9876543210?|987654321?|98765432|\d{1,5})?[^a-z0-9]*)';

    /** The usual exchanges of letters; a one is an i or an l. */
    private const array LETTERS = ['@' => 'a', '4' => 'a', '3' => 'e', '0' => 'o', '$' => 's', '5' => 's', '7' => 't', '!' => 'i'];

    /** @var array<string, true>|null */
    private static ?array $list = null;

    /** @var array<string, true>|null */
    private static ?array $words = null;

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || $value === '') {
            return;
        }

        if (self::isCommon($value)) {
            $fail('core:auth.password_common')->translate();
        }
    }

    public static function isCommon(string $password): bool
    {
        $lower = mb_strtolower($password);

        return isset(self::list()[$lower]) || self::isRepeated($lower) || self::isRun($lower) || self::isWords(Str::ascii($lower));
    }

    private static function isRepeated(string $password): bool
    {
        return preg_match('/^(.{1,8})\1+$/u', $password) === 1;
    }

    /** Every character one step after (or before) the previous one. */
    private static function isRun(string $password): bool
    {
        $codes = array_map('ord', str_split($password));
        $steps = [];

        for ($i = 1, $n = count($codes); $i < $n; $i++) {
            $steps[$codes[$i] - $codes[$i - 1]] = true;
        }

        return count($steps) === 1 && (isset($steps[1]) || isset($steps[-1]));
    }

    /** One or two words of the list, with nothing else that is hard to guess. */
    private static function isWords(string $password): bool
    {
        // From the first letter to the last one, exchanged letters included.
        if (preg_match('/^'.self::EASY.'([a-z@$].*[a-z]|[a-z])'.self::EASY.'$/s', $password, $parts) !== 1) {
            return false;
        }
        $core = $parts[2];
        foreach (['i', 'l'] as $one) {
            $plain = strtr($core, self::LETTERS + ['1' => $one]);
            // "summer-winter" and "summer2026winter" are as easy as "summerwinter".
            $plain = (string) preg_replace('/[^a-z]+/', '', $plain);
            $bare = (string) preg_replace('/[^a-z]+/', '', $core);
            if (self::isMadeOfWords($plain) || (preg_match('/^[a-z]+'.self::EASY.'[a-z]+$/', $core) === 1 && self::isMadeOfWords($bare))) {
                return true;
            }
        }

        return false;
    }

    private static function isMadeOfWords(string $letters): bool
    {
        $words = self::$words ??= self::read('common-password-words.txt');
        if (isset($words[$letters])) {
            return true;
        }
        for ($i = 2, $n = strlen($letters) - 2; $i <= $n; $i++) {
            if (isset($words[substr($letters, 0, $i)], $words[substr($letters, $i)])) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, true> */
    private static function list(): array
    {
        return self::$list ??= self::read('common-passwords.txt');
    }

    /** @return array<string, true> the entries of a bundled file */
    private static function read(string $file): array
    {
        $entries = [];
        foreach (file(resource_path("security/{$file}"), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            if (! str_starts_with($line, '#')) {
                foreach (preg_split('/\s+/', trim($line), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $entry) {
                    $entries[mb_strtolower($entry)] = true;
                }
            }
        }

        return $entries;
    }
}
