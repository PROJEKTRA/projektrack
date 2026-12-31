<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Absences\Domain;

use App\Audit\AuditLog;
use App\Authorization\Permissions;
use App\Authorization\ProjectMemberships;
use App\Automation\Happened;
use App\I18n\Formats;
use App\Models\User;
use App\Settings\Settings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Asking for, deciding and cancelling absences (S-0998). The audit log never
 * names the type: who may read it need not know who is ill.
 *
 * @phpstan-type Balance array{entitled: int, carried: int, approved: int, requested: int, left: int, available?: int, minutes?: array<string, int>, day_minutes?: int}
 */
final class Absences
{
    public function __construct(
        private readonly Permissions $permissions,
        private readonly ProjectMemberships $memberships,
        private readonly WorkCalendar $calendar,
        private readonly Approvers $chosen,
        private readonly Settings $settings,
        private readonly AuditLog $audit,
    ) {}

    /** @param array{type: string, start_date: string, end_date: string, half_start: bool, half_end: bool, from_time?: string|null, to_time?: string|null, note: string|null, deputy_id: string|null} $data by the hour with both times (S-1854) */
    public function request(User $user, array $data): AbsenceRequest
    {
        $deputy = $data['deputy_id'];
        if ($deputy !== null && ($deputy === $user->id || ! $this->visibleTo($user)->whereKey($deputy)->exists())) {
            throw ValidationException::withMessages(['deputy_id' => __('absences:errors.deputy')]);
        }
        $approvers = $this->askedFirst($user);

        $request = DB::transaction(function () use ($user, $data, $approvers): AbsenceRequest {
            // Two requests of one person wait for each other.
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            [$from, $to] = [$data['from_time'] ?? null, $data['to_time'] ?? null];
            $hours = $from === null && $to === null ? null : $this->hours($user->id, $data);
            $days = $hours === null ? $this->days($user->id, $data) : [$data['start_date'] => 0];
            $new = array_map(fn (int $halves): AbsenceDay => new AbsenceDay(['halves' => $halves, ...($hours ?? [])]), $days);
            $taken = AbsenceDay::query()->where('user_id', $user->id)->whereDate('day', '>=', $data['start_date'])->whereDate('day', '<=', $data['end_date'])->get()->toBase()
                ->groupBy(fn (AbsenceDay $d): string => $d->day->toDateString());
            foreach ($new as $date => $day) {
                if (DayParts::fills(($taken->get($date) ?? new Collection)->push($day))) {
                    throw ValidationException::withMessages(['start_date' => __('absences:errors.overlap')]);
                }
            }
            if ($hours !== null && AbsenceRequest::query()->where('user_id', $user->id)->whereIn('status', AbsenceRequest::LIVE)->whereDate('start_date', $data['start_date'])->where('from_time', '<', $to)->where('to_time', '>', $from)->exists()) {
                throw ValidationException::withMessages(['start_date' => __('absences:errors.overlap')]);
            }

            $alone = $approvers->isEmpty();
            $request = AbsenceRequest::query()->create([...$data, 'user_id' => $user->id, 'halves' => array_sum($days), 'minutes' => $hours['minutes'] ?? null, 'status' => $alone ? 'approved' : 'requested', 'decided_at' => $alone ? now() : null]);
            foreach ($new as $date => $day) {
                $day->fill(['request_id' => $request->id, 'user_id' => $user->id, 'day' => $date])->save();
            }
            $this->audit->record('absences.requested', $request, [...self::period($request), ...($alone ? ['approved_without_approver' => true] : [])], $user);

            return $request;
        }, 3);

        $approvers->each(fn (User $u) => $u->notify(new AbsenceNotice('requested', $user->name, ...$request->span())));
        $this->raise('requested', $request, $user);
        if ($request->status === 'approved') {
            $this->raise('approved', $request, $user);
        }
        if ($approvers->isEmpty()) {
            $this->tellDeputy($request, 'deputy');
        }

        return $request;
    }

