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
use Modules\Product\Domain\Goal;
use Modules\Product\Domain\Goals;
use Modules\Product\Domain\History;
use Symfony\Component\HttpFoundation\Response;

/**
 * Goals of a product (S-2061).
 *
 * @phpstan-import-type Values from Goals
 */
class GoalController extends Screen
{
    private const array ROW = ['type' => 'object', 'required' => ['id', 'title', 'state', 'progress'], 'properties' => [
        'id' => self::TEXT, 'parent_id' => self::NULLABLE, 'title' => self::TEXT, 'reason' => self::NULLABLE, 'state' => ['type' => 'string', 'enum' => Goal::STATES], 'outcome' => self::NULLABLE, 'starts_on' => self::DAY, 'ends_on' => self::DAY, 'responsible' => self::NAMED,
        'initiatives' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['id' => self::TEXT, 'title' => self::TEXT, 'state' => self::TEXT]]], 'progress' => self::PROGRESS, 'outside' => [...self::FLAG, 'description' => 'It can be read on shared roadmaps through one of its initiatives; its title is then changed only by who may share.'],
    ]];

    private const array INPUT = ['type' => 'object', 'required' => ['title'], 'properties' => [
        'title' => ['type' => 'string', 'maxLength' => 255], 'reason' => self::NULLABLE, 'parent_id' => [...self::NULLABLE, 'description' => 'A goal of the first level.'], 'responsible_id' => self::NULLABLE, 'starts_on' => self::DAY, 'ends_on' => self::DAY,
    ]];

    #[ApiOperation(summary: 'Goals of a product in two levels; those below another one follow it. The progress is counted from the work of the initiatives below a goal, or is the one of the day it was closed.', scope: 'product:read', permission: 'product.view', response: ['type' => 'object', 'required' => ['goals'], 'properties' => ['goals' => ['type' => 'array', 'items' => self::ROW]]], tag: 'product')]
    public function index(Request $request, string $product, Access $access, Goals $goals): Page|Response
    {
        $user = $this->currentUser($request);
        $model = $access->product($product, $user);
        $manage = $access->may($user, 'product.manage');

        return $this->show('Product::Goals', ['goals' => $goals->rows($model, $user)], ['product' => $access->heading($model), 'may' => ['manage' => $manage, 'share' => $access->mayShare($user)], ...($manage ? ['people' => $access->people()] : [])]);
    }

    #[ApiOperation(summary: 'One goal and what changed in it.', scope: 'product:read', permission: 'product.view', response: ['type' => 'object', 'required' => ['goal', 'history'], 'properties' => ['goal' => self::ROW, 'history' => self::HISTORY]], tag: 'product')]
    public function goal(Request $request, string $product, string $goal, Access $access, Goals $goals, History $history): Response
    {
        $user = $this->currentUser($request);
        $model = $access->product($product, $user);
        $one = $goals->find($model, $goal);

        return response()->json(['goal' => $goals->read($model, [$one], $user)[0], 'history' => $history->of($one->id, $user)]);
    }

    #[ApiOperation(summary: 'Write a goal.', scope: 'product:write', permission: 'product.manage', response: self::ID, status: 201, request: self::INPUT, tag: 'product')]
    public function store(Request $request, string $product, Access $access, Goals $goals): Response
    {
        $user = $this->currentUser($request);
        $made = $goals->save($access->changeable($product, $user), null, self::values($request), $user);

        return $this->done(['id' => $made->id], 'product:toast.saved', status: 201);
    }

    #[ApiOperation(summary: 'Change a goal.', scope: 'product:write', permission: 'product.manage', response: self::DONE, request: self::INPUT, tag: 'product')]
    public function update(Request $request, string $product, string $goal, Access $access, Goals $goals): Response
    {
        $user = $this->currentUser($request);
        $model = $access->changeable($product, $user);
        $goals->save($model, $goals->find($model, $goal), self::values($request), $user);

        return $this->done(toast: 'product:toast.saved');
    }

    #[ApiOperation(summary: 'Say how a goal ended, or open it again. The progress of the day it is closed is kept; "outcome", one sentence why, is needed for a goal that was not reached or was dropped.', scope: 'product:write', permission: 'product.manage', response: self::DONE, request: ['type' => 'object', 'required' => ['state'], 'properties' => ['state' => ['type' => 'string', 'enum' => Goal::STATES], 'outcome' => self::NULLABLE]], tag: 'product')]
    public function close(Request $request, string $product, string $goal, Access $access, Goals $goals): Response
    {
        $user = $this->currentUser($request);
        $model = $access->changeable($product, $user);
        $request->validate(['state' => ['required', Rule::in(Goal::STATES)], 'outcome' => ['nullable', 'string', 'max:1000']]);
        $goals->close($model, $goal, $request->string('state')->toString(), self::text($request, 'outcome'), $user);

        return $this->done(toast: 'product:toast.saved');
    }

    #[ApiOperation(summary: 'Delete a goal. Its initiatives and the goals below it stay.', scope: 'product:write', permission: 'product.manage', response: self::DONE, tag: 'product')]
    public function destroy(Request $request, string $product, string $goal, Access $access, Goals $goals): Response
    {
        $user = $this->currentUser($request);
        $model = $access->changeable($product, $user);
        $goals->delete($model, $goals->find($model, $goal), $user);

        return $this->done(toast: 'product:toast.deleted');
    }

    /** @return Values */
    private static function values(Request $request): array
    {
        $request->validate([
            'title' => ['required', 'string', 'max:255'], 'reason' => ['nullable', 'string', 'max:5000'], 'parent_id' => ['nullable', 'string', 'ulid'], 'responsible_id' => ['nullable', 'string', 'ulid'],
            'starts_on' => ['nullable', 'date_format:Y-m-d'], 'ends_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
        ], ['ends_on.after_or_equal' => __('product:errors.end_before_start')], ['title' => __('product:field.title'), 'starts_on' => __('product:field.starts_on'), 'ends_on' => __('product:field.ends_on')]);

        return [
            'title' => (string) self::text($request, 'title'), 'reason' => self::text($request, 'reason'), 'parent_id' => self::text($request, 'parent_id'), 'responsible_id' => self::text($request, 'responsible_id'),
            'starts_on' => self::text($request, 'starts_on'), 'ends_on' => self::text($request, 'ends_on'),
        ];
    }
}
