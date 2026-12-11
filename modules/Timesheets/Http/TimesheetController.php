<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Timesheets\Http;

use App\Ai\Gateway;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Settings\Settings;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Projects\Contracts\ProjectDirectory;
use Modules\Timesheets\Contracts\DayHints;
use Modules\Timesheets\Contracts\DaysOff;
use Modules\Timesheets\Domain\RecurringBookings;
use Modules\Timesheets\Domain\TimeEntry;
use Modules\Timesheets\Domain\TimePeriod;
use Modules\Timesheets\Domain\Timers;
use Modules\Timesheets\Domain\Timesheets;

/**
 * The week of the signed-in user (S-0945).
 */
class TimesheetController extends Controller
{
    public function index(Request $request, ProjectDirectory $projects, TenantContext $tenant, Settings $settings, Timers $timers, DaysOff $daysOff, RecurringBookings $recurring): Response
    {
        $user = $this->currentUser($request);
        $date = $request->query('date');
        $date = is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}\z/', $date) === 1 && strtotime($date) !== false ? $date : now($user->timezone ?? $tenant->current()->timezone)->toDateString();
        [$from, $to] = Timesheets::week($date);
        $entries = TimeEntry::query()->where('user_id', $user->id)->whereDate('work_date', '>=', $from)->whereDate('work_date', '<=', $to)->orderBy('id')->get();

        // Packages of the week: what can be booked on any of its days, and what was booked.
        $packages = [];
        $days = [];
        $off = $daysOff->between($user->id, $from, $to);
        for ($day = CarbonImmutable::parse($from, 'UTC'); $day->toDateString() <= $to; $day = $day->addDay()) {
            $days[] = ['date' => $day->toDateString(), 'locked' => TimePeriod::isLocked($day->toDateString()), 'off' => $off[$day->toDateString()] ?? null];
            foreach ($projects->bookable($user->id, $day->toDateString()) as $package) {
                $packages[$package['id']] = $package;
            }
        }
        $booked = $projects->workPackages(array_values($entries->map(fn (TimeEntry $e): string => $e->work_package_id)->unique()->all()));

