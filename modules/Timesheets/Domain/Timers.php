<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Timesheets\Domain;

use App\Audit\AuditLog;
use App\Models\User;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Projects\Contracts\ProjectDirectory;
use Modules\Timesheets\Contracts\BookingRoles;
use Modules\Timesheets\Contracts\TaskTimeBooked;
use Modules\Timesheets\Contracts\TaskTimer;

/**
 * Starts and stops the one timer of a user. Stopping adds the time to the
 * draft of the day; over midnight each day gets its part.
 */
final class Timers implements TaskTimer
{
    public function __construct(
        private readonly Timesheets $timesheets,
        private readonly ProjectDirectory $projects,
        private readonly TenantContext $tenant,
        private readonly AuditLog $audit,
        private readonly BookingRoles $roles,
    ) {}

    public function running(User $user): ?Timer
    {
        return Timer::query()->where('user_id', $user->id)->first();
    }

    public function state(User $user): ?array
    {
        $timer = $this->running($user);

        return $timer === null ? null : ['issue_id' => $timer->issue_id, 'started_at' => $timer->started_at->toIso8601ZuluString()];
    }

    public function startOn(User $user, string $workPackageId, string $issueId, string $title, ?string $jobRoleId = null): int
    {
        return DB::transaction(function () use ($user, $workPackageId, $issueId, $title, $jobRoleId): int {
            $minutes = $this->stop($user, null);
            $this->start($user, $workPackageId, $jobRoleId, ['issue_id' => $issueId, 'description' => mb_substr($title, 0, 500)]);

            return $minutes;
        }, 3);
    }

    /** @param array{issue_id?: string, description?: string} $task */
    public function start(User $user, string $workPackageId, ?string $jobRoleId = null, array $task = []): Timer
    {
        return DB::transaction(function () use ($user, $workPackageId, $jobRoleId, $task): Timer {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            if (! $this->projects->mayBook($user->id, $workPackageId, now($this->zone($user))->toDateString())) {
                throw ValidationException::withMessages(['work_package_id' => __('timesheets:errors.not_bookable')]);
            }
            // Its time could not be booked (S-0998).
            if ($this->timesheets->isAway($user, now($this->zone($user))->toDateString())) {
                throw ValidationException::withMessages(['work_package_id' => __('timesheets:errors.absent')]);
            }
            if ($jobRoleId !== null && ! $this->holds($user, $workPackageId, $jobRoleId)) {
                throw ValidationException::withMessages(['job_role_id' => __('timesheets:errors.job_role')]);
            }
            $this->stop($user, null);

            return Timer::query()->create(['user_id' => $user->id, 'work_package_id' => $workPackageId, // The job of now, also where there was no choice: another one given later is not that of this time.
                'job_role_id' => $jobRoleId ?? $this->timesheets->usualJob($user, $workPackageId), 'started_at' => now(), ...$task]);
        }, 3);
    }

