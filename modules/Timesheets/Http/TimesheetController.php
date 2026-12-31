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
use App\Users\OwnApproval;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Projects\Contracts\ProjectDirectory;
use Modules\Timesheets\Contracts\BookingRoles;
use Modules\Timesheets\Contracts\DayHints;
use Modules\Timesheets\Contracts\DaysOff;
use Modules\Timesheets\Contracts\TaskTimes;
use Modules\Timesheets\Domain\RecurringBookings;
use Modules\Timesheets\Domain\TimeEntry;
use Modules\Timesheets\Domain\TimePeriod;
use Modules\Timesheets\Domain\Timer;
use Modules\Timesheets\Domain\Timers;
use Modules\Timesheets\Domain\Timesheets;

/**
 * The week of the signed-in user (S-0945).
 */
class TimesheetController extends Controller
{
    public function index(Request $request, ProjectDirectory $projects, TenantContext $tenant, Settings $settings, Timers $timers, DaysOff $daysOff, RecurringBookings $recurring, OwnApproval $own, TaskTimes $tasks): Response
    {
        $user = $this->currentUser($request);
        $date = $request->query('date');
        $date = is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}\z/', $date) === 1 && strtotime($date) !== false ? $date : now($user->timezone ?? $tenant->current()->timezone)->toDateString();
        [$from, $to] = Timesheets::week($date);
        $entries = TimeEntry::query()->where('user_id', $user->id)->whereDate('work_date', '>=', $from)->whereDate('work_date', '<=', $to)->orderBy('id')->get();

        // Packages of the week: what can be booked on any of its days, and what was booked.
        $packages = array_column($projects->bookableBetween($user->id, $from, $to), null, 'id');
        $days = [];
        $off = $daysOff->between($user->id, $from, $to);
        $locked = [];
        for ($day = CarbonImmutable::parse($from, 'UTC'); $day->year < 10000 && $day->toDateString() <= $to; $day = $day->addDay()) {
            $days[] = ['date' => $day->toDateString(), 'locked' => $locked[$day->month] ??= TimePeriod::isLocked($day->toDateString()), 'off' => $off[$day->toDateString()] ?? null];
        }
        $booked = $projects->workPackages(array_values($entries->map(fn (TimeEntry $e): string => $e->work_package_id)->unique()->all()));
        [$rows, $rowOf] = self::jobRows($user->id, array_values([...$packages, ...$booked]), $entries);
        $names = User::query()->whereIn('id', [...$entries->pluck('approved_by'), ...$entries->pluck('approved_for')])->pluck('name', 'id');

