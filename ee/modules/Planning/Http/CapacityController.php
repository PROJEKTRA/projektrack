<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Planning\Http;

use App\Api\ApiOperation;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Planning\Domain\Capacity;
use Modules\Planning\Domain\Reach;

/** Hours people have against hours planned for them, by week or month (S-1925). */
class CapacityController extends Controller
{
    private const array MINUTES = ['type' => 'integer'];

    private const array MAYBE = ['type' => ['integer', 'null'], 'description' => 'Null when it is not known.'];

    private const array CELL = ['type' => 'object', 'required' => ['planned_minutes', 'tentative_minutes'], 'properties' => [
        'planned_minutes' => ['type' => 'integer', 'description' => 'In all projects where "shown" is true, else in those whose plan the token user may see, spread over the working days of the company.'], 'tentative_minutes' => ['type' => 'integer', 'description' => 'Of the planned ones.'],
        'available_minutes' => ['type' => ['integer', 'null'], 'description' => 'Hours to work without public holidays, company days and approved absences; null when the module of absences is off.'], 'other_minutes' => ['type' => 'integer', 'description' => 'Of the planned ones in projects the token user may not see, without a name.'],
        'free_minutes' => self::MAYBE, 'over_minutes' => ['type' => ['integer', 'null'], 'description' => 'Too much.'], 'percent' => ['type' => ['integer', 'null'], 'description' => 'Planned of available, whole percent, half up; null when nothing is available.'],
        'weeks_over' => ['type' => 'integer', 'description' => 'By month only: how many weeks that touch it have too much.'],
        'waiting' => ['type' => 'boolean', 'description' => 'There, and true, when an absence is asked for that the token user decides on; it lowers nothing. Needs the scope absences:read as well.'],
    ]];

    private const array ANSWER = ['type' => 'object', 'required' => ['scale', 'tentative', 'step', 'least', 'periods', 'people', 'more', 'total', 'groups', 'open'], 'properties' => [
        'scale' => ['type' => 'string', 'enum' => Capacity::SCALES], 'tentative' => ['type' => 'boolean'], 'step' => ['type' => 'string', 'enum' => ['own', 'teams', 'people'], 'description' => 'Whose figures the company shows.'], 'least' => self::MINUTES,
        'periods' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['from', 'to'], 'properties' => ['from' => ['type' => 'string', 'format' => 'date'], 'to' => ['type' => 'string', 'format' => 'date']]]],
        'people' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['id', 'name', 'shown', 'assumed', 'periods'], 'properties' => [
            'id' => ['type' => 'string'], 'name' => ['type' => 'string'], 'shown' => ['type' => 'boolean', 'description' => 'Whether the token user may see figures of this person; each such look at somebody else is written down.'], 'assumed' => ['type' => 'boolean', 'description' => 'No working time is set, so eight hours from Monday to Friday were taken.'], 'periods' => ['type' => 'array', 'items' => self::CELL],
        ]]],
        'more' => ['type' => 'boolean', 'description' => 'There are more people than the 200 that are listed.'],
        'total' => ['type' => ['array', 'null'], 'description' => 'Of all people listed; null when figures of one of them are not shown.', 'items' => ['type' => 'object', 'properties' => ['available_minutes' => self::MAYBE, 'planned_minutes' => self::MINUTES, 'tentative_minutes' => self::MINUTES, 'percent' => self::MAYBE, 'people_over' => ['type' => ['integer', 'null'], 'description' => 'How many people have too much, by month also those with a single week that has.']]]],
        'groups' => ['type' => 'array', 'description' => 'Where not all people are shown singly and the company shows teams: the load of the company (department null) and of departments by week, in steps of ten percent, measured by the hours to work as if nobody had leave. "few": too few people stand behind it.', 'items' => ['type' => 'object', 'required' => ['department', 'periods'], 'properties' => [
            'department' => ['type' => ['object', 'null'], 'properties' => ['id' => ['type' => 'string'], 'name' => ['type' => 'string']]], 'periods' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['state'], 'properties' => ['state' => ['type' => 'string', 'enum' => ['known', 'few']], 'percent' => self::MAYBE]]],
        ]]],
        'open' => ['type' => 'array', 'description' => 'Planned hours in projects the token user sees that nobody has any more, because the person left.', 'items' => ['type' => 'object', 'required' => ['person', 'periods'], 'properties' => ['person' => ['type' => ['object', 'null'], 'properties' => ['id' => ['type' => 'string'], 'name' => ['type' => 'string']]], 'periods' => ['type' => 'array', 'items' => self::MINUTES]]]],
    ]];

    public function __construct(private readonly Capacity $capacity, private readonly Reach $reach, private readonly TenantContext $tenant) {}

    public function index(Request $request): Response
    {
        $user = $this->currentUser($request);
        $asked = $this->asked($request, $user);

        return Inertia::render('Planning::Capacity', [
            ...$this->capacity->of($user, ...$asked), 'choices' => $this->capacity->choices($user), 'chosen' => $asked['of'], 'from' => $asked['from'],
            'today' => now($this->tenant->current()->timezone)->toDateString(), 'canChoose' => $user->can('core.settings.manage'),
        ]);
    }

    #[ApiOperation(summary: 'Hours people have against hours planned for them, for 13 weeks or 12 months ("scale": weeks or months, from the one with the day "from", without it the current one). "department", "project" and "role" narrow it down; "tentative=0" leaves tentative hours out. People with the right for the company see all, others those of their projects. Never says why somebody is not there.', scope: 'planning:read', permission: 'planning.view', response: self::ANSWER, tag: 'planning', notFound: true, invalid: true)]
    public function show(Request $request): JsonResponse
    {
        $user = $this->currentUser($request);

        return response()->json($this->capacity->of($user, ...$this->asked($request, $user), waiting: $user->tokenCan('absences:read')));
    }

    /** @return array{scale: 'weeks'|'months', from: string|null, of: array{department: string|null, project: string|null, role: string|null}, tentative: bool} */
    private function asked(Request $request, User $user): array
    {
        $today = CarbonImmutable::parse(now($this->tenant->current()->timezone)->toDateString(), 'UTC');
        $request->validate([
            'scale' => ['sometimes', 'in:'.implode(',', Capacity::SCALES)], 'tentative' => ['sometimes', 'boolean'],
            'from' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:'.$today->subYears(2)->toDateString(), 'before_or_equal:'.$today->addYears(5)->toDateString()],
            'department' => ['sometimes', 'nullable', 'string', 'ulid'], 'project' => ['sometimes', 'nullable', 'string', 'ulid'], 'role' => ['sometimes', 'nullable', 'string', 'ulid'],
        ]);
        $id = fn (string $key): ?string => $request->filled($key) ? strtolower($request->string($key)->toString()) : null;
        $project = $id('project');

        return [
            'scale' => $request->query('scale') === 'months' ? 'months' : 'weeks', 'from' => $request->filled('from') ? $request->string('from')->toString() : null,
            'of' => ['department' => $id('department'), 'project' => $project === null ? null : $this->reach->project($user, $project)->id, 'role' => $id('role')], 'tentative' => $request->boolean('tentative', true),
        ];
    }
}