    /**
     * Stop and book. What cannot be booked keeps the timer running, so nothing is lost.
     * A forgotten timer ends at the local time the person names, between its start and now (BL-035).
     */
    public function stop(User $user, ?string $description, ?string $endedAt = null): int
    {
        return DB::transaction(function () use ($user, $description, $endedAt): int {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $timer = Timer::query()->where('user_id', $user->id)->lockForUpdate()->first();
            if ($timer === null) {
                return 0;
            }
            $started = CarbonImmutable::instance($timer->started_at);
            $end = CarbonImmutable::now();
            if ($endedAt !== null) {
                $zone = $this->zone($user);
                $named = CarbonImmutable::createFromFormat('!Y-m-d\TH:i', $endedAt, $zone);
                if ($named !== null && $named->format('Y-m-d\TH:i') !== $endedAt && CarbonImmutable::createFromFormat('!Y-m-d\TH:i', $endedAt, 'UTC')?->format('Y-m-d\TH:i') === $endedAt) {
                    // A valid local time the clock skipped when it moved forward.
                    throw ValidationException::withMessages(['ended_at' => __('timesheets:errors.timer_end_skipped')]);
                }
                if ($named !== null) {
                    $named = self::reading($named, $endedAt, $zone, $started->startOfMinute());
                }
                if ($named === null || $named->format('Y-m-d\TH:i') !== $endedAt || $named < $started->startOfMinute() || $named > $end) {
                    throw ValidationException::withMessages(['ended_at' => __('timesheets:errors.timer_end')]);
                }
                $end = $named->max($started);
            }
            $text = implode('; ', array_filter([$timer->description, $description], fn (?string $t): bool => $t !== null && trim($t) !== ''));
            $total = 0;
            $parts = [];
            foreach (self::split($started, $end, $this->zone($user)) as $date => $minutes) {
                // A job the person did not have on that day: the time is kept, in the main job.
                $job = $timer->job_role_id !== null && $this->had($user, $timer->work_package_id, $timer->job_role_id, $date) ? $timer->job_role_id : null;
                $entry = $this->timesheets->addTo($user, $timer->work_package_id, $date, $minutes, $text === '' ? null : $text, $job, entered: true);
                $parts[] = ['date' => $date, 'minutes' => $minutes, 'entry_id' => $entry->id ?? throw new \LogicException('Time that was worked is booked.')];
                $total += $minutes;
            }
            $timer->delete();
            if ($timer->issue_id !== null && $parts !== []) {
                event(new TaskTimeBooked($user->id, $timer->issue_id, $description, $parts));
            }
            if ($endedAt !== null) {
                $this->audit->record('timesheets.timer.ended_earlier', $timer, ['ended_at' => $end->toIso8601ZuluString(), 'minutes' => $total], $user);
            }

            return $total;
        }, 3);
    }

    private function had(User $user, string $workPackageId, string $jobRoleId, string $date): bool
    {
        $project = $this->projects->workPackages([$workPackageId])[$workPackageId]['project_id'] ?? '';

        return $this->holds($user, $workPackageId, $jobRoleId) || in_array($jobRoleId, $this->roles->heldOn($user->id, $project, $date), true);
    }

    private function holds(User $user, string $workPackageId, string $jobRoleId): bool
    {
        $project = $this->projects->workPackages([$workPackageId])[$workPackageId]['project_id'] ?? '';

        return in_array($jobRoleId, array_column($this->roles->of($user->id, $project), 'id'), true);
    }

    /** Throw the timer away without booking. */
    public function discard(User $user): void
    {
        Timer::query()->where('user_id', $user->id)->get()->each->delete();
    }

    /**
     * Real elapsed minutes per local day, also across a clock change.
     *
     * @return array<string, int> date => minutes, without empty days
     */
    public static function split(CarbonImmutable $from, CarbonImmutable $to, string $zone): array
    {
        $parts = [];
        $at = $from->setTimezone($zone);
        $end = $to->setTimezone($zone);
        while ($at < $end) {
            $midnight = $at->addDay()->startOfDay();
            $until = $midnight < $end ? $midnight : $end;
            // Whole minutes, the last begun one counts down: never more than was worked.
            $minutes = intdiv($until->getTimestamp() - $at->getTimestamp(), 60);
            if ($minutes > 0) {
                $parts[$at->toDateString()] = $minutes;
            }
            $at = $until;
        }

        return $parts;
    }

    /**
     * A local time the clock showed twice when it went back: the earlier reading,
     * unless that lies before the start of the timer; then the later one.
     */
    private static function reading(CarbonImmutable $named, string $local, string $zone, CarbonImmutable $start): CarbonImmutable
    {
        $readings = [];
        foreach ([-3600, -1800, 0, 1800, 3600] as $shift) {
            $at = CarbonImmutable::createFromTimestamp($named->getTimestamp() + $shift, $zone);
            if ($at->format('Y-m-d\TH:i') === $local) {
                $readings[] = $at;
            }
        }
        foreach ($readings as $at) {
            if ($at >= $start) {
                return $at;
            }
        }

        return $named;
    }

    private function zone(User $user): string
    {
        return $user->timezone ?? $this->tenant->current()->timezone;
    }
}
