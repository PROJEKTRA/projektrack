<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Timesheets\Http;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Tenancy\TenantContext;
use App\Users\OwnApproval;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Projects\Contracts\ProjectDirectory;
use Modules\Timesheets\Domain\TimeEntry;
use Modules\Timesheets\Domain\TimePeriod;
use Modules\Timesheets\Domain\Timesheets;

/**
 * Month close (S-0948) and corrections of approved time (S-0947).
 */
class PeriodController extends Controller
{
    public function index(Request $request, TenantContext $tenant, ProjectDirectory $projects, OwnApproval $own): Response
    {
        [$start, $page, $unapproved] = self::month($request, $tenant);
        $entries = $page->getCollection();
        $names = User::query()->whereIn('id', $entries->pluck('user_id')->unique()->values())->get()->keyBy('id');
        $packages = $projects->workPackages(array_values($entries->map(fn (TimeEntry $e): string => $e->work_package_id)->unique()->all()));

        return Inertia::render('Timesheets::Periods', [
            'month' => $start->format('Y-m'),
            'previous' => $start->subMonth()->format('Y-m'),
            'next' => $start->addMonth()->format('Y-m'),
            'locked' => TimePeriod::isLocked($start->toDateString()),
            'canCorrect' => $this->currentUser($request)->can('timesheets.correct'),
            // Nobody corrects their own time, but in a company of one person (S-1822).
            'me' => $own->on($this->currentUser($request)) ? null : $this->currentUser($request)->id,
            'unapproved' => $unapproved,
            'previousPage' => $page->previousPageUrl(),
            'nextPage' => $page->nextPageUrl(),
            'entries' => $entries->map(fn (TimeEntry $e): array => [
                ...$e->only(['id', 'user_id', 'duration_minutes', 'billable_minutes', 'description', 'status', 'corrects_id', 'correction_reason']),
                'date' => $e->work_date->toDateString(),
                'user' => $names->get($e->user_id)->name ?? '',
                'project' => $packages[$e->work_package_id]['project'] ?? '',
                'package' => ($packages[$e->work_package_id]['code'] ?? '').' '.($packages[$e->work_package_id]['name'] ?? ''),
            ])->all(),
        ]);
    }

    /**
     * What was asked for, else this month.
     *
     * @return array{CarbonImmutable, LengthAwarePaginator<int, TimeEntry>, int} its first day, its entries and how many of them are not approved
     */
    public static function month(Request $request, TenantContext $tenant): array
    {
        $month = $request->query('month');
        $start = CarbonImmutable::parse(is_string($month) && preg_match('/^20\d{2}-(0[1-9]|1[0-2])\z/', $month) === 1 ? "{$month}-01" : now($tenant->current()->timezone)->startOfMonth()->toDateString(), 'UTC');

        return [$start, self::inMonth($start)->orderBy('work_date')->orderBy('id')->paginate(200)->withQueryString(), self::unapproved($start->format('Y-m'))];
    }

    /** How many entries of the month are not approved. */
    public static function unapproved(string $month): int
    {
        return self::inMonth(CarbonImmutable::parse("{$month}-01", 'UTC'))->where('status', '!=', 'approved')->count();
    }

    /** @return Builder<TimeEntry> plain comparisons, so the index on the date is used */
    private static function inMonth(CarbonImmutable $start): Builder
    {
        return TimeEntry::query()->where('work_date', '>=', $start->toDateString())->where('work_date', '<', $start->addMonth()->toDateString());
    }

    public function update(Request $request, Timesheets $timesheets): RedirectResponse
    {
        return to_route('timesheets.periods.index', ['month' => self::lock($request, $timesheets, $this->currentUser($request))]);
    }

    /** @return string the month that was closed or opened */
    public static function lock(Request $request, Timesheets $timesheets, User $user): string
    {
        $request->validate([
            'month' => ['required', 'string', 'regex:/^20\d{2}-(0[1-9]|1[0-2])\z/'],
            'locked' => ['required', 'boolean'],
            'reason' => ['nullable', 'exclude_if:locked,true,1', 'required', 'string', 'max:500'],
        ]);
        $month = $request->string('month')->toString();
        $locked = $request->boolean('locked');
        $timesheets->setLocked($user, $month, $locked, $locked ? null : $request->string('reason')->toString());

        return $month;
    }

    public function correct(Request $request, string $entry, Timesheets $timesheets): RedirectResponse
    {
        return to_route('timesheets.periods.index', ['month' => self::correction($request, $entry, $timesheets, $this->currentUser($request))->work_date->format('Y-m')]);
    }

    public static function correction(Request $request, string $entry, Timesheets $timesheets, User $user): TimeEntry
    {
        $request->validate(['minutes' => ['required', 'integer', 'min:0', 'max:1560'], 'reason' => ['required', 'string', 'max:500']]);

        return $timesheets->correct($user, TimeEntry::query()->findOrFail($entry), $request->integer('minutes'), $request->string('reason')->toString());
    }
}
