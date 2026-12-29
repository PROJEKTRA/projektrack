<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\CommandWindow\Domain;

use App\Domain\Money\Amount;
use App\I18n\Countries;
use IntlDateFormatter;
use Locale;

/**
 * Whether what a model says it read stands in the line it names, as a person
 * would read it there. What can be read two ways stands nowhere: the person
 * fills it in.
 */
final class Evidence
{
    /** In which months and countries are written. */
    private const array LANGUAGES = ['bs', 'hr', 'sr_Latn', 'en', 'de', 'de_AT', 'fr', 'es', 'ar', 'fa@calendar=gregorian'];

    private const array CURRENCIES = ['KM' => 'BAM', '€' => 'EUR', 'EURO' => 'EUR', '£' => 'GBP', 'US$' => 'USD'];

    /** Known without a figure beside them. */
    private const array USUAL = ['BAM', 'EUR', 'USD', 'GBP', 'CHF', 'RSD'];

    private const array COUNTRY_ALIASES = ['BA' => ['bih', 'bosna', 'bosnia'], 'US' => ['usa', 'united states of america'], 'GB' => ['uk', 'england', 'great britain'], 'CZ' => ['czech republic']];

    /** Before a postal code. */
    private const array PLATES = ['DE' => 'D', 'AT' => 'A', 'FR' => 'F', 'IT' => 'I'];

    private const string MINUS = '[-\x{2212}\x{2013}\x{2014}]';

    /** @var array<int, string> */
    private static array $months = [];

    /**
     * The next line counts only where the named one has nothing of this kind.
     *
     * @param  'text'|'long'|'name'|'word'|'day'|'time'|'number'|'percent'|'currency'|'country'  $kind
     * @param  bool  $cells  figures of a table can stand side by side: "10 800,00" are two
     * @return string|null the part of the line it is in; null when it does not stand there
     */
    public static function of(string $value, string $kind, string $line, string $next = '', bool $cells = false): ?string
    {
        if ($kind === 'word') {
            return self::around($line, 0);
        }
        if (in_array($kind, ['text', 'long', 'name'], true)) {
            $at = self::words($value, $line);
            if ($at !== null) {
                return self::around($line, $at);
            }
            $at = $next === '' ? null : self::words($value, "{$line} {$next}");
            if ($at !== null) {
                return self::around("{$line} {$next}", $at);
            }

            // Words of its own may be the model's; names, figures and addresses may not.
            return $kind === 'name' || preg_match('/[\p{N}@]/u', $value) === 1 ? null : self::around($line, 0);
        }
        $wanted = in_array($kind, ['number', 'percent'], true) ? self::plain($value) : $value;
        foreach ([$line, $next] as $text) {
            $latin = self::digits($text);
            $readings = match ($kind) {
                'number', 'percent' => self::figures($latin, $kind === 'percent', $cells),
                'day' => self::days($latin, $value),
                'time' => self::times($latin),
                'currency' => self::currencies($latin),
                'country' => self::countries($latin, $value),
            };
            foreach ($readings as [$read, $at]) {
                if ($read === $wanted) {
                    return self::around($text, $at === 0 ? 0 : mb_strlen(substr($latin, 0, $at)));
                }
            }
            if ($readings !== []) {
                return null;
            }
        }

        return null;
    }

    /** "KM" and "€" as three letters. */
    public static function currency(string $said): string
    {
        return self::CURRENCIES[mb_strtoupper($said)] ?? strtoupper($said);
    }

    /** As much of a line as a person can compare. */
    public static function around(string $line, int $at): string
    {
        if (mb_strlen($line) <= 200) {
            return $line;
        }
        $start = max(0, min($at - 90, mb_strlen($line) - 190));

        return ($start === 0 ? '' : '…').trim(mb_substr($line, $start, 190)).($start + 190 >= mb_strlen($line) ? '' : '…');
    }