    /** @param list<string> $ids */
    public function decide(User $approver, array $ids, bool $approve, ?string $reason): int
    {
        $forwarded = $parts = [];
        $final = $this->permissions->allows($approver, 'absences.approve') || $this->settings->get('absences.second_step') !== true;
        $decided = DB::transaction(function () use ($approver, $ids, $approve, $reason, $final, &$forwarded, &$parts): Collection {
            $requests = $this->pendingFor($approver)->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
            foreach ($requests as $key => $request) {
                // The yes of the chosen person is the first of two when the company wants to confirm, and can.
                if ($approve && ! $final && $this->confirmers($request->user_id)->isNotEmpty()) {
                    $request->update(['first_by' => $approver->id, 'first_at' => now()]);
                    $this->audit->record('absences.first_approved', $request, [...self::period($request), ...$this->behalf($approver, $request)], $approver);
                    $forwarded[] = $request;
                    $requests->forget($key);

                    continue;
                }
                $request->update(['status' => $approve ? 'approved' : 'rejected', 'decided_by' => $approver->id, 'decided_at' => now(), 'decision_note' => $approve ? null : $reason]);
                if (! $approve) {
                    $parts[$request->id] = $this->release($request);
                }
                $this->audit->record($approve ? 'absences.approved' : 'absences.rejected', $request, [...self::period($request), ...$this->behalf($approver, $request)], $approver);
            }

            return $requests;
        }, 3);

        foreach ($forwarded as $request) {
            $name = User::query()->find($request->user_id)->name ?? '';
            $this->confirmers($request->user_id)->each(fn (User $u) => $u->notify(new AbsenceNotice('requested', $name, ...$request->span())));
        }
        foreach ($decided as $request) {
            $this->tellOwner($request, $approve ? 'approved' : 'rejected', $approver);
            if ($approve) {
                $this->tellDeputy($request, 'deputy');
            }
            $this->raise($approve ? 'approved' : 'rejected', $request, $approver, $parts[$request->id] ?? null);
        }

        return $decided->count() + count($forwarded);
    }

    /** The owner takes back what has not begun; later, or for somebody else, an approver does. */
    public function cancel(User $actor, AbsenceRequest $absence, ?string $reason): void
    {
        [$request, $was, $parts] = DB::transaction(function () use ($actor, $absence, $reason): array {
            $request = AbsenceRequest::query()->whereKey($absence->id)->lockForUpdate()->firstOrFail();
            if (! $this->mayCancel($actor, $request)) {
                throw new AccessDeniedHttpException;
            }
            $was = $request->status;
            $request->update(['status' => 'cancelled', 'decision_note' => $reason]);
            $parts = $this->release($request);
            $this->audit->record('absences.cancelled', $request, [...self::period($request), ...$this->behalf($actor, $request)], $actor);

            return [$request, $was, $parts];
        }, 3);

        $this->raise('cancelled', $request, $actor, $parts);
        if ($was === 'approved') {
            $this->tellDeputy($request, 'deputy_free');
        }
        if ($actor->id !== $request->user_id) {
            $this->tellOwner($request, 'cancelled', $actor);
        } elseif ($request->decided_by !== null) {
            User::query()->find($request->decided_by)?->notify(new AbsenceNotice('taken_back', $actor->name, ...$request->span()));
        }
    }

    /** Whether a deputy is named who still decides or will: until the last day. */
    public function hasDeputy(AbsenceRequest $request): bool
    {
        return $request->deputy_id !== null && in_array($request->status, AbsenceRequest::LIVE, true) && $request->end_date->toDateString() >= $this->calendar->today();
    }

