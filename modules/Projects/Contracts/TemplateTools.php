<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Contracts;

use Carbon\CarbonImmutable;

/**
 * Texts and days of a template. Days are counted in working days (Monday to
 * Friday) from the first day of the project, 0 being that day, so a plan
 * fits wherever it begins.
 */
final class TemplateTools
{
    private const int MOST_DAYS = 5000;

    private readonly CarbonImmutable $first;

    /** @var array<string, int> rows of each kind that found no place, as a template holds only so many */
    public array $left = [];

    /** @param list<string> $locales languages to read texts in, best first */
    public function __construct(?string $first, private readonly array $locales)
    {
        $day = CarbonImmutable::parse($first ?? 'today', 'UTC')->startOfDay();
        while ($day->isWeekend()) {
            $day = $day->addDay();
        }
        $this->first = $day;
    }

    /** A text, or the best of its languages. */
    public function text(mixed $value, int $most): ?string
    {
        if (is_array($value)) {
            $key = array_find([...$this->locales, 'en', ...array_keys($value)], fn (mixed $l): bool => is_string($value[$l] ?? null));
            $value = $key === null ? null : $value[$key];
        }
        $text = is_string($value) && mb_check_encoding($value, 'UTF-8') ? trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value)) : '';

        return $text === '' ? null : mb_substr($text, 0, $most);
    }

    public function day(mixed $number): ?string
    {
        return is_int($number) && $number >= 0 && $number <= self::MOST_DAYS ? $this->first->addWeekdays($number)->toDateString() : null;
    }

    public function number(?string $day): ?int
    {
        if ($day === null) {
            return null;
        }
        $at = CarbonImmutable::parse($day, 'UTC');

        return $at->lt($this->first) ? 0 : min(self::MOST_DAYS, (int) $this->first->diffInWeekdays($at));
    }

    /**
     * The rows of a list that are rows themselves, not more than allowed.
     *
     * @return list<array<array-key, mixed>>
     */
    public static function rows(mixed $list, int $most): array
    {
        return array_slice(array_values(array_filter(is_array($list) ? $list : [], is_array(...))), 0, $most);
    }

    /** A short name that ties things of a template together. */
    public static function ref(mixed $value): ?string
    {
        return is_string($value) && preg_match('/\A[a-z0-9_]{1,40}\z/', $value) === 1 ? $value : null;
    }
}
