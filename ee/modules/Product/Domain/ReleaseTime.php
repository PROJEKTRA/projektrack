<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Product\Domain;

use App\Audit\AuditLog;
use App\Authorization\ProjectMemberships;
use App\Models\User;
use Brick\Math\BigRational;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Timesheets\Contracts\TeamHours;
use Modules\Work\Contracts\Figures;
use Modules\Work\Contracts\ProductTasks;

/**
 * The work that is left in a release beside the time the team has until the planned day (S-1942). A product that
 * counts in hours compares with the hours of the people in its projects; one that counts in points or tasks with what
 * the last sprints reached. The hours come from TeamHours and the work from Figures: nothing is counted here.
 *
 * Nobody learns from it who is away. The time off is known only as a share of the time of the whole team, and that
 * share is taken from everybody alike: whoever sets the time of one person to nothing sees the usual hours of that
 * person leave, never the days off. And there is no figure where fewer than two people stand behind it besides the
 * reader.
 *
 * @phpstan-type Fit array{way: 'hours'|'sprints'|null, why: string|null, from: string|null, to: string|null, unit: string, open: string, open_count: int, missing: int, time: int|null, over: int|null, people: int, absences: bool, average: string|null, needed: int|null, left: int|null, fits: bool|null}
 * @phpstan-type Share array{id: string, name: string, percent: int}
 */
final class ReleaseTime
{
    /** Fewer people than this are no team. */
    private const int LEAST = 2;

    public function __construct(private readonly Figures $figures, private readonly Progress $progress, private readonly TeamHours $hours, private readonly ProjectMemberships $members, private readonly ProductTasks $tasks, private readonly Access $access, private readonly AuditLog $audit) {}

    /** @return Fit "why" says why nothing can be compared: closed, no_day, past, few, sizes or no_sprints */
    public function read(Product $product, Release $release, User $user): array
    {
        $unit = $product->measure;
        $by = $this->figures->releases([$release->id])[$release->id] ?? [];
        $left = $this->progress->left($product, $by, $user);
        $today = Access::today();
        $from = max($today, $release->starts_on?->toDateString() ?? $today);
        $to = $release->planned_on?->toDateString();
        $fit = [
            'way' => null, 'why' => null, 'from' => $from, 'to' => $to, 'unit' => $unit, 'open' => Progress::text($unit, $left['amount']), 'open_count' => $left['count'], 'missing' => $left['missing'],
            'time' => null, 'over' => null, 'people' => 0, 'absences' => false, 'average' => null, 'needed' => null, 'left' => null, 'fits' => null,
        ];
        if (! $release->open()) {
            return [...$fit, 'why' => 'closed'];
        }
        if ($to === null) {
            return [...$fit, 'why' => 'no_day'];
        }
        if ($to < $from) {
            return [...$fit, 'why' => 'past'];
        }

        return $unit === 'minutes' ? $this->hours($product, $release, $user, $fit, $left['amount'], $from, $to) : $this->sprints($fit, $left, $unit, $from, $to);
    }

    /**
     * Whose time counts, for whoever may set it.
     *
     * @return list<Share>
     */
    public function shares(Product $product, Release $release, User $user): array
    {
        $team = $this->team($product, $user, false);
        $names = $this->access->names($team);
        $rows = array_map(fn (string $id): array => ['id' => $id, 'name' => $names[$id] ?? '', 'percent' => $release->shares[$id] ?? 100], $team);
        usort($rows, fn (array $a, array $b): int => [mb_strtolower($a['name']), $a['id']] <=> [mb_strtolower($b['name']), $b['id']]);

        return $rows;
    }

    /** @param array<string, int> $shares person => percent; who is not named stays as it is */
    public function set(Product $product, string $id, array $shares, User $actor): void
    {
        if (array_diff(array_keys($shares), $this->team($product, $actor, false)) !== []) {
            throw ValidationException::withMessages(['shares' => __('product:errors.person')]);
        }
        DB::transaction(function () use ($product, $id, $shares, $actor): void {
            $release = Release::query()->where('product_id', $product->id)->lockForUpdate()->findOrFail($id);
            if (! $release->open()) {
                throw ValidationException::withMessages(['shares' => __('product:errors.release_closed')]);
            }
            $kept = array_filter([...$release->shares ?? [], ...$shares], fn (int $percent): bool => $percent !== 100);
            $release->update(['shares' => $kept === [] ? null : $kept]);
            $this->audit->record('product.release_time_changed', $release, ['name' => $release->label(), 'product' => $product->key, 'people' => count($shares)], $actor);
        }, 3);
    }

