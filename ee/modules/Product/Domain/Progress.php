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
 * What a person reads of figures that Work counted (ADR-0014): added up over the projects they may open, or over all
 * when the company says so.
 *
 * @phpstan-import-type Figure from Figures
 * @phpstan-import-type Sum from Figures
 *
 * @phpstan-type Shown array{unit: string, all: string, done: string, percent: int|null, count: int, done_count: int, missing: int, beyond: bool}
 */
final class Progress
{
    public function __construct(private readonly ProductTasks $tasks, private readonly Settings $settings) {}

    /** Whether everybody reads the whole figure, also of projects they cannot open. */
    public function whole(): bool
    {
        return $this->settings->get('product.whole_figures') === true;
    }

    /**
     * @template T
     *
     * @param  array<string, T>  $by  project => anything counted by project
     * @return array<string, T> what the person may read of it
     */
    public function readable(array $by, User $user): array
    {
        $seen = $this->tasks->projectIds($user);

        return $seen === null || $this->whole() ? $by : array_intersect_key($by, array_flip($seen));
    }

    /**
     * @param  array<string, Figure>  $by  project => figure
     * @return Shown percent is null where there is no work, or none with an estimate; "beyond" says that work the person cannot open is counted
     */
    public function of(Product $product, array $by, User $user): array
    {
        $by = $this->readable($by, $user);
        [$all, $done] = [self::sum(array_column($by, 'all')), self::sum(array_column($by, 'done'))];
        [$unit, $a, $d, $with] = match ($product->measure ?? 'count') {
            default => ['count', $all['count'], $done['count'], $all['count']],
        };
        $seen = $this->tasks->projectIds($user);

        return [
            'unit' => $unit, 'all' => self::text($unit, $a), 'done' => self::text($unit, $d),
            // Rounded down: 100 only when nothing is left.
            'percent' => $a === 0 ? null : intdiv($d * 100, $a),
            'count' => $all['count'], 'done_count' => $done['count'], 'missing' => $all['count'] - $with,
            'beyond' => $seen !== null && array_diff(array_keys($by), $seen) !== [],
        ];
    }

    /**
     * @param  array<array-key, Sum>  $sums
     * @return Sum
     */
    public static function sum(array $sums): array
    {
        $total = ['count' => 0, 'tenths' => 0, 'minutes' => 0, 'with_points' => 0, 'with_minutes' => 0];
        foreach ($sums as $sum) {
            foreach ($total as $key => $value) {
                $total[$key] = $value + $sum[$key];
            }
        }

        return $total;
    }

    /** Tenths as "3" or "2.5"; everything else is whole. */
    public static function text(string $unit, int $amount): string
    {
        return $unit === 'points' ? intdiv($amount, 10).($amount % 10 === 0 ? '' : '.'.$amount % 10) : (string) $amount;
    }
}