    /** Somebody is back early, or the deputy cannot: the days stay as they are, only the deputy goes (S-1844). */
    public function endDeputy(User $actor, AbsenceRequest $absence): void
    {
        $was = DB::transaction(function () use ($actor, $absence): AbsenceRequest {
            $request = AbsenceRequest::query()->whereKey($absence->id)->lockForUpdate()->firstOrFail();
            abort_unless($this->hasDeputy($request), 422);
            $was = clone $request;
            $request->update(['deputy_id' => null]);
            $this->audit->record('absences.deputy_ended', $request, [...self::period($request), 'deputy_id' => $was->deputy_id, ...$this->behalf($actor, $request)], $actor);

            return $was;
        }, 3);
        // Who only waited to be asked was never told.
        if ($was->status === 'approved') {
            $this->tellDeputy($was, 'deputy_free');
        }
        if ($actor->id !== $was->user_id) {
            $this->tellOwner($was, 'deputy_ended', $actor);
        }
    }

    /** @param bool|null $alone whether nobody else could decide, when the caller knows it already */
    public function mayCancel(User $actor, AbsenceRequest $request, ?bool $alone = null): bool
    {
        if (! in_array($request->status, AbsenceRequest::LIVE, true)) {
            return false;
        }
        if ($actor->id === $request->user_id) {
            return $request->status === 'requested' || $request->start_date->toDateString() > $this->calendar->today() || ($alone ?? $this->decidesAlone($actor));
        }

        return $this->mayDecideOn($actor, $request->user_id);
    }

    /** @return Builder<AbsenceRequest> waiting requests of others the user may decide on */
    public function pendingFor(User $approver): Builder
    {
        return AbsenceRequest::query()->where('status', 'requested')->where('user_id', '!=', $approver->id)
            ->when(! $this->permissions->allows($approver, 'absences.approve'), fn (Builder $q) => $q->whereIn('user_id', $this->chosen->peopleOf($approver->id))->whereNull('first_by'));
    }

    /**
     * With the right for the whole company, or chosen for the person: an
     * absence belongs to the person, not to a project, and who leads a
     * project chooses its members.
     */
    public function mayDecideOn(User $approver, string $userId): bool
    {
        return $approver->id !== $userId && ($this->permissions->allows($approver, 'absences.approve') || in_array($approver->id, $this->chosen->of($userId), true));
    }

    /** @return list<string>|null the people mayDecideOn() is true for, asked once for a whole list; null: everybody else */
    public function decidesOn(User $approver): ?array
    {
        return $this->permissions->allows($approver, 'absences.approve') ? null : $this->chosen->peopleOf($approver->id);
    }

    /** Whether the user decides on anybody. */
    public function decides(User $user): bool
    {
        return $this->permissions->allows($user, 'absences.approve') || $this->chosen->peopleOf($user->id) !== [];
    }

    public function decidesAlone(User $user): bool
    {
        return $this->approversOf($user)->isEmpty();
    }

    /**
     * People whose absences the user sees: everybody, or the own teams.
     *
     * @return Builder<User>
     */
    public function visibleTo(User $viewer): Builder
    {
        $query = User::query()->whereNull('deactivated_at')->whereNotIn('user_type', ['portal', 'service']);
        if ($this->permissions->allows($viewer, 'absences.view_team') || $this->permissions->allows($viewer, 'absences.approve')) {
            return $query;
        }

        return $query->whereIn('id', [$viewer->id, ...$this->chosen->peopleOf($viewer->id), ...$this->memberships->membersOf($this->memberships->projectIds($viewer))]);
    }

    /**
     * What the viewer is told about the type: the type, or only "absent". Who decides sees
     * what is asked for while it waits, because a vacation takes days; later and in the
     * calendar no type, or the hidden ones would be known by what is left.
     */
    public function typeFor(User $viewer, AbsenceRequest $request, ?bool $decides = null): string
    {
        if ($viewer->id === $request->user_id || $this->permissions->allows($viewer, 'absences.view_reasons')) {
            return $request->type;
        }

        return $request->status === 'requested' && ! AbsenceRequest::TYPES[$request->type]['private'] && ($decides ?? $this->mayDecideOn($viewer, $request->user_id)) ? $request->type : 'absent';
    }

