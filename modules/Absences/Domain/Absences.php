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

    /** @param array{type: string, start_date: string, end_date: string, half_start: bool, half_end: bool, note: string|null, deputy_id: string|null} $data */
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
            $days = $this->days($user->id, $data);
            $taken = AbsenceDay::query()->where('user_id', $user->id)->whereDate('day', '>=', $data['start_date'])->whereDate('day', '<=', $data['end_date'])->get()
                ->groupBy(fn (AbsenceDay $d): string => $d->day->toDateString())->map(fn (Collection $rows): int => self::halves($rows));
            foreach ($days as $date => $halves) {
                if ($halves + ($taken[$date] ?? 0) > 2) {
                    throw ValidationException::withMessages(['start_date' => __('absences:errors.overlap')]);
                }
            }

            $alone = $approvers->isEmpty();
            $request = AbsenceRequest::query()->create([...$data, 'user_id' => $user->id, 'halves' => array_sum($days), 'status' => $alone ? 'approved' : 'requested', 'decided_at' => $alone ? now() : null]);
            foreach ($days as $date => $halves) {
                AbsenceDay::query()->create(['request_id' => $request->id, 'user_id' => $user->id, 'day' => $date, 'halves' => $halves]);
            }
            $this->audit->record('absences.requested', $request, [...self::period($request), ...($alone ? ['approved_without_approver' => true] : [])], $user);

            return $request;
        }, 3);

        $approvers->each(fn (User $u) => $u->notify(new AbsenceNotice('requested', $user->name, ...self::period($request))));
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
        $forwarded = [];
        $final = $this->permissions->allows($approver, 'absences.approve') || $this->settings->get('absences.second_step') !== true;
        $decided = DB::transaction(function () use ($approver, $ids, $approve, $reason, $final, &$forwarded): Collection {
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
                    $this->release($request);
                }
                $this->audit->record($approve ? 'absences.approved' : 'absences.rejected', $request, [...self::period($request), ...$this->behalf($approver, $request)], $approver);
            }

            return $requests;
        }, 3);

        foreach ($forwarded as $request) {
            $name = User::query()->find($request->user_id)->name ?? '';
            $this->confirmers($request->user_id)->each(fn (User $u) => $u->notify(new AbsenceNotice('requested', $name, ...self::period($request))));
        }
        foreach ($decided as $request) {
            $this->tellOwner($request, $approve ? 'approved' : 'rejected', $approver);
            if ($approve) {
                $this->tellDeputy($request, 'deputy');
                $this->raise('approved', $request, $approver);
            }
        }

        return $decided->count() + count($forwarded);
    }

    /** The owner takes back what has not begun; later, or for somebody else, an approver does. */
    public function cancel(User $actor, AbsenceRequest $absence, ?string $reason): void
    {
        [$request, $was] = DB::transaction(function () use ($actor, $absence, $reason): array {
            $request = AbsenceRequest::query()->whereKey($absence->id)->lockForUpdate()->firstOrFail();
            if (! $this->mayCancel($actor, $request)) {
                throw new AccessDeniedHttpException;
            }
            $was = $request->status;
            $request->update(['status' => 'cancelled', 'decision_note' => $reason]);
            $this->release($request);
            $this->audit->record('absences.cancelled', $request, [...self::period($request), ...$this->behalf($actor, $request)], $actor);

            return [$request, $was];
        }, 3);

        if ($was === 'approved') {
            $this->tellDeputy($request, 'deputy_free');
        }
        if ($actor->id !== $request->user_id) {
            $this->tellOwner($request, 'cancelled', $actor);
        } elseif ($request->decided_by !== null) {
            User::query()->find($request->decided_by)?->notify(new AbsenceNotice('taken_back', $actor->name, ...self::period($request)));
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

    /** @return array{entitled: int, carried: int, approved: int, requested: int, left: int, available?: int} vacation of a year in halves */
    public function balance(string $userId, int $year): array
    {
        return $this->balances([$userId], $year)[$userId];
    }

    /**
     * @param  list<string>  $userIds
     * @param  bool  $whole  as at the end of the year, for what goes over into the next one
     * @return array<string, array{entitled: int, carried: int, approved: int, requested: int, left: int, available?: int}> "available" is what was earned so far, when vacation accrues
     */
    public function balances(array $userIds, int $year, bool $whole = false): array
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
            $carried = $allowances->get($id)->carried_halves ?? 0;
            $sum = fn (string $status): int => self::halves($days->get($id)?->filter(fn (AbsenceDay $d): bool => $d->request->status === $status) ?? new Collection);
            $balances[$id] = ['entitled' => $entitled, 'carried' => $carried, 'approved' => $sum('approved'), 'requested' => $sum('requested'), 'left' => $entitled + $carried - $sum('approved') - $sum('requested')];
            if ($accrues) {
                $taken = [];
                foreach ($days->get($id) ?? [] as $day) {
                    $taken[$day->day->month] = ($taken[$day->day->month] ?? 0) + $day->halves;
                }
                $balances[$id]['available'] = Accrual::available($carried, $entitled, $months, $taken, is_int($cap) ? $cap * 2 : null);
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

    /** @param Collection<int, AbsenceDay> $days */
    private static function halves(Collection $days): int
    {
        return array_sum($days->map(fn (AbsenceDay $d): int => $d->halves)->all());
    }

    /** For rules. The kind of the absence is only for conditions of those who may see it, never for texts. */
    private function raise(string $what, AbsenceRequest $request, User $actor): void
    {
        $format = app(Formats::class)->for(null);
        $person = User::query()->findOrFail($request->user_id);
        $projects = $this->memberships->projectIds($person);
        event(new Happened("absences.{$what}", null, null, $actor->id, [], ['absence.person' => $person->name, 'absence.from' => $format->day($request->start_date->toDateString()), 'absence.to' => $format->day($request->end_date->toDateString())],
            ['days' => self::halves(AbsenceDay::query()->where('request_id', $request->id)->get()), 'type' => [$request->type], 'project' => $projects], array_fill_keys($projects, ['data' => [], 'values' => []])));
    }

    private function release(AbsenceRequest $request): void
    {
        AbsenceDay::query()->where('request_id', $request->id)->delete();
    }

    /** @param 'approved'|'rejected'|'cancelled'|'deputy_ended' $what */
    private function tellOwner(AbsenceRequest $request, string $what, User $actor): void
    {
        User::query()->findOrFail($request->user_id)->notify(new AbsenceNotice($what, $actor->name, ...self::period($request)));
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
        $deputy?->notify(new AbsenceNotice($what, User::query()->findOrFail($request->user_id)->name, ...self::period($request)));
    }

    /** @return array{from: string, to: string} */
    private static function period(AbsenceRequest $request): array
    {
        return ['from' => $request->start_date->toDateString(), 'to' => $request->end_date->toDateString()];
    }
}
