<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Planning\Domain;

use App\Audit\AuditLog;
use App\Models\User;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Projects\Domain\Memberships;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\WorkBreakdown;
use Modules\Projects\Domain\WorkPackage;
use Modules\Timesheets\Contracts\PeoplePrivacy;
use Modules\Timesheets\Contracts\TeamHours;

/**
 * Plans hours of people on work packages (S-1926). A plan changes no plan of a package, books no time and costs
 * nothing. What it says of a person beside the hours planned here is for those who may see figures of this person.
 *
 * @phpstan-import-type Weeks from Spread
 *
 * @phpstan-type Input array{work_package_id: string, user_id: string, start_date: string, end_date: string, minutes: int|null, minutes_per_week: int|null, tentative: bool}
 */
final readonly class Allocations
{
    public function __construct(private Spread $spread, private Load $load, private TeamHours $hours, private PeoplePrivacy $privacy, private Memberships $memberships, private WorkBreakdown $wbs, private AuditLog $audit, private TenantContext $tenant) {}

    /**
     * @param  Input  $input
     * @param  int|null  $seen  the version somebody looked at; null when the caller does not know it
     * @return Allocation the one planned; what somebody who left had done before stays an allocation of its own
     *
     * @throws ValidationException
     */
    public function save(?Allocation $allocation, WorkPackage $package, array $input, User $actor, ?int $seen = null): Allocation
    {
        [$person, $days] = $this->plan($package, $input, $actor);
        [$saved, $tell] = DB::transaction(function () use ($allocation, $package, $input, $actor, $person, $days, $seen): array {
            $current = $allocation === null ? null : Allocation::query()->whereKey($allocation->id)->lockForUpdate()->firstOrFail();
            if ($current !== null && $seen !== null && $current->lock_version !== $seen) {
                throw ValidationException::withMessages(['version' => __('planning:errors.changed_meanwhile')]);
            }
            if ($current !== null && $this->keep($current, $actor)) {
                $current = null;
            }
            $new = $current === null;
            $current ??= new Allocation(['planned_by' => $actor->id, 'told' => false]);
            $other = $current->user_id !== $person->id;
            // The person hears of it once, and of what is tentative when it is confirmed.
            $tell = ! $input['tentative'] && ($other || ! $current->told);
            $current->fill([
                'project_id' => $package->project_id, 'work_package_id' => $package->id, 'user_id' => $person->id, 'start_date' => $input['start_date'], 'end_date' => $input['end_date'],
                'minutes' => array_sum($days), 'minutes_per_week' => $input['minutes_per_week'], 'tentative' => $input['tentative'], 'told' => $tell || (! $other && $current->told), 'planned_by' => $actor->id, 'left_on' => null, 'lock_version' => $new ? 1 : $current->lock_version + 1,
            ])->save();
            $this->put($current, $days);
            if ($this->wbs->assign($package, $person->id)) {
                $this->audit->record('projects.work_package.updated', $package, ['fields' => ['assignee_ids']], $actor);
            }
            $this->audit->record($new ? 'planning.allocation.created' : 'planning.allocation.updated', $current, ['work_package' => $package->id, 'user' => $person->id, 'from' => $input['start_date'], 'to' => $input['end_date'], 'minutes' => $current->minutes, 'tentative' => $input['tentative']], $actor);

            return [$current, $tell && $person->id !== $actor->id];
        }, 3);
        if ($tell) {
            $person->notify(new PlannedNotice($package->project_id, $package->name, $saved->minutes, $input['start_date'], $input['end_date'], $actor->name));
        }

        return $saved;
    }

    public function delete(Allocation $allocation, User $actor): void
    {
        DB::transaction(function () use ($allocation, $actor): void {
            $this->audit->record('planning.allocation.deleted', $allocation, ['work_package' => $allocation->work_package_id, 'user' => $allocation->user_id, 'minutes' => $allocation->minutes], $actor);
            $allocation->delete();
        });
    }

    /**
     * What saving would do, without doing it: the same minutes on the same days.
     *
     * @param  Input  $input
     * @return array{minutes: int, package: array{planned_minutes: int, allocated_minutes: int, over_minutes: int}|null, person?: array{days: list<array{date: string, minutes: int, over: bool|null}>, weeks: list<array{from: string, to: string, available_minutes: int|null, planned_minutes: int, here_minutes: int, over_minutes: int|null}>}} "person" only for who may see figures of this person
     *
     * @throws ValidationException
     */
    public function preview(?Allocation $allocation, WorkPackage $package, array $input, User $viewer): array
    {
        [$person, $days] = $this->plan($package, $input, $viewer);
        $here = array_sum($days);
        $planned = null;
        if ($package->planned_minutes !== null) {
            $all = $here + ($allocation === null ? 0 : array_sum($this->kept($allocation))) + (int) Allocation::query()->where('work_package_id', $package->id)->when($allocation !== null, fn ($q) => $q->whereKeyNot($allocation?->id))->sum('minutes');
            $planned = ['planned_minutes' => $package->planned_minutes, 'allocated_minutes' => $all, 'over_minutes' => max(0, $all - $package->planned_minutes)];
        }
        $preview = ['minutes' => $here, 'package' => $planned];
        if (! $this->privacy->mayLook($viewer, $person)) {
            return $preview;
        }
        $this->privacy->looked($viewer, $person);
        $load = $this->load->of([$person->id], $input['start_date'], $input['end_date'], $viewer, $allocation?->id)[$person->id] ?? ['days' => [], 'weeks' => []];
        $known = $load['weeks'] !== [] && $load['weeks'][0]['available'] !== null;
        $dates = $weeks = [];
        foreach ($days as $day => $minutes) {
            $dates[] = ['date' => $day, 'minutes' => $minutes, 'over' => $known ? ($load['days'][$day]['planned'] ?? 0) + $minutes > ($load['days'][$day]['free'] ?? 0) : null];
        }
        foreach ($load['weeks'] as $week) {
            $in = array_sum(array_filter($days, fn (string $day): bool => $day >= $week['from'] && $day <= $week['to'], ARRAY_FILTER_USE_KEY));
            $weeks[] = ['from' => $week['from'], 'to' => $week['to'], 'available_minutes' => $week['available'], 'planned_minutes' => $week['planned'], 'here_minutes' => $in, 'over_minutes' => $week['available'] === null ? null : max(0, $week['planned'] + $in - $week['available'])];
        }

        return [...$preview, 'person' => ['days' => $dates, 'weeks' => $weeks]];
    }

    /** The last day of a person who left, where the company is: the earlier of the one entered and the one the account was closed. */
    public function lastDay(User $person): ?string
    {
        if ($person->deactivated_at === null) {
            return null;
        }
        $closed = CarbonImmutable::instance($person->deactivated_at)->setTimezone($this->tenant->current()->timezone)->toDateString();

        return min($closed, $person->last_day?->toDateString() ?? $closed);
    }

    /**
     * The minutes nobody does any more, counted evenly: the days as they were spread would tell of leave.
     *
     * @param  Weeks|null  $weeks  as Spread::weeks() gives them
     * @return array<string, int>
     */
    public function open(Allocation $allocation, ?array $weeks = null): array
    {
        $last = $this->doneUntil($allocation);

        return $last === null ? [] : array_filter($this->spread->evenly($allocation, $weeks), fn (string $day): bool => $day > $last, ARRAY_FILTER_USE_KEY);
    }

    /** The last day on which somebody does these hours; null while the person is there. */
    public function doneUntil(Allocation $allocation): ?string
    {
        return $allocation->user === null ? $allocation->left_on?->toDateString() ?? '' : $this->lastDay($allocation->user);
    }

    /**
     * @param  Input  $input
     * @return array{0: User, 1: array<string, int>} the person, and the minutes of each day
     *
     * @throws ValidationException
     */
    private function plan(WorkPackage $package, array $input, User $viewer): array
    {
        if ($package->status !== 'open' || Project::query()->whereKey($package->project_id)->where('status', 'closed')->exists()) {
            throw ValidationException::withMessages(['work_package_id' => __('planning:errors.closed')]);
        }
        // The same words for a person who is not in the project, who left and who does not exist.
        $person = in_array($input['user_id'], $this->memberships->memberIds($package->project_id), true) ? User::query()->find($input['user_id']) : null;
        if ($person === null) {
            throw ValidationException::withMessages(['user_id' => __('planning:errors.not_member')]);
        }
        $hours = $this->hours->days([$person->id], $input['start_date'], $input['end_date'], $viewer, true);
        $days = $this->spread->days($input['start_date'], $input['end_date'], $input['minutes'] ?? 0, $input['minutes_per_week'], $hours === null ? null : $hours[$person->id] ?? []);
        if ($days === []) {
            throw ValidationException::withMessages(['end_date' => __('planning:errors.no_days')]);
        }

        return [$person, $days];
    }

    /** @return array<string, int> what stays with somebody who left when the rest goes to somebody else */
    private function kept(Allocation $allocation): array
    {
        $last = $this->doneUntil($allocation);

        return $last === null ? [] : array_filter($this->spread->evenly($allocation), fn (string $day): bool => $day <= $last, ARRAY_FILTER_USE_KEY);
    }

    /**
     * Leaves somebody who left what was planned until the last day. Says whether there was anything.
     *
     * @throws ValidationException when nothing is open any more: somebody gave it away already
     */
    private function keep(Allocation $allocation, User $actor): bool
    {
        $kept = $this->kept($allocation);
        if ($kept === []) {
            return false;
        }
        if ($this->open($allocation) === []) {
            throw ValidationException::withMessages(['version' => __('planning:errors.changed_meanwhile')]);
        }
        $this->put($allocation, $kept);
        $allocation->update(['minutes' => array_sum($kept), 'minutes_per_week' => null, 'end_date' => $this->doneUntil($allocation), 'lock_version' => $allocation->lock_version + 1]);
        $this->audit->record('planning.allocation.updated', $allocation, ['work_package' => $allocation->work_package_id, 'user' => $allocation->user_id, 'from' => $allocation->start_date->toDateString(), 'to' => $allocation->end_date->toDateString(), 'minutes' => $allocation->minutes, 'tentative' => $allocation->tentative], $actor);

        return true;
    }

    /** @param array<string, int> $days */
    private function put(Allocation $allocation, array $days): void
    {
        AllocationDay::query()->where('allocation_id', $allocation->id)->delete();
        foreach (array_chunk(array_keys($days), 200) as $part) {
            AllocationDay::query()->insert(array_map(fn (string $day): array => ['id' => strtolower((string) Str::ulid()), 'tenant_id' => $this->tenant->id(), 'allocation_id' => $allocation->id, 'day' => $day, 'minutes' => $days[$day] ?? 0], $part));
        }
    }
}