    /**
     * Vacation of a year in halves; with hours also the minutes beside them, and how long a day of the person is.
     *
     * @param  string|null  $on  the day whose length of a day counts for the hours; null: today, in a past year its last day
     * @return Balance
     */
    public function balance(string $userId, int $year, ?string $on = null): array
    {
        return $this->balances([$userId], $year, $on)[$userId];
    }

    /**
     * @param  list<string>  $userIds
     * @return array<string, Balance>
     */
    public function balances(array $userIds, int $year, ?string $on = null): array
    {
        $parts = $this->parts($userIds, $year);
        $lengths = $this->lengths($parts, $on ?? min($this->calendar->today(), "{$year}-12-31"));

        $balances = [];
        foreach ($parts as $id => $of) {
            $halves = fn (int $p): int => DayParts::split($p, $lengths[$id] ?? 2)[0];
            $balances[$id] = [
                'entitled' => $halves($of['entitled']), 'carried' => $halves($of['carried']), 'approved' => $halves($of['approved']), 'requested' => $halves($of['requested']), 'left' => $halves($of['left']),
                ...(isset($of['available']) ? ['available' => $halves($of['available'])] : []), ...self::hoursBeside($of, $lengths[$id] ?? null),
            ];
        }

        return $balances;
    }

    /**
     * What one day is for the people who have hours beside their days.
     *
     * @param  array<string, array<string, int>>  $parts  by person
     * @return array<string, int>
     */
    public function lengths(array $parts, ?string $on = null): array
    {
        $ids = array_keys(array_filter($parts, fn (array $of): bool => array_any($of, fn (int $p): bool => $p % DayParts::HALF !== 0)));

        return array_map(fn (array $times): int => DayParts::length($times, $on ?? $this->calendar->today()), $ids === [] ? [] : $this->calendar->timesOf($ids));
    }

    /**
     * @param  array<string, int>  $parts
     * @return array{}|array{minutes: array<string, int>, day_minutes: int}
     */
    public static function hoursBeside(array $parts, ?int $length): array
    {
        $minutes = $length === null ? [] : array_filter(array_map(fn (int $p): int => DayParts::split($p, $length)[1], $parts));

        return $length === null || $minutes === [] ? [] : ['minutes' => $minutes, 'day_minutes' => $length];
    }

    /**
     * The vacation of a year in parts of a day (DayParts), so that hours add up.
     *
     * @param  list<string>  $userIds
     * @param  bool  $whole  as at the end of the year, for what goes over into the next one
     * @return array<string, array{entitled: int, carried: int, approved: int, requested: int, left: int, available?: int}> "available" is what was earned so far, when vacation accrues
     */
    public function parts(array $userIds, int $year, bool $whole = false): array
    {
        $default = $this->settings->get('absences.vacation_days');
        $allowances = Allowance::query()->whereIn('user_id', $userIds)->where('year', $year)->get()->keyBy('user_id');
        $types = array_keys(array_filter(AbsenceRequest::TYPES, fn (array $t): bool => $t['vacation']));
        $days = AbsenceDay::query()->with('request')->whereIn('user_id', $userIds)->whereDate('day', '>=', "{$year}-01-01")->whereDate('day', '<=', "{$year}-12-31")
            ->whereHas('request', fn (Builder $q) => $q->whereIn('type', $types))->get()->groupBy('user_id');

        $today = $this->calendar->today();
        $months = match (true) {
            $whole, (int) substr($today, 0, 4) > $year => 12,
            (int) substr($today, 0, 4) < $year => 0,
            default => (int) substr($today, 5, 2) - 1,
        };
        $accrues = $this->settings->get('absences.accrual') === 'monthly';
        $cap = $this->settings->get('absences.accrual_cap');

        $balances = [];
        foreach ($userIds as $id) {
            $entitled = $allowances->get($id)->halves ?? (is_int($default) ? $default * 2 : 0);
            $carried = ($allowances->get($id)->carried_halves ?? 0) * DayParts::HALF + ($allowances->get($id)->carried_parts ?? 0);
            $all = $entitled * DayParts::HALF;
            $sum = fn (string $status): int => DayParts::sum($days->get($id)?->filter(fn (AbsenceDay $d): bool => $d->request->status === $status) ?? []);
            $balances[$id] = ['entitled' => $all, 'carried' => $carried, 'approved' => $sum('approved'), 'requested' => $sum('requested'), 'left' => $all + $carried - $sum('approved') - $sum('requested')];
            if ($accrues) {
                $taken = [];
                foreach ($days->get($id) ?? [] as $day) {
                    $taken[$day->day->month] = ($taken[$day->day->month] ?? 0) + DayParts::sum([$day]);
                }
                $balances[$id]['available'] = Accrual::available($carried, $entitled, $months, $taken, is_int($cap) ? $cap * 2 * DayParts::HALF : null, DayParts::HALF);
            }
        }

        return $balances;
    }

