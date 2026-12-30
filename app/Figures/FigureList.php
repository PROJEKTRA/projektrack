<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Figures;

use App\Authorization\Permissions;
use App\I18n\Strings;
use App\Models\ApiToken;
use App\Models\User;
use App\Modules\TenantModules;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Validation\ValidationException;

/**
 * The one list of figures (S-2044). A module adds its own once; everything that offers figures to choose, and the
 * API, reads them here, so a figure is counted and explained in one place.
 *
 * @phpstan-import-type FigureRow from FigureSource
 *
 * @phpstan-type FigureValue array{figure: string, unit: string, project?: array{id: string, name: string}, customer?: array{id: string, name: string}, person?: array{id: string, name: string}, month?: string, currency?: string, state: 'known'|'not_known', value: int|null, missing: int, left_out?: int}
 */
final class FigureList
{
    public const array BY = ['project', 'customer', 'person', 'month'];

    /** Whole years a question may span; by month or person there are many more rows. */
    private const int MONTHS = 120;

    private const int MONTHS_IN_DETAIL = 24;

    private const int ROWS = 10_000;

    /** Figures times months times projects one question may count. */
    private const int NUMBERS = 50_000;

    /** @var array<string, array{module: string, source: class-string<FigureSource>, figure: Figure}> by key */
    private array $figures = [];

    public function __construct(private readonly Container $container) {}

    /** @param class-string<FigureSource> $source */
    public function add(string $module, string $source, Figure ...$figures): void
    {
        foreach ($figures as $figure) {
            $this->figures[$figure->key] = ['module' => $module, 'source' => $source, 'figure' => $figure];
        }
    }

    /**
     * What the person may ask for, over the API with the scopes of the token.
     *
     * @return list<array{key: string, unit: string, by: list<string>, period: bool, name: string, formula: string}>
     */
    public function for(User $user): array
    {
        $strings = $this->container->make(Strings::class);

        return array_map(fn (array $entry): array => [
            'key' => $entry['figure']->key, 'unit' => $entry['figure']->unit, 'by' => $entry['figure']->by, 'period' => $entry['figure']->period,
            'name' => $strings->get("{$entry['module']}:figure.{$entry['figure']->key}"), 'formula' => $strings->get("{$entry['module']}:figure.{$entry['figure']->key}_formula"),
        ], array_values(array_filter($this->here(), fn (array $entry): bool => $this->allowed($entry['figure'], $user))));
    }

    /**
     * Values of figures by one or more of BY. Sums are made here, once for each currency; with one part not known the
     * sum is not known.
     *
     * @param  list<string>  $keys
     * @param  list<string>  $by
     * @return list<FigureValue>
     */
    public function values(User $user, array $keys, array $by, string $from, string $to): array
    {
        $here = $this->here();
        $this->check($keys, $by, $from, $to, $here);
        foreach ($keys as $key) {
            abort_unless(isset($here[$key]) && $this->allowed($here[$key]['figure'], $user, in_array('person', $by, true)), 403);
        }
        $asked = [];
        foreach ($keys as $key) {
            $asked[$here[$key]['source']][] = $key;
        }
        $months = in_array('month', $by, true) ? self::months($from, $to) : [[null, $from, $to]];
        $found = [];
        foreach ($asked as $own) {
            $source = $this->container->make($here[$own[0]]['source']);
            $found[] = $source instanceof FigureSource ? $source->rows($own, in_array('person', $by, true), array_map(fn (array $month): array => [$month[1], $month[2]], $months), $user) : [];
        }
        $values = [];
        foreach ($months as $i => [$month]) {
            foreach ($found as $rows) {
                $values += $this->together($rows[$i] ?? [], $by, $month, $here);
                if (count($values) > self::ROWS) {
                    throw ValidationException::withMessages(['figures' => __('core:figures.too_many', ['rows' => self::ROWS])]);
                }
            }
        }

        return array_values($values);
    }

    /** Asked by a source before its work, as only it knows of how many things it has to count. */
    public static function fits(int $numbers): void
    {
        if ($numbers > self::NUMBERS) {
            throw ValidationException::withMessages(['figures' => __('core:figures.too_large', ['asked' => $numbers, 'most' => self::NUMBERS])]);
        }
    }

