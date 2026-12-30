<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Controlling\Domain;

use App\Audit\AuditLog;
use App\Licensing\EditionGate;
use App\Models\User;
use App\Modules\Edition;
use App\Support\Lists;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Modules\AutomationPro\Domain\Clock;

/**
 * Reports by mail at fixed times (S-1924). A schedule holds what is sent, when and to whom, never a figure: each
 * person gets an own report, made with the own rights of that moment. Only accounts of the company can be chosen.
 *
 * @phpstan-type Input array{report: string, only_for: string|null, period: string, file_format: string, every: string, weekday: int|null, monthday: int|null, at_time: string, send_empty: bool, people: list<string>}
 */
final readonly class Schedules
{
    /** Weekly, monthly, or on the third working day of a month. */
    public const array EVERY = ['week', 'month', 'workday3'];

    /** Reports without cost, margin or people: only these go into a mail as a file. */
    public const array ATTACHED = ['hours_by_project', 'income_by_month'];

    public const int MAX = 20;

    public const int PEOPLE = 50;

    private const int KEPT_DAYS = 90;

    public function __construct(private Reports $reports, private Clock $clock, private TenantContext $tenant, private EditionGate $editions, private AuditLog $audit) {}

    /** @return Builder<ReportSchedule> */
    public function own(User $user): Builder
    {
        return ReportSchedule::query()->where('owner_id', $user->id);
    }

    /** @return Builder<ReportSchedule> those whose owner has left, for who manages the settings */
    public function left(): Builder
    {
        return ReportSchedule::query()->whereNotIn('owner_id', SharedDashboards::people()->select('id'));
    }

    /** @param  Input  $input */
    public function save(User $owner, ?string $id, array $input): ReportSchedule
    {
        if (! $this->reports->mayOpen($owner, $input['report'], $input['only_for'])) {
            throw ValidationException::withMessages(['report' => __('controlling:schedule.no_report')]);
        }
        $people = array_values(array_unique($input['people']));
        if (array_diff($people, Lists::strings(SharedDashboards::people()->whereIn('id', $people)->pluck('id'))) !== []) {
            throw ValidationException::withMessages(['people' => __('controlling:share.unknown')]);
        }
        if (array_diff($people, [$owner->id]) !== [] && ! $owner->can('controlling.share')) {
            throw ValidationException::withMessages(['people' => __('controlling:schedule.only_self')]);
        }

        return DB::transaction(function () use ($owner, $id, $input, $people): ReportSchedule {
            User::query()->whereKey($owner->id)->lockForUpdate()->firstOrFail();
            if ($id === null && $this->own($owner)->count() >= self::MAX) {
                throw ValidationException::withMessages(['report' => __('controlling:schedule.too_many', ['limit' => self::MAX])]);
            }
            $schedule = $id === null ? new ReportSchedule(['owner_id' => $owner->id]) : $this->own($owner)->lockForUpdate()->findOrFail(strtolower($id));
            $schedule->fill([
                ...array_diff_key($input, ['people' => 0]),
                'weekday' => $input['every'] === 'week' ? $input['weekday'] : null, 'monthday' => $input['every'] === 'month' ? $input['monthday'] : null,
            ]);
            $schedule->fill(['next_at' => $this->next($schedule, CarbonImmutable::now())])->save();
            SchedulePerson::query()->where('schedule_id', $schedule->id)->delete();
            foreach ($people as $person) {
                SchedulePerson::query()->create(['schedule_id' => $schedule->id, 'user_id' => $person]);
            }
            $this->audit->record('controlling.schedule_saved', $schedule, ['report' => $schedule->report, 'every' => $schedule->every, 'people' => $people], $owner);

            return $schedule;
        });
    }

    /** Its owner, or who manages the settings once the owner has left. */
    public function delete(string $id, User $actor): void
    {
        // A token needs the scope that taking over needs, too.
        $schedule = $this->own($actor)->find(strtolower($id)) ?? ($actor->can('core.settings.manage') && Cards::scope($actor, 'core:admin') ? $this->left() : $this->own($actor))->findOrFail(strtolower($id));
        DB::transaction(function () use ($schedule, $actor): void {
            $this->audit->record('controlling.schedule_removed', $schedule, ['report' => $schedule->report, 'owner' => $schedule->owner_id], $actor);
            $schedule->delete();
        });
    }

    public function takeOver(string $id, User $manager): void
    {
        $schedule = $this->left()->findOrFail(strtolower($id));
        DB::transaction(function () use ($schedule, $manager): void {
            $this->audit->record('controlling.schedule_taken_over', $schedule, ['from' => $schedule->owner_id], $manager);
            $schedule->update(['owner_id' => $manager->id, 'next_at' => $this->next($schedule, CarbonImmutable::now())]);
        });
    }

    /** @return list<string> */
    public function people(ReportSchedule $schedule): array
    {
        return Lists::strings(SchedulePerson::query()->where('schedule_id', $schedule->id)->orderBy('id')->pluck('user_id'));
    }

    /** How many of its people get nothing now, as they may not open the report: a number for the owner, never who. */
    public function leftOut(ReportSchedule $schedule): int
    {
        $people = $this->people($schedule);
        $there = SharedDashboards::people()->whereIn('id', $people)->get();

        return count($people) - $there->filter(fn (User $person): bool => $this->reports->mayOpen($person, $schedule->report, $schedule->only_for))->count();
    }

    /** The first time after this moment, in the time of the company (UTC). */
    public function next(ReportSchedule $schedule, CarbonImmutable $after): ?CarbonImmutable
    {
        if ($schedule->every !== 'workday3') {
            return $this->clock->next(['every' => $schedule->every, 'time' => $schedule->at_time, 'weekday' => $schedule->weekday, 'monthday' => $schedule->monthday], $after);
        }
        $month = $after->setTimezone($this->tenant->current()->timezone)->startOfMonth();
        for ($i = 0; $i < 3; $i++) {
            // Three working days after the last moment of the month before.
            $day = $month->addMonths($i)->subSecond();
            for ($n = 0; $n < 3 && $day !== null; $n++) {
                $day = $this->clock->next(['every' => 'workday', 'time' => $schedule->at_time], $day);
            }
            if ($day !== null && $day > $after) {
                return $day;
            }
        }

        return null;
    }

    /** Sends what is due in this company. What was missed goes out once, for the last time it was meant for. */
    public function due(): void
    {
        $now = CarbonImmutable::now();
        foreach (Lists::strings(ReportSchedule::query()->where('next_at', '<=', $now)->orderBy('next_at')->pluck('id')) as $id) {
            try {
                DB::transaction(fn () => $this->run($id, $now));
            } catch (\Throwable $e) {
                // One schedule does not hold up the others.
                report($e);
            }
        }
    }

    private function run(string $id, CarbonImmutable $now): void
    {
        $schedule = ReportSchedule::query()->lockForUpdate()->find($id);
        $due = $schedule?->next_at;
        if ($schedule === null || $due === null || $due > $now) {
            return;
        }
        while (($next = $this->next($schedule, $due)) !== null && $next <= $now) {
            $due = $next;
        }
        $owner = SharedDashboards::people()->find($schedule->owner_id);
        if ($owner === null) {
            // It stands still until somebody takes it over, so those who can open the page and do it are told once.
            $schedule->update(['next_at' => null]);
            Notification::send(SharedDashboards::people()->get()->filter(fn (User $person): bool => $person->can('core.settings.manage') && $this->reports->mayLook($person)), new ScheduleStopped);

            return;
        }
        $schedule->update(['next_at' => $next]);
        if (! $this->editions->allows(Edition::Business)) {
            return;
        }
        ReportDelivery::query()->where('schedule_id', $schedule->id)->where('due_at', '<', $now->subDays(self::KEPT_DAYS))->delete();
        $others = $owner->can('controlling.share') && $this->reports->mayLook($owner);
        foreach (Lists::strings(SharedDashboards::people()->whereIn('id', $this->people($schedule))->when(! $others, fn (Builder $q) => $q->whereKey($owner->id))->orderBy('id')->pluck('id')) as $person) {
            $delivery = ReportDelivery::query()->firstOrCreate(['schedule_id' => $schedule->id, 'user_id' => $person, 'due_at' => $due], ['status' => 'queued']);
            if ($delivery->wasRecentlyCreated) {
                SendReport::dispatch($this->tenant->id(), $delivery->id);
            }
        }
    }
}
