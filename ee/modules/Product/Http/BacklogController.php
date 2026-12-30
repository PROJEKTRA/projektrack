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
use Modules\Product\Domain\Backlog;
use Modules\Product\Domain\BacklogItem;
use Modules\Product\Domain\Product;
use Modules\Work\Contracts\ProductTasks;
use Symfony\Component\HttpFoundation\Response;

/** The backlog of a product over all its projects (S-1938). */
class BacklogController extends Screen
{
    private const array ROW = ['type' => 'object', 'required' => ['id', 'key', 'title', 'place', 'refinement'], 'properties' => [...self::TASK['properties'],
        'place' => [...self::NUMBER, 'description' => 'Among the open tasks the token user may open, from 1.'], 'refinement' => ['type' => 'string', 'enum' => BacklogItem::STATES],
    ]];

    private const array ORDER = ['type' => 'object', 'required' => ['project', 'rows', 'taken'], 'properties' => [
        'project' => self::NAMED, 'rows' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['id' => self::TEXT, 'key' => self::TEXT, 'title' => self::TEXT, 'was' => self::NUMBER, 'now' => self::NUMBER]]],
        'taken' => [...self::FLAG, 'description' => 'It was taken over today and can still be undone.'],
    ]];

    #[ApiOperation(summary: 'The open tasks of all projects of a product in one order, 100 per page. Query: page, project, refinement (new, discussion, ready). "hidden" is how many more there are in projects the token user cannot open, where the company shows whole figures, and otherwise 0.', scope: 'product:read', permission: 'product.view', response: ['type' => 'object', 'required' => ['rows', 'page', 'pages', 'total'], 'properties' => ['rows' => ['type' => 'array', 'items' => self::ROW], 'page' => self::NUMBER, 'pages' => self::NUMBER, 'total' => self::NUMBER, 'all' => self::NUMBER, 'hidden' => self::NUMBER]], tag: 'product')]
    public function index(Request $request, string $product, Access $access, Backlog $backlog, ProductTasks $tasks): Page|Response
    {
        $user = $this->currentUser($request);
        $model = $access->product($product, $user);
        $request->validate(['page' => ['sometimes', 'integer', 'min:1'], 'project' => ['nullable', 'string', 'ulid'], 'refinement' => ['nullable', Rule::in(BacklogItem::STATES)]]);
        $filters = ['project' => self::text($request, 'project'), 'refinement' => self::text($request, 'refinement')];
        $projects = $access->projects($model->projects()->pluck('project_id'), $user);

        return $this->show('Product::Backlog', $backlog->read($model, $filters, $request->integer('page', 1), $user), [
            'product' => $access->heading($model), 'may' => ['manage' => $access->may($user, 'product.manage'), 'create' => $access->mayAnywhere($user, 'work.create')], 'filters' => (object) array_filter($filters), 'projects' => $projects, 'needs' => $model->ready_needs ?? [],
            // Where the person may order the tasks of the project, it can take over this order.
            'orders' => array_values(array_filter($projects, fn (array $p): bool => $tasks->mayOrder($user, $p['id']))),
        ]);
    }

    #[ApiOperation(summary: 'Move a task to a place in the backlog of the product, counted from 1 among the tasks the token user may open. A place after the end is the end. The orders of the projects stay.', scope: 'product:write', permission: 'product.manage', response: self::DONE, request: ['type' => 'object', 'required' => ['place'], 'properties' => ['place' => [...self::NUMBER, 'minimum' => 1]]], tag: 'product')]
    public function move(Request $request, string $product, string $issue, Access $access, Backlog $backlog): Response
    {
        $user = $this->currentUser($request);
        $model = $access->changeable($product, $user);
        $request->validate(['place' => ['required', 'integer', 'min:1', 'max:1000000']], attributes: ['place' => __('product:field.place')]);
        $backlog->move($model, $issue, $request->integer('place'), $user);

        return $this->done(toast: 'product:toast.moved');
    }

    #[ApiOperation(summary: 'Say how far a task is refined. "ready" is refused while something is missing that the product asks for.', scope: 'product:write', permission: 'product.manage', response: self::DONE, request: ['type' => 'object', 'required' => ['refinement'], 'properties' => ['refinement' => ['type' => 'string', 'enum' => BacklogItem::STATES]]], tag: 'product')]
    public function refine(Request $request, string $product, string $issue, Access $access, Backlog $backlog): Response
    {
        $user = $this->currentUser($request);
        $model = $access->changeable($product, $user);
        $request->validate(['refinement' => ['required', Rule::in(BacklogItem::STATES)]]);
        $backlog->refine($model, $issue, $request->string('refinement')->toString(), $user);

        return $this->done(toast: 'product:toast.saved');
    }

    #[ApiOperation(summary: 'What a project looks like with the order of the product: the open tasks with their place now and then. Query: project. Needs the right to order the tasks of the project.', scope: 'product:read', permission: 'product.view', response: self::ORDER, tag: 'product')]
    public function order(Request $request, string $product, Access $access, Backlog $backlog, ProductTasks $tasks): Page|Response
    {
        $user = $this->currentUser($request);
        $model = $access->product($product, $user);
        $project = $this->project($request, $model, $access, $tasks);

        return $this->show('Product::Order', ['project' => $project, 'rows' => $backlog->preview($model, $project['id'], $user), 'taken' => $backlog->taken($project['id']) !== null], ['product' => $access->heading($model)]);
    }

    #[ApiOperation(summary: 'Order the open tasks of a project as in the product. The same day it can be undone.', scope: 'product:write', permission: 'product.view', response: self::DONE, request: ['type' => 'object', 'required' => ['project'], 'properties' => ['project' => self::TEXT]], tag: 'product')]
    public function take(Request $request, string $product, Access $access, Backlog $backlog, ProductTasks $tasks): Response
    {
        $user = $this->currentUser($request);
        $model = $access->product($product, $user);
        $backlog->take($model, $this->project($request, $model, $access, $tasks)['id'], $user);

        return $this->done(toast: 'product:toast.order_taken');
    }

    #[ApiOperation(summary: 'Undo that a project took over the order of the product, on the same day. Query: project.', scope: 'product:write', permission: 'product.view', response: self::DONE, tag: 'product')]
    public function giveBack(Request $request, string $product, Access $access, Backlog $backlog, ProductTasks $tasks): Response
    {
        $user = $this->currentUser($request);
        $model = $access->product($product, $user);
        $backlog->giveBack($model, $this->project($request, $model, $access, $tasks)['id'], $user);

        return $this->done(toast: 'product:toast.order_returned');
    }

    /** @return array{id: string, name: string} a project of the product the person may open and order; 404 and 403 otherwise */
    private function project(Request $request, Product $product, Access $access, ProductTasks $tasks): array
    {
        $id = $request->string('project')->toString();
        $user = $this->currentUser($request);
        $found = $product->projects()->where('project_id', $id)->exists() ? $access->projects([$id], $user) : [];
        abort_if($found === [], 404);
        abort_unless($tasks->mayOrder($user, $id), 403);

        return $found[0];
    }
}