    /**
     * Whole words and numbers only, however they are spaced: "200 000 000 001" is 200000000001, but "4200000000001" is not.
     *
     * @return int|null where, in characters
     */
    private static function words(string $value, string $text): ?int
    {
        $value = mb_strtolower(self::digits($value));
        $text = mb_strtolower(self::digits($text));
        if (str_contains($value, '@')) {
            return preg_match('/(?<![\p{L}\p{N}._%+-])'.preg_quote($value, '/').'(?![\p{L}\p{N}_-]|\.[\p{L}\p{N}])/u', $text, $m, PREG_OFFSET_CAPTURE) === 1 ? mb_strlen(substr($text, 0, $m[0][1])) : null;
        }
        $wanted = (string) preg_replace('/[^\p{L}\p{N}]+/u', '', $value);
        preg_match_all('/[\p{L}\p{N}]+/u', $text, $m, PREG_OFFSET_CAPTURE);
        [$all, $starts, $ends] = ['', [], []];
        foreach ($m[0] as [$word, $offset]) {
            $starts[strlen($all)] = $offset;
            $all .= $word;
            $ends[strlen($all)] = true;
        }
        $at = $wanted === '' ? false : strpos($all, $wanted);
        while ($at !== false && ! isset($starts[$at], $ends[$at + strlen($wanted)])) {
            $at = strpos($all, $wanted, $at + 1);
        }

        return $at === false ? null : mb_strlen(substr($text, 0, $starts[$at]));
    }

    /** @return list<array{string|null, int}> each figure and where it is; null for one that is negative or can be read two ways */
    private static function figures(string $text, bool $percent, bool $cells): array
    {
        // The parts of a day or a time are no figures.
        $text = (string) preg_replace_callback('/(?<![0-9])(?:[0-9]{4}([-\/.])[0-9]{1,2}\1[0-9]{1,2}|[0-9]{1,2}([-\/.]) ?[0-9]{1,2}\2 ?(?:[0-9]{4}|[0-9]{2})|[0-9]{1,2}:[0-9]{2}(?::[0-9]{2})?)(?![0-9]|[.,][0-9])/', fn (array $m): string => str_repeat('_', strlen($m[0])), $text);
        $minus = self::MINUS;
        $unit = '(?:(?:[A-Z]{2,3}|[€$£]) ?)?';
        $found = [];
        foreach ($cells ? ['[0-9]{1,3}(?: [0-9]{3})+(?![0-9])|[0-9]+', '[0-9]+'] : ['[0-9]{1,3}(?: [0-9]{3})+(?![0-9])|[0-9]+'] as $whole) {
            preg_match_all("/(?<minus>(?<![\\p{L}\\p{N}]){$minus}{$unit}|[:|] ?{$minus} {$unit})?(?<![0-9])(?<figure>(?:{$whole})(?:[.,'’][0-9]+)*)(?<back>{$minus}(?![\\p{L}\\p{N}]))?(?<percent> ?(?:%|posto\\b|prozent\\b|percent\\b|per cent\\b|pour cent\\b|por ciento\\b|بالمئة|بالمائة|في المئة|درصد))?/iu", $text, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL);
            foreach ($m as $one) {
                if (($one['percent'][0] !== null) !== $percent) {
                    continue;
                }
                $at = $one['figure'][1];
                $figure = (string) $one['figure'][0];
                // Bookkeepers write a negative figure in brackets.
                $negative = $one['minus'][0] !== null || $one['back'][0] !== null || (($text[$at - 1] ?? '') === '(' && ($text[$at + strlen($figure)] ?? '') === ')' && $at > 0);
                // "Rabatt -10 %" is a discount of ten.
                $found[] = [$negative && ! $percent ? null : self::read($figure), $at];
            }
        }

        return $found;
    }

