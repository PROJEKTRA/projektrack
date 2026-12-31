<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Product\Http;

use App\Api\ApiOperation;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Response as Page;
use Modules\Product\Domain\Access;
use Modules\Product\Domain\History;
use Modules\Product\Domain\Release;
use Modules\Product\Domain\ReleaseNotes;
use Modules\Product\Domain\ReleasePlan;
use Modules\Work\Contracts\ProductTasks;
use Symfony\Component\HttpFoundation\Response;

/**
 * Releases of a product and the tasks in them (S-1933).
 *
 * @phpstan-import-type Values from ReleasePlan
 */
class ReleaseController extends Screen
{
    public const array ROW = ['type' => 'object', 'required' => ['id', 'label', 'state', 'progress'], 'properties' => [
        'id' => self::TEXT, 'product' => self::NAMED, 'label' => self::TEXT, 'name' => self::TEXT, 'version' => self::NULLABLE, 'description' => self::NULLABLE, 'state' => ['type' => 'string', 'enum' => Release::STATES],
        'starts_on' => self::DAY, 'planned_on' => self::DAY, 'released_on' => self::DAY, 'days_late' => ['type' => ['integer', 'null'], 'description' => 'Days from the planned to the real day, below 0 when it was earlier.'], 'late' => self::FLAG, 'progress' => self::PROGRESS,
    ]];

    private const array INPUT = ['type' => 'object', 'required' => ['name', 'state'], 'properties' => [
        'name' => ['type' => 'string', 'maxLength' => 120], 'version' => ['type' => ['string', 'null'], 'maxLength' => 40], 'description' => self::NULLABLE, 'state' => ['type' => 'string', 'enum' => Release::OPEN], 'starts_on' => self::DAY, 'planned_on' => self::DAY,
    ]];

    #[ApiOperation(summary: 'Releases of a product: those to come by their day, then those that went out.', scope: 'product:read', permission: 'product.view', response: ['type' => 'object', 'required' => ['releases'], 'properties' => ['releases' => ['type' => 'array', 'items' => self::ROW]]], tag: 'product')]
    public function index(Request $request, string $product, Access $access, ReleasePlan $plan): Page|Response
    {
        $user = $this->currentUser($request);
        $model = $access->product($product, $user);

        return $this->show('Product::Releases', ['releases' => $plan->rows($model, $user)], ['product' => $access->heading($model), 'may' => ['manage' => $access->may($user, 'product.manage')]]);
    }

    #[ApiOperation(summary: 'One release with its tasks and epics, as far as the token user may open them, and what changed in it. "release_id" of a task is null where the task is in the release through its epic.', scope: 'product:read', permission: 'product.view', response: ['type' => 'object', 'required' => ['release', 'tasks', 'history'], 'properties' => ['total' => [...self::NUMBER, 'description' => 'How many tasks and epics there are; at most 500 are listed.'], 'release' => self::ROW, 'tasks' => ['type' => 'array', 'items' => self::TASK], 'history' => self::HISTORY]], tag: 'product')]
    public function release(Request $request, string $product, string $release, Access $access, ReleasePlan $plan, ProductTasks $tasks, History $history): Page|Response
    {
        $user = $this->currentUser($request);
        $model = $access->product($product, $user);
        $one = $plan->find($model, $release);
        $in = $tasks->inRelease($one->id, $user);

        return $this->show('Product::Release', [
            'release' => $plan->read($model, [$one], $user)[0], 'tasks' => $in['rows'], 'total' => $in['total'], 'history' => $history->of($one->id, $user),
        ], [
            'product' => $access->heading($model), 'may' => ['manage' => $access->may($user, 'product.manage'), 'tasks' => $access->mayAnywhere($user, 'work.edit')],
            'today' => Access::today(), 'undo' => $plan->closedToday($one) && ! ReleaseNotes::published($one), 'noted' => ReleaseNotes::published($one),
            'others' => array_values(array_filter(ReleasePlan::open($model), fn (array $r): bool => $r['id'] !== $one->id)),
        ]);
    }

    #[ApiOperation(summary: 'Plan a release.', scope: 'product:write', permission: 'product.manage', response: self::ID, status: 201, request: self::INPUT, tag: 'product')]
    public function store(Request $request, string $product, Access $access, ReleasePlan $plan): Response
    {
        $user = $this->currentUser($request);
        $model = $access->changeable($product, $user);
        $made = $plan->save($model, null, self::values($request), $user);

        return $this->done(['id' => $made->id], 'product:toast.saved', route('product.releases.show', [$model->id, $made->id], false), 201);
    }

    #[ApiOperation(summary: 'Change a release that is still to come. Every new day is kept in its history.', scope: 'product:write', permission: 'product.manage', response: self::DONE, request: self::INPUT, tag: 'product')]
    public function update(Request $request, string $product, string $release, Access $access, ReleasePlan $plan): Response
    {
        $user = $this->currentUser($request);
        $model = $access->changeable($product, $user);
        $plan->save($model, $plan->find($model, $release), self::values($request), $user);

        return $this->done(toast: 'product:toast.saved');
    }

