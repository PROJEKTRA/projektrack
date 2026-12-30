<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

/** What of the text of a mail is new, and what is quoted of earlier ones (S-1999). Nothing is lost: what is not shown is folded. */
final class MailWords
{
    /** Characters of a message, as in the portal. */
    public const int LENGTH = 10_000;

    /** Stands above the words of our mails, so that an answer is told apart from what it quotes in every language. */
    private const string MARK = '/^[>\s]*##-[^\n]*-##\s*\z/u';

    /** @return array{0: string, 1: string} the new words, and the rest */
    public static function split(string $text, bool $answer): array
    {
        $text = self::withoutKeys($text);
        [$own, $rest] = $answer ? self::cut($text) : [$text, ''];
        if (mb_strlen($own) > self::LENGTH) {
            $rest = trim(mb_substr($own, self::LENGTH)."\n\n".$rest);
            $own = mb_substr($own, 0, self::LENGTH);
        }

        return [trim($own), $rest];
    }

    /** The links and ids of our mails work for whoever has them: they are not for all who read a request. */
    private static function withoutKeys(string $text): string
    {
        $text = preg_replace_callback('~\S++~', fn (array $m): string => self::withoutLink($m[0]), $text) ?? $text;

        return preg_replace('/\br[qk]-[a-f0-9]{64}\b\S*/', '', $text) ?? $text;
    }

    /**
     * Some mail programs put our link into one of their own, written anew once or twice. Looked for in steps: one
     * pattern for the whole link would try a very long word again from each of its places.
     */
    private static function withoutLink(string $word): string
    {
        $between = '(?:/|_|%(?:25)*+2F)';
        if (preg_match('~<?https?://~i', $word, $start, PREG_OFFSET_CAPTURE) !== 1
            || (int) preg_match_all("~{$between}service-(?:2D)?desk{$between}mails(?={$between})~i", $word, $ours, PREG_OFFSET_CAPTURE) === 0) {
            return $word;
        }
        [[$scheme, $from]] = $start;
        [$path, $at] = $ours[0][count($ours[0]) - 1];
        if ($at < $from + strlen($scheme)) {
            return $word;
        }
        $end = $at + strlen($path);
        $end += strcspn($word, '>)', $end);

        return substr($word, 0, $from).substr($word, ($word[$end] ?? '') === '>' ? $end + 1 : $end);
    }

    /** @return array{0: string, 1: string} */
    private static function cut(string $text): array
    {
        $lines = explode("\n", $text);
        $at = array_find_key($lines, fn (string $line): bool => preg_match(self::MARK, $line) === 1);
        $quoted = fn (string $line): bool => str_starts_with(ltrim($line), '>');
        $first = array_find_key($lines, $quoted);
        if ($at === null || ($first !== null && $first < $at)) {
            $at = $first;
        }
        if ($at === null) {
            return [$text, ''];
        }
        // Words between or below the quoted lines answer them there: then the mail is shown as it was written.
        if ($quoted($lines[$at]) && array_any(array_slice($lines, $at), fn (string $line): bool => trim($line) !== '' && ! $quoted($line))) {
            return [$text, ''];
        }
        $at = self::intro($lines, $at);
        $own = trim(implode("\n", array_slice($lines, 0, $at)));

        // Without a word of its own the mail is all there is to read.
        return $own === '' ? [$text, ''] : [$own, trim(implode("\n", array_slice($lines, $at)), "\n")];
    }

    /**
     * The lines a mail program writes above a quote, such as "On Monday Selma wrote:" or the lines From, Sent and To.
     *
     * @param  list<string>  $lines
     */
    private static function intro(array $lines, int $at): int
    {
        $above = function (int $from) use ($lines): int {
            while ($from > 0 && trim($lines[$from - 1]) === '') {
                $from--;
            }

            return $from;
        };
        $end = $above($at);
        $start = $end;
        while ($start > 0 && $end - $start < 8 && trim($lines[$start - 1]) !== '') {
            $start--;
        }
        $block = array_slice($lines, $start, $end - $start);
        $named = count(array_filter($block, fn (string $line): bool => preg_match('/^\W{0,2}[\p{L} ]{2,20}:\W{0,2}\s*\S/u', $line) === 1));
        if ($named >= 3 || ($named >= 2 && $named === count($block))) {
            $rule = $above($start);

            return $rule > 0 && preg_match('/^\s*[-_]{5,}/', $lines[$rule - 1]) === 1 ? $rule - 1 : $start;
        }
        if ($block !== [] && count($block) <= 3 && preg_match('/:\s*\z/', $block[count($block) - 1]) === 1) {
            return $start;
        }

        return $end > 0 && preg_match('/^\s*[-_]{5,}/', $lines[$end - 1]) === 1 ? $end - 1 : $at;
    }
}