    /** What a figure says in every way of writing it; null for "1.500", which is one and a half or fifteen hundred. */
    private static function read(string $figure): ?string
    {
        $figure = str_replace('’', "'", $figure);

        return match (true) {
            preg_match("/^([0-9]{1,3}(?:[ '][0-9]{3})+)(?:[.,]([0-9]{1,4}))?\z/", $figure, $m) === 1,
            preg_match('/^([0-9]{1,3}(?:\.[0-9]{3})+),([0-9]{1,4})\z/', $figure, $m) === 1, preg_match('/^([0-9]{1,3}(?:,[0-9]{3})+)\.([0-9]{1,4})\z/', $figure, $m) === 1,
            preg_match('/^([0-9]{1,3}(?:(?:\.[0-9]{3}){2,}|(?:,[0-9]{3}){2,}))\z/', $figure, $m) === 1 => self::plain(preg_replace('/[^0-9]/', '', $m[1]).'.'.($m[2] ?? '')),
            preg_match('/^([0-9]+)(?:[.,]([0-9]{1,4}))?\z/', $figure, $m) === 1 => strlen($m[2] ?? '') === 3 && strlen($m[1]) <= 3 && (int) $m[1] !== 0 ? null : self::plain($m[1].'.'.($m[2] ?? '')),
            default => null,
        };
    }

    /** One spelling for one number. */
    private static function plain(string $number): string
    {
        [$whole, $part] = [...explode('.', $number, 2), ''];
        $whole = ltrim($whole, '0');
        $part = rtrim($part, '0');

        return ($whole === '' ? '0' : $whole).($part === '' ? '' : ".{$part}");
    }

    /** @return list<array{string|null, int}> null for "12/04/2026": a day in April or in December */
    private static function days(string $text, string $day): array
    {
        $found = [];
        preg_match_all('/(?<![0-9])(?:([0-9]{4})([-\/.])([0-9]{1,2})\2([0-9]{1,2})|([0-9]{1,2})([-\/.]) ?([0-9]{1,2})\6 ?([0-9]{4}|[0-9]{2}))(?![0-9])/', $text, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL);
        foreach ($m as $one) {
            $part = fn (int $i): int => (int) ($one[$i][0] ?? 0);
            if ($one[1][0] !== null) {
                [$y, $month, $d] = [$part(1), $part(3), $part(4)];
            } else {
                [$d, $month, $y] = [$part(5), $part(7), $part(8) < 100 ? 2000 + $part(8) : $part(8)];
                if ($one[6][0] !== '.') {
                    if ($d <= 12 && $month <= 12 && $d !== $month) {
                        $found[] = [null, $one[0][1]];

                        continue;
                    }
                    [$d, $month] = $month > 12 ? [$month, $d] : [$d, $month];
                }
            }
            $found[] = [checkdate($month, $d, $y) ? sprintf('%04d-%02d-%02d', $y, $month, $d) : null, $one[0][1]];
        }
        if ($found !== []) {
            return $found;
        }
        // Else in words, the day beside its month.
        [$y, $month, $d] = array_map(intval(...), explode('-', $day));
        $lower = self::folded($text);
        $year = preg_match('/(?<![0-9])[0-9]{4}(?![0-9])/', $lower) === 1 ? (string) $y : sprintf("%02d\z", $y % 100);
        if (preg_match("/(?<![0-9]){$year}(?![0-9])/", $lower) !== 1) {
            return [];
        }
        preg_match_all('/(?:(?<![0-9])(?<before>[0-9]{1,2})(?:\.|st|nd|rd|th|er|º)?[ \/-]?(?:of |de )?)?(?<!\p{L})(?:'.self::month($month).')(?:a|u|om)?\.?(?!\p{L})(?: ?(?<after>[0-9]{1,2})(?:st|nd|rd|th)?(?![0-9]))?/u', $lower, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL);
        foreach ($m as $one) {
            $found[] = [(int) ($one['before'][0] ?? $one['after'][0] ?? 0) === $d ? $day : null, $one[0][1]];
        }

        return $found;
    }

