<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Ai\Domain;

/**
 * Replaces addresses, numbers and names before a text leaves, and puts them
 * back into the answer. A help, not a guarantee: a name nobody told us about
 * stays, which is why an administrator allows every kind of data.
 */
final class Redactor
{
    private const array PATTERNS = [
        'EMAIL' => '/[\w.+-]+@[\w-]+(?:\.[\w-]+)+/u',
        'IBAN' => '/\b[A-Z]{2}\d{2}(?: ?[A-Z0-9]{4}){2,7}(?: ?[A-Z0-9]{1,4})?\b/',
        // Not a day such as 01.12.2026, 01/12/2026, 01-12-26 or 01.12.26 12:30, but 01.12.26.34.56 and 01/12/26 345.
        'PHONE' => '/(?<![\w.])(?<!\d[\/-])(?!\d{1,2}([.\/-])\s?(?:0?[1-9]|1[0-2])\1\s?(?:(?:19|20)\d{2}(?![\d\/-])|\d{2}(?![\d\/-]|\.\d|\s\d+(?!\d|[:.,]\d))))(?!\d{1,2}\.\s(?:19|20)\d{2}(?!\d|\s\d+(?!\d|[:.,]\d)))(?:\+|0)\d[\d ().\/-]{5,}\d(?!\w)/',
    ];

    /** @var array<string, string> placeholder => what it stands for */
    private array $known = [];

    /** @param list<string> $names */
    public function __construct(private array $names)
    {
        $this->names = array_values(array_unique(array_filter(array_map(trim(...), $names), fn (string $n): bool => mb_strlen($n) > 2)));
        usort($this->names, fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
    }

    public function hide(string $text): string
    {
        foreach (self::PATTERNS as $kind => $pattern) {
            $text = $this->replace($text, $kind, $pattern);
        }
        // In parts: a pattern has a length limit.
        foreach (array_chunk($this->names, 200) as $names) {
            $text = $this->replace($text, 'NAME', '/(?<![\p{L}\p{N}])(?:'.implode('|', array_map(fn (string $n): string => preg_quote($n, '/'), $names)).')(?![\p{L}\p{N}])/iu');
        }

        return $text;
    }

    public function restore(string $text): string
    {
        return strtr($text, $this->known);
    }

    private function replace(string $text, string $kind, string $pattern): string
    {
        $hidden = preg_replace_callback($pattern, function (array $m) use ($kind): string {
            $known = array_search($m[0], $this->known, true);
            if (is_string($known)) {
                return $known;
            }
            $placeholder = "[{$kind}_".(count($this->known) + 1).']';
            $this->known[$placeholder] = $m[0];

            return $placeholder;
        }, $text);

        // The pattern failed (for example on text that is not UTF-8): what it could not hide must not go on as it is.
        return $hidden ?? throw new ModelFailed('encoding');
    }
}
