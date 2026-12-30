<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Timesheets\Http;

use App\Api\ApiOperation;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Tenancy\TenantContext;
use App\Users\Department;
use App\Users\Departments;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Timesheets\Domain\PrivacyOfPeople;
use Modules\Timesheets\Domain\TeamUtilization;
use Modules\Timesheets\Domain\Utilization;

/**
 * The utilization of a month, a quarter or other days (S-1919), of teams over twelve months (S-2036). Of another
 * person there is nothing, not even a refusal, unless the company shows single people (S-2037).
 */
class UtilizationController extends Controller
{
    private const array MINUTES = ['type' => 'integer'];

    private const array PERCENT = ['type' => ['integer', 'null'], 'description' => 'Whole percent, half up; null when nothing was available.'];

    private const array CELL = ['type' => 'object', 'required' => ['month', 'state'], 'properties' => [
        'month' => ['type' => 'string', 'description' => 'YYYY-MM'], 'state' => ['type' => 'string', 'enum' => ['known', 'few', 'nothing'], 'description' => 'few: too few people other than you have hours for customers, so nothing is said; nothing: nobody had hours.'],
        'utilization_percent' => self::PERCENT, 'open_percent' => ['type' => ['integer', 'null'], 'description' => 'The part of it not approved yet, in percent of the available hours; null also when too few people have such hours.'], 'points' => ['type' => ['integer', 'null'], 'description' => 'Points above the target, below it with a minus.'],
    ]];