    #[ApiOperation(summary: 'Put tasks and epics into a release, or take them out. An epic stands for its tasks. Needs the right to change each of the tasks.', scope: 'product:write', permission: 'product.view', response: self::DONE, request: ['type' => 'object', 'properties' => ['add' => self::IDS, 'remove' => self::IDS]], tag: 'product')]
    public function tasks(Request $request, string $product, string $release, Access $access, ReleasePlan $plan, ProductTasks $tasks): Response
    {
        $user = $this->currentUser($request);
        $model = $access->changeable($product, $user, 'product.view');
        $one = $plan->find($model, $release);
        $request->validate(['add' => ['sometimes', 'list', 'max:200'], 'add.*' => ['string', 'ulid'], 'remove' => ['sometimes', 'list', 'max:200'], 'remove.*' => ['string', 'ulid']]);
        $plan->put($one, self::list($request, 'add'), self::list($request, 'remove'), $user);

        return $this->done(toast: 'product:toast.saved');
    }

    #[ApiOperation(summary: 'Drop a release that will not come. Its open tasks go to another open release of the product, or with null to the backlog; no task is deleted.', scope: 'product:write', permission: 'product.manage', response: self::DONE, request: ['type' => 'object', 'required' => ['to'], 'properties' => ['to' => self::NULLABLE]], tag: 'product')]
    public function drop(Request $request, string $product, string $release, Access $access, ReleasePlan $plan): Response
    {
        $user = $this->currentUser($request);
        $model = $access->changeable($product, $user);
        $request->validate(['to' => ['present', 'nullable', 'string', 'ulid']]);
        $plan->drop($model, $release, self::text($request, 'to'), $user);

        return $this->done(toast: 'product:toast.dropped');
    }

    #[ApiOperation(summary: 'Plan a dropped release again. The tasks that left it do not come back by themselves.', scope: 'product:write', permission: 'product.manage', response: self::DONE, tag: 'product')]
    public function takeUp(Request $request, string $product, string $release, Access $access, ReleasePlan $plan): Response
    {
        $user = $this->currentUser($request);
        $plan->takeUp($access->changeable($product, $user), $release, $user);

        return $this->done(toast: 'product:toast.saved');
    }

    #[ApiOperation(summary: 'Say that a release is out, today or on an earlier day. What was done of all work is kept as it stands now. Its open tasks go to another open release of the product, or with null to the backlog.', scope: 'product:write', permission: 'product.manage', response: self::DONE, request: ['type' => 'object', 'required' => ['released_on', 'to'], 'properties' => ['released_on' => ['type' => 'string', 'format' => 'date'], 'to' => self::NULLABLE]], tag: 'product')]
    public function out(Request $request, string $product, string $release, Access $access, ReleasePlan $plan): Response
    {
        $user = $this->currentUser($request);
        $model = $access->changeable($product, $user);
        $request->validate(['released_on' => ['required', 'date_format:Y-m-d'], 'to' => ['present', 'nullable', 'string', 'ulid']], attributes: ['released_on' => __('product:field.released_on')]);
        $plan->release($model, $release, $request->string('released_on')->toString(), self::text($request, 'to'), $user);

        return $this->done(toast: 'product:toast.released');
    }

    #[ApiOperation(summary: 'Take a release back that was closed by mistake: on the same day, while no notes are published. With "tasks" the tasks that were moved come back, unless they have gone on.', scope: 'product:write', permission: 'product.manage', response: self::DONE, request: ['type' => 'object', 'properties' => ['tasks' => self::FLAG]], tag: 'product')]
    public function takeBack(Request $request, string $product, string $release, Access $access, ReleasePlan $plan): Response
    {
        $user = $this->currentUser($request);
        $request->validate(['tasks' => ['sometimes', 'boolean']]);
        $plan->takeBack($access->changeable($product, $user), $release, $request->boolean('tasks'), $user);

        return $this->done(toast: 'product:toast.saved');
    }

    /** @return Values */
    private static function values(Request $request): array
    {
        $request->validate([
            'name' => ['required', 'string', 'max:120'], 'version' => ['nullable', 'string', 'max:40'], 'description' => ['nullable', 'string', 'max:5000'], 'state' => ['required', Rule::in(Release::OPEN)],
            'starts_on' => ['nullable', 'date_format:Y-m-d'], 'planned_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
        ], ['planned_on.after_or_equal' => __('product:errors.planned_before_start')], ['name' => __('product:field.name'), 'version' => __('product:field.version'), 'starts_on' => __('product:field.starts_on'), 'planned_on' => __('product:field.planned_on')]);

        return [
            'name' => (string) self::text($request, 'name'), 'version' => self::text($request, 'version'), 'description' => self::text($request, 'description'), 'state' => $request->string('state')->toString(),
            'starts_on' => self::text($request, 'starts_on'), 'planned_on' => self::text($request, 'planned_on'),
        ];
    }
}