    /**
     * Other active people who may decide on the person's absences.
     *
     * shortcut: asks the permissions of every user; look the roles up when a tenant has thousands.
     *
     * @return Collection<int, User>
     */
    private function approversOf(User $user): Collection
    {
        $chosen = $this->chosen->of($user->id);

        return User::query()->whereNull('deactivated_at')->whereNotIn('user_type', ['portal', 'service'])->whereKeyNot($user->id)->get()
            ->filter(fn (User $u): bool => $this->permissions->allows($u, 'absences.approve') || in_array($u->id, $chosen, true))->values()->toBase();
    }

    /**
     * Who is told of a new request: the person chosen for it, else everybody who may decide.
     *
     * @return Collection<int, User>
     */
    private function askedFirst(User $user): Collection
    {
        $chosen = $this->chosen->of($user->id);

        return $chosen === [] ? $this->approversOf($user) : User::query()->whereIn('id', $chosen)->get()->toBase();
    }

    /**
     * Others with the right for the whole company, who confirm in the second step.
     *
     * @return Collection<int, User>
     */
    private function confirmers(string $userId): Collection
    {
        return User::query()->whereNull('deactivated_at')->whereNotIn('user_type', ['portal', 'service'])->whereKeyNot($userId)->get()
            ->filter(fn (User $u): bool => $this->permissions->allows($u, 'absences.approve'))->values()->toBase();
    }

    /**
     * The working days of a request with their halves.
     *
     * @param  array{start_date: string, end_date: string, half_start: bool, half_end: bool}  $data
     * @return array<string, int>
     */
    private function days(string $userId, array $data): array
    {
        $days = array_fill_keys($this->calendar->workingDays($userId, $data['start_date'], $data['end_date']), 2);
        if ($days === []) {
            throw ValidationException::withMessages(['end_date' => __('absences:errors.no_working_day')]);
        }
        $single = $data['start_date'] === $data['end_date'];
        foreach (['half_start' => 'start_date', 'half_end' => 'end_date'] as $flag => $field) {
            if (! $data[$flag]) {
                continue;
            }
            // A half day off must be a day the person works; one day has one half.
            if (! isset($days[$data[$field]]) || ($single && $flag === 'half_end')) {
                throw ValidationException::withMessages([$flag => __('absences:errors.half_day')]);
            }
            $days[$data[$field]] = 1;
        }

        return $days;
    }