    /**
     * @param  Fit  $fit
     * @return Fit
     */
    private function hours(Product $product, Release $release, User $user, array $fit, int $open, string $from, string $to): array
    {
        $team = $this->team($product, $user, $this->progress->whole());
        $usual = $this->hours->usual($team, $from, $to, $user);
        $all = array_sum($usual);
        // Who has left stands behind no figure; when nobody works, as in days of holidays only, all count as before.
        $team = $all === 0 ? $team : array_values(array_filter($team, fn (string $id): bool => ($usual[$id] ?? 0) > 0));
        $working = array_values(array_filter($team, fn (string $id): bool => ($release->shares[$id] ?? 100) > 0));
        if (count(array_diff($team, [$user->id])) < self::LEAST || count($working) < self::LEAST) {
            return [...$fit, 'why' => 'few'];
        }
        // Hundredths of minutes until the one rounding at the end.
        $given = array_sum(array_map(fn (string $id): int => ($usual[$id] ?? 0) * ($release->shares[$id] ?? 100), $working));
        $known = $this->hours->between($team, $from, $to, for: $user);
        $time = $all === 0 ? 0 : ($known === null || $known['full'] === 0 ? intdiv($given, 100)
            : BigRational::ofFraction($given, 100)->multipliedBy($known['free'])->dividedBy($known['full'])->toScale(0, RoundingMode::Down)->toInt());

        return [...$fit, 'way' => 'hours', 'time' => $time, 'over' => $open - $time, 'people' => count($working), 'absences' => $known !== null, 'fits' => $this->fits($open <= $time, $fit['missing'])];
    }

    /**
     * @param  Fit  $fit
     * @param  array{amount: int, count: int, missing: int, projects: list<string>}  $left
     * @return Fit
     */
    private function sprints(array $fit, array $left, string $unit, string $from, string $to): array
    {
        if ($unit === 'sizes') {
            return [...$fit, 'why' => 'sizes'];
        }
        $key = $unit === 'points' ? 'tenths' : 'count';
        $closed = $this->figures->sprints($left['projects']);
        $all = array_merge(...array_values($closed));
        // As long as they are on average, in whole days.
        $length = $all === [] ? 0 : max(1, intdiv(2 * array_sum(array_column($all, 'days')) + count($all), 2 * count($all)));
        // Teams work side by side: what each of them reaches in this time is added up.
        $reached = BigRational::zero();
        foreach ($closed as $sprints) {
            $reached = $reached->plus(BigRational::ofFraction(array_sum(array_column($sprints, $key)) * $length, array_sum(array_column($sprints, 'days'))));
        }
        if ($reached->isZero()) {
            return [...$fit, 'why' => 'no_sprints'];
        }
        $needed = BigRational::of($left['amount'])->dividedBy($reached)->toScale(0, RoundingMode::Up)->toInt();
        $days = (int) CarbonImmutable::parse($from, 'UTC')->diffInDays(CarbonImmutable::parse($to, 'UTC')) + 1;
        $there = intdiv($days, $length);

        return [...$fit, 'way' => 'sprints', 'average' => Progress::text($unit, $reached->toScale(0, RoundingMode::HalfUp)->toInt()), 'needed' => $needed, 'left' => $there, 'fits' => $this->fits($needed <= $there, $fit['missing'])];
    }

    /** Without an estimate for every open task nobody can say that it fits, only that it does not. */
    private function fits(bool $enough, int $missing): ?bool
    {
        return $enough && $missing > 0 ? null : $enough;
    }

    /**
     * People who work in the projects of the product that the reader may open: no customers and no accounts of programs.
     *
     * @param  bool  $whole  over all its projects
     * @return list<string>
     */
    private function team(Product $product, User $user, bool $whole): array
    {
        $seen = $this->tasks->projectIds($user);
        $projects = array_values(ProductProject::query()->where('product_id', $product->id)->when($seen !== null && ! $whole, fn ($q) => $q->whereIn('project_id', $seen))->get()->map(fn (ProductProject $p): string => $p->project_id)->all());

        return array_values(User::query()->whereIn('id', $this->members->membersOf($projects))->whereNotIn('user_type', ['portal', 'service'])->orderBy('id')->get(['id'])->map(fn (User $u): string => $u->id)->all());
    }
}
