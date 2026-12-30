<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Product\Http;

use App\Api\ApiOperation;
use App\Support\Lists;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Response as Page;
use Modules\Product\Domain\Access;
use Modules\Product\Domain\History;
use Modules\Product\Domain\Initiative;
use Modules\Product\Domain\Initiatives;
use Modules\Product\Domain\Product;
use Modules\Work\Contracts\ProductTasks;
use Symfony\Component\HttpFoundation\Response;

/**
 * Initiatives of a product (S-2063).
 *
 * @phpstan-import-type Values from Initiatives
 */
class InitiativeController extends Screen
{
    public const array ROW = ['type' => 'object', 'required' => ['id', 'title', 'state', 'progress'], 'properties' => [
        'id' => self::TEXT, 'product' => self::NAMED, 'horizon' => ['type' => 'string', 'enum' => Initiative::HORIZONS, 'description' => 'Set by hand; the days do not move it.'], 'position' => self::NUMBER, 'hint' => [...self::NULLABLE, 'description' => 'What the days say against the horizon: begins or ended.'],
        'goal' => self::NAMED, 'title' => self::TEXT, 'description' => self::NULLABLE, 'state' => ['type' => 'string', 'enum' => Initiative::STATES], 'starts_on' => self::DAY, 'ends_on' => self::DAY,
        'responsible' => self::NAMED, 'projects' => ['type' => 'array', 'items' => self::NAMED], 'progress' => self::PROGRESS, 'over' => [...self::FLAG, 'description' => 'The last day of its tasks is after the planned end.'], 'outside' => [...self::FLAG, 'description' => 'Shown on shared roadmaps. Title, days, state, column and goal are then changed only with product.roadmaps.share, and by an app only with product:share.'],
    ]];

    private const array INPUT = ['type' => 'object', 'required' => ['title', 'state'], 'properties' => [
        'title' => ['type' => 'string', 'maxLength' => 255], 'description' => self::NULLABLE, 'goal_id' => self::NULLABLE, 'responsible_id' => self::NULLABLE, 'state' => ['type' => 'string', 'enum' => Initiative::STATES], 'starts_on' => self::DAY, 'ends_on' => self::DAY, 'horizon' => ['type' => 'string', 'enum' => Initiative::HORIZONS],
    ]];

    #[ApiOperation(summary: 'Initiatives of a product with what is done of their work, and those deleted in the last 90 days for who may bring them back.', scope: 'product:read', permission: 'product.view', response: ['type' => 'object', 'required' => ['initiatives', 'deleted'], 'properties' => ['initiatives' => ['type' => 'array', 'items' => self::ROW], 'deleted' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['id' => self::TEXT, 'title' => self::TEXT, 'deleted_at' => self::TEXT]]]]], tag: 'product')]
    public function index(Request $request, string $product, Access $access, Initiatives $initiatives): Page|Response
    {
        $user = $this->currentUser($request);
        $model = $access->product($product, $user);
        $manage = $access->may($user, 'product.manage');
        $may = ['manage' => $manage, 'share' => $access->mayShare($user)];

        return $this->show('Product::Initiatives', [
            'initiatives' => $initiatives->rows($model, $user),
            'deleted' => $manage ? array_values(Initiatives::deleted($model)->limit(50)->get()->map(fn (Initiative $i): array => ['id' => $i->id, 'title' => $i->title, 'outside' => $i->outside, 'deleted_at' => (string) $i->deleted_at?->toIso8601String()])->all()) : [],
        ], ['product' => $access->heading($model), 'may' => $may, ...($manage ? ['people' => $access->people(), 'goals' => self::goals($model)] : [])]);
    }

    #[ApiOperation(summary: 'One initiative with its epics and tasks, as far as the token user may open them, and what changed in it.', scope: 'product:read', permission: 'product.view', response: ['type' => 'object', 'required' => ['initiative', 'items', 'history'], 'properties' => ['initiative' => self::ROW, 'items' => ['type' => 'array', 'items' => self::TASK], 'history' => self::HISTORY]], tag: 'product')]
    public function initiative(Request $request, string $product, string $initiative, Access $access, Initiatives $initiatives, ProductTasks $tasks, History $history): Page|Response
    {
        $user = $this->currentUser($request);
        $model = $access->product($product, $user);
        $one = $initiatives->find($model, $initiative);
        $manage = $access->may($user, 'product.manage');

        return $this->show('Product::Initiative', [
            'initiative' => $initiatives->read($model, [$one->load('items')], $user)[0], 'items' => array_values($tasks->rows(Lists::strings($one->items->pluck('issue_id')), $user)), 'history' => $history->of($one->id, $user),
        ], ['product' => $access->heading($model), 'may' => ['manage' => $manage, 'share' => $access->mayShare($user)], ...($manage ? ['people' => $access->people(), 'goals' => self::goals($model)] : [])]);
    }

    #[ApiOperation(summary: 'Create an initiative.', scope: 'product:write', permission: 'product.manage', response: self::ID, status: 201, request: self::INPUT, tag: 'product')]
    public function store(Request $request, string $product, Access $access, Initiatives $initiatives): Response
    {
        $user = $this->currentUser($request);
        $model = $access->changeable($product, $user);
        $made = $initiatives->save($model, null, self::values($request), $user);

        return $this->done(['id' => $made->id], 'product:toast.saved', route('product.initiatives.show', [$model->id, $made->id], false), 201);
    }

