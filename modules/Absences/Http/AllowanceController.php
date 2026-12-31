<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Absences\Http;

use App\Audit\AuditLog;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Settings\Settings;
use App\Support\Lists;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Absences\Domain\Absences;
use Modules\Absences\Domain\Allowance;
use Modules\Absences\Domain\Approvers;
use Modules\Absences\Domain\CarryOver;
use Modules\Absences\Domain\ChosenApprover;
use Modules\Absences\Domain\CompanyDay;
use Modules\Absences\Domain\Holidays;
use Modules\Absences\Domain\UserRegion;
use Modules\Absences\Domain\UsualTimes;
use Modules\Absences\Domain\WorkCalendar;

/**
 * Vacation and region of every person, and days off of the company (S-0998).
 */
class AllowanceController extends Controller
{
    public function index(Request $request, Absences $absences, WorkCalendar $calendar, Settings $settings, CarryOver $carryOver): Response
    {
        $year = AbsenceController::year($request, $calendar);

        return Inertia::render('Absences::Manage', [
            'year' => $year,
            'people' => self::people($year, $absences),
            'regions' => Holidays::REGIONS,
            'companyRegion' => $settings->get('absences.region'),
            'companyDays' => self::days($year),
            'canSetUp' => $this->currentUser($request)->can('core.settings.manage'),
            'accrues' => $settings->get('absences.accrual') === 'monthly',
            'carryCap' => $settings->get('absences.carry_cap'),
            'carryOver' => $carryOver->preview($year),
            'carryOpen' => $carryOver->open($year),
            'carryEarly' => $carryOver->early($year),
            'tabs' => AbsenceController::tabs($this->currentUser($request)),
        ]);
    }

