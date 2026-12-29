<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Controlling\Domain;

use App\Models\User;
use Brick\Math\BigRational;
use Brick\Math\RoundingMode;
use Modules\Projects\Domain\Contract;
use Modules\Projects\Domain\Figures;
use Modules\Projects\Domain\Progress;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\WorkPackage;
use Modules\Timesheets\Contracts\CompanyDays;

/**
 * What the work done so far is worth in the plan, and what the project will cost in the end (S-1918). Planned cost
 * holds time and purchases together, so cost so far does as well. Every figure is rounded once, at its end; where a
 * part is missing or nothing can be divided it is not known.
 *
 * @phpstan-type Cost array{currency: string, planned_minor: int, planned_value_minor: int|null, earned_minor: int, actual_minor: int|null, outside_minor: int, without_cost: int, cost_index: int|null, time_index: int|null, at_completion_minor: int|null, difference_minor: int|null}
 * @phpstan-type Forecast array{day: string, percent_complete: int, hours: array{planned_minutes: int, earned_minutes: int, approved_minutes: int, outside_minutes: int, at_completion_minutes: int|null, difference_minutes: int|null}, without_planned_hours: list<string>, cost?: Cost, without_planned_cost?: list<string>, without_days?: list<string>, few_people?: bool}
 */
final readonly class EarnedValue
{
    public function __construct(private Figures $figures, private CompanyDays $days) {}

    /**
     * @param  string  $day  of the figures (Y-m-d)
     * @return Forecast amounts only for who may see cost
     */
    public function of(Project $project, User $user, string $day): array
    {
        $packages = array_values(WorkPackage::query()->where('project_id', $project->id)->orderBy('path')->get()->all());
        $contracts = array_values(Contract::query()->where('project_id', $project->id)->orderBy('number')->get()->all());
        $figures = $this->figures->of($project, $packages, $contracts, $user);
        $percent = Progress::of($packages);

        $result = ['day' => $day, 'percent_complete' => Progress::ofProject($packages), ...$this->hours($packages, $percent, $figures['packages'])];
        if (isset($figures['project']['few_people'])) {
            return [...$result, 'few_people' => true];
        }
        if (! array_key_exists('cost_total_minor', $figures['project'])) {
            return $result;
        }
        $outside = array_values(array_filter($packages, fn (WorkPackage $p): bool => $p->planned_cost_minor === null));
        // Who sees cost in sums only (S-2038) must not find a hidden package in what stands outside the plan.
        if ($outside !== [] && array_any($figures['packages'], fn (array $row): bool => isset($row['few_people']))) {
            return [...$result, 'few_people' => true];
        }

        return [...$result, ...$this->cost($project, $packages, $outside, $percent, $figures, $day)];
    }

    /**
     * @param  list<WorkPackage>  $packages
     * @param  array<string, int>  $percent
     * @param  array<string, array<string, int|null>>  $rows
     * @return array{hours: array{planned_minutes: int, earned_minutes: int, approved_minutes: int, outside_minutes: int, at_completion_minutes: int|null, difference_minutes: int|null}, without_planned_hours: list<string>}
     */
    private function hours(array $packages, array $percent, array $rows): array
    {
        $planned = $approved = $outside = 0;
        $earned = BigRational::zero();
        $without = [];
        foreach ($packages as $package) {
            $done = $rows[$package->id]['approved_minutes'] ?? 0;
            if ($package->planned_minutes === null) {
                $outside += $done;
                $without[] = $package->name;

                continue;
            }
            $planned += $package->planned_minutes;
            $approved += $done;
            $earned = $earned->plus(self::part($package->planned_minutes, $percent[$package->id] ?? 0));
        }
        $end = self::atCompletion($planned, $approved, $earned);

        return [
            'hours' => ['planned_minutes' => $planned, 'earned_minutes' => self::whole($earned), 'approved_minutes' => $approved, 'outside_minutes' => $outside, 'at_completion_minutes' => $end, 'difference_minutes' => $end === null ? null : $end - $planned],
            'without_planned_hours' => $without,
        ];
    }

    /**
     * @param  list<WorkPackage>  $packages
     * @param  list<WorkPackage>  $outside  those without a planned cost
     * @param  array<string, int>  $percent
     * @param  array{packages: array<string, array<string, int|null>>, contracts: array<string, array<string, int|null>>, project: array<string, int|null>}  $figures
     * @return array{cost: Cost, without_planned_cost: list<string>, without_days: list<string>}
     */
    private function cost(Project $project, array $packages, array $outside, array $percent, array $figures, string $day): array
    {
        $planned = 0;
        $earned = $value = BigRational::zero();
        $withoutDays = [];
        $inside = array_values(array_filter($packages, fn (WorkPackage $p): bool => $p->planned_cost_minor !== null));
        $starts = array_filter(array_map(fn (WorkPackage $p): ?string => $p->start_date?->toDateString(), $inside));
        $ends = array_filter(array_map(fn (WorkPackage $p): ?string => $p->end_date?->toDateString(), $inside));
        $working = $starts === [] || $ends === [] ? [] : $this->days->workingDays(min($starts), max($ends));
        foreach ($inside as $package) {
            $cost = $package->planned_cost_minor ?? 0;
            $planned += $cost;
            $earned = $earned->plus(self::part($cost, $percent[$package->id] ?? 0));
            [$start, $end] = [$package->start_date?->toDateString(), $package->end_date?->toDateString()];
            if ($start === null || $end === null) {
                $withoutDays[] = $package->name;

                continue;
            }
            $all = count(array_filter($working, fn (string $date): bool => $date >= $start && $date <= $end));
            $over = count(array_filter($working, fn (string $date): bool => $date >= $start && $date <= min($end, $day)));
            // Without a working day in it, a weekend counts once it is over.
            $value = $value->plus($all === 0 ? ($end <= $day ? $cost : 0) : BigRational::of($cost)->multipliedBy($over)->dividedBy($all));
        }
        $outsideCost = $missing = 0;
        foreach ($packages as $package) {
            $row = $figures['packages'][$package->id] ?? [];
            if ($package->planned_cost_minor === null) {
                $outsideCost += $row['cost_total_minor'] ?? 0;
            } else {
                $missing += $row['without_cost'] ?? 0;
            }
        }
        // For who sees cost in sums the gaps stand at the project only.
        $missing = max($missing, $outside === [] ? $figures['project']['without_cost'] ?? 0 : 0);
        $spent = ($figures['project']['cost_total_minor'] ?? 0) - $outsideCost;
        $actual = $missing > 0 ? null : $spent;
        $plannedValue = $withoutDays === [] ? $value : null;
        $end = $actual === null ? null : self::atCompletion($planned, $actual, $earned);

        return [
            'cost' => [
                'currency' => $project->currency, 'planned_minor' => $planned, 'planned_value_minor' => $plannedValue === null ? null : self::whole($plannedValue), 'earned_minor' => self::whole($earned),
                'actual_minor' => $actual, 'outside_minor' => $outsideCost, 'without_cost' => $missing,
                'cost_index' => $actual === null || $actual <= 0 || $earned->isZero() ? null : self::whole($earned->multipliedBy(100)->dividedBy($actual)),
                'time_index' => $plannedValue === null || $plannedValue->isZero() || $earned->isZero() ? null : self::whole($earned->multipliedBy(100)->dividedBy($plannedValue)),
                'at_completion_minor' => $end, 'difference_minor' => $end === null ? null : $end - $planned,
            ],
            'without_planned_cost' => array_map(fn (WorkPackage $p): string => $p->name, $outside),
            'without_days' => $withoutDays,
        ];
    }

    /** The plan times what was used, divided by what was earned with it; never from a rounded index. */
    private static function atCompletion(int $planned, int $used, BigRational $earned): ?int
    {
        return $earned->isZero() || $used <= 0 ? null : self::whole(BigRational::of($planned)->multipliedBy($used)->dividedBy($earned));
    }

    private static function part(int $amount, int $percent): BigRational
    {
        return BigRational::of($amount)->multipliedBy($percent)->dividedBy(100);
    }

    /** Half up, in the smallest unit. */
    private static function whole(BigRational $value): int
    {
        return $value->toScale(0, RoundingMode::HalfUp)->toInt();
    }
}
