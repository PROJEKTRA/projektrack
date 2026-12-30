<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Product\Domain;

use App\Models\User;
use App\Settings\Settings;
use Modules\Work\Contracts\Figures;
use Modules\Work\Contracts\ProductTasks;

/**
 * What a person reads of figures that Work counted (ADR-0014): in the measure of the product (S-1939), added up over
 * the projects they may open, or over all when the company says so. No measure is turned into another.
 *
 * @phpstan-import-type Figure from Figures
 * @phpstan-import-type Sum from Figures
 *
 * @phpstan-type Weighed array{all: int, done: int, count: int, done_count: int, with: int, first: string|null, last: string|null}
 * @phpstan-type Kept array{unit: string, projects: array<string, Weighed>}
 * @phpstan-type Shown array{unit: string, all: string, done: string, percent: int|null, count: int, done_count: int, missing: int, first: string|null, last: string|null, beyond: bool}
 */
final class Progress
{
    /** What a product can count in: points, sizes with a number of points each, hours, or the number of tasks. */
    public const array MEASURES = ['points', 'sizes', 'minutes', 'count'];

    private const array NOTHING = ['all' => 0, 'done' => 0, 'count' => 0, 'done_count' => 0, 'with' => 0, 'first' => null, 'last' => null];

    public function __construct(private readonly ProductTasks $tasks, private readonly Settings $settings) {}

    /** Whether everybody reads the whole figure, also of projects they cannot open. */
    public function whole(): bool
    {
        return $this->settings->get('product.whole_figures') === true;
    }

    /**
     * Figures in the measure of the product, still by project: this can be kept for good.
     *
     * @param  array<string, Figure>  $by  project => figure
     * @return Kept
     */
    public function keep(Product $product, array $by): array
    {
        $unit = $product->measure;

        return ['unit' => $unit, 'projects' => array_map(fn (array $f): array => [
            'all' => $this->amount($unit, $f['all']), 'done' => $this->amount($unit, $f['done']), 'count' => $f['all']['count'], 'done_count' => $f['done']['count'],
            'with' => self::with($unit, $f['all']),
            'first' => $f['first'], 'last' => $f['last'],
        ], $by)];
    }

    /**
     * @param  Kept  $kept
     * @return Shown percent is null where there is no work, or none with an estimate; "beyond" says that work the person cannot open is counted
     */
    public function read(array $kept, User $user): array
    {
        $seen = $this->tasks->projectIds($user);
        $by = $this->open($kept, $seen);
        $sum = $this->sums($kept, $user);

        return [
            'unit' => $kept['unit'], 'all' => self::text($kept['unit'], $sum['all']), 'done' => self::text($kept['unit'], $sum['done']),
            // Rounded down: 100 only when nothing that has an estimate is left; "missing" says how many have none.
            'percent' => $sum['all'] === 0 ? null : intdiv($sum['done'] * 100, $sum['all']),
            'count' => $sum['count'], 'done_count' => $sum['done_count'], 'missing' => $sum['count'] - $sum['with'], 'first' => $sum['first'], 'last' => $sum['last'],
            'beyond' => $seen !== null && array_diff(array_keys($by), $seen) !== [],
        ];
    }

    /**
     * The same as whole numbers, points in tenths.
     *
     * @param  Kept  $kept
     * @return Weighed
     */
    public function sums(array $kept, User $user): array
    {
        $by = $this->open($kept, $this->tasks->projectIds($user));
        $sum = self::NOTHING;
        foreach ($by as $w) {
            $sum = [
                'all' => $sum['all'] + $w['all'], 'done' => $sum['done'] + $w['done'], 'count' => $sum['count'] + $w['count'], 'done_count' => $sum['done_count'] + $w['done_count'], 'with' => $sum['with'] + $w['with'],
                'first' => min($sum['first'] ?? $w['first'], $w['first'] ?? $sum['first']), 'last' => max($sum['last'], $w['last']),
            ];
        }

        return $sum;
    }

    /**
     * @param  Kept  $kept
     * @param  list<string>|null  $seen
     * @return array<string, Weighed> the projects the person may read of
     */
    private function open(array $kept, ?array $seen): array
    {
        return $seen === null || $this->whole() ? $kept['projects'] : array_intersect_key($kept['projects'], array_flip($seen));
    }

    /**
     * @param  array<string, Figure>  $by  project => figure
     * @return Shown
     */
    public function of(Product $product, array $by, User $user): array
    {
        return $this->read($this->keep($product, $by), $user);
    }

    /**
     * What is still to do, as the person may read it.
     *
     * @param  array<string, Figure>  $by  project => figure
     * @return array{amount: int, count: int, missing: int, projects: list<string>} points in tenths; "missing" is how many of the open tasks have no estimate
     */
    public function left(Product $product, array $by, User $user): array
    {
        $unit = $product->measure;
        $seen = $this->tasks->projectIds($user);
        $left = ['amount' => 0, 'count' => 0, 'missing' => 0, 'projects' => []];
        foreach ($seen === null || $this->whole() ? $by : array_intersect_key($by, array_flip($seen)) as $project => $f) {
            $count = $f['all']['count'] - $f['done']['count'];
            if ($count === 0) {
                continue;
            }
            $left = [
                'amount' => $left['amount'] + $this->amount($unit, $f['all']) - $this->amount($unit, $f['done']), 'count' => $left['count'] + $count,
                'missing' => $left['missing'] + $count - self::with($unit, $f['all']) + self::with($unit, $f['done']), 'projects' => [...$left['projects'], $project],
            ];
        }

        return $left;
    }

    /** @param Sum $sum */
    private static function with(string $unit, array $sum): int
    {
        return match ($unit) {
            'points' => $sum['with_points'],
            'sizes' => array_sum($sum['sizes']),
            'minutes' => $sum['with_minutes'],
            default => $sum['count'],
        };
    }

    /** @param Sum $sum */
    private function amount(string $unit, array $sum): int
    {
        return match ($unit) {
            'points' => $sum['tenths'],
            'minutes' => $sum['minutes'],
            'sizes' => array_sum(array_map(fn (string $size, int $n): int => $n * $this->tenthsOf($size), array_keys($sum['sizes']), $sum['sizes'])),
            default => $sum['count'],
        };
    }

    /** How many points a size counts, set by the company. */
    private function tenthsOf(string $size): int
    {
        $points = $this->settings->get('product.size_'.strtolower($size));
        [$whole, $part] = [...explode('.', is_string($points) ? $points : '0', 2), ''];

        return (int) $whole * 10 + (int) substr($part.'0', 0, 1);
    }

    /** Points and sizes are kept in tenths: "3" or "2.5"; everything else is whole. */
    public static function text(string $unit, int $amount): string
    {
        return in_array($unit, ['points', 'sizes'], true) ? intdiv($amount, 10).($amount % 10 === 0 ? '' : '.'.$amount % 10) : (string) $amount;
    }
}
