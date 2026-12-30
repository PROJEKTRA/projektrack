<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Planning\Http;

use App\Api\ApiOperation;
use App\Authorization\Permissions;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Planning\Domain\Allocation;
use Modules\Planning\Domain\Allocations;
use Modules\Planning\Domain\PlanView;
use Modules\Planning\Domain\Reach;
use Modules\Projects\Domain\Memberships;
use Modules\Projects\Domain\WorkPackage;
use Modules\Timesheets\Contracts\PeoplePrivacy;

/**
 * Planned hours of people on work packages (S-1926): the page of one project and the endpoints. A project where the
 * person may not plan is not there: 404.
 *
 * @phpstan-import-type Input from Allocations
 */
class AllocationController extends Controller
{
    private const array DAY = ['type' => 'string', 'format' => 'date'];

    private const array MINUTES = ['type' => 'integer'];

    private const array ROW = ['type' => 'object', 'required' => ['id', 'version', 'project_id', 'work_package', 'person', 'start_date', 'end_date', 'minutes', 'minutes_per_week', 'tentative', 'open_minutes', 'open_from'], 'properties' => [
        'id' => ['type' => 'string'], 'version' => ['type' => 'integer', 'description' => 'Give it back when changing the hours: then nothing is lost that somebody else changed meanwhile.'], 'project_id' => ['type' => 'string'],
        'work_package' => ['type' => 'object', 'required' => ['id', 'code', 'name'], 'properties' => ['id' => ['type' => 'string'], 'code' => ['type' => 'string'], 'name' => ['type' => 'string']]],
        'person' => ['type' => ['object', 'null'], 'description' => 'Null when the account was deleted. "left": closed; "member": still in the project.', 'properties' => ['id' => ['type' => 'string'], 'name' => ['type' => 'string'], 'left' => ['type' => 'boolean'], 'member' => ['type' => 'boolean']]],
        'start_date' => self::DAY, 'end_date' => self::DAY, 'minutes' => ['type' => 'integer', 'description' => 'In all.'], 'minutes_per_week' => ['type' => ['integer', 'null'], 'description' => 'As entered, when the hours were given for each week.'], 'tentative' => ['type' => 'boolean'],
        'open_minutes' => ['type' => 'integer', 'description' => 'Of them on days after the person left, spread evenly over the working days of the company; nobody does them.'], 'open_from' => ['type' => ['string', 'null'], 'format' => 'date'],
        'days' => ['type' => 'object', 'description' => 'Day (YYYY-MM-DD) and its minutes; only where the token user may see figures of the person.', 'additionalProperties' => ['type' => 'integer']],
        'weeks_over' => ['type' => 'array', 'description' => 'Weeks from the current one on in which more is planned for the person, in all projects, than they have; only where the token user may see figures of the person.', 'items' => ['type' => 'object', 'required' => ['from', 'to', 'over_minutes'], 'properties' => ['from' => self::DAY, 'to' => self::DAY, 'over_minutes' => self::MINUTES]]],
    ]];

    private const array FIELDS = [
        'work_package_id' => ['type' => 'string'], 'user_id' => ['type' => 'string', 'description' => 'A member of the project; anybody else is refused with 422. Add the person to the project first.'], 'start_date' => self::DAY, 'end_date' => self::DAY,
        'minutes' => ['type' => 'integer', 'minimum' => 1, 'description' => 'In all; or give "minutes_per_week". At most 24 hours for each day of the period.'], 'minutes_per_week' => ['type' => 'integer', 'minimum' => 1, 'description' => 'For each week; a week that is cut has its share by the working days of the company.'], 'tentative' => ['type' => 'boolean'],
    ];

    private const array INPUT = ['type' => 'object', 'required' => ['work_package_id', 'user_id', 'start_date', 'end_date'], 'properties' => self::FIELDS];

    private const array CHANGE = ['type' => 'object', 'required' => self::INPUT['required'], 'properties' => [...self::FIELDS, 'version' => ['type' => 'integer', 'minimum' => 1]]];

    private const array ID = ['type' => 'object', 'required' => ['id'], 'properties' => ['id' => ['type' => 'string']]];