    /**
     * The hours of a request on one day, and what the person has to work then (S-1854).
     *
     * @param  array{type: string, start_date: string, end_date: string, half_start: bool, half_end: bool, from_time?: string|null, to_time?: string|null, deputy_id: string|null}  $data
     * @return array{minutes: int, day_minutes: int}
     */
    private function hours(string $userId, array $data): array
    {
        [$date, $from, $to] = [$data['start_date'], $data['from_time'] ?? null, $data['to_time'] ?? null];
        $refuse = fn (string $field, string $why, string $hours = ''): never => throw ValidationException::withMessages([$field => __("absences:errors.{$why}", ['hours' => $hours])]);
        match (true) {
            $this->settings->get('absences.hourly') !== true => $refuse('from_time', 'hours_off'),
            ! in_array($data['type'], AbsenceRequest::HOURLY, true) => $refuse('type', 'hours_type'),
            $data['end_date'] !== $date => $refuse('end_date', 'hours_day'),
            $data['half_start'] || $data['half_end'] => $refuse('half_start', 'hours_day'),
            // A deputy decides for the whole day.
            $data['deputy_id'] !== null => $refuse('deputy_id', 'hours_deputy'),
            default => null,
        };
        $minutes = $from === null || $to === null ? 0 : $this->calendar->minutesBetween($date, $from, $to);
        if ($minutes <= 0) {
            $refuse('to_time', 'hours_order');
        }
        if ($this->calendar->workingDays($userId, $date, $date) === []) {
            $refuse('end_date', 'no_working_day');
        }
        // Without it nobody knows which part of a day the hours are.
        $target = WorkingTime::minutesOn($this->calendar->times($userId), $date) ?? $refuse('from_time', 'hours_unknown');
        if ($minutes > $target) {
            $refuse('to_time', 'hours_long', sprintf('%d:%02d', intdiv($target, 60), $target % 60));
        }

        return ['minutes' => $minutes, 'day_minutes' => $target];
    }

    /** For rules. The kind of the absence is only for conditions of those who may see it, never for texts. */
    private function raise(string $what, AbsenceRequest $request, User $actor, ?int $days = null): void
    {
        $format = app(Formats::class)->for(null);
        $person = User::query()->findOrFail($request->user_id);
        $projects = $this->memberships->projectIds($person);
        event(new Happened("absences.{$what}", null, null, $actor->id, [], ['absence.person' => $person->name, 'absence.from' => $format->day($request->start_date->toDateString()), 'absence.to' => $format->day($request->end_date->toDateString())],
            ['days' => $days ?? self::partsOf($request), 'type' => [$request->type], 'project' => $projects], array_fill_keys($projects, ['data' => [], 'values' => []])));
    }

    /** @return int what it was, in parts of a day */
    private function release(AbsenceRequest $request): int
    {
        $parts = self::partsOf($request);
        AbsenceDay::query()->where('request_id', $request->id)->delete();

        return $parts;
    }

    private static function partsOf(AbsenceRequest $request): int
    {
        return DayParts::sum(AbsenceDay::query()->where('request_id', $request->id)->get());
    }

    /** @param 'approved'|'rejected'|'cancelled'|'deputy_ended' $what */
    private function tellOwner(AbsenceRequest $request, string $what, User $actor): void
    {
        User::query()->findOrFail($request->user_id)->notify(new AbsenceNotice($what, $actor->name, ...$request->span()));
    }

    /** @return array{}|array{stands_in_for: string} whose deputy decided (S-1844) */
    private function behalf(User $actor, AbsenceRequest $request): array
    {
        $for = $actor->id === $request->user_id || $this->permissions->allows($actor, 'absences.approve') ? null : $this->chosen->standsFor($actor->id, $request->user_id);

        return $for === null ? [] : ['stands_in_for' => $for];
    }

    /** @param 'deputy'|'deputy_free' $what */
    private function tellDeputy(AbsenceRequest $request, string $what): void
    {
        $deputy = $request->deputy_id === null ? null : User::query()->whereNull('deactivated_at')->find($request->deputy_id);
        $deputy?->notify(new AbsenceNotice($what, User::query()->findOrFail($request->user_id)->name, ...$request->span()));
    }

    /** @return array{from: string, to: string} */
    private static function period(AbsenceRequest $request): array
    {
        return ['from' => $request->start_date->toDateString(), 'to' => $request->end_date->toDateString()];
    }
}
