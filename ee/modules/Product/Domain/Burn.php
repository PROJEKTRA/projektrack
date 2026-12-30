<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Product\Domain;

use App\Models\User;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Modules\Work\Contracts\Figures;

/**
 * How the work of a release grows and shrinks (S-1943). What is counted comes from Work; here it is put into the
 * measure of the product and an end is estimated from the pace of the last four weeks.
 *
 * @phpstan-import-type Kept from Progress
 *
 * @phpstan-type Day array{day: string, all: string, done: string}
 * @phpstan-type Shown array{unit: string, days: list<Day>, end: string|null, why: string|null}
 */
final class Burn
{
    /** The pace is that of the last four weeks; with less than two weeks of finished work nothing is said. */
    private const int WINDOW = 28;

    private const int LEAST = 14;

    /** Ten years on is no plan. */
    private const int FAR = 3650;

    public function __construct(private readonly Figures $figures, private readonly Progress $progress, private readonly TenantContext $context) {}

    /**
     * The days of a release until now, still by project: this is kept when it goes out.
     *
     * @return array<string, Kept>|null by day; null when it is too big to be rebuilt
     */
    public function days(Product $product, Release $release): ?array
    {
        $zone = $this->context->current()->timezone;
        $now = CarbonImmutable::now($zone);
        $made = CarbonImmutable::instance($release->created_at)->setTimezone($zone)->toDateString();
        $start = $release->starts_on?->toDateString();
        $days = $this->figures->days($release->id, $now, $start !== null && $start <= $now->toDateString() ? $start : $made);

        return $days === null ? null : array_map(fn (array $by): array => $this->progress->keep($product, $by), $days);
    }

    /** @return Shown "why" says why there is no estimated end: early, still, done or out; or big, where there are no days either */
    public function read(Product $product, Release $release, User $user): array
    {
        $out = $release->closed_at !== null && $release->result !== null;
        $kept = $release->days ?? ($out ? null : $this->days($product, $release));
        if ($kept === null) {
            return ['unit' => $product->measure, 'days' => [], 'end' => null, 'why' => 'big'];
        }
        $unit = array_first($kept)['unit'] ?? $product->measure;
        $sums = array_map(fn (array $k): array => $this->progress->sums($k, $user), $kept);
        $days = [];
        foreach ($sums as $day => $s) {
            $days[] = ['day' => $day, 'all' => Progress::text($unit, $s['all']), 'done' => Progress::text($unit, $s['done'])];
        }
        [$end, $why] = $out ? [null, 'out'] : self::end($sums);

        return ['unit' => $unit, 'days' => $days, 'end' => $end, 'why' => $why];
    }

    /**
     * @param  array<string, array{all: int, done: int}>  $sums
     * @return array{string|null, string|null}
     */
    private static function end(array $sums): array
    {
        $days = array_keys($sums);
        $sums = array_values($sums);
        $last = count($sums) - 1;
        $first = array_find_key($sums, fn (array $s): bool => $s['done'] > 0);
        if ($first === null || $last - $first < self::LEAST) {
            return [null, 'early'];
        }
        $left = $sums[$last]['all'] - $sums[$last]['done'];
        if ($left <= 0) {
            return [null, 'done'];
        }
        $window = min(self::WINDOW, $last);
        $pace = $sums[$last]['done'] - $sums[$last - $window]['done'];
        // Whole days, rounded up; no float.
        $more = $pace <= 0 ? self::FAR + 1 : intdiv($left * $window + $pace - 1, $pace);

        return $more > self::FAR ? [null, 'still'] : [CarbonImmutable::parse($days[$last])->addDays($more)->toDateString(), null];
    }
}