    /** What was left of the year before goes into this one, up to the cap of the settings (PRD-US-06). */
    public function carry(Request $request, CarryOver $carryOver): RedirectResponse
    {
        $year = self::carryOver($request, $this->currentUser($request), $carryOver);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('absences:toast.saved')]);

        return to_route('absences.manage', ['year' => $year]);
    }

    public static function carryOver(Request $request, User $actor, CarryOver $carryOver): int
    {
        // "people": only these, when a request of theirs was refused since the last time (S-1846).
        $request->validate(['year' => ['required', 'integer', 'min:2001', 'max:2099'], 'people' => ['nullable', 'list', 'min:1', 'max:500'], 'people.*' => ['required', 'string', 'max:26']]);
        $people = $request->filled('people') ? array_map(strtolower(...), Lists::strings($request->array('people'))) : null;
        if (in_array($actor->id, $people ?? [], true)) {
            self::refuseOwn($actor, $actor, 'people');
        }
        $carryOver->run($request->integer('year'), $people, $actor);

        return $request->integer('year');
    }

    public function update(Request $request, string $person, AuditLog $audit): RedirectResponse
    {
        $year = self::save($request, User::query()->whereNull('anonymized_at')->whereNotIn('user_type', ['portal', 'service'])->findOrFail($person), $this->currentUser($request), $audit);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('absences:toast.saved')]);

        return to_route('absences.manage', ['year' => $year]);
    }

    public function storeDay(Request $request, AuditLog $audit): RedirectResponse
    {
        $day = self::addDay($request, $this->currentUser($request), $audit);

        return to_route('absences.manage', ['year' => $day->day->year]);
    }

    public function destroyDay(Request $request, string $company_day, AuditLog $audit): RedirectResponse
    {
        $day = CompanyDay::query()->findOrFail($company_day);
        self::removeDay($day, $this->currentUser($request), $audit);

        return to_route('absences.manage', ['year' => $day->day->year]);
    }

    /** @return list<array<string, mixed>> */
    public static function people(int $year, Absences $absences): array
    {
        $users = User::query()->whereNull('deactivated_at')->whereNotIn('user_type', ['portal', 'service'])->orderBy('name')->orderBy('id')->get();
        $balances = $absences->balances(array_values($users->map(fn (User $u): string => $u->id)->all()), $year);
        $regions = UserRegion::query()->get()->keyBy('user_id');
        $chosen = ChosenApprover::query()->get()->keyBy('user_id');

        return array_values($users->map(fn (User $u): array => ['id' => $u->id, 'name' => $u->name, 'region' => $regions->get($u->id)?->region, 'approver_id' => $chosen->get($u->id)?->by_lead ? Approvers::LEAD : $chosen->get($u->id)?->approver_id, ...$balances[$u->id]])->all());
    }

    /** @return list<array{id: string, day: string, name: string}> */
    public static function days(int $year): array
    {
        return array_values(CompanyDay::query()->whereDate('day', '>=', "{$year}-01-01")->whereDate('day', '<=', "{$year}-12-31")->orderBy('day')->get()
            ->map(fn (CompanyDay $d): array => ['id' => $d->id, 'day' => $d->day->toDateString(), 'name' => $d->name])->all());
    }

    /** Nobody sets the own vacation or working time while somebody else can. */
    public static function refuseOwn(User $person, User $actor, string $field): void
    {
        if ($person->id === $actor->id && User::query()->whereNull('deactivated_at')->whereKeyNot($actor->id)->get()->contains(fn (User $u): bool => $u->can('absences.manage'))) {
            throw ValidationException::withMessages([$field => __('absences:errors.own_allowance')]);
        }
    }

    /** Save the vacation of a year (in halves) and the region; no region is the one of the company. */
    public static function save(Request $request, User $user, User $actor, AuditLog $audit): int
    {
        self::refuseOwn($user, $actor, 'halves');
        $request->validate([
            'year' => ['required', 'integer', 'min:2000', 'max:2099'],
            'halves' => ['required', 'integer', 'min:0', 'max:732'],
            'carried_halves' => ['required', 'integer', 'min:0', 'max:732'],
            'region' => ['nullable', Rule::in(Holidays::REGIONS)],
            // The day the holidays count from; needed once hours or absences exist (S-1788).
            'region_from' => ['nullable', 'date_format:Y-m-d', 'after:2000-01-01', 'before:2100-01-01'],
            'approver_id' => ['nullable', 'string', function (string $attribute, mixed $value, callable $fail) use ($user): void {
                if ($value === Approvers::LEAD) {
                    return;
                }
                $id = is_string($value) ? strtolower($value) : '';
                if ($id === $user->id || User::query()->whereKey($id)->whereNull('deactivated_at')->whereNotIn('user_type', ['portal', 'service'])->doesntExist()) {
                    $fail(__('absences:errors.approver'));
                }
            }],
        ]);
        $year = $request->integer('year');
        $region = $request->filled('region') ? $request->string('region')->toString() : null;
        DB::transaction(function () use ($request, $user, $actor, $audit, $year, $region): void {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $values = ['halves' => $request->integer('halves'), 'carried_halves' => $request->integer('carried_halves')];
            $allowance = Allowance::query()->firstOrNew(['user_id' => $user->id, 'year' => $year]);
            // Another number by hand is a decision: the carry-over offers nothing on top of it (S-1846).
            // Sent back as it was shown, it is none: hours beside it can make the shown number half a day more.
            $byHand = $values['carried_halves'] !== ($allowance->exists ? app(Absences::class)->balance($user->id, $year)['carried'] : 0);
            $values['carried_halves'] = $byHand ? $values['carried_halves'] : $allowance->carried_halves ?? 0;
            $allowance->fill([...$values, ...($byHand ? ['carried_over' => false, 'carried_parts' => 0] : [])])->save();
            if (! $request->has('region')) {
                $region = UserRegion::query()->where('user_id', $user->id)->first()?->region;
            } else {
                app(UsualTimes::class)->setRegion($user, $region, $request->filled('region_from') ? $request->string('region_from')->toString() : null, $actor);
            }
            $approver = [];
            if ($request->has('approver_id')) {
                $approver = ['approver' => $request->filled('approver_id') ? $request->string('approver_id')->lower()->toString() : null];
                app(Approvers::class)->choose($user->id, $approver['approver']);
            }
            $audit->record('absences.allowance.changed', $user, ['year' => $year, ...$values, 'region' => $region, ...$approver], $actor);
        }, 3);

        return $year;
    }

    public static function addDay(Request $request, User $actor, AuditLog $audit): CompanyDay
    {
        $request->validate([
            'day' => ['required', 'date_format:Y-m-d', 'after:2000-01-01', 'before:2100-01-01', function (string $attribute, mixed $value, callable $fail): void {
                if (is_string($value) && CompanyDay::query()->whereDate('day', $value)->exists()) {
                    $fail(__('absences:errors.company_day'));
                }
            }],
            'name' => ['required', 'string', 'max:120'],
        ]);
        try {
            return DB::transaction(function () use ($request, $actor, $audit): CompanyDay {
                $day = CompanyDay::query()->create(['day' => $request->string('day')->toString(), 'name' => $request->string('name')->toString()]);
                $audit->record('absences.company_day.added', $day, ['day' => $day->day->toDateString()], $actor);

                return $day;
            });
        } catch (UniqueConstraintViolationException) {
            // Somebody entered it in the same moment.
            throw ValidationException::withMessages(['day' => __('absences:errors.company_day')]);
        }
    }

    public static function removeDay(CompanyDay $day, User $actor, AuditLog $audit): void
    {
        DB::transaction(function () use ($day, $actor, $audit): void {
            $audit->record('absences.company_day.removed', $day, ['day' => $day->day->toDateString()], $actor);
            $day->delete();
        });
    }
}