    private const array PREVIEW = ['type' => 'object', 'required' => ['minutes', 'package'], 'properties' => [
        'minutes' => self::MINUTES,
        'package' => ['type' => ['object', 'null'], 'description' => 'Null when the work package has no planned hours. They are not changed.', 'properties' => ['planned_minutes' => self::MINUTES, 'allocated_minutes' => self::MINUTES, 'over_minutes' => self::MINUTES]],
        'person' => ['type' => 'object', 'description' => 'Only where the token user may see figures of the person.', 'properties' => [
            'days' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['date' => self::DAY, 'minutes' => self::MINUTES, 'over' => ['type' => ['boolean', 'null']]]]],
            'weeks' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['from' => self::DAY, 'to' => self::DAY, 'available_minutes' => ['type' => ['integer', 'null']], 'planned_minutes' => ['type' => 'integer', 'description' => 'Planned already, in all projects.'], 'here_minutes' => self::MINUTES, 'over_minutes' => ['type' => ['integer', 'null']]]]],
        ]],
    ]];

    public function __construct(private readonly Reach $reach, private readonly Allocations $allocations, private readonly PlanView $view, private readonly TenantContext $tenant) {}

    public function show(Request $request, string $project, Permissions $permissions, Memberships $memberships, PeoplePrivacy $privacy): Response
    {
        $user = $this->currentUser($request);
        $model = $this->reach->project($user, $project);
        $past = $request->boolean('past');
        $today = now($this->tenant->current()->timezone)->toDateString();
        $plan = $this->view->of([$model->id], $user, ['from' => $past ? null : $today]);
        $delete = $permissions->allows($user, 'planning.plan', $model->id);
        $may = $delete && $model->status !== 'closed';
        $sums = Allocation::query()->where('project_id', $model->id)->groupBy('work_package_id')->selectRaw('work_package_id, sum(minutes) as total')->pluck('total', 'work_package_id')->all();

        return Inertia::render('Planning::Project', [
            'project' => ['id' => $model->id, 'number' => $model->number, 'name' => $model->name], 'allocations' => $plan['data'], 'more' => $plan['more'], 'past' => $past,
            'packages' => array_values(WorkPackage::query()->where('project_id', $model->id)->orderBy('path')->get()->map(fn (WorkPackage $p): array => [
                'id' => $p->id, 'code' => $p->wbs_code, 'name' => $p->name, 'open' => $p->status === 'open', 'planned_minutes' => $p->planned_minutes, 'start_date' => $p->start_date?->toDateString(), 'end_date' => $p->end_date?->toDateString(),
                'allocated_minutes' => is_numeric($sums[$p->id] ?? null) ? (int) $sums[$p->id] : 0,
            ])->all()),
            'members' => $may ? array_values(User::query()->whereIn('id', $memberships->memberIds($model->id))->orderBy('name')->orderBy('id')->get()->map(fn (User $u): array => ['id' => $u->id, 'name' => $u->name, 'shown' => $privacy->mayLook($user, $u)])->all()) : [],
            'can' => ['plan' => $may, 'delete' => $delete, 'members' => $permissions->allows($user, 'projects.members.manage', $model->id)], 'today' => $today,
        ]);
    }

    #[ApiOperation(summary: 'Planned hours of people on work packages, by their first day, of the projects whose plan the token user may see. "project_id", "user_id", "from" and "to" narrow it down; at most 500 at once, "more" says that there are others. The days and the weeks with too much are left out where the token user may not see figures of the person; each look at another person is written down.', scope: 'planning:read', permission: 'planning.view', response: ['type' => 'object', 'required' => ['data', 'more'], 'properties' => ['data' => ['type' => 'array', 'items' => self::ROW], 'more' => ['type' => 'boolean']]], tag: 'planning', notFound: true, invalid: true)]
    public function index(Request $request): JsonResponse
    {
        $user = $this->currentUser($request);
        $request->validate(['project_id' => ['sometimes', 'string', 'ulid'], 'user_id' => ['sometimes', 'string', 'ulid'], 'from' => ['sometimes', 'date_format:Y-m-d'], 'to' => ['sometimes', 'date_format:Y-m-d']]);
        $text = fn (string $key): ?string => $request->filled($key) ? strtolower($request->string($key)->toString()) : null;
        $project = $text('project_id');

        return response()->json($this->view->of($project === null ? $this->reach->projects($user) : [$this->reach->project($user, $project)->id], $user, ['user' => $text('user_id'), 'from' => $text('from'), 'to' => $text('to')]));
    }

    #[ApiOperation(summary: 'What planning these hours would do, without doing it: how much is planned on the work package then, and for who may see figures of the person the hours of each day, and for each week what is available, what is planned already and what is too much. "allocation" names one that is being changed. Planning too much is possible.', scope: 'planning:read', permission: 'planning.plan', response: self::PREVIEW, tag: 'planning', notFound: true, invalid: true)]
    public function preview(Request $request): JsonResponse
    {
        $user = $this->currentUser($request);
        $input = $this->input($request);
        $allocation = $request->filled('allocation') ? $this->reach->allocation($user, $request->string('allocation')->toString()) : null;

        return response()->json($this->allocations->preview($allocation, $this->reach->package($user, $input['work_package_id']), $input, $user));
    }

    public function store(Request $request): RedirectResponse
    {
        $this->save($request, null);

        return $this->saved('planning:toast.saved');
    }

    #[ApiOperation(summary: 'Plan hours of a person on a work package. Hours in all stand on the days the person is there, the same on each; minutes that do not divide go to the first days. The person is put on the work package and told once; of tentative hours when they are confirmed. No time is booked and no plan of the work package is changed.', scope: 'planning:write', permission: 'planning.plan', response: self::ID, status: 201, request: self::INPUT, tag: 'planning', notFound: true)]
    public function apiStore(Request $request): JsonResponse
    {
        return response()->json(['id' => $this->save($request, null)->id], 201);
    }

    public function update(Request $request, string $allocation): RedirectResponse
    {
        $this->save($request, $allocation);

        return $this->saved('planning:toast.saved');
    }

    #[ApiOperation(summary: 'Change planned hours; all fields are given, and the hours are spread again. When the person left and somebody else is named, the days until then stay with who left, and the answer has the id of a new allocation. Refused with 422 when "version" is given and somebody else was faster, and when nothing is open any more of the hours of somebody who left.', scope: 'planning:write', permission: 'planning.plan', response: self::ID, request: self::CHANGE, tag: 'planning', notFound: true)]
    public function apiUpdate(Request $request, string $allocation): JsonResponse
    {
        return response()->json(['id' => $this->save($request, $allocation)->id]);
    }

    public function destroy(Request $request, string $allocation): RedirectResponse
    {
        $this->remove($request, $allocation);

        return $this->saved('planning:toast.deleted');
    }

    #[ApiOperation(summary: 'Take planned hours away. The person stays on the work package.', scope: 'planning:write', permission: 'planning.plan', status: 204, tag: 'planning', notFound: true)]
    public function apiDestroy(Request $request, string $allocation): HttpResponse
    {
        $this->remove($request, $allocation);

        return response()->noContent();
    }

    private function save(Request $request, ?string $id): Allocation
    {
        $user = $this->currentUser($request);
        // First what may be changed at all, then what is written.
        $allocation = $id === null ? null : $this->reach->allocation($user, $id);
        $input = $this->input($request);
        $request->validate(['version' => ['sometimes', 'nullable', 'integer', 'min:1']]);

        return $this->allocations->save($allocation, $this->reach->package($user, $input['work_package_id']), $input, $user, $request->filled('version') ? $request->integer('version') : null);
    }

    private function remove(Request $request, string $id): void
    {
        $user = $this->currentUser($request);
        $this->allocations->delete($this->reach->allocation($user, $id), $user);
    }

    private function saved(string $toast): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => __($toast)]);

        return back();
    }

    /** @return Input */
    private function input(Request $request): array
    {
        $today = CarbonImmutable::parse(now($this->tenant->current()->timezone)->toDateString(), 'UTC');
        $request->validate([
            'work_package_id' => ['required', 'string', 'ulid'], 'user_id' => ['required', 'string', 'ulid'],
            // Days are counted one by one: never over centuries because of one wrong year.
            'start_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.$today->subYears(2)->toDateString(), 'before_or_equal:'.$today->addYears(5)->toDateString()],
            'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'minutes' => ['nullable', 'integer', 'between:1,600000', 'required_without:minutes_per_week'], 'minutes_per_week' => ['nullable', 'integer', 'between:1,10080', 'prohibits:minutes'],
            'tentative' => ['sometimes', 'boolean'],
        ]);
        $from = $request->string('start_date')->toString();
        $request->validate(['end_date' => ['before_or_equal:'.CarbonImmutable::parse($from, 'UTC')->addYear()->subDay()->toDateString()]]);
        // No day has more than 24 hours.
        $request->validate(['minutes' => ['nullable', 'max:'.(1440 * ((int) CarbonImmutable::parse($from, 'UTC')->diffInDays(CarbonImmutable::parse($request->string('end_date')->toString(), 'UTC')) + 1)), 'integer']]);
        $minutes = fn (string $key): ?int => $request->filled($key) ? $request->integer($key) : null;

        return ['work_package_id' => $request->string('work_package_id')->toString(), 'user_id' => strtolower($request->string('user_id')->toString()), 'start_date' => $from, 'end_date' => $request->string('end_date')->toString(), 'minutes' => $minutes('minutes'), 'minutes_per_week' => $minutes('minutes_per_week'), 'tentative' => $request->boolean('tentative')];
    }
}