    /** The names of a month in every language, as a pattern. */
    private static function month(int $month): string
    {
        return self::$months[$month] ??= implode('|', array_unique(array_merge(...array_map(fn (string $locale): array => array_map(
            // Bosnian writes "decembra" for the "decembar" of the lists.
            fn (string $pattern): string => preg_replace('/bar\z/', 'ba?r', preg_quote(rtrim(self::folded((string) (new IntlDateFormatter($locale, IntlDateFormatter::NONE, IntlDateFormatter::NONE, 'UTC', str_contains($locale, 'calendar') ? IntlDateFormatter::TRADITIONAL : IntlDateFormatter::GREGORIAN, $pattern))->format((int) gmmktime(12, 0, 0, $month, 15, 2027))), '.'), '/')) ?? '',
            ['MMMM', 'LLLL', 'MMM'],
        ), self::LANGUAGES))));
    }

    /** @return list<array{string|null, int}> */
    private static function times(string $text): array
    {
        preg_match_all('/(?<![0-9])([0-9]{1,2})[:.]([0-9]{2})(?![0-9])/', $text, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

        return array_map(fn (array $one): array => [sprintf('%02d:%s', (int) $one[1][0], $one[2][0]), $one[0][1]], $m);
    }

    /** @return list<array{string|null, int}> null where more than one stands, or a "$" that can be of many countries */
    private static function currencies(string $text): array
    {
        preg_match_all('/US\$|[€£$]|(?<!\p{L})(?:[A-Z]{3}|KM|[Ee]uro|EURO)(?!\p{L})/u', $text, $m, PREG_OFFSET_CAPTURE);
        $found = [];
        foreach ($m[0] as [$sign, $at]) {
            $code = self::currency($sign);
            $beside = preg_match('/[0-9][.,-]* ?\z/', substr($text, max(0, $at - 6), min($at, 6))) === 1 || preg_match('/^ ?-?[0-9]/', substr($text, $at + strlen($sign), 4)) === 1;
            if ($sign === '$') {
                $found[] = [null, $at];
            } elseif (in_array($code, self::USUAL, true) || ($beside && Amount::isCurrency($code))) {
                $found[] = [$code, $at];
            }
        }

        return count(array_unique(array_column($found, 0))) > 1 ? [[null, 0]] : $found;
    }

    /** @return list<array{string|null, int}> by its name, before a postal code, or as the letters of a VAT number */
    private static function countries(string $text, string $code): array
    {
        if (! in_array($code, Countries::CODES, true)) {
            return [];
        }
        $names = array_unique([...self::COUNTRY_ALIASES[$code] ?? [], ...array_map(fn (string $locale): string => self::folded((string) Locale::getDisplayRegion("und-{$code}", $locale)), self::LANGUAGES), self::folded(Countries::name($code, 'bs'))]);
        $plate = isset(self::PLATES[$code]) ? '|(?<![\\p{L}\\p{N}])'.self::PLATES[$code].'[- ][0-9]{4,5}(?![0-9])' : '';
        // In small letters it is a word.
        $plate .= $code === 'US' ? '|(?<!\\p{L})SAD(?!\\p{L})' : '';
        $found = preg_match('/(?<!\p{L})(?:'.implode('|', array_map(fn (string $name): string => preg_quote($name, '/'), $names)).')(?!\p{L})/u', self::folded($text), $m, PREG_OFFSET_CAPTURE) === 1
            || preg_match("/(?:^|[,(|\\/] ?){$code}(?=\$|[,)|.])|(?<![\\p{L}\\p{N}]){$code}(?:-[0-9]{3,}| ?U?[0-9]{6,12}(?![0-9])){$plate}/u", $text, $m, PREG_OFFSET_CAPTURE) === 1;

        return $found ? [[$code, $m[0][1]]] : [];
    }

    /** Small letters without marks. */
    private static function folded(string $text): string
    {
        return (string) preg_replace('/\p{M}+/u', '', mb_strtolower($text));
    }

    /** Arabic and Persian digits and marks as those of the program: one sign for one. */
    private static function digits(string $text): string
    {
        return strtr($text, ['٫' => '.', '٬' => "'", '٪' => '%', ...array_combine(mb_str_split('۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩'), array_map(strval(...), [...range(0, 9), ...range(0, 9)]))]);
    }
}
