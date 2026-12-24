<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Timesheets\Http;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Projects\Contracts\ProjectDirectory;
use Modules\Timesheets\Domain\RecurringBooking;
use Modules\Timesheets\Domain\RecurringBookings;

/**
 * @phpstan-import-type RuleData from RecurringBookings
 */
class RecurringBookingController extends Controller
{
    public function index(Request $request, RecurringBookings $recurring, ProjectDirectory $projects): Response
    {
        $user = $this->currentUser($request);
        $today = $recurring->today($user);
        $rules = $recurring->rules($user);

        return Inertia::render('Timesheets::Recurring', [
            'rules' => self::rules($rules, $projects, $recurring->jobs($rules)),
            'proposals' => $recurring->proposals($user),
            'packages' => TimesheetController::choices($user->id, $projects->bookable($user->id, $today)),
            'today' => $today,
        ]);
    }

    public function store(Request $request, RecurringBookings $recurring): RedirectResponse
    {
        $recurring->add($this->currentUser($request), self::input($request));

        return to_route('timesheets.recurring.index');
    }

    public function destroy(Request $request, string $rule, RecurringBookings $recurring): RedirectResponse
    {
        $recurring->remove($this->currentUser($request), $rule);

        return to_route('timesheets.recurring.index');
    }

    public function answer(Request $request, RecurringBookings $recurring): RedirectResponse
    {
        [$chosen, $book] = self::answers($request);
        $count = $recurring->answer($this->currentUser($request), $chosen, $book);
        Inertia::flash('toast', ['type' => 'success', 'message' => __($book ? 'timesheets:recurring.booked' : 'timesheets:recurring.dropped', ['count' => $count])]);

        return to_route('timesheets.recurring.index');
    }

    /** @return array{0: list<array{rule_id: string, date: string}>, 1: bool} shared with the API, like everything below */
    public static function answers(Request $request): array
    {
        /** @var array{items: list<array{rule_id: string, date: string}>, book: bool|int|string} $data */
        $data = Validator::make($request->all(), [
            'items' => ['required', 'list', 'max:280'], 'items.*' => ['array:rule_id,date'], 'items.*.rule_id' => ['required', 'ulid'], 'items.*.date' => ['required', 'date_format:Y-m-d'], 'book' => ['required', 'boolean'],
        ])->validate();

        return [array_map(fn (array $i): array => ['rule_id' => strtolower($i['rule_id']), 'date' => $i['date']], $data['items']), $request->boolean('book')];
    }

    /** @return RuleData */
    public static function input(Request $request): array
    {
        /** @var array{work_package_id: string, job_role_id?: string|null, days: list<int|string>, minutes: int|string, description?: string|null, valid_from: string, valid_to?: string|null} $data */
        $data = Validator::make($request->all(), [
            'work_package_id' => ['required', 'ulid'], 'job_role_id' => ['nullable', 'ulid'], 'days' => ['required', 'list', 'max:7'], 'days.*' => ['integer', 'between:1,7'], 'minutes' => ['required', 'integer', 'between:1,1440'],
            'description' => ['nullable', 'string', 'max:500'], 'valid_from' => ['required', 'date_format:Y-m-d', 'after:2000-01-01', 'before:2100-01-01'], 'valid_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:valid_from', 'before:2100-01-01'],
        ])->validate();

        return [
            'work_package_id' => strtolower($data['work_package_id']), 'job_role_id' => isset($data['job_role_id']) ? strtolower($data['job_role_id']) : null, 'days' => array_map(fn (int|string $d): int => (int) $d, $data['days']), 'minutes' => (int) $data['minutes'],
            'description' => $data['description'] ?? null, 'valid_from' => $data['valid_from'], 'valid_to' => $data['valid_to'] ?? null,
        ];
    }

    /**
     * @param  list<RecurringBooking>  $rules
     * @param  array<string, array{role: string, role_gone: bool, role_off: bool}>  $jobs  rule id => its job
     * @return list<array<string, mixed>>
     */
    public static function rules(array $rules, ProjectDirectory $projects, array $jobs): array
    {
        $packages = $projects->workPackages(array_values(array_unique(array_map(fn (RecurringBooking $r): string => $r->work_package_id, $rules))));

        return array_map(fn (RecurringBooking $r): array => [
            ...$r->only(['id', 'work_package_id', 'job_role_id', 'minutes', 'description']), ...($jobs[$r->id] ?? ['role' => null, 'role_gone' => false, 'role_off' => false]), 'days' => $r->days(), 'package' => trim(($packages[$r->work_package_id]['code'] ?? '').' '.($packages[$r->work_package_id]['name'] ?? '')),
            'valid_from' => $r->valid_from->toDateString(), 'valid_to' => $r->valid_to?->toDateString(),
        ], $rules);
    }
}
