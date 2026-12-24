<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Timesheets\Domain;

use App\I18n\Formats;
use App\Models\User;
use App\Settings\Settings;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Projects\Contracts\ProjectDirectory;
use Modules\Timesheets\Contracts\BookingRoles;
use Modules\Timesheets\Contracts\DaysOff;

/**
 * Recurring bookings of a person (PRD-TIME-07), for example a quarter of an
 * hour every working day. The days are proposed; only a yes books them.
 *
 * @phpstan-type RuleData array{work_package_id: string, job_role_id?: string|null, days: list<int>, minutes: int, description: string|null, valid_from: string, valid_to: string|null}
 * @phpstan-type Proposal array{rule_id: string, date: string, work_package_id: string, job_role_id: string|null, role: string|null, role_gone: bool, role_off: bool, package: string, project: string, minutes: int, description: string|null}
 */
final class RecurringBookings
{
    /** Days back that are proposed; older ones are forgotten. */
    private const int DAYS = 14;

    public const int MOST = 20;

    public function __construct(
        private readonly Timesheets $timesheets,
        private readonly ProjectDirectory $projects,
        private readonly DaysOff $daysOff,
        private readonly TenantContext $tenant,
        private readonly Settings $settings,
        private readonly Formats $formats,
        private readonly BookingRoles $roles,
    ) {}

    public function today(User $user): string
    {
        return now($user->timezone ?? $this->tenant->current()->timezone)->toDateString();
    }

    /** @return list<RecurringBooking> */
    public function rules(User $user): array
    {
        return array_values(RecurringBooking::query()->where('user_id', $user->id)->orderBy('id')->get()->all());
    }

    /** @param RuleData $data */
    public function add(User $user, array $data): RecurringBooking
    {
        return DB::transaction(function () use ($user, $data): RecurringBooking {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            if (RecurringBooking::query()->where('user_id', $user->id)->count() >= self::MOST) {
                throw ValidationException::withMessages(['work_package_id' => __('timesheets:recurring.error_most', ['count' => self::MOST])]);
            }
            if (! $this->projects->mayBook($user->id, $data['work_package_id'], max($data['valid_from'], $this->today($user)))) {
                throw ValidationException::withMessages(['work_package_id' => __('timesheets:errors.not_bookable')]);
            }
            $role = $data['job_role_id'] ?? null;
            if ($role !== null && ! in_array($role, $this->held($user->id, $this->projects->workPackages([$data['work_package_id']])[$data['work_package_id']]['project_id'] ?? ''), true)) {
                throw ValidationException::withMessages(['job_role_id' => __('timesheets:errors.job_role')]);
            }
            // Otherwise no proposal of it could ever be booked.
            $from = $this->settings->get('timesheets.description_from_minutes');
            if (is_int($from) && $from > 0 && $data['minutes'] >= $from && trim((string) $data['description']) === '') {
                throw ValidationException::withMessages(['description' => __('timesheets:errors.description_required', ['minutes' => $from])]);
            }
            $weekdays = array_reduce(array_unique($data['days']), fn (int $bits, int $day): int => $bits | (1 << ($day - 1)), 0);

            return RecurringBooking::query()->create(['user_id' => $user->id, 'work_package_id' => $data['work_package_id'], 'job_role_id' => $role, 'weekdays' => $weekdays, 'minutes' => $data['minutes'], 'description' => $data['description'], 'valid_from' => $data['valid_from'], 'valid_to' => $data['valid_to']]);
        }, 3);
    }

    /** @return list<string> the jobs the person has in the project now */
    private function held(string $userId, string $projectId): array
    {
        return array_column($this->roles->of($userId, $projectId), 'id');
    }

    /**
     * The job of each rule that has one, and whether the person lost it: then its time is
     * refused until the rule is made again with another job (S-1750). While the module of the jobs is
     * switched off (role_off) it is refused too, but nothing is lost: it books again afterwards.
     *
     * @param  list<RecurringBooking>  $rules
     * @return array<string, array{role: string, role_gone: bool, role_off: bool}> rule id => job
     */
    public function jobs(array $rules): array
    {
        $with = array_filter($rules, fn (RecurringBooking $r): bool => $r->job_role_id !== null);
        if ($with === []) {
            return [];
        }
        $names = $this->roles->names(array_map(fn (RecurringBooking $r): ?string => $r->job_role_id, $with));
        $packages = $this->projects->workPackages(array_values(array_unique(array_map(fn (RecurringBooking $r): string => $r->work_package_id, $with))));
        $held = $jobs = [];
        foreach ($with as $rule) {
            $project = $packages[$rule->work_package_id]['project_id'] ?? '';
            $held[$project] ??= $this->held($rule->user_id, $project);
            $jobs[$rule->id] = ['role' => $names[(string) $rule->job_role_id] ?? '', 'role_gone' => ! in_array($rule->job_role_id, $held[$project], true), 'role_off' => ! $this->roles->enabled()];
        }

        return $jobs;
    }