        return Inertia::render('Timesheets::Week', [
            'from' => $from,
            'days' => $days,
            'packages' => $rows,
            'bookable' => array_keys($packages),
            'entries' => $entries->map(fn (TimeEntry $e): array => [
                ...$e->only(['id', 'work_package_id', 'job_role_id', 'duration_minutes', 'billable_minutes', 'description', 'status', 'reject_reason', 'correction_reason']),
                'date' => $e->work_date->toDateString(),
                'correction' => $e->corrects_id !== null,
                'job_role_id' => $rowOf($e),
                // Who approved it, and whose deputy that was (S-1844).
                'approved' => $e->approved_by === null ? null : ['by' => $names->get($e->approved_by) ?? '', 'for' => $names->get($e->approved_for ?? '')],
            ])->all(),
            // What of it is on tasks (S-1842); null without tasks.
            'tasks' => $tasks->of($user, array_values($entries->map(fn (TimeEntry $e): string => $e->id)->all())),
            'dayWarning' => $settings->get('timesheets.day_warning_minutes'),
            'timer' => ($timer = $timers->running($user)) === null ? null : ['work_package_id' => $timer->work_package_id, 'started_at' => $timer->started_at->toIso8601ZuluString(), 'name' => self::timerName($projects, $timer)],
            'canBook' => $user->can('timesheets.book'),
            'proposals' => $user->can('timesheets.book') ? count($recurring->proposals($user)) : 0,
            // Time nobody could approve: where to switch on that it is the person (S-1822).
            'ownApproval' => $user->can('core.settings.manage') && $user->can('timesheets.approve') && ! $own->on($user) && $own->alone($user) ? route('admin.settings.index', absolute: false).'#settings-core' : null,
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
        [$rows, $rowOf] = self::jobRows($user->id, array_values([...$packages, ...$booked]), $entries);

        return Inertia::render('Timesheets::Day', [
            'date' => $date,
            'today' => $today,
            'hints' => $user->can('timesheets.book') ? array_values(array_filter($hints->of($user, $date), fn (array $h): bool => isset($packages[$h['work_package_id']]))) : [],
            'ai' => $user->can('timesheets.book') && $gateway->available($user, 'timesheets.improve'),
            'locked' => TimePeriod::isLocked($date),
            'off' => $daysOff->between($user->id, $date, $date)[$date] ?? null,
            'packages' => $rows,
            'bookable' => array_keys($packages),
            'entries' => $entries->map(fn (TimeEntry $e): array => [
                ...$e->only(['id', 'work_package_id', 'job_role_id', 'duration_minutes', 'billable_minutes', 'description', 'status', 'reject_reason', 'correction_reason']),
                'date' => $e->work_date->toDateString(),
                'correction' => $e->corrects_id !== null,
                'job_role_id' => $rowOf($e),
            ])->all(),
            'dayWarning' => $settings->get('timesheets.day_warning_minutes'),
            'timer' => ($timer = $timers->running($user)) === null ? null : ['work_package_id' => $timer->work_package_id, 'started_at' => $timer->started_at->toIso8601ZuluString(), 'name' => self::timerName($projects, $timer)],
            'canBook' => $user->can('timesheets.book'),
            'proposals' => $user->can('timesheets.book') ? count($recurring->proposals($user)) : 0,
        ]);
    }

    /** The package the timer runs on, with its job where one was chosen. */
    private static function timerName(ProjectDirectory $projects, Timer $timer): string
    {
        $job = $timer->job_role_id === null ? null : app(BookingRoles::class)->names([$timer->job_role_id])[$timer->job_role_id] ?? null;

        return implode(' · ', array_filter([$projects->workPackages([$timer->work_package_id])[$timer->work_package_id]['name'] ?? '', $job, $timer->description]));
    }

    /**
     * The rows of the timesheet: a package once, or once for each job where the person
     * has several in its project or has booked in several (BL-113).
     *
     * @param  list<array{id: string, project_id: string, code: string, name: string, project: string}>  $packages
     * @param  Collection<int, TimeEntry>  $entries
     * @return array{0: list<array{id: string, project_id: string, code: string, name: string, project: string, role_id: string|null, role: string|null, gone: bool}>, 1: Closure(TimeEntry): (string|null)} the rows, and the job whose row an entry stands in
     */
    private static function jobRows(string $userId, array $packages, Collection $entries): array
    {
        $roles = app(BookingRoles::class);
        $names = $roles->names($entries->map(fn (TimeEntry $e): ?string => $e->job_role_id)->all());
        $rows = $main = [];
        $held = $roles->ofAll($userId, array_values(array_unique(array_column($packages, 'project_id'))));
        foreach (collect($packages)->unique('id') as $package) {
            $project = $package['project_id'];
            $held[$project] ??= [];
            $jobs = array_column($held[$project], 'name', 'id');
            $main[$package['id']] = array_key_first($jobs);
            // Time booked without a job stands with the main job.
            foreach ($entries->where('work_package_id', $package['id']) as $entry) {
                $id = $entry->job_role_id ?? $main[$package['id']];
                // With no job left, time without one keeps a row of its own.
                $jobs[$id ?? ''] ??= $names[$id ?? ''] ?? '';
            }
            // Nobody left to book as: a plain row, beside those that hold time of a job.
            if ($main[$package['id']] === null) {
                $jobs[''] ??= '';
            }
            $mine = array_column($held[$project], 'id');
            foreach ($jobs as $id => $name) {
                // A job taken away keeps its row for the time in it, and takes no new one.
                $rows[] = [...$package, 'role_id' => $id === '' ? null : $id, 'role' => count($jobs) > 1 ? $name : null, 'gone' => $id !== '' && ! in_array($id, $mine, true)];
            }
        }

        return [$rows, fn (TimeEntry $e): ?string => $e->job_role_id ?? $main[$e->work_package_id] ?? null];
    }

    /**
     * The rows of the timesheet as a list to choose one from (S-1750): the value names the work
     * package and the job, as the key of a row in the browser does. The job only where there is a
     * choice: one that was never chosen must not refuse the time when it was changed meanwhile.
     *
     * @param  list<array{id: string, project_id: string, code: string, name: string, project: string}>  $packages
     * @return list<array{value: string, text: string}>
     */
    public static function choices(string $userId, array $packages): array
    {
        return array_map(fn (array $r): array => [
            'value' => $r['id'].($r['role'] === null ? '' : ":{$r['role_id']}"),
            'text' => "{$r['project']}: {$r['code']} {$r['name']}".($r['role'] === null ? '' : " · {$r['role']}"),
        ], self::jobRows($userId, $packages, new Collection)[0]);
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
        for ($day = CarbonImmutable::parse($from, 'UTC'); $day->year < 10000 && $day->toDateString() <= $to; $day = $day->addDay()) {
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

        // What a press on "Submit month" would hand in, said before (S-1825).
        $last = CarbonImmutable::parse($first, 'UTC')->endOfMonth()->toDateString();
        $mine = $entries->filter(fn (TimeEntry $e): bool => substr($e->work_date->toDateString(), 0, 7) === substr($first, 0, 7));
        $open = $mine->whereIn('status', TimeEntry::EDITABLE);
        $booked = $mine->map(fn (TimeEntry $e): string => $e->work_date->toDateString())->all();

        return Inertia::render('Timesheets::Calendar', [
            'month' => substr($first, 0, 7), 'today' => $today, 'days' => $days, 'total' => $total,
            'submit' => $user->can('timesheets.book') ? [
                'locked' => TimePeriod::isLocked($first),
                'minutes' => $open->sum('duration_minutes'),
                'days' => $open->map(fn (TimeEntry $e): string => $e->work_date->toDateString())->unique()->count(),
                // Up to today: what lies ahead is not missing.
                'missing' => $first > $today ? [] : array_values(array_diff($daysOff->workingDays($user->id, $first, min($last, $today)), $booked)),
            ] : null,
        ]);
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
        [$entry, $undo] = self::changed($request, $timesheets, $this->currentUser($request));

        return response()->json(['entry' => $entry === null ? null : [
            ...$entry->only(['id', 'work_package_id', 'job_role_id', 'duration_minutes', 'billable_minutes', 'description', 'status', 'reject_reason']),
            'date' => $entry->work_date->toDateString(),
        ], ...$undo]);
    }

    /**
     * Shared by the page and the API: a cell is set, or with "add" more is added to it, which "take_from" takes back (S-1847).
     *
     * @return array{0: TimeEntry|null, 1: array{undo?: array{take_from: string, minutes: int, description: string|null}}}
     */
    public static function changed(Request $request, Timesheets $timesheets, User $user): array
    {
        if ($request->filled('take_from')) {
            $request->validate(['take_from' => ['ulid'], 'minutes' => ['required', 'integer', 'min:1', 'max:1560'], 'description' => ['nullable', 'string', 'max:'.Timesheets::DESCRIPTION]]);

            return [$timesheets->undoAdd($user, $request->string('take_from')->lower()->toString(), $request->integer('minutes'), $request->filled('description') ? $request->string('description')->trim()->toString() : null), []];
        }
        $request->validate(['add' => ['boolean', ...($request->boolean('add') ? ['prohibits:issue_id,without_task'] : [])]]);
        if (! $request->boolean('add')) {
            return [self::booked($request, $timesheets, $user), []];
        }
        $request->validate(['minutes' => ['required', 'integer', 'min:1']]);
        $cell = self::cell($request);
        $entry = $timesheets->addTo($user, ...$cell);
        // A text that stood there before is not taken away with the time.
        $new = $entry !== null && ($entry->wasRecentlyCreated || $entry->wasChanged('description')) && $cell['description'] !== null && trim($cell['description']) !== '';

        return [$entry, $entry === null ? [] : ['undo' => ['take_from' => $entry->id, 'minutes' => $cell['minutes'], 'description' => $new ? trim((string) $cell['description']) : null]]];
    }

    /** Shared by the page and the API: time of a work package, or of one of its tasks (S-1842). */
    public static function booked(Request $request, Timesheets $timesheets, User $user): ?TimeEntry
    {
        $request->validate(['issue_id' => ['nullable', 'ulid'], 'without_task' => ['boolean'], 'description' => [...($request->filled('issue_id') ? ['max:500'] : [])]]);
        if (! $request->filled('issue_id')) {
            return $request->boolean('without_task') ? $timesheets->bookRest($user, ...self::cell($request)) : $timesheets->book($user, ...self::cell($request));
        }
        $cell = self::cell($request);
        $id = app(TaskTimes::class)->set($user, $request->string('issue_id')->lower()->toString(), $cell['workPackageId'], $cell['date'], $cell['minutes'], $request->has('description') ? $cell['description'] : false, $cell['jobRoleId']);

        return $id === null ? null : TimeEntry::query()->where('user_id', $user->id)->find($id);
    }

    /** Tasks to add as a row of the week (S-1842). */
    public function tasks(Request $request, ProjectDirectory $projects, TaskTimes $tasks): JsonResponse
    {
        $request->validate(['date' => ['required', 'date_format:Y-m-d', 'after:2000-01-01', 'before:2100-01-01'], 'q' => ['nullable', 'string', 'max:200']]);
        $user = $this->currentUser($request);

        return response()->json(['data' => $tasks->find($user, $request->string('q')->trim()->toString(), array_column($projects->bookableBetween($user->id, ...Timesheets::week($request->string('date')->toString())), 'id'))]);
    }

    public function submit(Request $request, Timesheets $timesheets, OwnApproval $own): RedirectResponse
    {
        $request->validate(['date' => ['required_without:month', 'date_format:Y-m-d'], 'month' => ['date_format:Y-m', 'after:2000-01', 'before:2100-01']]);
        $month = $request->input('month');
        $date = $request->string('date')->toString();
        $count = is_string($month) ? $timesheets->submitBetween($this->currentUser($request), "{$month}-01", CarbonImmutable::parse("{$month}-01", 'UTC')->endOfMonth()->toDateString())
            : $timesheets->submitWeek($this->currentUser($request), $date);
        Inertia::flash('toast', ['type' => 'success', 'message' => __($own->on($this->currentUser($request)) && $count > 0 ? 'timesheets:submitted_own' : 'timesheets:submitted', ['count' => $count])]);

        return is_string($month) ? to_route('timesheets.calendar', ['month' => $month]) : to_route('timesheets.index', ['date' => $date]);
    }

    /** @return array{workPackageId: string, date: string, minutes: int, description: string|null, jobRoleId: string|null} */
    public static function cell(Request $request): array
    {
        $request->validate([
            'work_package_id' => ['required', 'ulid'],
            'date' => ['required', 'date_format:Y-m-d', 'after:2000-01-01', 'before:2100-01-01'],
            // The longest local day; the day itself sets the real limit.
            'minutes' => ['required', 'integer', 'min:0', 'max:1560'],
            'job_role_id' => ['nullable', 'ulid'],
            // More than one input: a cell can hold the merged texts of earlier entries.
            'description' => ['nullable', 'string', 'max:'.Timesheets::DESCRIPTION],
        ]);
        $description = $request->input('description');

        return [
            'workPackageId' => $request->string('work_package_id')->lower()->toString(),
            'date' => $request->string('date')->toString(),
            'minutes' => $request->integer('minutes'),
            'description' => is_string($description) ? $description : null,
            'jobRoleId' => $request->filled('job_role_id') ? $request->string('job_role_id')->lower()->toString() : null,
        ];
    }
}