    private const array TEAMS = ['type' => 'object', 'required' => ['step', 'least', 'months', 'rows'], 'properties' => [
        'step' => ['type' => 'string', 'enum' => ['own', 'teams', 'people']], 'least' => ['type' => 'integer'],
        'months' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['month', 'locked'], 'properties' => ['month' => ['type' => 'string'], 'locked' => ['type' => 'boolean', 'description' => 'All time in it is approved.']]]],
        'rows' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['department', 'target_percent', 'people', 'months'], 'properties' => [
            'department' => ['type' => ['object', 'null'], 'description' => 'Null for the whole company.', 'properties' => ['id' => ['type' => 'string'], 'name' => ['type' => 'string']]],
            'target_percent' => ['type' => ['integer', 'null']], 'people' => ['type' => 'array', 'description' => 'Who is in it today, only when figures of single people are shown.', 'items' => ['type' => 'object', 'required' => ['id', 'name'], 'properties' => ['id' => ['type' => 'string'], 'name' => ['type' => 'string']]]],
            'months' => ['type' => 'array', 'items' => self::CELL],
        ]]],
    ]];

    private const array SHARE = ['type' => 'object', 'required' => ['from', 'to', 'available_minutes', 'assumed', 'booked_minutes', 'customer_minutes', 'customer_open_minutes', 'open_minutes', 'booked_percent', 'utilization_percent'], 'properties' => [
        'from' => ['type' => 'string', 'format' => 'date'], 'to' => ['type' => 'string', 'format' => 'date'],
        'available_minutes' => ['type' => ['integer', 'null'], 'description' => 'Hours to work without public holidays, company days and approved absences; null when the module of absences is off.'],
        'assumed' => ['type' => 'boolean', 'description' => 'No working time is set, so eight hours from Monday to Friday were taken.'],
        'booked_minutes' => self::MINUTES, 'customer_minutes' => ['type' => 'integer', 'description' => 'Of the booked ones for customers, as worked and not as billed.'], 'customer_open_minutes' => ['type' => 'integer', 'description' => 'Of those for customers not approved yet.'], 'open_minutes' => ['type' => 'integer', 'description' => 'Of the booked ones not approved yet.'],
        'booked_percent' => self::PERCENT, 'utilization_percent' => self::PERCENT,
    ]];

    public function __construct(private readonly Utilization $utilization, private readonly TeamUtilization $teams, private readonly PrivacyOfPeople $privacy, private readonly TenantContext $tenant) {}

    public function index(Request $request): Response
    {
        $user = $this->currentUser($request);
        $person = $this->person($request, $user);

        return Inertia::render('Timesheets::Utilization', [
            ...array_intersect_key($share = $this->asked($request), ['from' => 1, 'to' => 1]), 'share' => array_diff_key($share, ['from' => 1, 'to' => 1]), 'periods' => $this->periods($user),
            'person' => $person->id === $user->id ? null : ['id' => $person->id, 'name' => $person->name],
            // Who looked at the own figures (S-2037).
            'looks' => $person->id === $user->id ? $this->privacy->looksAt($user) : [],
            'teams' => $this->teams->may($user),
        ]);
    }

    public function teams(Request $request): Response
    {
        abort_unless($this->teams->may($this->currentUser($request)), 403);

        return Inertia::render('Timesheets::TeamUtilization', [...$this->teams->of($this->currentUser($request)), 'canAim' => $this->currentUser($request)->can('core.settings.manage')]);
    }

    public function aim(Request $request): RedirectResponse
    {
        $this->target($request);

        return back();
    }

    #[ApiOperation(summary: 'The utilization of each department and of the company in the last twelve months that are over, in whole percent, for people with the right to see it; who leads a department sees this one. The share of a group is the sum of its hours divided by the sum of its available hours. Where too few people other than you have hours for customers it is "few", and so are as many others as it takes that it cannot be worked out. People count in the department they were in on the last day of the month.', scope: 'timesheets:read', permission: 'timesheets.view', response: self::TEAMS, tag: 'timesheets')]
    public function showTeams(Request $request): JsonResponse
    {
        abort_unless($this->teams->may($this->currentUser($request)), 403);

        return response()->json($this->teams->of($this->currentUser($request)));
    }

    #[ApiOperation(summary: 'Sets the utilization a department, or without "department_id" the company, wants to reach; null takes it back. A department without one of its own has that of the company.', scope: 'core:admin', permission: 'core.settings.manage', status: 204, request: ['type' => 'object', 'required' => ['percent'], 'properties' => ['department_id' => ['type' => ['string', 'null']], 'percent' => ['type' => ['integer', 'null'], 'minimum' => 1, 'maximum' => 100]]], tag: 'timesheets', notFound: true)]
    public function saveTarget(Request $request): HttpResponse
    {
        $this->target($request);

        return response()->noContent();
    }

    #[ApiOperation(summary: 'The utilization of the token user between two dates (query: "from" and "to", at most a year; without them this month): available time, what was booked, of it for customers and not approved yet, and both as a share of the available time. With "user_id" that of another person, only where the company shows single people and you have the right to see it or lead their department; each look is written down and shown to them. In every other case the answer is 404.', scope: 'timesheets:read', permission: 'timesheets.view', response: self::SHARE, tag: 'timesheets', notFound: true, invalid: true)]
    public function show(Request $request): JsonResponse
    {
        return response()->json($this->asked($request));
    }

    #[ApiOperation(summary: 'Who opened the utilization of the token user in the last twelve months: each viewer with the number of days and the last one, in the time zone of the company, the latest first.', scope: 'timesheets:read', permission: 'timesheets.view', response: ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['name', 'count', 'day'], 'properties' => ['name' => ['type' => 'string'], 'count' => ['type' => 'integer'], 'day' => ['type' => 'string', 'format' => 'date']]]]]], tag: 'timesheets')]
    public function looks(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->privacy->looksAt($this->currentUser($request))]);
    }

    /** @return array{from: string, to: string, available_minutes: int|null, assumed: bool, booked_minutes: int, customer_minutes: int, customer_open_minutes: int, open_minutes: int, booked_percent: int|null, utilization_percent: int|null} */
    private function asked(Request $request): array
    {
        $user = $this->currentUser($request);
        $person = $this->person($request, $user);
        [$from, $to] = $this->days($request, $user);
        $this->privacy->looked($user, $person);

        return ['from' => $from, 'to' => $to, ...$this->utilization->of([$person->id], $from, $to)[$person->id]];
    }

    /** The one asked for: oneself, or somebody the user may look at. */
    private function person(Request $request, User $user): User
    {
        if (! $request->has('user_id')) {
            return $user;
        }
        $id = $request->query('user_id');
        $person = is_string($id) ? Departments::people()->whereKey(strtolower($id))->first() : null;
        abort_unless($person !== null && $this->privacy->mayLook($user, $person), 404);

        return $person;
    }

    private function target(Request $request): void
    {
        $data = $request->validate(['department_id' => ['nullable', 'string'], 'percent' => ['present', 'nullable', 'integer', 'between:1,100']]);
        $department = is_string($data['department_id'] ?? null) ? Department::query()->findOrFail(strtolower($data['department_id']))->id : null;
        $this->teams->aim($this->currentUser($request), $department, is_numeric($data['percent'] ?? null) ? (int) $data['percent'] : null);
    }

    /** @return array{0: string, 1: string} */
    private function days(Request $request, User $user): array
    {
        if (! $request->has('from') && ! $request->has('to')) {
            $month = $this->today($user);

            return [$month->startOfMonth()->toDateString(), $month->endOfMonth()->toDateString()];
        }
        $request->validate(['from' => ['required', 'date_format:Y-m-d'], 'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from']]);
        $from = $request->string('from')->toString();
        $last = CarbonImmutable::parse($from, 'UTC')->addYear()->subDay()->toDateString();
        $request->validate(['to' => ["before_or_equal:{$last}"]]);

        return [$from, $request->string('to')->toString()];
    }

    /** @return list<array{key: string, from: string, to: string}> what is offered beside free days */
    private function periods(User $user): array
    {
        $today = $this->today($user);
        $month = $today->startOfMonth();
        $quarter = $today->startOfQuarter();

        return [
            ['key' => 'this_month', 'from' => $month->toDateString(), 'to' => $month->endOfMonth()->toDateString()],
            ['key' => 'last_month', 'from' => $month->subMonth()->toDateString(), 'to' => $month->subDay()->toDateString()],
            ['key' => 'this_quarter', 'from' => $quarter->toDateString(), 'to' => $quarter->endOfQuarter()->toDateString()],
            ['key' => 'last_quarter', 'from' => $quarter->subMonths(3)->toDateString(), 'to' => $quarter->subDay()->toDateString()],
        ];
    }

    /** Where the person is, it may be another day than in UTC. */
    private function today(User $user): CarbonImmutable
    {
        return CarbonImmutable::parse(now($user->timezone ?? $this->tenant->current()->timezone)->toDateString(), 'UTC');
    }
}