    #[ApiOperation(summary: 'Change an initiative.', scope: 'product:write', permission: 'product.manage', response: self::DONE, request: self::INPUT, tag: 'product')]
    public function update(Request $request, string $product, string $initiative, Access $access, Initiatives $initiatives): Response
    {
        $user = $this->currentUser($request);
        $model = $access->changeable($product, $user);
        $one = $initiatives->find($model, $initiative);
        $initiatives->save($model, $one, self::values($request, $one), $user);

        return $this->done(toast: 'product:toast.saved');
    }

    #[ApiOperation(summary: 'Move an initiative on the roadmap: other days, another horizon, or another place in it ("before" names the initiative it stands before; without it, it goes to the end). What is not sent stays.', scope: 'product:write', permission: 'product.manage', response: self::DONE, request: ['type' => 'object', 'properties' => ['horizon' => ['type' => 'string', 'enum' => Initiative::HORIZONS], 'before' => self::NULLABLE, 'starts_on' => self::DAY, 'ends_on' => self::DAY]], tag: 'product')]
    public function place(Request $request, string $product, string $initiative, Access $access, Initiatives $initiatives): Response
    {
        $user = $this->currentUser($request);
        $model = $access->changeable($product, $user);
        $request->validate(['horizon' => ['sometimes', Rule::in(Initiative::HORIZONS)], 'before' => ['nullable', 'string', 'ulid'], 'starts_on' => ['nullable', 'date_format:Y-m-d'], 'ends_on' => ['nullable', 'date_format:Y-m-d']]);
        $values = $request->has('horizon') ? ['horizon' => $request->string('horizon')->toString()] : [];
        foreach (['starts_on', 'ends_on'] as $day) {
            if ($request->has($day)) {
                $values[$day] = self::text($request, $day);
            }
        }
        $initiatives->place($model, $initiatives->find($model, $initiative), $values, self::text($request, 'before'), $user);

        return $this->done(toast: 'product:toast.saved');
    }

    #[ApiOperation(summary: 'Put epics and tasks into an initiative, or take them out. An epic stands for its tasks. What is in another initiative is refused at the field "move", until "move" is true. A task the token user may not open is treated as one that is not there.', scope: 'product:write', permission: 'product.manage', response: self::DONE, request: ['type' => 'object', 'properties' => ['add' => self::IDS, 'remove' => self::IDS, 'move' => self::FLAG]], tag: 'product')]
    public function items(Request $request, string $product, string $initiative, Access $access, Initiatives $initiatives): Response
    {
        $user = $this->currentUser($request);
        $model = $access->changeable($product, $user);
        $one = $initiatives->find($model, $initiative);
        $request->validate(['add' => ['sometimes', 'list', 'max:200'], 'add.*' => ['string', 'ulid'], 'remove' => ['sometimes', 'list', 'max:200'], 'remove.*' => ['string', 'ulid'], 'move' => ['sometimes', 'boolean']]);
        $initiatives->put($model, $one, self::list($request, 'add'), self::list($request, 'remove'), $request->boolean('move'), $user);

        return $this->done(toast: 'product:toast.saved');
    }

    #[ApiOperation(summary: 'Delete an initiative. Its epics and tasks stay, and it can be brought back for 90 days.', scope: 'product:write', permission: 'product.manage', response: self::DONE, tag: 'product')]
    public function destroy(Request $request, string $product, string $initiative, Access $access, Initiatives $initiatives): Response
    {
        $user = $this->currentUser($request);
        $model = $access->changeable($product, $user);
        $initiatives->delete($model, $initiatives->find($model, $initiative), $user);

        return $this->done(toast: 'product:toast.deleted', to: route('product.initiatives.index', $model->id, false));
    }

    #[ApiOperation(summary: 'Bring a deleted initiative back, without what went into another one meanwhile.', scope: 'product:write', permission: 'product.manage', response: self::DONE, tag: 'product')]
    public function restore(Request $request, string $product, string $initiative, Access $access, Initiatives $initiatives): Response
    {
        $user = $this->currentUser($request);
        $initiatives->restore($access->changeable($product, $user), $initiative, $user);

        return $this->done(toast: 'product:toast.restored');
    }

    /** @return list<array{id: string, name: string}> */
    private static function goals(Product $product): array
    {
        $goals = Initiatives::goals($product);

        return array_map(fn (string $id, string $title): array => ['id' => $id, 'name' => $title], array_map(strval(...), array_keys($goals)), array_values($goals));
    }

    /** @return Values */
    private static function values(Request $request, ?Initiative $now = null): array
    {
        $request->validate([
            'title' => ['required', 'string', 'max:255'], 'description' => ['nullable', 'string', 'max:20000'], 'goal_id' => ['nullable', 'string', 'ulid'], 'responsible_id' => ['nullable', 'string', 'ulid'], 'state' => ['required', Rule::in(Initiative::STATES)],
            'starts_on' => ['nullable', 'date_format:Y-m-d'], 'ends_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:starts_on'], 'horizon' => ['sometimes', Rule::in(Initiative::HORIZONS)],
        ], ['ends_on.after_or_equal' => __('product:errors.end_before_start')], ['title' => __('product:field.title'), 'starts_on' => __('product:field.starts_on'), 'ends_on' => __('product:field.ends_on')]);

        return [
            'title' => (string) self::text($request, 'title'), 'description' => self::text($request, 'description'), 'goal_id' => self::text($request, 'goal_id'), 'responsible_id' => self::text($request, 'responsible_id'), 'state' => $request->string('state')->toString(),
            'starts_on' => self::text($request, 'starts_on'), 'ends_on' => self::text($request, 'ends_on'), 'horizon' => self::text($request, 'horizon') ?? $now->horizon ?? 'later',
        ];
    }
}