    /** Time that was booked stays. */
    public function remove(User $user, string $id): void
    {
        RecurringBooking::query()->where('user_id', $user->id)->findOrFail($id)->delete();
    }

    /**
     * Days of the last two weeks up to today without an answer. Holidays and
     * full days away, locked months and packages the person can no longer book are
     * left out.
     *
     * @return list<Proposal>
     */
    public function proposals(User $user): array
    {
        $rules = $this->rules($user);
        if ($rules === []) {
            return [];
        }
        $today = $this->today($user);
        $from = CarbonImmutable::parse($today, 'UTC')->subDays(self::DAYS - 1)->toDateString();
        $answered = [];
        foreach (RecurringBookingAnswer::query()->whereIn('recurring_booking_id', array_column($rules, 'id'))->whereDate('work_date', '>=', $from)->get() as $answer) {
            $answered[$answer->recurring_booking_id.$answer->work_date->toDateString()] = true;
        }
        $off = $this->daysOff->between($user->id, $from, $today);
        $jobs = $this->jobs($rules);
        $result = [];
        for ($day = CarbonImmutable::parse($from, 'UTC'); ($date = $day->toDateString()) <= $today; $day = $day->addDay()) {
            $due = array_filter($rules, fn (RecurringBooking $r): bool => in_array($day->dayOfWeekIso, $r->days(), true) && $r->valid_from->toDateString() <= $date && ($r->valid_to === null || $r->valid_to->toDateString() >= $date) && ! isset($answered[$r->id.$date]));
            if ($due === [] || ($off[$date]['works'] ?? true) === false || TimePeriod::isLocked($date)) {
                continue;
            }
            $packages = array_column($this->projects->bookable($user->id, $date), null, 'id');
            foreach ($due as $rule) {
                $package = $packages[$rule->work_package_id] ?? null;
                if ($package !== null) {
                    $result[] = ['rule_id' => $rule->id, 'date' => $date, 'work_package_id' => $rule->work_package_id, 'job_role_id' => $rule->job_role_id, 'role' => $jobs[$rule->id]['role'] ?? null, 'role_gone' => $jobs[$rule->id]['role_gone'] ?? false, 'role_off' => $jobs[$rule->id]['role_off'] ?? false, 'package' => trim("{$package['code']} {$package['name']}"), 'project' => $package['project'], 'minutes' => $rule->minutes, 'description' => $rule->description];
                }
            }
        }

        return $result;
    }

    /**
     * Books or drops the chosen proposals, all or none. Only what is proposed
     * right now counts, so a second click books nothing twice.
     *
     * @param  list<array{rule_id: string, date: string}>  $chosen
     * @return int how many
     */
    public function answer(User $user, array $chosen, bool $book): int
    {
        return DB::transaction(function () use ($user, $chosen, $book): int {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $open = [];
            foreach ($this->proposals($user) as $proposal) {
                $open[$proposal['rule_id'].$proposal['date']] = $proposal;
            }
            $count = 0;
            foreach ($chosen as $item) {
                $key = $item['rule_id'].$item['date'];
                $proposal = $open[$key] ?? null;
                if ($proposal === null) {
                    continue;
                }
                unset($open[$key]);
                if ($book) {
                    try {
                        $this->timesheets->addTo($user, $proposal['work_package_id'], $proposal['date'], $proposal['minutes'], $proposal['description'], $proposal['job_role_id']);
                    } catch (ValidationException $e) {
                        // Which one, so the person can leave it out.
                        throw ValidationException::withMessages(['items' => "{$this->formats->for($user)->day($proposal['date'])}, {$proposal['package']}: {$e->getMessage()}"]);
                    }
                }
                RecurringBookingAnswer::query()->create(['recurring_booking_id' => $proposal['rule_id'], 'work_date' => $proposal['date'], 'booked' => $book]);
                $count++;
            }

            return $count;
        }, 3);
    }
}