        return Inertia::render('Timesheets::Week', [
            'from' => $from,
            'days' => $days,
            'packages' => array_values([...$packages, ...$booked]),
            'bookable' => array_keys($packages),
            'entries' => $entries->map(fn (TimeEntry $e): array => [
                ...$e->only(['id', 'work_package_id', 'duration_minutes', 'billable_minutes', 'description', 'status', 'reject_reason', 'correction_reason']),
                'date' => $e->work_date->toDateString(),
                'correction' => $e->corrects_id !== null,
            ])->all(),
            'dayWarning' => $settings->get('timesheets.day_warning_minutes'),
            'timer' => ($timer = $timers->running($user)) === null ? null : ['work_package_id' => $timer->work_package_id, 'started_at' => $timer->started_at->toIso8601ZuluString(), 'name' => $projects->workPackages([$timer->work_package_id])[$timer->work_package_id]['name'] ?? ''],
            'canBook' => $user->can('timesheets.book'),
            'proposals' => $user->can('timesheets.book') ? count($recurring->proposals($user)) : 0,
        ]);
    }

    /** One day of the signed-in user with the timer (S-0946); today in the time zone of the user by default. */
    public function day(Request $request, ProjectDirectory $projects, TenantContext $tenant, Settings $settings, Timers $timers, DaysOff $daysOff, RecurringBookings $recurring, DayHints $hints, Gateway $gateway): Response
    {
        $user = $this->currentUser($request);
        $today = now($user->timezone ?? $tenant->current()->timezone)->toDateString();
        $date = self::validDay($request->query('date')) ?? $today;
        $entries = TimeEntry::query()->where('user_id', $user->id)->whereDate('work_date', $date)->orderBy('id')->get();
        $packages = [];
        foreach ($projects->bookable($user->id, $date) as $package) {
            $packages[$package['id']] = $package;
        }
        $booked = $projects->workPackages(array_values($entries->map(fn (TimeEntry $e): string => $e->work_package_id)->unique()->all()));

        return Inertia::render('Timesheets::Day', [
            'date' => $date,
            'today' => $today,
            'hints' => $user->can('timesheets.book') ? array_values(array_filter($hints->of($user, $date), fn (array $h): bool => isset($packages[$h['work_package_id']]))) : [],
            'ai' => $user->can('timesheets.book') && $gateway->available($user, 'timesheets.improve'),
            'locked' => TimePeriod::isLocked($date),
            'off' => $daysOff->between($user->id, $date, $date)[$date] ?? null,
            'packages' => array_values([...$packages, ...$booked]),
            'bookable' => array_keys($packages),
            'entries' => $entries->map(fn (TimeEntry $e): array => [
                ...$e->only(['id', 'work_package_id', 'duration_minutes', 'billable_minutes', 'description', 'status', 'reject_reason', 'correction_reason']),
                'date' => $e->work_date->toDateString(),
                'correction' => $e->corrects_id !== null,
            ])->all(),
            'dayWarning' => $settings->get('timesheets.day_warning_minutes'),
            'timer' => ($timer = $timers->running($user)) === null ? null : ['work_package_id' => $timer->work_package_id, 'started_at' => $timer->started_at->toIso8601ZuluString(), 'name' => $projects->workPackages([$timer->work_package_id])[$timer->work_package_id]['name'] ?? ''],
            'canBook' => $user->can('timesheets.book'),
            'proposals' => $user->can('timesheets.book') ? count($recurring->proposals($user)) : 0,
        ]);
    }

    /** The own time of a month in whole weeks (PRD-TIME-03). */
    public function calendar(Request $request, ProjectDirectory $projects, TenantContext $tenant, DaysOff $daysOff): Response
    {
        $user = $this->currentUser($request);
        $today = now($user->timezone ?? $tenant->current()->timezone)->toDateString();
        $month = $request->query('month');
        $first = self::validDay(is_string($month) ? $month.'-01' : null) ?? substr($today, 0, 7).'-01';
        $from = Timesheets::week($first)[0];
        $to = Timesheets::week(CarbonImmutable::parse($first, 'UTC')->endOfMonth()->toDateString())[1];
        $entries = TimeEntry::query()->where('user_id', $user->id)->whereDate('work_date', '>=', $from)->whereDate('work_date', '<=', $to)->orderBy('id')->get();
        $packages = $projects->workPackages(array_values($entries->map(fn (TimeEntry $e): string => $e->work_package_id)->unique()->all()));
        $off = $daysOff->between($user->id, $from, $to);
        $days = [];
        $total = 0;
        for ($day = CarbonImmutable::parse($from, 'UTC'); $day->toDateString() <= $to; $day = $day->addDay()) {
            $date = $day->toDateString();
            $own = $entries->filter(fn (TimeEntry $e): bool => $e->work_date->toDateString() === $date);
            $minutes = $own->sum(fn (TimeEntry $e): int => $e->duration_minutes);
            $total += str_starts_with($date, substr($first, 0, 7)) ? $minutes : 0;
            $days[] = [
                'date' => $date,
                'minutes' => $minutes,
                'off' => $off[$date] ?? null,
                'entries' => $own->map(fn (TimeEntry $e): array => ['name' => isset($packages[$e->work_package_id]) ? $packages[$e->work_package_id]['code'].' '.$packages[$e->work_package_id]['name'] : '', 'minutes' => $e->duration_minutes, 'status' => $e->status])->values()->all(),
            ];
        }

        return Inertia::render('Timesheets::Calendar', ['month' => substr($first, 0, 7), 'today' => $today, 'days' => $days, 'total' => $total]);
    }

    /** A real calendar day (Y-m-d) between 2000 and 2100, else null. */
    public static function validDay(mixed $value): ?string
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}\z/', $value) !== 1 || $value <= '2000-01-01' || $value >= '2100-01-01') {
            return null;
        }
        $day = CarbonImmutable::createFromFormat('!Y-m-d', $value, 'UTC');

        return $day !== null && $day->toDateString() === $value ? $value : null;
    }

    public function improve(Request $request, Gateway $gateway): JsonResponse
    {
        return response()->json(self::clearer($request, $gateway, $this->currentUser($request)));
    }

    /** @return array{request: string, text: string} a proposal; nothing is saved */
    public static function clearer(Request $request, Gateway $gateway, User $user): array
    {
        $request->validate(['text' => ['required', 'string', 'max:2000']]);
        $answer = $gateway->ask($user, 'timesheets.improve', ['texts' => $request->string('text')->toString()]);

        return ['request' => $answer->request, 'text' => mb_substr($answer->text, 0, 2000)];
    }

    public function book(Request $request, Timesheets $timesheets): JsonResponse
    {
        $entry = $timesheets->book($this->currentUser($request), ...self::cell($request));

        return response()->json($entry === null ? ['entry' => null] : ['entry' => [
            ...$entry->only(['id', 'work_package_id', 'duration_minutes', 'billable_minutes', 'description', 'status']),
            'date' => $entry->work_date->toDateString(),
        ]]);
    }

    public function submit(Request $request, Timesheets $timesheets): RedirectResponse
    {
        $request->validate(['date' => ['required', 'date_format:Y-m-d']]);
        $date = $request->string('date')->toString();
        $count = $timesheets->submitWeek($this->currentUser($request), $date);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('timesheets:submitted', ['count' => $count])]);

        return to_route('timesheets.index', ['date' => $date]);
    }

    /** @return array{workPackageId: string, date: string, minutes: int, description: string|null} */
    public static function cell(Request $request): array
    {
        $request->validate([
            'work_package_id' => ['required', 'ulid'],
            'date' => ['required', 'date_format:Y-m-d', 'after:2000-01-01', 'before:2100-01-01'],
            // The longest local day; the day itself sets the real limit.
            'minutes' => ['required', 'integer', 'min:0', 'max:1560'],
            // More than one input: a cell can hold the merged texts of earlier entries.
            'description' => ['nullable', 'string', 'max:'.Timesheets::DESCRIPTION],
        ]);
        $description = $request->input('description');

        return [
            'workPackageId' => $request->string('work_package_id')->lower()->toString(),
            'date' => $request->string('date')->toString(),
            'minutes' => $request->integer('minutes'),
            'description' => is_string($description) ? $description : null,
        ];
    }
}