    /**
     * @param  list<FigureRow>  $rows
     * @param  list<string>  $by
     * @param  array<string, array{module: string, source: class-string<FigureSource>, figure: Figure}>  $here
     * @return array<string, FigureValue>
     */
    private function together(array $rows, array $by, ?string $month, array $here): array
    {
        $values = [];
        /** @var array<string, array{0: int|null, 1: int}> $sums value and what is missing */
        $sums = [];
        $leftOut = [];
        foreach ($rows as $row) {
            $of = array_intersect_key($row['of'], array_flip($by));
            $id = implode('|', [$row['figure'], $month, $row['currency'], ...array_column($of, 'id')]);
            if ($row['left_out'] ?? false) {
                $leftOut[$id] = ($leftOut[$id] ?? 0) + 1;

                continue;
            }
            [$sum, $missing] = $sums[$id] ?? [0, 0];
            $sums[$id] = [$sum === null || $row['value'] === null ? null : $sum + $row['value'], $missing + $row['missing']];
            $value = ['figure' => $row['figure'], 'unit' => $here[$row['figure']]['figure']->unit, 'state' => $sums[$id][0] === null ? 'not_known' : 'known', 'value' => $sums[$id][0], 'missing' => $sums[$id][1]];
            foreach (['project', 'customer', 'person'] as $part) {
                if (isset($of[$part])) {
                    $value[$part] = $of[$part];
                }
            }
            if ($month !== null) {
                $value['month'] = $month;
            }
            if ($row['currency'] !== null) {
                $value['currency'] = $row['currency'];
            }
            $values[$id] = $value;
        }
        // A sum with nothing in it is not there, and by project each one says enough by not being there.
        foreach ($values as $id => $value) {
            if (isset($leftOut[$id])) {
                $values[$id] = [...$value, 'left_out' => $leftOut[$id]];
            }
        }

        return $values;
    }

    /**
     * @param  list<string>  $keys
     * @param  list<string>  $by
     * @param  array<string, array{module: string, source: class-string<FigureSource>, figure: Figure}>  $here
     */
    private function check(array $keys, array $by, string $from, string $to, array $here): void
    {
        $most = array_intersect($by, ['month', 'person']) === [] ? self::MONTHS : self::MONTHS_IN_DETAIL;
        if (CarbonImmutable::parse($from, 'UTC')->addMonths($most)->toDateString() <= $to) {
            throw ValidationException::withMessages(['to' => __('core:figures.period_too_long', ['months' => $most])]);
        }
        foreach ($keys as $key) {
            if (! isset($here[$key])) {
                throw ValidationException::withMessages(['figures' => __('core:figures.unknown', ['figure' => $key])]);
            }
            // Shares cannot be added over projects; those of a person are counted for each month by themselves.
            if ($here[$key]['figure']->unit === 'percent' && in_array('project', $here[$key]['figure']->by, true) && ! in_array('project', $by, true)) {
                throw ValidationException::withMessages(['by' => __('core:figures.not_by', ['figure' => $key, 'by' => implode(', ', $by)])]);
            }
            foreach (array_diff($by, $here[$key]['figure']->by) as $wrong) {
                throw ValidationException::withMessages(['by' => __('core:figures.not_by', ['figure' => $key, 'by' => $wrong])]);
            }
        }
    }

    /** @return array<string, array{module: string, source: class-string<FigureSource>, figure: Figure}> those of the modules that are switched on */
    private function here(): array
    {
        $modules = $this->container->make(TenantModules::class);

        return array_filter($this->figures, fn (array $entry): bool => $modules->isEnabled($entry['module']));
    }

    /** Whether the person holds the rights anywhere; the source asks again for each project. */
    private function allowed(Figure $figure, User $user, bool $people = false): bool
    {
        return array_diff($figure->permissions, $this->container->make(Permissions::class)->anywhere($user)) === []
            && (! $user->currentAccessToken() instanceof ApiToken || array_all([...$figure->scopes, ...($people ? $figure->personScopes : [])], fn (string $scope): bool => $user->tokenCan($scope)));
    }

    /** @return non-empty-list<array{0: string, 1: string, 2: string}> each month with its first and last day in the period */
    private static function months(string $from, string $to): array
    {
        $months = [];
        $at = CarbonImmutable::parse($from, 'UTC')->startOfMonth();
        do {
            $months[] = [$at->format('Y-m'), max($from, $at->toDateString()), min($to, $at->endOfMonth()->toDateString())];
            $at = $at->addMonth();
        } while ($at->toDateString() <= $to);

        return $months;
    }
}
