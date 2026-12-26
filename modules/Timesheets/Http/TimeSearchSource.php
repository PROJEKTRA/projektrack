<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Timesheets\Http;

use App\Models\User;
use App\Search\SearchHit;
use App\Search\SearchSource;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Modules\Projects\Contracts\ProjectDirectory;
use Modules\Timesheets\Domain\TimeEntry;

/** "0:30 website offline page" in the command palette: time to add to a work package of the person (S-1847). */
final readonly class TimeSearchSource implements SearchSource
{
    public function __construct(private ProjectDirectory $projects, private TenantContext $tenant) {}

    public function key(): string
    {
        return 'time';
    }

    public function module(): string
    {
        return 'timesheets';
    }

    public function scope(): string
    {
        return 'timesheets:read';
    }

    public function label(): string
    {
        return 'timesheets:quick.title';
    }

    public function search(User $user, string $term, int $limit): array
    {
        $read = self::read($term);
        if ($read === null || ! $user->can('timesheets.book')) {
            return [];
        }
        [$minutes, $yesterday, $words] = $read;
        $today = CarbonImmutable::now($user->timezone ?? $this->tenant->current()->timezone);
        $date = ($yesterday ? $today->subDay() : $today)->toDateString();
        $packages = $this->projects->bookable($user->id, $date);
        // What was worked on lately stands first.
        $lately = TimeEntry::query()->where('user_id', $user->id)->where('work_date', '>=', $today->subDays(30)->toDateString())->orderByDesc('work_date')->orderByDesc('id')->pluck('work_package_id')->unique()->values()->flip();
        usort($packages, fn (array $a, array $b): int => ($lately[$a['id']] ?? PHP_INT_MAX) <=> ($lately[$b['id']] ?? PHP_INT_MAX));
        $fits = TimesheetController::choices($user->id, $packages);
        // The first words name the work package, as many as fit one; the rest is the text.
        $text = [];
        foreach ($words as $n => $word) {
            $more = array_values(array_filter($fits, fn (array $c): bool => str_contains(self::plain($c['text']), self::plain($word))));
            if ($more === []) {
                if ($n === 0) {
                    return [];
                }
                $text = array_slice($words, $n);
                break;
            }
            $fits = $more;
        }
        $text = implode(' ', $text);
        $time = sprintf('%d:%02d', intdiv($minutes, 60), $minutes % 60);
        $day = __($yesterday ? 'timesheets:quick.yesterday' : 'timesheets:quick.today');

        return array_map(function (array $c) use ($minutes, $date, $text, $time, $day): SearchHit {
            [$package, $job] = [...explode(':', $c['value']), null];

            return new SearchHit($c['value'], $c['text'].($text === '' ? '' : ": {$text}"), "{$time}, {$day}", route('timesheets.index', ['date' => $date], false), [
                'url' => route('timesheets.book', [], false),
                'data' => ['work_package_id' => $package, ...($job === null ? [] : ['job_role_id' => $job]), 'date' => $date, 'minutes' => $minutes, 'description' => $text === '' ? null : $text, 'add' => true],
                'done' => __('timesheets:quick.done', ['time' => $time, 'name' => $c['text'], 'day' => $day]),
                'undone' => __('timesheets:quick.undone', ['time' => $time]),
            ]);
        }, array_slice($fits, 0, $limit));
    }

    /**
     * Time and day, in any order, before the other words; null when no time was typed.
     *
     * @return array{0: int, 1: bool, 2: list<string>}|null
     */
    private static function read(string $term): ?array
    {
        $rest = strtr($term, array_combine(mb_str_split('۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩٫'), [...range('0', '9'), ...range('0', '9'), '.']));
        $minutes = $yesterday = null;
        $bare = false;
        for ($i = 0; $i < 2; $i++) {
            if ($minutes === null && preg_match('/^(\d{1,2}):([0-5]\d)(?:\s*h)?(?=\s|$)/iu', $rest, $m) === 1) {
                $minutes = (int) $m[1] * 60 + (int) $m[2];
            } elseif ($minutes === null && preg_match('/^(\d{1,3})\s*(?:min|m)(?=\s|$)/iu', $rest, $m) === 1) {
                $minutes = (int) $m[1];
            } elseif ($minutes === null && preg_match('/^(\d{1,2})(?:[.,](\d{1,2}))?(\s*h)?(?=\s|$)/iu', $rest, $m) === 1) {
                // Hundredths of an hour in whole numbers, half a minute up, as in the timesheet.
                $minutes = intdiv(((int) $m[1] * 100 + (int) str_pad($m[2] ?? '', 2, '0')) * 60 + 50, 100);
                $bare = ($m[2] ?? '') === '' && ($m[3] ?? '') === '';
            } elseif ($yesterday === null && preg_match('/^('.self::words('yesterday').')(?=\s|$)/iu', $rest, $m) === 1) {
                $yesterday = true;
            } elseif ($yesterday === null && preg_match('/^('.self::words('today').')(?=\s|$)/iu', $rest, $m) === 1) {
                $yesterday = false;
            } else {
                break;
            }
            $rest = ltrim(mb_substr($rest, mb_strlen($m[0])));
        }
        $words = array_values(array_filter(preg_split('/\s+/u', $rest) ?: [], fn (string $w): bool => $w !== ''));

        // A number alone is more likely the number of something.
        return $minutes === null || $minutes < 1 || $minutes > 1440 || ($bare && $words === []) ? null : [$minutes, $yesterday ?? false, $words];
    }

    /** The words of the language of the person, and the English ones. */
    private static function words(string $day): string
    {
        return implode('|', array_map(fn (string $w): string => preg_quote(trim($w), '/'), explode(',', __("timesheets:quick.words.{$day}").",{$day}")));
    }

    private static function plain(string $text): string
    {
        return mb_strtolower(Str::ascii($text)) ?: mb_strtolower($text);
    }
}
